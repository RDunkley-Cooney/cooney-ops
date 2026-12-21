#!/usr/bin/env python3
"""
ps_consumer.py  (Task 19)
Platform Science -> RabbitMQ consumer -> CnySQL1 / DBA.dbo.PSRawMessage

Runs on the Debian LAMP server (192.168.64.20) as the systemd service
ps-consumer. Connects to Platform Science's queue, stores every message
as it arrives (raw JSON + message key, event type, routing key, received
time) and acknowledges it only after it is safely in SQL.

Based on the Platform Science handoff (OAuth2 client-credentials token used
as the AMQP password, token refresh, reconnect with backoff, manual acks,
prefetch, poison-message handling). Added here:
  - storage: idempotent insert into dbo.PSRawMessage (the same message
    delivered twice is stored once). SQL Server 2012 cannot read JSON, so
    any parsing into typed tables happens in Python later; this stage keeps
    the raw message.
  - Task logging (Task 19, same Task tables as every other routine):
      One run per day (2026-10-30): Start Task when the service starts and
      at midnight, End Task at midnight and when it stops
      (InsertTaskDetailRecord), so the intranet shows one row per day.
      In the log (InsertTaskExecutionLog): start / connect lines, every
      warning / error, a summary line every LOG_EVERY_MIN minutes only when
      something happened, and a day total at midnight.
      TaskHeader (UpdateTaskHeaderStatus) every STATUS_EVERY_MIN minutes
      with today's totals and OK / WARNING / FAILED, without a log line. A
      TaskHeader that has not been updated for more than 3 x
      STATUS_EVERY_MIN means the service is not running.
  - SIGTERM handling (systemctl stop / restart) so End Task is recorded.
  - queues: inspections int.18, duty status int.1, login int.7 (2026-11-03),
    availability int.8, violations int.2, breadcrumbs int.17 (2026-11-04)
    (all .<client id>), one connection and channel. A queue Platform
    Science hasn't set up yet is skipped and checked again hourly.
  - parsing (ps_parse.py) every PARSE_EVERY_SEC seconds: raw rows of known
    event types -> typed tables (Inspection Create / Update -> PSInspection,
    PSInspectionDefect, PSInspectionRepair; Inspection Repair ->
    PSInspectionRepairEvent). Runs on its own SQL connection;
    a parse problem is logged and never stops messages being received.

  - FeedRun (2026-12-02): one dbo.FeedRun row per day (vFeedRun) at midnight, and one for the part
    of the day when the service stops, through the shared module /opt/cooney-lib/cooney_import.py
    (COONEY_LIB): messages stored (Inserted), already stored (Duplicate), rejected (each in
    FeedRowException with the reason). Without the module the consumer runs as before, with a WARNING.

Requires: Python 3.8+, pip install pika requests pymssql
Configuration: environment variables, normally from /etc/ps-consumer/env
(see env.example). Nothing secret is stored in this file.
"""

import hashlib
import json
import logging
import os
import random
import signal
import socket
import ssl
import sys
import time
from datetime import datetime

import pika
import pymssql
import requests

import ps_parse

# Shared import framework (FeedRun rows, as the PowerShell imports): /opt/cooney-lib, or COONEY_LIB
sys.path.insert(0, os.environ.get("COONEY_LIB", "/opt/cooney-lib"))
try:
    import cooney_import
except ImportError:
    cooney_import = None
RUNS = None                  # cooney_import.FeedRunLog, set in run()
from pika.exceptions import (
    AMQPChannelError,
    AMQPConnectionError,
    ChannelClosedByBroker,
    ConnectionClosedByBroker,
    ProbableAuthenticationError,
    StreamLostError,
)

# --------------------------------------------------------------------------
# Config (environment variables)
# --------------------------------------------------------------------------
TOKEN_URL     = os.environ.get(
    "PS_TOKEN_URL",
    "https://api.telematicsplatform.io/apiservices/identity/v1/oauth/token",
)
CLIENT_ID     = os.environ["PS_CLIENT_ID"]
CLIENT_SECRET = os.environ["PS_CLIENT_SECRET"]
SCOPE         = os.environ.get("PS_SCOPE", "")
AUDIENCE      = os.environ.get("PS_AUDIENCE", "")

