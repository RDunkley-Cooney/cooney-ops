# Shared import framework for the Debian loaders: cooney_import.py (2026-12-02)

The Python side of `CooneyImport.psm1`. The three Debian loaders now write **dbo.FeedRun** rows (and their rejected
rows in **dbo.FeedRowException**) like the PowerShell imports, so they show in `vFeedRun` / `vFeedRowException`.
Each loader keeps its own Task logging (TaskHeader, TaskDetails, TaskExecutionLog), unchanged.

## What each loader writes

| Loader | When | ItemName | Counted in |
|---|---|---|---|
| SpeedGauge (Task 29, `sg_loader.py`) | each report loaded | `SpeedGauge driver-incident daily 2026-12-01 group 123` | report rows: incidents new = Inserted, already stored = Duplicate, rows without vehicle / time = Skipped; truck summaries / driver trends = Inserted (the period is replaced). A report that couldn't be fetched or loaded = Failed. SHA-256 of the CSV. |
| PeopleNet (Task 30, `pnet_oi_loader.py`) | first run after midnight, one row per feed for yesterday | `PeopleNet performx 2026-12-01` | packets: parsed = Inserted, parse failed = Rejected (each in FeedRowException as `PARSE_FAILED` with its packet id), stored without parsing = Skipped. Rows parsed in the Detail. |
| Platform Science (Task 19, `ps_consumer.py`) | at midnight (the day), and when the service stops (the part of the day so far) | `Platform Science messages 2026-12-01` | messages: stored = Inserted, already stored = Duplicate, rejected = Rejected (each in FeedRowException as `BAD_MESSAGE` with the reason). Messages by type in the Detail. |

SourceType is `Report` / `API` / `Queue`. These rows have no ExpectID in `vFeedRun` (the register matches File items
only); the expected-delivery checks for these feeds stay as they are (SGReport / Data kinds).

## Files

| File | Where on the Debian server |
|---|---|
| `imports/lib/cooney_import.py` | `/opt/cooney-lib/cooney_import.py` (one copy for all three) |
| `imports/speedgauge/sg_loader.py` | `/opt/speedgauge/` |
| `imports/pnet-oi/pnet_oi_loader.py` | `/opt/pnet-oi/` (also has the 2026-12-02 code -1 change) |
| `imports/platform-science/ps_consumer.py` | `/opt/ps-consumer/` |

## Deploy (Debian, from the folder you copied the zip to)

```bash
sudo mkdir -p /opt/cooney-lib
sudo cp cooney_import.py /opt/cooney-lib/
sudo chmod 755 /opt/cooney-lib && sudo chmod 644 /opt/cooney-lib/cooney_import.py

sudo cp sg_loader.py /opt/speedgauge/
sudo cp pnet_oi_loader.py /opt/pnet-oi/
sudo cp ps_consumer.py /opt/ps-consumer/
sudo chown root:psconsumer /opt/ps-consumer/ps_consumer.py && sudo chmod 640 /opt/ps-consumer/ps_consumer.py
sudo systemctl restart ps-consumer        # the consumer is a service; the other two are timer runs, nothing to restart
```

- No settings to change: the loaders look in `/opt/cooney-lib` (or `COONEY_LIB` in their env file).
- TaskUser already has EXECUTE on `usp_FeedRunWrite` / `usp_FeedRowExceptionWrite` (scripts 04 / 05).
- If the module is missing, each loader runs exactly as before and logs one WARNING:
  `cooney_import.py not found in /opt/cooney-lib: no FeedRun rows`.
- If the SpeedGauge or PeopleNet folder permissions are locked down like the consumer's, give the files the same
  owner / mode as the old ones.

## Check

```sql
SELECT TOP 20 * FROM dbo.vFeedRun WHERE TaskNumber IN (19, 29, 30) ORDER BY RunID DESC;
```
- SpeedGauge: rows appear at the next report check (`REPORT_HOURS`).
- PeopleNet: the first run after midnight.
- Platform Science: one row right away when the service restarts (the part of today before the restart), then one
  at midnight.

## Tested here
- All three compile (Python 3); the FeedRun calls were run against a stand-in SQL connection:
  SpeedGauge report row + a skipped-row exception; PeopleNet day rows for 3 feeds (a failed packet -> Rejected +
  `PARSE_FAILED`, a feed with no packets -> NoData); Platform Science partial-day row + a `BAD_MESSAGE` exception.
- Not run against SQL Server or the live services.
