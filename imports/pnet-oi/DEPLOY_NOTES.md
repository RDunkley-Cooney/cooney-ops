# PeopleNet Open Interface loader (Task 30) - Deploy Notes

Pulls three PeopleNet (PFM) Open Interface packet feeds into CnySQL1 / DBA every 15 minutes, from the Debian server
(192.168.64.20):

| Feed | PeopleNet call | Goes to |
|---|---|---|
| `performx` | `oi_pnet_get_performx.dll?compat_level=3` | `PNetPerformX` (+ `vPNetPerformX` in plain units), `PNetPerformXParams` |
| `dispatch_events` | `oi_pnet_dispatch_events.dll` | `PNetDispatchEvent` (only has data if Automated Workflow dispatches are sent to the trucks) |
| `alarms` | `OpenInterface/OpenInterface.asmx/OpenInterfaceAccess` (Alarms / GetNewAlarms) | `PNetAlarm` (+ `vPNetAlarm`), `PNetAlarmType` |

Every packet is also kept as received (`PNetOIRawPacket`), so nothing is lost and a packet can be re-parsed.
`pnet_dispatch_status` isn't called: it asks about one dispatch or truck at a time, and the events feed already
carries every trip start / end and stop approach / arrive / depart (and late) event.

## Files

| File | Run where | What |
|---|---|---|
| `sql/01_PNetOI_Tables.sql` | CnySQL1 / DBA (admin) | feed state, raw packets, status view, purge, grants |
| `sql/02_TaskHeader_Row_PNetOI.sql` | CnySQL1 / DBA | TaskHeader row 30 (stops if 30 is taken) |
| `sql/03_PNetPerformX_Tables.sql` | CnySQL1 / DBA (admin) | PerformX tables, field list (from PeopleNet's doc), `vPNetPerformX` |
| `sql/04_PNetDispatchEvent_Table.sql` | CnySQL1 / DBA (admin) | dispatch events table |
| `sql/05_PNetAlarm_Table.sql` | CnySQL1 / DBA (admin) | alarms table, alarm types, `vPNetAlarm` |
| `sql/06_PNetDispatchEvent_Stops_View.sql` | CnySQL1 / DBA (admin) | stop numbers for events already loaded, `vPNetDispatchEvent` (TMW leg / stop / order) |
| `sql/07_PNetStopVisit_View.sql` | CnySQL1 / DBA (admin) | `vPNetStopVisit`: one row per TMW stop, PeopleNet arrive / depart vs TMW and the appointment |
| `sql/08_PNetFuelFill_EventLookups.sql` | CnySQL1 / DBA (admin) | `vPNetFuelFill` (fill-ups from the tank level vs `FuelDetail`), `PNetTruckTank`, dispatch event type / reason lookups |
| `pnet_oi_loader.py`, `pnet_oi_check.py` | Debian `/opt/pnet-oi/` | loader and check |
| `debian/pnet-oi-loader.service`, `.timer` | Debian `/etc/systemd/system/` | every 15 minutes |
| `debian/env.example` | Debian `/etc/pnet-oi/env` | settings, including the PeopleNet password |

All SQL is safe to re-run (03 adds the compat_level 3 columns to an existing `PNetPerformX` and refreshes the field list).

## Deploy

1. **SQL (CnySQL1):** run 01 to 08.
2. **Debian** - copy the zip's contents to `/root/pnet-oi` with WinSCP, then:
   ```bash
   cd /root/pnet-oi
   sudo useradd --system --no-create-home --shell /usr/sbin/nologin pnetoi     # "already exists" is fine
   sudo mkdir -p /opt/pnet-oi /etc/pnet-oi
   sudo cp pnet_oi_loader.py pnet_oi_check.py /opt/pnet-oi/
   sudo python3 -m venv /opt/pnet-oi/venv
   sudo /opt/pnet-oi/venv/bin/pip install requests pymssql
   ```
3. **Settings:** if `/etc/pnet-oi/env` doesn't exist yet: `sudo cp debian/env.example /etc/pnet-oi/env`. Then
   `sudo nano /etc/pnet-oi/env` and make it match `env.example`:
   - the PeopleNet password on `PNET_PW` (only here);
   - the SQL and TaskUser passwords (same as in `/etc/speedgauge/env`);
   - copy the `OI_FEEDS` line exactly, **with its double quotes** (it has `&` in it); add `ALARMS_PW_PARAM=password`;
   - delete any `PACKET_MODE` line; `CALL_SPACING_SEC=61`, `MAX_PACKETS_PER_RUN=12`, `RUN_LIMIT_SEC=780`,
     `RAW_KEEP_DAYS=3`.
   - if the PeopleNet password has `&`, `$`, `;`, a space or a quote in it, put it in single quotes.
   ```bash
   sudo chown root:pnetoi /etc/pnet-oi/env && sudo chmod 640 /etc/pnet-oi/env
   ```
4. **Check** (one call per feed; acknowledges nothing):
   ```bash
   sudo -u pnetoi bash -c 'set -a; . /etc/pnet-oi/env; set +a; /opt/pnet-oi/venv/bin/python /opt/pnet-oi/pnet_oi_check.py'
   ```
   - If https fails and http works, it says so: set `OI_BASE` to the address it prints.
   - Alarms: "no subscription yet" is a pass (the loader's first call starts it). If it says to set
     `ALARMS_PW_PARAM=pwd`, do that (PeopleNet's document names the parameter both ways).
   - Send the output to the Data chat.
5. **Wait a minute** (PeopleNet's limit), then the first run in the foreground:
   ```bash
   sudo -u pnetoi bash -c 'set -a; . /etc/pnet-oi/env; set +a; /opt/pnet-oi/venv/bin/python /opt/pnet-oi/pnet_oi_loader.py'
   ```
   It takes up to 13 minutes (one call a minute per feed).
6. **Start the timer:**
   ```bash
   sudo cp debian/pnet-oi-loader.service debian/pnet-oi-loader.timer /etc/systemd/system/
   sudo systemctl daemon-reload && sudo systemctl enable --now pnet-oi-loader.timer
   systemctl list-timers pnet-oi-loader.timer --no-pager
   ```
7. **Look:**
   ```sql
   SELECT * FROM dbo.vPNetOIFeedStatus;
   SELECT TOP 50 * FROM dbo.vPNetPerformX ORDER BY StartTime DESC;
   SELECT TOP 50 * FROM dbo.PNetDispatchEvent ORDER BY EventTimeUTC DESC;
   SELECT TOP 50 * FROM dbo.vPNetAlarm ORDER BY AlarmTimeLocal DESC;
   ```

## How it runs (from PeopleNet's documentation)

- **Acknowledged packets:** each call sends the id of the last packet received. A matching id tells PeopleNet that
  packet arrived: it discards it and sends the next one. Any other id gets the current packet again. `packet_id`
  `-1` back = no new data. `<more_data/>` = more packets waiting. Up to 5,000 rows per packet.
  The raw packet is saved before the next call acknowledges it, so a crash can't lose data.
- **One request a minute per feed:** the loader rotates through the feeds, 61 seconds apart per feed, up to 12
  packets per feed per run, and stops starting calls at 13 minutes. A PerformX backlog clears at about 12 packets
  (60,000 rows) a run.
- **14 days without a call** resets the account at PeopleNet (older data is lost): keep the timer running.
- **PerformX:** one row per truck per report period, keyed on unit + start time (a resent period is updated, not
  doubled). compat_level 3 adds driver id / name (`drid`, `dfn`), total engine hours (`tet`), Jake brake count
  (`ebc`), device serial. `-1` ("not received from the truck") is stored as NULL.
  Units as sent: odometer and distances in **tenths of a mile**, fuel in **thousandths of a gallon**, times in
  seconds. `vPNetPerformX` converts them (miles, km, gallons, litres, hours, MPG) and flags a report whose odometer went
  down (PeopleNet says treat it as suspect). Some trucks send no fuel used per report (`gof` 0).
- **Dispatch events:** times come in GMT; `EventTimeLocal` is Eastern. `IsLate` marks the `-late` events.
  Cooney's packets put `stopid` / `s_udata` beside `e_detail` (the DTD has them inside); the loader reads both.
  `DispatchUserData` = TMW leg number, `StopUserData` = TMW stop number: `vPNetDispatchEvent` has them as
  `LegNumber` / `StopNumber` with the order and move from `OrderLegs` (stop number confirmed: 39 of 39 on the leg).
  `vPNetStopVisit` rolls them up per stop against `OrderStops` / `OrderTrailerEvents`. `px_fuel` -0.125 (no reading) is stored blank.
- **Alarms:** a different PeopleNet service (`.asmx`): the packet id goes in `xmlString=<packet_id>n</packet_id>` and
  the reply carries `<status><code>` (0 = OK) and `<data packet_id=".." more_data="Y|N">`. Same acknowledge rules
  and one call a minute. Codes handled: 50101 (subscription dropped after 14 days: starts again at 0, logged as a
  warning), 50103 / 50104 (wrong id: the reply carries the right one and its packet, which is stored), 50105 (too
  soon: tried next run); any other code fails the feed.
  Only alarms switched on in PFM > Settings are sent, and **only from the first call on** (no history).
  Types: battery low, ignition on / off, movement, 911, sudden start / stop, odometer, speed, fuel tank 1 / 2 drop
  with the ignition off (FuelPctAtOff / AtOn / trigger), DPF status, DEF level, tablet undocked. Times GMT, plus
  Eastern. Driver id, GPS quality and odometer only come on the newer types (16 and up).
- **Logging (Task 30):** TaskHeader every run; warnings and errors in TaskExecutionLog; a daily summary (packets
  and MB per feed), the raw purge (parsed packets older than 3 days; unparsed ones are kept), Start / End Task.

## Checked here

- The first PerformX packet (from `curl`): packet 1, 68 trucks, 5,000 rows 2026-10-31 to 11-13, all parsed, no
  duplicates; accented names come through correctly.
- PeopleNet's dispatch events example: all 4 events parsed (GMT to Eastern, stops, lat / long, odometer).
- PeopleNet's alarms example: all 12 alarms parsed (settings, fuel levels, driver, odometer); paging tested with
  success, no data, 50101, 50104, 50105 and an unknown code; the reply wrapped in `<string>` by ASP.NET is unwrapped.
- Not checked: the live calls from the loader, the SQL against SQL Server.
- PerformX `sd` / `ed` are **GMT** (found on the first live load, 2026-11-17): the table keeps them as sent
  (`StartTime` / `EndTime`, the key) plus Eastern (`StartTimeLocal` / `EndTimeLocal`); `vPNetPerformX` shows Eastern as
  `StartTime` / `EndTime`, GMT as `StartTimeUTC` / `EndTimeUTC`.

## Next

- After a week of data: a view shaped like `PNetTruckData` and a side-by-side against the Excel import (Task 15);
  if they agree, retire Task 15.

## Security

The PeopleNet password goes on the URL (PeopleNet's design). It lives only in `/etc/pnet-oi/env` and is masked in
every log line. Use https. The password was shared in a chat and once used over http, so ask PeopleNet to change it,
then update `PNET_PW`.