AMQP_HOST     = os.environ.get("PS_AMQP_HOST", "burly-teal-centipede.rmq4.cloudamqp.com")
AMQP_PORT     = int(os.environ.get("PS_AMQP_PORT", "5671"))      # amqps
AMQP_VHOST    = os.environ["PS_AMQP_VHOST"]
AMQP_USER     = CLIENT_ID                                        # username = client ID, password = token
QUEUE         = os.environ.get("PS_QUEUE", "") or f"int.18.{CLIENT_ID}"     # inspections
# Every queue consumed: inspections (int.18), duty status (int.1), login (int.7) (2026-11-03),
# availability (int.8), violations (int.2), one-minute breadcrumbs (int.17) (2026-11-04).
# PS_QUEUES (comma-separated) replaces the whole list. A queue Platform Science
# hasn't set up yet is skipped and checked again every QUEUE_RECHECK_MIN.
QUEUES = [q.strip() for q in os.environ.get("PS_QUEUES", "").split(",") if q.strip()] or \
    [QUEUE, f"int.1.{CLIENT_ID}", f"int.7.{CLIENT_ID}", f"int.8.{CLIENT_ID}", f"int.2.{CLIENT_ID}",
     f"int.17.{CLIENT_ID}"]
QUEUE_RECHECK_MIN = int(os.environ.get("QUEUE_RECHECK_MIN", "60"))
QUEUE_NAMES = {"int.18": "inspections", "int.1": "duty status", "int.7": "login",
               "int.8": "availability", "int.2": "violations", "int.17": "breadcrumbs"}

PREFETCH          = int(os.environ.get("PS_PREFETCH", "10"))
HEARTBEAT_SECS    = 30
REFRESH_EARLY_SEC = 120          # refresh the token this long before it expires
MAX_BACKOFF_SEC   = 60

# SQL: data (PSRawMessage) and Task logging, both on CnySQL1 / DBA
SQL_SERVER        = os.environ.get("SQL_SERVER", "CnySQL1")
SQL_PORT          = int(os.environ.get("SQL_PORT", "1433"))
SQL_DATABASE      = os.environ.get("SQL_DATABASE", "DBA")
SQL_USER          = os.environ["SQL_USER"]                       # ps_svc: SELECT, INSERT on PSRawMessage
SQL_PASSWORD      = os.environ["SQL_PASSWORD"]
TASK_SQL_USER     = os.environ.get("TASK_SQL_USER", "TaskUser")
TASK_SQL_PASSWORD = os.environ["TASK_SQL_PASSWORD"]

TASK_NUMBER       = int(os.environ.get("TASK_NUMBER", "19"))
TASK_DESCRIPTION  = "Platform Science Consumer"
STATUS_EVERY_MIN  = int(os.environ.get("STATUS_EVERY_MIN", "15"))    # TaskHeader heartbeat (no log line)
LOG_EVERY_MIN     = int(os.environ.get("LOG_EVERY_MIN", "60"))       # summary line in the log, only if anything happened
DAILY_RUN         = os.environ.get("DAILY_RUN", "1") != "0"          # End Task / Start Task at midnight: one run per day
PARSE_EVERY_SEC   = int(os.environ.get("PARSE_EVERY_SEC", "60"))     # 0 = don't parse (raw only)
PARSE_BATCH_LIVE  = 200                                              # rows per pass while consuming

SERVER_NAME = socket.gethostname()
SERVICE_STARTED = datetime.now()

logging.basicConfig(
    level=logging.INFO,
    format="%(asctime)s %(levelname)s %(name)s: %(message)s",
)
log = logging.getLogger("ps-consumer")
logging.getLogger("pika").setLevel(logging.WARNING)


def local_ip():
    """LAN address used to reach the SQL server (no packets are sent)."""
    try:
        s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        try:
            s.connect((SQL_SERVER, SQL_PORT))
            return s.getsockname()[0]
        finally:
            s.close()
    except Exception:
        return "0.0.0.0"


SERVER_IP = local_ip()


# --------------------------------------------------------------------------
# Stop handling (systemctl stop sends SIGTERM)
# --------------------------------------------------------------------------
class StopRequested(Exception):
    pass


_stop = {"flag": False}


