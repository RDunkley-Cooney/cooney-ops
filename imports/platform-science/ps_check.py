#!/usr/bin/env python3
"""
ps_check.py -- connection check for ps_consumer.py (run before the first start).

Tests, in order, and prints PASS / FAIL for each:
  1. Platform Science token     (HTTPS 443 to the token URL, client ID + secret)
  2. Platform Science queue     (AMQPS 5671, vhost, queue exists; shows how many
                                 messages are waiting and how many consumers are
                                 already attached)
  3. SQL data login             (SQL_USER on CnySQL1 / DBA, can read PSRawMessage)
  4. SQL Task logging           (TASK_SQL_USER can write to TaskExecutionLog --
                                 writes ONE INFO line "ps_check connection test")

Nothing is taken off the queue (the queue is only looked up, never consumed)
and nothing is written to PSRawMessage.

Run as the service user with the same settings the service uses:
  sudo -u psconsumer bash -c 'set -a; . /etc/ps-consumer/env; set +a; /opt/ps-consumer/venv/bin/python /opt/ps-consumer/ps_check.py'
"""

import os
import socket
import sys

failures = 0


def result(name, ok, detail):
    global failures
    if not ok:
        failures += 1
    print("%-28s %s  %s" % (name, "PASS" if ok else "FAIL", detail))


def need(var):
    v = os.environ.get(var, "")
    if not v:
        result("Setting " + var, False, "not set in /etc/ps-consumer/env")
    return v


for v in ("PS_CLIENT_ID", "PS_CLIENT_SECRET", "PS_AMQP_VHOST", "SQL_USER", "SQL_PASSWORD", "TASK_SQL_PASSWORD"):
    need(v)
if failures:
    print("\nFill in the missing settings first.")
    sys.exit(1)

# Import after the settings check so a missing package is reported clearly.
try:
    import pika
    import pika.exceptions
    import pymssql
    import requests
    import ssl
except ImportError as e:
    print("Python package missing: %s  (run: /opt/ps-consumer/venv/bin/pip install pika requests pymssql)" % e)
    sys.exit(1)

TOKEN_URL = os.environ.get("PS_TOKEN_URL", "https://api.telematicsplatform.io/apiservices/identity/v1/oauth/token")
CLIENT_ID = os.environ["PS_CLIENT_ID"]
AMQP_HOST = os.environ.get("PS_AMQP_HOST", "burly-teal-centipede.rmq4.cloudamqp.com")
AMQP_PORT = int(os.environ.get("PS_AMQP_PORT", "5671"))
QUEUE = os.environ.get("PS_QUEUE", "") or "int.18.%s" % CLIENT_ID
QUEUES = [q.strip() for q in os.environ.get("PS_QUEUES", "").split(",") if q.strip()] or \
    [QUEUE, "int.1.%s" % CLIENT_ID, "int.7.%s" % CLIENT_ID,       # inspections, duty status, login,
     "int.8.%s" % CLIENT_ID, "int.2.%s" % CLIENT_ID,               # availability, violations,
     "int.17.%s" % CLIENT_ID]                                       # one-minute breadcrumbs
SQL_SERVER = os.environ.get("SQL_SERVER", "CnySQL1")
SQL_PORT = int(os.environ.get("SQL_PORT", "1433"))
SQL_DATABASE = os.environ.get("SQL_DATABASE", "DBA")
TASK_NUMBER = int(os.environ.get("TASK_NUMBER", "19"))

# --- 1. Token -------------------------------------------------------------
token = None
try:
    data = {"grant_type": "client_credentials"}
    if os.environ.get("PS_SCOPE"):
        data["scope"] = os.environ["PS_SCOPE"]
    if os.environ.get("PS_AUDIENCE"):
        data["audience"] = os.environ["PS_AUDIENCE"]
    r = requests.post(TOKEN_URL, data=data, auth=(CLIENT_ID, os.environ["PS_CLIENT_SECRET"]), timeout=15)
    if r.status_code != 200:
        result("1 Platform Science token", False, "HTTP %s: %s" % (r.status_code, r.text[:200]))
    else:
        token = r.json()["access_token"]
        result("1 Platform Science token", True, "token received, expires in %ss" % r.json().get("expires_in"))
