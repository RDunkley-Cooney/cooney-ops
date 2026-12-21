/*
    PTO fuel rebate (Holly Transportation Services) -- tables, save procedures,
    check view and the intranet upload login. Run on CnySQL1 in DBA.
    SQL Server 2008-compatible (drop / create, no CREATE OR ALTER).

    Loaded from the intranet page portal/pto-rebate/ (Task 24, ImportPTORebate):
      Rebate_per_unit_per_Month.xlsx  -> dbo.PTORebateMonthly (one row per unit per month)
      Client_Status.xlsx (top table)  -> dbo.PTORebateClaim   (one row per claim period)

    Both files are cumulative (every sheet / every claim period each time), so a
    re-upload updates what changed and leaves the rest alone. Nothing is ever
    deleted by the upload.

    Safe to re-run: tables are only created if missing; procs, view and grants
    are recreated. Set the pto_upload password below before the first run.
*/

USE [DBA];
GO

-- ---------------------------------------------------------------------------
-- Tables
-- ---------------------------------------------------------------------------

IF OBJECT_ID('dbo.PTORebateMonthly', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PTORebateMonthly (
        PTORebateID         int IDENTITY(1,1) NOT NULL CONSTRAINT PK_PTORebateMonthly PRIMARY KEY,
        Unit                varchar(10)     NOT NULL,       -- as on the sheet: 160, 1801, 2551
        RebateMonth         date            NOT NULL,       -- 1st of the month
        Rebate              decimal(14,6)   NOT NULL,       -- $; the sheet keeps full precision, the claim rounds the total
        ClaimPeriodStart    date            NULL,           -- the sheet's claim period (from the sheet name)
        ClaimPeriodEnd      date            NULL,
        SheetName           varchar(50)     NULL,           -- "January to June, 2026"
        SourceFile          varchar(260)    NULL,
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_PTORebateMonthly_Import DEFAULT (GETDATE()),
        UpdatedDateTime     datetime        NULL            -- set when a later upload changed the amount
    );
    CREATE UNIQUE INDEX UQ_PTORebateMonthly_UnitMonth ON dbo.PTORebateMonthly (Unit, RebateMonth);
    CREATE INDEX IX_PTORebateMonthly_Month ON dbo.PTORebateMonthly (RebateMonth) INCLUDE (Unit, Rebate);
END
GO

IF OBJECT_ID('dbo.PTORebateClaim', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PTORebateClaim (
        ClaimID             int IDENTITY(1,1) NOT NULL CONSTRAINT PK_PTORebateClaim PRIMARY KEY,
        PeriodStart         date            NOT NULL,       -- "Submission Date Range" from
        PeriodEnd           date            NOT NULL,       -- ... to
        ClaimType           varchar(50)     NOT NULL,       -- PTO Diesel
        Status              varchar(10)     NOT NULL,       -- Pending / Received
        PendingAmount       decimal(12,2)   NULL,
        ReceivedAmount      decimal(12,2)   NULL,
        StatusUpdatedOn     date            NULL,           -- the sheet's "Updated On:" date
        SourceFile          varchar(260)    NULL,
        ImportDateTime      datetime        NOT NULL CONSTRAINT DF_PTORebateClaim_Import DEFAULT (GETDATE()),
        UpdatedDateTime     datetime        NULL            -- set when a later upload changed status or amount
    );
    CREATE UNIQUE INDEX UQ_PTORebateClaim_Period ON dbo.PTORebateClaim (PeriodStart, PeriodEnd, ClaimType);
END
GO

-- ---------------------------------------------------------------------------
-- Save procedures (the upload page calls these one row at a time inside one
-- transaction). Each returns one row: Action = Inserted / Updated / Unchanged
-- (/ Older for a claim), plus the old values for the log.
-- ---------------------------------------------------------------------------

IF OBJECT_ID('dbo.usp_PTORebate_Save', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_PTORebate_Save;
GO
CREATE PROCEDURE dbo.usp_PTORebate_Save
    @Unit               varchar(10),
    @RebateMonth        date,
    @Rebate             decimal(14,6),
    @ClaimPeriodStart   date = NULL,
    @ClaimPeriodEnd     date = NULL,
    @SheetName          varchar(50) = NULL,
    @SourceFile         varchar(260) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Old decimal(14,6), @Month date;
    SET @Month = DATEADD(month, DATEDIFF(month, 0, @RebateMonth), 0);

    SELECT @Old = Rebate FROM dbo.PTORebateMonthly WITH (UPDLOCK, HOLDLOCK)
    WHERE Unit = @Unit AND RebateMonth = @Month;

    IF @@ROWCOUNT = 0
    BEGIN
        INSERT INTO dbo.PTORebateMonthly (Unit, RebateMonth, Rebate, ClaimPeriodStart, ClaimPeriodEnd, SheetName, SourceFile)
        VALUES (@Unit, @Month, @Rebate, @ClaimPeriodStart, @ClaimPeriodEnd, @SheetName, @SourceFile);
        SELECT 'Inserted' AS Action, CAST(NULL AS decimal(14,6)) AS OldRebate;
    END
    ELSE IF ABS(@Old - @Rebate) > 0.000001
    BEGIN
        UPDATE dbo.PTORebateMonthly
        SET Rebate = @Rebate, ClaimPeriodStart = @ClaimPeriodStart, ClaimPeriodEnd = @ClaimPeriodEnd,
            SheetName = @SheetName, SourceFile = @SourceFile, UpdatedDateTime = GETDATE()
        WHERE Unit = @Unit AND RebateMonth = @Month;
        SELECT 'Updated' AS Action, @Old AS OldRebate;
    END
    ELSE
        SELECT 'Unchanged' AS Action, @Old AS OldRebate;
END
GO

IF OBJECT_ID('dbo.usp_PTORebateClaim_Save', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_PTORebateClaim_Save;
GO
CREATE PROCEDURE dbo.usp_PTORebateClaim_Save
    @PeriodStart        date,
    @PeriodEnd          date,
    @ClaimType          varchar(50),
    @Status             varchar(10),
    @PendingAmount      decimal(12,2) = NULL,
    @ReceivedAmount     decimal(12,2) = NULL,
    @StatusUpdatedOn    date = NULL,
    @SourceFile         varchar(260) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @OldStatus varchar(10), @OldPending decimal(12,2), @OldReceived decimal(12,2), @OldUpdatedOn date;

    SELECT @OldStatus = Status, @OldPending = PendingAmount, @OldReceived = ReceivedAmount, @OldUpdatedOn = StatusUpdatedOn
    FROM dbo.PTORebateClaim WITH (UPDLOCK, HOLDLOCK)
    WHERE PeriodStart = @PeriodStart AND PeriodEnd = @PeriodEnd AND ClaimType = @ClaimType;

    IF @@ROWCOUNT = 0
    BEGIN
        INSERT INTO dbo.PTORebateClaim (PeriodStart, PeriodEnd, ClaimType, Status, PendingAmount, ReceivedAmount, StatusUpdatedOn, SourceFile)
        VALUES (@PeriodStart, @PeriodEnd, @ClaimType, @Status, @PendingAmount, @ReceivedAmount, @StatusUpdatedOn, @SourceFile);
        SELECT 'Inserted' AS Action, CAST(NULL AS varchar(10)) AS OldStatus, CAST(NULL AS decimal(12,2)) AS OldPending,
               CAST(NULL AS decimal(12,2)) AS OldReceived, CAST(NULL AS date) AS OldUpdatedOn;
        RETURN;
    END

    -- An older status sheet never overwrites a newer one
    IF @OldUpdatedOn IS NOT NULL AND @StatusUpdatedOn IS NOT NULL AND @StatusUpdatedOn < @OldUpdatedOn
    BEGIN
        SELECT 'Older' AS Action, @OldStatus AS OldStatus, @OldPending AS OldPending, @OldReceived AS OldReceived, @OldUpdatedOn AS OldUpdatedOn;
        RETURN;
    END

    IF @OldStatus <> @Status
       OR ISNULL(@OldPending, -1) <> ISNULL(@PendingAmount, -1)
       OR ISNULL(@OldReceived, -1) <> ISNULL(@ReceivedAmount, -1)
    BEGIN
        UPDATE dbo.PTORebateClaim
        SET Status = @Status, PendingAmount = @PendingAmount, ReceivedAmount = @ReceivedAmount,
            StatusUpdatedOn = @StatusUpdatedOn, SourceFile = @SourceFile, UpdatedDateTime = GETDATE()
        WHERE PeriodStart = @PeriodStart AND PeriodEnd = @PeriodEnd AND ClaimType = @ClaimType;
        SELECT 'Updated' AS Action, @OldStatus AS OldStatus, @OldPending AS OldPending, @OldReceived AS OldReceived, @OldUpdatedOn AS OldUpdatedOn;
    END
    ELSE
    BEGIN
        -- Same figures: just record the newer "Updated On" date
        IF @StatusUpdatedOn IS NOT NULL AND (@OldUpdatedOn IS NULL OR @StatusUpdatedOn > @OldUpdatedOn)
            UPDATE dbo.PTORebateClaim SET StatusUpdatedOn = @StatusUpdatedOn, SourceFile = @SourceFile
            WHERE PeriodStart = @PeriodStart AND PeriodEnd = @PeriodEnd AND ClaimType = @ClaimType;
        SELECT 'Unchanged' AS Action, @OldStatus AS OldStatus, @OldPending AS OldPending, @OldReceived AS OldReceived, @OldUpdatedOn AS OldUpdatedOn;
    END
END
GO

-- ---------------------------------------------------------------------------
-- Check view: each claim against the unit detail for its period
-- ---------------------------------------------------------------------------

IF OBJECT_ID('dbo.vPTORebateClaimCheck', 'V') IS NOT NULL DROP VIEW dbo.vPTORebateClaimCheck;
GO
CREATE VIEW dbo.vPTORebateClaimCheck
AS
SELECT
    C.ClaimID,
    C.PeriodStart                               AS [Period Start],
    C.PeriodEnd                                 AS [Period End],
    C.ClaimType                                 AS [Claim Type],
    C.Status,
    C.PendingAmount                             AS [Pending],
    C.ReceivedAmount                            AS [Received],
    ISNULL(C.ReceivedAmount, C.PendingAmount)   AS [Claim Amount],
    C.StatusUpdatedOn                           AS [Status Updated On],
    D.Units,
    D.UnitMonths                                AS [Unit Months],
    CAST(ROUND(D.RebateTotal, 2) AS decimal(12,2)) AS [Unit Detail Total],
    CAST(ROUND(D.RebateTotal, 2) AS decimal(12,2)) - ISNULL(C.ReceivedAmount, C.PendingAmount) AS [Difference],
    CASE
        WHEN D.UnitMonths IS NULL THEN 'No unit detail'
        WHEN ISNULL(C.ReceivedAmount, C.PendingAmount) IS NULL THEN 'No claim amount'
        WHEN ABS(ROUND(D.RebateTotal, 2) - ISNULL(C.ReceivedAmount, C.PendingAmount)) <= 0.05 THEN 'OK'
        ELSE 'Different'
    END                                         AS [Check Status]
FROM dbo.PTORebateClaim C
OUTER APPLY (
    SELECT COUNT(DISTINCT M.Unit) AS Units, COUNT(*) AS UnitMonths, SUM(M.Rebate) AS RebateTotal
    FROM dbo.PTORebateMonthly M
    WHERE M.RebateMonth BETWEEN C.PeriodStart AND C.PeriodEnd
    HAVING COUNT(*) > 0
) AS D;
GO

-- ---------------------------------------------------------------------------
-- Logins and grants
-- pto_upload: the intranet upload page. EXECUTE on the save procs and the Task
-- logging procs, SELECT on the two tables and the view (for the page). No
-- direct INSERT / UPDATE / DELETE.
-- ---------------------------------------------------------------------------

IF NOT EXISTS (SELECT 1 FROM sys.server_principals WHERE name = N'pto_upload')
    CREATE LOGIN [pto_upload] WITH PASSWORD = N'Password', DEFAULT_DATABASE = [DBA], CHECK_POLICY = ON;   -- *** REPLACE the password ***
GO
IF NOT EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'pto_upload')
    CREATE USER [pto_upload] FOR LOGIN [pto_upload];
GO

GRANT EXECUTE ON dbo.usp_PTORebate_Save        TO [pto_upload];
GRANT EXECUTE ON dbo.usp_PTORebateClaim_Save   TO [pto_upload];
GRANT EXECUTE ON dbo.InsertTaskDetailRecord    TO [pto_upload];
GRANT EXECUTE ON dbo.InsertTaskExecutionLog    TO [pto_upload];
GRANT EXECUTE ON dbo.UpdateTaskHeaderStatus    TO [pto_upload];
GRANT SELECT  ON dbo.PTORebateMonthly          TO [pto_upload];
GRANT SELECT  ON dbo.PTORebateClaim            TO [pto_upload];
GRANT SELECT  ON dbo.vPTORebateClaimCheck      TO [pto_upload];
GO

IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'report_ro')
BEGIN
    EXEC (N'GRANT SELECT ON dbo.PTORebateMonthly     TO [report_ro];');
    EXEC (N'GRANT SELECT ON dbo.PTORebateClaim       TO [report_ro];');
    EXEC (N'GRANT SELECT ON dbo.vPTORebateClaimCheck TO [report_ro];');
END
IF EXISTS (SELECT 1 FROM sys.database_principals WHERE name = N'reporting_svc')
BEGIN
    EXEC (N'GRANT SELECT ON dbo.PTORebateMonthly     TO [reporting_svc];');
    EXEC (N'GRANT SELECT ON dbo.PTORebateClaim       TO [reporting_svc];');
    EXEC (N'GRANT SELECT ON dbo.vPTORebateClaimCheck TO [reporting_svc];');
END
GO

-- Checks after the first uploads:
-- SELECT * FROM dbo.vPTORebateClaimCheck ORDER BY [Period Start];
-- SELECT YEAR(RebateMonth) AS [Year], Unit, SUM(Rebate) AS Rebate FROM dbo.PTORebateMonthly GROUP BY YEAR(RebateMonth), Unit ORDER BY 1, 2;