def _on_sigterm(signum, frame):
    _stop["flag"] = True


def check_stop():
    if _stop["flag"]:
        raise StopRequested()


# --------------------------------------------------------------------------
# Task logging (same procedures as the PowerShell routines)
#   InsertTaskDetailRecord(TaskNumber, ServerName, IP, Step, Duration, Description)
#   InsertTaskExecutionLog(TaskNumber, ServerName, IP, Level, Message)
#   UpdateTaskHeaderStatus(@TaskNumber, @Status, @Message, @FileName, @FileDate, @FileCount, @RunStamp)
# A logging failure never stops the consumer: the line still goes to the
# journal, the connection is dropped and retried on the next call.
# --------------------------------------------------------------------------
class TaskLog:
    def __init__(self):
        self._conn = None
        self.warnings = 0      # since the last status line
        self.errors = 0

    def _connection(self):
        if self._conn is None:
            self._conn = pymssql.connect(
                server=SQL_SERVER, port=SQL_PORT, user=TASK_SQL_USER,
                password=TASK_SQL_PASSWORD, database=SQL_DATABASE,
                login_timeout=15, timeout=60, autocommit=True,
                appname="ps_consumer_tasklog",
            )
        return self._conn

    def _exec(self, sql, params):
        try:
            cur = self._connection().cursor()
            cur.execute(sql, params)
            return True
        except Exception as e:
            log.warning("Task logging failed: %s", e)
            try:
                if self._conn is not None:
                    self._conn.close()
            except Exception:
                pass
            self._conn = None
            return False

    def write(self, message, level="INFO"):
        if level == "WARNING":
            self.warnings += 1
            log.warning(message)
        elif level == "ERROR":
            self.errors += 1
            log.error(message)
        else:
            log.info(message)
        msg = message if len(message) <= 4000 else message[:3997] + "..."
        self._exec("EXEC dbo.InsertTaskExecutionLog %s, %s, %s, %s, %s",
                   (TASK_NUMBER, SERVER_NAME, SERVER_IP, level, msg))

    def detail(self, step, duration):
        self._exec("EXEC dbo.InsertTaskDetailRecord %s, %s, %s, %s, %s, %s",
                   (TASK_NUMBER, SERVER_NAME, SERVER_IP, step, duration, TASK_DESCRIPTION))

    def header(self, status, message, last_type, last_time, count, run_stamp):
        if len(message) > 500:
            message = message[:497] + "..."
        ok = self._exec(
            "EXEC dbo.UpdateTaskHeaderStatus @TaskNumber = %s, @Status = %s, @Message = %s, "
            "@FileName = %s, @FileDate = %s, @FileCount = %s, @RunStamp = %s",
            (TASK_NUMBER, status, message, last_type, last_time, count, run_stamp))
        if not ok:
            log.error("Could not update TaskHeader (is there a row for task %s?)", TASK_NUMBER)

    def close(self):
        try:
            if self._conn is not None:
                self._conn.close()
        except Exception:
            pass
        self._conn = None


def format_duration(seconds):
    """hh:mm:ss.cc, same as the PowerShell routines."""
    cs = int(seconds * 100)
    h, rem = divmod(cs, 360000)
    m, rem = divmod(rem, 6000)
    s, c = divmod(rem, 100)
    return "%02d:%02d:%02d.%02d" % (h, m, s, c)


# --------------------------------------------------------------------------
# Counters for the status line
# --------------------------------------------------------------------------
class Stats:
    def __init__(self):
        self.reset()
        self.total_stored = 0
        self.last_type = None
        self.last_time = None

    def reset(self):
        self.received = 0
        self.stored = 0
        self.duplicates = 0
        self.rejected = 0
        self.reconnects = 0
        self.by_type = {}
        self.parse = ps_parse.new_counts()

    def busy(self):
        return (self.received or self.reconnects or self.rejected
                or any(self.parse.get(k, 0) for k in self.parse))

    def add(self, other):
        """Adds another window's counts into this one (hour -> day)."""
        self.received += other.received
        self.stored += other.stored
        self.duplicates += other.duplicates
        self.rejected += other.rejected
        self.reconnects += other.reconnects
        for k, v in other.by_type.items():
            self.by_type[k] = self.by_type.get(k, 0) + v
        for k, v in other.parse.items():
            self.parse[k] = self.parse.get(k, 0) + v

    def copy(self):
        c = Stats()
        c.add(self)
        c.total_stored, c.last_type, c.last_time = self.total_stored, self.last_type, self.last_time
        return c