except Exception as e:
    result("1 Platform Science token", False, "%s  (check outbound HTTPS 443 and the client ID / secret)" % e)

# --- 2. Queue -------------------------------------------------------------
if token:
    try:
        ctx = ssl.create_default_context()
        params = pika.ConnectionParameters(
            host=AMQP_HOST, port=AMQP_PORT, virtual_host=os.environ["PS_AMQP_VHOST"],
            credentials=pika.PlainCredentials(CLIENT_ID, token),
            ssl_options=pika.SSLOptions(ctx, server_hostname=AMQP_HOST),
            heartbeat=30, connection_attempts=1, socket_timeout=15)
        conn = pika.BlockingConnection(params)
        try:
            for i, name in enumerate(QUEUES):
                label = "2%s Platform Science queue" % "abcdefgh"[i]
                try:
                    # own channel per queue: a missing queue closes the channel it was declared on
                    q = conn.channel().queue_declare(queue=name, passive=True)
                except pika.exceptions.ChannelClosedByBroker as e:
                    # the inspections queue must exist; the others may not be set up yet
                    if i > 0 and e.reply_code == 404:
                        print("%-28s %s  %s" % (label, "WAIT", "queue %s does not exist yet: Platform Science "
                                                "sets it up at onboarding; the service skips it until then" % name))
                    else:
                        result(label, False, "queue %s: %s %s" % (name, e.reply_code, e.reply_text))
                    continue
                n, c = q.method.message_count, q.method.consumer_count
                extra = ""
                if c:
                    extra = "  NOTE: %d consumer(s) already attached - messages are shared between them" % c
                result(label, True, "queue %s: %d message(s) waiting%s" % (name, n, extra))
        finally:
            conn.close()
    except Exception as e:
        result("2 Platform Science queue", False,
               "%r  (check outbound 5671 to %s, the vhost and queue name)" % (e, AMQP_HOST))
else:
    result("2 Platform Science queue", False, "skipped - no token")

# --- 3. SQL data login ----------------------------------------------------
try:
    socket.create_connection((SQL_SERVER, SQL_PORT), timeout=10).close()
    conn = pymssql.connect(server=SQL_SERVER, port=SQL_PORT, user=os.environ["SQL_USER"],
                           password=os.environ["SQL_PASSWORD"], database=SQL_DATABASE, login_timeout=15)
    try:
        cur = conn.cursor()
        cur.execute("SELECT COUNT(*) FROM dbo.PSRawMessage")
        result("3 SQL data login", True, "%s on %s/%s: PSRawMessage has %d row(s)"
               % (os.environ["SQL_USER"], SQL_SERVER, SQL_DATABASE, cur.fetchone()[0]))
    finally:
        conn.close()
except Exception as e:
    result("3 SQL data login", False,
           "%s  (check port %d to %s, sql/01 and sql/02 were run, the password)" % (e, SQL_PORT, SQL_SERVER))

# --- 4. Task logging --------------------------------------------------------
try:
    conn = pymssql.connect(server=SQL_SERVER, port=SQL_PORT, user=os.environ.get("TASK_SQL_USER", "TaskUser"),
                           password=os.environ["TASK_SQL_PASSWORD"], database=SQL_DATABASE,
                           login_timeout=15, autocommit=True)
    try:
        cur = conn.cursor()
        cur.execute("EXEC dbo.InsertTaskExecutionLog %s, %s, %s, %s, %s",
                    (TASK_NUMBER, socket.gethostname(), "0.0.0.0", "INFO", "ps_check connection test"))
        result("4 SQL Task logging", True, "test line written to TaskExecutionLog for task %d" % TASK_NUMBER)
    finally:
        conn.close()
except Exception as e:
    result("4 SQL Task logging", False, "%s  (check the TaskUser password)" % e)

print()
if failures:
    print("%d check(s) failed - fix those before starting the service." % failures)
    sys.exit(1)
print("All checks passed - ready to start the service.")
