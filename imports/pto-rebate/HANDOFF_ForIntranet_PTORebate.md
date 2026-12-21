# Handoff to Intranet chat: PTO fuel rebate upload page (2026-10-19)

This adds a new page, **`/pto-rebate/`**, for uploading the PTO fuel rebate files from Holly Transportation
Services. It takes one file at a time and shows the claims. The data is on **CnySQL1, database DBA**.

## What's built (portal/pto-rebate/)
- **`pto_rebate_lib.php`:** the routine. `pto_import_upload($tmpPath, $originalName, $uploadedBy)` reads the .xlsx,
  works out which file it is, saves it in one transaction and logs to the Task tables (Task 24, `ImportPTORebate`).
  It returns:
  - `status`: `OK`, `WARNING` or `FAILED`;
  - `type`: `rebate` or `status`;
  - `message`: one line;
  - `lines`: an array of `[level, text]` pairs;
  - `counts`: Inserted, Updated, Unchanged, Older and Rows.
- **`index.php`:** a working page. It has the upload form with a CSRF token, the result (a status pill, warnings
  listed, the full log folded away) and the claims table. It uses the portal's `includes/functions.php`,
  `header.php`, `footer.php` and `get_pdo()`.
  - **Restyle it freely:** fit it to the portal's navy/amber styles and menu. Keep the call to
    `pto_import_upload()` and the form fields `file` and `csrf`.
  - **The CSS at the bottom is a placeholder:** it uses the existing classes (`report-table`, `filters`, `pill-*`,
    `num`, `num-bad`).
- **Two database logins:**
  - **Upload:** saves go through a separate login, `pto_upload`, set as `PTO_DB_USER` / `PTO_DB_PASS` in
    `/etc/ops-reports/config.php`. It can only run the save and Task logging procs.
  - **Reading:** reads use the usual `report_ro`.
- **Login:** the page writes to the database, so put it behind the same login as the other internal pages.

## Tables

### dbo.PTORebateMonthly: one row per unit per month
| Column | Type | Notes |
|---|---|---|
| PTORebateID | int identity | PK |
| Unit | varchar(10) | as on the sheet: 160, 1801, 2551 |
| RebateMonth | date | 1st of the month |
| Rebate | decimal(14,6) | $. The sheet keeps full precision; show 2 decimals. |
| ClaimPeriodStart, ClaimPeriodEnd | date | the claim period the sheet belongs to |
| SheetName | varchar(50) | "January to June, 2026" |
| SourceFile | varchar(260) | |
| ImportDateTime, UpdatedDateTime | datetime | UpdatedDateTime is set when a later upload changed the amount |

Indexes: PK; unique (Unit, RebateMonth); (RebateMonth) INCLUDE (Unit, Rebate).

### dbo.PTORebateClaim: one row per claim period (the status sheet's top table)
| Column | Type | Notes |
|---|---|---|
| ClaimID | int identity | PK |
| PeriodStart, PeriodEnd | date | Submission Date Range |
| ClaimType | varchar(50) | PTO Diesel |
| Status | varchar(10) | Pending / Received |
| PendingAmount, ReceivedAmount | decimal(12,2) | one or the other |
| StatusUpdatedOn | date | the sheet's "Updated On:" date |
| SourceFile | varchar(260) | |
| ImportDateTime, UpdatedDateTime | datetime | |

Indexes: PK; unique (PeriodStart, PeriodEnd, ClaimType).

### dbo.vPTORebateClaimCheck: each claim against the unit detail for its period
Columns:
- **From the claim:** `ClaimID`, `[Period Start]`, `[Period End]`, `[Claim Type]`, `Status`, `[Pending]`,
  `[Received]`, `[Claim Amount]` (Received, or Pending when there's no Received), `[Status Updated On]`.
- **From the unit detail:** `Units`, `[Unit Months]`, `[Unit Detail Total]`.
- **The check:** `[Difference]` and `[Check Status]`. The status is `OK` within 5¢, otherwise `Different`;
  `No unit detail` for claims before 2024, which have no unit file; or `No claim amount`.

## Suggested additions (optional)
1. **Rebate by unit:** units down the side and months or years across, from PTORebateMonthly. Filter by year, with
   totals. This is the "per unit" view Holly's file gives, but across all periods.
2. **Trend:** rebate per month as a line or bar chart (`SUM(Rebate)` by RebateMonth), with the claim periods
   marked.
3. **Unit link:** units are tractor numbers, so a unit can link to the truck pages where they exist.
4. **Home tile:** the latest claim's status (Pending or Received) and amount.

Usual conventions: friendly dates ("Thu, Sep 24, 2026"), amounts at 2 decimals, and dates selected with
`CONVERT(varchar(10), col, 120)` for pdo_dblib.

## Data notes
- **Files arrive a couple of times a year** and each one is cumulative: every earlier period is repeated. A
  re-upload only changes what's different, and nothing is ever deleted.
- **Claim history:** the status sheet goes back to April 2019, but the per-unit file starts in January 2024.
- **Claim periods change length:** they're quarterly in 2024 and every six months from 2025.
- **Task 24 runs on demand:** a page that flags "no run today" should skip it.