# --------------------------------------------------------------------------
# Storage: dbo.PSRawMessage on CnySQL1 / DBA
# --------------------------------------------------------------------------
class StorageUnavailable(Exception):
    """SQL write failed - message was put back on the queue."""


class Store:
    EXISTS_SQL = "SELECT COUNT(*) FROM dbo.PSRawMessage WHERE MessageKey = %s"
    INSERT_SQL = (
        "INSERT INTO dbo.PSRawMessage "
        "(MessageKey, MessageID, EventType, RoutingKey, Exchange, Redelivered, ReceivedAt, PayloadBytes, Payload) "
        "VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s)"
    )

    def __init__(self):
        self._conn = None

    def _connection(self):
        if self._conn is None:
            self._conn = pymssql.connect(
                server=SQL_SERVER, port=SQL_PORT, user=SQL_USER,
                password=SQL_PASSWORD, database=SQL_DATABASE,
                login_timeout=15, timeout=60, autocommit=True,
                appname="ps_consumer",
            )
        return self._conn

    def save(self, key, message_id, event_type, routing_key, exchange,
             redelivered, received_at, body_text, body_len):
        """Returns True if inserted, False if the key was already stored."""
        try:
            cur = self._connection().cursor()
            cur.execute(self.EXISTS_SQL, (key,))
            row = cur.fetchone()
            if row and row[0] > 0:
                return False
            cur.execute(self.INSERT_SQL, (
                key, message_id, event_type, routing_key, exchange,
                1 if redelivered else 0, received_at, body_len, body_text))
            return True
        except pymssql.IntegrityError:
            # Unique index on MessageKey: stored a moment ago -> duplicate
            return False
        except Exception:
            self.close()
            raise

    def close(self):
        try:
            if self._conn is not None:
                self._conn.close()
        except Exception:
            pass
        self._conn = None


# --------------------------------------------------------------------------
# OAuth token handling (as in the handoff)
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
        resp = self._session.post(TOKEN_URL, data=data,
                                  auth=(CLIENT_ID, CLIENT_SECRET), timeout=15)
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
# Message handling
# --------------------------------------------------------------------------
class PermanentMessageError(Exception):
    """Message can never be processed (bad payload) - don't requeue."""


def first_value(payload, *names):
    if not isinstance(payload, dict):
        return None
    for n in names:
        v = payload.get(n)
        if v not in (None, ""):
            return str(v)
    return None


def message_fields(body, properties, method):
    """Parse one delivery into the PSRawMessage columns."""
    try:
        text = body.decode("utf-8")
    except UnicodeDecodeError as e:
        raise PermanentMessageError("Body is not UTF-8: %s" % e) from e
    try:
        payload = json.loads(text)
    except json.JSONDecodeError as e:
        raise PermanentMessageError("Invalid JSON: %s" % e) from e

    message_id = (properties.message_id if properties is not None else None) or \
        first_value(payload, "id", "messageId", "message_id", "eventId", "event_id")
    event_type = (properties.type if properties is not None else None) or \
        first_value(payload, "type", "eventType", "event_type", "messageType")
    # Same message delivered twice -> same key. Type is part of the key
    # (Platform Science's samples reuse one id for Create and Update).
    # No ID -> hash of the body.
    key = ("%s|%s" % (message_id, event_type or "")) if message_id else ("sha256:" + hashlib.sha256(body).hexdigest())
    return {
        "key": key[:200],
        "message_id": message_id[:100] if message_id else None,
        "event_type": event_type[:100] if event_type else None,
        "routing_key": (method.routing_key or "")[:255] if method is not None else None,
        "exchange": (method.exchange or "")[:255] if method is not None else None,
        "redelivered": bool(getattr(method, "redelivered", False)),
        "text": text,
        "length": len(body),
    }


