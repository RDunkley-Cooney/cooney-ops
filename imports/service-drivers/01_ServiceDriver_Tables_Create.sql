/*
    Driver service (contract driver) invoices. Run on CnySQL1 in DBA.
    Safe to re-run: each table is only created if missing (never drops data);
    grants are re-applied.

    Filled by Import-ServiceDriverInvoice.ps1 (Task 21) from the invoice PDFs
    (first: Under The Leaf Transport Business Solutions, invoice AR110).

      dbo.ServiceDriverInvoice  one row per invoice (header and totals)
      dbo.ServiceDriverShift    one row per driver per day on the invoice
      dbo.ServiceDriverMap      invoice driver name -> TMW driver ID and
                                PeopleNet driver ID. Filled in by hand; the
                                import adds any new name with blank IDs.
    vServiceDriverShiftCheck (script 03) ties the shifts to orders and GPS.

    Times on the invoice are local. A shift whose end is not after its start
    is taken to end the next day (Overnight = 1).
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.ServiceDriverInvoice', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.ServiceDriverInvoice (
        InvoiceID           int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_ServiceDriverInvoice PRIMARY KEY,
        Vendor              varchar(50)     NOT NULL,       -- e.g. UNDER THE LEAF
        VendorName          varchar(100)    NULL,           -- as printed on the invoice
        InvoiceNumber       varchar(20)     NOT NULL,
        InvoiceDate         date            NULL,
        DueDate             date            NULL,
        Terms               varchar(50)     NULL,
        PeriodStart         date            NULL,           -- first / last work date on the invoice
        PeriodEnd           date            NULL,
        ShiftCount          int             NULL,
        TotalHours          decimal(8, 2)   NULL,           -- 461:30:00 -> 461.50
        ShiftHours          decimal(8, 2)   NULL,           -- sum of the shift lines
        AdjustmentHours     decimal(8, 2)   NULL,           -- TotalHours - ShiftHours (hours not on a shift line)
        Bonus               decimal(12, 2)  NULL,
        BonusInAmount       bit             NULL,           -- 1 = bonus inside Total Amount, 0 = added after HST
        OtherCharges        decimal(12, 2)  NULL,           -- $ on note lines: expenses, training, orientation
        Amount              decimal(12, 2)  NULL,           -- "Total Amount" before HST
        HourlyRate          decimal(8, 2)   NULL,           -- (Amount - OtherCharges - bonus in Amount) / TotalHours
        HST                 decimal(12, 2)  NULL,
        Total               decimal(12, 2)  NULL,
        Notes               varchar(1000)   NULL,           -- note lines, joined with " | "
        SourceFile          varchar(260)    NULL,
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_ServiceDriverInvoice_Import DEFAULT GETDATE(),
        CONSTRAINT UQ_ServiceDriverInvoice UNIQUE (Vendor, InvoiceNumber)
    );
END
GO

IF OBJECT_ID('dbo.ServiceDriverShift', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.ServiceDriverShift (
        ShiftID             int IDENTITY(1, 1) NOT NULL CONSTRAINT PK_ServiceDriverShift PRIMARY KEY,
        InvoiceID           int             NOT NULL CONSTRAINT FK_ServiceDriverShift_Invoice
                                                REFERENCES dbo.ServiceDriverInvoice (InvoiceID),
        Vendor              varchar(50)     NOT NULL,
        InvoiceNumber       varchar(20)     NOT NULL,
        LineNumber          int             NOT NULL,       -- order on the invoice, from 1
        WorkDate            date            NOT NULL,
        DriverName          varchar(50)     NOT NULL,       -- as on the invoice, upper case
        ShiftStart          datetime        NOT NULL,
        ShiftEnd            datetime        NOT NULL,
        Overnight           bit             NOT NULL CONSTRAINT DF_ServiceDriverShift_Overnight DEFAULT 0,
        Hours               decimal(6, 2)   NOT NULL,       -- invoiced hours (12:45:00 -> 12.75)
        HoursCalculated     decimal(6, 2)   NULL,           -- end - start
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_ServiceDriverShift_Import DEFAULT GETDATE()
    );

    CREATE INDEX IX_ServiceDriverShift_Driver_Date ON dbo.ServiceDriverShift (DriverName, WorkDate);
    CREATE INDEX IX_ServiceDriverShift_Invoice     ON dbo.ServiceDriverShift (InvoiceID);
END
GO

IF OBJECT_ID('dbo.ServiceDriverMap', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.ServiceDriverMap (
        Vendor              varchar(50)     NOT NULL,
        DriverName          varchar(50)     NOT NULL,       -- as on the invoice, upper case
        FullName            varchar(100)    NULL,
        TMWDriverID         varchar(20)     NULL,           -- manpowerprofile.mpp_id (OrdersReporting Pickup / Delivery DriverID)
        PNetDriverID        varchar(6)      NULL,           -- PNetGPSData.DriverIDAlpha
        Active              bit             NOT NULL CONSTRAINT DF_ServiceDriverMap_Active DEFAULT 1,
        Notes               varchar(200)    NULL,
        AddedAt             datetime        NOT NULL CONSTRAINT DF_ServiceDriverMap_Added DEFAULT GETDATE(),
        CONSTRAINT PK_ServiceDriverMap PRIMARY KEY (Vendor, DriverName)
    );
END
GO

-- import_svc: load invoices and shifts; add new driver names to the map.
-- SELECT is needed for the duplicate-invoice check and the map lookup.
GRANT SELECT, INSERT ON dbo.ServiceDriverInvoice TO [import_svc];
GRANT SELECT, INSERT ON dbo.ServiceDriverShift   TO [import_svc];
GRANT SELECT, INSERT ON dbo.ServiceDriverMap     TO [import_svc];
GO

IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
    EXEC (N'GRANT SELECT ON dbo.ServiceDriverInvoice TO [report_ro]; GRANT SELECT ON dbo.ServiceDriverShift TO [report_ro]; GRANT SELECT ON dbo.ServiceDriverMap TO [report_ro];');
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
    EXEC (N'GRANT SELECT ON dbo.ServiceDriverInvoice TO [reporting_svc]; GRANT SELECT ON dbo.ServiceDriverShift TO [reporting_svc]; GRANT SELECT ON dbo.ServiceDriverMap TO [reporting_svc];');
GO

SELECT name, create_date FROM sys.tables
WHERE name IN ('ServiceDriverInvoice', 'ServiceDriverShift', 'ServiceDriverMap');
GO

/*  Once the drivers are known, fill in their IDs, e.g.:
    UPDATE dbo.ServiceDriverMap
    SET FullName = 'Qasim ...', TMWDriverID = 'QASIM', PNetDriverID = '1234'
    WHERE Vendor = 'UNDER THE LEAF' AND DriverName = 'QASIM';
*/
