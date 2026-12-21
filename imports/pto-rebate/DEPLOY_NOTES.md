# PTO Fuel Rebate Upload (Task 24) - Deploy Notes

An intranet page for the PTO fuel rebate files from Holly Transportation Services, which arrive a couple of times
a year. Upload one file at a time when it comes in. The page works out which file it is from what's inside it, so
the file name doesn't matter.

| File | Saved to | What's read |
|---|---|---|
| Rebate per unit per month (`Rebate_per_unit_per_Month.xlsx`) | `dbo.PTORebateMonthly` | every claim-period sheet: unit x month rebate |
| Client status (`Client_Status.xlsx`) | `dbo.PTORebateClaim` | the top table only: Submission Date Range, Claim Type, Pending, Received, and the "Updated On:" date |

## Files

| File | Where | What |
|---|---|---|
| `sql/01_PTORebate_Tables_Create.sql` | CnySQL1 / DBA | Two tables, two save procs, the view `vPTORebateClaimCheck`, the `pto_upload` login, and grants. Set the password first. |
| `sql/02_TaskHeader_Row_PTORebate.sql` | CnySQL1 / DBA | TaskHeader row 24 (`ImportPTORebate`, type PHP, on demand) |
| `portal/pto-rebate/pto_rebate_lib.php` | Debian portal `/var/www/portal/pto-rebate/` | The routine: the .xlsx reader, the two parsers, the save and the Task logging. No HTML. |
| `portal/pto-rebate/index.php` | same folder | The page: upload form, result, claims table |
| `samples/` | - | The two files the routine was built from |

## How it works

1. **Read:** the page reads the .xlsx with PHP's own zip and XML support, so no new libraries are needed. Formula
   cells use the values Excel saved.
2. **Identify:** a "Submission Date Range" table means a client status file. A "Unit" column with month columns
   means a rebate file. Anything else is refused.
3. **Rebate file:**
   - Each sheet is one claim period, e.g. "January to June, 2026". The year and period come from the sheet name,
     and "Jully" is read as July.
   - The months can be on the Unit row or the row under it.
   - Units are read down to the "Total" row. A blank cell isn't stored; a 0 is.
   - Each unit's months are checked against its Total column, and each month against the Total row.
4. **Status file:** reads the claim rows down to "Total Rebate Recovered" and checks both totals.
   - **Status:** a claim is Received when it has a Received amount, otherwise Pending.
   - **Updated On:** the "Updated On:" date is stored with each claim.
5. **Save:** everything is saved in one transaction, so either the whole file goes in or none of it does.
   - **Cumulative files:** each file repeats every earlier period, so a re-upload adds new rows, updates the ones
     whose amounts changed and logs each change, e.g. Pending $12,798.25 → Received.
   - **Unchanged and missing rows:** rows that haven't changed are left alone, and nothing is ever deleted.
   - **Older status sheet:** a status sheet with an older "Updated On:" date than the one already loaded doesn't
     overwrite the newer statuses. Each claim it skips is logged with a warning.
6. **Log:** the run is recorded in the Task tables like every other routine:
   - Start Task and End Task rows in TaskDetails;
   - each line in TaskExecutionLog, including who uploaded the file;
   - OK, WARNING or FAILED in TaskHeader, with the file name.
7. **Copy (optional):** if `PTO_ARCHIVE_DIR` is set, a copy of the upload is kept in `Processed/` or `Failed/` with
   the usual `yyyyMMdd_HHmmss_` prefix.

**Refused, nothing saved:**
- a file that isn't .xlsx, including an .xls renamed to .xlsx (save it as .xlsx in Excel first);
- a workbook that isn't a PTO rebate file;
- formulas without saved values;
- a sheet name with no year;
- a save error, which rolls back the whole file.

## Install