def make_on_message(store, tasklog, stats):
    def on_message(channel, method, properties, body):
        stats.received += 1
        try:
            f = message_fields(body, properties, method)
        except PermanentMessageError as e:
            stats.rejected += 1
            tasklog.write("Rejected message (not requeued): %s. First 200 bytes: %r" % (e, body[:200]), "WARNING")
            if RUNS is not None:
                RUNS.exception(record_key=(method.routing_key or "")[:100] if method is not None else None,
                               field="body", value=repr(body[:200]), code="BAD_MESSAGE", text=str(e))
            # Goes to the dead-letter queue if Platform Science configured one
            channel.basic_nack(delivery_tag=method.delivery_tag, requeue=False)
            return

        received_at = datetime.now()
        try:
            inserted = store.save(f["key"], f["message_id"], f["event_type"], f["routing_key"],
                                  f["exchange"], f["redelivered"], received_at, f["text"], f["length"])
        except Exception as e:
            # SQL down: put the message back and drop the connection so the
            # main loop backs off instead of spinning on redeliveries.
            channel.basic_nack(delivery_tag=method.delivery_tag, requeue=True)
            raise StorageUnavailable(str(e)) from e

        channel.basic_ack(delivery_tag=method.delivery_tag)
        if inserted:
            stats.stored += 1
            stats.total_stored += 1
        else:
            stats.duplicates += 1
        t = f["event_type"] or "(no type)"
        stats.by_type[t] = stats.by_type.get(t, 0) + 1
        stats.last_type = t
        stats.last_time = received_at
    return on_message


