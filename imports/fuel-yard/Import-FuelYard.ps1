<#
.SYNOPSIS
    Imports yard fuel pump transactions (diesel and DEF) from the pump system's Access database into CnySQL1 / DBA
    (Task 31).

.DESCRIPTION
    Source: the pump software's Access database (.mdb / .accdb), table TransAll, plus its lookup tables.
    The live file is never opened: it is copied to -WorkPath first and the copy is read (read-only), so the pump
    software is never locked or slowed. The copy is deleted at the end.

    Each run:
      1. Lookups, replaced in full: Card -> dbo.FuelYardCard, Product, PCU (with its poll schedule), PCUPump,
         Tank, Location, Account. No PINs or passwords are read.
      2. Transactions from the LAST DAY ALREADY LOADED on (per pump controller, the earliest of their last days),
         so pumps not polled for a few days are picked up when they are: last data Monday, nothing polled Tue-Thu,
         Friday's run reads from Monday. Rows already loaded are skipped (or updated if changed in Access).
         First run (empty table) or -Full: all history. -StartDate overrides.
      3. Bulk load to dbo.FuelYardTransStage, then dbo.usp_FuelYardTransLoad merges (key: PCUID + TransNo +
         date/time + pump).
      4. dbo.usp_FuelYardMatch pairs pump rows with the card file's yard rows (dbo.FuelDetail *YF*).
    A WARNING is logged when the newest transaction in Access is more than $StaleDays old (pumps not polled).

    YARD FUEL WORKBOOK (2026-11-23): bulk fuel dumped into the yard tanks, the yearly workbook (e.g.
    2026-Yard_Fuel.xlsx, one tab per month), dropped weekly in -DeliveryPath. Read first in each run, so it loads
    even when the pump database can't be reached. Per tab:
      Diesel: the header row with "Litres" and "Location" (2026-12-12: found in any column; 2026 has them in I / J,
              2025 in H / I or J / K); every row below with a date in col A and litres > 0: date, the supplier column
              (between A and Price/Litre, header text) holding the cost, Price/Litre, Litres, Location. Rows with no
              litres yet are skipped (INFO). 2025 tabs list DEF deliveries below a "DEF" line in col A: dated DEF rows.
      DEF:    the "INVOICE" block (cols K-Q): invoice, litres, amount, location, $/litre, down to "Total".
              No date on the sheet: the row gets the tab's month.
      Month:  from the tab name (Jan .. Dec, "June", "AUG "), else the dates on the tab (e.g. "Sheet1" = Nov).
      Year:   from the file name (2026-...), else the dates.
      Repeats inside the workbook (a tab copied from the month before) are dropped: diesel on date + site + litres,
      DEF on invoice + site, first tab wins.
    -> dbo.FuelYardDelivery: the year's rows are REPLACED by each load (corrections and deletions come through).
    A workbook with no rows fails (nothing is deleted); fewer rows than already loaded for the year is a WARNING.
    Needs the ImportExcel module (only loaded when a workbook is there).

    SUPPLIER INVOICES (2026-11-23): bulk fuel invoices (PDF) dropped in -InvoicePath, text via Poppler's pdftotext
    -layout. Layout checked: Durham Fuels (Invoice_1736884.pdf):
      supplier = first line ("Durham Fuels" -> Durham through $InvoiceSupplierMap, the name used on the Yard Fuel
      sheet); "Account #:", "Invoice #:", "Invoice Date:" (M/d/yy), "BOL#:"; product lines "52376.0  DIESEL CLR
      $1.088  $56,985.09"; "Sub Total:", "FET Fuel:", "PRT Fuel:", "HST:", "Tax Total:", "Total Due:"; site from
      the address under "For Fuel or Service At:" ($InvoiceSiteMap: 76 Sinclair Blvd -> BRANTFORD).
    -> dbo.FuelYardInvoice + dbo.FuelYardInvoiceLine (key Supplier + InvoiceNo; a re-dropped invoice is skipped).
    A supplier not in $InvoiceSupplierMap, or no invoice # / total, fails the file (moved to Failed with its text
    as <name>_text.txt). Lines not adding up to the sub total, or sub total + taxes <> total, is a WARNING.

    PETROPASS (2026-11-24): the daily PetroPass PDFs (yesterday's purchases) dropped in -PetroPassPath. The report
    type comes from the title, not the file name (Report2.pdf / Report5.pdf):
      "Purchase Details by Card": card, driver, date/time (yyyy/MM/dd HH:mm), product (DSL-LS, DEF BULK), litres,
                                  amount, document #, location (address / city / province; a wrapped address line is
                                  joined), Misc (= truck number), odometer
                                  -> dbo.FuelTransaction, Source 'PetroPass', Direction 'Truck'
                                  (key card|date time|product|litres; a re-dropped report is skipped)
      "Odometer Report":          the diesel purchases again with the odometer: fills Odometer on the matching
                                  PetroPass row when it is blank; a different reading is a WARNING. Purchase Details
                                  files are read first in each run.
    SUPPLIER STATEMENTS (2026-11-24): monthly statement PDFs dropped in -StatementPath. Layout checked: W.O. Stinson
    & Son (54067stmt.pdf, account 56624, Oct 2026):
      card purchases  "01Oct26 IV CN102686901 [location] ULS #2 Clear Diesel  qty price net hst [amount]" (a diesel
                      line's amount is on the "Carbon Tax - Distillates" line under it), grouped under
                      "CARD 7000515662400011 UNIT - 1 ... subtotal"
                      -> dbo.FuelTransaction, Source 'Stinson', Direction 'Truck' (key: invoice #). No truck on the
                      statement: usp_FuelTransactionRefresh takes it from the matching card file row and learns each
                      card's truck (dbo.FuelCardVehicle). Card totals are checked against the CARD subtotal lines.
      bulk deliveries the "Invoice # V6067850  Date: 05 Oct 26" detail blocks at the end (full HST; the statement
                      lines lose a digit) -> dbo.FuelYardInvoice + Line, Supplier 'Stinson', Site from
                      $StatementSupplierMap (BELLEVILLE), so they match the Yard Fuel sheet like Durham's invoices.
      Interest, balance forward and totals are ignored. A re-dropped statement is skipped row by row.

    ESSO (2026-12-06): the Esso card transaction file (Transactions.xlsx, about 5 weeks back) dropped daily in -EssoPath
      -> dbo.FuelTransaction, Source 'Esso' (one row per product on each transaction: Diesel / DEF / Other = reefer;
      key card|date time|product|litres; rows already loaded are skipped). Matched to the monthly card file like PetroPass.

    ULTRAMAR AUTHORIZATIONS (2026-12-23): the daily authorization report (.xls) in -UltramarAuthPath -> every row in
      dbo.FuelCardAuthorization (script 25). Accepted completions become Ultramar purchases right away, without a price;
      the invoice PDF adds it to the same purchase later (usp_FuelCardAuthorizationApply), so nothing is there twice.

    ULTRAMAR TRANSACTION LOG (2026-12-23): Ultramar's transaction log (.xls) in -UltramarLogPath -> dbo.FuelCardTransactionLog
      (script 26). Its amounts are the billed ones (taxes in): usp_FuelCardTransactionLogApply puts them, with the reference
      number, on the purchases the authorization report made. The invoice still has the last word.

    ULTRAMAR PRICES (2026-12-23): Ultramar's price report (.xls: price per litre by station and day) in -UltramarPricePath ->
      dbo.FuelStationPrice (script 27), Ontario and Quebec only (-UltramarPriceProvinces). vFuelPriceCheck compares each purchase with it.

    PETROPASS REFUSALS (2026-12-23): Petro-Canada's "Declined Transaction Report" (Excel, downloads as Report.EXCELOPENXML) in
      -PetroDeclinedPath -> dbo.FuelCardAuthorization, Supplier 'PetroPass', Status 'Denied' (script 29). No purchases come from it.

    PETROPASS ALERTS (2027-01-01): Petro-Canada's "Exception Monitoring Report" (PDF, ctlrd_-_<account>-<date>.pdf), sent when a card's use looks
      odd, in -PetroAlertPath -> dbo.FuelCardAuthorization, Supplier 'PetroPass', Status 'Alert' (script 40). Not an invoice and not a
      purchase: the fill itself comes from the PetroPass purchase reports. usp_FuelCardAlertGpsCheck then looks for our truck at the pump.

    PETROPASS PRICES (2026-12-24): Petro-Canada's Petro-Pass price lists (.csv, one for diesel, one for DEF) in -PetroPricePath ->
      dbo.FuelStationPrice, Supplier 'PetroPass' (script 34). Listed before GST / HST and QST; -PetroPriceTax adds them.

    ESSO INVOICES (rebuilt 2026-12-23; the first version was never in the repo): Esso's invoice list (Invoice.xlsx, about a
      year back, one row per weekly invoice) in -EssoInvoicePath -> dbo.FuelSupplierInvoice, Supplier 'Esso', through
      dbo.FuelSupplierInvoiceStage and dbo.usp_FuelSupplierInvoiceLoad: new invoices are added, changed ones (e.g. Paid)
      updated. vFuelSupplierInvoiceCheck compares them with the Esso purchases, vFuelSupplierInvoiceLogCheck with the
      payables log.

    ULTRAMAR (2026-12-12): Ultramar (Parkland Pipeline Commercial) invoice PDFs in -UltramarPath -> dbo.FuelTransaction,
      Source 'Ultramar', one row per purchase on the CARD SUMMARY (key = reference number + card + time). The purchases must add up to
      the invoice's AMOUNT DUE or nothing from the file is loaded. Matched to the card file's *UL* rows like Stinson; the
      truck comes from the match, then each card's learned truck.

    CARD REGISTER (2026-12-12): the office's card workbook (2025 CTL Credit Cards.xlsx: PETRO / PIPELINE / SHELL / STINSON /
      ESSO tabs) in -RegisterPath -> dbo.FuelCardRegister (script 20): card, holder, driver type, truck (Esso), issued,
      status, notes; the current and old PIN go encrypted into dbo.FuelCardPin (script 21) and are never logged. Each load
      updates the workbook's cards; cards the Intranet has taken over are left alone.

    CARD LISTS (2026-12-06): the weekly Active / In-Active card lists in -CardPath -> dbo.FuelCard (+ FuelCardHistory),
      script 14. vFuelCardCheck lists purchases on a card not listed, or by a truck that isn't the card's.
      Petro-Canada's driver list (2026-12-24, weekly, Mondays): export.xlsx, see Read-PetroDriverList.
      Ultramar's card list (2026-12-23, weekly, Mondays): an old-format .xls (also read as .xlsx) with the account, then
      No (last 4 digits) | Description | Status (Active / Inactive / Canceled) | Prompt | Time Slot | Note (the driver) |
      Additional Info. The full card number = $UltramarCardPrefix + the 4 digits, checked against the purchases loaded and
      against our card register (the workbook's PIPELINE tab): a card whose register number ends in the same 4 digits but is a
      different number is not loaded (WARNING). vFuelCardListCompare then lists status and driver differences. Any
      file name: it is renamed Ultramar_Cards_<date>, which is what its feed schedule looks for. Needs script 14b.

    ROAD FUEL PAYABLES LOG (2026-12-12): the yearly "Cardlock Fuel" workbook (NEW Cardlock Fuel - 2025.xlsx), one tab
      per month (JAN .. DEC; other tabs skipped), in -BillPath. Each block headed Invoice | Date | Amount, with the
      supplier's name above it (Shell - Flying J, Petsup, Ultramar, W.O Stinson (an amount per card), Esso, Canada Clean
      Fuel, MacEwen), down to its Total -> dbo.FuelSupplierBill (script 19); the year's rows are REPLACED by each load.
      vFuelSupplierBillMonth compares each supplier's billed $ with the purchases loaded.

    ONE DROP FOLDER (2026-12-10): any fuel yard file can go in -InboxPath (C:\Imports\FuelYard\Inbox). Each run tells
      what it is from its content and moves it into its folder (Stinson / PetroPass / Ultramar / Invoices / Esso / Cards /
      Deliveries); unknown files go to Inbox\Unknown with a WARNING. The type folders still work directly.
      The fuel tax grid, Fuel Details and FCA price files (2026-12-25) are only sorted here, into FuelTax / FuelDetails /
      FCA: Import-FuelTaxData.ps1 (Task 3) loads them on its next run.

    STINSON (2026-12-10): one folder, -StatementPath (C:\Imports\FuelYard\Stinson; the old Statements folder is still read):
      - monthly statement PDF (as before);
      - invoice PDFs, one or many invoices per PDF (56624312.pdf): cardlock purchases ("CARD ENDING WITH 0185",
        CARDLOCK-NAPANEE) -> dbo.FuelTransaction, key = the invoice #; bulk deliveries -> dbo.FuelYardInvoice. Gate / lock
        codes on the delivery address are cut off and never stored;
      - the monthly card file (COONEY - NOV 2026.xls): fills in time, odometer, full card and unit on purchases already
        loaded, inserts missing ones, and flags differences and purchases missing from the file (rejected-row notes).
      The statement, invoice PDFs and card file share the invoice # as the key, so each purchase is loaded once.

    ONE FUEL TABLE: at the end of each run dbo.usp_FuelTransactionRefresh (script 07) merges every source into
    dbo.FuelTransaction and sets MatchedToID / Counted.

    Logging: shared Task framework (TaskHeader / TaskDetails / TaskExecutionLog as TaskUser), same helpers as
    Import-GateData.ps1 / Import-FuelTaxData.ps1. Data load as import_svc (DPAPI file -ConfigPath).

    *** REQUIRES ***
    - SQL scripts 01-07 run on CnySQL1 / DBA, TaskHeader row 31 (script 02).
    - Microsoft Access Database Engine (64-bit) on this PC (provider Microsoft.ACE.OLEDB.12.0 or .16.0).
    - -AccessPath set to the pump database (edit the default below).
    - C:\Imports\Lib\CooneyImport.psm1 and C:\Imports\taskcred.xml (New-TaskCredential.ps1); no password in this script.

.EXAMPLE
    .\Import-FuelYard.ps1
.EXAMPLE
    .\Import-FuelYard.ps1 -StartDate 2026-01-01
.EXAMPLE
    .\Import-FuelYard.ps1 -Full
#>

[CmdletBinding()]
param(
    [string]$AccessPath = "\\CnyDC\Company\ProFuel\mainc6000.mdb",      # *** EDIT: the pump system's database ***
    [string]$WorkPath   = "C:\Imports\FuelYard\Work",
    [string]$ConfigPath = "C:\Imports\sqlcred.xml",
    [string]$SqlServer  = "CnySQL1",
    [string]$Database   = "DBA",
    [string]$StartDate  = "",                                  # yyyy-MM-dd: read from this date instead
    [switch]$Full,                                             # read all history
    [switch]$NoCopy,                                           # read the live file (shared, read-only) instead of a copy
    [string]$DeliveryPath = "C:\Imports\FuelYard\Deliveries",  # the yearly Yard Fuel workbook (bulk deliveries), dropped weekly
    [string]$DeliveryArchive = "C:\Imports\FuelYard\Deliveries\Processed",
    [string]$DeliveryError   = "C:\Imports\FuelYard\Deliveries\Failed",
    [string]$InvoicePath     = "C:\Imports\FuelYard\Invoices",     # bulk fuel supplier invoices (PDF)
    [string]$InvoiceArchive  = "C:\Imports\FuelYard\Invoices\Processed",
    [string]$InvoiceError    = "C:\Imports\FuelYard\Invoices\Failed",
    [string]$InvoiceNotOurs  = "C:\Imports\FuelYard\Invoices\NotOurs",      # another company's account: not loaded
    [string]$PetroPassPath    = "C:\Imports\FuelYard\PetroPass",    # PetroPass daily PDFs (Purchase Details by Card, Odometer Report)
    [string]$PetroPassArchive = "C:\Imports\FuelYard\PetroPass\Processed",
    [string]$PetroPassError   = "C:\Imports\FuelYard\PetroPass\Failed",
    [string]$StatementPath    = "C:\Imports\FuelYard\Stinson",      # everything from Stinson (2026-12-10): monthly statement, invoice PDFs, monthly card file (.xls)
    [string]$StatementArchive = "C:\Imports\FuelYard\Stinson\Processed",
    [string]$StatementError   = "C:\Imports\FuelYard\Stinson\Failed",
    [string]$StatementNotOurs = "C:\Imports\FuelYard\Stinson\NotOurs",
    [string]$StatementOldPath = "C:\Imports\FuelYard\Statements",   # the old folder: still read, so nothing left there is missed
    [string]$EssoPath         = "C:\Imports\FuelYard\Esso",         # Esso card transactions (Transactions.xlsx), daily
    [string]$EssoArchive      = "C:\Imports\FuelYard\Esso\Processed",
    [string]$EssoError        = "C:\Imports\FuelYard\Esso\Failed",
    [string]$UltramarAuthPath    = "C:\Imports\FuelYard\UltramarAuth",          # Ultramar's authorization report (.xls), daily
    [string]$UltramarAuthArchive = "C:\Imports\FuelYard\UltramarAuth\Processed",
    [string]$UltramarAuthError   = "C:\Imports\FuelYard\UltramarAuth\Failed",
    [string]$UltramarLogPath    = "C:\Imports\FuelYard\UltramarLog",           # Ultramar's transaction log (.xls)
    [string]$UltramarLogArchive = "C:\Imports\FuelYard\UltramarLog\Processed",
    [string]$UltramarLogError   = "C:\Imports\FuelYard\UltramarLog\Failed",
    [string]$UltramarPricePath    = "C:\Imports\FuelYard\UltramarPrices",        # Ultramar's price report (.xls)
    [string]$UltramarPriceArchive = "C:\Imports\FuelYard\UltramarPrices\Processed",
    [string]$UltramarPriceError   = "C:\Imports\FuelYard\UltramarPrices\Failed",
    [string[]]$UltramarPriceProvinces = @("ON", "QC"),                          # the report covers eight provinces; only these are kept
    [string]$PetroDeclinedPath    = "C:\Imports\FuelYard\PetroPassDeclined",     # Petro-Canada's Declined Transaction Report (.xlsx; .pdf only when empty)
    [string]$PetroDeclinedArchive = "C:\Imports\FuelYard\PetroPassDeclined\Processed",
    [string]$PetroDeclinedError   = "C:\Imports\FuelYard\PetroPassDeclined\Failed",
    [string]$PetroAlertPath    = "C:\Imports\FuelYard\PetroPassAlerts",        # Petro-Canada's Exception Monitoring Report (.pdf): card alerts
    [string]$PetroAlertArchive = "C:\Imports\FuelYard\PetroPassAlerts\Processed",
    [string]$PetroAlertError   = "C:\Imports\FuelYard\PetroPassAlerts\Failed",
    [string]$PetroPricePath    = "C:\Imports\FuelYard\PetroPassPrices",           # Petro-Canada's Petro-Pass price lists (.csv)
    [string]$PetroPriceArchive = "C:\Imports\FuelYard\PetroPassPrices\Processed",
    [string]$PetroPriceError   = "C:\Imports\FuelYard\PetroPassPrices\Failed",
    [hashtable]$PetroPriceTax  = @{ ON = 0.13; QC = 0.14975 },                  # HST; GST + QST. Only these provinces are kept
    [string]$PetroPassAccount     = "7081539363",                                # COONEY TRANSPORT LTD; a report for another account isn't loaded
    [string]$EssoInvoicePath    = "C:\Imports\FuelYard\EssoInvoices",            # Esso's invoice list (Invoice.xlsx), about weekly
    [string]$EssoInvoiceArchive = "C:\Imports\FuelYard\EssoInvoices\Processed",
    [string]$EssoInvoiceError   = "C:\Imports\FuelYard\EssoInvoices\Failed",
    [string]$UltramarPath     = "C:\Imports\FuelYard\Ultramar",     # 2026-12-12: Ultramar (Parkland Pipeline Commercial) invoice PDFs
    [string]$UltramarArchive  = "C:\Imports\FuelYard\Ultramar\Processed",
    [string]$UltramarError    = "C:\Imports\FuelYard\Ultramar\Failed",
    [string]$RegisterPath     = "C:\Imports\FuelYard\CardRegister",  # 2026-12-12: our card register workbook (2025 CTL Credit Cards.xlsx)
    [string]$RegisterArchive  = "C:\Imports\FuelYard\CardRegister\Processed",
    [string]$RegisterError    = "C:\Imports\FuelYard\CardRegister\Failed",
    [string]$CardPath         = "C:\Imports\FuelYard\Cards",        # weekly card lists (Active_Cards_ / In-Active_Cards_.xlsx)
    [string]$CardArchive      = "C:\Imports\FuelYard\Cards\Processed",
    [string]$CardError        = "C:\Imports\FuelYard\Cards\Failed",
    [string]$BillPath         = "C:\Imports\FuelYard\Bills",        # 2026-12-12: the road-fuel payables log (Cardlock Fuel workbook)
    [string]$BillArchive      = "C:\Imports\FuelYard\Bills\Processed",
    [string]$BillError        = "C:\Imports\FuelYard\Bills\Failed",
    [string]$InboxPath        = "C:\Imports\FuelYard\Inbox",        # 2026-12-10: drop ANY fuel yard file here; each run sorts it into its folder below
    [string]$FuelTaxPath      = "C:\Imports\FuelYard\FuelTax",      # 2026-12-25: these three are sorted here, loaded by Task 3 (Import-FuelTaxData.ps1): fuel tax grid
    [string]$FuelDetailPath   = "C:\Imports\FuelYard\FuelDetails",  #   Fuel Details (the monthly card file)
    [string]$FcaPath          = "C:\Imports\FuelYard\FCA",          #   FCA price export and weekly e-mail
    [string]$PdfToText       = "C:\Tools\poppler\Library\bin\pdftotext.exe",  # Poppler, same as the driver pay import
    [string]$LibPath         = "C:\Imports\Lib\CooneyImport.psm1",               # shared import framework
    [string]$TaskCredentialPath = "C:\Imports\taskcred.xml"                     # TaskUser (DPAPI, New-TaskCredential.ps1)
)

$ErrorActionPreference = "Stop"

# ----------------------------------------------------------------------------
# Task logging: Task 31 on SQL1 / DBA as TaskUser, credential from the DPAPI file -TaskCredentialPath (2026-12-01:
# no password in this script). The shared helpers are in CooneyImport.psm1 (-LibPath).
# ----------------------------------------------------------------------------
$TaskNumber  = 31
$Description = "ImportFuelYard"

$StaleDays    = 7                   # warn when Access has nothing newer than this
$LookbackCap  = 60                  # a controller with no data for this many days (vs the newest) doesn't hold the window back

# ----------------------------------------------------------------------------
# What is read from Access. Column aliases = SQL column names (bulk copy maps by name).
# ----------------------------------------------------------------------------
$TransColumns = @(
    "[ID] AS AccessID", "PCUID", "TransNo", "[DateTime] AS TransDateTime", "PumpID", "TankID", "ProductID",
    "VehicleNo", "OperatorNo", "FacilityCode_Veh", "FacilityCode_Op", "LongCardNumber_Veh", "LongCardNumber_Op",
    "AccountID_Veh", "AccountID_Op", "UnitDesc", "UserUnit", "Term", "Odometer", "OdometerPrev", "[Hours]", "HoursPrev",
    "Misc1", "Misc2", "Misc3", "FuelIssued", "FuelReceived", "TankVolume", "FuelPrice", "FuelCost", "FuelDiscount",
    "Total", "TotalBeforeGSTPST", "TotalCost", "Tax1", "Tax2", "Tax3", "TaxGroupName", "Licence", "Remarks",
    "Processed", "Posted", "DatePosted", "InvoiceNo", "IsC600Transaction"
) -join ", "

$Lookups = @(
    @{ Table = "dbo.FuelYardCard";     Sql = "SELECT FacilityCode, [Number], Vehicle, CardNumberLong, AccountID, [Description], UnitCode, VehicleGroup, Category, Licence, Misc, Enabled, ProductGroupID, OdometerCurrent, DateIssued, DateLastUsed FROM Card" }
    @{ Table = "dbo.FuelYardProduct";  Sql = "SELECT ProductID, Product, Price, Cost FROM Product" }
    @{ Table = "dbo.FuelYardPCU";      Sql = "SELECT PCUID, PCUCode, LocationID, [Description], Enabled, AutoPoll, AutoPollEveryday, AutoPollHour, AutoPollMinute, LastPollDate, TimeZoneOffset FROM PCU" }
    @{ Table = "dbo.FuelYardPump";     Sql = "SELECT PCUID, PumpID, TankID, Enabled, UnitName FROM PCUPump" }
    @{ Table = "dbo.FuelYardTank";     Sql = "SELECT TankID, TankCode, LocationID, ProductID, [Description], TankCapacity, TankCurrent FROM Tank" }
    @{ Table = "dbo.FuelYardLocation"; Sql = "SELECT LocationID, Location, Street, City, ProvinceState FROM Location" }
    @{ Table = "dbo.FuelYardAccount";  Sql = "SELECT AccountID, Account, [Description], Enabled FROM Account" }
)

# ----------------------------------------------------------------------------
# Shared import framework (2026-12-01): C:\Imports\Lib\CooneyImport.psm1 (-LibPath). Logging, Task status, file
# moves, the per-file log, FeedRun counts and rejected rows. See that file's header.
# ----------------------------------------------------------------------------
if (-not (Test-Path -LiteralPath $LibPath)) { throw "Shared import module not found at $LibPath (copy imports\lib\CooneyImport.psm1 there)." }
Import-Module $LibPath -Force -DisableNameChecking
Initialize-ImportTask -TaskNumber $TaskNumber -Description $Description -TaskCredentialPath $TaskCredentialPath

# ----------------------------------------------------------------------------
# Access / bulk helpers
# ----------------------------------------------------------------------------
function Open-AccessConnection {
    param([string]$Path, [string]$Mode)
    $errors = @()
    foreach ($prov in @("Microsoft.ACE.OLEDB.16.0", "Microsoft.ACE.OLEDB.12.0")) {
        try {
            $c = New-Object System.Data.OleDb.OleDbConnection("Provider=$prov;Data Source=$Path;Mode=$Mode;")
            $c.Open()
            return $c
        }
        catch { $errors += "$prov`: $($_.Exception.Message)" }
    }
    throw ("Could not open the Access database. Is the 64-bit Microsoft Access Database Engine installed? " + ($errors -join " | "))
}

function Read-Access {
    param($Conn, [string]$Sql, [object]$DateParam)
    $cmd = $Conn.CreateCommand()
    $cmd.CommandText = $Sql
    $cmd.CommandTimeout = 600
    if ($null -ne $DateParam) {
        $p = $cmd.CreateParameter()
        $p.OleDbType = [System.Data.OleDb.OleDbType]::Date
        $p.Value = [datetime]$DateParam
        [void]$cmd.Parameters.Add($p)
    }
    $dt = New-Object System.Data.DataTable
    $da = New-Object System.Data.OleDb.OleDbDataAdapter($cmd)
    [void]$da.Fill($dt)
    return ,$dt
}

function Repair-Dates {
    # Access allows dates SQL Server's datetime can't hold (blank dates come through as 1899 / year 100).
    param([System.Data.DataTable]$Table)
    $n = 0
    foreach ($col in @($Table.Columns | Where-Object { $_.DataType -eq [datetime] })) {
        foreach ($row in $Table.Rows) {
            $v = $row[$col]
            if ($v -ne [DBNull]::Value -and ([datetime]$v).Year -lt 1900) { $row[$col] = [DBNull]::Value; $n++ }
        }
    }
    return $n
}

function Write-Bulk {
    param($Conn, [string]$Table, [System.Data.DataTable]$Data, $Transaction)
    $bc = New-Object System.Data.SqlClient.SqlBulkCopy($Conn, [System.Data.SqlClient.SqlBulkCopyOptions]::Default, $Transaction)
    $bc.DestinationTableName = $Table
    $bc.BulkCopyTimeout = 900
    $bc.BatchSize = 5000
    foreach ($c in $Data.Columns) { [void]$bc.ColumnMappings.Add($c.ColumnName, $c.ColumnName) }
    $bc.WriteToServer($Data)
    $bc.Close()
}

function Invoke-DataQuery {
    # import_svc connection; returns a DataTable
    param($Conn, [string]$Sql)
    $cmd = $Conn.CreateCommand()
    $cmd.CommandText = $Sql
    $cmd.CommandTimeout = 600
    $dt = New-Object System.Data.DataTable
    $da = New-Object System.Data.SqlClient.SqlDataAdapter($cmd)
    [void]$da.Fill($dt)
    return ,$dt
}

# ----------------------------------------------------------------------------
# Yard Fuel workbook (bulk deliveries)
# ----------------------------------------------------------------------------
$MonthNames = @{ JAN = 1; FEB = 2; MAR = 3; APR = 4; MAY = 5; JUN = 6; JUL = 7; AUG = 8; SEP = 9; OCT = 10; NOV = 11; DEC = 12 }

function Get-CellText { param($v) if ($null -eq $v) { return "" } return ([string]$v).Trim() }

function Get-CellNumber {
    param($v)
    if ($null -eq $v) { return $null }
    if ($v -is [double] -or $v -is [decimal] -or $v -is [int] -or $v -is [single] -or $v -is [long]) { return [decimal]$v }
    $d = [decimal]0
    if ([decimal]::TryParse(([string]$v).Replace(",", "").Replace("$", "").Trim(), [System.Globalization.NumberStyles]::Any, [System.Globalization.CultureInfo]::InvariantCulture, [ref]$d)) { return $d }
    return $null
}

function Get-CellDate {
    # col A: a date cell comes back as [datetime] or as an OADate number
    param($v)
    if ($v -is [datetime]) { return $v.Date }
    if ($v -is [double] -and $v -gt 36000 -and $v -lt 60000) { return [datetime]::FromOADate($v).Date }
    return $null
}

function Read-YardFuelWorkbook {
    param([string]$Path, [string]$FileName)
    $rows = New-Object System.Collections.Generic.List[object]
    $seenD = @{}; $seenF = @{}; $dups = 0; $noLitres = 0
    $years = @{}
    $pkg = Open-ExcelPackage -Path $Path
    try {
        foreach ($ws in $pkg.Workbook.Worksheets) {
            if (-not $ws.Dimension) { continue }
            $maxRow = [Math]::Min($ws.Dimension.End.Row, 200)
            $g = { param($r, $c) $ws.Cells[$r, $c].Value }

            # 2026-12-12: the columns are found by their headings. 2025 tabs have Price/Litre G, Litres H, Location I
            # (Jan - Sep) or a MacEwen column (Oct: Litres J, Location K); 2026 has Litres I, Location J. Supplier
            # columns are everything between the date column and Price/Litre.
            $hdr = $null; $cLit = $null; $cLoc = $null; $cPrice = $null
            for ($r = 1; $r -le 10 -and -not $hdr; $r++) {
                $lc = $null; $oc = $null; $pc = $null
                for ($c = 2; $c -le 16; $c++) {
                    $t = (Get-CellText (& $g $r $c)).ToUpper()
                    if ($t -eq "LITRES" -and -not $lc) { $lc = $c }
                    elseif ($t -eq "LOCATION" -and -not $oc) { $oc = $c }
                    elseif ($t -like "PRICE*" -and -not $pc) { $pc = $c }
                }
                if ($lc -and $oc) { $hdr = $r; $cLit = $lc; $cLoc = $oc; $cPrice = $(if ($pc) { $pc } else { $lc - 1 }) }
            }
            if (-not $hdr) { Write-Log ("  Tab '{0}': no Litres / Location heading, skipped." -f $ws.Name); continue }
            $supCols = @(); $supplier = @{}
            for ($c = 2; $c -lt $cPrice; $c++) { $t = Get-CellText (& $g $hdr $c); if ($t) { $supCols += $c; $supplier[$c] = $t } }

            # diesel rows: a date in column A. 2025 tabs list DEF deliveries below a "DEF" line in column A (dated rows,
            # cost in a supplier column): those go in as DEF with their date (2026-12-12)
            $dieselRows = @(); $defRows = @(); $inDef = $false
            for ($r = $hdr + 1; $r -le $maxRow; $r++) {
                $a = & $g $r 1
                if ((Get-CellText $a).ToUpper() -eq "DEF") { $inDef = $true; continue }
                $d = Get-CellDate $a
                if ($d) { if ($inDef) { $defRows += ,@($r, $d) } else { $dieselRows += ,@($r, $d) } }
            }

            $m = $null
            $key = $ws.Name.Trim().ToUpper(); if ($key.Length -ge 3) { $key = $key.Substring(0, 3) }
            if ($MonthNames.ContainsKey($key)) { $m = $MonthNames[$key] }
            elseif ($dieselRows.Count) { $m = ($dieselRows | ForEach-Object { $_[1].Month } | Group-Object | Sort-Object Count -Descending | Select-Object -First 1).Name -as [int] }
            else { $b1 = Get-CellDate (& $g 1 2); if ($b1) { $m = $b1.Month } }
            if (-not $m) { Write-Log ("  Tab '{0}': month not known, skipped." -f $ws.Name); continue }

            foreach ($set in @(@("Diesel", $dieselRows), @("DEF", $defRows))) {
                foreach ($dr in $set[1]) {
                    $r = $dr[0]; $date = $dr[1]; $years[$date.Year] = 1 + [int]$years[$date.Year]
                    $lit = Get-CellNumber (& $g $r $cLit)
                    $site = (Get-CellText (& $g $r $cLoc)).ToUpper()
                    if (-not $lit -or $lit -le 0) { $noLitres++; Write-Log ("  Tab '{0}' row {1}: {2} {3} has no litres yet, skipped." -f $ws.Name, $r, $date.ToString("yyyy-MM-dd"), $site); continue }
                    $sup = $null; $cost = $null
                    foreach ($c in $supCols) { $v = Get-CellNumber (& $g $r $c); if ($v -and $v -ne 0) { $sup = $supplier[$c]; $cost = $v; break } }
                    $k = "{0}|{1}|{2}|{3}" -f $set[0], $date.ToString("yyyyMMdd"), $site, $lit
                    if ($seenD.ContainsKey($k)) { $dups++; continue }
                    $seenD[$k] = 1
                    $rows.Add([PSCustomObject]@{ Month = $m; DeliveryDate = $date; Site = $site; ProductType = $set[0]; Supplier = $sup; Invoice = $null
                        Litres = $lit; TotalCost = $cost; PricePerLitre = (Get-CellNumber (& $g $r $cPrice)); SheetName = $ws.Name; SheetRow = $r })
                }
            }

            $inv = $null
            for ($r = 1; $r -le $maxRow -and -not $inv; $r++) {
                for ($c = 11; $c -le 17; $c++) {
                    # the DEF invoice block's heading; 2025 tabs have an "Invoice" summary cell with a number beside it: not a block
                    if ((Get-CellText (& $g $r $c)).ToUpper() -eq "INVOICE" -and $null -eq (Get-CellNumber (& $g $r ($c + 1)))) { $inv = @($r, $c); break }
                }
            }
            if ($inv) {
                $c0 = $inv[1]
                for ($r = $inv[0] + 1; $r -le $maxRow; $r++) {
                    $iv = & $g $r $c0
                    if ((Get-CellText $iv).ToUpper().StartsWith("TOTAL")) { break }
                    $lit = Get-CellNumber (& $g $r ($c0 + 1))
                    if (-not $lit -or $lit -le 0) { continue }
                    $ivText = $(if ($iv -is [double] -and $iv -eq [Math]::Floor($iv)) { ([long]$iv).ToString() } else { Get-CellText $iv })
                    $site = (Get-CellText (& $g $r ($c0 + 3))).ToUpper()
                    $k = "{0}|{1}" -f $ivText, $site
                    if ($seenF.ContainsKey($k)) { $dups++; continue }
                    $seenF[$k] = 1
                    $rows.Add([PSCustomObject]@{ Month = $m; DeliveryDate = $null; Site = $site; ProductType = "DEF"; Supplier = $null; Invoice = $ivText
                        Litres = $lit; TotalCost = (Get-CellNumber (& $g $r ($c0 + 2))); PricePerLitre = (Get-CellNumber (& $g $r ($c0 + 4))); SheetName = $ws.Name; SheetRow = $r })
                }
            }
        }
    }
    finally { Close-ExcelPackage $pkg -NoSave }

    $year = $null
    if ($FileName -match '^(?:\d{8}_\d{6}_)*(20\d{2})') { $year = [int]$Matches[1] }
    elseif ($years.Count) { $year = [int](($years.GetEnumerator() | Sort-Object Value -Descending | Select-Object -First 1).Name) }
    return [PSCustomObject]@{ Year = $year; Rows = $rows; Duplicates = $dups; NoLitres = $noLitres }
}

function Import-DeliveryWorkbooks {
    # Returns @{ Files; Failed; Rows }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; Rows = 0 }
    if (-not (Test-Path $DeliveryPath)) { return $out }
    $files = @(Get-ChildItem -Path $DeliveryPath -File -Filter *.xlsx | Where-Object { $_.Name -notlike '~$*' } | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($DeliveryArchive, $DeliveryError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    Import-Module ImportExcel -ErrorAction Stop

    foreach ($file in $files) {
        $out.Files++
        $fileResult = $null; $fileNote = $null; $runCounts = $null; $fileStart = Get-Date
        $ok = $false
        $tmp = Join-Path $env:TEMP ("yardfuel_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
        try {
            Copy-Item -Path $file.FullName -Destination $tmp -Force      # works while the workbook is open in Excel
            $wb = Read-YardFuelWorkbook -Path $tmp -FileName $file.Name
            if (-not $wb.Year) { throw "Year not known (name the file 2026-...)." }
            if ($wb.Rows.Count -eq 0) { throw "No delivery rows found; nothing changed." }
            $wrong = @($wb.Rows | Where-Object { $_.DeliveryDate -and $_.DeliveryDate.Year -ne $wb.Year })
            if ($wrong.Count) { Write-Warning ("{0}: {1} row(s) dated outside {2} (e.g. tab '{3}' row {4}: {5})." -f $file.Name, $wrong.Count, $wb.Year, $wrong[0].SheetName, $wrong[0].SheetRow, $wrong[0].DeliveryDate.ToString("yyyy-MM-dd")) }

            $dt = New-Object System.Data.DataTable
            foreach ($c in @(@("FuelYear", [int16]), @("MonthStart", [datetime]), @("DeliveryDate", [datetime]), @("Site", [string]), @("ProductType", [string]),
                             @("Supplier", [string]), @("Invoice", [string]), @("Litres", [decimal]), @("TotalCost", [decimal]), @("PricePerLitre", [decimal]),
                             @("SheetName", [string]), @("SheetRow", [int]), @("SourceFile", [string]))) { [void]$dt.Columns.Add($c[0], $c[1]) }
            $nz = { param($v) if ($null -eq $v -or $v -eq "") { [DBNull]::Value } else { $v } }
            foreach ($r in $wb.Rows) {
                $site = $(if ($r.Site) { $r.Site } else { "UNKNOWN" })
                Add-ImportDataDay $r.DeliveryDate       # FeedRun DataFrom / DataTo (2026-12-02)
                [void]$dt.Rows.Add([int16]$wb.Year, (Get-Date -Year $wb.Year -Month $r.Month -Day 1).Date, (& $nz $r.DeliveryDate), $site, $r.ProductType,
                    (& $nz $r.Supplier), (& $nz $r.Invoice), $r.Litres, (& $nz $r.TotalCost), (& $nz $r.PricePerLitre), $r.SheetName, $r.SheetRow, $file.Name)
            }

            $cmd = $Conn.CreateCommand(); $cmd.CommandText = "SELECT COUNT(*) FROM dbo.FuelYardDelivery WHERE FuelYear = $($wb.Year);"
            $before = [int]$cmd.ExecuteScalar()
            $tran = $Conn.BeginTransaction()
            try {
                $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                $cmd.CommandText = "DELETE FROM dbo.FuelYardDelivery WHERE FuelYear = $($wb.Year);"; [void]$cmd.ExecuteNonQuery()
                Write-Bulk -Conn $Conn -Table "dbo.FuelYardDelivery" -Data $dt -Transaction $tran
                $tran.Commit()
            }
            catch { try { $tran.Rollback() } catch { }; throw }

            $diesel = @($wb.Rows | Where-Object { $_.ProductType -eq "Diesel" }); $def = @($wb.Rows | Where-Object { $_.ProductType -eq "DEF" })
            Write-Log ("{0}: {1} loaded, {2} diesel deliveries ({3:N0} L), {4} DEF invoices ({5:N0} L); replaced {6} row(s). {7} repeat(s) between tabs dropped, {8} row(s) with no litres yet." -f `
                $file.Name, $wb.Year, $diesel.Count, (($diesel | Measure-Object Litres -Sum).Sum), $def.Count, (($def | Measure-Object Litres -Sum).Sum), $before, $wb.Duplicates, $wb.NoLitres)
            if ($dt.Rows.Count -lt $before) { Write-Warning ("{0}: {1} rows now, {2} before for {3} (rows removed from the workbook?)." -f $file.Name, $dt.Rows.Count, $before, $wb.Year) }
            $out.Rows += $dt.Rows.Count
            $fileNote = "{0} rows inserted for {1} ({2} replaced)" -f $dt.Rows.Count, $wb.Year, $before
            # FeedRun: the year is replaced, so every row read is Inserted; repeats between tabs Duplicate, no litres yet Skipped
            $runCounts = @{ Received = ($dt.Rows.Count + $wb.Duplicates + $wb.NoLitres); Inserted = $dt.Rows.Count; Updated = 0; Rejected = 0
                            Duplicate = $wb.Duplicates; Skipped = $wb.NoLitres }
            $ok = $true
        }
        catch {
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message
        }
        finally { if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }

        $dest = $(if ($ok) { $DeliveryArchive } else { $DeliveryError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $(if ($ok) { "Success" } else { "Failed" }) -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

# ----------------------------------------------------------------------------
# Road fuel payables log (2026-12-12): the yearly "Cardlock Fuel" workbook -> dbo.FuelSupplierBill (script 19)
# ----------------------------------------------------------------------------
function Read-SupplierBillWorkbook {
    # Returns @{ Year; Rows; Duplicates }
    param([string]$Path, [string]$FileName)
    $rows = New-Object System.Collections.Generic.List[object]
    $seen = @{}; $dups = 0; $year = $null
    $pkg = Open-ExcelPackage -Path $Path
    try {
        foreach ($ws in $pkg.Workbook.Worksheets) {
            if (-not $ws.Dimension) { continue }
            $key = $ws.Name.Trim().ToUpper(); if ($key.Length -ge 3) { $key = $key.Substring(0, 3) }
            if (-not $MonthNames.ContainsKey($key)) { Write-Log ("  Tab '{0}': not a month, skipped." -f $ws.Name); continue }
            $m = $MonthNames[$key]
            $g = { param($r, $c) $ws.Cells[$r, $c].Value }
            $tx = { param($r, $c) (Get-CellText (& $g $r $c)).ToUpper() }
            if (-not $year) { $t = Get-CellText (& $g 1 1); if ($t -match '(20\d{2})') { $year = [int]$Matches[1] } }
            $maxRow = [Math]::Min($ws.Dimension.End.Row, 200); $maxCol = [Math]::Min($ws.Dimension.End.Column, 30)
            for ($r = 1; $r -le $maxRow; $r++) {
                for ($c = 1; $c -le $maxCol - 2; $c++) {
                    if ((& $tx $r $c) -ne "INVOICE" -or (& $tx $r ($c + 1)) -ne "DATE" -or (& $tx $r ($c + 2)) -ne "AMOUNT") { continue }
                    # the supplier: the text just above the block's first column
                    $label = $null
                    foreach ($up in 1, 2) { if ($r - $up -ge 1) { $v = & $g ($r - $up) $c; if ($v -is [string] -and $v.Trim()) { $label = $v.Trim(); break } } }
                    if (-not $label) { $label = "Unknown" }
                    $blank = 0
                    for ($r2 = $r + 1; $r2 -le $maxRow; $r2++) {
                        if ((& $tx $r2 $c).StartsWith("TOTAL") -or (& $tx $r2 ($c + 1)).StartsWith("TOTAL") -or (& $tx $r2 $c) -eq "INVOICE") { break }
                        $iv = & $g $r2 $c; $d = & $g $r2 ($c + 1); $a = Get-CellNumber (& $g $r2 ($c + 2))
                        if ($null -eq $iv -and $null -eq $d -and $null -eq (& $g $r2 ($c + 2))) { $blank++; if ($blank -gt 15) { break }; continue }
                        $blank = 0
                        $date = Get-CellDate $d
                        if ($null -eq $a -or $a -eq 0 -or (-not $date -and $null -eq $iv)) { continue }
                        $ivText = $(if ($iv -is [double] -and $iv -eq [Math]::Floor($iv)) { $iv.ToString("0", [System.Globalization.CultureInfo]::InvariantCulture) } else { Get-CellText $iv })
                        $k = "{0}|{1}|{2}|{3}" -f $label.ToUpper(), $ivText, $(if ($date) { $date.ToString("yyyyMMdd") } else { "" }), $a
                        if ($seen.ContainsKey($k)) { $dups++; continue }
                        $seen[$k] = 1
                        $rows.Add([PSCustomObject]@{ Month = $m; Label = $label; InvoiceNo = $(if ($ivText) { $ivText } else { $null }); InvoiceDate = $date
                            Amount = $a; SheetName = $ws.Name; SheetRow = $r2 })
                    }
                }
            }
        }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
    if (-not $year -and $FileName -match '(20\d{2})') { $year = [int]$Matches[1] }
    return [PSCustomObject]@{ Year = $year; Rows = $rows; Duplicates = $dups }
}

function Import-SupplierBills {
    # Returns @{ Files; Failed; Rows }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; Rows = 0 }
    if (-not (Test-Path $BillPath)) { return $out }
    $files = @(Get-ChildItem -Path $BillPath -File -Filter *.xlsx | Where-Object { $_.Name -notlike '~$*' } | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($BillArchive, $BillError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    Import-Module ImportExcel -ErrorAction Stop
    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false
        $tmp = Join-Path $env:TEMP ("bills_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
        try {
            Copy-Item -Path $file.FullName -Destination $tmp -Force
            $wb = Read-SupplierBillWorkbook -Path $tmp -FileName $file.Name
            if (-not $wb.Year) { throw "Year not known (title 'Fuel for month of January 2025' or the year in the file name)." }
            if ($wb.Rows.Count -eq 0) { throw "No invoices found (blocks headed Invoice | Date | Amount); nothing changed." }
            $dt = New-Object System.Data.DataTable
            foreach ($c in @(@("FuelYear", [int16]), @("MonthStart", [datetime]), @("SupplierLabel", [string]), @("InvoiceNo", [string]), @("InvoiceDate", [datetime]),
                             @("Amount", [decimal]), @("SheetName", [string]), @("SheetRow", [int]), @("SourceFile", [string]))) { [void]$dt.Columns.Add($c[0], $c[1]) }
            foreach ($x in $wb.Rows) {
                Add-ImportDataDay $x.InvoiceDate
                [void]$dt.Rows.Add([int16]$wb.Year, (Get-Date -Year $wb.Year -Month $x.Month -Day 1).Date, $x.Label,
                    $(if ($x.InvoiceNo) { $x.InvoiceNo } else { [DBNull]::Value }), $(if ($x.InvoiceDate) { $x.InvoiceDate } else { [DBNull]::Value }),
                    $x.Amount, $x.SheetName, $x.SheetRow, $file.Name)
            }
            $cmd = $Conn.CreateCommand(); $cmd.CommandText = "SELECT COUNT(*) FROM dbo.FuelSupplierBill WHERE FuelYear = $($wb.Year);"
            $before = [int]$cmd.ExecuteScalar()
            $tran = $Conn.BeginTransaction()
            try {
                $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                $cmd.CommandText = "DELETE FROM dbo.FuelSupplierBill WHERE FuelYear = $($wb.Year);"; [void]$cmd.ExecuteNonQuery()
                Write-Bulk -Conn $Conn -Table "dbo.FuelSupplierBill" -Data $dt -Transaction $tran
                $tran.Commit()
            }
            catch { try { $tran.Rollback() } catch { }; throw }
            $bySup = @($wb.Rows | Group-Object Label | ForEach-Object { "{0} {1} ({2:N2})" -f $_.Name, $_.Count, (($_.Group | Measure-Object Amount -Sum).Sum) }) -join ", "
            Write-Log ("{0}: {1} payables log: {2} invoice line(s), replaced {3}. {4}." -f $file.Name, $wb.Year, $dt.Rows.Count, $before, $bySup)
            if ($dt.Rows.Count -lt $before) { Write-Warning ("{0}: {1} rows now, {2} before for {3} (rows removed from the workbook?)." -f $file.Name, $dt.Rows.Count, $before, $wb.Year) }
            $out.Rows += $dt.Rows.Count
            $fileNote = "{0} invoice lines for {1} ({2} replaced)" -f $dt.Rows.Count, $wb.Year, $before
            $runCounts = @{ Received = ($dt.Rows.Count + $wb.Duplicates); Inserted = $dt.Rows.Count; Updated = 0; Rejected = 0; Duplicate = $wb.Duplicates; Skipped = 0 }
            $ok = $true
        }
        catch {
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message
        }
        finally { if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }
        $dest = $(if ($ok) { $BillArchive } else { $BillError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $(if ($ok) { "Success" } else { "Failed" }) -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

# ----------------------------------------------------------------------------
# Supplier invoices (PDF)
# ----------------------------------------------------------------------------
# First line of the invoice (upper case, starts with) -> supplier name as on the Yard Fuel sheet.
# Stinson invoices are recognised by www.wostinson.com (their own layout, Read-StinsonInvoice).
$InvoiceSupplierMap = [ordered]@{
    "DURHAM FUELS" = "Durham"
}
# Our account numbers per supplier. An invoice / statement for any other account (e.g. Stinson 62861) is not
# loaded: it is moved to NotOurs and logged. A supplier not listed here: every account is loaded.
$SupplierAccounts = @{
    "Stinson" = @("56624")
}
# Text in the "For Fuel or Service At" address -> site
$InvoiceSiteMap = [ordered]@{
    "SINCLAIR"   = "BRANTFORD"     # 76 Sinclair Blvd
    "BRANTFORD"  = "BRANTFORD"
    "BELLEVUE"   = "BELLEVILLE"    # 77 Bellevue Dr
    "BELLEVILLE" = "BELLEVILLE"
}

function Get-PdfText {
    param([string]$Path)
    if (-not (Test-Path $PdfToText)) { throw "pdftotext.exe not found at $PdfToText (Poppler, as used by Import-DriverPay.ps1)." }
    $out = Join-Path $env:TEMP ("yardinv_{0}.txt" -f [guid]::NewGuid().ToString("N"))
    try {
        # pdftotext prints warnings about damaged streams to stderr (this invoice does); with
        # ErrorActionPreference = Stop, PowerShell 5.1 would turn the first one into an error, so relax it here.
        $eap = $ErrorActionPreference; $ErrorActionPreference = "Continue"
        try { & $PdfToText -layout -enc UTF-8 $Path $out 2>&1 | Out-Null } finally { $ErrorActionPreference = $eap }
        if (-not (Test-Path $out)) { throw "pdftotext failed (exit $LASTEXITCODE)." }   # warnings about the PDF's streams are normal
        return @(Get-Content -Path $out -Encoding UTF8)
    }
    finally { if (Test-Path $out) { Remove-Item $out -Force -ErrorAction SilentlyContinue } }
}

function Get-Money {
    param([string]$Text, [string]$Label)
    $m = [regex]::Match($Text, '(?m)' + $Label + '[^:\r\n]*:\s*\$?\s*(-?[\d,]+\.\d{2})')
    if ($m.Success) { return [decimal]::Parse($m.Groups[1].Value.Replace(",", ""), [System.Globalization.CultureInfo]::InvariantCulture) }
    return $null
}

function Get-InvoiceProductType {
    param([string]$Description)
    if ($Description -match 'CARBON|TAX') { return "Tax" }          # carbon tax lines carry litres too: never counted as fuel
    if ($Description -match 'DEF|EXHAUST|UREA') { return "DEF" }
    if ($Description -match 'DIESEL|DSL|ULS') { return "Diesel" }
    return "Other"
}

function Read-StinsonInvoice {
    # W.O. Stinson single invoice (e.g. 566243012.pdf): "Account 56624", "23 December 2024  INVOICE  1817623",
    # lines "1  ULS #2 Clear Diesel  50577.0000  1.0630  [discount]  53763.35", SUBTOTAL / HST / TOTAL, delivery
    # point under the totals ("BELLEVILLE YARD - LOCK COMBO: ..." -> the combination is never stored).
    param([string[]]$Lines)
    $text = $Lines -join "`n"
    $inv = [ordered]@{ SupplierName = "W.O. Stinson & Son Ltd."; Supplier = "Stinson"; BOL = $null; FET = $null; PRT = $null; OtherTax = $null }
    $m = [regex]::Match($text, 'Account\s+(\d{3,})'); $inv.AccountNo = $(if ($m.Success) { $m.Groups[1].Value } else { $null })
    $m = [regex]::Match($text, '(\d{1,2}\s+[A-Za-z]+\s+\d{4})\s+([A-Z][A-Z ]*?)\s{2,}(\S+)')
    if (-not $m.Success) { throw "Stinson invoice: no invoice date / document type / reference line." }
    $docType = $m.Groups[2].Value.Trim()
    if ($docType -ne "INVOICE") { throw ("Stinson document type '{0}' not set up yet (only INVOICE); send a sample." -f $docType) }
    $inv.InvoiceNo = $m.Groups[3].Value
    $dt = [datetime]::MinValue
    foreach ($f in @("d MMMM yyyy", "dd MMMM yyyy", "d MMM yyyy", "dd MMM yyyy")) {
        if ([datetime]::TryParseExact(($m.Groups[1].Value -replace '\s+', ' '), $f, [System.Globalization.CultureInfo]::InvariantCulture, [System.Globalization.DateTimeStyles]::None, [ref]$dt)) { break }
    }
    if ($dt -eq [datetime]::MinValue) { throw "Stinson invoice date not recognised: '$($m.Groups[1].Value)'" }
    $inv.InvoiceDate = $dt.Date
    $money = { param($label) $mm = [regex]::Match($text, '(?m)' + $label + '\s+\$?(-?[\d,]+\.\d{2})\s*$'); if ($mm.Success) { [decimal]::Parse($mm.Groups[1].Value.Replace(",", ""), [System.Globalization.CultureInfo]::InvariantCulture) } else { $null } }
    $inv.SubTotal = & $money 'SUBTOTAL'
    $inv.HST      = & $money '(?<![A-Z/])HST'
    $inv.TotalDue = & $money '(?<!SUB)TOTAL'
    $inv.TaxTotal = $inv.HST
    if ($null -eq $inv.TotalDue) { throw "Stinson invoice: no TOTAL found." }

    $inv.Lines = New-Object System.Collections.Generic.List[object]
    $num = '-?[\d,]*\.\d+'
    $totalLine = -1
    for ($i = 0; $i -lt $Lines.Count; $i++) {
        $ln = $Lines[$i]
        if ($ln -match '(?<!SUB)TOTAL\s+-?[\d,]+\.\d{2}\s*$') { $totalLine = $i }
        $lm = [regex]::Match($ln, "^\s*(\d{1,3})\s+(\S.*?)\s{2,}($num)\s+($num)\s+(?:($num)\s+)?($num)\s*$")
        if (-not $lm.Success) { continue }
        $desc = $lm.Groups[2].Value.Trim()
        $inv.Lines.Add([PSCustomObject]@{
            Quantity = [decimal]::Parse($lm.Groups[3].Value.Replace(",", ""), [System.Globalization.CultureInfo]::InvariantCulture)
            Description = $desc; ProductType = (Get-InvoiceProductType $desc)
            UnitPrice = [decimal]::Parse($lm.Groups[4].Value.Replace(",", ""), [System.Globalization.CultureInfo]::InvariantCulture)
            Amount = [decimal]::Parse($lm.Groups[6].Value.Replace(",", ""), [System.Globalization.CultureInfo]::InvariantCulture) })
    }
    # card purchase (2026-12-10): "SHIPPED  CARD ENDING WITH 0185", the cardlock under the HST line ("CARDLOCK-NAPANEE")
    $inv.CardEnding = $null; $inv.Cardlock = $null
    $m = [regex]::Match($text, 'CARD ENDING WITH\s+(\d{3,})'); if ($m.Success) { $inv.CardEnding = $m.Groups[1].Value }
    $m = [regex]::Match($text, '(?m)^\s+CARDLOCK\s*-?\s*([A-Za-z][A-Za-z .''-]*?)\s*$'); if ($m.Success) { $inv.Cardlock = $m.Groups[1].Value.Trim() }
    # delivery point: the first address-looking line under the totals. Gate / lock codes are cut off and never stored
    # ("BELLEVILLE YARD - LOCK COMBO: ...", "BRANTFORDwest gate code...-key in shed ..."): only the text before them is kept.
    $inv.DeliveryAddress = $null; $inv.Site = $null
    if ($totalLine -ge 0) {
        $addr = New-Object System.Collections.Generic.List[string]
        foreach ($ln in $Lines[($totalLine + 1)..($Lines.Count - 1)]) {
            $t = $ln.Trim()
            if (-not $t -or $t -match '^(CLEAR DIESEL|Payable|www\.|NOTE:)' -or $t -match '\d+\.\d{2}') { continue }
            $t = ($t -replace '(?i)\s*-?\s*(west|east|north|south|front|back|main)?\s*(?<![A-Za-z])(gate|lock|door|key|combo)\b.*$', '' -replace '(?i)\bcode\b.*$', '').Trim(' ', '-', ':')
            if (-not $t) { continue }
            if (-not $inv.Site) { foreach ($k in $InvoiceSiteMap.Keys) { if ($t.ToUpper().Contains($k)) { $inv.Site = $InvoiceSiteMap[$k]; break } } }
            $addr.Add($t)
            if ($addr.Count -ge 2) { break }
        }
        if ($inv.Site) { $inv.DeliveryAddress = ($addr -join ", ") }
    }
    return $inv
}

function Read-FuelInvoice {
    param([string[]]$Lines)
    $text = $Lines -join "`n"
    if ($text -match 'BALANCE FORWARD') { throw "This is a statement, not an invoice: put it in $StatementPath." }
    if ($text -match 'wostinson\.com|W\.\s*O\.\s*STINSON') { return (Read-StinsonInvoice -Lines $Lines) }
    $inv = [ordered]@{}
    $first = @($Lines | Where-Object { $_.Trim() } | Select-Object -First 1)
    $inv.SupplierName = $(if ($first) { ([regex]::Split($first[0].Trim(), '\s{2,}'))[0] } else { "" })
    $inv.Supplier = $null
    foreach ($k in $InvoiceSupplierMap.Keys) { if ($inv.SupplierName.ToUpper().StartsWith($k)) { $inv.Supplier = $InvoiceSupplierMap[$k]; break } }
    if (-not $inv.Supplier) { throw ("Supplier '{0}' not set up (`$InvoiceSupplierMap); send a sample so its layout can be checked." -f $inv.SupplierName) }

    $get = { param($rx) $m = [regex]::Match($text, $rx); if ($m.Success) { $m.Groups[1].Value.Trim() } else { $null } }
    $inv.AccountNo = & $get 'Account #:\s*(\S+)'
    $inv.InvoiceNo = & $get 'Invoice #:\s*(\S+)'
    $d = & $get 'Invoice Date:\s*(\d{1,2}/\d{1,2}/\d{2,4})'
    $inv.InvoiceDate = $null
    if ($d) {
        # one format at a time: PowerShell 5.1 turns an @(...) list of formats into one string ("M/d/yy M/d/yyyy")
        $dt = [datetime]::MinValue
        foreach ($f in @("M/d/yy", "M/d/yyyy")) {
            if ([datetime]::TryParseExact($d, $f, [System.Globalization.CultureInfo]::InvariantCulture, [System.Globalization.DateTimeStyles]::None, [ref]$dt)) { $inv.InvoiceDate = $dt; break }
        }
        if (-not $inv.InvoiceDate) { throw "Invoice date not recognised: '$d'" }
    }
    $inv.BOL = & $get 'BOL#:\s*([^\s-]+)'
    $inv.SubTotal = Get-Money $text 'Sub Total'
    $inv.FET      = Get-Money $text 'FET'
    $inv.PRT      = Get-Money $text 'PRT'
    $inv.HST      = Get-Money $text '(?<![A-Za-z])HST(?=:)'
    $inv.TaxTotal = Get-Money $text 'Tax Total'
    $inv.TotalDue = Get-Money $text 'Total Due'
    $inv.OtherTax = $null
    if ($null -ne $inv.TaxTotal) {
        $other = $inv.TaxTotal - [decimal](0 + $inv.FET) - [decimal](0 + $inv.PRT) - [decimal](0 + $inv.HST)
        if ([Math]::Abs($other) -ge 0.01) { $inv.OtherTax = $other }
    }
    if (-not $inv.InvoiceNo) { throw "No 'Invoice #:' found." }
    if ($null -eq $inv.TotalDue) { throw "No 'Total Due:' found." }

    # delivery address: the lines from "For Fuel or Service At:"
    $inv.DeliveryAddress = $null; $inv.Site = $null
    for ($i = 0; $i -lt $Lines.Count; $i++) {
        if ($Lines[$i] -match 'For Fuel or Service At') {
            $addr = @($Lines[$i..([Math]::Min($i + 3, $Lines.Count - 1))] | ForEach-Object { ($_ -replace '^.*For Fuel or Service At:\s*', '').Trim() } | Where-Object { $_ })
            $inv.DeliveryAddress = ($addr -join ", ")
            break
        }
    }
    if ($inv.DeliveryAddress) {
        foreach ($k in $InvoiceSiteMap.Keys) { if ($inv.DeliveryAddress.ToUpper().Contains($k)) { $inv.Site = $InvoiceSiteMap[$k]; break } }
    }

    $inv.Lines = New-Object System.Collections.Generic.List[object]
    foreach ($ln in $Lines) {
        $m = [regex]::Match($ln, '^\s*(-?[\d,]+(?:\.\d+)?)\s{2,}(\S.*?)\s{2,}\$?(-?[\d,]+\.\d+)\s{2,}\$?(-?[\d,]+\.\d{2})\s*$')
        if (-not $m.Success) { continue }
        $desc = $m.Groups[2].Value.Trim()
        $inv.Lines.Add([PSCustomObject]@{
            Quantity = [decimal]::Parse($m.Groups[1].Value.Replace(",", ""), [System.Globalization.CultureInfo]::InvariantCulture)
            Description = $desc
            ProductType = (Get-InvoiceProductType $desc)
            UnitPrice = [decimal]::Parse($m.Groups[3].Value.Replace(",", ""), [System.Globalization.CultureInfo]::InvariantCulture)
            Amount = [decimal]::Parse($m.Groups[4].Value.Replace(",", ""), [System.Globalization.CultureInfo]::InvariantCulture) })
    }
    return $inv
}

function Find-SameInvoice {
    # Returns why the invoice is already in (same number, or the same delivery under another number: Stinson's
    # statement numbers bulk deliveries V6067850 while its invoice PDFs say 1817623), or $null.
    param($Conn, [string]$Supplier, [string]$InvoiceNo, $InvoiceDate, $Total)
    $cmd = $Conn.CreateCommand()
    $cmd.CommandText = @"
SELECT TOP (1) InvoiceNo, CASE WHEN InvoiceNo = @n THEN 1 ELSE 0 END AS SameNo
FROM dbo.FuelYardInvoice
WHERE Supplier = @s
  AND (InvoiceNo = @n OR (@d IS NOT NULL AND @t IS NOT NULL AND ABS(DATEDIFF(day, InvoiceDate, @d)) <= 1 AND TotalDue = @t))
ORDER BY CASE WHEN InvoiceNo = @n THEN 0 ELSE 1 END;
"@
    [void]$cmd.Parameters.AddWithValue("@s", $Supplier); [void]$cmd.Parameters.AddWithValue("@n", $InvoiceNo)
    $pd = $cmd.Parameters.Add("@d", [System.Data.SqlDbType]::Date); $pd.Value = $(if ($InvoiceDate) { $InvoiceDate } else { [DBNull]::Value })
    $pt = $cmd.Parameters.Add("@t", [System.Data.SqlDbType]::Decimal); $pt.Precision = 12; $pt.Scale = 2; $pt.Value = $(if ($null -ne $Total) { $Total } else { [DBNull]::Value })
    $t = New-Object System.Data.DataTable
    [void](New-Object System.Data.SqlClient.SqlDataAdapter($cmd)).Fill($t)
    if ($t.Rows.Count -eq 0) { return $null }
    if ([int]$t.Rows[0].SameNo -eq 1) { return "already loaded" }
    return ("same delivery (date and total) already loaded as invoice {0}" -f $t.Rows[0].InvoiceNo)
}

# ----------------------------------------------------------------------------
# Stinson invoice PDFs (2026-12-10): one PDF holds one or many invoices (56624312.pdf: a bulk delivery V6067434 and
# six cardlock purchases CN1226929xx, one invoice per page). Each page starts with the "OTTAWA HEAD OFFICE" letterhead.
#   card purchase ("CARD ENDING WITH 0185") -> dbo.FuelTransaction, Source 'Stinson', key = the invoice # (the same key
#       the monthly statement and the monthly card file use, so each purchase is loaded once). The full card number
#       comes from the Stinson cards already loaded that end with those digits (when only one does); the truck from
#       dbo.FuelCardVehicle, else the card file match in usp_FuelTransactionRefresh.
#   bulk delivery -> dbo.FuelYardInvoice + Line, as before (Find-SameInvoice skips one already in, e.g. from the statement).
# ----------------------------------------------------------------------------
function Test-StinsonText { param([string[]]$Lines) return (($Lines -join " ") -match 'wostinson\.com|W\.\s*O\.\s*STINSON') }

function Split-StinsonInvoices {
    # the PDF text -> one line array per invoice (a page with no invoice header is joined to the one before)
    param([string[]]$Lines)
    $chunks = New-Object System.Collections.Generic.List[object]
    $cur = New-Object System.Collections.Generic.List[string]
    foreach ($ln in $Lines) {
        if ($ln -match 'OTTAWA HEAD OFFICE' -and $cur.Count -gt 0 -and (($cur -join " ") -match 'DOCUMENT TYPE')) {
            $chunks.Add($cur.ToArray()); $cur = New-Object System.Collections.Generic.List[string]
        }
        $cur.Add($ln)
    }
    if ($cur.Count) { $chunks.Add($cur.ToArray()) }
    return , $chunks
}

function Resolve-StinsonCard {
    # "0185" -> the full Stinson card number when exactly one card loaded so far ends with it, else "...0185"
    param($Conn, [string]$Ending)
    $cmd = $Conn.CreateCommand()
    $cmd.CommandText = @"
SELECT DISTINCT C FROM (
    SELECT CardNumber AS C FROM dbo.FuelTransaction WHERE Source = 'Stinson' AND LEN(CardNumber) > 8 AND CardNumber LIKE '%' + @e
    UNION SELECT CardNumber FROM dbo.FuelCardVehicle WHERE Supplier = 'Stinson' AND CardNumber LIKE '%' + @e
) X;
"@
    [void]$cmd.Parameters.AddWithValue("@e", $Ending)
    $t = New-Object System.Data.DataTable; [void](New-Object System.Data.SqlClient.SqlDataAdapter($cmd)).Fill($t)
    if ($t.Rows.Count -eq 1) { return [string]$t.Rows[0][0] }
    return ("..." + $Ending)
}

function Save-StinsonBulkInvoice {
    # returns "New" or "Duplicate"
    param($Conn, $Inv, [string]$FileName)
    $nz = { param($v) if ($null -eq $v) { [DBNull]::Value } else { $v } }
    $same = Find-SameInvoice -Conn $Conn -Supplier $Inv.Supplier -InvoiceNo $Inv.InvoiceNo -InvoiceDate $Inv.InvoiceDate -Total $Inv.TotalDue
    if ($same) { Write-Log ("{0}: Stinson bulk invoice {1}: {2}, skipped." -f $FileName, $Inv.InvoiceNo, $same); return "Duplicate" }
    if (-not $Inv.Site) { Write-Warning ("{0}: Stinson invoice {1}: site not recognised from the delivery address (`$InvoiceSiteMap)." -f $FileName, $Inv.InvoiceNo) }
    Test-InvoiceSite -Conn $Conn -FileName $FileName -Inv $Inv
    $tran = $Conn.BeginTransaction()
    try {
        $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
        $cmd.CommandText = @"
INSERT INTO dbo.FuelYardInvoice (Supplier, SupplierName, AccountNo, InvoiceNo, InvoiceDate, BOL, Site, DeliveryAddress,
    SubTotal, FET, PRT, HST, OtherTax, TaxTotal, TotalDue, SourceFile)
VALUES (@Supplier, @SupplierName, @AccountNo, @InvoiceNo, @InvoiceDate, @BOL, @Site, @DeliveryAddress,
    @SubTotal, @FET, @PRT, @HST, @OtherTax, @TaxTotal, @TotalDue, @SourceFile);
SELECT CAST(SCOPE_IDENTITY() AS int);
"@
        foreach ($k in @("Supplier", "SupplierName", "AccountNo", "InvoiceNo", "InvoiceDate", "BOL", "Site", "DeliveryAddress",
                         "SubTotal", "FET", "PRT", "HST", "OtherTax", "TaxTotal", "TotalDue")) { [void]$cmd.Parameters.AddWithValue("@$k", (& $nz $Inv[$k])) }
        [void]$cmd.Parameters.AddWithValue("@SourceFile", $FileName)
        $id = [int]$cmd.ExecuteScalar()
        $n = 0
        foreach ($l in $Inv.Lines) {
            $n++
            $c2 = $Conn.CreateCommand(); $c2.Transaction = $tran
            $c2.CommandText = "INSERT INTO dbo.FuelYardInvoiceLine (FuelYardInvoiceID, LineNumber, Quantity, Description, ProductType, UnitPrice, Amount) VALUES (@i, @n, @q, @d, @p, @u, @a);"
            [void]$c2.Parameters.AddWithValue("@i", $id); [void]$c2.Parameters.AddWithValue("@n", $n)
            [void]$c2.Parameters.AddWithValue("@q", $l.Quantity); [void]$c2.Parameters.AddWithValue("@d", $l.Description)
            [void]$c2.Parameters.AddWithValue("@p", $l.ProductType); [void]$c2.Parameters.AddWithValue("@u", $l.UnitPrice)
            [void]$c2.Parameters.AddWithValue("@a", $l.Amount)
            [void]$c2.ExecuteNonQuery()
        }
        $tran.Commit()
    }
    catch { try { $tran.Rollback() } catch { }; throw }
    $litres = [decimal]0; foreach ($l in $Inv.Lines) { if ($l.ProductType -ne "Tax") { $litres += $l.Quantity } }
    Write-Log ("{0}: Stinson bulk invoice {1}, {2}, {3}: {4:N0} L, total {5:N2}." -f $FileName, $Inv.InvoiceNo, $Inv.InvoiceDate.ToString("yyyy-MM-dd"), $Inv.Site, $litres, $Inv.TotalDue)
    return "New"
}

function Save-StinsonCardInvoice {
    # returns @{ New; Duplicate }: one FuelTransaction row per fuel line (the carbon tax line is not fuel)
    param($Conn, $Inv, [string]$FileName)
    $nz = { param($v) if ($null -eq $v -or $v -eq "") { [DBNull]::Value } else { $v } }
    $res = @{ New = 0; Duplicate = 0 }
    $card = Resolve-StinsonCard -Conn $Conn -Ending $Inv.CardEnding
    $fuel = @($Inv.Lines | Where-Object { $_.ProductType -ne "Tax" -and $_.Quantity -gt 0 })
    if (-not $fuel.Count) { Write-Warning ("{0}: Stinson invoice {1} (card {2}) has no fuel line." -f $FileName, $Inv.InvoiceNo, $card); return $res }
    $i = 0
    foreach ($l in $fuel) {
        $i++
        $key = $(if ($i -eq 1) { $Inv.InvoiceNo } else { "{0}#{1}" -f $Inv.InvoiceNo, $i })
        $share = $(if ($fuel.Count -eq 1 -or $Inv.SubTotal -eq 0) { [decimal]1 } else { [decimal]$l.Amount / [decimal]$Inv.SubTotal })
        $hst = $(if ($null -ne $Inv.HST) { [Math]::Round([decimal]$Inv.HST * $share, 2) } else { $null })
        $cmd = $Conn.CreateCommand()
        $cmd.CommandText = @"
INSERT INTO dbo.FuelTransaction (Source, Direction, SourceKey, TransDate, VehicleNumber, CardNumber, Location, City, Supplier,
    ProductType, ProductName, Litres, UnitPrice, SubTotal, HST, TaxTotal, Amount, InvoiceNo, Account, SourceFile)
SELECT 'Stinson', 'Truck', @key, @date,
       (SELECT TOP (1) VehicleNumber FROM dbo.FuelCardVehicle WHERE Supplier = 'Stinson' AND CardNumber = @card ORDER BY CASE Method WHEN 'Manual' THEN 0 ELSE 1 END),
       @card, @loc, @city, 'Stinson', @ptype, @prod, @qty, @price, @net, @hst, @hst, @amt, @inv, @acct, @file
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelTransaction WHERE Source = 'Stinson' AND SourceKey = @key);
"@
        $vals = [ordered]@{ "@key" = $key; "@date" = $Inv.InvoiceDate; "@card" = $card
            "@loc" = $(if ($Inv.Cardlock) { "Stinson cardlock, " + $Inv.Cardlock } else { "Stinson cardlock" }); "@city" = $Inv.Cardlock
            "@ptype" = $l.ProductType; "@prod" = $l.Description; "@qty" = $l.Quantity; "@price" = $l.UnitPrice; "@net" = $l.Amount
            "@hst" = $hst; "@amt" = $(if ($null -ne $hst) { [decimal]$l.Amount + $hst } else { $null }); "@inv" = $Inv.InvoiceNo; "@acct" = $Inv.AccountNo; "@file" = $FileName }
        foreach ($k in $vals.Keys) { [void]$cmd.Parameters.AddWithValue($k, (& $nz $vals[$k])) }
        if ($cmd.ExecuteNonQuery() -gt 0) { $res.New++ } else { $res.Duplicate++ }
        Add-ImportDataDay $Inv.InvoiceDate
    }
    return $res
}

function Import-StinsonInvoiceText {
    # every invoice in a Stinson PDF. Returns @{ Note; Counts; NotOurs; New; Duplicate }
    param($Conn, [string[]]$Lines, [string]$FileName)
    $chunks = Split-StinsonInvoices -Lines $Lines
    $r = @{ New = 0; Duplicate = 0; NotOurs = $false; Note = $null; Counts = $null }
    $cardNew = 0; $cardDup = 0; $bulkNew = 0; $bulkDup = 0; $notOurs = 0; $read = 0
    $accts = $SupplierAccounts["Stinson"]
    foreach ($ch in $chunks) {
        $inv = Read-StinsonInvoice -Lines $ch
        $read++
        Add-ImportDataDay $inv.InvoiceDate
        if ($accts -and -not $inv.AccountNo) { throw ("Stinson invoice {0}: no account number, so it can't be checked as ours: not loaded." -f $inv.InvoiceNo) }
        if ($accts -and ($accts -notcontains $inv.AccountNo)) {
            $notOurs++; Write-Log ("{0}: Stinson invoice {1} is for account {2}, not ours: not loaded." -f $FileName, $inv.InvoiceNo, $inv.AccountNo); continue
        }
        if ($inv.CardEnding) { $x = Save-StinsonCardInvoice -Conn $Conn -Inv $inv -FileName $FileName; $cardNew += $x.New; $cardDup += $x.Duplicate }
        elseif ((Save-StinsonBulkInvoice -Conn $Conn -Inv $inv -FileName $FileName) -eq "New") { $bulkNew++ } else { $bulkDup++ }
    }
    $r.NotOurs = ($notOurs -gt 0 -and $notOurs -eq $read)
    $r.New = $cardNew + $bulkNew; $r.Duplicate = $cardDup + $bulkDup
    $r.Note = "Stinson invoices: {0} read, {1} card purchase(s) + {2} bulk inserted, {3} duplicate{4}" -f $read, $cardNew, $bulkNew, ($cardDup + $bulkDup), $(if ($notOurs) { ", $notOurs not ours" } else { "" })
    $r.Counts = @{ Received = $read; Inserted = ($cardNew + $bulkNew); Updated = 0; Rejected = 0; Duplicate = ($cardDup + $bulkDup); Skipped = $notOurs }
    Write-Log ("{0}: {1}." -f $FileName, $r.Note)
    return $r
}

function Import-InvoicePdfs {
    # Returns @{ Files; Failed; New; Skipped }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Skipped = 0; NotOurs = 0 }
    if (-not (Test-Path $InvoicePath)) { return $out }
    $files = @(Get-ChildItem -Path $InvoicePath -File -Filter *.pdf | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($InvoiceArchive, $InvoiceError, $InvoiceNotOurs)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    $nz = { param($v) if ($null -eq $v) { [DBNull]::Value } else { $v } }

    foreach ($file in $files) {
        $out.Files++
        $fileResult = $null; $fileNote = $null; $runCounts = $null; $fileStart = Get-Date
        $ok = $false; $lines = $null; $notOurs = $false
        try {
            $lines = Get-PdfText -Path $file.FullName
            if ((Test-StinsonText $lines) -and -not (($lines -join " ") -match 'BALANCE FORWARD')) {
                # Stinson invoice PDF (one or many invoices, cardlock or bulk), 2026-12-10. New home: $StatementPath.
                $si = Import-StinsonInvoiceText -Conn $Conn -Lines $lines -FileName $file.Name
                $fileNote = $si.Note; $runCounts = $si.Counts
                if ($si.NotOurs) { $notOurs = $true; $out.NotOurs++ } else { $ok = $true; $out.New += $si.New; $out.Skipped += $si.Duplicate }
                if ($si.New -eq 0 -and $si.Duplicate -gt 0 -and -not $si.NotOurs) { $fileResult = "Duplicate" }
            }
            else {
            $inv = Read-FuelInvoice -Lines $lines
            Add-ImportDataDay $inv.InvoiceDate          # FeedRun DataFrom / DataTo (2026-12-02)

            $same = Find-SameInvoice -Conn $Conn -Supplier $inv.Supplier -InvoiceNo $inv.InvoiceNo -InvoiceDate $inv.InvoiceDate -Total $inv.TotalDue
            $accts = $SupplierAccounts[$inv.Supplier]
            if ($accts -and -not $inv.AccountNo) { throw ("No account number found on the {0} invoice, so it can't be checked as ours: not loaded." -f $inv.Supplier) }
            if ($accts -and ($accts -notcontains $inv.AccountNo)) {
                $out.NotOurs++; $notOurs = $true
                $fileNote = "{0} invoice {1} is for account {2}, not loaded" -f $inv.Supplier, $inv.InvoiceNo, $inv.AccountNo
                $runCounts = @{ Received = 1; Inserted = 0; Updated = 0; Rejected = 0; Duplicate = 0; Skipped = 1 }
                Write-Log ("{0}: {1} invoice {2} is for account {3}, not ours ({4}): not loaded, moved to NotOurs." -f $file.Name, $inv.Supplier, $inv.InvoiceNo, $inv.AccountNo, ($accts -join ", "))
            }
            elseif ($same) {
                $out.Skipped++
                $fileResult = "Duplicate"; $fileNote = "{0} invoice {1}: {2}, 0 rows inserted, 1 duplicate" -f $inv.Supplier, $inv.InvoiceNo, $same
                $runCounts = @{ Received = 1; Inserted = 0; Updated = 0; Rejected = 0; Duplicate = 1; Skipped = 0 }
                Write-Log ("{0}: {1} invoice {2}: {3}, skipped." -f $file.Name, $inv.Supplier, $inv.InvoiceNo, $same)
                $ok = $true
            }
            else {
                $sumLines = [decimal]0; foreach ($l in $inv.Lines) { $sumLines += $l.Amount }
                if ($inv.Lines.Count -eq 0) { Write-Warning ("{0}: no product lines read." -f $file.Name) }
                elseif ($null -ne $inv.SubTotal -and [Math]::Abs($sumLines - $inv.SubTotal) -gt 0.02) { Write-Warning ("{0}: lines add up to {1} but Sub Total is {2}." -f $file.Name, $sumLines, $inv.SubTotal) }
                if ($null -ne $inv.SubTotal -and $null -ne $inv.TaxTotal -and [Math]::Abs($inv.SubTotal + $inv.TaxTotal - $inv.TotalDue) -gt 0.02) {
                    Write-Warning ("{0}: Sub Total + Tax Total <> Total Due ({1} + {2} vs {3})." -f $file.Name, $inv.SubTotal, $inv.TaxTotal, $inv.TotalDue)
                }
                if (-not $inv.Site) { Write-Warning ("{0}: site not recognised from the delivery address '{1}' (`$InvoiceSiteMap)." -f $file.Name, $inv.DeliveryAddress) }
                Test-InvoiceSite -Conn $Conn -FileName $file.Name -Inv $inv

                $tran = $Conn.BeginTransaction()
                try {
                    $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                    $cmd.CommandText = @"
INSERT INTO dbo.FuelYardInvoice (Supplier, SupplierName, AccountNo, InvoiceNo, InvoiceDate, BOL, Site, DeliveryAddress,
    SubTotal, FET, PRT, HST, OtherTax, TaxTotal, TotalDue, SourceFile)
VALUES (@Supplier, @SupplierName, @AccountNo, @InvoiceNo, @InvoiceDate, @BOL, @Site, @DeliveryAddress,
    @SubTotal, @FET, @PRT, @HST, @OtherTax, @TaxTotal, @TotalDue, @SourceFile);
SELECT CAST(SCOPE_IDENTITY() AS int);
"@
                    foreach ($k in @("Supplier", "SupplierName", "AccountNo", "InvoiceNo", "InvoiceDate", "BOL", "Site", "DeliveryAddress",
                                     "SubTotal", "FET", "PRT", "HST", "OtherTax", "TaxTotal", "TotalDue")) {
                        [void]$cmd.Parameters.AddWithValue("@$k", (& $nz $inv[$k]))
                    }
                    [void]$cmd.Parameters.AddWithValue("@SourceFile", $file.Name)
                    $id = [int]$cmd.ExecuteScalar()
                    $n = 0
                    foreach ($l in $inv.Lines) {
                        $n++
                        $c2 = $Conn.CreateCommand(); $c2.Transaction = $tran
                        $c2.CommandText = "INSERT INTO dbo.FuelYardInvoiceLine (FuelYardInvoiceID, LineNumber, Quantity, Description, ProductType, UnitPrice, Amount) VALUES (@i, @n, @q, @d, @p, @u, @a);"
                        [void]$c2.Parameters.AddWithValue("@i", $id); [void]$c2.Parameters.AddWithValue("@n", $n)
                        [void]$c2.Parameters.AddWithValue("@q", $l.Quantity); [void]$c2.Parameters.AddWithValue("@d", $l.Description)
                        [void]$c2.Parameters.AddWithValue("@p", $l.ProductType); [void]$c2.Parameters.AddWithValue("@u", $l.UnitPrice)
                        [void]$c2.Parameters.AddWithValue("@a", $l.Amount)
                        [void]$c2.ExecuteNonQuery()
                    }
                    $tran.Commit()
                }
                catch { try { $tran.Rollback() } catch { }; throw }
                $out.New++
                $fileNote = "{0} invoice {1}: 1 invoice + {2} lines inserted, 0 duplicate" -f $inv.Supplier, $inv.InvoiceNo, $inv.Lines.Count
                $runCounts = @{ Received = 1; Inserted = 1; Updated = 0; Rejected = 0; Duplicate = 0; Skipped = 0 }
                $litres = [decimal]0; foreach ($l in $inv.Lines) { $litres += $l.Quantity }
                Write-Log ("{0}: {1} invoice {2}, {3}, {4}: {5:N0} L, total {6:N2}." -f $file.Name, $inv.Supplier, $inv.InvoiceNo,
                    $(if ($inv.InvoiceDate) { $inv.InvoiceDate.ToString("yyyy-MM-dd") } else { "no date" }), $inv.Site, $litres, $inv.TotalDue)
                $ok = $true
            }
            }
        }
        catch {
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message
            if ($lines) { try { $lines | Set-Content -Path (Join-Path $InvoiceError ([IO.Path]::GetFileNameWithoutExtension($file.Name) + "_text.txt")) -Encoding UTF8 } catch { } }
        }
        $dest = $(if ($notOurs) { $InvoiceNotOurs } elseif ($ok) { $InvoiceArchive } else { $InvoiceError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $(if ($fileResult) { $fileResult } elseif ($notOurs) { "NotOurs" } elseif ($ok) { "Success" } else { "Failed" }) -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

# ----------------------------------------------------------------------------
# PetroPass daily reports (PDF) -> dbo.FuelTransaction
# ----------------------------------------------------------------------------
function ConvertTo-PPDecimal {
    param([string]$Text)
    if ([string]::IsNullOrWhiteSpace($Text)) { return $null }
    return [decimal]::Parse($Text.Replace(",", "").Replace("$", ""), [System.Globalization.CultureInfo]::InvariantCulture)
}

function ConvertTo-PPTime {
    param([string]$Text)
    $t = ($Text -replace '\s+', ' ').Trim()
    $dt = [datetime]::MinValue
    foreach ($f in @("yyyy/MM/dd HH:mm", "yyyy/MM/dd H:mm")) {
        if ([datetime]::TryParseExact($t, $f, [System.Globalization.CultureInfo]::InvariantCulture, [System.Globalization.DateTimeStyles]::None, [ref]$dt)) { return $dt }
    }
    throw "Purchase date/time not recognised: '$t'"
}

function Get-PPProductType {
    param([string]$Product)
    if ($Product -match 'DEF') { return "DEF" }
    if ($Product -match 'DSL|DIESEL') { return "Diesel" }
    return "Other"
}

function Read-PetroPassReport {
    # Returns @{ Kind = Purchases / Odometer / Pricing; Account; Rows; GrandLitres; GrandAmount }
    param([string[]]$Lines)
    $r = @{ Kind = $null; Layout = $null; Account = $null; Rows = New-Object System.Collections.Generic.List[object]; GrandLitres = $null; GrandAmount = $null
            Unread = New-Object System.Collections.Generic.List[string] }      # dated lines that couldn't be read (FeedRun: Rejected)
    # a minus sign some PDF text tools give as a Unicode minus / dash (2026-11-26)
    $Lines = @($Lines | ForEach-Object { ([string]$_) -replace '[\u2212\u2013\u2012]', '-' })
    $text = $Lines -join "`n"
    if ($text -match 'Purchase Details by Card') { $r.Kind = "Purchases"; $r.Layout = "ByCard" }
    elseif ($text -match 'Purchase Details by Date') { $r.Kind = "Purchases"; $r.Layout = "ByDate" }
    elseif ($text -match 'Odometer Report') { $r.Kind = "Odometer" }
    elseif ($text -match 'Fuel Pricing Report') { $r.Kind = "Pricing" }
    else { throw "Not a PetroPass 'Purchase Details by Card' / 'by Date', 'Odometer Report' or 'Fuel Pricing Report'." }
    $m = [regex]::Match($text, 'Account:\s*(.+?)\s*(\r?\n|$)')
    if ($m.Success) { $r.Account = $m.Groups[1].Value.Trim() }
    # the foot and head of a page ("26-Nov-2026 08:41   Page: 13 / 16   Purchase Details by Date") are never the rest of a wrapped address (2027-01-01)
    $pageLine = '(?i)\d{1,2}-[A-Z]{3}-\d{4}\s+\d{1,2}:\d{2}|\bPage\s*:?\s*\d+\s*(/|of)\s*\d+|Purchase Details by|^Account\s*:'

    if ($r.Kind -eq "Purchases" -and $r.Layout -eq "ByDate") {
        # Purchase Details by Date (2026-11-26): Date  Card  Time  Product  Volume  Amount  Document  Location (type, address,
        # city, prov)  Misc (= truck)  Odometer. No driver. Same rows / key as the by-Card report, so the two never double up.
        $rx = '^\s*(\d{4}/\d{2}/\d{2})\s+(\d{3,6})\s+(\d{1,2}:\d{2})\s+(.+?)\s{2,}(-?[\d,]+\.\d+)\s+(-?[\d,]+\.\d{2})\s+(\S+)\s+(.*)$'
        $last = $null
        foreach ($ln in $Lines) {
            $m = [regex]::Match($ln, $rx)
            if ($m.Success) {
                $parts = @([regex]::Split($m.Groups[8].Value.Trim(), '\s{2,}'))
                $pi = -1
                for ($k = $parts.Count - 1; $k -ge 1; $k--) { if ($parts[$k] -match '^[A-Z]{2}$') { $pi = $k; break } }
                $misc = $null; $odo = $null; $city = $null; $prov = $null; $addrParts = $parts
                if ($pi -ge 1) {
                    $prov = $parts[$pi]
                    $after = @(); if ($pi -lt $parts.Count - 1) { $after = @($parts[($pi + 1)..($parts.Count - 1)]) }
                    if ($after.Count -ge 2) { $misc = $after[0]; $odo = $after[-1] }
                    elseif ($after.Count -eq 1) { if ($after[0] -match '^\d{6,}$') { $odo = $after[0] } else { $misc = $after[0] } }
                    $addrParts = @($parts[0..($pi - 1)])
                    if ($addrParts.Count -ge 2) { $city = $addrParts[-1]; $addrParts = @($addrParts[0..($addrParts.Count - 2)]) }
                }
                $last = [PSCustomObject]@{
                    Card = $m.Groups[2].Value; Driver = $null; Time = ConvertTo-PPTime ($m.Groups[1].Value + " " + $m.Groups[3].Value)
                    Product = $m.Groups[4].Value.Trim(); Litres = ConvertTo-PPDecimal $m.Groups[5].Value; Amount = ConvertTo-PPDecimal $m.Groups[6].Value
                    Document = $m.Groups[7].Value; Address = (($addrParts -join " ") -replace '^[A-Z]\s+', '')
                    City = $city; Province = $prov
                    Misc = $(if ($misc) { $misc } else { $null }); Odometer = $(if ($odo -match '^\d+$') { [int]$odo } else { $null }) }
                $r.Rows.Add($last)
                continue
            }
            $t = $ln.Trim()
            if ($t -match '^\d{4}/\d{2}/\d{2}\s') { Write-Warning ("PetroPass Purchase Details by Date: row not read: '{0}'" -f $t); $r.Unread.Add($t); $last = $null; continue }
            if ($t -match '^(Total for|Grand Total)') {
                if ($t -match '^Grand Total') {
                    $g = @([regex]::Matches($t, '-?[\d,]+\.\d+') | ForEach-Object { ConvertTo-PPDecimal $_.Value })
                    if ($g.Count -ge 2) { $r.GrandLitres = $g[0]; $r.GrandAmount = $g[1] }
                }
                $last = $null; continue
            }
            if ($t -match $pageLine) { $last = $null; continue }
            if ($last -and $t -and ($ln.Length - $ln.TrimStart().Length) -gt 60 -and $t -notmatch '\d+\.\d{2}') {
                $last.Address = $last.Address + " " + $t
            }
        }
    }
    elseif ($r.Kind -eq "Purchases") {
        $rx = '^\s*(\d{3,6})\s{2,}(.+?)\s{2,}(\d{4}/\d{2}/\d{2}\s+\d{1,2}:\d{2})\s{2,}(.+?)\s{2,}(-?[\d,]+\.\d+)\s+(-?[\d,]+\.\d{2})\s+(\S+)\s{2,}(.*)$'
        $last = $null
        foreach ($ln in $Lines) {
            $m = [regex]::Match($ln, $rx)
            if ($m.Success) {
                $parts = @([regex]::Split($m.Groups[8].Value.Trim(), '\s{2,}'))
                $misc = $null; $odo = $null; $loc = $parts
                if ($parts.Count -ge 5 -and $parts[-1] -match '^\d+$') { $odo = $parts[-1]; $misc = $parts[-2]; $loc = @($parts[0..($parts.Count - 3)]) }
                elseif ($parts[-1] -match '^\d+$') { $odo = $parts[-1]; $loc = @($parts[0..($parts.Count - 2)]) }
                $addr = ($loc[0] -replace '^[A-Z]\s+', '')       # "P 740 PARKDALE AVE N" -> site type letter dropped
                $last = [PSCustomObject]@{
                    Card = $m.Groups[1].Value; Driver = $m.Groups[2].Value.Trim(); Time = ConvertTo-PPTime $m.Groups[3].Value
                    Product = $m.Groups[4].Value.Trim(); Litres = ConvertTo-PPDecimal $m.Groups[5].Value; Amount = ConvertTo-PPDecimal $m.Groups[6].Value
                    Document = $m.Groups[7].Value; Address = $addr
                    City = $(if ($loc.Count -ge 3) { $loc[1] } elseif ($loc.Count -eq 2) { $loc[1] } else { $null })
                    Province = $(if ($loc.Count -ge 3 -and $loc[-1] -match '^[A-Z]{2}$') { $loc[-1] } else { $null })
                    Misc = $misc; Odometer = $(if ($odo) { [int]$odo } else { $null }) }
                $r.Rows.Add($last)
                continue
            }
            if ($ln -match '^\s*(Total for Card|Grand Total)') { $last = $null; continue }
            if ($ln.Trim() -match $pageLine) { $last = $null; continue }
            # a wrapped address ("STREET" alone, far to the right) belongs to the row above
            if ($last -and $ln.Trim() -and ($ln.Length - $ln.TrimStart().Length) -gt 60 -and $ln.Trim() -notmatch '\d+\.\d{2}') {
                $last.Address = $last.Address + " " + $ln.Trim()
            }
        }
    }
    elseif ($r.Kind -eq "Odometer") {
        foreach ($ln in $Lines) {
            $m = [regex]::Match($ln, '^\s*(\d{3,6})\s+(\d{4}/\d{2}/\d{2}\s+\d{1,2}:\d{2})\s+(.*)$')
            if (-not $m.Success) { continue }
            $p = @([regex]::Split($m.Groups[3].Value.Trim(), '\s{2,}'))
            if ($p.Count -lt 5) { continue }
            $r.Rows.Add([PSCustomObject]@{ Card = $m.Groups[1].Value; Time = ConvertTo-PPTime $m.Groups[2].Value; Document = $p[0]
                Odometer = [int]$p[1]; Product = $p[2]; Litres = ConvertTo-PPDecimal $p[3] })
        }
    }
    elseif ($r.Kind -eq "Pricing") {
        # Fuel Pricing Report (2026-11-26): one row per purchase with the tax split, no time / driver / truck.
        #   Date  Card  Product  Location  City  Prov  Channel  Volume  Price  FET  PFT  FCT/PCT  Urban  ExGST  GST/HST  PST  Fuel$
        # FET / PFT / FCT-PCT / Urban are memo rates per litre (already in the price); Ex GST/HST + GST/HST + PST = Fuel $.
        # Any date range: the daily report (yesterday) or one file for a whole year.
        $num = '-?[\d,]*\.\d+'
        $rx = "^\s*(\d{4}/\d{2}/\d{2})\s+(\d{3,6})\s+(.+?)\s+((?:$num\s+){9}$num)\s*$"
        $last = $null
        foreach ($ln in $Lines) {
            $m = [regex]::Match($ln, $rx)
            if ($m.Success) {
                $mid = @([regex]::Split($m.Groups[3].Value.Trim(), '\s{2,}'))
                $n = @([regex]::Split($m.Groups[4].Value.Trim(), '\s+') | ForEach-Object { ConvertTo-PPDecimal $_ })
                $loc = $null; $city = $null; $prov = $null; $chan = $null
                if ($mid.Count -ge 3) {
                    $chan = $mid[-1]; $prov = $mid[-2]
                    $between = @(); if ($mid.Count -gt 3) { $between = @($mid[1..($mid.Count - 3)]) }
                    if ($between.Count -ge 2) { $loc = ($between[0..($between.Count - 2)] -join " "); $city = $between[-1] }
                    elseif ($between.Count -eq 1) { $loc = $between[0] }
                }
                $dt = [datetime]::MinValue
                if (-not [datetime]::TryParseExact($m.Groups[1].Value, "yyyy/MM/dd", [System.Globalization.CultureInfo]::InvariantCulture, [System.Globalization.DateTimeStyles]::None, [ref]$dt)) {
                    throw "Pricing row date not recognised: '$($m.Groups[1].Value)'"
                }
                $last = [PSCustomObject]@{ Date = $dt.Date; Card = $m.Groups[2].Value; Product = $mid[0].Trim(); Address = $loc; City = $city
                    Province = $(if ($prov -match '^[A-Z]{2}$') { $prov } else { $null }); Channel = $chan
                    Litres = $n[0]; Price = $n[1]; FETRate = $n[2]; PFTRate = $n[3]; CarbonRate = $n[4]; UrbanRate = $n[5]
                    ExTax = $n[6]; HST = $n[7]; PST = $n[8]; Amount = $n[9] }
                $r.Rows.Add($last)
                continue
            }
            $t = $ln.Trim()
            if ($t -match '^Grand\b' -and $t -match '\d') {
                $g = @([regex]::Matches($t, $num) | ForEach-Object { ConvertTo-PPDecimal $_.Value })
                if ($g.Count -ge 2) { $r.GrandLitres = $g[0]; $r.GrandAmount = $g[-1] }
                $last = $null; continue
            }
            if ($t -match '^\d{4}/\d{2}/\d{2}\s') { Write-Warning ("PetroPass Fuel Pricing Report: row not read: '{0}'" -f $t); $r.Unread.Add($t); $last = $null; continue }
            if ($t -match 'Summary|Total|Avg|Price|purchase|Page') { $last = $null; continue }
            # a wrapped address ("STREET" alone, under the Location column) belongs to the row above
            $indent = $ln.Length - $ln.TrimStart().Length
            if ($last -and $t -and $indent -ge 25 -and $indent -le 60 -and $t -match "^[A-Za-z0-9 .,'&#/-]+$" -and $t -notmatch '\d\.\d') {
                $last.Address = (($last.Address + " " + $t).Trim())
            }
        }
    }
    return $r
}

function Import-PetroPassPdfs {
    # Returns @{ Files; Failed; New; Skipped; Odometers; Priced }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Skipped = 0; Odometers = 0; Priced = 0 }
    if (-not (Test-Path $PetroPassPath)) { return $out }
    $files = @(Get-ChildItem -Path $PetroPassPath -File -Filter *.pdf | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($PetroPassArchive, $PetroPassError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }

    # read every file first, so purchases are loaded before the odometer reports that update them
    $docs = @()
    foreach ($file in $files) {
        $d = [PSCustomObject]@{ File = $file; Lines = $null; Report = $null; Error = $null; Ok = $false }
        try { $d.Lines = Get-PdfText -Path $file.FullName; $d.Report = Read-PetroPassReport -Lines $d.Lines }
        catch { $d.Error = $_.Exception.Message }
        $docs += $d
    }
    $ordered = @($docs | Sort-Object { if ($_.Report -and $_.Report.Kind -eq "Purchases") { 0 } elseif ($_.Report -and $_.Report.Kind -eq "Odometer") { 1 }
                                       elseif ($_.Report) { 2 } else { 3 } })

    foreach ($d in $ordered) {
        $out.Files++
        $fileResult = $null; $fileNote = $null; $runCounts = $null; $fileStart = Get-Date
        $file = $d.File
        try {
            if ($d.Error) { throw $d.Error }
            $rep = $d.Report
            $unread = $rep.Unread.Count
            foreach ($x in $rep.Rows) {                 # FeedRun DataFrom / DataTo: the purchase days on the report (2026-12-02)
                if ($x.PSObject.Properties['Time']) { Add-ImportDataDay $x.Time } elseif ($x.PSObject.Properties['Date']) { Add-ImportDataDay $x.Date }
            }
            foreach ($u in $rep.Unread) {
                Add-RowException -RecordKey (($u -split '\s+')[0..1] -join " ") -FieldName "row" -OriginalValue $u -ErrorCode "ROW_NOT_READ" `
                    -ErrorText "A dated line on the PetroPass report couldn't be read, so this purchase isn't loaded. Send the report to the Data chat." -OriginalLine $u
            }
            if ($rep.Rows.Count -eq 0) {
                Write-Log ("{0}: PetroPass {1} report with no purchases." -f $file.Name, $rep.Kind)
                $fileResult = "NoData"; $fileNote = "PetroPass {0} report, no purchases" -f $rep.Kind
                $runCounts = @{ Received = $unread; Inserted = 0; Updated = 0; Rejected = $unread; Duplicate = 0; Skipped = 0 }
            }
            elseif ($rep.Kind -eq "Purchases") {
                $new = 0; $skip = 0; $joined = 0; $litres = [decimal]0
                foreach ($x in $rep.Rows) {
                    $key = "{0}|{1}|{2}|{3}" -f $x.Card, $x.Time.ToString("yyyyMMddHHmm"), $x.Product, $x.Litres
                    $cmd = $Conn.CreateCommand()
                    # a purchase already loaded from a Fuel Pricing Report (no time) gets the time / driver / truck instead
                    $cmd.CommandText = @"
DECLARE @r int; SET @r = 0;
IF EXISTS (SELECT 1 FROM dbo.FuelTransaction WHERE Source = 'PetroPass' AND SourceKey = @key)
    UPDATE dbo.FuelTransaction
    SET DriverName = ISNULL(DriverName, @drv), VehicleNumber = ISNULL(VehicleNumber, @veh), Odometer = ISNULL(Odometer, @odo),
        DocumentNo = ISNULL(DocumentNo, @doc), UpdatedAt = GETDATE()
    WHERE Source = 'PetroPass' AND SourceKey = @key
      AND ((DriverName IS NULL AND @drv IS NOT NULL) OR (VehicleNumber IS NULL AND @veh IS NOT NULL) OR (Odometer IS NULL AND @odo IS NOT NULL));
ELSE
BEGIN
    UPDATE TOP (1) dbo.FuelTransaction
    SET SourceKey = @key, TransDateTime = @time, VehicleNumber = @veh, DriverName = @drv, Location = @loc, City = @city, Province = @prov,
        Amount = @amt, UnitPrice = CASE WHEN @lit > 0 THEN CAST(@amt / @lit AS decimal(9, 4)) END, Odometer = @odo, DocumentNo = @doc,
        SourceFile = @file, UpdatedAt = GETDATE()
    WHERE Source = 'PetroPass' AND TransDateTime IS NULL AND CardNumber = @card AND TransDate = @date AND ProductName = @prod
      AND ABS(Litres - @lit) < 0.01;
    IF @@ROWCOUNT > 0 SET @r = 2;
    ELSE
    BEGIN
        INSERT INTO dbo.FuelTransaction (Source, Direction, SourceKey, TransDate, TransDateTime, VehicleNumber, DriverName, CardNumber,
            Location, City, Province, Supplier, ProductType, ProductName, Litres, UnitPrice, Amount, Odometer, DocumentNo, Account, SourceFile)
        VALUES ('PetroPass', 'Truck', @key, @date, @time, @veh, @drv, @card, @loc, @city, @prov, 'PetroPass', @ptype, @prod, @lit,
               CASE WHEN @lit > 0 THEN CAST(@amt / @lit AS decimal(9, 4)) END, @amt, @odo, @doc, @acct, @file);
        SET @r = 1;
    END
END
SELECT @r;
"@
                    $vals = [ordered]@{ "@key" = $key; "@date" = $x.Time.Date; "@time" = $x.Time; "@veh" = $x.Misc; "@drv" = $x.Driver; "@card" = $x.Card
                        "@loc" = $x.Address; "@city" = $x.City; "@prov" = $x.Province; "@ptype" = (Get-PPProductType $x.Product); "@prod" = $x.Product
                        "@lit" = $x.Litres; "@amt" = $x.Amount; "@odo" = $x.Odometer; "@doc" = $x.Document; "@acct" = $rep.Account; "@file" = $file.Name }
                    foreach ($k in $vals.Keys) { $v = $vals[$k]; if ($null -eq $v) { $v = [DBNull]::Value }; [void]$cmd.Parameters.AddWithValue($k, $v) }
                    $n = [int]$cmd.ExecuteScalar()
                    if ($n -gt 0) { $new++; $litres += $x.Litres } else { $skip++ }
                    if ($n -eq 2) { $joined++ }
                    if (-not $x.Misc) { Write-Warning ("{0}: card {1} {2}: no truck number (Misc) keyed." -f $file.Name, $x.Card, $x.Time.ToString("yyyy-MM-dd HH:mm")) }
                }
                if ($null -ne $rep.GrandLitres) {
                    $sl = [decimal]0; $sa = [decimal]0; foreach ($x in $rep.Rows) { $sl += [decimal]$x.Litres; $sa += [decimal]$x.Amount }
                    if ([Math]::Abs($sl - $rep.GrandLitres) -gt 0.05 -or [Math]::Abs($sa - $rep.GrandAmount) -gt 0.05) {
                        Write-Warning ("{0}: rows read add up to {1:N2} L / {2:N2} but the Grand Total is {3:N2} L / {4:N2} (a row not read?)." -f $file.Name, $sl, $sa, $rep.GrandLitres, $rep.GrandAmount)
                    }
                }
                $out.New += $new; $out.Skipped += $skip
                $fileNote = "PetroPass purchases: {0} rows inserted, {1} duplicate" -f $new, $skip
                # FeedRun: a purchase first loaded from a pricing report and now given its time / truck is Updated
                $runCounts = @{ Received = ($rep.Rows.Count + $unread); Inserted = ($new - $joined); Updated = $joined; Rejected = $unread; Duplicate = $skip; Skipped = 0 }
                Write-Log ("{0}: PetroPass purchases, {1} row(s): {2} new ({3:N0} L, {5} of them already in from a pricing report), {4} already loaded." -f $file.Name, $rep.Rows.Count, $new, $litres, $skip, $joined)
            }
            elseif ($rep.Kind -eq "Pricing") {
                # tax split onto the purchase already loaded (card + day + product + litres); a purchase not loaded yet
                # (e.g. the one-off 2025-2026 file) is added without a time / truck, and a later Purchase Details report fills those in
                $priced = 0; $added = 0; $same = 0; $sumL = [decimal]0; $sumA = [decimal]0; $odd = 0; $first = $null; $last = $null
                $used = New-Object System.Collections.Generic.List[int]
                $keys = @{}
                foreach ($x in $rep.Rows) {
                    $sumL += [decimal]$x.Litres; $sumA += [decimal]$x.Amount
                    if (-not $first -or $x.Date -lt $first) { $first = $x.Date }; if (-not $last -or $x.Date -gt $last) { $last = $x.Date }
                    if ([Math]::Abs([decimal]$x.ExTax + [decimal]$x.HST + [decimal]$x.PST - [decimal]$x.Amount) -gt 0.02) {
                        $odd++
                        if ($odd -le 5) { Write-Warning ("{0}: card {1} {2} {3}: Ex GST/HST + GST/HST + PST <> Fuel $ ({4} + {5} + {6} vs {7})." -f $file.Name, $x.Card, $x.Date.ToString("yyyy-MM-dd"), $x.Product, $x.ExTax, $x.HST, $x.PST, $x.Amount) }
                    }
                    $lit = [decimal]$x.Litres
                    $tax = [ordered]@{ "@fet" = [Math]::Round([decimal]$x.FETRate * $lit, 2); "@prt" = [Math]::Round([decimal]$x.PFTRate * $lit, 2)
                        "@carbon" = [Math]::Round([decimal]$x.CarbonRate * $lit, 2); "@urban" = [Math]::Round([decimal]$x.UrbanRate * $lit, 2)
                        "@sub" = $x.ExTax; "@hst" = $x.HST; "@pst" = $x.PST; "@taxtot" = ([decimal]$x.HST + [decimal]$x.PST); "@fuel" = $x.Amount; "@pfile" = $file.Name
                        "@pbt" = $x.Price }

                    $cmd = $Conn.CreateCommand()
                    $cmd.CommandText = ("SELECT TOP (1) FuelTransactionID, CASE WHEN PricingFile IS NOT NULL AND (SubTotal = @sub OR (@fuel = 0 AND SubTotal = Amount - HST - ISNULL(PST, 0))) AND HST = @hst AND PricedAmount = @fuel AND PriceBeforeTax IS NOT NULL THEN 1 ELSE 0 END AS Same " +
                        "FROM dbo.FuelTransaction WHERE Source = 'PetroPass' AND CardNumber = @card AND TransDate = @date AND ProductName = @prod AND ABS(Litres - @lit) < 0.01" +
                        $(if ($used.Count) { " AND FuelTransactionID NOT IN (" + ($used -join ",") + ")" } else { "" }) +
                        " ORDER BY CASE WHEN PricingFile IS NULL THEN 0 ELSE 1 END, FuelTransactionID;")
                    foreach ($kv in @(@("@card", $x.Card), @("@date", $x.Date), @("@prod", $x.Product), @("@lit", $x.Litres), @("@sub", $x.ExTax), @("@hst", $x.HST), @("@fuel", $x.Amount))) {
                        [void]$cmd.Parameters.AddWithValue($kv[0], $kv[1])
                    }
                    $t = New-Object System.Data.DataTable; [void](New-Object System.Data.SqlClient.SqlDataAdapter($cmd)).Fill($t)
                    if ($t.Rows.Count -gt 0) {
                        $id = [int]$t.Rows[0].FuelTransactionID; $used.Add($id)
                        if ([int]$t.Rows[0].Same -eq 1) { $same++; continue }
                        $u = $Conn.CreateCommand()
                        $u.CommandText = @"
UPDATE dbo.FuelTransaction
SET SubTotal = @sub, FET = @fet, PRT = @prt, CarbonTax = @carbon, UrbanTax = @urban, HST = @hst, PST = @pst, TaxTotal = @taxtot, PriceBeforeTax = @pbt,
    PricedAmount = @fuel, PricingFile = @pfile, Amount = ISNULL(Amount, @fuel),
    Location = ISNULL(Location, @loc), City = ISNULL(City, @city), Province = ISNULL(Province, @prov), UpdatedAt = GETDATE()
WHERE FuelTransactionID = @id;
"@
                        foreach ($k in $tax.Keys) { [void]$u.Parameters.AddWithValue($k, $tax[$k]) }
                        foreach ($kv in @(@("@loc", $x.Address), @("@city", $x.City), @("@prov", $x.Province))) { $v = $kv[1]; if ($null -eq $v) { $v = [DBNull]::Value }; [void]$u.Parameters.AddWithValue($kv[0], $v) }
                        [void]$u.Parameters.AddWithValue("@id", $id)
                        [void]$u.ExecuteNonQuery()
                        $priced++
                    }
                    else {
                        $base = "P|{0}|{1}|{2}|{3}" -f $x.Card, $x.Date.ToString("yyyyMMdd"), $x.Product, $x.Litres
                        $keys[$base] = 1 + [int]$keys[$base]
                        $key = $(if ($keys[$base] -gt 1) { "{0}#{1}" -f $base, $keys[$base] } else { $base })
                        $ins = $Conn.CreateCommand()
                        $ins.CommandText = @"
INSERT INTO dbo.FuelTransaction (Source, Direction, SourceKey, TransDate, CardNumber, Location, City, Province, Supplier, ProductType, ProductName,
    Litres, UnitPrice, Amount, SubTotal, FET, PRT, CarbonTax, UrbanTax, HST, PST, TaxTotal, PricedAmount, PricingFile, Account, SourceFile, PriceBeforeTax)
SELECT 'PetroPass', 'Truck', @key, @date, @card, @loc, @city, @prov, 'PetroPass', @ptype, @prod,
    @lit, CASE WHEN @lit > 0 THEN CAST(@fuel / @lit AS decimal(9, 4)) END, @fuel, @sub, @fet, @prt, @carbon, @urban, @hst, @pst, @taxtot, @fuel, @pfile, @acct, @pfile, @pbt
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelTransaction WHERE Source = 'PetroPass' AND SourceKey = @key);
"@
                        foreach ($k in $tax.Keys) { [void]$ins.Parameters.AddWithValue($k, $tax[$k]) }
                        foreach ($kv in @(@("@key", $key), @("@date", $x.Date), @("@card", $x.Card), @("@loc", $x.Address), @("@city", $x.City), @("@prov", $x.Province),
                                          @("@ptype", (Get-PPProductType $x.Product)), @("@prod", $x.Product), @("@lit", $x.Litres), @("@acct", $rep.Account))) {
                            $v = $kv[1]; if ($null -eq $v) { $v = [DBNull]::Value }; [void]$ins.Parameters.AddWithValue($kv[0], $v)
                        }
                        if ($ins.ExecuteNonQuery() -gt 0) { $added++ } else { $same++ }
                    }
                }
                if ($odd -gt 5) { Write-Warning ("{0}: {1} row(s) in all where the taxes don't add up to Fuel $." -f $file.Name, $odd) }
                if ($null -ne $rep.GrandLitres -and ([Math]::Abs($sumL - $rep.GrandLitres) -gt 0.05 -or [Math]::Abs($sumA - $rep.GrandAmount) -gt 0.05)) {
                    Write-Warning ("{0}: rows read add up to {1:N2} L / {2:N2} but the Grand Total is {3:N2} L / {4:N2} (a row not read?)." -f $file.Name, $sumL, $sumA, $rep.GrandLitres, $rep.GrandAmount)
                }
                $out.New += $added; $out.Skipped += $same; $out.Priced += $priced
                $fileNote = "PetroPass pricing: {0} purchases given their taxes, {1} rows inserted, {2} duplicate" -f $priced, $added, $same
                $runCounts = @{ Received = ($rep.Rows.Count + $unread); Inserted = $added; Updated = $priced; Rejected = $unread; Duplicate = $same; Skipped = 0 }
                Write-Log ("{0}: PetroPass Fuel Pricing Report {1} to {2}, {3} row(s), {4:N2} L, {5:N2}: {6} purchase(s) given their taxes, {7} added (not loaded before, no time / truck yet), {8} already priced." -f `
                    $file.Name, $(if ($first) { $first.ToString("yyyy-MM-dd") } else { "-" }), $(if ($last) { $last.ToString("yyyy-MM-dd") } else { "-" }),
                    $rep.Rows.Count, $sumL, $sumA, $priced, $added, $same)
            }
            else {
                $set = 0; $same = 0; $missing = 0; $differ = 0
                foreach ($x in $rep.Rows) {
                    $cmd = $Conn.CreateCommand()
                    $cmd.CommandText = "SELECT TOP (1) FuelTransactionID, Odometer FROM dbo.FuelTransaction WHERE Source = 'PetroPass' AND CardNumber = @card AND TransDateTime = @time AND ProductName = @prod ORDER BY ABS(Litres - @lit);"
                    [void]$cmd.Parameters.AddWithValue("@card", $x.Card); [void]$cmd.Parameters.AddWithValue("@time", $x.Time)
                    [void]$cmd.Parameters.AddWithValue("@prod", $x.Product); [void]$cmd.Parameters.AddWithValue("@lit", $x.Litres)
                    $t = New-Object System.Data.DataTable; [void](New-Object System.Data.SqlClient.SqlDataAdapter($cmd)).Fill($t)
                    if ($t.Rows.Count -eq 0) {
                        $missing++
                        Add-RowException -RecordKey ("card {0} {1}" -f $x.Card, $x.Time.ToString("yyyy-MM-dd HH:mm")) -FieldName "Odometer" -OriginalValue ([string]$x.Odometer) `
                            -ErrorCode "NO_PURCHASE" -ErrorText "No matching purchase is loaded for this odometer reading. Drop the Purchase Details report for the same day; the reading is used next time."
                        continue
                    }
                    $id = [int]$t.Rows[0].FuelTransactionID; $cur = $t.Rows[0].Odometer
                    if ($cur -eq [DBNull]::Value) {
                        $u = $Conn.CreateCommand(); $u.CommandText = "UPDATE dbo.FuelTransaction SET Odometer = @o, UpdatedAt = GETDATE() WHERE FuelTransactionID = @id;"
                        [void]$u.Parameters.AddWithValue("@o", $x.Odometer); [void]$u.Parameters.AddWithValue("@id", $id); [void]$u.ExecuteNonQuery(); $set++
                    }
                    elseif ([int]$cur -ne $x.Odometer) {
                        $differ++           # FeedRun: Rejected (the reading isn't used)
                        Add-RowException -RecordKey ("card {0} {1}" -f $x.Card, $x.Time.ToString("yyyy-MM-dd HH:mm")) -FieldName "Odometer" -OriginalValue ([string]$x.Odometer) `
                            -ErrorCode "ODOMETER_DIFFERS" -ErrorText ("The Odometer Report says {0} but Purchase Details says {1}; the Purchase Details reading was kept. Check which is right." -f $x.Odometer, $cur)
                        Write-Warning ("{0}: card {1} {2}: odometer {3} on the Odometer Report, {4} on Purchase Details." -f $file.Name, $x.Card, $x.Time.ToString("yyyy-MM-dd HH:mm"), $x.Odometer, $cur)
                    }
                    else { $same++ }
                }
                $out.Odometers += $set
                $fileNote = "PetroPass odometers: {0} filled in, {1} already agree, {2} with no purchase" -f $set, $same, $missing
                if ($differ) { $fileNote += (", {0} differ" -f $differ) }
                $runCounts = @{ Received = $rep.Rows.Count; Inserted = 0; Updated = $set; Rejected = $differ; Duplicate = $same; Skipped = $missing }
                Write-Log ("{0}: PetroPass odometer report, {1} row(s): {2} agree, {3} filled in, {4} with no purchase loaded." -f $file.Name, $rep.Rows.Count, $same, $set, $missing)
                if ($missing -gt 0) { Write-Warning ("{0}: {1} odometer row(s) have no matching purchase (drop the Purchase Details report for the same day)." -f $file.Name, $missing) }
            }
            $d.Ok = $true
        }
        catch {
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message
            if ($d.Lines) { try { $d.Lines | Set-Content -Path (Join-Path $PetroPassError ([IO.Path]::GetFileNameWithoutExtension($file.Name) + "_text.txt")) -Encoding UTF8 } catch { } }
        }
        $dest = $(if ($d.Ok) { $PetroPassArchive } else { $PetroPassError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $(if ($fileResult) { $fileResult } elseif ($d.Ok) { "Success" } else { "Failed" }) -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    # DEF on the Fuel Pricing Report has a Fuel $ of 0.00 and the HST taken off that (2026-12-24): before tax is what we paid less the tax. Script 37 did the older ones.
    try {
        $cmd = $Conn.CreateCommand()
        $cmd.CommandText = @"
UPDATE dbo.FuelTransaction
SET SubTotal = Amount - HST - ISNULL(PST, 0), PriceBeforeTax = CAST((Amount - HST - ISNULL(PST, 0)) / Litres AS decimal(9, 4)), UpdatedAt = GETDATE()
WHERE Source = 'PetroPass' AND PricedAmount = 0 AND SubTotal < 0 AND HST > 0 AND Amount > HST AND Litres > 0;
"@
        $n = $cmd.ExecuteNonQuery()
        if ($n -gt 0) { Write-Log ("PetroPass: {0} purchase(s) the pricing report gave no total for (DEF): price before tax worked out from the amount paid less HST." -f $n) }
    }
    catch { Write-Warning ("PetroPass: the before-tax amounts of DEF couldn't be corrected: {0}" -f $_.Exception.Message) }
    return $out
}

# ----------------------------------------------------------------------------
# Esso card transactions (2026-12-06): Transactions.xlsx, dropped daily in -EssoPath -> dbo.FuelTransaction,
# Source 'Esso', Direction 'Truck'. Sheet "Transaction", one row per card transaction:
#   CardNumber, POSDate/Time (Esso's clock, ~55 min later), TransactionDate/Time (used), LocationCity,
#   LocationProvinceState, Vehicle (= unit), LocationTypeCode (IOL), Quantity + PricePerUnit (diesel litres, price
#   with HST), DEF_PPU / DEF_QTY / DEF_AMT, RFR_PPU / RFR_QTY / RFR_AMT (reefer), Oil, CashAdvanceAmount, MoneyCode,
#   TransactionFee, ManualCharge, Shower, TaxType, TaxRate, TotalTax, SubTotal, Total.
# Each product on a row becomes its own purchase (Diesel / DEF / Other = reefer). No transaction number: key =
# card | date time | product | litres (as PetroPass). The file reaches back about 5 weeks, so most rows of each day's
# file are already loaded: those are counted as duplicates (INFO). usp_FuelTransactionRefresh matches each purchase
# to the monthly card file (Fuel Details, Location *EX*Esso...) and sets Counted, the same as PetroPass.
# Oil, cash advance, fees and showers are not fuel: not loaded (logged when there are any).
# ----------------------------------------------------------------------------
$EssoRequired = @("CardNumber", "TransactionDate", "TransactionTime", "Vehicle", "Quantity", "PricePerUnit", "DEF_QTY", "DEF_AMT", "SubTotal", "TotalTax", "Total")

function ConvertTo-EssoDate {
    param($v)
    if ($null -eq $v -or $v -eq "") { return $null }
    if ($v -is [datetime]) { return $v.Date }
    if ($v -is [double]) { return [datetime]::FromOADate($v).Date }
    $d = [datetime]::MinValue
    foreach ($f in @("yyyy-MM-dd", "M/d/yyyy", "MM/dd/yyyy", "yyyy-MM-dd HH:mm:ss")) {
        if ([datetime]::TryParseExact(([string]$v).Trim(), $f, [System.Globalization.CultureInfo]::InvariantCulture, [System.Globalization.DateTimeStyles]::None, [ref]$d)) { return $d.Date }
    }
    return $null
}

function ConvertTo-EssoTime {
    param($v)
    if ($null -eq $v -or $v -eq "") { return [TimeSpan]::Zero }
    if ($v -is [TimeSpan]) { return $v }
    if ($v -is [datetime]) { return $v.TimeOfDay }
    if ($v -is [double]) { return [TimeSpan]::FromMinutes([Math]::Round(($v - [Math]::Floor($v)) * 1440)) }
    $t = [TimeSpan]::Zero
    if ([TimeSpan]::TryParse(([string]$v).Trim(), [ref]$t)) { return $t }
    return [TimeSpan]::Zero
}

function Read-EssoTransactions {
    # Returns @{ Rows (one per product); FileRows; NonFuel; Unread (list of text) }
    param([string]$Path)
    $out = @{ Rows = New-Object System.Collections.Generic.List[object]; FileRows = 0; NonFuel = 0
              Unread = New-Object System.Collections.Generic.List[string] }
    $pkg = Open-ExcelPackage -Path $Path
    try {
        $ws = $pkg.Workbook.Worksheets[1]
        if (-not $ws.Dimension) { return $out }
        $col = @{}
        for ($c = 1; $c -le $ws.Dimension.End.Column; $c++) { $h = ([string]$ws.Cells[1, $c].Value).Trim(); if ($h) { $col[$h] = $c } }
        $missing = @($EssoRequired | Where-Object { -not $col.ContainsKey($_) })
        if ($missing.Count) { throw ("Not an Esso transaction file: column(s) {0} missing from row 1." -f ($missing -join ", ")) }
        $g = { param($r, $name) if ($col.ContainsKey($name)) { $ws.Cells[$r, $col[$name]].Value } else { $null } }
        $n = { param($r, $name) $v = & $g $r $name; if ($null -eq $v -or $v -eq "") { [decimal]0 } else { [decimal]::Parse(([string]$v).Replace(",", "").Replace("$", ""), [System.Globalization.CultureInfo]::InvariantCulture) } }
        for ($r = 2; $r -le $ws.Dimension.End.Row; $r++) {
            $card = & $g $r "CardNumber"
            if ($null -eq $card -or ([string]$card).Trim() -eq "") { continue }
            $out.FileRows++
            $cardText = $(if ($card -is [double]) { $card.ToString("0", [System.Globalization.CultureInfo]::InvariantCulture) } else { ([string]$card).Trim() })
            $date = ConvertTo-EssoDate (& $g $r "TransactionDate")
            if (-not $date) {
                $line = "row {0}: card {1}, date '{2}'" -f $r, $cardText, (& $g $r "TransactionDate")
                $out.Unread.Add($line); continue
            }
            $when = $date.Add((ConvertTo-EssoTime (& $g $r "TransactionTime")))
            $veh = ([string](& $g $r "Vehicle")).Trim(); if ($veh -match '^\d+\.0+$') { $veh = $veh -replace '\.0+$', '' }
            $city = ([string](& $g $r "LocationCity")).Trim(); $prov = ([string](& $g $r "LocationProvinceState")).Trim()
            $sub = & $n $r "SubTotal"; $tax = & $n $r "TotalTax"; $tot = & $n $r "Total"
            $parts = @()
            $q = & $n $r "Quantity";  if ($q -ne 0) { $parts += ,@("Diesel", "Diesel", $q, (& $n $r "PricePerUnit"), [Math]::Round($q * (& $n $r "PricePerUnit"), 2)) }
            $q = & $n $r "DEF_QTY";   if ($q -ne 0) { $parts += ,@("DEF", "DEF", $q, (& $n $r "DEF_PPU"), (& $n $r "DEF_AMT")) }
            $q = & $n $r "RFR_QTY";   if ($q -ne 0) { $parts += ,@("Other", "Reefer", $q, (& $n $r "RFR_PPU"), (& $n $r "RFR_AMT")) }
            foreach ($nf in @("Oil", "CashAdvanceAmount", "MoneyCode", "TransactionFee", "ManualCharge", "Shower")) { if ((& $n $r $nf) -ne 0) { $out.NonFuel++ } }
            if ($parts.Count -eq 0) { continue }
            # one product: the row's subtotal / HST; several: shared by amount (the first takes the rounding)
            $amtAll = [decimal]0; foreach ($p in $parts) { $amtAll += [decimal]$p[4] }
            $subLeft = $sub; $taxLeft = $tax
            for ($i = 0; $i -lt $parts.Count; $i++) {
                $p = $parts[$i]
                if ($parts.Count -eq 1) { $ps = $sub; $pt = $tax; $amt = $tot }
                else {
                    $share = $(if ($amtAll -ne 0) { [decimal]$p[4] / $amtAll } else { [decimal]0 })
                    $ps = $(if ($i -eq $parts.Count - 1) { $subLeft } else { [Math]::Round($sub * $share, 2) })
                    $pt = $(if ($i -eq $parts.Count - 1) { $taxLeft } else { [Math]::Round($tax * $share, 2) })
                    $subLeft -= $ps; $taxLeft -= $pt; $amt = [decimal]$p[4]
                }
                $out.Rows.Add([PSCustomObject]@{ Card = $cardText; Time = $when; Vehicle = $(if ($veh) { $veh } else { $null })
                    City = $city; Province = $prov; ProductType = $p[0]; ProductName = $p[1]; Litres = [decimal]$p[2]; Price = [decimal]$p[3]
                    Amount = $amt; SubTotal = $ps; HST = $pt; SheetRow = $r })
            }
        }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
    return $out
}

function Import-EssoFiles {
    # Returns @{ Files; Failed; New; Skipped }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Skipped = 0 }
    if (-not (Test-Path $EssoPath)) { return $out }
    $files = @(Get-ChildItem -Path $EssoPath -File | Where-Object { $_.Extension -in @(".xlsx", ".xls") -and $_.Name -notlike '~$*' } | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($EssoArchive, $EssoError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    Import-Module ImportExcel -ErrorAction Stop

    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false; $result = "Success"
        $tmp = Join-Path $env:TEMP ("esso_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
        try {
            if ($file.Extension -ieq ".xls") { throw "Old-format .xls: open it in Excel, Save As .xlsx, and drop the .xlsx." }
            Copy-Item -Path $file.FullName -Destination $tmp -Force      # works while the file is open in Excel
            $x = Read-EssoTransactions -Path $tmp
            foreach ($u in $x.Unread) {
                Add-RowException -RecordKey $u -FieldName "TransactionDate" -OriginalValue $u -ErrorCode "BAD_DATE" `
                    -ErrorText "The transaction date couldn't be read, so this purchase isn't loaded. Check the Esso file." -OriginalLine $u
            }
            if ($x.Unread.Count) { Write-Warning ("{0}: {1} row(s) with a date that couldn't be read, not loaded." -f $file.Name, $x.Unread.Count) }
            $new = 0; $skip = 0; $litres = [decimal]0; $first = $null; $last = $null
            foreach ($t in $x.Rows) {
                Add-ImportDataDay $t.Time
                if (-not $first -or $t.Time -lt $first) { $first = $t.Time }; if (-not $last -or $t.Time -gt $last) { $last = $t.Time }
                $key = "{0}|{1}|{2}|{3}" -f $t.Card, $t.Time.ToString("yyyyMMddHHmm"), $t.ProductType, $t.Litres.ToString("0.00", [System.Globalization.CultureInfo]::InvariantCulture)
                $cmd = $Conn.CreateCommand()
                $cmd.CommandText = @"
INSERT INTO dbo.FuelTransaction (Source, Direction, SourceKey, TransDate, TransDateTime, VehicleNumber, CardNumber, Location, City, Province,
    Supplier, ProductType, ProductName, Litres, UnitPrice, Amount, SubTotal, HST, TaxTotal, SourceFile)
SELECT 'Esso', 'Truck', @key, @date, @time, @veh, @card, @loc, @city, @prov, 'Esso', @ptype, @prod, @lit, @price, @amt, @sub, @hst, @hst, @file
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelTransaction WHERE Source = 'Esso' AND SourceKey = @key);
"@
                $vals = [ordered]@{ "@key" = $key; "@date" = $t.Time.Date; "@time" = $t.Time; "@veh" = $t.Vehicle; "@card" = $t.Card
                    "@loc" = $(if ($t.City) { "Esso, " + $t.City } else { "Esso" }); "@city" = $t.City; "@prov" = $t.Province
                    "@ptype" = $t.ProductType; "@prod" = $t.ProductName; "@lit" = $t.Litres; "@price" = $t.Price; "@amt" = $t.Amount
                    "@sub" = $t.SubTotal; "@hst" = $t.HST; "@file" = $file.Name }
                foreach ($k in $vals.Keys) { $v = $vals[$k]; if ($null -eq $v -or $v -eq "") { $v = [DBNull]::Value }; [void]$cmd.Parameters.AddWithValue($k, $v) }
                if ($cmd.ExecuteNonQuery() -gt 0) { $new++; $litres += $t.Litres } else { $skip++ }
                if (-not $t.Vehicle) { Write-Warning ("{0}: card {1} {2}: no Vehicle on the row." -f $file.Name, $t.Card, $t.Time.ToString("yyyy-MM-dd HH:mm")) }
            }
            if ($x.NonFuel) { Write-Log ("{0}: {1} non-fuel charge(s) (oil, cash advance, fees, showers) not loaded." -f $file.Name, $x.NonFuel) }
            $out.New += $new; $out.Skipped += $skip
            if ($x.Rows.Count -eq 0 -and $x.Unread.Count -eq 0) { $result = "NoData" }
            $fileNote = "Esso: {0} rows inserted, {1} duplicate" -f $new, $skip
            $runCounts = @{ Received = ($x.Rows.Count + $x.Unread.Count); Inserted = $new; Updated = 0; Rejected = $x.Unread.Count; Duplicate = $skip; Skipped = 0 }
            Write-Log ("{0}: Esso transactions {1} to {2}: {3} purchase(s) from {4} row(s), {5} new ({6:N0} L), {7} already loaded." -f $file.Name,
                $(if ($first) { $first.ToString("yyyy-MM-dd") } else { "-" }), $(if ($last) { $last.ToString("yyyy-MM-dd") } else { "-" }),
                $x.Rows.Count, $x.FileRows, $new, $litres, $skip)
            $ok = $true
        }
        catch {
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message; $result = "Failed"
        }
        finally { if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }
        $dest = $(if ($ok) { $EssoArchive } else { $EssoError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $result -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

# ----------------------------------------------------------------------------
# Esso invoice list (rebuilt 2026-12-23): Invoice.xlsx, sheet "Invoice", headings in row 1, one row per weekly invoice:
#   InvoiceNumber, InvoiceDate, TransactionDate (the last purchase), TransactionTime, StartDate, EndDate, Company,
#   TransactionFee, DefTotal, ReeferTotal, Oil, CashAdvance, MoneyCode, ManualCharge, SubTotal, Tax, InvoiceAmount,
#   Currency, Status (Paid / blank), ExchangeRate.
# The list goes back about a year, so most rows are already loaded: usp_FuelSupplierInvoiceLoad adds the new ones and
# updates the changed ones. A row that can't be read, or for a company other than Cooney Transport, isn't loaded (rejected row).
# ----------------------------------------------------------------------------
$EssoInvoiceRequired = @("InvoiceNumber", "InvoiceDate", "StartDate", "EndDate", "SubTotal", "Tax", "InvoiceAmount")
$EssoInvoiceMoney    = @("TransactionFee", "DefTotal", "ReeferTotal", "Oil", "CashAdvance", "MoneyCode", "ManualCharge", "SubTotal", "Tax", "InvoiceAmount")

function Read-EssoInvoiceList {
    # Returns @{ Rows; Bad (list of @{ Row; Key; Field; Value; Text }) }
    param([string]$Path)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture
    $out = @{ Rows = New-Object System.Collections.Generic.List[object]; Bad = New-Object System.Collections.Generic.List[object] }
    $pkg = Open-ExcelPackage -Path $Path
    try {
        $ws = $pkg.Workbook.Worksheets[1]
        if (-not $ws.Dimension) { return $out }
        $col = @{}
        for ($c = 1; $c -le $ws.Dimension.End.Column; $c++) { $h = ([string]$ws.Cells[1, $c].Value).Trim(); if ($h) { $col[$h] = $c } }
        $missing = @($EssoInvoiceRequired | Where-Object { -not $col.ContainsKey($_) })
        if ($missing.Count) { throw ("Not an Esso invoice list: column(s) {0} missing from row 1." -f ($missing -join ", ")) }
        $g = { param($r, $name) if ($col.ContainsKey($name)) { $ws.Cells[$r, $col[$name]].Value } else { $null } }
        for ($r = 2; $r -le $ws.Dimension.End.Row; $r++) {
            $no = ([string](& $g $r "InvoiceNumber")).Trim()
            $amtText = ([string](& $g $r "InvoiceAmount")).Trim()
            if (-not $no) {
                if ($amtText) { $out.Bad.Add(@{ Row = $r; Key = "row $r"; Field = "InvoiceNumber"; Value = ""; Text = "No invoice number on the row." }) }
                continue
            }
            $company = ([string](& $g $r "Company")).Trim()
            if ($company -and $company -notmatch '(?i)cooney\s+transport') {
                $out.Bad.Add(@{ Row = $r; Key = $no; Field = "Company"; Value = $company; Text = "The invoice is for another company, not Cooney Transport." }); continue
            }
            $row = [ordered]@{ InvoiceNo = $no; Company = $company }
            $err = $null
            foreach ($d in @(@("InvoiceDate", "InvoiceDate"), @("PeriodStart", "StartDate"), @("PeriodEnd", "EndDate"), @("LastTransDate", "TransactionDate"))) {
                $raw = & $g $r $d[1]
                $row[$d[0]] = ConvertTo-EssoDate $raw
                if (-not $row[$d[0]] -and $d[0] -ne "LastTransDate" -and -not $err) { $err = @{ Row = $r; Key = $no; Field = $d[1]; Value = [string]$raw; Text = "The date couldn't be read." } }
            }
            foreach ($m in $EssoInvoiceMoney) {
                $raw = & $g $r $m
                $txt = ([string]$raw).Replace(",", "").Replace("$", "").Trim()
                $n = [decimal]0
                if ($txt -eq "" -and $EssoInvoiceRequired -notcontains $m) { $row[$m] = $n; continue }
                if ([decimal]::TryParse($txt, [System.Globalization.NumberStyles]::Float, $ci, [ref]$n)) { $row[$m] = [Math]::Round($n, 2) }
                elseif (-not $err) { $err = @{ Row = $r; Key = $no; Field = $m; Value = $txt; Text = "The amount couldn't be read." } }
            }
            if ($err) { $out.Bad.Add($err); continue }
            $row["Currency"] = ([string](& $g $r "Currency")).Trim()
            $row["Status"]   = ([string](& $g $r "Status")).Trim()
            $out.Rows.Add([PSCustomObject]$row)
        }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
    return $out
}

function Import-EssoInvoices {
    # Returns @{ Files; Failed; New; Updated }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Updated = 0 }
    if (-not (Test-Path $EssoInvoicePath)) { return $out }
    $files = @(Get-ChildItem -Path $EssoInvoicePath -File -Filter *.xlsx | Where-Object { $_.Name -notlike '~$*' } | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($EssoInvoiceArchive, $EssoInvoiceError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    Import-Module ImportExcel -ErrorAction Stop

    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false; $result = "Success"; $tran = $null
        $tmp = Join-Path $env:TEMP ("essoinv_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
        try {
            Copy-Item -LiteralPath $file.FullName -Destination $tmp -Force      # works while the file is open in Excel
            $x = Read-EssoInvoiceList -Path $tmp
            foreach ($b in $x.Bad) {
                Add-RowException -SourceRow $b.Row -RecordKey $b.Key -FieldName $b.Field -OriginalValue $b.Value -ErrorCode "ROW_NOT_LOADED" -ErrorText $b.Text
                Write-Log ("{0}: row {1}, invoice {2}: {3} ({4}: '{5}')" -f $file.Name, $b.Row, $b.Key, $b.Text, $b.Field, $b.Value)
            }
            if ($x.Bad.Count) { Write-Warning ("{0}: {1} invoice row(s) not loaded." -f $file.Name, $x.Bad.Count) }
            foreach ($t in $x.Rows) {
                # Esso rounds each part, so a few cents either way is normal
                if ([Math]::Abs($t.SubTotal + $t.Tax - $t.InvoiceAmount) -gt 0.05) {
                    Write-Warning ("{0}: invoice {1}: sub total {2:N2} + tax {3:N2} isn't the invoice amount {4:N2}." -f $file.Name, $t.InvoiceNo, $t.SubTotal, $t.Tax, $t.InvoiceAmount)
                }
            }
            $new = 0; $upd = 0; $same = 0
            if ($x.Rows.Count) {
                $load = [guid]::NewGuid()
                $tran = $Conn.BeginTransaction()
                foreach ($t in $x.Rows) {
                    $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                    $cmd.CommandText = @"
INSERT INTO dbo.FuelSupplierInvoiceStage (LoadID, Supplier, InvoiceNo, InvoiceDate, LastTransDate, PeriodStart, PeriodEnd, Company, TransactionFee, DefTotal,
    ReeferTotal, Oil, CashAdvance, MoneyCode, ManualCharge, SubTotal, Tax, InvoiceAmount, Currency, Status, SourceFile)
VALUES (@load, 'Esso', @no, @date, @last, @from, @to, @company, @fee, @def, @reefer, @oil, @cash, @code, @manual, @sub, @tax, @amount, @cur, @status, @file);
"@
                    $vals = [ordered]@{ "@load" = $load; "@no" = $t.InvoiceNo; "@date" = $t.InvoiceDate; "@last" = $t.LastTransDate; "@from" = $t.PeriodStart; "@to" = $t.PeriodEnd
                        "@company" = $t.Company; "@fee" = $t.TransactionFee; "@def" = $t.DefTotal; "@reefer" = $t.ReeferTotal; "@oil" = $t.Oil; "@cash" = $t.CashAdvance
                        "@code" = $t.MoneyCode; "@manual" = $t.ManualCharge; "@sub" = $t.SubTotal; "@tax" = $t.Tax; "@amount" = $t.InvoiceAmount
                        "@cur" = $t.Currency; "@status" = $t.Status; "@file" = $file.Name }
                    foreach ($k in $vals.Keys) { $v = $vals[$k]; if ($null -eq $v -or ($v -is [string] -and $v -eq "")) { $v = [DBNull]::Value }; [void]$cmd.Parameters.AddWithValue($k, $v) }
                    [void]$cmd.ExecuteNonQuery()
                }
                $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                $cmd.CommandText = "EXEC dbo.usp_FuelSupplierInvoiceLoad @LoadID = @load;"
                [void]$cmd.Parameters.AddWithValue("@load", $load)
                $rd = $cmd.ExecuteReader()
                try { if ($rd.Read()) { $new = [int]$rd["Inserted"]; $upd = [int]$rd["Updated"]; $same = [int]$rd["Unchanged"] } } finally { $rd.Close() }
                $tran.Commit(); $tran = $null
            }
            if ($x.Rows.Count -eq 0) { if ($x.Bad.Count) { throw "None of the invoice rows could be loaded." } else { $result = "NoData" } }
            $out.New += $new; $out.Updated += $upd
            $fileNote = "Esso invoices: {0} new, {1} updated, {2} unchanged" -f $new, $upd, $same
            $runCounts = @{ Received = ($x.Rows.Count + $x.Bad.Count); Inserted = $new; Updated = $upd; Rejected = $x.Bad.Count; Duplicate = ($x.Rows.Count - $new - $upd); Skipped = 0 }
            Write-Log ("{0}: Esso invoice list, {1} invoice(s): {2} new, {3} updated, {4} unchanged." -f $file.Name, $x.Rows.Count, $new, $upd, $same)
            $ok = $true
        }
        catch {
            if ($tran) { try { $tran.Rollback() } catch { } }
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message; $result = "Failed"
        }
        finally { if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }
        $dest = $(if ($ok) { $EssoInvoiceArchive } else { $EssoInvoiceError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $result -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

# ----------------------------------------------------------------------------
# Ultramar invoices (2026-12-12): Parkland "Pipeline Commercial" cardlock invoices (PDF), dropped in -UltramarPath.
#   Header:  CUSTOMER NO. / INVOICE NO. / INVOICE DATE / PAYMENT DUE DATE  ->  "10033113  36402  2025-12-31  2026-01-15 ..."
#   Totals:  TOTAL QUANTITY ... AMOUNT DUE                                 ->  "416.01  16.08  36.19  0.00  60.27  0.00  523.93"
#   CARD SUMMARY, one line per purchase:
#     PIPELINE  ON 2025-12-30 16:47 0000781703540830 110 Prescott Centre Drive,Pr  Diesel  402.08  1.2511  16.0831  36.1869  57.8700  503.04 3277301084
#     network, prov, date / time, card, location (cut to the column), product, litres, price, then only the taxes that apply
#     (federal excise, provincial fuel tax, GST/HST, PST, carbon), amount, reference number.
#   A tax goes to the column whose heading it lines up under (the headings are read from each page).
# -> dbo.FuelTransaction, Source 'Ultramar' (one row per purchase, key = reference number + card + time: the reference wraps). The purchases must add up
# to the invoice's AMOUNT DUE, or nothing from the file is loaded. The refresh matches them to the card file's *UL* rows
# and learns each card's truck from those matches.
# ----------------------------------------------------------------------------
function Test-UltramarText { param([string[]]$Lines) return (($Lines -join " ") -match 'pipelinecommercial\.com|PIPELINE COMMERCIAL|Parkland Corporation') }

function Read-UltramarInvoice {
    param([string[]]$Lines)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture
    $dec = { param($v) [decimal]::Parse(([string]$v).Replace(",", ""), $ci) }
    $text = $Lines -join "`n"
    if ($text -match '(?i)CREDIT\s+(NOTE|MEMO)') { throw "Ultramar credit note: layout not set up yet; send it to the Data chat." }
    $inv = [ordered]@{ CustomerNo = $null; InvoiceNo = $null; InvoiceDate = $null; DueDate = $null; AmountDue = $null; TotalQty = $null
                       Rows = New-Object System.Collections.Generic.List[object]; PriceOff = 0; OtherProducts = 0 }
    $m = [regex]::Match($text, '(\d{6,})\s+(\d{3,})\s+(\d{4}-\d{2}-\d{2})\s+(\d{4}-\d{2}-\d{2})')
    if (-not $m.Success) { throw "Ultramar invoice: no customer no. / invoice no. / invoice date line." }
    $inv.CustomerNo = $m.Groups[1].Value; $inv.InvoiceNo = $m.Groups[2].Value
    $inv.InvoiceDate = [datetime]::ParseExact($m.Groups[3].Value, "yyyy-MM-dd", $ci)
    $inv.DueDate = [datetime]::ParseExact($m.Groups[4].Value, "yyyy-MM-dd", $ci)
    for ($i = 0; $i -lt $Lines.Count -and $null -eq $inv.AmountDue; $i++) {
        if ($Lines[$i] -match 'TOTAL QUANTITY' -and $Lines[$i] -match 'AMOUNT DUE') {
            for ($k = $i + 1; $k -lt [Math]::Min($Lines.Count, $i + 6); $k++) {
                $n = @([regex]::Matches($Lines[$k], '-?[\d,]*\.\d+') | ForEach-Object { $_.Value })
                if ($n.Count) { $inv.TotalQty = & $dec $n[0]; $inv.AmountDue = & $dec $n[$n.Count - 1]; break }
            }
        }
    }
    if ($null -eq $inv.AmountDue) { throw "Ultramar invoice: no AMOUNT DUE found." }

    # where each tax column ends (numbers are right-aligned under their heading) and where PRODUCT starts; read from each
    # page's headings. 2026-12-12: the location is cut to its column and can run right up to the product with one space
    # ("...Centre Drive,Pr Diesel"), so the product is found by its column, else by a known product word.
    $ends = [ordered]@{ FET = 135; PRT = 152; GST = 162; PST = 176; Carbon = 186 }
    $prodPos = $null
    $numRx = '^-?[\d,]*\.\d+$'
    $known = '^(?i:DIESEL|DEF|DYED|CLEAR|GASOLINE|GAS|REGULAR|PREMIUM|PROPANE|REEFER|BIODIESEL|ULSD|DSL)\b'
    foreach ($ln in $Lines) {
        if ($ln -match 'EXCISE' -and $ln -match 'CHARGES') {
            foreach ($pair in @(@("FET", "EXCISE TAX"), @("PRT", "FUEL TAX"), @("PST", "SALES TAX"), @("Carbon", "CHARGES"))) {
                $p = $ln.IndexOf($pair[1]); if ($p -ge 0) { $ends[$pair[0]] = $p + $pair[1].Length }
            }
        }
        if ($ln -match 'GST/HST' -and $ln -match 'PRODUCT') { $ends["GST"] = $ln.IndexOf("GST/HST") + 7; $prodPos = $ln.IndexOf("PRODUCT") }
        $lm = [regex]::Match($ln, '^\s*[A-Z][A-Z ]*?\s+(?<prov>[A-Z]{2})\s+(?<d>\d{4}-\d{2}-\d{2})\s+(?<t>\d{1,2}:\d{2})\s+(?<card>\d{10,19})\s+')
        if (-not $lm.Success) { continue }
        $base = $lm.Index + $lm.Length
        $toks = New-Object System.Collections.Generic.List[object]
        foreach ($t in [regex]::Matches($ln.Substring($base), '\S+')) { $toks.Add(@($t.Value, ($base + $t.Index), ($base + $t.Index + $t.Length))) }
        $q = -1; for ($k = 0; $k -lt $toks.Count; $k++) { if ($toks[$k][0] -match $numRx) { $q = $k; break } }
        if ($q -lt 2 -or $q + 1 -ge $toks.Count) { throw ("Ultramar invoice: purchase line not read: '{0}'" -f $ln.Trim()) }
        $p = -1
        if ($null -ne $prodPos) { for ($k = 1; $k -lt $q; $k++) { if ($toks[$k][1] -ge ($prodPos - 3) -and $toks[$k][0] -match '^[A-Za-z]') { $p = $k; break } } }
        if ($p -lt 1) { for ($k = $q - 1; $k -ge 1; $k--) { if ($toks[$k][0] -match $known) { $p = $k; break } } }
        if ($p -lt 1) { throw ("Ultramar invoice: no product found on line '{0}'" -f $ln.Trim()) }
        $loc = (@($toks[0..($p - 1)] | ForEach-Object { $_[0] }) -join " ")
        $prod = (@($toks[$p..($q - 1)] | ForEach-Object { $_[0] }) -join " ")
        $qty = & $dec $toks[$q][0]; $price = & $dec $toks[$q + 1][0]
        # after the price: the taxes that apply, the amount, the reference number
        $rest = New-Object System.Collections.Generic.List[object]
        for ($k = $q + 2; $k -lt $toks.Count; $k++) { $rest.Add($toks[$k]) }
        $ref = $null
        if ($rest.Count -and $rest[$rest.Count - 1][0] -match '^\d{6,}$') { $ref = $rest[$rest.Count - 1][0]; $rest.RemoveAt($rest.Count - 1) }
        if (-not $rest.Count) { throw ("Ultramar invoice: no amount on line '{0}'." -f $ln.Trim()) }
        $amt = & $dec $rest[$rest.Count - 1][0]; $rest.RemoveAt($rest.Count - 1)
        $tax = @{ FET = [decimal]0; PRT = [decimal]0; GST = [decimal]0; PST = [decimal]0; Carbon = [decimal]0 }
        foreach ($t in $rest) {
            if ($t[0] -notmatch $numRx) { continue }
            $best = $null; $bd = [int]::MaxValue
            foreach ($k in $ends.Keys) { $dd = [Math]::Abs($ends[$k] - $t[2]); if ($dd -lt $bd) { $bd = $dd; $best = $k } }
            $tax[$best] += [Math]::Round((& $dec $t[0]), 2)
        }
        if ([Math]::Abs($qty * $price - $amt) -gt [Math]::Max([decimal]0.05, [Math]::Abs($qty) * [decimal]0.0001)) { $inv.PriceOff++ }
        $pt = Get-InvoiceProductType $prod
        if ($pt -notin @("Diesel", "DEF")) { $inv.OtherProducts++ }
        $inv.Rows.Add([PSCustomObject]@{
            Time = [datetime]::ParseExact(("{0} {1}" -f $lm.Groups["d"].Value, $lm.Groups["t"].Value.PadLeft(5, '0')), "yyyy-MM-dd HH:mm", $ci)
            Province = $lm.Groups["prov"].Value; Card = $lm.Groups["card"].Value; Location = $loc
            ProductName = $prod; ProductType = $pt; Litres = $qty; Price = $price; Amount = $amt
            FET = $tax.FET; PRT = $tax.PRT; GST = $tax.GST; PST = $tax.PST; Carbon = $tax.Carbon; Reference = $ref })
    }
    return $inv
}

function Import-UltramarPdfs {
    # Returns @{ Files; Failed; New; Skipped }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Skipped = 0 }
    if (-not (Test-Path $UltramarPath)) { return $out }
    $files = @(Get-ChildItem -Path $UltramarPath -File -Filter *.pdf | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($UltramarArchive, $UltramarError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    $ci = [System.Globalization.CultureInfo]::InvariantCulture

    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false; $result = "Success"; $tran = $null
        try {
            $lines = Get-PdfText -Path $file.FullName
            if (-not (Test-UltramarText $lines)) { throw "Not an Ultramar (Pipeline Commercial) invoice." }
            $inv = Read-UltramarInvoice -Lines $lines
            $sum = [decimal]0; $lit = [decimal]0
            foreach ($t in $inv.Rows) { $sum += $t.Amount; $lit += $t.Litres }
            if ([Math]::Abs($sum - $inv.AmountDue) -gt 0.05) {
                throw ("invoice {0}: the {1} purchase line(s) read add up to {2:N2}, but AMOUNT DUE is {3:N2}; nothing loaded. Send the PDF to the Data chat." -f $inv.InvoiceNo, $inv.Rows.Count, $sum, $inv.AmountDue)
            }
            # a line read wrongly (2026-12-12): litres x price must be the amount, so the file isn't loaded
            if ($inv.PriceOff) { throw ("invoice {0}: {1} purchase line(s) where litres x price isn't the amount, so a line wasn't read right; nothing loaded. Send the PDF to the Data chat." -f $inv.InvoiceNo, $inv.PriceOff) }
            if ($inv.OtherProducts) { Write-Warning ("{0}: {1} purchase(s) of a product other than diesel / DEF, loaded as Other." -f $file.Name, $inv.OtherProducts) }
            $new = 0; $skip = 0
            $tran = $Conn.BeginTransaction()
            foreach ($t in $inv.Rows) {
                Add-ImportDataDay $t.Time
                # the reference number is a per-station counter that wraps (Prescott 3277300437 came round again in Nov 2025), so
                # it is only unique with the card and time (2026-12-12)
                $key = $(if ($t.Reference) { "{0}|{1}|{2}" -f $t.Reference, $t.Card, $t.Time.ToString("yyyyMMddHHmm") }
                         else { "{0}|{1}|{2}|{3}" -f $t.Card, $t.Time.ToString("yyyyMMddHHmm"), $t.ProductType, $t.Litres.ToString("0.00", $ci) })
                $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                $cmd.CommandText = @"
INSERT INTO dbo.FuelTransaction (Source, Direction, SourceKey, TransDate, TransDateTime, CardNumber, Location, Province,
    Supplier, ProductType, ProductName, Litres, UnitPrice, Amount, SubTotal, FET, PRT, HST, TaxTotal, InvoiceNo, DocumentNo, Account, SourceFile)
SELECT 'Ultramar', 'Truck', @key, @date, @time, @card, @loc, @prov, 'Ultramar', @ptype, @prod, @lit, @price, @amt, @sub, @fet, @prt, @hst, @tax, @inv, @ref, @acct, @file
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelTransaction WHERE Source = 'Ultramar' AND SourceKey = @key);
"@
                $vals = [ordered]@{ "@key" = $key; "@date" = $t.Time.Date; "@time" = $t.Time; "@card" = $t.Card
                    "@loc" = ("Ultramar, " + $t.Location); "@prov" = $t.Province; "@ptype" = $t.ProductType; "@prod" = $t.ProductName
                    "@lit" = $t.Litres; "@price" = $t.Price; "@amt" = $t.Amount; "@sub" = ($t.Amount - $t.GST - $t.PST)
                    "@fet" = $t.FET; "@prt" = $t.PRT; "@hst" = $t.GST; "@tax" = ($t.GST + $t.PST)
                    "@inv" = $inv.InvoiceNo; "@ref" = $t.Reference; "@acct" = $inv.CustomerNo; "@file" = $file.Name }
                foreach ($k in $vals.Keys) { $v = $vals[$k]; if ($null -eq $v -or $v -eq "") { $v = [DBNull]::Value }; [void]$cmd.Parameters.AddWithValue($k, $v) }
                if ($cmd.ExecuteNonQuery() -gt 0) { $new++ } else { $skip++ }
            }
            $tran.Commit(); $tran = $null
            $out.New += $new; $out.Skipped += $skip
            if ($inv.Rows.Count -eq 0) { $result = "NoData" } elseif ($new -eq 0) { $result = "Duplicate" }
            $fileNote = "Ultramar invoice {0}: {1} purchase(s) inserted, {2} duplicate" -f $inv.InvoiceNo, $new, $skip
            $runCounts = @{ Received = $inv.Rows.Count; Inserted = $new; Updated = 0; Rejected = 0; Duplicate = $skip; Skipped = 0 }
            Write-Log ("{0}: Ultramar invoice {1} ({2}, customer {3}): {4} purchase(s), {5:N2} L, {6:N2} = amount due; {7} new, {8} already loaded." -f $file.Name,
                $inv.InvoiceNo, $inv.InvoiceDate.ToString("yyyy-MM-dd"), $inv.CustomerNo, $inv.Rows.Count, $lit, $sum, $new, $skip)
            $ok = $true
        }
        catch {
            if ($tran) { try { $tran.Rollback() } catch { } }
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message; $result = "Failed"
        }
        $dest = $(if ($ok) { $UltramarArchive } else { $UltramarError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $result -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

# ----------------------------------------------------------------------------
# Fuel card lists (2026-12-06): the weekly "Active Cards" / "In-Active Cards" downloads, dropped in -CardPath:
#   Number, Company, Driver_ID, Vehicle_Number, Card_Status (Active / ACTIVE / INACTIVE)
# -> dbo.FuelCard through dbo.usp_FuelCardUpsert (script 14): the card's truck and status, every change in
# dbo.FuelCardHistory. The supplier comes from the card number's prefix ($CardListSupplierMap); a prefix not in the
# map fails the file. Both lists are snapshots: a card is only changed by a list it is on.
# Ultramar's list (2026-12-23) has its own layout, see Read-UltramarCardList.
# ----------------------------------------------------------------------------
$CardListSupplierMap = [ordered]@{
    "708305" = "Esso"
}

# Ultramar's list has only the last 4 digits; its invoices have the full 16 (0000781703540830 = this prefix + 0830)
$UltramarCardPrefix  = "000078170354"
$UltramarCardAccount = "10033113"          # Cooney Transport; another account's list is never loaded

function Find-UltramarCardHeader {
    # The sheet and heading row of an Ultramar card list, or $null: @{ Sheet; Row; Col (heading -> column) }.
    # Every sheet is tried: the "Prompts Legend" sheet can come first when the .xls was converted without Excel.
    param($Pkg)
    foreach ($ws in $Pkg.Workbook.Worksheets) {
        if (-not $ws.Dimension) { continue }
        for ($r = 1; $r -le [Math]::Min($ws.Dimension.End.Row, 40); $r++) {
            $col = @{}
            for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 30); $c++) {
                $h = ([string]$ws.Cells[$r, $c].Value).Trim().ToUpperInvariant()
                if ($h -and -not $col.ContainsKey($h)) { $col[$h] = $c }
            }
            if ($col.ContainsKey("NO") -and $col.ContainsKey("DESCRIPTION") -and $col.ContainsKey("STATUS") -and $col.ContainsKey("PROMPT")) {
                return @{ Sheet = $ws; Row = $r; Col = $col }
            }
        }
    }
    return $null
}

function Read-UltramarCardList {
    # Same rows as Read-CardList, plus Holder (the Note: who has the card) and Notes. $null when it isn't Ultramar's list.
    param([string]$Path)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture
    $pkg = Open-ExcelPackage -Path $Path
    try {
        $x = Find-UltramarCardHeader -Pkg $pkg
        if (-not $x) { return $null }
        $ws = $x.Sheet; $col = $x.Col
        $acct = $null
        for ($r = 1; $r -lt $x.Row -and -not $acct; $r++) {
            for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 30); $c++) {
                $cv = [string]$ws.Cells[$r, $c].Value       # on its own line: PowerShell 5.1 can't read [$r, $c] inside a method call
                $m = [regex]::Match($cv, '(?i)Account\s*No\s*:\s*(\d+)')
                if ($m.Success) { $acct = $m.Groups[1].Value; break }
            }
        }
        if ($acct -ne $UltramarCardAccount) { throw ("Ultramar card list: account '{0}' isn't Cooney Transport's ({1}); nothing loaded." -f $acct, $UltramarCardAccount) }
        $rows = New-Object System.Collections.Generic.List[object]; $seen = @{}
        $g = { param($r, $name) if ($col.ContainsKey($name)) { ([string]$ws.Cells[$r, $col[$name]].Value).Trim() } else { "" } }
        for ($r = $x.Row + 1; $r -le $ws.Dimension.End.Row; $r++) {
            $v = $ws.Cells[$r, $col["NO"]].Value
            $no = $(if ($v -is [double]) { $v.ToString("0000", $ci) } else { ([string]$v).Trim() })
            if (-not $no) { continue }
            if ($no -notmatch '^\d{1,4}$') { throw ("Ultramar card list, row {0}: the card No '{1}' isn't 4 digits; nothing loaded." -f $r, $no) }
            $no = $no.PadLeft(4, '0')
            if ($seen.ContainsKey($no)) { throw ("Ultramar card list, row {0}: card {1} is listed twice; nothing loaded." -f $r, $no) }
            $seen[$no] = 1
            $st = & $g $r "STATUS"
            $status = $(switch -regex ($st) { '^(?i)active$' { "Active"; break } '^(?i)in-?active$' { "Inactive"; break } '^(?i)cancell?ed$' { "Canceled"; break } default { $null } })
            if (-not $status) { throw ("Ultramar card list, row {0}: card {1} has a status this import doesn't know ('{2}'); nothing loaded." -f $r, $no, $st) }
            # Note = who has the card; "???" = nobody known; a long text (Ultramar's security messages) isn't a name, so it goes in the notes
            $note = ((& $g $r "NOTE") -replace '\s+', ' '); if ($note -match '^\?+$') { $note = "" }
            $info = ((& $g $r "ADDITIONAL INFO.") -replace '\s+', ' ')
            $holder = $null; $notes = @()
            if ($note.Length -gt 100) { $notes += $note } elseif ($note) { $holder = $note }
            if ($info) { $notes += $info }
            $n = ($notes -join "; "); if ($n.Length -gt 1000) { $n = $n.Substring(0, 1000) }
            $desc = & $g $r "DESCRIPTION"
            $rows.Add([PSCustomObject]@{ Card = ($UltramarCardPrefix + $no); Vehicle = $null; Driver = $null
                Company = $(if ($desc) { $desc } else { $null }); Status = $status; Row = $r; Holder = $holder; Notes = $(if ($n) { $n } else { $null }) })
        }
        return @{ Rows = $rows }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
}

# ----------------------------------------------------------------------------
# Petro-Canada's driver list (2026-12-24, weekly, Mondays), export.xlsx: Card Number | Driver Name | Phone Number | Status | Verified | OTP Enabled
# Only cards with a driver are on it, so a card taken off is just missing: Import-CardLists sets it to "Not listed". The card number is the last 4
# digits without its zeros in front (104 = 0104), as on their purchase reports. Phone numbers are not loaded.
# ----------------------------------------------------------------------------
function Find-PetroDriverHeader {
    param($Pkg)
    foreach ($ws in $Pkg.Workbook.Worksheets) {
        if (-not $ws.Dimension) { continue }
        for ($r = 1; $r -le [Math]::Min($ws.Dimension.End.Row, 10); $r++) {
            $col = @{}
            for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 30); $c++) {
                $h = ([string]$ws.Cells[$r, $c].Value).Trim().ToUpperInvariant()
                if ($h -and -not $col.ContainsKey($h)) { $col[$h] = $c }
            }
            if ($col.ContainsKey("CARD NUMBER") -and $col.ContainsKey("DRIVER NAME") -and $col.ContainsKey("STATUS") -and $col.ContainsKey("OTP ENABLED")) {
                return @{ Sheet = $ws; Row = $r; Col = $col }
            }
        }
    }
    return $null
}

function Read-PetroDriverList {
    # Same rows as Read-UltramarCardList. $null when it isn't Petro-Canada's driver list.
    param([string]$Path)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture
    $pkg = Open-ExcelPackage -Path $Path
    try {
        $x = Find-PetroDriverHeader -Pkg $pkg
        if (-not $x) { return $null }
        $ws = $x.Sheet; $col = $x.Col
        $rows = New-Object System.Collections.Generic.List[object]; $seen = @{}
        $g = { param($r, $name) if ($col.ContainsKey($name)) { (([string]$ws.Cells[$r, $col[$name]].Value) -replace '\s+', ' ').Trim() } else { "" } }
        for ($r = $x.Row + 1; $r -le $ws.Dimension.End.Row; $r++) {
            $v = $ws.Cells[$r, $col["CARD NUMBER"]].Value
            $no = $(if ($v -is [double]) { $v.ToString("0000", $ci) } else { ([string]$v).Trim() })
            if (-not $no) { continue }
            if ($no -notmatch '^\d{1,4}$') { throw ("Petro-Canada driver list, row {0}: the card number isn't up to 4 digits; nothing loaded." -f $r) }
            $no = $no.PadLeft(4, '0')
            if ($seen.ContainsKey($no)) { throw ("Petro-Canada driver list, row {0}: card {1} is listed twice; nothing loaded." -f $r, $no) }
            $seen[$no] = 1
            $st = & $g $r "STATUS"; $notes = @()
            $status = $(if ($st -match '^(?i)(valid|active)$') { "Active" } else { "Inactive" })
            if ($status -ne "Active") { $notes += ("Status at Petro-Canada: " + $(if ($st) { $st } else { "(empty)" })) }     # only Valid seen so far
            $ver = & $g $r "VERIFIED"; if ($ver -and $ver -notmatch '^(?i)verified$') { $notes += "Phone not verified" }
            $otp = & $g $r "OTP ENABLED"; if ($otp -and $otp -notmatch '^(?i)true$') { $notes += "OTP off" }
            $name = & $g $r "DRIVER NAME"; if ($name.Length -gt 100) { $name = $name.Substring(0, 100) }
            $rows.Add([PSCustomObject]@{ Card = $no; Vehicle = $null; Driver = $null; Company = $null; Status = $status; Row = $r
                Holder = $(if ($name) { $name } else { $null }); Notes = $(if ($notes.Count) { $notes -join "; " } else { $null }) })
        }
        return @{ Rows = $rows }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
}

# ----------------------------------------------------------------------------
# Ultramar authorization report (2026-12-23), .xls: "Account No : ...", "Transaction Date From ... To ...", then a heading row:
#   Date | Card (last 4) | Site | Status | Trx Type | Prompt | Error Code | Secure ID (stars) | Driver/Vehicle | Product | Prod. Qty (L) |
#   Appr. No | Product loaded (L) | Merch. Daily Sub-total($) | Merch. ($) | Odometer | Job No/Unit No
# A fill has a Pre-authorization row and a Completion row; Prod. Qty on the completion is that product's litres ("Product loaded" adds
# up the visit's diesel and DEF). The report can be pulled for any dates: rows already loaded are skipped.
# ----------------------------------------------------------------------------
function Find-UltramarAuthHeader {
    # The sheet and heading row of an authorization report, or $null: @{ Sheet; Row; Col (heading -> column) }
    param($Pkg)
    foreach ($ws in $Pkg.Workbook.Worksheets) {
        if (-not $ws.Dimension) { continue }
        for ($r = 1; $r -le [Math]::Min($ws.Dimension.End.Row, 40); $r++) {
            $col = @{}
            for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 40); $c++) {
                $h = (([string]$ws.Cells[$r, $c].Value) -replace '\s+', ' ').Trim().ToUpperInvariant()
                if ($h -and -not $col.ContainsKey($h)) { $col[$h] = $c }
            }
            if ($col.ContainsKey("CARD") -and $col.ContainsKey("SITE") -and $col.ContainsKey("TRX TYPE") -and $col.ContainsKey("ERROR CODE")) {
                return @{ Sheet = $ws; Row = $r; Col = $col }
            }
        }
    }
    return $null
}

function Read-UltramarAuth {
    # Returns @{ Rows; From; To }. One row that can't be read fails the whole file, so a changed layout is noticed.
    param([string]$Path)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture
    $pkg = Open-ExcelPackage -Path $Path
    try {
        $x = Find-UltramarAuthHeader -Pkg $pkg
        if (-not $x) { throw "Not an Ultramar authorization report: no heading row with Card, Site, Trx Type and Error Code." }
        $ws = $x.Sheet; $col = $x.Col
        $missing = @(@("DATE", "STATUS", "DRIVER/VEHICLE", "PRODUCT", "PROD. QTY (L)", "ODOMETER") | Where-Object { -not $col.ContainsKey($_) })
        if ($missing.Count) { throw ("Ultramar authorization report: column(s) {0} missing." -f ($missing -join ", ")) }
        $acct = $null; $from = $null; $to = $null
        for ($r = 1; $r -lt $x.Row; $r++) {
            for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 40); $c++) {
                $cv = [string]$ws.Cells[$r, $c].Value       # on its own line: PowerShell 5.1 can't read [$r, $c] inside a method call
                $m = [regex]::Match($cv, '(?i)Account\s*No\s*:\s*(\d+)'); if ($m.Success) { $acct = $m.Groups[1].Value }
                $m = [regex]::Match($cv, '(?i)From\s+(\d{4}-\d{2}-\d{2})\s+To\s+(\d{4}-\d{2}-\d{2})')
                if ($m.Success) {
                    $from = [datetime]::ParseExact($m.Groups[1].Value, "yyyy-MM-dd", $ci); $to = [datetime]::ParseExact($m.Groups[2].Value, "yyyy-MM-dd", $ci)
                }
            }
        }
        if ($acct -ne $UltramarCardAccount) { throw ("Ultramar authorization report: account '{0}' isn't Cooney Transport's ({1}); nothing loaded." -f $acct, $UltramarCardAccount) }
        $t = { param($r, $name) if ($col.ContainsKey($name)) { $cv = $ws.Cells[$r, $col[$name]].Value; ([string]$cv).Trim() } else { "" } }
        $n = { param($r, $name) $v = (& $t $r $name).Replace(",", "").Replace("$", ""); if ($v -match '^\((.+)\)$') { $v = "-" + $Matches[1] }; if ($v -eq "") { [decimal]0 } else { [decimal]::Parse($v, [System.Globalization.NumberStyles]::Float, $ci) } }
        $rows = New-Object System.Collections.Generic.List[object]; $seen = @{}
        for ($r = $x.Row + 1; $r -le $ws.Dimension.End.Row; $r++) {
            $card = & $t $r "CARD"
            $type = & $t $r "TRX TYPE"
            if (-not $card -and -not $type) { continue }
            if ($card -notmatch '^\d{1,4}$') { throw ("Ultramar authorization report, row {0}: the card '{1}' isn't 4 digits; nothing loaded." -f $r, $card) }
            $card = $card.PadLeft(4, '0')
            $raw = $ws.Cells[$r, $col["DATE"]].Value
            $when = $null
            if ($raw -is [datetime]) { $when = $raw }
            elseif ($raw -is [double]) { $when = [datetime]::FromOADate($raw) }
            else { $d = [datetime]::MinValue; if ([datetime]::TryParse([string]$raw, $ci, [System.Globalization.DateTimeStyles]::None, [ref]$d)) { $when = $d } }
            if (-not $when) { throw ("Ultramar authorization report, row {0}: the date '{1}' can't be read; nothing loaded." -f $r, $raw) }
            $when = [datetime]::new([long]([Math]::Round($when.Ticks / 10000000.0) * 10000000))       # whole seconds
            $qty = & $n $r "PROD. QTY (L)"
            $site = & $t $r "SITE"; $status = & $t $r "STATUS"; $prod = & $t $r "PRODUCT"
            $unit = (& $t $r "DRIVER/VEHICLE").TrimStart('0').ToUpperInvariant()
            $odo = 0; if (-not [int]::TryParse((& $t $r "ODOMETER"), [ref]$odo)) { $odo = 0 }
            $job = & $t $r "JOB NO/UNIT NO"
            # the row's own values make its key; rows exactly alike are numbered
            $key = "{0}|{1}|{2}|{3}|{4}|{5}|{6}" -f $when.ToString("yyyyMMddHHmmss", $ci), $card, $site, $type, $status, $prod, $qty.ToString("0.000", $ci)
            $seen[$key] = 1 + [int]$seen[$key]
            $rows.Add([PSCustomObject]@{ Row = $r; Key = ("{0}|{1}" -f $key, $seen[$key]); Time = $when; Card = ($UltramarCardPrefix + $card); Site = $site; Status = $status; Type = $type
                Error = (& $t $r "ERROR CODE"); Unit = $unit; ProductType = $(if ($prod) { Get-InvoiceProductType $prod } else { $null }); Product = $prod
                Litres = $qty; Loaded = (& $n $r "PRODUCT LOADED (L)"); Approval = (& $t $r "APPR. NO")
                SubTotal = (& $n $r "MERCH. DAILY SUB-TOTAL($)"); Merch = (& $n $r "MERCH. ($)")
                Odometer = $(if ($odo -gt 0) { $odo } else { $null }); Job = $(if ($job -match '[1-9A-Za-z]') { $job } else { $null }) })
        }
        return @{ Rows = $rows; From = $from; To = $to }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
}

function Import-UltramarAuth {
    # Returns @{ Files; Failed; New; Skipped; Denied }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Skipped = 0; Denied = 0 }
    if (-not (Test-Path $UltramarAuthPath)) { return $out }
    $files = @(Get-ChildItem -Path $UltramarAuthPath -File | Where-Object { $_.Extension -in @(".xlsx", ".xls") -and $_.Name -notlike '~$*' } | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($UltramarAuthArchive, $UltramarAuthError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    Import-Module ImportExcel -ErrorAction Stop

    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false; $result = "Success"; $tran = $null
        $tmp = Join-Path $env:TEMP ("ulauth_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
        try {
            # Ultramar's file name says nothing (a long code): give it one its feed schedule knows
            if ($file.Name -notlike "Ultramar_Auth*") {
                $nn = "Ultramar_Authorizations_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd"), $file.Extension.ToLower()
                if (Test-Path -LiteralPath (Join-Path $file.DirectoryName $nn)) { $nn = "Ultramar_Authorizations_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd_HHmmss"), $file.Extension.ToLower() }
                Write-Log ("{0}: Ultramar authorization report, renamed {1}" -f $file.Name, $nn)
                $file = Rename-Item -LiteralPath $file.FullName -NewName $nn -PassThru
            }
            if ((Invoke-DataQuery -Conn $Conn -Sql "SELECT CASE WHEN OBJECT_ID('dbo.FuelCardAuthorization', 'U') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -ne 1) {
                throw "Script 25_FuelCardAuthorization.sql isn't on the server yet; run it, then drop the report again."
            }
            if ($file.Extension -ieq ".xls") { $tmp = Convert-XlsToXlsx -Path $file.FullName }
            else { Copy-Item -LiteralPath $file.FullName -Destination $tmp -Force }
            $x = Read-UltramarAuth -Path $tmp
            if ($x.From) { Add-ImportDataDay $x.From }; if ($x.To) { Add-ImportDataDay $x.To }
            $odd = @($x.Rows | Where-Object { $_.Type -notin @("Completion", "Pre-authorization") -or $_.Status -notin @("Accepted", "Denied") })
            if ($odd.Count) {
                Write-Warning ("{0}: {1} row(s) with a type or status not seen before (row {2}: '{3}', '{4}'): stored, but not made into purchases. Send the file to Claude." -f $file.Name, $odd.Count, $odd[0].Row, $odd[0].Type, $odd[0].Status)
            }
            $new = 0; $skip = 0; $denied = 0
            $tran = $Conn.BeginTransaction()
            foreach ($t in $x.Rows) {
                $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                $cmd.CommandText = @"
INSERT INTO dbo.FuelCardAuthorization (Supplier, RowKey, AuthDateTime, CardNumber, Site, Status, TrxType, ErrorCode, VehicleKeyed, ProductType, ProductName,
    Litres, LitresLoaded, ApprovalNo, MerchantSubTotal, MerchantAmount, Odometer, JobNo, SourceFile)
SELECT 'Ultramar', @key, @time, @card, @site, @status, @type, @err, @unit, @ptype, @prod, @lit, @loaded, @appr, @sub, @merch, @odo, @job, @file
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelCardAuthorization WHERE Supplier = 'Ultramar' AND RowKey = @key);
"@
                $vals = [ordered]@{ "@key" = $t.Key; "@time" = $t.Time; "@card" = $t.Card; "@site" = $t.Site; "@status" = $t.Status; "@type" = $t.Type; "@err" = $t.Error
                    "@unit" = $t.Unit; "@ptype" = $t.ProductType; "@prod" = $t.Product; "@lit" = $t.Litres; "@loaded" = $t.Loaded; "@appr" = $t.Approval
                    "@sub" = $t.SubTotal; "@merch" = $t.Merch; "@odo" = $t.Odometer; "@job" = $t.Job; "@file" = $file.Name }
                foreach ($k in $vals.Keys) { $v = $vals[$k]; if ($null -eq $v -or ($v -is [string] -and $v -eq "")) { $v = [DBNull]::Value }; [void]$cmd.Parameters.AddWithValue($k, $v) }
                if ($cmd.ExecuteNonQuery() -gt 0) { $new++; if ($t.Status -eq "Denied") { $denied++ } } else { $skip++ }
            }
            $tran.Commit(); $tran = $null
            $out.New += $new; $out.Skipped += $skip; $out.Denied += $denied
            if ($x.Rows.Count -eq 0) { $result = "NoData" } elseif ($new -eq 0) { $result = "Duplicate" }
            $fileNote = "Ultramar authorizations: {0} rows inserted, {1} duplicate" -f $new, $skip
            $runCounts = @{ Received = $x.Rows.Count; Inserted = $new; Updated = 0; Rejected = 0; Duplicate = $skip; Skipped = 0 }
            Write-Log ("{0}: Ultramar authorizations {1} to {2}: {3} row(s), {4} new ({5} denied), {6} already loaded." -f $file.Name,
                $(if ($x.From) { $x.From.ToString("yyyy-MM-dd") } else { "-" }), $(if ($x.To) { $x.To.ToString("yyyy-MM-dd") } else { "-" }), $x.Rows.Count, $new, $denied, $skip)
            $ok = $true
        }
        catch {
            if ($tran) { try { $tran.Rollback() } catch { } }
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message; $result = "Failed"
        }
        finally { if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }
        $dest = $(if ($ok) { $UltramarAuthArchive } else { $UltramarAuthError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $result -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

function Invoke-UltramarAuthApply {
    # Completions -> purchases, and invoice prices onto them (script 25). Runs every time, as either side can come first.
    param($Conn)
    if ((Invoke-DataQuery -Conn $Conn -Sql "SELECT CASE WHEN OBJECT_ID('dbo.usp_FuelCardAuthorizationApply', 'P') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -ne 1) { return }
    $r = (Invoke-DataQuery -Conn $Conn -Sql "EXEC dbo.usp_FuelCardAuthorizationApply;").Rows[0]
    if ([int]$r.NewPurchases + [int]$r.Priced + [int]$r.AlreadyInvoiced -gt 0) {
        Write-Log ("Ultramar authorizations: {0} new purchase(s) without a price yet, {1} given their invoice price, {2} already invoiced, {3} odometer(s) filled." -f $r.NewPurchases, $r.Priced, $r.AlreadyInvoiced, $r.Odometers)
    }
}

# ----------------------------------------------------------------------------
# Ultramar transaction log (2026-12-23), .xls: "Account No : ...", "Transaction Date From ... To ...", then a heading row:
#   Card No (last 4) | Vehicle No | Site No | Site description | Network | Prov | Trans. Date | Product | Reference no | Quantity | Amount
# with a SubTotal row per card and a Grand Total, which the fills must add up to. Amount = what the invoice bills, taxes in.
# ----------------------------------------------------------------------------
function Find-UltramarLogHeader {
    # The sheet and heading row of a transaction log, or $null: @{ Sheet; Row; Col (heading -> column) }
    param($Pkg)
    foreach ($ws in $Pkg.Workbook.Worksheets) {
        if (-not $ws.Dimension) { continue }
        for ($r = 1; $r -le [Math]::Min($ws.Dimension.End.Row, 40); $r++) {
            $col = @{}
            for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 40); $c++) {
                $h = (([string]$ws.Cells[$r, $c].Value) -replace '\s+', ' ').Trim().ToUpperInvariant()
                if ($h -and -not $col.ContainsKey($h)) { $col[$h] = $c }
            }
            if ($col.ContainsKey("CARD NO") -and $col.ContainsKey("SITE NO") -and $col.ContainsKey("TRANS. DATE") -and $col.ContainsKey("REFERENCE NO")) {
                return @{ Sheet = $ws; Row = $r; Col = $col }
            }
        }
    }
    return $null
}

function Read-UltramarLog {
    # Returns @{ Rows; From; To; Litres; Amount }. One row that can't be read, or a total that's off, fails the whole file.
    param([string]$Path)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture
    $pkg = Open-ExcelPackage -Path $Path
    try {
        $x = Find-UltramarLogHeader -Pkg $pkg
        if (-not $x) { throw "Not an Ultramar transaction log: no heading row with Card No, Site No, Trans. Date and Reference no." }
        $ws = $x.Sheet; $col = $x.Col
        $missing = @(@("VEHICLE NO", "SITE DESCRIPTION", "PRODUCT", "QUANTITY", "AMOUNT") | Where-Object { -not $col.ContainsKey($_) })
        if ($missing.Count) { throw ("Ultramar transaction log: column(s) {0} missing." -f ($missing -join ", ")) }
        $acct = $null; $from = $null; $to = $null
        for ($r = 1; $r -lt $x.Row; $r++) {
            for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 40); $c++) {
                $cv = [string]$ws.Cells[$r, $c].Value       # on its own line: PowerShell 5.1 can't read [$r, $c] inside a method call
                $m = [regex]::Match($cv, '(?i)Account\s*No\s*:\s*(\d+)'); if ($m.Success) { $acct = $m.Groups[1].Value }
                $m = [regex]::Match($cv, '(?i)From\s+(\d{4}-\d{2}-\d{2})\s+To\s+(\d{4}-\d{2}-\d{2})')
                if ($m.Success) {
                    $from = [datetime]::ParseExact($m.Groups[1].Value, "yyyy-MM-dd", $ci); $to = [datetime]::ParseExact($m.Groups[2].Value, "yyyy-MM-dd", $ci)
                }
            }
        }
        if ($acct -ne $UltramarCardAccount) { throw ("Ultramar transaction log: account '{0}' isn't Cooney Transport's ({1}); nothing loaded." -f $acct, $UltramarCardAccount) }
        $t = { param($r, $name) if ($col.ContainsKey($name)) { $cv = $ws.Cells[$r, $col[$name]].Value; ([string]$cv).Trim() } else { "" } }
        $n = { param($r, $name) $v = (& $t $r $name).Replace(",", "").Replace("$", ""); if ($v -match '^\((.+)\)$') { $v = "-" + $Matches[1] }; if ($v -eq "") { throw ("Ultramar transaction log, row {0}: no {1}; nothing loaded." -f $r, $name) }; [decimal]::Parse($v, [System.Globalization.NumberStyles]::Float, $ci) }
        $rows = New-Object System.Collections.Generic.List[object]; $seen = @{}
        $sumL = [decimal]0; $sumA = [decimal]0; $grand = $false
        for ($r = $x.Row + 1; $r -le $ws.Dimension.End.Row; $r++) {
            $line = @(for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 40); $c++) { $cv = $ws.Cells[$r, $c].Value; $cv = ([string]$cv).Trim(); if ($cv) { $cv } })
            if (-not $line.Count -or @($line | Where-Object { $_ -match '^(?i)sub\s*-?total$' }).Count) { continue }
            if (@($line | Where-Object { $_ -match '^(?i)grand\s*total$' }).Count) {
                $gl = & $n $r "QUANTITY"; $ga = & $n $r "AMOUNT"; $grand = $true
                # without Excel the .xls is read as displayed, so each fill's litres are rounded to 0.01: allow half of that per fill
                if ([Math]::Abs($gl - $sumL) -gt (0.01 + 0.005 * $rows.Count) -or [Math]::Abs($ga - $sumA) -gt 0.01) {
                    throw ("Ultramar transaction log: the fills add up to {0} L and {1}, but the Grand Total says {2} L and {3}; nothing loaded." -f $sumL, $sumA, $gl, $ga)
                }
                continue
            }
            $card = & $t $r "CARD NO"
            if ($card -notmatch '^\d{1,4}$') { throw ("Ultramar transaction log, row {0}: the card '{1}' isn't 4 digits; nothing loaded." -f $r, $card) }
            $ref = (& $t $r "REFERENCE NO").TrimStart('0')
            if (-not $ref) { throw ("Ultramar transaction log, row {0}: no reference number; nothing loaded." -f $r) }
            if ($seen.ContainsKey($ref)) { throw ("Ultramar transaction log, row {0}: reference {1} is there twice; nothing loaded." -f $r, $ref) }
            $seen[$ref] = 1
            $raw = $ws.Cells[$r, $col["TRANS. DATE"]].Value
            $when = $null
            if ($raw -is [datetime]) { $when = $raw }
            elseif ($raw -is [double]) { $when = [datetime]::FromOADate($raw) }
            else { $d = [datetime]::MinValue; if ([datetime]::TryParse([string]$raw, $ci, [System.Globalization.DateTimeStyles]::None, [ref]$d)) { $when = $d } }
            if (-not $when) { throw ("Ultramar transaction log, row {0}: the date '{1}' can't be read; nothing loaded." -f $r, $raw) }
            $when = [datetime]::new([long]([Math]::Round($when.Ticks / 10000000.0) * 10000000))       # whole seconds
            $qty = & $n $r "QUANTITY"; $amt = & $n $r "AMOUNT"; $sumL += $qty; $sumA += $amt
            $prod = & $t $r "PRODUCT"
            $rows.Add([PSCustomObject]@{ Row = $r; Ref = $ref; Time = $when; Card = ($UltramarCardPrefix + $card.PadLeft(4, '0')); Unit = (& $t $r "VEHICLE NO").TrimStart('0').ToUpperInvariant()
                Site = (& $t $r "SITE NO"); SiteName = (& $t $r "SITE DESCRIPTION"); Network = (& $t $r "NETWORK"); Prov = (& $t $r "PROV")
                ProductType = $(if ($prod) { Get-InvoiceProductType $prod } else { $null }); Product = $prod; Litres = $qty; Amount = $amt })
        }
        if (-not $grand -and $rows.Count) { throw "Ultramar transaction log: no Grand Total row, so the file may be cut off; nothing loaded." }
        return @{ Rows = $rows; From = $from; To = $to; Litres = $sumL; Amount = $sumA }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
}

function Import-UltramarLog {
    # Returns @{ Files; Failed; New; Updated; Skipped }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Updated = 0; Skipped = 0 }
    if (-not (Test-Path $UltramarLogPath)) { return $out }
    $files = @(Get-ChildItem -Path $UltramarLogPath -File | Where-Object { $_.Extension -in @(".xlsx", ".xls") -and $_.Name -notlike '~$*' } | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($UltramarLogArchive, $UltramarLogError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    Import-Module ImportExcel -ErrorAction Stop

    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false; $result = "Success"; $tran = $null
        $tmp = Join-Path $env:TEMP ("ullog_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
        try {
            if ($file.Name -notlike "Ultramar_Trans*") {
                $nn = "Ultramar_Transactions_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd"), $file.Extension.ToLower()
                if (Test-Path -LiteralPath (Join-Path $file.DirectoryName $nn)) { $nn = "Ultramar_Transactions_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd_HHmmss"), $file.Extension.ToLower() }
                Write-Log ("{0}: Ultramar transaction log, renamed {1}" -f $file.Name, $nn)
                $file = Rename-Item -LiteralPath $file.FullName -NewName $nn -PassThru
            }
            if ((Invoke-DataQuery -Conn $Conn -Sql "SELECT CASE WHEN OBJECT_ID('dbo.FuelCardTransactionLog', 'U') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -ne 1) {
                throw "Script 26_FuelCardTransactionLog.sql isn't on the server yet; run it, then drop the log again."
            }
            if ($file.Extension -ieq ".xls") { $tmp = Convert-XlsToXlsx -Path $file.FullName }
            else { Copy-Item -LiteralPath $file.FullName -Destination $tmp -Force }
            $x = Read-UltramarLog -Path $tmp
            if ($x.From) { Add-ImportDataDay $x.From }; if ($x.To) { Add-ImportDataDay $x.To }
            $new = 0; $upd = 0; $skip = 0
            $tran = $Conn.BeginTransaction()
            foreach ($t in $x.Rows) {
                $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                # a fill already there is only touched when Ultramar changed its litres or amount
                $cmd.CommandText = @"
IF NOT EXISTS (SELECT 1 FROM dbo.FuelCardTransactionLog WHERE Supplier = 'Ultramar' AND ReferenceNo = @ref)
BEGIN
    INSERT INTO dbo.FuelCardTransactionLog (Supplier, ReferenceNo, TransDateTime, CardNumber, VehicleKeyed, Site, SiteName, Network, Province, ProductType, ProductName, Litres, Amount, SourceFile)
    VALUES ('Ultramar', @ref, @time, @card, @unit, @site, @sname, @net, @prov, @ptype, @prod, @lit, @amt, @file);
    SELECT 1;
END
ELSE
BEGIN
    UPDATE dbo.FuelCardTransactionLog SET Litres = @lit, Amount = @amt, SourceFile = @file, UpdatedAt = GETDATE()
    WHERE Supplier = 'Ultramar' AND ReferenceNo = @ref AND (Litres <> @lit OR Amount <> @amt);
    SELECT CASE WHEN @@ROWCOUNT > 0 THEN 2 ELSE 0 END;
END
"@
                $vals = [ordered]@{ "@ref" = $t.Ref; "@time" = $t.Time; "@card" = $t.Card; "@unit" = $t.Unit; "@site" = $t.Site; "@sname" = $t.SiteName; "@net" = $t.Network
                    "@prov" = $t.Prov; "@ptype" = $t.ProductType; "@prod" = $t.Product; "@lit" = $t.Litres; "@amt" = $t.Amount; "@file" = $file.Name }
                foreach ($k in $vals.Keys) { $v = $vals[$k]; if ($null -eq $v -or ($v -is [string] -and $v -eq "")) { $v = [DBNull]::Value }; [void]$cmd.Parameters.AddWithValue($k, $v) }
                switch ([int]$cmd.ExecuteScalar()) { 1 { $new++ } 2 { $upd++ } default { $skip++ } }
            }
            $tran.Commit(); $tran = $null
            $out.New += $new; $out.Updated += $upd; $out.Skipped += $skip
            if ($x.Rows.Count -eq 0) { $result = "NoData" } elseif ($new + $upd -eq 0) { $result = "Duplicate" }
            $fileNote = "Ultramar transaction log: {0} rows inserted, {1} updated, {2} duplicate" -f $new, $upd, $skip
            $runCounts = @{ Received = $x.Rows.Count; Inserted = $new; Updated = $upd; Rejected = 0; Duplicate = $skip; Skipped = 0 }
            Write-Log ("{0}: Ultramar transaction log {1} to {2}: {3} fill(s), {4:N3} L, `${5:N2} (adds up to its Grand Total): {6} new, {7} changed, {8} already loaded." -f $file.Name,
                $(if ($x.From) { $x.From.ToString("yyyy-MM-dd") } else { "-" }), $(if ($x.To) { $x.To.ToString("yyyy-MM-dd") } else { "-" }), $x.Rows.Count, $x.Litres, $x.Amount, $new, $upd, $skip)
            $ok = $true
        }
        catch {
            if ($tran) { try { $tran.Rollback() } catch { } }
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message; $result = "Failed"
        }
        finally { if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }
        $dest = $(if ($ok) { $UltramarLogArchive } else { $UltramarLogError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $result -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

function Invoke-UltramarLogApply {
    # The log's amounts onto the purchases that have no invoice yet (script 26). After Invoke-UltramarAuthApply, which makes them.
    param($Conn)
    if ((Invoke-DataQuery -Conn $Conn -Sql "SELECT CASE WHEN OBJECT_ID('dbo.usp_FuelCardTransactionLogApply', 'P') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -ne 1) { return }
    $r = (Invoke-DataQuery -Conn $Conn -Sql "EXEC dbo.usp_FuelCardTransactionLogApply;").Rows[0]
    if ([int]$r.Priced + [int]$r.AlreadyInvoiced -gt 0) {
        Write-Log ("Ultramar transaction log: {0} purchase(s) given their price, {1} already invoiced, {2} on the log but not among the purchases, {3} purchase(s) still without a price." -f $r.Priced, $r.AlreadyInvoiced, $r.NoPurchase, $r.StillNoPrice)
    }
}

# ----------------------------------------------------------------------------
# Ultramar price report (2026-12-23), .xls: "Account No : ...", "Prices Date From ... To ...", then a heading row:
#   Effective Date | Site No | Site Description | Province | Product | Price (Before Tax) | Tax Total | Price (After Tax)
# One row per station, product and day for the whole country (about 600 a day). Nothing is added up in it.
# ----------------------------------------------------------------------------
function Find-UltramarPriceHeader {
    # The sheet and heading row of a price report, or $null: @{ Sheet; Row; Col (heading -> column) }
    param($Pkg)
    foreach ($ws in $Pkg.Workbook.Worksheets) {
        if (-not $ws.Dimension) { continue }
        for ($r = 1; $r -le [Math]::Min($ws.Dimension.End.Row, 40); $r++) {
            $col = @{}
            for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 40); $c++) {
                $h = (([string]$ws.Cells[$r, $c].Value) -replace '\s+', ' ').Trim().ToUpperInvariant()
                if ($h -and -not $col.ContainsKey($h)) { $col[$h] = $c }
            }
            if ($col.ContainsKey("EFFECTIVE DATE") -and $col.ContainsKey("SITE NO") -and $col.ContainsKey("PRICE (AFTER TAX)")) {
                return @{ Sheet = $ws; Row = $r; Col = $col }
            }
        }
    }
    return $null
}

function Read-UltramarPrices {
    # Returns @{ Data (a DataTable, one row per day, site and product); From; To; Total (rows in the file); Clash (same key, another price) }
    param([string]$Path)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture; $fl = [System.Globalization.NumberStyles]::Float
    $pkg = Open-ExcelPackage -Path $Path
    try {
        $x = Find-UltramarPriceHeader -Pkg $pkg
        if (-not $x) { throw "Not an Ultramar price report: no heading row with Effective Date, Site No and Price (After Tax)." }
        $ws = $x.Sheet; $col = $x.Col
        $missing = @(@("SITE DESCRIPTION", "PROVINCE", "PRODUCT", "PRICE (BEFORE TAX)", "TAX TOTAL") | Where-Object { -not $col.ContainsKey($_) })
        if ($missing.Count) { throw ("Ultramar price report: column(s) {0} missing." -f ($missing -join ", ")) }
        $acct = $null
        for ($r = 1; $r -lt $x.Row; $r++) {
            for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 40); $c++) {
                $cv = [string]$ws.Cells[$r, $c].Value       # on its own line: PowerShell 5.1 can't read [$r, $c] inside a method call
                $m = [regex]::Match($cv, '(?i)Account\s*No\s*:\s*(\d+)'); if ($m.Success) { $acct = $m.Groups[1].Value }
            }
        }
        if ($acct -ne $UltramarCardAccount) { throw ("Ultramar price report: account '{0}' isn't Cooney Transport's ({1}); nothing loaded." -f $acct, $UltramarCardAccount) }
        $dt = New-Object System.Data.DataTable
        foreach ($n in @("PriceDate", "Site", "SiteName", "Province", "ProductName", "PriceBeforeTax", "TaxTotal", "PriceAfterTax")) {
            $type = $(if ($n -eq "PriceDate") { [datetime] } elseif ($n -like "Price*" -or $n -eq "TaxTotal") { [decimal] } else { [string] })
            [void]$dt.Columns.Add($n, $type)
        }
        $cD = $col["EFFECTIVE DATE"]; $cS = $col["SITE NO"]; $cN = $col["SITE DESCRIPTION"]; $cP = $col["PROVINCE"]; $cG = $col["PRODUCT"]
        $cB = $col["PRICE (BEFORE TAX)"]; $cT = $col["TAX TOTAL"]; $cA = $col["PRICE (AFTER TAX)"]
        $seen = @{}; $total = 0; $clash = 0; $from = $null; $to = $null; $last = $ws.Dimension.End.Row
        for ($r = $x.Row + 1; $r -le $last; $r++) {
            $prov = [string]$ws.Cells[$r, $cP].Value
            if (-not $prov) { continue }
            $total++
            $prov = $prov.Trim().ToUpperInvariant()
            if ($UltramarPriceProvinces -notcontains $prov) { continue }
            $raw = $ws.Cells[$r, $cD].Value
            $day = $null
            if ($raw -is [datetime]) { $day = $raw.Date }
            elseif ($raw -is [double]) { $day = [datetime]::FromOADate($raw).Date }
            else { $d = [datetime]::MinValue; if ([datetime]::TryParse([string]$raw, $ci, [System.Globalization.DateTimeStyles]::None, [ref]$d)) { $day = $d.Date } }
            $site = [string]$ws.Cells[$r, $cS].Value; $site = $site.Trim().TrimStart('0')
            $prod = [string]$ws.Cells[$r, $cG].Value; $prod = $prod.Trim()
            $name = [string]$ws.Cells[$r, $cN].Value; $name = ($name -replace '\s+', ' ').Trim()
            if (-not $day -or -not $site -or -not $prod) { throw ("Ultramar price report, row {0}: no date, site or product that can be read; nothing loaded." -f $r) }
            $v = @(foreach ($c in @($cB, $cT, $cA)) { $cv = $ws.Cells[$r, $c].Value; $cv = ([string]$cv).Replace("$", "").Replace(",", "").Trim(); $q = [decimal]0
                if (-not [decimal]::TryParse($cv, $fl, $ci, [ref]$q)) { throw ("Ultramar price report, row {0}: the price '{1}' can't be read; nothing loaded." -f $r, $cv) }; $q })
            if ([Math]::Abs($v[0] + $v[1] - $v[2]) -gt 0.001) { throw ("Ultramar price report, row {0}: {1} + {2} tax isn't {3}; nothing loaded." -f $r, $v[0], $v[1], $v[2]) }
            if ($null -eq $from -or $day -lt $from) { $from = $day }; if ($null -eq $to -or $day -gt $to) { $to = $day }
            # a station can be listed under two names (26301: "St-Louis-de-Blandford" and "xxx, boul. Renault"): one row, the real name
            $key = "{0}|{1}|{2}" -f $day.ToString("yyyyMMdd", $ci), $site, $prod
            if ($seen.ContainsKey($key)) {
                $o = $seen[$key]
                if ($o["PriceAfterTax"] -ne $v[2]) { $clash++ }
                if (([string]$o["SiteName"]) -like "xxx*") { $o["SiteName"] = $name }
                continue
            }
            $row = $dt.NewRow()
            $row["PriceDate"] = $day; $row["Site"] = $site; $row["SiteName"] = $name; $row["Province"] = $prov; $row["ProductName"] = $prod
            $row["PriceBeforeTax"] = $v[0]; $row["TaxTotal"] = $v[1]; $row["PriceAfterTax"] = $v[2]
            $dt.Rows.Add($row); $seen[$key] = $row
        }
        if ($total -gt 0 -and $dt.Rows.Count -eq 0) { throw ("Ultramar price report: {0} prices, none for {1}; nothing loaded." -f $total, ($UltramarPriceProvinces -join " / ")) }
        return @{ Data = $dt; From = $from; To = $to; Total = $total; Clash = $clash }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
}

function Import-UltramarPrices {
    # Returns @{ Files; Failed; New; Updated; Skipped }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Updated = 0; Skipped = 0 }
    if (-not (Test-Path $UltramarPricePath)) { return $out }
    $files = @(Get-ChildItem -Path $UltramarPricePath -File | Where-Object { $_.Extension -in @(".xlsx", ".xls") -and $_.Name -notlike '~$*' } | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($UltramarPriceArchive, $UltramarPriceError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    Import-Module ImportExcel -ErrorAction Stop

    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false; $result = "Success"; $tran = $null
        $tmp = Join-Path $env:TEMP ("ulprice_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
        try {
            if ($file.Name -notlike "Ultramar_Prices*") {
                $nn = "Ultramar_Prices_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd"), $file.Extension.ToLower()
                if (Test-Path -LiteralPath (Join-Path $file.DirectoryName $nn)) { $nn = "Ultramar_Prices_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd_HHmmss"), $file.Extension.ToLower() }
                Write-Log ("{0}: Ultramar price report, renamed {1}" -f $file.Name, $nn)
                $file = Rename-Item -LiteralPath $file.FullName -NewName $nn -PassThru
            }
            if ((Invoke-DataQuery -Conn $Conn -Sql "SELECT CASE WHEN OBJECT_ID('dbo.FuelStationPrice', 'U') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -ne 1) {
                throw "Script 27_FuelStationPrice.sql isn't on the server yet; run it, then drop the report again."
            }
            if ($file.Extension -ieq ".xls") { $tmp = Convert-XlsToXlsx -Path $file.FullName }
            else { Copy-Item -LiteralPath $file.FullName -Destination $tmp -Force }
            $x = Read-UltramarPrices -Path $tmp
            if ($x.From) { Add-ImportDataDay $x.From }; if ($x.To) { Add-ImportDataDay $x.To }
            if ($x.Clash) { Write-Warning ("{0}: {1} station price(s) listed twice with different prices; the first one is kept." -f $file.Name, $x.Clash) }
            $tran = $Conn.BeginTransaction()
            $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
            $cmd.CommandText = @"
IF OBJECT_ID('tempdb..#UltramarPrice') IS NOT NULL DROP TABLE #UltramarPrice;
CREATE TABLE #UltramarPrice (PriceDate date NOT NULL, Site varchar(20) COLLATE DATABASE_DEFAULT NOT NULL, SiteName varchar(100) COLLATE DATABASE_DEFAULT NULL, Province varchar(10) COLLATE DATABASE_DEFAULT NOT NULL,
    ProductName varchar(60) COLLATE DATABASE_DEFAULT NOT NULL, PriceBeforeTax decimal(9, 4) NOT NULL, TaxTotal decimal(9, 4) NOT NULL, PriceAfterTax decimal(9, 4) NOT NULL);
"@
            [void]$cmd.ExecuteNonQuery()
            if ($x.Data.Rows.Count) { Write-Bulk -Conn $Conn -Table "#UltramarPrice" -Data $x.Data -Transaction $tran }
            $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran; $cmd.CommandTimeout = 300
            $cmd.CommandText = @"
UPDATE P SET PriceBeforeTax = N.PriceBeforeTax, TaxTotal = N.TaxTotal, PriceAfterTax = N.PriceAfterTax, SourceFile = @file, UpdatedAt = GETDATE()
FROM dbo.FuelStationPrice P JOIN #UltramarPrice N ON P.Supplier = 'Ultramar' AND P.PriceDate = N.PriceDate AND P.Site = N.Site AND P.ProductName = N.ProductName
WHERE P.PriceBeforeTax <> N.PriceBeforeTax OR P.TaxTotal <> N.TaxTotal OR P.PriceAfterTax <> N.PriceAfterTax;
SELECT @@ROWCOUNT;
"@
            [void]$cmd.Parameters.AddWithValue("@file", $file.Name)
            $upd = [int]$cmd.ExecuteScalar()
            $cmd.CommandText = @"
INSERT INTO dbo.FuelStationPrice (Supplier, PriceDate, Site, SiteName, Province, ProductName, PriceBeforeTax, TaxTotal, PriceAfterTax, SourceFile)
SELECT 'Ultramar', N.PriceDate, N.Site, N.SiteName, N.Province, N.ProductName, N.PriceBeforeTax, N.TaxTotal, N.PriceAfterTax, @file
FROM #UltramarPrice N
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelStationPrice P WHERE P.Supplier = 'Ultramar' AND P.PriceDate = N.PriceDate AND P.Site = N.Site AND P.ProductName = N.ProductName);
SELECT @@ROWCOUNT;
"@
            $new = [int]$cmd.ExecuteScalar()
            $tran.Commit(); $tran = $null
            $kept = $x.Data.Rows.Count; $skip = $kept - $new - $upd
            $out.New += $new; $out.Updated += $upd; $out.Skipped += $skip
            if ($kept -eq 0) { $result = "NoData" } elseif ($new + $upd -eq 0) { $result = "Duplicate" }
            $fileNote = "Ultramar prices: {0} rows inserted, {1} updated, {2} duplicate" -f $new, $upd, $skip
            $runCounts = @{ Received = $x.Total; Inserted = $new; Updated = $upd; Rejected = 0; Duplicate = $skip; Skipped = ($x.Total - $kept) }
            Write-Log ("{0}: Ultramar prices {1} to {2}: {3} in the file, {4} kept for {5}: {6} new, {7} changed, {8} already loaded." -f $file.Name,
                $(if ($x.From) { $x.From.ToString("yyyy-MM-dd") } else { "-" }), $(if ($x.To) { $x.To.ToString("yyyy-MM-dd") } else { "-" }), $x.Total, $kept, ($UltramarPriceProvinces -join " / "), $new, $upd, $skip)
            $ok = $true
        }
        catch {
            if ($tran) { try { $tran.Rollback() } catch { } }
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message; $result = "Failed"
        }
        finally { if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }
        $dest = $(if ($ok) { $UltramarPriceArchive } else { $UltramarPriceError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $result -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    if ($out.New + $out.Updated -gt 0) {
        try {
            $k = (Invoke-DataQuery -Conn $Conn -Sql "SELECT COUNT(*) AS N, ISNULL(SUM(CASE WHEN PriceStatus <> 'Match' THEN 1 ELSE 0 END), 0) AS Differs FROM dbo.vFuelPriceCheck;").Rows[0]
            Write-Log ("Ultramar prices: {0} purchase(s) compared with the price report, {1} billed at another price." -f $k.N, $k.Differs)
        }
        catch { Write-Warning ("Ultramar prices are loaded, but the purchases couldn't be compared (vFuelPriceCheck): {0}" -f $_.Exception.Message) }
    }
    return $out
}

# ----------------------------------------------------------------------------
# Petro-Canada's Petro-Pass price list (2026-12-24), .csv, one product a file; every download has the account number as its name:
#   Petro-Canada Petro-Pass Price ... | (As of: 2026-12-24) | Account: 7081539363 - ... | Product: D1 - DIESEL - ULS (or EF - DEF BULK)
#   site, name, province, price excl. GST/HST and PST, FCT + FET, CBN + PFT + UTT, base price excl. tax, effective date, time
# ----------------------------------------------------------------------------
function Test-PetroPriceFile {
    param([string]$Path)
    return [bool](@(Get-Content -LiteralPath $Path -TotalCount 5 -ErrorAction Stop) -match 'Petro-Pass Price')
}

function Read-PetroPrices {
    # Returns @{ AsOf; Product; Rows; Total; NoProvince }
    param([string]$Path)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture; $none = [System.Globalization.DateTimeStyles]::None
    $out = @{ AsOf = $null; Product = $null; Rows = New-Object System.Collections.Generic.List[object]; Total = 0; NoProvince = 0 }
    $acct = $null; $seen = @{}; $n = 0
    $rx = '^\s*(\d+)\s*,(.*),\s*([A-Za-z]{0,2})\s*,\s*(\d*\.\d+)\s*,\s*(\d*\.\d+)\s*,\s*(\d*\.\d+)\s*,\s*(\d*\.\d+)\s*,\s*(\d{4}-\d{2}-\d{2})\s*,\s*(\d{1,2}:\d{2})\s*$'
    foreach ($line in @(Get-Content -LiteralPath $Path -ErrorAction Stop)) {
        $n++
        if ($line -match 'As of:\s*(\d{4}-\d{2}-\d{2})') { $out.AsOf = [datetime]::ParseExact($Matches[1], "yyyy-MM-dd", $ci); continue }
        if ($line -match '^\s*Account:\s*(\d+)') { $acct = $Matches[1]; continue }
        if ($line -match '^\s*Product:\s*(\S+)\s*-\s*([^,]+)') {
            $p = Get-PPProductType $Matches[2]
            if ($p -eq "Other") { throw ("Petro-Canada price list: product '{0}' is neither diesel nor DEF; nothing loaded." -f $Matches[2].Trim()) }
            if ($out.Product -and $out.Product -ne $p) { throw "Petro-Canada price list: more than one product in the file; nothing loaded." }
            $out.Product = $p; continue
        }
        if ($line -notmatch '^\s*\d+\s*,') { continue }
        $m = [regex]::Match($line, $rx)
        if (-not $m.Success) { throw ("Petro-Canada price list, line {0} can't be read; nothing loaded: {1}" -f $n, $line.Trim()) }
        $out.Total++
        $name = ($m.Groups[2].Value -replace '\s+', ' ').Trim(); $prov = $m.Groups[3].Value.ToUpperInvariant()
        if (-not $prov -and $name -match '^(.+) ([A-Z]{2})$') { $name = $Matches[1]; $prov = $Matches[2] }      # YAMACHICHE   QC, with an empty province column
        if ($prov -eq "PQ") { $prov = "QC" }
        $price = [decimal]::Parse($m.Groups[4].Value, $ci); $fet = [decimal]::Parse($m.Groups[5].Value, $ci); $road = [decimal]::Parse($m.Groups[6].Value, $ci); $base = [decimal]::Parse($m.Groups[7].Value, $ci)
        if ([Math]::Abs($price - $base - $fet - $road) -gt 0.0002) { throw ("Petro-Canada price list, line {0}: base price and taxes don't add up to the price; nothing loaded: {1}" -f $n, $line.Trim()) }
        if (-not $prov) { $out.NoProvince++; continue }
        if ($PetroPriceTax.Keys -notcontains $prov) { continue }
        $site = $m.Groups[1].Value.TrimStart('0'); if ($seen.ContainsKey($site)) { continue }; $seen[$site] = 1
        $eff = [datetime]::MinValue; $effText = $m.Groups[8].Value + " " + $m.Groups[9].Value
        if (-not [datetime]::TryParseExact($effText, "yyyy-MM-dd H:mm", $ci, $none, [ref]$eff)) { throw ("Petro-Canada price list, line {0}: effective date '{1}' can't be read; nothing loaded." -f $n, $effText) }
        $all = [Math]::Round($price * (1 + [decimal]$PetroPriceTax[$prov]), 4, [MidpointRounding]::AwayFromZero)
        $out.Rows.Add([PSCustomObject]@{ Site = $site; Name = $name; Province = $prov; Base = $base; FET = $fet; Road = $road; Price = $price; After = $all; Effective = $eff })
    }
    if ($acct -ne $PetroPassAccount) { throw ("Petro-Canada price list: account '{0}' isn't Cooney Transport's ({1}); nothing loaded." -f $acct, $PetroPassAccount) }
    if (-not $out.AsOf -or -not $out.Product) { throw "Petro-Canada price list: no 'As of' date or no product in the heading; nothing loaded." }
    if ($out.Rows.Count -eq 0) { throw "Petro-Canada price list: no Ontario or Quebec prices in it; nothing loaded." }
    return $out
}

function Import-PetroPrices {
    # Returns @{ Files; Failed; New; Updated; Skipped }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Updated = 0; Skipped = 0 }
    if (-not (Test-Path $PetroPricePath)) { return $out }
    $files = @(Get-ChildItem -Path $PetroPricePath -File | Where-Object { $_.Extension -ieq ".csv" } | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($PetroPriceArchive, $PetroPriceError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }

    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false; $result = "Success"; $tran = $null
        try {
            if ((Invoke-DataQuery -Conn $Conn -Sql "SELECT CASE WHEN COL_LENGTH('dbo.FuelStationPrice', 'PriceExSalesTax') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -ne 1) {
                throw "Script 34_PetroPassPrices.sql isn't on the server yet; run it, then drop the price list again."
            }
            $x = Read-PetroPrices -Path $file.FullName
            # diesel and DEF both download under the account number: name them by product and day, as the feed schedule expects
            $stem = "PetroPass_Prices_{0}_{1}" -f $x.Product, $x.AsOf.ToString("yyyy-MM-dd")
            if ($file.Name -notlike "$stem*") {
                $nn = "$stem.csv"
                if (Test-Path -LiteralPath (Join-Path $file.DirectoryName $nn)) { $nn = "{0}_{1}.csv" -f $stem, (Get-Date -Format "HHmmssfff") }
                Write-Log ("{0}: Petro-Canada {1} price list, renamed {2}" -f $file.Name, $x.Product, $nn)
                $file = Rename-Item -LiteralPath $file.FullName -NewName $nn -PassThru
            }
            Add-ImportDataDay $x.AsOf
            if ($x.NoProvince) { Write-Warning ("{0}: {1} station(s) without a province left out." -f $file.Name, $x.NoProvince) }
            $new = 0; $upd = 0
            $tran = $Conn.BeginTransaction()
            foreach ($r in $x.Rows) {
                $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                $cmd.CommandText = @"
IF NOT EXISTS (SELECT 1 FROM dbo.FuelStationPrice WHERE Supplier = 'PetroPass' AND PriceDate = @day AND Site = @site AND ProductName = @prod)
BEGIN
    INSERT INTO dbo.FuelStationPrice (Supplier, PriceDate, Site, SiteName, Province, ProductName, PriceBeforeTax, TaxTotal, PriceAfterTax, FET, RoadTax, PriceExSalesTax, EffectiveAt, SourceFile)
    VALUES ('PetroPass', @day, @site, @name, @prov, @prod, @base, @after - @base, @after, @fet, @road, @price, @eff, @file);
    SELECT 1;
END
ELSE
BEGIN
    UPDATE dbo.FuelStationPrice
    SET PriceBeforeTax = @base, TaxTotal = @after - @base, PriceAfterTax = @after, FET = @fet, RoadTax = @road, PriceExSalesTax = @price, EffectiveAt = @eff, SourceFile = @file, UpdatedAt = GETDATE()
    WHERE Supplier = 'PetroPass' AND PriceDate = @day AND Site = @site AND ProductName = @prod
      AND (PriceBeforeTax <> @base OR PriceAfterTax <> @after OR FET <> @fet OR RoadTax <> @road OR PriceExSalesTax <> @price OR EffectiveAt <> @eff);
    SELECT CASE WHEN @@ROWCOUNT > 0 THEN 2 ELSE 0 END;
END
"@
                $vals = [ordered]@{ "@day" = $x.AsOf; "@site" = $r.Site; "@name" = $r.Name; "@prov" = $r.Province; "@prod" = $x.Product; "@base" = $r.Base; "@after" = $r.After
                    "@fet" = $r.FET; "@road" = $r.Road; "@price" = $r.Price; "@eff" = $r.Effective; "@file" = $file.Name }
                foreach ($k in $vals.Keys) { [void]$cmd.Parameters.AddWithValue($k, $vals[$k]) }
                switch ([int]$cmd.ExecuteScalar()) { 1 { $new++ } 2 { $upd++ } }
            }
            $tran.Commit(); $tran = $null
            $kept = $x.Rows.Count; $skip = $kept - $new - $upd
            $out.New += $new; $out.Updated += $upd; $out.Skipped += $skip
            if ($new + $upd -eq 0) { $result = "Duplicate" }
            $fileNote = "Petro-Canada {0} prices: {1} rows inserted, {2} updated, {3} duplicate" -f $x.Product, $new, $upd, $skip
            $runCounts = @{ Received = $x.Total; Inserted = $new; Updated = $upd; Rejected = 0; Duplicate = $skip; Skipped = ($x.Total - $kept) }
            Write-Log ("{0}: Petro-Canada {1} prices for {2}: {3} station(s): {4} new, {5} changed, {6} already loaded." -f $file.Name, $x.Product, $x.AsOf.ToString("yyyy-MM-dd"), $kept, $new, $upd, $skip)
            $ok = $true
        }
        catch {
            if ($tran) { try { $tran.Rollback() } catch { } }
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message; $result = "Failed"
        }
        $dest = $(if ($ok) { $PetroPriceArchive } else { $PetroPriceError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $result -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

# ----------------------------------------------------------------------------
# Petro-Canada's Declined Transaction Report (2026-12-23), Excel: "Declined Transaction Report", "Account: 7081539363 - COONEY
# TRANSPORT LTD", then a heading row:
#   Card# (last 4) | SALES DATE (MM/dd/yyyy) | SALES TIME | Location | City | Driver Name | PROV | Channel | SITE | REASON | Amount $
# The dates chosen on the site are ignored: every report goes back over a year. Rows already loaded are skipped.
# ----------------------------------------------------------------------------
function Find-PetroDeclinedHeader {
    # The sheet and heading row of a declined report, or $null: @{ Sheet; Row; Col (heading -> column); Empty }
    # Empty: a day without refusals has no headings, only the title and "NO TRANSACTIONS FOUND" (2026-12-24); Row is then that line
    param($Pkg)
    foreach ($ws in $Pkg.Workbook.Worksheets) {
        if (-not $ws.Dimension) { continue }
        $title = $false
        for ($r = 1; $r -le [Math]::Min($ws.Dimension.End.Row, 40); $r++) {
            $col = @{}
            for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 40); $c++) {
                $h = (([string]$ws.Cells[$r, $c].Value) -replace '\s+', ' ').Trim().ToUpperInvariant()
                if ($h -and -not $col.ContainsKey($h)) { $col[$h] = $c }
            }
            if ($col.ContainsKey("CARD#") -and $col.ContainsKey("SALES DATE") -and $col.ContainsKey("REASON")) { return @{ Sheet = $ws; Row = $r; Col = $col; Empty = $false } }
            if ($col.ContainsKey("DECLINED TRANSACTION REPORT")) { $title = $true }
            if ($title -and $col.ContainsKey("NO TRANSACTIONS FOUND")) { return @{ Sheet = $ws; Row = $r; Col = $col; Empty = $true } }
        }
    }
    return $null
}

function Read-PetroDeclined {
    # Returns @{ Rows; From; To }
    param([string]$Path)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture
    $out = @{ Rows = New-Object System.Collections.Generic.List[object]; From = $null; To = $null }
    $pkg = Open-ExcelPackage -Path $Path
    try {
        $x = Find-PetroDeclinedHeader -Pkg $pkg
        if (-not $x) { throw "Not a Petro-Canada Declined Transaction Report: no heading row with Card#, SALES DATE and REASON." }
        $ws = $x.Sheet; $col = $x.Col
        $missing = @(@("SALES TIME", "LOCATION", "CITY", "DRIVER NAME", "PROV", "SITE", "AMOUNT $") | Where-Object { -not $x.Empty -and -not $col.ContainsKey($_) })
        if ($missing.Count) { throw ("Petro-Canada declined report: column(s) {0} missing." -f ($missing -join ", ")) }
        $acct = $null
        for ($r = 1; $r -lt $x.Row; $r++) {
            for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 40); $c++) {
                $cv = [string]$ws.Cells[$r, $c].Value       # on its own line: PowerShell 5.1 can't read [$r, $c] inside a method call
                $m = [regex]::Match($cv, '(?i)Account\s*:\s*(\d+)'); if ($m.Success) { $acct = $m.Groups[1].Value }
                $m = [regex]::Match($cv, '(?i)Purchase date\s+(\d{4}-\d{2}-\d{2})\s+to\s+(\d{4}-\d{2}-\d{2})')
                if ($m.Success -and $x.Empty) { $out.From = [datetime]::ParseExact($m.Groups[1].Value, "yyyy-MM-dd", $ci); $out.To = [datetime]::ParseExact($m.Groups[2].Value, "yyyy-MM-dd", $ci) }
            }
        }
        if ($acct -ne $PetroPassAccount) { throw ("Petro-Canada declined report: account '{0}' isn't Cooney Transport's ({1}); nothing loaded." -f $acct, $PetroPassAccount) }
        if ($x.Empty) { return $out }       # nothing was declined
        $g = { param($r, $name) (([string]$ws.Cells[$r, $col[$name]].Value) -replace '\s+', ' ').Trim() }
        for ($r = $x.Row + 1; $r -le $ws.Dimension.End.Row; $r++) {
            $card = & $g $r "CARD#"; $why = & $g $r "REASON"
            if (-not $card -and -not $why) { continue }
            $dRaw = $ws.Cells[$r, $col["SALES DATE"]].Value; $tRaw = $ws.Cells[$r, $col["SALES TIME"]].Value
            $day = $null; $tod = $null; $d = [datetime]::MinValue; $ts = [timespan]::Zero
            if ($dRaw -is [datetime]) { $day = $dRaw.Date } elseif ($dRaw -is [double]) { $day = [datetime]::FromOADate($dRaw).Date }
            elseif ([datetime]::TryParseExact(([string]$dRaw).Trim(), "MM/dd/yyyy", $ci, [System.Globalization.DateTimeStyles]::None, [ref]$d)) { $day = $d.Date }
            if ($tRaw -is [datetime]) { $tod = $tRaw.TimeOfDay } elseif ($tRaw -is [double]) { $tod = [datetime]::FromOADate($tRaw).TimeOfDay }
            elseif ([timespan]::TryParse(([string]$tRaw).Trim(), $ci, [ref]$ts)) { $tod = $ts }
            if ($card -notmatch '^\d{1,4}$' -or $null -eq $day -or $null -eq $tod) {
                throw ("Petro-Canada declined report, row {0}: card '{1}', date '{2}' or time '{3}' can't be read; nothing loaded." -f $r, $card, $dRaw, $tRaw)
            }
            $when = $day.Add($tod); $card = $card.PadLeft(4, '0'); $site = & $g $r "SITE"
            $amt = [decimal]0; $av = $ws.Cells[$r, $col["AMOUNT $"]].Value; $at = ([string]$av).Replace(",", "").Replace("$", "").Trim()
            if ($at -and -not [decimal]::TryParse($at, [System.Globalization.NumberStyles]::Float, $ci, [ref]$amt)) { throw ("Petro-Canada declined report, row {0}: the amount '{1}' can't be read; nothing loaded." -f $r, $av) }
            if ($null -eq $out.From -or $when -lt $out.From) { $out.From = $when }; if ($null -eq $out.To -or $when -gt $out.To) { $out.To = $when }
            $key = "{0}|{1}|{2}|{3}" -f $card, $when.ToString("yyyyMMddHHmmss", $ci), $site, $why
            if ($key.Length -gt 150) { $key = $key.Substring(0, 150) }
            $out.Rows.Add([PSCustomObject]@{ Key = $key; Time = $when; Card = $card; Site = $site; Reason = $why; Driver = (& $g $r "DRIVER NAME"); Location = (& $g $r "LOCATION")
                City = (& $g $r "CITY"); Province = (& $g $r "PROV"); Amount = $amt; Row = $r })
        }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
    return $out
}

function Read-PetroDeclinedPdf {
    # 2026-12-25: the same report downloaded as a PDF. Only an empty one is taken; one with swipes has to be the Excel download.
    param([string]$Path)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture
    $out = @{ Rows = New-Object System.Collections.Generic.List[object]; From = $null; To = $null }
    $t = ((Get-PdfText -Path $Path) -join " ") -replace '\s+', ' '
    if ($t -notmatch 'Declined Transaction Report') { throw "Not a Petro-Canada Declined Transaction Report." }
    $m = [regex]::Match($t, '(?i)Account\s*:\s*(\d+)'); $acct = $(if ($m.Success) { $m.Groups[1].Value } else { $null })
    if ($acct -ne $PetroPassAccount) { throw ("Petro-Canada declined report: account '{0}' isn't Cooney Transport's ({1}); nothing loaded." -f $acct, $PetroPassAccount) }
    if ($t -notmatch 'NO TRANSACTIONS FOUND') { throw "Petro-Canada declined report as a PDF: only the Excel download can be loaded. Download it again as Excel and drop that in the Inbox." }
    $m = [regex]::Match($t, '(?i)Purchase date\s+(\d{4}-\d{2}-\d{2})\s+to\s+(\d{4}-\d{2}-\d{2})')
    if ($m.Success) { $out.From = [datetime]::ParseExact($m.Groups[1].Value, "yyyy-MM-dd", $ci); $out.To = [datetime]::ParseExact($m.Groups[2].Value, "yyyy-MM-dd", $ci) }
    return $out
}

function Import-PetroDeclined {
    # Returns @{ Files; Failed; New; Skipped }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Skipped = 0 }
    if (-not (Test-Path $PetroDeclinedPath)) { return $out }
    $files = @(Get-ChildItem -Path $PetroDeclinedPath -File | Where-Object { $_.Extension -in @(".xlsx", ".excelopenxml", ".pdf") -and $_.Name -notlike '~$*' } | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($PetroDeclinedArchive, $PetroDeclinedError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    Import-Module ImportExcel -ErrorAction Stop

    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false; $result = "Success"; $tran = $null
        $tmp = Join-Path $env:TEMP ("ppdecl_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
        try {
            # every download is called Report: give it a name its feed schedule knows
            $isPdf = ($file.Extension -ieq ".pdf"); $ext = $(if ($isPdf) { ".pdf" } else { ".xlsx" })
            if ($file.Name -notlike "PetroPass_Declined*" -or $file.Extension -ine $ext) {
                $nn = "PetroPass_Declined_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd"), $ext
                if (Test-Path -LiteralPath (Join-Path $file.DirectoryName $nn)) { $nn = "PetroPass_Declined_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd_HHmmss"), $ext }
                Write-Log ("{0}: Petro-Canada declined transaction report, renamed {1}" -f $file.Name, $nn)
                $file = Rename-Item -LiteralPath $file.FullName -NewName $nn -PassThru
            }
            if ((Invoke-DataQuery -Conn $Conn -Sql "SELECT CASE WHEN COL_LENGTH('dbo.FuelCardAuthorization', 'AmountAsked') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -ne 1) {
                throw "Script 29_PetroPassDeclined.sql isn't on the server yet; run it, then drop the report again."
            }
            Copy-Item -LiteralPath $file.FullName -Destination $tmp -Force
            $x = $(if ($isPdf) { Read-PetroDeclinedPdf -Path $file.FullName } else { Read-PetroDeclined -Path $tmp })
            $new = 0; $skip = 0
            $tran = $Conn.BeginTransaction()
            foreach ($t in $x.Rows) {
                $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                $cmd.CommandText = @"
INSERT INTO dbo.FuelCardAuthorization (Supplier, RowKey, AuthDateTime, CardNumber, Site, Status, TrxType, ErrorCode, HolderName, Location, City, Province, AmountAsked, SourceFile)
SELECT 'PetroPass', @key, @time, @card, @site, 'Denied', 'Declined', @why, @driver, @loc, @city, @prov, @amt, @file
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelCardAuthorization WHERE Supplier = 'PetroPass' AND RowKey = @key);
"@
                $vals = [ordered]@{ "@key" = $t.Key; "@time" = $t.Time; "@card" = $t.Card; "@site" = $t.Site; "@why" = $t.Reason; "@driver" = $t.Driver; "@loc" = $t.Location
                    "@city" = $t.City; "@prov" = $t.Province; "@amt" = $t.Amount; "@file" = $file.Name }
                foreach ($k in $vals.Keys) { $v = $vals[$k]; if ($null -eq $v -or ($v -is [string] -and $v -eq "")) { $v = [DBNull]::Value }; [void]$cmd.Parameters.AddWithValue($k, $v) }
                if ($cmd.ExecuteNonQuery() -gt 0) { $new++ } else { $skip++ }
            }
            $tran.Commit(); $tran = $null
            $out.New += $new; $out.Skipped += $skip
            if ($x.Rows.Count -eq 0) { $result = "NoData" } elseif ($new -eq 0) { $result = "Duplicate" }
            $fileNote = "PetroPass refusals: {0} rows inserted, {1} duplicate" -f $new, $skip
            $runCounts = @{ Received = $x.Rows.Count; Inserted = $new; Updated = 0; Rejected = 0; Duplicate = $skip; Skipped = 0 }
            Write-Log ("{0}: PetroPass refused swipes {1} to {2}: {3} row(s), {4} new, {5} already loaded." -f $file.Name,
                $(if ($x.From) { $x.From.ToString("yyyy-MM-dd") } else { "-" }), $(if ($x.To) { $x.To.ToString("yyyy-MM-dd") } else { "-" }), $x.Rows.Count, $new, $skip)
            $ok = $true
        }
        catch {
            if ($tran) { try { $tran.Rollback() } catch { } }
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message; $result = "Failed"
        }
        finally { if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }
        $dest = $(if ($ok) { $PetroDeclinedArchive } else { $PetroDeclinedError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $result -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

function Read-PetroAlert {
    # Petro-Canada's Exception Monitoring Report (2027-01-01). Returns @{ Rows; Other (lines not recognised) }. One heading per kind of alert, its cards under it:
    #   EXCEPTION - SUDDENLY PURCHASE USING A CARD NOT USED MORE THAN 6 MONTHS OR MORE
    #   CARD (last 4, without leading zeros) | DATE | TIME | LOCATION | PRODUCT | VOLUME(L) | AMOUNT($)
    param([string[]]$Lines)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture
    $out = @{ Rows = New-Object System.Collections.Generic.List[object]; Other = @() }
    $t = ($Lines -join " ") -replace '\s+', ' '
    if ($t -notmatch 'EXCEPTION MONITORING REPORT') { throw "Not a Petro-Canada Exception Monitoring Report." }
    $accts = @([regex]::Matches($t, '(?i)ACCOUNT\s*#\s*:\s*(\d+)') | ForEach-Object { $_.Groups[1].Value } | Select-Object -Unique)
    if ($accts.Count -ne 1 -or $accts[0] -ne $PetroPassAccount) { throw ("Petro-Canada alert report: account '{0}' isn't Cooney Transport's ({1}); nothing loaded." -f ($accts -join ", "), $PetroPassAccount) }
    $why = $null
    foreach ($raw in $Lines) {
        $line = ([string]$raw).Replace([string][char]12, "").Replace([string][char]0xFEFF, "").Trim()
        if (-not $line -or $line -match '^PETRO-CANADA\b|EXCEPTION MONITORING REPORT|^ACCOUNT\s*#|^CARD\s+DATE\s+TIME') { continue }
        $m = [regex]::Match($line, '^EXCEPTION\s*-\s*(.+)$')
        if ($m.Success) {
            $why = ($m.Groups[1].Value -replace '\s+', ' ').Trim()
            if ($why -match 'NOT USED.*6 MONTHS') { $why = "Used again after 6 months or more without use" }
            else { $why = $why.Substring(0, 1).ToUpperInvariant() + $why.Substring(1).ToLowerInvariant() }
            if ($why.Length -gt 100) { $why = $why.Substring(0, 100) }
            continue
        }
        if ($line -notmatch '^\S+\s+\d{4}-\d{2}-\d{2}\b') { $out.Other += $line; continue }
        $m = [regex]::Match($line, '^(\d{1,4})\s+(\d{4}-\d{2}-\d{2})\s+(\d{1,2}:\d{2})\s+(.+?)\s{2,}(\S.*?)\s{2,}(-?[\d,]*\.?\d+)\s+(-?[\d,]*\.?\d+)$')
        $when = [datetime]::MinValue
        if (-not $why -or -not $m.Success -or -not [datetime]::TryParseExact(($m.Groups[2].Value + " " + $m.Groups[3].Value), "yyyy-MM-dd H:mm", $ci, [System.Globalization.DateTimeStyles]::None, [ref]$when)) {
            throw ("Petro-Canada alert report: this row can't be read, nothing loaded: {0}" -f ($line -replace '^\S*(?=\S{4}\s)', ''))
        }
        $card = $m.Groups[1].Value.PadLeft(4, '0'); $loc = ($m.Groups[4].Value -replace '\s+', ' ').Trim(); $prov = $null
        $p = [regex]::Match($loc, '^(.+?),? ([A-Z]{2})$'); if ($p.Success) { $loc = $p.Groups[1].Value; $prov = $p.Groups[2].Value }
        if ($loc.Length -gt 100) { $loc = $loc.Substring(0, 100) }
        $prod = ($m.Groups[5].Value -replace '\s+', ' ').Trim(); if ($prod.Length -gt 60) { $prod = $prod.Substring(0, 60) }
        $type = $(if ($prod -match '\bDEF\b') { "DEF" } elseif ($prod -match 'DIESEL|DSL|ULS') { "Diesel" } else { "Other" })
        $litres = [decimal]::Parse($m.Groups[6].Value.Replace(",", ""), $ci); $amount = [decimal]::Parse($m.Groups[7].Value.Replace(",", ""), $ci)
        $key = "ALERT|{0}|{1}|{2}|{3}" -f $card, $when.ToString("yyyyMMddHHmm", $ci), $litres.ToString($ci), $why
        if ($key.Length -gt 150) { $key = $key.Substring(0, 150) }
        $out.Rows.Add([PSCustomObject]@{ Key = $key; Time = $when; Card = $card; Reason = $why; Location = $loc; Province = $prov; Product = $prod; ProductType = $type; Litres = $litres; Amount = $amount })
    }
    if (-not $out.Rows.Count -and $t -notmatch '(?i)NO (TRANSACTIONS?|EXCEPTIONS?|DATA|RECORDS?)\b') { throw "Petro-Canada alert report: no alert row found in it." }
    return $out
}

function Import-PetroAlerts {
    # Returns @{ Files; Failed; New; Skipped }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Skipped = 0 }
    if (-not (Test-Path $PetroAlertPath)) { return $out }
    $files = @(Get-ChildItem -Path $PetroAlertPath -File -Filter *.pdf | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($PetroAlertArchive, $PetroAlertError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }

    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false; $result = "Success"; $tran = $null; $lines = $null
        try {
            $lines = @(Get-PdfText -Path $file.FullName)
            $x = Read-PetroAlert -Lines $lines
            foreach ($o in $x.Other) { Write-Log ("{0}: line not used: {1}" -f $file.Name, $o) }
            $new = 0; $skip = 0
            $tran = $Conn.BeginTransaction()
            foreach ($t in $x.Rows) {
                $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                $cmd.CommandText = @"
INSERT INTO dbo.FuelCardAuthorization (Supplier, RowKey, AuthDateTime, CardNumber, Status, TrxType, ErrorCode, Location, Province, ProductType, ProductName, Litres, MerchantAmount, SourceFile)
SELECT 'PetroPass', @key, @time, @card, 'Alert', 'Alert', @why, @loc, @prov, @type, @prod, @litres, @amt, @file
WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelCardAuthorization WHERE Supplier = 'PetroPass' AND RowKey = @key);
"@
                $vals = [ordered]@{ "@key" = $t.Key; "@time" = $t.Time; "@card" = $t.Card; "@why" = $t.Reason; "@loc" = $t.Location; "@prov" = $t.Province
                    "@type" = $t.ProductType; "@prod" = $t.Product; "@litres" = $t.Litres; "@amt" = $t.Amount; "@file" = $file.Name }
                foreach ($k in $vals.Keys) { $v = $vals[$k]; if ($null -eq $v -or ($v -is [string] -and $v -eq "")) { $v = [DBNull]::Value }; [void]$cmd.Parameters.AddWithValue($k, $v) }
                if ($cmd.ExecuteNonQuery() -gt 0) { $new++ } else { $skip++ }
            }
            $tran.Commit(); $tran = $null
            $out.New += $new; $out.Skipped += $skip
            if ($x.Rows.Count -eq 0) { $result = "NoData" } elseif ($new -eq 0) { $result = "Duplicate" }
            $fileNote = "Petro-Canada card alerts: {0} rows inserted, {1} duplicate" -f $new, $skip
            $runCounts = @{ Received = $x.Rows.Count; Inserted = $new; Updated = 0; Rejected = 0; Duplicate = $skip; Skipped = 0 }
            Write-Log ("{0}: Petro-Canada card alerts: {1} row(s), {2} new, {3} already loaded." -f $file.Name, $x.Rows.Count, $new, $skip)
            $ok = $true
        }
        catch {
            if ($tran) { try { $tran.Rollback() } catch { } }
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message; $result = "Failed"
            if ($lines) { try { $lines | Set-Content -Path (Join-Path $PetroAlertError ([IO.Path]::GetFileNameWithoutExtension($file.Name) + "_text.txt")) -Encoding UTF8 } catch { } }
        }
        $dest = $(if ($ok) { $PetroAlertArchive } else { $PetroAlertError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $result -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

function Invoke-PetroAlertGps {
    param($Conn)
    if ((Invoke-DataQuery -Conn $Conn -Sql "SELECT CASE WHEN OBJECT_ID('dbo.usp_FuelCardAlertGpsCheck', 'P') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -ne 1) { return }
    foreach ($r in @((Invoke-DataQuery -Conn $Conn -Sql "EXEC dbo.usp_FuelCardAlertGpsCheck").Rows)) {
        Write-Log ("Petro-Canada card alert, card {0}, {1}: {2}." -f $r.CardLast4, ([datetime]$r.AlertAt).ToString("yyyy-MM-dd HH:mm"), $r.GpsText)
    }
}

function Read-CardList {
    param([string]$Path)
    $rows = New-Object System.Collections.Generic.List[object]
    $pkg = Open-ExcelPackage -Path $Path
    try {
        $ws = $pkg.Workbook.Worksheets[1]
        if (-not $ws.Dimension) { return $rows }
        $col = @{}
        for ($c = 1; $c -le $ws.Dimension.End.Column; $c++) { $h = ([string]$ws.Cells[1, $c].Value).Trim(); if ($h) { $col[$h.ToUpperInvariant()] = $c } }
        foreach ($need in @("NUMBER", "VEHICLE_NUMBER", "CARD_STATUS")) {
            if (-not $col.ContainsKey($need)) { throw "Not a card list: no '$need' column in row 1 (expected Number, Company, Driver_ID, Vehicle_Number, Card_Status)." }
        }
        $g = { param($r, $name) if ($col.ContainsKey($name)) { $v = $ws.Cells[$r, $col[$name]].Value; if ($null -ne $v) { ([string]$v).Trim() } } }
        for ($r = 2; $r -le $ws.Dimension.End.Row; $r++) {
            $num = & $g $r "NUMBER"
            if (-not $num) { continue }
            if ($ws.Cells[$r, $col["NUMBER"]].Value -is [double]) {
                throw ("Row {0}: the card number is stored as a number in Excel, so its last digits may be lost. Download the list again (it should be text)." -f $r)
            }
            $st = & $g $r "CARD_STATUS"
            $status = $(switch -regex ($st) { '^(?i)active$' { "Active" } '^(?i)(in-?active|inactive)$' { "Inactive" } default { $st } })
            $veh = & $g $r "VEHICLE_NUMBER"
            $rows.Add([PSCustomObject]@{ Card = $num; Vehicle = $(if ($veh) { $veh.ToUpperInvariant() } else { $null })
                Driver = (& $g $r "DRIVER_ID"); Company = (& $g $r "COMPANY"); Status = $status; Row = $r })
        }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
    return $rows
}

function Import-CardLists {
    # Returns @{ Files; Failed; New; Changed }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; New = 0; Changed = 0 }
    if (-not (Test-Path $CardPath)) { return $out }
    $files = @(Get-ChildItem -Path $CardPath -File | Where-Object { $_.Extension -in @(".xlsx", ".xls") -and $_.Name -notlike '~$*' } | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($CardArchive, $CardError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    Import-Module ImportExcel -ErrorAction Stop

    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false; $result = "Success"; $pl = $null; $gone = 0
        $tmp = Join-Path $env:TEMP ("cards_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
        try {
            if ($file.Extension -ieq ".xls") { $tmp = Convert-XlsToXlsx -Path $file.FullName }      # Ultramar's list (2026-12-23)
            else { Copy-Item -LiteralPath $file.FullName -Destination $tmp -Force }
            $ul = Read-UltramarCardList -Path $tmp
            if ($ul) {
                $rows = $ul.Rows
                # Ultramar's file name says nothing (a long code): give it one its feed schedule knows
                if ($file.Name -notlike "Ultramar_Cards*") {
                    $nn = "Ultramar_Cards_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd"), $file.Extension.ToLower()
                    if (Test-Path -LiteralPath (Join-Path $file.DirectoryName $nn)) { $nn = "Ultramar_Cards_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd_HHmmss"), $file.Extension.ToLower() }
                    Write-Log ("{0}: Ultramar card list, renamed {1}" -f $file.Name, $nn)
                    $file = Rename-Item -LiteralPath $file.FullName -NewName $nn -PassThru
                }
                if ((Invoke-DataQuery -Conn $Conn -Sql "SELECT CASE WHEN COL_LENGTH('dbo.FuelCard', 'HolderName') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -ne 1) {
                    throw "Script 14b_FuelCard_Ultramar.sql isn't on the server yet; run it, then drop the list again."
                }
                # the list has only the last 4 digits: the full numbers bought with must start with the prefix this import adds
                $odd = (Invoke-DataQuery -Conn $Conn -Sql ("SELECT COUNT(DISTINCT CardNumber) AS N FROM dbo.FuelTransaction WHERE Source = 'Ultramar' AND CardNumber IS NOT NULL AND (LEN(CardNumber) <> 16 OR LEFT(CardNumber, 12) <> '{0}');" -f $UltramarCardPrefix)).Rows[0].N
                if ([int]$odd -gt 0) { throw ("{0} card(s) on the Ultramar invoices don't start with {1}, so the 4 digits on the list can't be turned into full card numbers safely; nothing loaded." -f $odd, $UltramarCardPrefix) }
                # and our card register (the workbook's PIPELINE tab) has full numbers: each card's must be the same number.
                # Padded to 16, as Excel can drop the zeros in front.
                $regFull = @{}; $regLast = @{}
                if ((Invoke-DataQuery -Conn $Conn -Sql "SELECT CASE WHEN OBJECT_ID('dbo.FuelCardRegister', 'U') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -eq 1) {
                    foreach ($rg in (Invoke-DataQuery -Conn $Conn -Sql "SELECT CardNumber FROM dbo.FuelCardRegister WHERE Supplier = 'Ultramar';").Rows) {
                        $n16 = ([string]$rg.CardNumber).Trim().PadLeft(16, '0'); $regFull[$n16] = 1; $regLast[$n16.Substring($n16.Length - 4)] = 1
                    }
                }
                $inReg = 0; $notInReg = 0
            }
            elseif ($pl = Read-PetroDriverList -Path $tmp) {
                $rows = $pl.Rows
                if ($file.Name -notlike "PetroPass_Drivers*") {     # "export.xlsx" says nothing: a name its feed schedule knows
                    $nn = "PetroPass_Drivers_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd"), $file.Extension.ToLower()
                    if (Test-Path -LiteralPath (Join-Path $file.DirectoryName $nn)) { $nn = "PetroPass_Drivers_{0}{1}" -f $file.LastWriteTime.ToString("yyyy-MM-dd_HHmmss"), $file.Extension.ToLower() }
                    Write-Log ("{0}: Petro-Canada driver list, renamed {1}" -f $file.Name, $nn)
                    $file = Rename-Item -LiteralPath $file.FullName -NewName $nn -PassThru
                }
                if ($rows.Count -eq 0) { throw "Petro-Canada driver list: no cards on it; nothing loaded." }
            }
            else { $rows = Read-CardList -Path $tmp }
            $new = 0; $chg = 0; $same = 0; $older = 0; $bad = 0
            foreach ($c in $rows) {
                $sup = $(if ($ul) { "Ultramar" } elseif ($pl) { "PetroPass" } else { $null })
                if (-not $sup) { foreach ($k in $CardListSupplierMap.Keys) { if ($c.Card.StartsWith($k)) { $sup = $CardListSupplierMap[$k]; break } } }
                if (-not $sup) {
                    $bad++
                    Add-RowException -SourceRow $c.Row -RecordKey $c.Card -FieldName "Number" -OriginalValue $c.Card -ErrorCode "UNKNOWN_SUPPLIER" `
                        -ErrorText "The card number's prefix isn't in `$CardListSupplierMap, so the supplier isn't known. Send the list to the Data chat."
                    continue
                }
                if ($ul) {
                    $last4 = $c.Card.Substring(12)
                    if ($regFull.ContainsKey($c.Card)) { $inReg++ }
                    elseif ($regLast.ContainsKey($last4)) {
                        $bad++
                        Add-RowException -SourceRow $c.Row -RecordKey $last4 -FieldName "No" -OriginalValue $last4 -ErrorCode "REGISTER_DIFFERS" `
                            -ErrorText "Our card register has a card ending in these 4 digits with a different full number, so this card wasn't loaded. Check the number on the workbook's PIPELINE tab."
                        continue
                    }
                    else { $notInReg++ }
                }
                $cmd = $Conn.CreateCommand()
                $cmd.CommandText = "EXEC dbo.usp_FuelCardUpsert @Supplier = @s, @CardNumber = @n, @VehicleNumber = @v, @DriverID = @d, @Company = @c, @Status = @st, @ListedAt = @at, @SourceFile = @f;"
                $vals = [ordered]@{ "@s" = $sup; "@n" = $c.Card; "@v" = $c.Vehicle; "@d" = $c.Driver; "@c" = $c.Company; "@st" = $c.Status
                    "@at" = $file.LastWriteTime; "@f" = $file.Name }
                if ($ul -or $pl) { $cmd.CommandText = $cmd.CommandText.TrimEnd(";") + ", @HolderName = @h, @Notes = @no;"; $vals["@h"] = $c.Holder; $vals["@no"] = $c.Notes }
                foreach ($k in $vals.Keys) { $v = $vals[$k]; if ($null -eq $v -or $v -eq "") { $v = [DBNull]::Value }; [void]$cmd.Parameters.AddWithValue($k, $v) }
                switch ([string]$cmd.ExecuteScalar()) { "New" { $new++ } "Changed" { $chg++ } "Older" { $older++ } default { $same++ } }
            }
            if ($pl -and -not $older) {
                # a card no longer on the list: "Not listed". Many at once means the download was filtered, so they are left alone.
                $on = @{}; foreach ($c in $rows) { $on[$c.Card] = 1 }
                $was = @((Invoke-DataQuery -Conn $Conn -Sql "SELECT CardNumber, HolderName, Notes FROM dbo.FuelCard WHERE Supplier = 'PetroPass' AND Status <> 'Not listed';").Rows)
                $off = @($was | Where-Object { -not $on.ContainsKey(([string]$_.CardNumber).Trim()) })
                if ($off.Count -gt 5 -and $off.Count -gt 0.2 * $was.Count) {
                    Write-Warning ("{0}: {1} of our {2} Petro-Canada cards aren't on this list. Was it filtered when it was downloaded? They were left as they were." -f $file.Name, $off.Count, $was.Count)
                }
                else {
                    foreach ($o in $off) {
                        $cmd = $Conn.CreateCommand()
                        $cmd.CommandText = "EXEC dbo.usp_FuelCardUpsert @Supplier = 'PetroPass', @CardNumber = @n, @VehicleNumber = NULL, @DriverID = NULL, @Company = NULL, @Status = 'Not listed', @ListedAt = @at, @SourceFile = @f, @HolderName = @h, @Notes = @no;"
                        [void]$cmd.Parameters.AddWithValue("@n", $o.CardNumber); [void]$cmd.Parameters.AddWithValue("@at", $file.LastWriteTime); [void]$cmd.Parameters.AddWithValue("@f", $file.Name)
                        [void]$cmd.Parameters.AddWithValue("@h", $o.HolderName); [void]$cmd.Parameters.AddWithValue("@no", $o.Notes)
                        [void]$cmd.ExecuteScalar(); $gone++
                        Write-Log ("{0}: card {1} ({2}) is no longer on Petro-Canada's list." -f $file.Name, $o.CardNumber, $o.HolderName)
                    }
                    $chg += $gone
                }
            }
            if ($ul) { Write-Log ("{0}: {1} card(s) matched to our card register, {2} not in it, {3} with a different number there." -f $file.Name, $inReg, $notInReg, $bad) }
            if ($bad -and $ul) { Write-Warning ("{0}: {1} card(s) end in the same 4 digits as a card in our register but the full number differs, not loaded." -f $file.Name, $bad) }
            elseif ($bad) { Write-Warning ("{0}: {1} card(s) with a number prefix not in `$CardListSupplierMap, not loaded." -f $file.Name, $bad) }
            if ($older) { Write-Log ("{0}: older than the list already loaded; {1} card(s) left as they were." -f $file.Name, $older) }
            if ($rows.Count -eq 0) { $result = "NoData" }
            $out.New += $new; $out.Changed += $chg
            $fileNote = "card list: {0} new, {1} changed, {2} unchanged" -f $new, $chg, ($same + $older)
            # FeedRun: a new card Inserted, a changed one Updated, unchanged Duplicate, an older list Skipped
            $runCounts = @{ Received = ($rows.Count + $gone); Inserted = $new; Updated = $chg; Rejected = $bad; Duplicate = $same; Skipped = $older }
            Write-Log ("{0}: card list, {1} card(s): {2} new, {3} changed (truck / status / driver, see FuelCardHistory), {4} unchanged." -f $file.Name, $rows.Count, $new, $chg, ($same + $older))
            $ok = $true
        }
        catch {
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message; $result = "Failed"
        }
        finally { if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }
        $dest = $(if ($ok) { $CardArchive } else { $CardError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $result -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

# ----------------------------------------------------------------------------
# Card register (2026-12-12): the office's card workbook ("2025 CTL Credit Cards.xlsx"), one tab per supplier
#   PETRO / PIPELINE (Ultramar) / SHELL / STINSON / ESSO, headings in row 1:
#   NAME | DRIVER TYPE | [TRUCK] | CREDIT CARD NUMBER (the prefix) | LAST 4/5/6 | ... | ISSUED | STATUS | NOTES
# -> dbo.FuelCardRegister (script 20). Card number = the prefix + the last digits, digits only. Each load updates the
# 'Workbook' rows of the suppliers on the file (same row, same ID), adds new cards and removes cards no longer on it; a
# card the Intranet has taken over (Source 'Intranet') is left alone.
# PINs (2026-12-12): "NEW PIN" = the current PIN, "OLD PIN" / "PIN" = the old one. They go ONLY through
# dbo.usp_FuelCardPinSet (script 21), which stores them encrypted; a PIN is never written to a log, a file or a message.
# ----------------------------------------------------------------------------
$RegisterSheetMap = [ordered]@{ "PETRO" = "PetroPass"; "PETROPASS" = "PetroPass"; "PIPELINE" = "Ultramar"; "ULTRAMAR" = "Ultramar"
                                "SHELL" = "Shell"; "STINSON" = "Stinson"; "ESSO" = "Esso" }

function Read-CardRegister {
    # Returns @{ Rows; Duplicates; Suppliers }
    param([string]$Path)
    $ci = [System.Globalization.CultureInfo]::InvariantCulture
    $rows = New-Object System.Collections.Generic.List[object]; $seen = @{}; $dups = 0; $sups = @{}
    $pkg = Open-ExcelPackage -Path $Path
    try {
        foreach ($ws in $pkg.Workbook.Worksheets) {
            if (-not $ws.Dimension) { continue }
            $key = $ws.Name.Trim().ToUpper()
            if (-not $RegisterSheetMap.Contains($key)) { Write-Log ("  Tab '{0}': not a supplier tab this import knows, skipped." -f $ws.Name); continue }
            $sup = $RegisterSheetMap[$key]
            $hdr = $null; $col = @{}
            for ($r = 1; $r -le 5 -and -not $hdr; $r++) {
                $c2 = @{}
                for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 30); $c++) {
                    $h = ([string]$ws.Cells[$r, $c].Value).Trim().ToUpper()
                    if (-not $h) { continue }
                    if ($h -match 'PIN') { $h = $(if ($h -match 'NEW') { "PIN_NEW" } else { "PIN_OLD" }) }
                    if ($h -like "LAST*") { $h = "LAST" }
                    if (-not $c2.ContainsKey($h)) { $c2[$h] = $c }
                }
                if ($c2.ContainsKey("CREDIT CARD NUMBER") -and $c2.ContainsKey("LAST") -and $c2.ContainsKey("STATUS")) { $hdr = $r; $col = $c2 }
            }
            if (-not $hdr) { Write-Warning ("Card register tab '{0}': no NAME / CREDIT CARD NUMBER / LAST / STATUS headings, skipped." -f $ws.Name); continue }
            $sups[$sup] = 1
            $t = { param($r, $name) if ($col.ContainsKey($name)) { $ws.Cells[$r, $col[$name]].Text.Trim() } else { "" } }
            for ($r = $hdr + 1; $r -le $ws.Dimension.End.Row; $r++) {
                $last = ((& $t $r "LAST") -replace '\D', '')
                if (-not $last) { continue }
                $card = ((& $t $r "CREDIT CARD NUMBER") -replace '\D', '') + $last
                $k = "{0}|{1}" -f $sup, $card
                if ($seen.ContainsKey($k)) { $dups++; Write-Warning ("Card register tab '{0}' row {1}: card ...{2} is listed twice; the first row is kept." -f $ws.Name, $r, $last); continue }
                $seen[$k] = 1
                $notes = & $t $r "NOTES"
                # ISSUED: a date, or text such as "On Hold" (kept in the notes)
                $issued = $null
                if ($col.ContainsKey("ISSUED")) {
                    $iv = $ws.Cells[$r, $col["ISSUED"]].Value
                    if ($iv -is [datetime]) { $issued = $iv.Date }
                    elseif ($iv -is [double]) { $issued = [datetime]::FromOADate($iv).Date }
                    elseif ($iv) {
                        $d = [datetime]::MinValue
                        foreach ($f in @("d-MMM-yyyy", "dd-MMM-yyyy", "d-MMM-yy", "dd-MMM-yy", "yyyy-MM-dd", "M/d/yyyy")) {
                            if ([datetime]::TryParseExact(([string]$iv).Trim(), $f, $ci, [System.Globalization.DateTimeStyles]::None, [ref]$d)) { $issued = $d.Date; break }
                        }
                        if (-not $issued) { $notes = (@($notes, ("Issued: " + ([string]$iv).Trim())) | Where-Object { $_ }) -join "; " }
                    }
                }
                $st = & $t $r "STATUS"
                $status = $(switch -regex ($st) { '^(?i)active$' { "Active" } '^(?i)(in-?active)$' { "Inactive" } default { $(if ($st) { $st } else { $null }) } })
                $name = & $t $r "NAME"; $type = & $t $r "DRIVER TYPE"; $truck = ((& $t $r "TRUCK") -replace '\.0+$', '')
                $pinNew = ((& $t $r "PIN_NEW") -replace '\s', ''); $pinOld = ((& $t $r "PIN_OLD") -replace '\s', '')     # as shown (keeps leading zeros)
                $rows.Add([PSCustomObject]@{ Supplier = $sup; Card = $card; Last = $last; Holder = $(if ($name) { $name } else { $null })
                    Pin = $(if ($pinNew) { $pinNew } else { $null }); OldPin = $(if ($pinOld) { $pinOld } else { $null })
                    DriverType = $(if ($type) { $type } else { $null }); Truck = $(if ($truck) { $truck } else { $null }); Issued = $issued
                    Status = $status; Notes = $(if ($notes) { $notes } else { $null }); Sheet = $ws.Name; Row = $r })
            }
        }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
    return @{ Rows = $rows; Duplicates = $dups; Suppliers = @($sups.Keys) }
}

function Import-CardRegister {
    # Returns @{ Files; Failed; Rows }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; Rows = 0 }
    if (-not (Test-Path $RegisterPath)) { return $out }
    $files = @(Get-ChildItem -Path $RegisterPath -File -Filter *.xlsx | Where-Object { $_.Name -notlike '~$*' } | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($RegisterArchive, $RegisterError)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    Import-Module ImportExcel -ErrorAction Stop
    foreach ($file in $files) {
        $out.Files++
        $fileNote = $null; $runCounts = $null; $fileStart = Get-Date; $ok = $false; $tran = $null
        $tmp = Join-Path $env:TEMP ("register_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
        try {
            Copy-Item -Path $file.FullName -Destination $tmp -Force
            $x = Read-CardRegister -Path $tmp
            if ($x.Rows.Count -eq 0) { throw "No cards found (tabs PETRO / PIPELINE / SHELL / STINSON / ESSO with CREDIT CARD NUMBER, LAST and STATUS headings); nothing changed." }
            $pinProc = ((Invoke-DataQuery -Conn $Conn -Sql "SELECT CASE WHEN OBJECT_ID('dbo.usp_FuelCardPinSet', 'P') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -eq 1)
            if (-not $pinProc) { Write-Warning ("{0}: script 21 (fuel card PINs) isn't on the server yet, so the PINs weren't stored." -f $file.Name) }
            $stamp = (Get-Date).Date.AddSeconds([Math]::Floor(((Get-Date) - (Get-Date).Date).TotalSeconds))
            $tran = $Conn.BeginTransaction()
            $new = 0; $upd = 0; $kept = 0; $pinChanged = 0
            foreach ($c in $x.Rows) {
                $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                $cmd.CommandText = @"
IF EXISTS (SELECT 1 FROM dbo.FuelCardRegister WHERE Supplier = @sup AND CardNumber = @card AND Source = 'Intranet')
    SELECT 0;
ELSE IF EXISTS (SELECT 1 FROM dbo.FuelCardRegister WHERE Supplier = @sup AND CardNumber = @card)
BEGIN
    UPDATE dbo.FuelCardRegister
    SET CardLast = @last, HolderName = @holder, DriverType = @type, VehicleNumber = @truck, Issued = @issued, Status = @status, Notes = @notes,
        SheetName = @sheet, SheetRow = @row, SourceFile = @file, UpdatedBy = 'Import-FuelYard', UpdatedAt = @stamp
    WHERE Supplier = @sup AND CardNumber = @card;
    SELECT 2;
END
ELSE
BEGIN
    INSERT INTO dbo.FuelCardRegister (Supplier, CardNumber, CardLast, HolderName, DriverType, VehicleNumber, Issued, Status, Notes, Source, SheetName, SheetRow, SourceFile, UpdatedBy, UpdatedAt)
    VALUES (@sup, @card, @last, @holder, @type, @truck, @issued, @status, @notes, 'Workbook', @sheet, @row, @file, 'Import-FuelYard', @stamp);
    SELECT 1;
END
"@
                $vals = [ordered]@{ "@sup" = $c.Supplier; "@card" = $c.Card; "@last" = $c.Last; "@holder" = $c.Holder; "@type" = $c.DriverType
                    "@truck" = $c.Truck; "@issued" = $c.Issued; "@status" = $c.Status; "@notes" = $c.Notes; "@sheet" = $c.Sheet; "@row" = $c.Row; "@file" = $file.Name; "@stamp" = $stamp }
                foreach ($k in $vals.Keys) { $v = $vals[$k]; if ($null -eq $v -or $v -eq "") { $v = [DBNull]::Value }; [void]$cmd.Parameters.AddWithValue($k, $v) }
                switch ([int]$cmd.ExecuteScalar()) { 1 { $new++ } 2 { $upd++ } default { $kept++ } }
                if ($pinProc -and ($c.Pin -or $c.OldPin)) {
                    $pc = $Conn.CreateCommand(); $pc.Transaction = $tran
                    $pc.CommandText = "EXEC dbo.usp_FuelCardPinSet @Supplier = @s, @CardNumber = @n, @Pin = @p, @OldPin = @o, @By = 'Import-FuelYard', @Source = 'Workbook';"
                    foreach ($kv in @(@("@s", $c.Supplier), @("@n", $c.Card), @("@p", $c.Pin), @("@o", $c.OldPin))) {
                        $v = $kv[1]; if ($null -eq $v -or $v -eq "") { $v = [DBNull]::Value }; [void]$pc.Parameters.AddWithValue($kv[0], $v)
                    }
                    if ([string]$pc.ExecuteScalar() -eq "Changed") { $pinChanged++ }
                }
            }
            # cards no longer on the workbook (for the suppliers it has): removed (their PINs go with them)
            $removed = 0
            foreach ($sup in $x.Suppliers) {
                $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                $cmd.CommandText = "DELETE FROM dbo.FuelCardRegister WHERE Source = 'Workbook' AND Supplier = @s AND UpdatedAt <> @stamp;"
                [void]$cmd.Parameters.AddWithValue("@s", $sup); [void]$cmd.Parameters.AddWithValue("@stamp", $stamp); $removed += $cmd.ExecuteNonQuery()
            }
            $tran.Commit(); $tran = $null
            $bySup = @($x.Rows | Group-Object Supplier | ForEach-Object { "{0} {1}" -f $_.Name, $_.Count }) -join ", "
            Write-Log ("{0}: card register, {1} card(s) ({2}): {3} new, {4} updated, {5} removed (no longer on the workbook), {6} kept as the Intranet has them; PINs changed on {7} card(s)." -f $file.Name, $x.Rows.Count, $bySup, $new, $upd, $removed, $kept, $pinChanged)
            $out.Rows += ($new + $upd)
            $fileNote = "card register: {0} new, {1} updated, {2} removed, {3} kept from the Intranet" -f $new, $upd, $removed, $kept
            $runCounts = @{ Received = ($x.Rows.Count + $x.Duplicates); Inserted = $new; Updated = $upd; Rejected = 0; Duplicate = $x.Duplicates; Skipped = $kept }
            $ok = $true
        }
        catch {
            if ($tran) { try { $tran.Rollback() } catch { } }
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1}" -f $file.Name, $_.Exception.Message) -Level ERROR
            $fileNote = $_.Exception.Message
        }
        finally { if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }
        $dest = $(if ($ok) { $RegisterArchive } else { $RegisterError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $(if ($ok) { "Success" } else { "Failed" }) -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

# ----------------------------------------------------------------------------
# Supplier monthly statements (PDF): card purchases + bulk deliveries
# ----------------------------------------------------------------------------
# first text of the statement (upper case, contains) -> supplier settings
$StatementSupplierMap = [ordered]@{
    "STINSON" = @{ Supplier = "Stinson"; SupplierName = "W.O. Stinson & Son Ltd."; BulkSite = "BELLEVILLE" }
}

function ConvertTo-StmtDecimal {
    param([string]$Text)
    if ([string]::IsNullOrWhiteSpace($Text)) { return $null }
    $t = $Text.Replace(",", "")
    if ($t.StartsWith(".")) { $t = "0" + $t }
    return [decimal]::Parse($t, [System.Globalization.CultureInfo]::InvariantCulture)
}

function ConvertTo-StmtDate {
    param([string]$Text, [string[]]$Formats)
    $t = ($Text -replace '\s+', ' ').Trim()
    $dt = [datetime]::MinValue
    foreach ($f in $Formats) {
        if ([datetime]::TryParseExact($t, $f, [System.Globalization.CultureInfo]::InvariantCulture, [System.Globalization.DateTimeStyles]::None, [ref]$dt)) { return $dt.Date }
    }
    throw "Date not recognised: '$t'"
}

function Read-StinsonStatement {
    param([string[]]$Lines)
    $text = $Lines -join "`n"
    $st = @{ Account = $null; Cards = New-Object System.Collections.Generic.List[object]; Bulk = New-Object System.Collections.Generic.List[object]
             CardSubtotal = [decimal]0; NoCardRows = 0 }
    $m = [regex]::Match($text, '(\d{4,})\s+(?:Page\s+\d+\s+)?\$[\d,]+\.\d{2}')     # "56624   $669,751.83" 
    if ($m.Success) { $st.Account = $m.Groups[1].Value }

    $num = '-?[\d,]*\.\d+'
    $rxProd = "^(\d{2}[A-Z][a-z]{2}\d{2})\s+([A-Z]{2})\s+([A-Z]{1,3}\d{6,})\s?([A-Za-z][A-Za-z .'-]*?)?\s{2,}(\S.*?)\s{2,}($num)\s+($num)\s+($num)\s+($num)(?:\s+($num))?\s*$"
    $rxCarbon = "^\s+Carbon Tax.*?($num)\s*$"
    $rxCard = "^\s+CARD\s+(\d+)\s+UNIT\s*-\s*(\S+).*?($num)\s*$"
    $pending = New-Object System.Collections.Generic.List[object]
    $last = $null
    foreach ($ln in $Lines) {
        $m = [regex]::Match($ln, $rxProd)
        if ($m.Success) {
            $last = [PSCustomObject]@{ Date = ConvertTo-StmtDate $m.Groups[1].Value @("ddMMMyy"); Type = $m.Groups[2].Value
                Invoice = $m.Groups[3].Value; Location = $m.Groups[4].Value.Trim(); Description = $m.Groups[5].Value.Trim()
                Quantity = ConvertTo-StmtDecimal $m.Groups[6].Value; Price = ConvertTo-StmtDecimal $m.Groups[7].Value
                Net = ConvertTo-StmtDecimal $m.Groups[8].Value; HST = ConvertTo-StmtDecimal $m.Groups[9].Value
                Amount = $(if ($m.Groups[10].Success -and $m.Groups[10].Value) { ConvertTo-StmtDecimal $m.Groups[10].Value } else { $null })
                Card = $null; Unit = $null }
            $pending.Add($last)
            continue
        }
        $m = [regex]::Match($ln, $rxCarbon)
        if ($m.Success -and $last -and $null -eq $last.Amount) { $last.Amount = ConvertTo-StmtDecimal $m.Groups[1].Value; continue }
        $m = [regex]::Match($ln, $rxCard)
        if ($m.Success) {
            foreach ($r in $pending) { $r.Card = $m.Groups[1].Value; $r.Unit = $m.Groups[2].Value; $st.Cards.Add($r) }
            $st.CardSubtotal += (ConvertTo-StmtDecimal $m.Groups[3].Value)
            $pending.Clear()
        }
    }
    $st.NoCardRows = $pending.Count            # rows after the last CARD line: the bulk deliveries (read from the detail blocks)

    foreach ($b in [regex]::Matches($text, '(?s)Invoice #\s*(\S+)\s+Date:\s*(\d{1,2} \w{3} \d{2})(.*?)(?=Invoice #|\z)')) {
        $lines = @(($b.Groups[3].Value -split "`n") | Where-Object { $_ -match '^\s*\d{2}\s+\S' })
        foreach ($l in $lines) {
            $lm = [regex]::Match($l, "^\s*\d{2}\s+(.+?)\s{2,}($num)\s+($num)\s+($num)\s+($num)\s+($num)\s*$")
            if (-not $lm.Success) { continue }
            $qty = ConvertTo-StmtDecimal $lm.Groups[2].Value
            if ($qty -le 0) { continue }
            $st.Bulk.Add([PSCustomObject]@{ Invoice = $b.Groups[1].Value; Date = ConvertTo-StmtDate $b.Groups[2].Value @("dd MMM yy", "d MMM yy")
                Description = $lm.Groups[1].Value.Trim(); Quantity = $qty; Price = ConvertTo-StmtDecimal $lm.Groups[3].Value
                Extension = ConvertTo-StmtDecimal $lm.Groups[4].Value; HST = ConvertTo-StmtDecimal $lm.Groups[5].Value
                Amount = ConvertTo-StmtDecimal $lm.Groups[6].Value })
            break                                  # first product line of the invoice (the carbon tax line is 0)
        }
    }
    # 2026-12-10: a bulk delivery listed only as a statement line (no "Invoice #" detail block, e.g. V6067418 on the
    # Nov 2026 statement): taken from the line. Its HST column loses the leading digit (2589.69 for 12,589.69), so HST =
    # the line's amount (on the carbon tax line under it) - net.
    $have = @{}; foreach ($b in $st.Bulk) { $have[$b.Invoice] = 1 }
    foreach ($r in $pending) {
        if ($r.Invoice -notmatch '^V\d' -or $have.ContainsKey($r.Invoice) -or -not $r.Quantity -or $r.Quantity -le 0) { continue }
        $hst = $(if ($null -ne $r.Amount -and $null -ne $r.Net) { $r.Amount - $r.Net } else { $r.HST })
        $st.Bulk.Add([PSCustomObject]@{ Invoice = $r.Invoice; Date = $r.Date; Description = $r.Description; Quantity = $r.Quantity
            Price = $r.Price; Extension = $r.Net; HST = $hst; Amount = $(if ($null -ne $r.Amount) { $r.Amount } else { $r.Net + $hst }) })
        $have[$r.Invoice] = 1
    }
    return $st
}

# ----------------------------------------------------------------------------
# Stinson monthly card file (2026-12-10): "COONEY - NOV 2026.xls", one row per cardlock purchase:
#   Date (02 Nov 26) | Product (4 = diesel, 55129 = DEF) | Quantity | Odometer / City (the two headings are the wrong
#   way round in the file: the text column is the city, the number the odometer) | Invoice (CN... / CK...) |
#   Stinson Card (full number) | Month | Card Description (UNIT - 1) | Time (12:19:00PM) | HST | Carbon Tax | INV AMT
#   and a totals row (no date).
# Each purchase -> dbo.FuelTransaction, Source 'Stinson', key = the invoice # (as the statement and invoice PDFs):
#   already loaded -> the time, odometer, full card, unit and city are filled in where blank, and litres / amount are
#   checked against it (a difference is a WARNING and a rejected-row note; the loaded row is kept);
#   not loaded -> inserted.
# Then the check the other way: Stinson card purchases loaded for the file's dates that the file doesn't have.
# Old .xls files are converted with Excel on this PC (EPPlus reads only .xlsx); without Excel, save it as .xlsx.
# ----------------------------------------------------------------------------
$StinsonProductMap = @{ "4" = @("Diesel", "ULS #2 Clear Diesel"); "55129" = @("DEF", "DEF") }

function Convert-XlsToXlsx {
    # 2026-12-10: an old-format .xls is copied to a temporary .xlsx so the readers can open it.
    # Excel is used when it is installed; otherwise the Access Database Engine (already needed for the pump database)
    # reads every sheet cell by cell and EPPlus writes the .xlsx. No Excel needed.
    param([string]$Path)
    $tmp = Join-Path $env:TEMP ("xls_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
    $xl = $null
    try { $xl = New-Object -ComObject Excel.Application } catch { $xl = $null }
    if ($xl) {
        $wb = $null
        try {
            $xl.Visible = $false; $xl.DisplayAlerts = $false
            $wb = $xl.Workbooks.Open($Path, 0, $true)
            $wb.SaveAs($tmp, 51)
            return $tmp
        }
        finally {
            if ($wb) { try { $wb.Close($false) } catch { }; [void][Runtime.InteropServices.Marshal]::ReleaseComObject($wb) }
            try { $xl.Quit() } catch { }; [void][Runtime.InteropServices.Marshal]::ReleaseComObject($xl)
            [GC]::Collect(); [GC]::WaitForPendingFinalizers()
        }
    }

    # --- no Excel: read with the Access Database Engine
    $inv = [System.Globalization.CultureInfo]::InvariantCulture
    $conn = $null; $errs = @()
    foreach ($prov in @("Microsoft.ACE.OLEDB.16.0", "Microsoft.ACE.OLEDB.12.0")) {
        try {
            $conn = New-Object System.Data.OleDb.OleDbConnection("Provider=$prov;Data Source=$Path;Extended Properties=`"Excel 8.0;HDR=NO;IMEX=1`";")
            $conn.Open(); break
        }
        catch { $errs += "$prov`: $($_.Exception.Message)"; $conn = $null }
    }
    if (-not $conn) { throw ("this is an old-format .xls and neither Excel nor the Access Database Engine could open it. Open it in Excel, Save As .xlsx, and drop the .xlsx. (" + ($errs -join " | ") + ")") }
    $pkg = $null
    try {
        $schema = $conn.GetOleDbSchemaTable([System.Data.OleDb.OleDbSchemaGuid]::Tables, $null)
        $sheets = @($schema.Rows | ForEach-Object { [string]$_["TABLE_NAME"] } | Where-Object { $_ -match "\$'?$" -and $_ -notmatch '_xlnm' })
        if (-not $sheets.Count) { throw "no sheets found in the .xls." }
        $pkg = New-Object OfficeOpenXml.ExcelPackage
        foreach ($sh in $sheets) {
            $name = $sh.Trim("'").TrimEnd('$')
            $cmd = $conn.CreateCommand()
            $cmd.CommandText = "SELECT * FROM [" + $sh.Trim("'") + "A1:IV65536]"      # anchored at A1 so columns keep their places
            $dt = New-Object System.Data.DataTable
            try { [void](New-Object System.Data.OleDb.OleDbDataAdapter($cmd)).Fill($dt) } catch { continue }
            $ws = $pkg.Workbook.Worksheets.Add($name)
            $nr = $dt.Rows.Count; $nc = $dt.Columns.Count
            for ($r = 0; $r -lt $nr; $r++) {
                $vals = $dt.Rows[$r].ItemArray       # in one go: Ultramar's price report has 14,000 rows (2026-12-23)
                for ($c = 0; $c -lt $nc; $c++) {
                    $v = $vals[$c]
                    if ($v -is [DBNull] -or $null -eq $v) { continue }
                    $cell = $ws.Cells[($r + 1), ($c + 1)]
                    if ($v -is [datetime]) { $cell.Value = $v; $cell.Style.Numberformat.Format = "yyyy-mm-dd hh:mm:ss"; continue }
                    if ($v -is [string]) {
                        $t = $v.Trim(); if ($t -eq "") { continue }
                        $d = 0.0
                        # numbers come back as text: write them as numbers, except long digit strings (card numbers) and leading zeros
                        if ($t -match '^-?\d+(\.\d+)?$' -and -not ($t -match '^\d{16,}$') -and -not ($t -match '^0\d') -and [double]::TryParse($t, [System.Globalization.NumberStyles]::Float, $inv, [ref]$d)) { $cell.Value = $d }
                        else { $cell.Value = $v }
                        continue
                    }
                    $cell.Value = $v
                }
            }
        }
        if ($pkg.Workbook.Worksheets.Count -eq 0) { throw "no sheet in the .xls could be read." }
        $pkg.SaveAs((New-Object System.IO.FileInfo($tmp)))
        return $tmp
    }
    finally {
        if ($pkg) { $pkg.Dispose() }
        # 2026-12-11: close AND release the OLE DB pool, or the .xls stays locked and can't be moved to Processed
        try { $conn.Close(); $conn.Dispose() } catch { }
        [System.Data.OleDb.OleDbConnection]::ReleaseObjectPool()
        [GC]::Collect(); [GC]::WaitForPendingFinalizers()
    }
}

function Read-StinsonCardFile {
    # Returns @{ Rows; Total (@{ Qty; HST; Amount } from the totals row or $null); Unread (list) }
    param([string]$Path)
    $inv = [System.Globalization.CultureInfo]::InvariantCulture
    $out = @{ Rows = New-Object System.Collections.Generic.List[object]; Total = $null; Unread = New-Object System.Collections.Generic.List[string] }
    $pkg = Open-ExcelPackage -Path $Path
    try {
        $ws = $pkg.Workbook.Worksheets[1]
        if (-not $ws.Dimension) { return $out }
        $col = @{}
        for ($c = 1; $c -le $ws.Dimension.End.Column; $c++) { $h = ([string]$ws.Cells[1, $c].Value).Trim().ToLower(); if ($h) { $col[$h] = $c } }
        foreach ($need in @("date", "product", "quantity", "invoice", "stinson card", "inv amt")) {
            if (-not $col.ContainsKey($need)) { throw ("Not a Stinson card file: no '{0}' heading in row 1." -f $need) }
        }
        $g = { param($r, $name) if ($col.ContainsKey($name)) { $ws.Cells[$r, $col[$name]].Value } else { $null } }
        $num = { param($v) if ($null -eq $v -or "$v".Trim() -eq "") { $null } elseif ($v -is [double]) { [decimal]$v } else { [decimal]::Parse(("$v" -replace '[,$\s]', ''), $inv) } }
        for ($r = 2; $r -le $ws.Dimension.End.Row; $r++) {
            $d = & $g $r "date"; $invNo = ([string](& $g $r "invoice")).Trim()
            if (($null -eq $d -or "$d".Trim() -eq "") -and -not $invNo) {
                $q = & $num (& $g $r "quantity")
                if ($null -ne $q) { $out.Total = @{ Qty = $q; HST = (& $num (& $g $r "hst")); Amount = (& $num (& $g $r "inv amt")) } }
                continue
            }
            $date = $null
            if ($d -is [datetime]) { $date = $d.Date } elseif ($d -is [double]) { $date = [datetime]::FromOADate($d).Date }
            else { $t = [datetime]::MinValue; foreach ($f in @("dd MMM yy", "d MMM yy", "dd MMM yyyy", "yyyy-MM-dd")) { if ([datetime]::TryParseExact("$d".Trim(), $f, $inv, 0, [ref]$t)) { $date = $t.Date; break } } }
            if (-not $date -or -not $invNo) { $out.Unread.Add(("row {0}: date '{1}', invoice '{2}'" -f $r, $d, $invNo)); continue }
            $tv = & $g $r "time"; $time = $null
            if ($tv -is [double]) { $time = [TimeSpan]::FromMinutes([Math]::Round(($tv - [Math]::Floor($tv)) * 1440)) }
            elseif ($tv) { $tt = [datetime]::MinValue; foreach ($f in @("hh:mm:sstt", "h:mm:sstt", "hh:mmtt", "HH:mm:ss", "HH:mm")) { if ([datetime]::TryParseExact("$tv".Trim(), $f, $inv, 0, [ref]$tt)) { $time = $tt.TimeOfDay; break } } }
            # the Odometer / City headings are swapped in the file: take the text one as the city, the number as the odometer
            $a = & $g $r "odometer"; $b = & $g $r "city"; $city = $null; $odo = $null
            foreach ($v in @($a, $b)) { if ($v -is [double]) { $odo = [int]$v } elseif ("$v".Trim()) { if ("$v".Trim() -match '^\d+$') { $odo = [int]"$v".Trim() } else { $city = "$v".Trim() } } }
            $cardRaw = & $g $r "stinson card"
            $card = $(if ($cardRaw -is [double]) { $cardRaw.ToString("0", $inv) } else { ([string]$cardRaw).Trim() })
            $prodRaw = & $g $r "product"
            $prodCode = $(if ($prodRaw -is [double]) { $prodRaw.ToString("0", $inv) } else { ([string]$prodRaw).Trim() })
            $out.Rows.Add([PSCustomObject]@{ Row = $r; Date = $date; Time = $time; ProductCode = $prodCode
                Litres = (& $num (& $g $r "quantity")); City = $city; Odometer = $odo; Invoice = $invNo; Card = $card
                Unit = ([string](& $g $r "card description")).Trim(); HST = (& $num (& $g $r "hst")); Amount = (& $num (& $g $r "inv amt")) })
        }
    }
    finally { Close-ExcelPackage $pkg -NoSave }
    return $out
}

function Import-StinsonCardFile {
    # Returns @{ Note; Counts; New; Updated; Differ }
    param($Conn, $File)
    Import-Module ImportExcel -ErrorAction Stop
    $tmp = $null
    try {
        $path = $File.FullName
        if ($File.Extension -ieq ".xls") { $tmp = Convert-XlsToXlsx -Path $path; $path = $tmp }
        $x = Read-StinsonCardFile -Path $path
    }
    finally { if ($tmp -and (Test-Path $tmp)) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }
    if ($x.Rows.Count -eq 0) { throw "No purchases found in the Stinson card file." }
    foreach ($u in $x.Unread) {
        Add-RowException -RecordKey $u -FieldName "row" -OriginalValue $u -ErrorCode "ROW_NOT_READ" -ErrorText "A row of the Stinson card file has no readable date or invoice #, so it wasn't loaded." -OriginalLine $u
    }
    # totals row
    if ($x.Total) {
        $sq = [decimal]0; $sa = [decimal]0; foreach ($t in $x.Rows) { $sq += [decimal]$t.Litres; $sa += [decimal]$t.Amount }
        if ([Math]::Abs($sq - $x.Total.Qty) -gt 0.05 -or ($null -ne $x.Total.Amount -and [Math]::Abs($sa - $x.Total.Amount) -gt 0.05)) {
            Write-Warning ("{0}: rows add up to {1:N2} L / {2:N2} but the totals row says {3:N2} L / {4:N2}." -f $File.Name, $sq, $sa, $x.Total.Qty, $x.Total.Amount)
        }
    }
    $new = 0; $upd = 0; $same = 0; $differ = 0
    foreach ($t in $x.Rows) {
        Add-ImportDataDay $t.Date
        $pm = $StinsonProductMap[$t.ProductCode]
        if (-not $pm) { $pm = @("Other", "Product $($t.ProductCode)"); Write-Warning ("{0}: invoice {1}: product code {2} isn't known (`$StinsonProductMap); loaded as Other." -f $File.Name, $t.Invoice, $t.ProductCode) }
        $when = $(if ($t.Time) { $t.Date.Add($t.Time) } else { $null })
        $net = $(if ($null -ne $t.Amount -and $null -ne $t.HST) { [decimal]$t.Amount - [decimal]$t.HST } else { $null })
        $price = $(if ($null -ne $net -and $t.Litres) { [Math]::Round($net / [decimal]$t.Litres, 4) } else { $null })
        $unit = $(if ($t.Unit) { ($t.Unit -replace '(?i)^unit\s*-\s*', 'Unit ') } else { $null })
        $cmd = $Conn.CreateCommand()
        $cmd.CommandText = @"
DECLARE @r int = 0, @oldL decimal(12, 2) = NULL, @oldA decimal(12, 2) = NULL;
IF EXISTS (SELECT 1 FROM dbo.FuelTransaction WHERE Source = 'Stinson' AND SourceKey = @inv)
BEGIN
    SELECT @oldL = Litres, @oldA = Amount FROM dbo.FuelTransaction WHERE Source = 'Stinson' AND SourceKey = @inv;
    UPDATE dbo.FuelTransaction
    SET TransDateTime = ISNULL(TransDateTime, @time), Odometer = ISNULL(Odometer, @odo), City = ISNULL(City, @city),
        CardNumber = CASE WHEN LEN(ISNULL(CardNumber, '')) < LEN(@card) THEN @card ELSE CardNumber END,
        DocumentNo = ISNULL(DocumentNo, @unit), UpdatedAt = GETDATE()
    WHERE Source = 'Stinson' AND SourceKey = @inv
      AND ((TransDateTime IS NULL AND @time IS NOT NULL) OR (Odometer IS NULL AND @odo IS NOT NULL) OR (City IS NULL AND @city IS NOT NULL)
           OR LEN(ISNULL(CardNumber, '')) < LEN(@card) OR (DocumentNo IS NULL AND @unit IS NOT NULL));
    SET @r = CASE WHEN @@ROWCOUNT > 0 THEN 2 ELSE 0 END;
END
ELSE
BEGIN
    INSERT INTO dbo.FuelTransaction (Source, Direction, SourceKey, TransDate, TransDateTime, VehicleNumber, CardNumber, Location, City, Supplier,
        ProductType, ProductName, Litres, UnitPrice, SubTotal, HST, TaxTotal, Amount, Odometer, InvoiceNo, DocumentNo, SourceFile)
    SELECT 'Stinson', 'Truck', @inv, @date, @time,
           (SELECT TOP (1) VehicleNumber FROM dbo.FuelCardVehicle WHERE Supplier = 'Stinson' AND CardNumber = @card ORDER BY CASE Method WHEN 'Manual' THEN 0 ELSE 1 END),
           @card, @loc, @city, 'Stinson', @ptype, @prod, @qty, @price, @net, @hst, @hst, @amt, @odo, @inv, @unit, @file;
    SET @r = 1;
END
SELECT @r AS R, @oldL AS OldLitres, @oldA AS OldAmount;
"@
        $vals = [ordered]@{ "@inv" = $t.Invoice; "@date" = $t.Date; "@time" = $when; "@odo" = $t.Odometer; "@city" = $t.City; "@card" = $t.Card; "@unit" = $unit
            "@loc" = $(if ($t.City) { "Stinson cardlock, " + $t.City } else { "Stinson cardlock" }); "@ptype" = $pm[0]; "@prod" = $pm[1]
            "@qty" = $t.Litres; "@price" = $price; "@net" = $net; "@hst" = $t.HST; "@amt" = $t.Amount; "@file" = $File.Name }
        foreach ($k in $vals.Keys) { $v = $vals[$k]; if ($null -eq $v -or $v -eq "") { $v = [DBNull]::Value }; [void]$cmd.Parameters.AddWithValue($k, $v) }
        $res = New-Object System.Data.DataTable; [void](New-Object System.Data.SqlClient.SqlDataAdapter($cmd)).Fill($res)
        $rc = [int]$res.Rows[0].R
        switch ($rc) { 1 { $new++ } 2 { $upd++ } default { $same++ } }
        if ($rc -ne 1) {
            $oL = $res.Rows[0].OldLitres; $oA = $res.Rows[0].OldAmount
            $dL = ($oL -ne [DBNull]::Value -and $null -ne $t.Litres -and [Math]::Abs([decimal]$oL - [decimal]$t.Litres) -gt 0.01)
            $dA = ($oA -ne [DBNull]::Value -and $null -ne $t.Amount -and [Math]::Abs([decimal]$oA - [decimal]$t.Amount) -gt 0.02)
            if ($dL -or $dA) {
                $differ++
                $msg = "Invoice {0}: the card file has {1} L / {2} but the loaded purchase has {3} L / {4}; the loaded one was kept." -f $t.Invoice, $t.Litres, $t.Amount, $oL, $oA
                Write-Warning ("{0}: {1}" -f $File.Name, $msg)
                Add-RowException -SourceRow $t.Row -RecordKey $t.Invoice -FieldName "Quantity / INV AMT" -OriginalValue ("{0} L / {1}" -f $t.Litres, $t.Amount) -ErrorCode "CHECK_DIFFERS" -ErrorText $msg
            }
        }
    }
    # the other way: Stinson card purchases loaded for these dates that the card file doesn't list
    $first = ($x.Rows | Measure-Object -Property Date -Minimum).Minimum; $last = ($x.Rows | Measure-Object -Property Date -Maximum).Maximum
    $cmd = $Conn.CreateCommand()
    $cmd.CommandText = "SELECT SourceKey, TransDate, Litres, CardNumber FROM dbo.FuelTransaction WHERE Source = 'Stinson' AND TransDate BETWEEN @a AND @b ORDER BY TransDate"
    [void]$cmd.Parameters.AddWithValue("@a", $first); [void]$cmd.Parameters.AddWithValue("@b", $last)
    $db = New-Object System.Data.DataTable; [void](New-Object System.Data.SqlClient.SqlDataAdapter($cmd)).Fill($db)
    $inFile = @{}; foreach ($t in $x.Rows) { $inFile[$t.Invoice] = 1 }
    $missing = @($db.Rows | Where-Object { -not $inFile.ContainsKey(([string]$_.SourceKey -replace '#\d+$', '')) })
    foreach ($m in $missing) {
        Add-RowException -RecordKey ([string]$m.SourceKey) -FieldName "Invoice" -OriginalValue ([string]$m.SourceKey) -ErrorCode "NOT_IN_CARD_FILE" `
            -ErrorText ("Stinson purchase {0} on {1:yyyy-MM-dd} ({2} L, card {3}) is loaded but not in the monthly card file." -f $m.SourceKey, $m.TransDate, $m.Litres, $m.CardNumber)
    }
    if ($missing.Count) { Write-Warning ("{0}: {1} Stinson purchase(s) loaded for {2:yyyy-MM-dd} to {3:yyyy-MM-dd} aren't in the card file (e.g. {4})." -f $File.Name, $missing.Count, $first, $last, (($missing | Select-Object -First 3 | ForEach-Object { $_.SourceKey }) -join ", ")) }

    $note = "Stinson card file: {0} purchase(s), {1} inserted, {2} filled in, {3} already complete, {4} differ, {5} loaded but not in the file" -f $x.Rows.Count, $new, $upd, $same, $differ, $missing.Count
    Write-Log ("{0}: {1} ({2:yyyy-MM-dd} to {3:yyyy-MM-dd})." -f $File.Name, $note, $first, $last)
    return @{ Note = $note; New = $new; Updated = $upd; Differ = $differ
              Counts = @{ Received = ($x.Rows.Count + $x.Unread.Count); Inserted = $new; Updated = $upd; Rejected = $x.Unread.Count; Duplicate = $same; Skipped = 0 } }
}

function Get-TankSiteForDelivery {
    # 2026-12-10: the yard that recorded this delivery: the tank monitor (Brantford), else ProFuel's delivery entries
    # (script 16, both yards; a delivery keyed into one tank only counts at twice its litres), within a day of the date,
    # litres within 5 %, closest first; $null when none fits. Used for a statement bulk line (no address) and to check the
    # address printed on an invoice.
    param($Conn, $Date, $Litres)
    if (-not $Date -or -not $Litres) { return $null }
    try {
        $cmd = $Conn.CreateCommand()
        $cmd.CommandText = @"
DECLARE @c TABLE (Site varchar(30), Diff decimal(12, 2), Pri int);
IF OBJECT_ID('dbo.FuelTankDelivery', 'U') IS NOT NULL
    INSERT INTO @c SELECT UPPER(Site), ABS(ISNULL(DeliveredNetL, DeliveredGrossL) - @l), 0 FROM dbo.FuelTankDelivery
    WHERE ABS(DATEDIFF(day, StartTime, @d)) <= 1 AND Product NOT LIKE '%DEF%'
      AND ABS(ISNULL(DeliveredNetL, DeliveredGrossL) - @l) <= @l * 0.05;
IF OBJECT_ID('dbo.FuelYardReceivedDelivery', 'U') IS NOT NULL
    INSERT INTO @c SELECT Site, CASE WHEN ABS(Litres - @l) <= @l * 0.05 THEN ABS(Litres - @l) ELSE ABS(2 * Litres - @l) END, 1
    FROM dbo.FuelYardReceivedDelivery
    WHERE ProductType = 'Diesel' AND ABS(DATEDIFF(day, DeliveryDate, @d)) <= 1
      AND (ABS(Litres - @l) <= @l * 0.05 OR (TankEntries = 1 AND ABS(2 * Litres - @l) <= @l * 0.05));
SELECT TOP (1) Site FROM @c ORDER BY Pri, Diff;
"@
        [void]$cmd.Parameters.AddWithValue("@d", $Date); [void]$cmd.Parameters.AddWithValue("@l", [decimal]$Litres)
        $v = $cmd.ExecuteScalar()
        if ($null -ne $v -and $v -isnot [DBNull]) { return [string]$v }
    }
    catch { Write-Log ("Delivery site check skipped: {0}" -f $_.Exception.Message) }
    return $null
}

function Test-InvoiceSite {
    # 2026-12-10 (V6067434: Stinson printed the Brantford address on a Belleville load): WARNING when the tank monitor or
    # ProFuel recorded this delivery at the other yard. The invoice is loaded as printed; fix its Site if the warning is right.
    param($Conn, [string]$FileName, $Inv)
    if (-not $Inv.Site -or -not $Inv.InvoiceDate) { return }
    $litres = [decimal]0; foreach ($l in $Inv.Lines) { if ($l.ProductType -eq "Diesel") { $litres += [decimal]$l.Quantity } }
    if ($litres -le 0) { return }
    $seen = Get-TankSiteForDelivery -Conn $Conn -Date $Inv.InvoiceDate -Litres $litres
    if ($seen -and $seen -ne $Inv.Site) {
        $msg = "Invoice {0} ({1}, {2:yyyy-MM-dd}, {3:N0} L) is addressed to {4}, but the delivery was recorded at {5} (tank monitor / ProFuel). Loaded as {4}: if it went to {5}, set its Site to {5}." -f $Inv.InvoiceNo, $Inv.Supplier, $Inv.InvoiceDate, $litres, $Inv.Site, $seen
        Write-Warning ("{0}: {1}" -f $FileName, $msg)
        Add-RowException -RecordKey $Inv.InvoiceNo -FieldName "Site" -OriginalValue $Inv.Site -ErrorCode "SITE_DIFFERS" -ErrorText $msg
    }
}

function Import-StatementPdfs {
    # Returns @{ Files; Failed; CardNew; CardSkipped; BulkNew; BulkSkipped }
    param($Conn)
    $out = @{ Files = 0; Failed = 0; CardNew = 0; CardSkipped = 0; BulkNew = 0; BulkSkipped = 0; NotOurs = 0; InvNew = 0; InvSkipped = 0; CheckNew = 0; CheckUpdated = 0; CheckDiffer = 0 }
    # 2026-12-10: the Stinson folder (statements, invoice PDFs, the monthly card file) and the old Statements folder
    $files = @(foreach ($dir in @($StatementPath, $StatementOldPath) | Select-Object -Unique) {
        if (Test-Path $dir) { Get-ChildItem -Path $dir -File | Where-Object { $_.Extension -in @(".pdf", ".xls", ".xlsx") -and $_.Name -notlike '~$*' } }
    })
    $files = @($files | Sort-Object LastWriteTime)
    if (-not $files.Count) { return $out }
    foreach ($p in @($StatementArchive, $StatementError, $StatementNotOurs)) { if (-not (Test-Path $p)) { New-Item -ItemType Directory -Path $p -Force | Out-Null } }
    $nz = { param($v) if ($null -eq $v -or $v -eq "") { [DBNull]::Value } else { $v } }

    foreach ($file in $files) {
        $out.Files++
        $fileResult = $null; $fileNote = $null; $runCounts = $null; $fileStart = Get-Date
        $ok = $false; $lines = $null; $notOurs = $false
        try {
            if ($file.Extension -in @(".xls", ".xlsx")) {
                # the monthly card file ("COONEY - NOV 2026.xls"), 2026-12-10
                $ck = Import-StinsonCardFile -Conn $Conn -File $file
                $fileNote = $ck.Note; $runCounts = $ck.Counts
                $out.CheckNew += $ck.New; $out.CheckUpdated += $ck.Updated; $out.CheckDiffer += $ck.Differ
                $ok = $true
                throw "DONE"
            }
            $lines = Get-PdfText -Path $file.FullName
            if (($lines -join " ") -match 'INVOICE DATE\s+DOCUMENT TYPE') {
                # Stinson invoice PDF(s): cardlock purchases and bulk deliveries (2026-12-10)
                $si = Import-StinsonInvoiceText -Conn $Conn -Lines $lines -FileName $file.Name
                $fileNote = $si.Note; $runCounts = $si.Counts
                if ($si.NotOurs) { $notOurs = $true; $out.NotOurs++; throw ("NOTOURS: " + $si.Note) }
                $out.InvNew += $si.New; $out.InvSkipped += $si.Duplicate
                if ($si.New -eq 0 -and $si.Duplicate -gt 0) { $fileResult = "Duplicate" }
                $ok = $true
                throw "DONE"
            }
            $head = (($lines | Where-Object { $_.Trim() } | Select-Object -First 5) -join " ").ToUpper()
            $cfg = $null
            foreach ($k in $StatementSupplierMap.Keys) { if ($head.Contains($k)) { $cfg = $StatementSupplierMap[$k]; break } }
            if (-not $cfg) { throw "Statement supplier not set up (`$StatementSupplierMap); send a sample so its layout can be checked." }
            $st = Read-StinsonStatement -Lines $lines
            foreach ($x in $st.Cards) { if ($x) { Add-ImportDataDay $x.Date } }; foreach ($x in $st.Bulk) { if ($x) { Add-ImportDataDay $x.Date } }     # FeedRun DataFrom / DataTo (2026-12-02)
            $accts = $SupplierAccounts[$cfg.Supplier]
            if ($accts -and -not $st.Account) { throw ("No account number found on the {0} statement, so it can't be checked as ours: not loaded." -f $cfg.Supplier) }
            if ($accts -and ($accts -notcontains $st.Account)) {
                $notOurs = $true; $out.NotOurs++
                throw ("NOTOURS: statement for account {0}, not ours ({1})" -f $st.Account, ($accts -join ", "))
            }
            if ($st.Cards.Count -eq 0 -and $st.Bulk.Count -eq 0) { throw "No card purchases or bulk deliveries found." }

            $cardSum = [decimal]0; foreach ($r in $st.Cards) { if ($null -ne $r.Amount) { $cardSum += $r.Amount } }
            if ([Math]::Abs($cardSum - $st.CardSubtotal) -gt 0.05) {
                Write-Warning ("{0}: card purchases read add up to {1:N2} but the CARD subtotals are {2:N2} (a line not read?)." -f $file.Name, $cardSum, $st.CardSubtotal)
            }
            if ($st.NoCardRows -ne $st.Bulk.Count) {
                Write-Warning ("{0}: {1} purchase line(s) after the last card but {2} bulk invoice detail block(s)." -f $file.Name, $st.NoCardRows, $st.Bulk.Count)
            }

            $cn = 0; $cs = 0
            foreach ($r in $st.Cards) {
                $cmd = $Conn.CreateCommand()
                $cmd.CommandText = @"
IF EXISTS (SELECT 1 FROM dbo.FuelTransaction WHERE Source = 'Stinson' AND SourceKey = @inv)
BEGIN
    -- already in from an invoice PDF or the card file (2026-12-10): fill the full card number and the unit
    UPDATE dbo.FuelTransaction
    SET CardNumber = CASE WHEN LEN(ISNULL(CardNumber, '')) < LEN(@card) THEN @card ELSE CardNumber END,
        DocumentNo = ISNULL(DocumentNo, @unit), UpdatedAt = GETDATE()
    WHERE Source = 'Stinson' AND SourceKey = @inv AND (LEN(ISNULL(CardNumber, '')) < LEN(@card) OR DocumentNo IS NULL);
    SELECT 0;
END
ELSE
BEGIN
    INSERT INTO dbo.FuelTransaction (Source, Direction, SourceKey, TransDate, VehicleNumber, CardNumber, Location, Supplier,
        ProductType, ProductName, Litres, UnitPrice, SubTotal, HST, Amount, InvoiceNo, DocumentNo, Account, SourceFile)
    SELECT 'Stinson', 'Truck', @inv, @date,
           (SELECT TOP (1) VehicleNumber FROM dbo.FuelCardVehicle WHERE Supplier = @sup AND CardNumber = @card ORDER BY CASE Method WHEN 'Manual' THEN 0 ELSE 1 END),
           @card, @loc, @sup, @ptype, @prod, @qty, @price, @net, @hst, @amt, @inv, @unit, @acct, @file;
    SELECT 1;
END
"@
                $vals = [ordered]@{ "@inv" = $r.Invoice; "@date" = $r.Date; "@sup" = $cfg.Supplier; "@card" = $r.Card
                    "@loc" = $(if ($r.Location) { $r.Location } else { "$($cfg.Supplier) cardlock" }); "@ptype" = (Get-PPProductType $r.Description)
                    "@prod" = $r.Description; "@qty" = $r.Quantity; "@price" = $r.Price; "@net" = $r.Net; "@hst" = $r.HST; "@amt" = $r.Amount
                    "@unit" = "Unit $($r.Unit)"; "@acct" = $st.Account; "@file" = $file.Name }
                foreach ($k in $vals.Keys) { [void]$cmd.Parameters.AddWithValue($k, (& $nz $vals[$k])) }
                if ([int]$cmd.ExecuteScalar() -eq 1) { $cn++ } else { $cs++ }
            }

            $bn = 0; $bs = 0
            foreach ($b in $st.Bulk) {
                $same = Find-SameInvoice -Conn $Conn -Supplier $cfg.Supplier -InvoiceNo $b.Invoice -InvoiceDate $b.Date -Total $b.Amount
                if ($same) { $bs++; Write-Log ("{0}: bulk invoice {1}: {2}, skipped." -f $file.Name, $b.Invoice, $same); continue }
                $bSite = Get-TankSiteForDelivery -Conn $Conn -Date $b.Date -Litres $b.Quantity     # before the transaction
                if (-not $bSite) { $bSite = $cfg.BulkSite }
                $tran = $Conn.BeginTransaction()
                try {
                    $cmd = $Conn.CreateCommand(); $cmd.Transaction = $tran
                    $cmd.CommandText = @"
INSERT INTO dbo.FuelYardInvoice (Supplier, SupplierName, AccountNo, InvoiceNo, InvoiceDate, Site, DeliveryAddress,
    SubTotal, HST, TaxTotal, TotalDue, SourceFile)
VALUES (@s, @sn, @acct, @n, @d, @site, NULL, @sub, @hst, @hst, @tot, @file);
SELECT CAST(SCOPE_IDENTITY() AS int);
"@
                    foreach ($kv in @(@("@s", $cfg.Supplier), @("@sn", $cfg.SupplierName), @("@acct", $st.Account), @("@n", $b.Invoice), @("@d", $b.Date),
                                      @("@site", $bSite), @("@sub", $b.Extension), @("@hst", $b.HST), @("@tot", $b.Amount), @("@file", $file.Name))) {
                        [void]$cmd.Parameters.AddWithValue($kv[0], (& $nz $kv[1]))
                    }
                    $id = [int]$cmd.ExecuteScalar()
                    $c2 = $Conn.CreateCommand(); $c2.Transaction = $tran
                    $c2.CommandText = "INSERT INTO dbo.FuelYardInvoiceLine (FuelYardInvoiceID, LineNumber, Quantity, Description, ProductType, UnitPrice, Amount) VALUES (@i, 1, @q, @d, @p, @u, @a);"
                    [void]$c2.Parameters.AddWithValue("@i", $id); [void]$c2.Parameters.AddWithValue("@q", $b.Quantity)
                    [void]$c2.Parameters.AddWithValue("@d", $b.Description); [void]$c2.Parameters.AddWithValue("@p", (Get-PPProductType $b.Description))
                    [void]$c2.Parameters.AddWithValue("@u", $b.Price); [void]$c2.Parameters.AddWithValue("@a", $b.Extension)
                    [void]$c2.ExecuteNonQuery()
                    $tran.Commit()
                    $bn++
                }
                catch { try { $tran.Rollback() } catch { }; throw }
            }
            $out.CardNew += $cn; $out.CardSkipped += $cs; $out.BulkNew += $bn; $out.BulkSkipped += $bs
            $fileNote = "{0} statement: {1} card + {2} bulk rows inserted, {3} duplicate" -f $cfg.Supplier, $cn, $bn, ($cs + $bs)
            $runCounts = @{ Received = ($st.Cards.Count + $st.Bulk.Count); Inserted = ($cn + $bn); Updated = 0; Rejected = 0; Duplicate = ($cs + $bs); Skipped = 0 }
            $lit = [decimal]0; foreach ($r in $st.Cards) { $lit += $r.Quantity }
            Write-Log ("{0}: {1} statement, account {2}: {3} card purchases ({4:N0} L, {5:N2}): {6} new, {7} already loaded; {8} bulk invoice(s): {9} new, {10} already loaded." -f `
                $file.Name, $cfg.Supplier, $st.Account, $st.Cards.Count, $lit, $cardSum, $cn, $cs, $st.Bulk.Count, $bn, $bs)
            $ok = $true
        }
        catch {
            if ($_.Exception.Message -eq "DONE") { }          # invoice PDF / card file handled above
            elseif ($notOurs) {
                Write-Log ("{0}: {1}: not loaded, moved to NotOurs." -f $file.Name, ($_.Exception.Message -replace '^NOTOURS: ', ''))
                $fileNote = ($_.Exception.Message -replace '^NOTOURS: ', '') + ", not loaded"
            }
            else {
            $out.Failed++
            Write-Log ("{0}: FAILED -- {1} (script line {2}: {3})" -f $file.Name, $_.Exception.Message, $_.InvocationInfo.ScriptLineNumber, $_.InvocationInfo.Line.Trim()) -Level ERROR
            $fileNote = $_.Exception.Message
            }
            if (-not $notOurs -and $lines -and $_.Exception.Message -ne "DONE") { try { $lines | Set-Content -Path (Join-Path $StatementError ([IO.Path]::GetFileNameWithoutExtension($file.Name) + "_text.txt")) -Encoding UTF8 } catch { } }
        }
        $dest = $(if ($notOurs) { $StatementNotOurs } elseif ($ok) { $StatementArchive } else { $StatementError })
        [void](Complete-ImportFile -File $file -Folder $dest -Result $(if ($fileResult) { $fileResult } elseif ($notOurs) { "NotOurs" } elseif ($ok) { "Success" } else { "Failed" }) -Detail $fileNote -Counts $runCounts -StartedAt $fileStart)
    }
    return $out
}

# ----------------------------------------------------------------------------
# One drop folder (2026-12-10): every file in -InboxPath is recognised by its content and moved into the folder of its
# type, then the readers below run as before (the type folders still work for files dropped straight in).
#   PDF   Stinson (wostinson.com) -> -StatementPath (statement, invoices) | PetroPass report title -> -PetroPassPath | Declined Transaction Report -> -PetroDeclinedPath |
#         Exception Monitoring Report -> -PetroAlertPath (2027-01-01) |
#         any other PDF -> -InvoicePath (Durham and other bulk invoices)
#   Excel row 1 headings: CardNumber + TransactionDate -> Esso | InvoiceNumber + InvoiceAmount + StartDate -> Esso invoices | Number + Vehicle_Number + Card_Status -> card lists |
#         Stinson Card + Invoice -> Stinson card file | a "Litres" / "Location" sheet (the Yard Fuel workbook) -> deliveries
#         No + Description + Status + Prompt (any row) -> card lists (Ultramar's, 2026-12-23) | Card + Site + Trx Type + Error Code (any row) -> Ultramar authorizations | Card No + Site No + Trans. Date + Reference no (any row) -> Ultramar transaction log | Effective Date + Site No + Price (After Tax) (any row) -> Ultramar prices | any other .xls -> Stinson
#         Card Number + Driver Name + Status + OTP Enabled -> card lists (Petro-Canada's driver list, 2026-12-24)
#   CSV   "Petro-Pass Price" in the heading -> Petro-Canada price lists (2026-12-24)
#   Task 3's files (2026-12-25), by name (TAX_ / Fuel_Details / FCA_) else by title, sheet name or a "Canada Price" heading:
#         fuel tax grid -> -FuelTaxPath | Fuel Details -> -FuelDetailPath | FCA price export, any .msg / .eml -> -FcaPath
#   Anything else -> Inbox\Unknown, with a WARNING.
# ----------------------------------------------------------------------------
function Get-FuelTaxKindByName {
    # Task 3's files by name: the same patterns as Get-FileNameInfo in Import-FuelTaxData.ps1 (keep the two alike)
    param([string]$FileName)
    if ($FileName -match '(?i)\.(msg|eml)$') { return "FCA" }
    if ($FileName -notmatch '(?i)\.xlsx$') { return $null }
    $base = $FileName -replace '^(\d{8}_\d{6}_)+', ''
    if ($base -match '^(?i)TAX_') { return "FuelTax" }
    if ($base -match '^(?i)FCA[ _-]') { return "FCA" }
    if ($base -match '^(?i)Fuel[ _-]?Details?') { return "FuelDetails" }
    return $null
}

function Get-FuelTaxKindBySheet {
    # Task 3's files by content: the same rules as Get-TitleFileType in Import-FuelTaxData.ps1 (keep the two alike)
    param($Sheet)
    if (-not $Sheet.Dimension) { return $null }
    for ($r = 1; $r -le 4; $r++) {
        $v = [string]$Sheet.Cells[$r, 1].Value
        if ($v -match 'Tax Grid') { return "FuelTax" }
        if ($v -match 'Fuel Detail') { return "FuelDetails" }
    }
    if ($Sheet.Name -match '^\s*FCA\b') { return "FCA" }
    for ($r = 1; $r -le 6; $r++) {
        for ($c = 1; $c -le [Math]::Min($Sheet.Dimension.End.Column, 30); $c++) {
            if ((([string]$Sheet.Cells[$r, $c].Value) -replace '\([^)]*\)', '' -replace '\s+', ' ').Trim() -eq "Canada Price") { return "FCA" }
        }
    }
    return $null
}

function Get-FuelInboxKind {
    param($File)
    $ext = $File.Extension.ToLower()
    $byName = Get-FuelTaxKindByName -FileName $File.Name       # 2026-12-25
    if ($byName) { return $byName }
    if ($ext -eq ".pdf") {
        $t = (Get-PdfText -Path $File.FullName) -join " "
        if ($t -match 'EXCEPTION MONITORING REPORT') { return "PetroPassAlerts" }       # 2027-01-01: Petro-Canada's card alerts, not an invoice
        if ($t -match 'pipelinecommercial\.com|PIPELINE COMMERCIAL|Parkland Corporation') { return "Ultramar" }     # 2026-12-12
        if ($t -match 'wostinson\.com|W\.\s*O\.\s*STINSON') { return "Stinson" }
        if ($t -match 'Purchase Details by (Card|Date)|Odometer Report|Fuel Pricing Report') { return "PetroPass" }
        if ($t -match 'Declined Transaction Report') { return "PetroPassDeclined" }       # 2026-12-25: Petro-Canada's, as a PDF
        return "Invoice"
    }
    if ($ext -eq ".xls") {
        # 2026-12-23: Ultramar's card list, authorization report, transaction log and price report are .xls too; any other .xls is still taken as Stinson's
        $x = $null
        try {
            $x = Convert-XlsToXlsx -Path $File.FullName
            $pkg = Open-ExcelPackage -Path $x
            try { if (Find-UltramarCardHeader -Pkg $pkg) { return "Cards" }; if (Find-UltramarAuthHeader -Pkg $pkg) { return "UltramarAuth" }; if (Find-UltramarLogHeader -Pkg $pkg) { return "UltramarLog" }; if (Find-UltramarPriceHeader -Pkg $pkg) { return "UltramarPrices" } } finally { Close-ExcelPackage $pkg -NoSave }
        }
        catch { Write-Warning ("Inbox: {0} couldn't be opened to tell Ultramar's files from a Stinson file, taken as Stinson: {1}" -f $File.Name, $_.Exception.Message) }
        finally { if ($x -and (Test-Path $x)) { Remove-Item $x -Force -ErrorAction SilentlyContinue } }
        return "Stinson"
    }
    if ($ext -eq ".csv") { if (Test-PetroPriceFile -Path $File.FullName) { return "PetroPassPrices" }; return $null }       # 2026-12-24
    if ($ext -notin @(".xlsx", ".excelopenxml")) { return $null }       # .EXCELOPENXML: how Petro-Canada's site names an .xlsx (2026-12-23)
    $tmp = Join-Path $env:TEMP ("fuelinbox_{0}.xlsx" -f [guid]::NewGuid().ToString("N"))
    try {
        Copy-Item -LiteralPath $File.FullName -Destination $tmp -Force
        $pkg = Open-ExcelPackage -Path $tmp
        try {
            $ws = $pkg.Workbook.Worksheets[1]
            $h = @{}
            if ($ws.Dimension) { for ($c = 1; $c -le [Math]::Min($ws.Dimension.End.Column, 40); $c++) { $v = ([string]$ws.Cells[1, $c].Value).Trim().ToUpperInvariant(); if ($v) { $h[$v] = 1 } } }
            if ($h.ContainsKey("CARDNUMBER") -and $h.ContainsKey("TRANSACTIONDATE")) { return "Esso" }
            if ($h.ContainsKey("INVOICENUMBER") -and $h.ContainsKey("INVOICEAMOUNT") -and $h.ContainsKey("STARTDATE")) { return "EssoInvoice" }     # Esso's Invoice.xlsx
            if ($h.ContainsKey("NUMBER") -and $h.ContainsKey("VEHICLE_NUMBER") -and $h.ContainsKey("CARD_STATUS")) { return "Cards" }
            if ($h.ContainsKey("STINSON CARD") -and $h.ContainsKey("INVOICE")) { return "Stinson" }
            if (Find-UltramarCardHeader -Pkg $pkg) { return "Cards" }       # 2026-12-23: Ultramar's card list
            if (Find-UltramarAuthHeader -Pkg $pkg) { return "UltramarAuth" }
            if (Find-UltramarLogHeader -Pkg $pkg) { return "UltramarLog" }
            if (Find-UltramarPriceHeader -Pkg $pkg) { return "UltramarPrices" }
            if (Find-PetroDeclinedHeader -Pkg $pkg) { return "PetroPassDeclined" }
            if (Find-PetroDriverHeader -Pkg $pkg) { return "Cards" }       # 2026-12-24: Petro-Canada's driver list
            if ($h.ContainsKey("NAME") -and $h.ContainsKey("CREDIT CARD NUMBER") -and $h.ContainsKey("STATUS")) { return "CardRegister" }     # 2026-12-12
            $task3 = Get-FuelTaxKindBySheet -Sheet $ws       # 2026-12-25: tax grid, Fuel Details or FCA under another name
            if ($task3) { return $task3 }
            # the road-fuel payables log (2026-12-12): "Fuel for month of ..." / Invoice | Date | Amount blocks
            if ($ws.Dimension) {
                if (([string]$ws.Cells[1, 1].Value).Trim() -match '^(?i)fuel for month of') { return "Bills" }
                for ($r = 1; $r -le 10; $r++) { for ($c = 1; $c -le 12; $c++) {
                    if (([string]$ws.Cells[$r, $c].Value).Trim().ToUpper() -eq "INVOICE" -and ([string]$ws.Cells[$r, ($c + 1)].Value).Trim().ToUpper() -eq "DATE" -and ([string]$ws.Cells[$r, ($c + 2)].Value).Trim().ToUpper() -eq "AMOUNT") { return "Bills" }
                } }
            }
            foreach ($w in $pkg.Workbook.Worksheets) {
                if (-not $w.Dimension) { continue }
                for ($r = 1; $r -le 10; $r++) {
                    # any column (2026-12-12: the 2025 workbook has Litres / Location in H / I or J / K)
                    $hasL = $false; $hasO = $false
                    for ($c = 2; $c -le 16; $c++) { $t = ([string]$w.Cells[$r, $c].Value).Trim().ToUpper(); if ($t -eq "LITRES") { $hasL = $true } elseif ($t -eq "LOCATION") { $hasO = $true } }
                    if ($hasL -and $hasO) { return "Deliveries" }
                }
            }
        }
        finally { Close-ExcelPackage $pkg -NoSave }
    }
    finally { if (Test-Path $tmp) { Remove-Item $tmp -Force -ErrorAction SilentlyContinue } }
    return $null
}

function Sort-FuelInbox {
    # Returns the number of files sorted
    if (-not (Test-Path $InboxPath)) { New-Item -ItemType Directory -Path $InboxPath -Force | Out-Null; return 0 }
    $files = @(Get-ChildItem -Path $InboxPath -File | Where-Object { $_.Name -notlike '~$*' })
    if (-not $files.Count) { return 0 }
    Import-Module ImportExcel -ErrorAction Stop
    $dest = @{ Stinson = $StatementPath; PetroPass = $PetroPassPath; Invoice = $InvoicePath; Esso = $EssoPath; EssoInvoice = $EssoInvoicePath; Ultramar = $UltramarPath; UltramarAuth = $UltramarAuthPath; UltramarLog = $UltramarLogPath; UltramarPrices = $UltramarPricePath; PetroPassDeclined = $PetroDeclinedPath; PetroPassAlerts = $PetroAlertPath; PetroPassPrices = $PetroPricePath; CardRegister = $RegisterPath; Cards = $CardPath; Deliveries = $DeliveryPath; Bills = $BillPath; FuelTax = $FuelTaxPath; FuelDetails = $FuelDetailPath; FCA = $FcaPath }
    $n = 0
    foreach ($f in $files) {
        $kind = $null
        try { $kind = Get-FuelInboxKind -File $f } catch { Write-Warning ("Inbox: {0} couldn't be opened to tell what it is: {1}" -f $f.Name, $_.Exception.Message) }
        $to = $(if ($kind) { $dest[$kind] } else { Join-Path $InboxPath "Unknown" })
        if (-not (Test-Path $to)) { New-Item -ItemType Directory -Path $to -Force | Out-Null }
        $target = Join-Path $to $(if ($kind -and $f.Extension -ieq ".excelopenxml") { [IO.Path]::ChangeExtension($f.Name, ".xlsx") } else { $f.Name })
        if (Test-Path -LiteralPath $target) { $target = Join-Path $to ("{0}_{1}{2}" -f [IO.Path]::GetFileNameWithoutExtension($target), (Get-Date -Format "yyyyMMdd_HHmmss"), [IO.Path]::GetExtension($target)) }
        try {
            Move-Item -LiteralPath $f.FullName -Destination $target
            if ($kind) { Write-Log ("Inbox: {0} -> {1} ({2})" -f $f.Name, $kind, $to); $n++ }
            else { Write-Warning ("Inbox: {0} isn't a fuel file this import knows; moved to {1}. Send it to the Data chat." -f $f.Name, $to) }
        }
        catch { Write-Warning ("Inbox: couldn't move {0} (is it open?): {1}" -f $f.Name, $_.Exception.Message) }
    }
    return $n
}

# ----------------------------------------------------------------------------
# Main
# ----------------------------------------------------------------------------
if ($MyInvocation.InvocationName -eq '.') { return }

$RunStart  = Get-Date
$exitCode  = 1
$connection = $null
$access = $null
$workFile = $null
$sourceItem = $null
$delivery = @{ Files = 0; Failed = 0; Rows = 0 }
$bills = @{ Files = 0; Failed = 0; Rows = 0 }
$invoices = @{ Files = 0; Failed = 0; New = 0; Skipped = 0 }
$petro = @{ Files = 0; Failed = 0; New = 0; Skipped = 0; Odometers = 0; Priced = 0 }
$esso = @{ Files = 0; Failed = 0; New = 0; Skipped = 0 }
$essoInv = @{ Files = 0; Failed = 0; New = 0; Updated = 0 }
$ultraAuth = @{ Files = 0; Failed = 0; New = 0; Skipped = 0; Denied = 0 }
$ultraLog = @{ Files = 0; Failed = 0; New = 0; Updated = 0; Skipped = 0 }
$petroDecl = @{ Files = 0; Failed = 0; New = 0; Skipped = 0 }
$petroAlert = @{ Files = 0; Failed = 0; New = 0; Skipped = 0 }
$petroPrice = @{ Files = 0; Failed = 0; New = 0; Updated = 0; Skipped = 0 }
$ultraPrice = @{ Files = 0; Failed = 0; New = 0; Updated = 0; Skipped = 0 }
$ultra = @{ Files = 0; Failed = 0; New = 0; Skipped = 0 }
$cardLists = @{ Files = 0; Failed = 0; New = 0; Changed = 0 }
$register = @{ Files = 0; Failed = 0; Rows = 0 }
$stmt = @{ Files = 0; Failed = 0; CardNew = 0; CardSkipped = 0; BulkNew = 0; BulkSkipped = 0 }

try {
    Start-ImportTask

    $credential = Get-ImportCredential -Path $ConfigPath
    $connString = "Server=$SqlServer;Database=$Database;User Id=$($credential.UserName);Password=$($credential.GetNetworkCredential().Password);"
    $connection = New-Object System.Data.SqlClient.SqlConnection($connString)
    $connection.Open()
    Write-Log ("Connected to {0}/{1} as {2}." -f $SqlServer, $Database, $credential.UserName)

    # --- the one drop folder: sort each file into its type folder first (2026-12-10)
    [void](Sort-FuelInbox)

    # --- Yard Fuel workbooks (bulk deliveries), supplier invoices and PetroPass, first so they load even if the pump database can't be reached
    $delivery = Import-DeliveryWorkbooks -Conn $connection
    if ((Invoke-DataQuery -Conn $connection -Sql "SELECT CASE WHEN OBJECT_ID('dbo.FuelSupplierBill', 'U') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -eq 1) {
        $bills = Import-SupplierBills -Conn $connection        # road-fuel payables log (script 19), 2026-12-12
    }
    $invoices = Import-InvoicePdfs -Conn $connection
    $petro = Import-PetroPassPdfs -Conn $connection
    $petroDecl = Import-PetroDeclined -Conn $connection      # Petro-Canada's refused swipes (2026-12-23)
    $petroAlert = Import-PetroAlerts -Conn $connection       # Petro-Canada's card alerts (2027-01-01)
    try { Invoke-PetroAlertGps -Conn $connection }           # was our truck at the pump? Every run: the GPS or the purchase can come later
    catch { Write-Warning ("Petro-Canada card alerts couldn't be checked against GPS (usp_FuelCardAlertGpsCheck): {0}" -f $_.Exception.Message) }
    $cardLists = Import-CardLists -Conn $connection          # card lists before the purchases are checked
    if ((Invoke-DataQuery -Conn $connection -Sql "SELECT CASE WHEN OBJECT_ID('dbo.FuelCardRegister', 'U') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -eq 1) {
        $register = Import-CardRegister -Conn $connection    # our card register workbook (script 20), 2026-12-12
    }
    $esso = Import-EssoFiles -Conn $connection
    if ((Invoke-DataQuery -Conn $connection -Sql "SELECT CASE WHEN OBJECT_ID('dbo.usp_FuelSupplierInvoiceLoad', 'P') IS NULL THEN 0 ELSE 1 END AS X").Rows[0].X -eq 1) {
        $essoInv = Import-EssoInvoices -Conn $connection     # Esso's invoice list (Invoice.xlsx)
    }
    $ultra = Import-UltramarPdfs -Conn $connection           # Ultramar invoices (2026-12-12)
    $ultraAuth = Import-UltramarAuth -Conn $connection       # Ultramar authorization report (2026-12-23)
    try { Invoke-UltramarAuthApply -Conn $connection }
    catch { Write-Warning ("Ultramar authorizations couldn't be made into purchases (usp_FuelCardAuthorizationApply): {0}" -f $_.Exception.Message) }
    $ultraLog = Import-UltramarLog -Conn $connection         # Ultramar transaction log (2026-12-23), after the purchases it prices
    try { Invoke-UltramarLogApply -Conn $connection }
    catch { Write-Warning ("The Ultramar transaction log's amounts couldn't be put on the purchases (usp_FuelCardTransactionLogApply): {0}" -f $_.Exception.Message) }
    $ultraPrice = Import-UltramarPrices -Conn $connection    # Ultramar price report (2026-12-23), after the amounts it is compared with
    $petroPrice = Import-PetroPrices -Conn $connection       # Petro-Canada price lists (2026-12-24)
    $stmt = Import-StatementPdfs -Conn $connection

    # --- Source file ------------------------------------------------------------
    if (-not (Test-Path $AccessPath -PathType Leaf)) { throw "Pump database not found: $AccessPath (set -AccessPath)." }
    $sourceItem = Get-Item $AccessPath
    Write-Log ("Source: {0} ({1:N0} KB, modified {2})" -f $sourceItem.FullName, ($sourceItem.Length / 1KB), $sourceItem.LastWriteTime.ToString("yyyy-MM-dd HH:mm"))

    if ($NoCopy) {
        $access = Open-AccessConnection -Path $sourceItem.FullName -Mode "Read|Share Deny None"
        Write-Log "Reading the live file (shared, read-only)."
    }
    else {
        if (-not (Test-Path $WorkPath)) { New-Item -ItemType Directory -Path $WorkPath -Force | Out-Null }
        $workFile = Join-Path $WorkPath ("FuelYard_copy" + $sourceItem.Extension)
        Copy-Item -Path $sourceItem.FullName -Destination $workFile -Force
        $access = Open-AccessConnection -Path $workFile -Mode "Read"
        Write-Log ("Copied to {0} and opened read-only." -f $workFile)
    }

    # --- 1. Lookups -----------------------------------------------------------------
    $lookupCounts = @()
    foreach ($lk in $Lookups) {
        $dt = Read-Access -Conn $access -Sql $lk.Sql
        [void](Repair-Dates $dt)
        $tran = $connection.BeginTransaction()
        try {
            $cmd = $connection.CreateCommand(); $cmd.Transaction = $tran
            $cmd.CommandText = "DELETE FROM $($lk.Table);"; [void]$cmd.ExecuteNonQuery()
            if ($dt.Rows.Count -gt 0) { Write-Bulk -Conn $connection -Table $lk.Table -Data $dt -Transaction $tran }
            $tran.Commit()
        }
        catch { try { $tran.Rollback() } catch { }; throw "Lookup $($lk.Table): $($_.Exception.Message)" }
        $lookupCounts += ("{0} {1}" -f ($lk.Table -replace '^dbo\.FuelYard', ''), $dt.Rows.Count)
    }
    Write-Log ("Lookups replaced: " + ($lookupCounts -join ", "))

    # --- 2. Window --------------------------------------------------------------------
    $from = $null
    if ($StartDate) {
        $from = [datetime]::ParseExact($StartDate, "yyyy-MM-dd", [System.Globalization.CultureInfo]::InvariantCulture)
        Write-Log ("Reading from {0} (-StartDate)." -f $from.ToString("yyyy-MM-dd"))
    }
    elseif ($Full) {
        Write-Log "Reading all history (-Full)."
    }
    else {
        $w = Invoke-DataQuery -Conn $connection -Sql @"
SELECT MIN(LastDay) AS FromDay, MAX(LastDay) AS NewestDay FROM (
    SELECT PCUID, CAST(MAX(TransDateTime) AS date) AS LastDay
    FROM dbo.FuelYardTrans GROUP BY PCUID
    HAVING MAX(TransDateTime) >= DATEADD(day, -$LookbackCap, (SELECT MAX(TransDateTime) FROM dbo.FuelYardTrans))
) AS X;
"@
        if ($w.Rows.Count -gt 0 -and $w.Rows[0].FromDay -ne [DBNull]::Value) {
            $from = [datetime]$w.Rows[0].FromDay
            Write-Log ("Reading from {0}: the last day already loaded (newest loaded {1})." -f $from.ToString("yyyy-MM-dd"), ([datetime]$w.Rows[0].NewestDay).ToString("yyyy-MM-dd"))
        }
        else {
            Write-Log "Nothing loaded yet: reading all history."
        }
    }

    # --- 3. Transactions ----------------------------------------------------------------
    $newest = (Read-Access -Conn $access -Sql "SELECT MAX([DateTime]) AS Newest, COUNT(*) AS N FROM TransAll").Rows[0]
    if ($newest.Newest -ne [DBNull]::Value) {
        $age = ((Get-Date) - [datetime]$newest.Newest).TotalDays
        Write-Log ("Access TransAll: {0:N0} rows, newest {1}." -f $newest.N, ([datetime]$newest.Newest).ToString("yyyy-MM-dd HH:mm"))
        if ($age -gt $StaleDays) {
            Write-Warning ("Newest pump transaction is {0:N0} days old: the pumps may not have been polled." -f [Math]::Floor($age))
        }
    }

    if ($from) {
        # 2026-12-10: also every row added since the last run, whatever its date. A delivery keyed into ProFuel with an
        # earlier date (back-dated) was never read when only the date window was used.
        $maxId = 0
        try { $mx = (Invoke-DataQuery -Conn $connection -Sql "SELECT ISNULL(MAX(AccessID), 0) AS M FROM dbo.FuelYardTrans;").Rows[0].M; if ($mx -isnot [DBNull]) { $maxId = [int]$mx } } catch { }
        $trans = Read-Access -Conn $access -Sql ("SELECT $TransColumns FROM TransAll WHERE [DateTime] >= ? OR [ID] > {0}" -f $maxId) -DateParam $from
        if ($maxId -gt 0) { Write-Log ("Also reading rows added since the last run (Access ID above {0}), whatever their date." -f $maxId) }
    }
    else {
        $trans = Read-Access -Conn $access -Sql "SELECT $TransColumns FROM TransAll"
    }
    $fixed = Repair-Dates $trans
    if ($fixed -gt 0) { Write-Log ("{0} invalid date value(s) blanked (before 1900)." -f $fixed) }
    Write-Log ("Transactions read: {0:N0}" -f $trans.Rows.Count)

    $res = $null
    if ($trans.Rows.Count -gt 0) {
        $cmd = $connection.CreateCommand(); $cmd.CommandText = "DELETE FROM dbo.FuelYardTransStage;"; [void]$cmd.ExecuteNonQuery()
        Write-Bulk -Conn $connection -Table "dbo.FuelYardTransStage" -Data $trans -Transaction $null
        $res = (Invoke-DataQuery -Conn $connection -Sql "EXEC dbo.usp_FuelYardTransLoad;").Rows[0]
        Write-Log ("Loaded: {0} new, {1} updated, {2} unchanged, {3} without a date (skipped), {4} repeated in the read." -f `
            $res.Inserted, $res.Updated, $res.Unchanged, $res.NoDate, $res.DupInFile)
        if ([int]$res.NoDate -gt 0) { Write-Warning ("{0} transaction(s) had no date and were skipped." -f $res.NoDate) }
        # the Access file is read every hour: one file row only when new pump transactions came in
        if ([int]$res.Inserted -gt 0) {
            # FeedRun: the transactions read this time (from the last day already loaded) and what became of each
            foreach ($tr in $trans.Rows) { Add-ImportDataDay $tr["TransDateTime"] }      # DataFrom / DataTo (2026-12-02)
            $pumpCounts = @{ Received = $trans.Rows.Count; Inserted = [int]$res.Inserted; Updated = [int]$res.Updated; Rejected = 0
                             Duplicate = ([int]$res.Unchanged + [int]$res.DupInFile); Skipped = [int]$res.NoDate }
            Write-FileLog -File $sourceItem -Result "Success" -Destination $sourceItem.FullName `
                -Detail ("pump transactions: {0} rows inserted, {1} updated, {2} duplicate" -f $res.Inserted, $res.Updated, $res.Unchanged) `
                -Counts $pumpCounts -StartedAt $RunStart -SourceType "Database"
        }
    }

    # --- 4. Match to the card file ---------------------------------------------------------
    $m = Invoke-DataQuery -Conn $connection -Sql "EXEC dbo.usp_FuelYardMatch;"
    $mt = @($m.Rows | ForEach-Object { "{0} {1}" -f $_.MatchStatus, $_.Pairs })
    Write-Log ("Matched to card rows: " + $(if ($mt.Count) { $mt -join ", " } else { "none yet" }))

    # --- 5. One fuel table: merge every source into dbo.FuelTransaction ------------------------
    $ft = Invoke-DataQuery -Conn $connection -Sql "EXEC dbo.usp_FuelTransactionRefresh;"
    Write-Log ("FuelTransaction: " + (@($ft.Rows | ForEach-Object { "{0} {1} ({2} counted)" -f $_.Source, $_.Rows, $_.Counted }) -join ", "))

    # --- Status, End Task (CooneyImport): FAILED / WARNING / OK from what was logged -------------
    $message = $(if ($res) { "Read {0}: {1} new, {2} updated." -f $trans.Rows.Count, $res.Inserted, $res.Updated }
                 else { "No transactions from {0} on." -f $(if ($from) { $from.ToString("yyyy-MM-dd") } else { "the start" }) })
    if ($stmt.Files -gt 0) { $message += " Stinson: statements {0} card + {1} bulk new; invoices {2} new; card file {3} new, {4} filled in, {5} differ; {6} failed." -f $stmt.CardNew, $stmt.BulkNew, $stmt.InvNew, $stmt.CheckNew, $stmt.CheckUpdated, $stmt.CheckDiffer, $stmt.Failed }
    if ($register.Files -gt 0) { $message += " Card register: {0} card(s) loaded, {1} failed." -f $register.Rows, $register.Failed }
    if ($cardLists.Files -gt 0) { $message += " Card lists: {0} new card(s), {1} changed, {2} failed." -f $cardLists.New, $cardLists.Changed, $cardLists.Failed }
    if ($ultra.Files -gt 0) { $message += " Ultramar: {0} new, {1} already loaded, {2} failed." -f $ultra.New, $ultra.Skipped, $ultra.Failed }
    if ($ultraAuth.Files -gt 0) { $message += " Ultramar authorizations: {0} new ({1} denied), {2} already loaded, {3} failed." -f $ultraAuth.New, $ultraAuth.Denied, $ultraAuth.Skipped, $ultraAuth.Failed }
    if ($ultraLog.Files -gt 0) { $message += " Ultramar transaction log: {0} new, {1} changed, {2} already loaded, {3} failed." -f $ultraLog.New, $ultraLog.Updated, $ultraLog.Skipped, $ultraLog.Failed }
    if ($ultraPrice.Files -gt 0) { $message += " Ultramar prices: {0} new, {1} changed, {2} already loaded, {3} failed." -f $ultraPrice.New, $ultraPrice.Updated, $ultraPrice.Skipped, $ultraPrice.Failed }
    if ($esso.Files -gt 0) { $message += " Esso: {0} new, {1} already loaded, {2} failed." -f $esso.New, $esso.Skipped, $esso.Failed }
    if ($essoInv.Files -gt 0) { $message += " Esso invoices: {0} new, {1} updated, {2} failed." -f $essoInv.New, $essoInv.Updated, $essoInv.Failed }
    if ($petro.Files -gt 0) { $message += " PetroPass: {0} new, {1} already loaded, {2} odometers filled, {3} priced, {4} failed." -f $petro.New, $petro.Skipped, $petro.Odometers, $petro.Priced, $petro.Failed }
    if ($petroDecl.Files -gt 0) { $message += " PetroPass refusals: {0} new, {1} already loaded, {2} failed." -f $petroDecl.New, $petroDecl.Skipped, $petroDecl.Failed }
    if ($petroAlert.Files -gt 0) { $message += " Petro-Canada card alerts: {0} new, {1} already loaded, {2} failed." -f $petroAlert.New, $petroAlert.Skipped, $petroAlert.Failed }
    if ($petroPrice.Files -gt 0) { $message += " Petro-Canada prices: {0} new, {1} changed, {2} already loaded, {3} failed." -f $petroPrice.New, $petroPrice.Updated, $petroPrice.Skipped, $petroPrice.Failed }
    if ($invoices.Files -gt 0) { $message += " Invoices: {0} new, {1} already loaded, {2} failed." -f $invoices.New, $invoices.Skipped, $invoices.Failed }
    if ($bills.Files -gt 0) { $message += " Payables log: {0} file(s) ({1} failed), {2} invoice lines." -f $bills.Files, $bills.Failed, $bills.Rows }
    if ($delivery.Files -gt 0) { $message += " Yard Fuel workbook(s): {0} ({1} failed), {2} delivery rows." -f $delivery.Files, $delivery.Failed, $delivery.Rows }
    $exitCode = Complete-ImportTask -Message $message -FileName $sourceItem.Name -FileDate $sourceItem.LastWriteTime -FileCount 1
}
catch {
    $exitCode = Stop-ImportTaskFailed $_ -FileName $(if ($sourceItem) { $sourceItem.Name } else { $null })
}
finally {
    if ($access) { try { $access.Close(); $access.Dispose() } catch { } }
    [System.Data.OleDb.OleDbConnection]::ReleaseObjectPool()
    if ($workFile -and (Test-Path $workFile)) { try { Remove-Item $workFile -Force } catch { } }
    if ($connection) { try { $connection.Close() } catch { } }
    Close-ImportTask
}

exit $exitCode
