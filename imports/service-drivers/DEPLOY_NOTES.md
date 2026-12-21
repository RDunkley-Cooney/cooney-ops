# Driver Service Invoice Import (Task 21) - Deploy Notes

Imports driver service (contract driver) invoices so their billed shifts can be
checked against TMW orders and PeopleNet GPS. First vendor: Under The Leaf
Transport Business Solutions (sample invoice AR110, 2026-08-24 to 2026-09-05).

## What's in the package

| File | Run where | What it does |
|---|---|---|
| `01_ServiceDriver_Tables_Create.sql` | CnySQL1 / DBA | `ServiceDriverInvoice`, `ServiceDriverShift`, `ServiceDriverMap` + grants |
| `01a_ServiceDriverInvoice_AddColumns.sql` | CnySQL1 / DBA | 2026-10-16: ShiftHours, AdjustmentHours, OtherCharges, BonusInAmount, Notes on an existing ServiceDriverInvoice |
| `02_TaskHeader_Row_ServiceDrivers.sql` | CnySQL1 / DBA | TaskHeader row 21 (type / server / schedule copied from the Gate import's row 7) |
| `03_ServiceDriverShiftCheck_View.sql` | CnySQL1 / DBA | `vServiceDriverShiftCheck` + index on `PNetGPSData (DriverIDAlpha, GPSDateTime)` |
| `Import-ServiceDriverInvoice.ps1` | import machine (`C:\PS1\`) | the import |
| `samples/` | - | AR110 PDF and its extracted text |

## Tables

- **ServiceDriverInvoice** - one row per invoice: vendor, invoice #, invoice / due date, terms, period
  (first / last work date), shift count, total hours (decimal, 461:30 -> 461.50), bonus, amount (before HST,
  includes the bonus), hourly rate ((amount - bonus) / hours; AR110 = $40.00), HST, total, source file.
  Unique on (Vendor, InvoiceNumber).
- **ServiceDriverShift** - one row per driver per day: work date, driver name (upper case, as invoiced),
  shift start / end (datetime), Overnight, invoiced Hours, HoursCalculated (end - start).
- **ServiceDriverMap** - invoice name -> `TMWDriverID` (manpowerprofile.mpp_id, as in OrdersReporting
  Pickup / Delivery DriverID) and `PNetDriverID` (PNetGPSData.DriverIDAlpha). The import adds new names
  with blank IDs; **fill the IDs in by hand** (example UPDATE at the bottom of script 01).

## Validation view: dbo.vServiceDriverShiftCheck

One row per shift. Needs the map filled in.
- **Orders:** the driver's stops (first pickup / final delivery of each order in OrdersReporting) inside the
  invoiced hours (Stops In Shift, Pickups, Deliveries, First / Last Stop, Tractor) and the same day outside them.
- **GPS:** PNetGPSData for the driver from 3 h before to 3 h after the shift: GPS First / Last, GPS Hours,
  Start Gap Min (billed start -> first GPS), End Gap Min (last GPS -> billed end), Hours Over GPS.
- **Check Status:** Not mapped / No orders or GPS / No GPS / Review (a gap over 60 min) / No orders / OK.

Limits:
- OrdersReporting has completed CBS orders only, and only the first pickup and final delivery of each order.
  A driver who ran a middle leg shows no stop for it. Per-leg drivers would need the leg table added; ask
  if that's needed.
- GPS is matched on the PeopleNet **driver** ID, so it only works if the service drivers log in to the ELD
  under their own ID.
- Gate data isn't used: GateData records truck, trailer and operator, not the driver.

## Install

1. **CnySQL1 / DBA:** run 01, 02, 03. Script 03 adds an index to PNetGPSData; on a big table it can take a
   few minutes, so run it outside the GPS import window.
2. **pdftotext.exe:** use **Poppler for Windows** (free, https://github.com/oschwartz10612/poppler-windows/releases).
   Unzip it so the exe is at `C:\Tools\poppler\Library\bin\pdftotext.exe` (the script default; otherwise pass
   `-PdfToTextPath`). Leave it in that `bin` folder, because it needs the DLLs beside it. **Not Xpdf**: its layout
   output splits the invoice lines, and AR110 failed the hours check with it (2026-10-16).
3. **Script:** copy `Import-ServiceDriverInvoice.ps1` to `C:\PS1\` and set `$TaskSqlPassword` (line ~101)
   to the real TaskUser password, as in the other Task scripts.
4. **Folder:** `C:\Imports\ServiceDrivers` (Processed\ and Failed\ are created on the first run). The
   import_svc credential file is the shared `C:\Imports\sqlcred.xml`.
5. **Schedule:** Windows Scheduled Task or SQL Agent CmdExec, same as the Gate import:
   `powershell.exe -NoProfile -ExecutionPolicy Bypass -File C:\PS1\Import-ServiceDriverInvoice.ps1`
6. **First run:** drop `samples\Invoice._AR110.pdf` in the folder and run. Expect status **WARNING**: the
   four drivers (GURPREET, QASIM, SANDEEP, SYED) are added to ServiceDriverMap with blank IDs. Fill in their
   IDs, then `SELECT * FROM dbo.vServiceDriverShiftCheck WHERE InvoiceNumber = 'AR110'`.

## How the PDF is read

Poppler's pdftotext `-layout`, then line by line:
- **Vendor:** first line, before "INVOICE". `$VendorMap` turns the printed name into the stored code
  (`UNDER THE LEAF`). A new service company works without changes but warns until it's added to `$VendorMap`.
- **Invoice # and date:** the line under "INVOICE #". **Due date and terms:** the line under "Due  TERMS".
- **Shift lines:** `[date] name start end hours`. A line with no date belongs to the date above it. The
  `0:00:00` filler rows are ignored. A name can be more than one word.
- **Totals:** Bonus (all "Bonus:" lines added up), Total Hours, Total Amount, HST, TOTAL.

**The file fails and nothing is saved when:**
- the invoice number is missing, or its date can't be read;
- it isn't billed to Cooney;
- there are no shifts, or no Total Hours line;
- or a line with two clock times can't be read as a shift.

**It loads but warns when:**
- the shift lines don't add up to Total Hours. The difference is stored as AdjustmentHours, with the note
  lines in Notes;
- a line's hours differ from end minus start;
- HST isn't 13%, or TOTAL isn't Amount + HST (or + bonus when the bonus is added after HST);
- a work date is after the invoice date or out of order;
- the file name's invoice number differs from the printed one (AR092.pdf contains AR091);
- the same driver appears twice in one day;
- or the invoice has drivers with no IDs in the map.

**Notes and other charges:** any other line between the table and Total Hours is kept as a note. Dollar amounts
on those lines (hotel, meals, training, orientation) are added up as OtherCharges. Invoice numbers are normalized,
so AR97 is stored as AR097. Dates written out ("18th March,26") are read.

**Re-dropped invoice:** the same vendor and invoice number are skipped with a warning, and the file is
moved to Processed. To reload a corrected invoice, delete its rows first (shifts, then invoice).

**Overnight shifts:** an end time not after the start means the shift ends the next day.

## Tested

The reader was run in PowerShell 7 with poppler's pdftotext against AR110, and against the text of nine real
invoices that failed with the first version (AR067, 068, 081, 085, 091/"AR092", 097, 099, 105, 107). All ten load,
and every one works out to $37.50/h ($40.00 on AR110).

| Invoice | What it showed |
|---|---|
| AR099, AR091, AR105, AR107, AR085 | hours added in notes (missing or carried-over hours): AdjustmentHours +13:00, +15:45, +2:00, +5:30, +6:45 |
| AR067 | Total Hours 81:15 but the shift lines add up to 98:45 (-17:30, no note); the $5,000 bonus is added after HST |
| AR068 | Total Hours 81:15 but the shift lines add up to 85:00 (-3:45, no note) |
| AR107 | hotel and meals $290.98 in OtherCharges; one overnight shift (7 PM to 6:45 AM) |
| AR081 | driver "Sayed/Amrit"; orientation and training $1,750.00 in OtherCharges |
| AR097 | invoice # AR97 and written-out dates; work date 2026-03-24 among the February dates (probably 02-24) |
| AR092.pdf | the invoice inside is AR091 |

**Not run:** anything against SQL Server (the inserts and the view).