# --------------------------------------------------------------------------
# TaskHeader every STATUS_EVERY_MIN, summary line every LOG_EVERY_MIN (if busy),
# one run per day
# --------------------------------------------------------------------------
class Reporter:
    def __init__(self, tasklog, stats, run_stamp):
        self.tasklog = tasklog
        self.stats = stats                  # current log window (counted by the message handler)
        self.day = Stats()                  # today, without the current window
        self.run_stamp = run_stamp          # start of today's run
        self.run_start = time.time()
        self.run_date = datetime.now().date()
        self.next_at = time.time() + STATUS_EVERY_MIN * 60
        self.next_log = time.time() + LOG_EVERY_MIN * 60
        self.warn_total = 0                 # since the last header update
        self.err_total = 0
        self.connected = False
        self.parser = ps_parse.Parser(self._parse_connect, tasklog.write) if PARSE_EVERY_SEC > 0 else None
        self.next_parse = time.time()

    def due(self):
        return (time.time() >= self.next_at or time.time() >= self.next_log
                or (DAILY_RUN and datetime.now().date() != self.run_date))

    @staticmethod
    def _parse_connect():
        return pymssql.connect(
            server=SQL_SERVER, port=SQL_PORT, user=SQL_USER, password=SQL_PASSWORD,
            database=SQL_DATABASE, login_timeout=15, timeout=120, autocommit=False,
            appname="ps_parse")

    def maybe_parse(self):
        """Every PARSE_EVERY_SEC: parse waiting raw rows into the typed tables.
        A failure here is logged and retried next time; it never stops consuming."""
        if self.parser is None or time.time() < self.next_parse:
            return
        self.next_parse = time.time() + PARSE_EVERY_SEC
        try:
            c = self.parser.run_batch(PARSE_BATCH_LIVE)
        except Exception as e:
            self.tasklog.write("Parsing paused, SQL error: %s" % e, "ERROR")
            return
        for k in c:
            self.stats.parse[k] = self.stats.parse.get(k, 0) + c[k]
        if sum(c[k] for k in ps_parse.WORK_COUNTERS) >= PARSE_BATCH_LIVE:
            self.next_parse = time.time() + 1      # backlog: keep going

    def close(self):
        if self.parser is not None:
            self.parser.close()

    @staticmethod
    def _counts(s):
        types = ", ".join("%s %d" % (k.replace("com.mobility.transportation.apiservices.", ""), v)
                          for k, v in sorted(s.by_type.items())) or "none"
        return ("%d received, %d stored, %d duplicate, %d rejected, %d reconnect(s). By type: %s. "
                "Parsed: %d new inspection(s), %d updated, %d defect row(s), %d repair event(s), "
                "%d duty status, %d annotation(s), %d login event(s), %d availability, %d violation event(s), "
                "%d breadcrumb(s), "
                "%d already loaded, %d parse error(s)."
                % (s.received, s.stored, s.duplicates, s.rejected, s.reconnects, types,
                   s.parse.get("inspections", 0), s.parse.get("updated", 0), s.parse.get("defects", 0),
                   s.parse.get("repairs", 0), s.parse.get("duty", 0), s.parse.get("annotations", 0),
                   s.parse.get("logins", 0), s.parse.get("availability", 0), s.parse.get("violations", 0),
                   s.parse.get("positions", 0),
                   s.parse.get("already", 0), s.parse.get("errors", 0)))

    def _today(self):
        t = self.day.copy()
        t.add(self.stats)
        return t

    def _close_window(self, write_line):
        """Ends the current log window: optional summary line, counts into today."""
        if write_line and self.stats.busy():
            self.tasklog.write("Last %d min: %s" % (LOG_EVERY_MIN, self._counts(self.stats)))
        self.day.add(self.stats)
        self.stats.reset()
        self.next_log = time.time() + LOG_EVERY_MIN * 60

    def _header(self, final=False):
        t = self.tasklog
        self.warn_total += t.warnings
        self.err_total += t.errors
        t.warnings = 0
        t.errors = 0
        msg = "Today: " + self._counts(self._today())
        if final:
            status = "STOPPED"
            msg = "Stopped. " + msg
        elif self.err_total > 0 or not self.connected:
            status = "FAILED"
            if not self.connected:
                msg += " NOT connected to Platform Science."
        elif self.warn_total > 0:
            status = "WARNING"
        else:
            status = "OK"
        s = self.stats
        # RunStamp is what UpdateTaskHeaderStatus stores as TaskHeader.LastChecked, the
        # health signal the intranet reads: send the time of THIS update (2026-11-02; it
        # was the run start, so LastChecked stayed at midnight all day).
        t.header(status, msg, s.last_type, s.last_time, self.day.stored + s.stored, datetime.now())
        log.info("Status: %s", status)
        self.warn_total = 0
        self.err_total = 0
        self.next_at = time.time() + STATUS_EVERY_MIN * 60

    def _feed_run(self, partial=False):
        """2026-12-02: one dbo.FeedRun row for the day (or the part of it until the service stopped)."""
        if RUNS is None:
            return
        s = self.day
        received = s.stored + s.duplicates + s.rejected
        item = "Platform Science messages %s" % self.run_date.isoformat()
        if partial:
            item += " (to %s, service stopped)" % datetime.now().strftime("%H:%M")
        types = ", ".join("%s %d" % (k.replace("com.mobility.transportation.apiservices.", ""), v)
                          for k, v in sorted(s.by_type.items())) or "none"
        RUNS.write(item, result="Success" if received else "NoData", source_type="Queue", started_at=self.run_stamp,
                   detail="By type: %s. %d reconnect(s)." % (types, s.reconnects),
                   received=received, inserted=s.stored, updated=0, rejected=s.rejected, duplicate=s.duplicates, skipped=0)

    def _new_day(self):
        """Midnight: day total, End Task, Start Task. The intranet shows one run per day."""
        self._close_window(True)
        self.tasklog.write("Day total %s: %s" % (self.run_date.isoformat(), self._counts(self.day)))
        self._feed_run()
        self._header()
        duration = format_duration(time.time() - self.run_start)
        self.tasklog.detail("End Task", duration)
        self.run_start = time.time()
        self.run_stamp = datetime.now()
        self.run_date = self.run_stamp.date()
        self.day = Stats()
        self.tasklog.detail("Start Task", "0")
        self.tasklog.write("===== %s (Task %d) on %s: new day %s (service running since %s) ====="
                           % (TASK_DESCRIPTION, TASK_NUMBER, SERVER_NAME, self.run_date.isoformat(),
                              SERVICE_STARTED.strftime("%Y-%m-%d %H:%M")))

    def report(self, final=False):
        """Called when due(): new day, summary line and / or header, whichever is due."""
        if final:
            self._close_window(True)
            self.tasklog.write("Stopping. Today: " + self._counts(self.day))
            self._feed_run(partial=True)
            self._header(final=True)
            return
        if DAILY_RUN and datetime.now().date() != self.run_date:
            self._new_day()
            return
        if time.time() >= self.next_log:
            self._close_window(True)
        if time.time() >= self.next_at:
            self._header()

    def run_duration(self):
        return format_duration(time.time() - self.run_start)


