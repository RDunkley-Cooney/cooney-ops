"""
Platform Science -> RabbitMQ consumer
- OAuth2 client-credentials token, refreshed before expiry
- Token used as the AMQP password (RabbitMQ OAuth2 plugin style)
- In-place secret refresh (connection.update_secret), falling back to reconnect
- Reconnect with exponential backoff + jitter
- Manual acks, prefetch, poison-message handling

Requires: pip install pika requests
All connection details come from environment variables (get the real values
from your Platform Science integration contact).
"""

import json
import logging
import os
import random
import ssl
import time

import pika
import requests
from pika.exceptions import (
    AMQPChannelError,
    AMQPConnectionError,
    ChannelClosedByBroker,
    ConnectionClosedByBroker,
    ProbableAuthenticationError,
    StreamLostError,
)

# --------------------------------------------------------------------------
# Config
# --------------------------------------------------------------------------
# Values from Platform Science's customer-direct sample. Client ID, secret and
# vhost are issued to you; everything else defaults to what their sample uses.
TOKEN_URL     = os.environ.get(
    "PS_TOKEN_URL",
    "https://api.telematicsplatform.io/apiservices/identity/v1/oauth/token",
)
CLIENT_ID     = os.environ["PS_CLIENT_ID"]
CLIENT_SECRET = os.environ["PS_CLIENT_SECRET"]
SCOPE         = os.environ.get("PS_SCOPE", "")    # not used in their sample
AUDIENCE      = os.environ.get("PS_AUDIENCE", "") # not used in their sample

AMQP_HOST     = os.environ.get("PS_AMQP_HOST", "burly-teal-centipede.rmq4.cloudamqp.com")
AMQP_PORT     = int(os.environ.get("PS_AMQP_PORT", "5671"))  # amqps
AMQP_VHOST    = os.environ["PS_AMQP_VHOST"]                  # your customer-direct vhost
AMQP_USER     = CLIENT_ID                                    # username = client ID, password = token
QUEUE         = os.environ.get("PS_QUEUE", f"int.18.{CLIENT_ID}")

PREFETCH          = int(os.environ.get("PS_PREFETCH", "10"))  # their sample uses 10
HEARTBEAT_SECS    = 30
REFRESH_EARLY_SEC = 120          # refresh this long before the token expires
MAX_BACKOFF_SEC   = 60

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s %(levelname)s %(name)s: %(message)s",
)
log = logging.getLogger("ps-consumer")
logging.getLogger("pika").setLevel(logging.WARNING)


# --------------------------------------------------------------------------
# OAuth token handling
# --------------------------------------------------------------------------
class TokenProvider:
    def __init__(self):
        self._token = None
        self._expires_at = 0.0
        self._session = requests.Session()

    def _fetch(self):
        data = {"grant_type": "client_credentials"}
        if SCOPE:
            data["scope"] = SCOPE
        if AUDIENCE:
            data["audience"] = AUDIENCE

        resp = self._session.post(
            TOKEN_URL,
            data=data,
            auth=(CLIENT_ID, CLIENT_SECRET),  # HTTP Basic; some providers want them in the body instead
            timeout=15,
        )
        resp.raise_for_status()
        body = resp.json()
        self._token = body["access_token"]
        self._expires_at = time.time() + int(body.get("expires_in", 3600))
        log.info("Obtained access token, expires in %ss", body.get("expires_in"))

    def get(self, force=False):
        if force or self._token is None or self.needs_refresh():
            self._fetch()
        return self._token

    def needs_refresh(self):
        return time.time() >= self._expires_at - REFRESH_EARLY_SEC


# --------------------------------------------------------------------------
# Message handling - replace with your own logic (DB insert, file drop, etc.)
# --------------------------------------------------------------------------
class PermanentMessageError(Exception):
    """Message can never be processed (bad payload) - don't requeue."""


