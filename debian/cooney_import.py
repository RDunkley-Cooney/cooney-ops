"""
cooney_import.py   (shared import framework for the Debian Python loaders: /opt/cooney-lib/cooney_import.py)

The Python side of C:\\Imports\\Lib\\CooneyImport.psm1: what the loaders have in common, in one place.
Today that is the FeedRun row (dbo.usp_FeedRunWrite) and its rejected rows (dbo.usp_FeedRowExceptionWrite), so the
SpeedGauge (Task 29), PeopleNet (Task 30) and Platform Science (Task 19) loaders show in vFeedRun / vFeedRowException
like the PowerShell imports. Each loader keeps its own Task logging (TaskHeader / TaskDetails / TaskExecutionLog).

    from cooney_import import FeedRunLog
    runs = FeedRunLog(task_number=29, host=HOST, connect=task_connect, mask=mask)
    runs.exception(source_row=12, record_key="T160", field="time", value="?", code="BAD_TIME", text="time not read")
    runs.write("SpeedGauge incidents daily 2026-12-01", source_type="Report", received=40, inserted=38, duplicate=2)

  connect   a function returning a pymssql connection as TaskUser (autocommit); called again after a failure
  counts    must add up: received = inserted + updated + rejected + duplicate + skipped (vFeedRun marks it Failed if not)
  result    Success / NoData / Duplicate / Failed (Failed: leave the counts out, put the reason in detail)

A logging failure never stops a loader: it is printed to stderr, and after 3 failures in a row FeedRun writing is off
for the rest of the run. Rejected rows: at most 500 per item, cleared after each write.
Version 1.0.0 (2026-12-02). Python 3.8+, pymssql.
"""

import hashlib
import os
import socket
import sys
import uuid

VERSION = "1.0.0 (2026-12-02)"
MAX_EXCEPTIONS = 500


def file_sha256(path):
    """SHA-256 of a file (hex), or None."""
    try:
        h = hashlib.sha256()
        with open(path, "rb") as f:
            for block in iter(lambda: f.read(1 << 20), b""):
                h.update(block)
        return h.hexdigest()
    except Exception:
        return None


def text_sha256(text):
    """SHA-256 of a text / bytes payload (hex), e.g. a downloaded report, so a resend shows as the same item."""
    if text is None:
        return None
    if isinstance(text, str):
        text = text.encode("utf-8")
    return hashlib.sha256(text).hexdigest()


class FeedRunLog:
    def __init__(self, task_number, connect, host=None, mask=None, run_group=None):
        self.task_number = int(task_number)
        self.connect = connect
        self.host = host or socket.gethostname()
        self.mask = mask or (lambda t: str(t))
        self.run_group = run_group or str(uuid.uuid4())
        self._conn = None
        self._failures = 0
        self.enabled = True
        self.written = 0
        self._exceptions = []

    # ------------------------------------------------------------------
    def _connection(self):
        if self._conn is None:
            self._conn = self.connect()
        return self._conn

    def _drop(self):
        try:
            if self._conn is not None:
                self._conn.close()
        except Exception:
            pass
        self._conn = None

    def close(self):
        self._drop()

    # ------------------------------------------------------------------
    def exception(self, source_row=None, record_key=None, field=None, value=None, code=None, text=None, line=None):
        """One rejected / skipped source row of the item being processed; written with the next write()."""
        if len(self._exceptions) < MAX_EXCEPTIONS:
            self._exceptions.append((source_row, record_key, field, value, code or "REJECTED", text or "", line))

    def write(self, item, result="Success", detail=None, source_type="Report", started_at=None,
              received=None, inserted=None, updated=None, rejected=None, duplicate=None, skipped=None,
              file_hash=None, size_bytes=None, file_date=None, archive_path=None):
        """One dbo.FeedRun row (+ the rejected rows collected since the last write). Returns the RunID or None."""
        excs, self._exceptions = self._exceptions, []
        if not self.enabled:
            return None

        def n(v):
            return None if v is None else int(v)

        def s(v, size):
            if v is None:
                return None
            v = self.mask(v)
            return v if len(v) <= size else v[:size - 3] + "..."

        try:
            cur = self._connection().cursor()
            cur.execute(
                "EXEC dbo.usp_FeedRunWrite @TaskNumber = %s, @ServerName = %s, @RunGroupID = %s, @SourceType = %s, "
                "@ItemName = %s, @StartedAt = %s, @Result = %s, @Detail = %s, @RowsReceived = %s, @RowsInserted = %s, "
                "@RowsUpdated = %s, @RowsRejected = %s, @RowsDuplicate = %s, @RowsSkipped = %s, @FileHash = %s, "
                "@FileSizeBytes = %s, @FileDate = %s, @ArchivePath = %s",
                (self.task_number, self.host[:100], self.run_group, (source_type or "Report")[:10], s(item, 260),
                 started_at, (result or "Success")[:12], s(detail, 1000), n(received), n(inserted), n(updated),
                 n(rejected), n(duplicate), n(skipped), file_hash, n(size_bytes), file_date, s(archive_path, 400)))
            row = cur.fetchone()
            run_id = row[0] if row else None
            if run_id is not None:
                for e in excs:
                    cur.execute(
                        "EXEC dbo.usp_FeedRowExceptionWrite @RunID = %s, @SourceRow = %s, @RecordKey = %s, @FieldName = %s, "
                        "@OriginalValue = %s, @ErrorCode = %s, @ErrorText = %s, @OriginalLine = %s",
                        (run_id, n(e[0]), s(e[1], 200), s(e[2], 100), s(e[3], 400), s(e[4], 40), s(e[5], 1000), s(e[6], 4000)))
            self._failures = 0
            self.written += 1
            return run_id
        except Exception as ex:
            self._failures += 1
            print("FeedRun row for %s not written: %s" % (item, self.mask(ex)), file=sys.stderr)
            self._drop()
            if self._failures >= 3:
                self.enabled = False
                print("FeedRun writing switched off for the rest of this run (3 failures in a row).", file=sys.stderr)
            return None


def load(task_number, connect, host=None, mask=None):
    """FeedRunLog, or None if this module can't be used (the loader logs a WARNING and carries on)."""
    try:
        return FeedRunLog(task_number, connect, host=host, mask=mask)
    except Exception as e:
        print("cooney_import not usable: %s" % e, file=sys.stderr)
        return None
