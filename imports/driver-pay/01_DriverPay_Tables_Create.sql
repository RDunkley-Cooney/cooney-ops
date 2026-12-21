/*
    01_DriverPay_Tables_Create.sql   (2026-11-08)
    Company driver (tank) payroll, checked against the Paymate payroll journal.
    Run on CnySQL1 in DBA. Safe to re-run: tables are only created if missing
    (never drops data); seed rows only added if missing; grants re-applied.

    Two sources for the same pay period:
      1. The payroll WORKBOOKS (what we calculated):
           U_Tank_DRI_<Month>_<D>_<YYYY>.xlsx   "Drivers" sheet (daily rows, East and West
                                                sections) + "Dr Summary" (totals and $)
           U_TANK_WEST_<Month>_<D>_<YYYY>.xlsx  "wk1" / "wk2" (one row per driver, a column
                                                group per day) + "summary"
      2. The Paymate PAYROLL JOURNAL PDF (what was actually paid, after deductions):
           TANK-<MM>-<DD>-<YY>-ppe.pdf          one block per employee, all departments
                                                (001 Main, BROKERS, TKEAST, TKWEST)

      dbo.DriverPaySettlement    workbook: one row per driver per pay period (quantities, $ totals)
      dbo.DriverPayDay           workbook: one row per driver per day worked (hours, miles, unloads ...)
      dbo.DriverPayItem          workbook: each pay line as Paymate names it (Hours, Stat,
                                 TK Ld Mls, TK Unld, Sickdays, BONUS, Vac Paid ...): qty x rate = $
      dbo.PayrollJournal         journal: one row per employee per pay period (totals, net pay)
      dbo.PayrollJournalLine     journal: every line (earnings, deductions, employer amounts, memo)
      dbo.PayrollEmployeeXref    Paymate employee code <-> the name on the workbook (names differ:
                                 "BOLDRICK, TED" = "BOLDRICK, THEODORE"), broker unit, TMW driver
      dbo.DriverPayCodeMap       workbook column -> Paymate pay code (seeded below; edit, don't recode)
    Script 02 adds the check views (vDriverPayCheck, vDriverPayItemCheck).

    Amounts as on the sheet / journal, rounded to the cent. Deductions positive.
    This is payroll data: report_ro / reporting_svc get SELECT, same as broker pay.
*/
USE [DBA];
GO