# --------------------------------------------------------------------------
# Connection / consume loop with reconnect
# --------------------------------------------------------------------------
def build_params(token):
    ssl_ctx = ssl.create_default_context()  # verifies the broker's certificate
    return pika.ConnectionParameters(
        host=AMQP_HOST,
        port=AMQP_PORT,
        virtual_host=AMQP_VHOST,
        credentials=pika.PlainCredentials(AMQP_USER, token),
        ssl_options=pika.SSLOptions(ssl_ctx, server_hostname=AMQP_HOST),
        heartbeat=HEARTBEAT_SECS,
        blocked_connection_timeout=300,
        connection_attempts=1,  # retries are handled in run()
    )


def queue_label(name):
    base = ".".join(name.split(".")[:2])
    return "%s (%s)" % (name, QUEUE_NAMES.get(base, "queue"))


_missing_logged = {}


def attach_queues(connection, channel, on_message, reporter, consuming):
    """Starts consuming every queue in QUEUES not consumed yet. Each queue is
    checked on its own throw-away channel first: a passive declare of a queue
    that doesn't exist makes the broker close that channel (404), which must not
    take the consuming channel down with it. A missing queue is logged once a
    day as INFO (Platform Science hasn't set it up yet) and checked again later."""
    for name in QUEUES:
        if name in consuming:
            continue
        probe = connection.channel()
        try:
            # passive=True: the queue belongs to Platform Science; don't create it
            q = probe.queue_declare(queue=name, passive=True)
        except ChannelClosedByBroker as e:
            if getattr(e, "reply_code", None) not in (404, 403):
                raise
            today = datetime.now().date()
            if _missing_logged.get(name) != today:
                _missing_logged[name] = today
                reporter.tasklog.write(
                    "Queue %s not available yet (%s %s); skipped, checked again every %d min. "
                    "Platform Science sets it up during onboarding."
                    % (queue_label(name), e.reply_code, e.reply_text, QUEUE_RECHECK_MIN))
            continue
        finally:
            try:
                if probe.is_open:
                    probe.close()
            except Exception:
                pass
        channel.basic_consume(queue=name, on_message_callback=on_message, auto_ack=False)
        consuming.add(name)
        _missing_logged.pop(name, None)
        reporter.tasklog.write("Connected to %s, queue %s, %s message(s) waiting"
                               % (AMQP_HOST, queue_label(name), q.method.message_count))


def consume_once(tokens, on_message, reporter):
    """Connect, consume until something breaks. Raises on failure."""
    connection = pika.BlockingConnection(build_params(tokens.get()))
    try:
        channel = connection.channel()
        channel.basic_qos(prefetch_count=PREFETCH)
        consuming = set()
        attach_queues(connection, channel, on_message, reporter, consuming)
        if not consuming:
            raise AMQPChannelError("none of the queues exist: %s" % ", ".join(QUEUES))
        reporter.connected = True
        reporter._header()     # status right away, so LastChecked doesn't wait 15 min after a (re)start
        next_queue_check = time.time() + QUEUE_RECHECK_MIN * 60
        # Drive the loop here (not start_consuming) so token refresh, the
        # status line and the stop check run on the same thread - pika is
        # not thread-safe.
        while True:
            connection.process_data_events(time_limit=1)
            check_stop()
            reporter.maybe_parse()
            if reporter.due():
                reporter.report()
            if len(consuming) < len(QUEUES) and time.time() >= next_queue_check:
                attach_queues(connection, channel, on_message, reporter, consuming)
                next_queue_check = time.time() + QUEUE_RECHECK_MIN * 60
            if tokens.needs_refresh():
                new_token = tokens.get(force=True)
                try:
                    connection.update_secret(new_token, "token refresh")
                    log.info("Refreshed token on live connection")
                except Exception:
                    log.warning("update_secret failed; reconnecting with new token")
                    raise AMQPConnectionError("token refresh requires reconnect")
    finally:
        reporter.connected = False
        if connection.is_open:
            try:
                connection.close()
            except Exception:
                pass


