# Phone call records from the UCX (Task 33): Deploy Notes (2026-12-12)

`Import-PhoneCdr.ps1` replaces `Export-UcxCdr.ps1`. One script now downloads the day's CDR from the E-MetroTel UCX
**and** loads it into CnySQL1 / DBA, the same way as the other imports: shared module logging, Task status,
Processed / Failed folders, a FeedRun row per file, and a row on the feed status page.

## What it does each run (daily 05:00)
1. **Download:** yesterday's CDR Report (all calls, all statuses) as `C:\Imports\Phones\CDR_yyyy-MM-dd.csv`.
   - **Catch-up:** also any of the last 7 days that isn't loaded yet (PC off, UCX not answering).
   - **A download problem** is a WARNING; the files already there still load.
2. **Load:** every `CDR_*.csv` in the folder, oldest first.
   - **Each file replaces its day:** the CSV has no call ID, and a re-pulled day is a complete new copy.
   - **A day with no calls** (header-only file) is recorded as an empty day, not an error.
   - Files move to `Phones\Processed` or `Phones\Failed`.

Re-pull one day: `Import-PhoneCdr.ps1 -Date 2026-12-08`. Load only what's in the folder: `-NoDownload`.

## Tables and views (CnySQL1 / DBA)
| Object | |
|---|---|
| `dbo.PhoneCall` | one row per CDR line. A ring group call has a line per extension it rang, all with the same `CallKey` (Src. Channel). Adds `Direction`, `SrcExtension`, `DstExtension`, `ExternalNumber` (10 digits, trunk 9 and country 1 removed), `DurationSec`. |
| `dbo.PhoneCallDay` | one row per day loaded, with the line count and how many times it was loaded |
| `dbo.PhoneExtension` | extension → name / kind (Person, Shared, Device, RingGroup). Seeded from the UCX lists; edit freely, re-running the script keeps edits. |
| `dbo.vPhoneCall` | **one row per call:** start / end, direction, caller, line (Main line = DID 6666, else Direct nnnn), ring group, answered by, outcome, talk seconds, legs, extensions rung |
| `dbo.vPhoneCallLeg` | the lines with extension names |
| `dbo.vPhoneCallDaily` | calls per day × direction × outcome |

**Outcome:** Inbound = Answered (an extension picked up) / Voicemail or menu / Missed. Outbound and internal =
Answered / No answer. `*97` etc. = Feature code.

On the Dec 11 sample: 171 calls (525 lines). Inbound 155: 119 answered, 30 voicemail or menu, 6 missed. Outbound 6
(4 answered), internal 6, feature codes 4.

## Deploy
1. **CnySQL1:** run `sql/01_PhoneCall.sql`, then `sql/02_TaskHeader_Row_PhoneCdr.sql`. If 33 is taken, 02 stops:
   pick a free number there, in the script (`$TaskNumber`) and in 01's `PHONE_CDR` feed row.
2. **SYSTEMS-PC:** copy `Import-PhoneCdr.ps1` to `C:\PS1\` and run `Unblock-File` on it.
3. **UCX login, once, as the Windows account the scheduled tasks run under:**
   ```powershell
   powershell -NoProfile -ExecutionPolicy Bypass -File C:\PS1\Import-PhoneCdr.ps1 -Setup
   ```
   It saves `C:\Imports\ucxcred.xml` (DPAPI: only that account on that PC can read it). The old
   `ucx-credential.xml` next to `Export-UcxCdr.ps1` works too if it was made by the task account: copy it to
   `C:\Imports\ucxcred.xml`.
4. **First run:** leave `CDR_2026-12-11.csv` in `C:\Imports\Phones` and run the script by hand. It loads the 11th
   and downloads any other missing day of the last week.
5. **Scheduled task:** daily 05:00, as the task account.
   - Program: `powershell.exe`
   - Arguments: `-NoProfile -ExecutionPolicy Bypass -File C:\PS1\Import-PhoneCdr.ps1`
   - **Disable the old "UCX CDR Daily Export" task.** Its files would still load, but two tasks logging into the UCX
     at 05:00 isn't needed.

## Check
```sql
SELECT TOP 10 * FROM dbo.PhoneCallDay ORDER BY CdrDate DESC;
SELECT * FROM dbo.vPhoneCallDaily WHERE CdrDate = '20261211' ORDER BY Direction, Outcome;
SELECT TOP 10 * FROM dbo.vFeedRun WHERE TaskNumber = 33 ORDER BY RunID DESC;
```
For the 11th, `PhoneCallDay.Calls` should be 525 and `vPhoneCallDaily` should total 171 calls.

## Not tested here
No PowerShell or SQL Server here. The parsing and call rules were checked against the Dec 11 file in Python; the
download code is the working code from `Export-UcxCdr.ps1`, moved into the script.

## Later
E-MetroTel's licensed External CDR Interface (ucx-eci) gives read-only MySQL access to `asteriskcdrdb`, with a real
unique call ID and linked call IDs. If that's bought, the import can read it directly instead of the daily CSV.