/* ---- Workbook: driver per pay period -------------------------------------------- */
IF OBJECT_ID('dbo.DriverPaySettlement', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.DriverPaySettlement (
        SettlementID        int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_DriverPaySettlement PRIMARY KEY,
        PayPeriodEnd        date            NOT NULL,       -- "Pay End" / wk1 week end
        PayDate             date            NULL,           -- "Pay Date" (pay end + 11)
        Workbook            varchar(10)     NOT NULL,       -- DRI / WEST (which workbook layout)
        Division            varchar(10)     NULL,           -- EAST / WEST (section on the sheet)
        DriverName          varchar(100)    NOT NULL,       -- as on the workbook ("ABBOTT,JOHN")
        UnionLocal          varchar(10)     NULL,           -- 91 / 931 / 938 / 879
        SeniorityDate       date            NULL,
        RateNote            varchar(20)     NULL,           -- LH / P/T (Dr Summary column B, second row)
        HourlyRate          decimal(10, 4)  NULL,
        -- quantities for the period
        Hours               decimal(9, 2)   NULL,
        TrainingHours       decimal(9, 2)   NULL,
        StatHours           decimal(9, 2)   NULL,
        OvertimeHours       decimal(9, 2)   NULL,           -- WEST: hours over 60 a week (paid at half rate on top)
        CdnMiles            decimal(10, 1)  NULL,           -- DRI: LD + MT;  WEST: Tank miles
        CdnLoadedMiles      decimal(10, 1)  NULL,
        CdnEmptyMiles       decimal(10, 1)  NULL,
        UsMiles             decimal(10, 1)  NULL,
        UsLoadedMiles       decimal(10, 1)  NULL,
        UsEmptyMiles        decimal(10, 1)  NULL,
        BTrainMiles         decimal(10, 1)  NULL,           -- WEST: Tank B/T miles
        TankUnloads         decimal(9, 2)   NULL,
        BorderCrossings     decimal(9, 2)   NULL,
        TruckWashDays       decimal(9, 2)   NULL,
        WeekendUnder6       decimal(9, 2)   NULL,           -- Wkend-6hr days
        WeekendOver6        decimal(9, 2)   NULL,           -- Wkend+6hr days
        MileHours           decimal(9, 2)   NULL,           -- miles / 50 (EI hours for mileage)
        EIHours             decimal(9, 2)   NULL,
        -- money
        Gross               decimal(12, 2)  NULL,           -- before vacation and additions
        VacationPay         decimal(12, 2)  NULL,           -- Vacation / A/V paid this period
        Additions           decimal(12, 2)  NULL,           -- sick / personal days, bonuses, adjustments (detail in DriverPayItem)
        AdditionsNote       varchar(200)    NULL,           -- "1 x Sick Day & Hire Bonus #2"
        Deductions          decimal(12, 2)  NULL,
        PettyCash           decimal(12, 2)  NULL,           -- paid outside payroll (scale tickets ...); not in TotalPay
        TotalPay            decimal(12, 2)  NULL,           -- = journal "Total payments"
        DayRows             int             NULL,
        SourceFile          varchar(260)    NULL,
        SheetName           varchar(50)     NULL,
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_DriverPaySettlement_Import DEFAULT GETDATE(),
        CONSTRAINT UQ_DriverPaySettlement UNIQUE (PayPeriodEnd, Workbook, DriverName)
    );
    CREATE INDEX IX_DriverPaySettlement_Driver ON dbo.DriverPaySettlement (DriverName, PayPeriodEnd);
END
GO

/* ---- Workbook: driver per day ------------------------------------------------------ */
IF OBJECT_ID('dbo.DriverPayDay', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.DriverPayDay (
        DayID               int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_DriverPayDay PRIMARY KEY,
        SettlementID        int             NOT NULL CONSTRAINT FK_DriverPayDay_Settlement
                                                REFERENCES dbo.DriverPaySettlement (SettlementID),
        PayPeriodEnd        date            NOT NULL,
        DriverName          varchar(100)    NOT NULL,
        WorkDate            date            NOT NULL,
        Hours               decimal(9, 2)   NULL,
        TrainingHours       decimal(9, 2)   NULL,
        StatHours           decimal(9, 2)   NULL,
        CdnMiles            decimal(10, 1)  NULL,
        CdnLoadedMiles      decimal(10, 1)  NULL,
        CdnEmptyMiles       decimal(10, 1)  NULL,
        UsMiles             decimal(10, 1)  NULL,
        UsLoadedMiles       decimal(10, 1)  NULL,
        UsEmptyMiles        decimal(10, 1)  NULL,
        BTrainMiles         decimal(10, 1)  NULL,
        TankUnloads         decimal(9, 2)   NULL,
        BorderCrossings     decimal(9, 2)   NULL,
        TruckWash           decimal(9, 2)   NULL,
        WeekendUnder6       decimal(9, 2)   NULL,
        WeekendOver6        decimal(9, 2)   NULL,
        Note                varchar(100)    NULL,           -- DRI column P ("Sept 21-29")
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_DriverPayDay_Import DEFAULT GETDATE(),
        CONSTRAINT UQ_DriverPayDay UNIQUE (SettlementID, WorkDate)
    );
    CREATE INDEX IX_DriverPayDay_Driver_Date ON dbo.DriverPayDay (DriverName, WorkDate);
END
GO

/* ---- Workbook: pay lines in Paymate's terms ---------------------------------------- */
IF OBJECT_ID('dbo.DriverPayItem', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.DriverPayItem (
        ItemID              int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_DriverPayItem PRIMARY KEY,
        SettlementID        int             NOT NULL CONSTRAINT FK_DriverPayItem_Settlement
                                                REFERENCES dbo.DriverPaySettlement (SettlementID),
        PayPeriodEnd        date            NOT NULL,
        DriverName          varchar(100)    NOT NULL,
        PayCode             varchar(30)     NOT NULL,       -- Paymate code: Hours, Stat, TK Ld Mls, Vac Paid, Sickdays ...
        SheetColumn         varchar(40)     NULL,           -- where it came from ("LD Mls (CDN)", "Additions")
        Quantity            decimal(12, 4)  NULL,
        Rate                decimal(10, 4)  NULL,           -- from the sheet's formula / rate column
        Amount              decimal(12, 2)  NULL,
        Note                varchar(200)    NULL,
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_DriverPayItem_Import DEFAULT GETDATE()
    );
    CREATE INDEX IX_DriverPayItem_Settlement ON dbo.DriverPayItem (SettlementID, PayCode);
END
GO

/* ---- Journal: employee per pay period --------------------------------------------- */
IF OBJECT_ID('dbo.PayrollJournal', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PayrollJournal (
        JournalID           int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_PayrollJournal PRIMARY KEY,
        PayPeriodNo         int             NULL,           -- "Pay period: 22"
        PeriodStart         date            NOT NULL,       -- "(11 Oct 2026
        PeriodEnd           date            NOT NULL,       --   to 24 Oct 2026)"  = workbook PayPeriodEnd
        PaymentDate         date            NULL,
        PayGroup            varchar(20)     NULL,           -- BI-WEEKLY
        EmpCode             varchar(20)     NOT NULL,       -- 1390, GOW001, DUNROD
        EmployeeName        varchar(100)    NOT NULL,
        Dept                varchar(20)     NULL,           -- 001 / BROKERS / TKEAST / TKWEST
        EIGroup             varchar(20)     NULL,
        TotalPayments       decimal(12, 2)  NULL,
        TotalDeductions     decimal(12, 2)  NULL,
        NetPay              decimal(12, 2)  NULL,
        Insurable           decimal(12, 2)  NULL,
        EIHours             decimal(9, 2)   NULL,
        VacAccrued          decimal(12, 2)  NULL,
        VacPaid             decimal(12, 2)  NULL,
        VacOwed             decimal(12, 2)  NULL,
        SourceFile          varchar(260)    NULL,
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_PayrollJournal_Import DEFAULT GETDATE(),
        CONSTRAINT UQ_PayrollJournal UNIQUE (PeriodEnd, EmpCode)
    );
    CREATE INDEX IX_PayrollJournal_Dept ON dbo.PayrollJournal (Dept, PeriodEnd);
END
GO

IF OBJECT_ID('dbo.PayrollJournalLine', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PayrollJournalLine (
        LineID              int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_PayrollJournalLine PRIMARY KEY,
        JournalID           int             NOT NULL CONSTRAINT FK_PayrollJournalLine_Journal
                                                REFERENCES dbo.PayrollJournal (JournalID),
        PeriodEnd           date            NOT NULL,
        EmpCode             varchar(20)     NOT NULL,
        Side                varchar(10)     NOT NULL,       -- Earning / Deduction / Employer / Memo
        Code                varchar(30)     NOT NULL,       -- "TK Ld Mls", "Union Dues", "CPP (ER)", "Vac Owed"
        Quantity            decimal(12, 4)  NULL,           -- "(1812.0000 Miles @ $0.6000)"
        Unit                varchar(10)     NULL,
        Rate                decimal(10, 4)  NULL,
        Amount              decimal(12, 2)  NULL,
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_PayrollJournalLine_Import DEFAULT GETDATE()
    );
    CREATE INDEX IX_PayrollJournalLine_Journal ON dbo.PayrollJournalLine (JournalID, Side, Code);
    CREATE INDEX IX_PayrollJournalLine_Code    ON dbo.PayrollJournalLine (Code, PeriodEnd);
END
GO

/* ---- Who is who ------------------------------------------------------------------- */
IF OBJECT_ID('dbo.PayrollEmployeeXref', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PayrollEmployeeXref (
        EmpCode             varchar(20)     NOT NULL CONSTRAINT PK_PayrollEmployeeXref PRIMARY KEY,
        EmployeeName        varchar(100)    NOT NULL,       -- as in Paymate
        Dept                varchar(20)     NULL,
        Workbook            varchar(10)     NULL,           -- DRI / WEST (company drivers)
        WorkbookName        varchar(100)    NULL,           -- the name on that workbook
        BrokerUnit          varchar(10)     NULL,           -- owner-operators: BrokerPaySettlement.Unit
        TMWDriverID         varchar(20)     NULL,
        MatchMethod         varchar(10)     NULL,           -- Exact / Close / Manual (the import never overwrites Manual)
        Active              bit             NOT NULL CONSTRAINT DF_PayrollEmployeeXref_Active DEFAULT 1,
        Notes               varchar(200)    NULL,
        UpdatedAt           datetime        NOT NULL CONSTRAINT DF_PayrollEmployeeXref_Upd DEFAULT GETDATE()
    );
    CREATE UNIQUE INDEX UX_PayrollEmployeeXref_Workbook ON dbo.PayrollEmployeeXref (Workbook, WorkbookName)
        WHERE WorkbookName IS NOT NULL;
END
GO

/* ---- Workbook column -> Paymate code ---------------------------------------------- */
IF OBJECT_ID('dbo.DriverPayCodeMap', 'U') IS NULL
    CREATE TABLE dbo.DriverPayCodeMap (
        Workbook            varchar(10)     NOT NULL,
        SheetColumn         varchar(40)     NOT NULL,       -- heading on the summary sheet, or a word in the Additions note
        PayCode             varchar(30)     NOT NULL,
        Notes               varchar(200)    NULL,
        CONSTRAINT PK_DriverPayCodeMap PRIMARY KEY (Workbook, SheetColumn)
    );
GO
-- Seed from the October 24, 2026 period (workbook column = journal code, checked line by line).
INSERT INTO dbo.DriverPayCodeMap (Workbook, SheetColumn, PayCode, Notes)
SELECT v.Workbook, v.SheetColumn, v.PayCode, v.Notes
FROM (VALUES
    ('DRI',  'Hours',          'Hours',      NULL),
    ('DRI',  'Training',       'Hr-Train',   'Paymate code confirmed on the Jan 3, 2026 journal'),
    ('DRI',  'Stat',           'Stat',       NULL),
    ('DRI',  'LD Mls (CDN)',   'TK Ld Mls',  NULL),
    ('DRI',  'MT Mls (CDN)',   'TK MT Mls',  NULL),
    ('DRI',  'LD Mls (US)',    'TK LD US',   NULL),
    ('DRI',  'MT Mls (US)',    'TK MT US',   NULL),
    ('DRI',  'Tank Unload',    'TK Unld',    NULL),
    ('DRI',  'Border Cr',      'Border Cr',  NULL),
    ('DRI',  'TrWash-Day',     'TrWash',     'none in the first period: confirm the Paymate code'),
    ('DRI',  'Wkend-6hr',      'Wkend-6-DR', NULL),
    ('DRI',  'Wkend+6hr',      'Wkend+6-DR', NULL),
    ('DRI',  'Vacation',       'Vac Paid',   NULL),
    ('DRI',  'Sick Day',       'Sickdays',   'Additions note "n x Sick Day": n x 11 hours at the hourly rate'),
    ('DRI',  'Personal Day',   'PerDay',     'Additions note "n x Personal Day": n x 11 hours'),
    ('DRI',  'Bonus',          'BONUS',      'Additions note "Hire Bonus", "Road Test" ...'),
    ('DRI',  'Road Test',      'BONUS',      NULL),
    ('DRI',  'Other',          'Payroll Ad', 'what is left of Additions after the items above'),
    ('WEST', 'Hours',          'Hours',      NULL),
    ('WEST', 'Stat',           'Stat',       NULL),
    ('WEST', 'Overtime',       'Overtime',   'hours over 60 a week at half the hourly rate'),
    ('WEST', 'Tank Miles',     'TK Ld Mls',  'no West mileage in the first period: confirm the Paymate code'),
    ('WEST', 'Tank B/T Miles', 'TK BT Mls',  'none in the first period: confirm the Paymate code'),
    ('WEST', 'US Miles',       'TK LD US',   'none in the first period: confirm the Paymate code'),
    ('WEST', 'A/V',            'Vac Paid',   NULL),
    ('WEST', 'Sick Day',       'Sickdays',   NULL),
    ('WEST', 'Personal Day',   'PerDay',     NULL),
    ('WEST', 'Bonus',          'BONUS',      NULL),
    ('WEST', 'Other',          'Payroll Ad', NULL)
) AS v (Workbook, SheetColumn, PayCode, Notes)
WHERE NOT EXISTS (SELECT 1 FROM dbo.DriverPayCodeMap m WHERE m.Workbook = v.Workbook AND m.SheetColumn = v.SheetColumn);
GO

/* ---- Grants (same pattern as broker pay) ------------------------------------------ */
GRANT SELECT, INSERT ON dbo.DriverPaySettlement TO [import_svc];
GRANT SELECT, INSERT ON dbo.DriverPayDay        TO [import_svc];
GRANT SELECT, INSERT ON dbo.DriverPayItem       TO [import_svc];
GRANT SELECT, INSERT ON dbo.PayrollJournal      TO [import_svc];
GRANT SELECT, INSERT ON dbo.PayrollJournalLine  TO [import_svc];
GRANT SELECT, INSERT, UPDATE ON dbo.PayrollEmployeeXref TO [import_svc];   -- adds new employees and exact name matches
GRANT SELECT ON dbo.DriverPayCodeMap            TO [import_svc];
GO
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.DriverPaySettlement TO [report_ro]; GRANT SELECT ON dbo.DriverPayDay TO [report_ro];
            GRANT SELECT ON dbo.DriverPayItem TO [report_ro]; GRANT SELECT ON dbo.PayrollJournal TO [report_ro];
            GRANT SELECT ON dbo.PayrollJournalLine TO [report_ro]; GRANT SELECT ON dbo.PayrollEmployeeXref TO [report_ro];
            GRANT SELECT ON dbo.DriverPayCodeMap TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.DriverPaySettlement TO [reporting_svc]; GRANT SELECT ON dbo.DriverPayDay TO [reporting_svc];
            GRANT SELECT ON dbo.DriverPayItem TO [reporting_svc]; GRANT SELECT ON dbo.PayrollJournal TO [reporting_svc];
            GRANT SELECT ON dbo.PayrollJournalLine TO [reporting_svc]; GRANT SELECT ON dbo.PayrollEmployeeXref TO [reporting_svc];
            GRANT SELECT ON dbo.DriverPayCodeMap TO [reporting_svc];');
GO

SELECT name, create_date FROM sys.tables
WHERE name IN ('DriverPaySettlement', 'DriverPayDay', 'DriverPayItem', 'PayrollJournal',
               'PayrollJournalLine', 'PayrollEmployeeXref', 'DriverPayCodeMap')
ORDER BY name;
GO