def sleep_with_status(seconds, reporter):
    end = time.time() + seconds
    while time.time() < end:
        check_stop()
        reporter.maybe_parse()
        if reporter.due():
            reporter.report()
        time.sleep(min(1.0, max(0.0, end - time.time())))


def run():
    signal.signal(signal.SIGTERM, _on_sigterm)
    tasklog = TaskLog()
    stats = Stats()
    store = Store()
    tokens = TokenProvider()
    global SERVICE_STARTED
    run_stamp = datetime.now()
    SERVICE_STARTED = run_stamp
    global RUNS
    if cooney_import is not None:
        RUNS = cooney_import.load(TASK_NUMBER, lambda: pymssql.connect(
            server=SQL_SERVER, port=SQL_PORT, user=TASK_SQL_USER, password=TASK_SQL_PASSWORD, database=SQL_DATABASE,
            login_timeout=15, timeout=60, autocommit=True, appname="ps_consumer_feedrun"), host=SERVER_NAME)
    reporter = Reporter(tasklog, stats, run_stamp)
    on_message = make_on_message(store, tasklog, stats)

    tasklog.detail("Start Task", "0")
    tasklog.write("===== %s (Task %d) started on %s (%s) =====" % (TASK_DESCRIPTION, TASK_NUMBER, SERVER_NAME, SERVER_IP))
    tasklog.write("Queues %s on %s:%d vhost %s; storing to %s/%s.dbo.PSRawMessage; parsing every %s; status every %d min"
                  % (", ".join(QUEUES), AMQP_HOST, AMQP_PORT, AMQP_VHOST, SQL_SERVER, SQL_DATABASE,
                     ("%d s" % PARSE_EVERY_SEC) if PARSE_EVERY_SEC > 0 else "off", STATUS_EVERY_MIN)
                  + "; summary line every %d min when busy; %s" % (LOG_EVERY_MIN, "new run daily" if DAILY_RUN else "one run"))
    if RUNS is None:
        tasklog.write("cooney_import.py not found in %s: no FeedRun rows (copy it there, see DEPLOY_NOTES)"
                      % os.environ.get("COONEY_LIB", "/opt/cooney-lib"), "WARNING")

    attempt = 0
    try:
        while True:
            try:
                consume_once(tokens, on_message, reporter)
                attempt = 0
            except (StopRequested, KeyboardInterrupt):
                break
            except ProbableAuthenticationError:
                tasklog.write("Login rejected by Platform Science broker; getting a new token", "WARNING")
                try:
                    tokens.get(force=True)
                except requests.RequestException as e:
                    tasklog.write("Token endpoint error: %s" % e, "ERROR")
            except requests.RequestException as e:
                tasklog.write("Token endpoint error: %s" % e, "ERROR")
            except StorageUnavailable as e:
                tasklog.write("SQL write failed, message put back on the queue: %s" % e, "ERROR")
            except (ConnectionClosedByBroker, StreamLostError,
                    AMQPConnectionError, ChannelClosedByBroker, AMQPChannelError) as e:
                stats.reconnects += 1
                tasklog.write("Connection lost: %r" % (e,), "WARNING")
                # 403 ACCESS_REFUSED usually means the token expired or lacks scope
                if getattr(e, "reply_code", None) == 403:
                    try:
                        tokens.get(force=True)
                    except requests.RequestException as e2:
                        tasklog.write("Token endpoint error: %s" % e2, "ERROR")
            except Exception as e:
                tasklog.write("Unexpected error: %r" % (e,), "ERROR")

            attempt += 1
            delay = min(MAX_BACKOFF_SEC, 2 ** min(attempt, 6)) + random.uniform(0, 1)
            log.info("Reconnecting in %.1fs (attempt %d)", delay, attempt)
            try:
                sleep_with_status(delay, reporter)
            except (StopRequested, KeyboardInterrupt):
                break
    finally:
        reporter.report(final=True)
        duration = reporter.run_duration()
        tasklog.detail("End Task", duration)
        tasklog.write("===== %s stopped (service ran since %s) ====="
                      % (TASK_DESCRIPTION, SERVICE_STARTED.strftime("%Y-%m-%d %H:%M")))
        store.close()
        reporter.close()
        tasklog.close()
        if RUNS is not None:
            RUNS.close()


if __name__ == "__main__":
    run()