1. **SQL, on CnySQL1 / DBA:**
   - Edit the `pto_upload` password in script 01, then run 01 and 02.
   - Script 01 grants:
     - `pto_upload`: EXECUTE on the two save procs and on InsertTaskDetailRecord, InsertTaskExecutionLog and
       UpdateTaskHeaderStatus; SELECT on the tables and the view. It has no direct INSERT, UPDATE or DELETE.
     - `report_ro` and `reporting_svc`: SELECT on the tables and the view.
2. **PHP extensions on the Debian server:**
   ```bash
   php -m | grep -E 'zip|SimpleXML'
   sudo apt-get install php-zip php-xml    # only if either is missing
   sudo systemctl restart apache2
   ```
   The files are well under PHP's default upload limit of 2 MB (about 40 to 70 KB).
3. **Config:** add these lines to `/etc/ops-reports/config.php`, next to `DB_DSN`:
   ```php
   define('PTO_DB_USER', 'pto_upload');
   define('PTO_DB_PASS', '<the password from script 01>');
   define('PTO_ARCHIVE_DIR', '/var/lib/ops-reports/pto-rebate');   // optional
   ```
   For the optional archive folder:
   ```bash
   sudo mkdir -p /var/lib/ops-reports/pto-rebate && sudo chown www-data:www-data /var/lib/ops-reports/pto-rebate && sudo chmod 750 /var/lib/ops-reports/pto-rebate
   ```
4. **Page:** copy `pto_rebate_lib.php` and `index.php` to `/var/www/portal/pto-rebate/`.
   - **Copy only these two files.** Don't `cp -r` the zip over the portal: that reverts `functions.php` and
     `config.php`.
   - The page uses the portal's `includes/functions.php`, `header.php` and `footer.php`, and `get_pdo()` (report_ro)
     to show the claims.
5. **Link and login:** add a link to the page from the portal menu or home tiles. The page can write to the
   database, so keep it behind the same login as the other internal pages.

## First uploads

Upload `samples/Client_Status.xlsx`, then `samples/Rebate_per_unit_per_Month.xlsx`. Expect both to finish OK with
no warnings:

- **Client status:** 15 claim periods, Apr 2019 to Jun 2026. Received $207,411.16 and Pending $12,798.25 (Jan to
  Jun 2026), updated Sep 24, 2026.
- **Rebate per unit:** 7 sheets and 1,360 unit-months, Jan 2024 to Jun 2026.

**Each sheet total matches its claim to the cent:**

| Period | Total | Period | Total |
|---|---|---|---|
| Q1 2024 | $5,469.37 | Q4 2024 | $5,587.07 |
| Q2 2024 | $6,811.88 | H1 2025 | $11,480.88 |
| Q3 2024 | $6,333.67 | H2 2025 | $12,556.09 |
| | | H1 2026 | $12,798.25 |

```sql
SELECT * FROM dbo.vPTORebateClaimCheck ORDER BY [Period Start];   -- 2024 onward OK; 2019-2023 "No unit detail"
SELECT * FROM dbo.TaskExecutionLog WHERE TaskNumber = 24 ORDER BY 1 DESC;
```

## Tested

**Run here with PHP 8.3 against both sample files:**
- **Reader and parsers:** the real routine, with every sheet and claim total checked.
- **Upload flow:** a mock database, including the Task logging calls, Pending → Received updates and the copy to
  the archive folder.
- **Refused files:** a broker pay workbook, an .xls, and an .xls renamed to .xlsx were each refused with nothing
  saved.
- **Page:** rendered with stub includes.

**Not run:** the procs against SQL Server and the page through pdo_dblib.
- **Speed:** the save is one proc call per row (about 1,360 for the rebate file), which should take a few seconds.
  The page allows up to 5 minutes.

**Compatibility:** the code needs PHP 7.4 or later and avoids PHP 8-only functions. Values are passed to proc
parameters as strings, which suits pdo_dblib's quoted-string binding.

## Not imported

On the client status sheet, everything below the top table: Work in Progress, Comments, and the vehicle list (make,
plate, VIN, PTO). Ask if you want the vehicle list later.