def handle_message(body: bytes, properties: pika.BasicProperties):
    try:
        payload = json.loads(body)
    except json.JSONDecodeError as e:
        raise PermanentMessageError(f"Invalid JSON: {e}") from e

    # Make this idempotent: brokers redeliver after reconnects, so the same
    # message can arrive twice. Upsert on a message/event ID, don't blind-insert.
    msg_id = properties.message_id or payload.get("id")
    log.info("Received event id=%s type=%s", msg_id, payload.get("type"))
    # TODO: write payload to your staging table / data store


def on_message(channel, method, properties, body):
    try:
        handle_message(body, properties)
        channel.basic_ack(delivery_tag=method.delivery_tag)
    except PermanentMessageError as e:
        log.error("Rejecting message (no requeue): %s", e)
        # Goes to the dead-letter queue if one is configured on the queue
        channel.basic_nack(delivery_tag=method.delivery_tag, requeue=False)
    except Exception:
        log.exception("Transient failure, requeueing")
        channel.basic_nack(delivery_tag=method.delivery_tag, requeue=True)
        time.sleep(1)  # avoid a hot redelivery loop


# --------------------------------------------------------------------------
# Connection / consume loop with reconnect
# --------------------------------------------------------------------------
def build_params(token: str) -> pika.ConnectionParameters:
    ssl_ctx = ssl.create_default_context()  # verifies the broker's certificate
    return pika.ConnectionParameters(
        host=AMQP_HOST,
        port=AMQP_PORT,
        virtual_host=AMQP_VHOST,
        credentials=pika.PlainCredentials(AMQP_USER, token),
        ssl_options=pika.SSLOptions(ssl_ctx, server_hostname=AMQP_HOST),
        heartbeat=HEARTBEAT_SECS,
        blocked_connection_timeout=300,
        connection_attempts=1,  # we handle retries ourselves
    )


def consume_once(tokens: TokenProvider):
    """Connect, consume until something breaks. Raises on failure."""
    connection = pika.BlockingConnection(build_params(tokens.get()))
    channel = connection.channel()
    channel.basic_qos(prefetch_count=PREFETCH)
    # passive=True: the queue is Platform Science's; don't try to create it
    channel.queue_declare(queue=QUEUE, passive=True)
    channel.basic_consume(queue=QUEUE, on_message_callback=on_message, auto_ack=False)
    log.info("Consuming from %s", QUEUE)

    try:
        # Drive the loop ourselves (instead of start_consuming) so token
        # refresh happens on the same thread - pika is not thread-safe.
        while True:
            connection.process_data_events(time_limit=1)
            if tokens.needs_refresh():
                new_token = tokens.get(force=True)
                try:
                    connection.update_secret(new_token, "token refresh")
                    log.info("Refreshed token on live connection")
                except Exception:
                    # Broker may not support update-secret; reconnect with the new token
                    log.warning("update_secret failed; reconnecting with new token")
                    raise AMQPConnectionError("token refresh requires reconnect")
    finally:
        if connection.is_open:
            try:
                connection.close()
            except Exception:
                pass


def run():
    tokens = TokenProvider()
    attempt = 0
    while True:
        try:
            consume_once(tokens)
            attempt = 0
        except KeyboardInterrupt:
            log.info("Stopping")
            break
        except ProbableAuthenticationError:
            log.warning("Auth rejected by broker; forcing new token")
            tokens.get(force=True)
        except requests.RequestException as e:
            log.error("Token endpoint error: %s", e)
        except (ConnectionClosedByBroker, StreamLostError,
                AMQPConnectionError, ChannelClosedByBroker, AMQPChannelError) as e:
            log.warning("Connection lost: %r", e)
            # 403 ACCESS_REFUSED on an established connection usually means
            # the token expired or lacks scope
            if getattr(e, "reply_code", None) == 403:
                tokens.get(force=True)

        attempt += 1
        delay = min(MAX_BACKOFF_SEC, 2 ** min(attempt, 6)) + random.uniform(0, 1)
        log.info("Reconnecting in %.1fs (attempt %d)", delay, attempt)
        time.sleep(delay)


if __name__ == "__main__":
    run()