/*
    01a_DriverPay_DriverAssetLink.sql   (2026-11-08)   Run on CnySQL1 in DBA after 01. Safe to re-run.

    The Paymate employee code (1390, GOW001, DUNROD ...) is the only employee number on the
    pay files. The workbooks have names only. This links it to dbo.DriverAssetInfo.[Emp #]:
      PayrollEmployeeXref.TMWDriverID   <- DriverAssetInfo.ID
      PayrollEmployeeXref.PNetDriverID  <- DriverAssetInfo.PNetDriverID   (new column)
      PayrollEmployeeXref.DriverAssetMatch  1 = found in DriverAssetInfo by Emp #
    The import (Import-DriverPay.ps1) re-links after every run; usp_LinkPayrollDriverAssets
    can also be run by hand after DriverAssetInfo changes.
    Codes match when they are equal after trimming, ignoring leading zeros on all-digit codes
    (Emp # 01390 = 1390).
*/
USE [DBA];
GO

IF COL_LENGTH('dbo.PayrollEmployeeXref', 'PNetDriverID') IS NULL
    ALTER TABLE dbo.PayrollEmployeeXref ADD PNetDriverID varchar(20) NULL;
IF COL_LENGTH('dbo.PayrollEmployeeXref', 'DriverAssetMatch') IS NULL
    ALTER TABLE dbo.PayrollEmployeeXref ADD DriverAssetMatch bit NULL;
GO

IF OBJECT_ID('dbo.usp_LinkPayrollDriverAssets', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_LinkPayrollDriverAssets;
GO
CREATE PROCEDURE dbo.usp_LinkPayrollDriverAssets
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    IF OBJECT_ID('tempdb..#D') IS NOT NULL DROP TABLE #D;
    SELECT DISTINCT
           CAST(CASE WHEN K.Code NOT LIKE '%[^0-9]%' AND K.Code LIKE '%[1-9]%'
                     THEN SUBSTRING(K.Code, PATINDEX('%[1-9]%', K.Code), 20) ELSE K.Code END AS varchar(20)) AS EmpKey,
           CAST(NULLIF(LTRIM(RTRIM(CAST(A.ID AS varchar(30)))), '') AS varchar(20)) AS TMWDriverID,
           CAST(NULLIF(LTRIM(RTRIM(CAST(A.PNetDriverID AS varchar(30)))), '') AS varchar(20)) AS PNetDriverID
    INTO #D
    FROM dbo.DriverAssetInfo A
    CROSS APPLY (SELECT UPPER(LTRIM(RTRIM(CAST(A.[Emp #] AS varchar(30))))) AS Code) K
    WHERE A.[Emp #] IS NOT NULL AND K.Code <> '';

    UPDATE X
    SET TMWDriverID      = CASE WHEN D.EmpKey IS NULL THEN X.TMWDriverID  ELSE D.TMWDriverID END,
        PNetDriverID     = CASE WHEN D.EmpKey IS NULL THEN X.PNetDriverID ELSE D.PNetDriverID END,
        DriverAssetMatch = CASE WHEN D.EmpKey IS NULL THEN 0 ELSE 1 END,
        UpdatedAt        = GETDATE()
    FROM dbo.PayrollEmployeeXref X
    CROSS APPLY (SELECT UPPER(LTRIM(RTRIM(X.EmpCode))) AS Code) K
    CROSS APPLY (SELECT CAST(CASE WHEN K.Code NOT LIKE '%[^0-9]%' AND K.Code LIKE '%[1-9]%'
                                  THEN SUBSTRING(K.Code, PATINDEX('%[1-9]%', K.Code), 20) ELSE K.Code END AS varchar(20)) AS EmpKey) XK
    OUTER APPLY (SELECT TOP 1 * FROM #D WHERE #D.EmpKey = XK.EmpKey ORDER BY TMWDriverID DESC) D
    WHERE ISNULL(CAST(X.DriverAssetMatch AS int), 2) <> CASE WHEN D.EmpKey IS NULL THEN 0 ELSE 1 END
       OR (D.EmpKey IS NOT NULL AND (ISNULL(X.TMWDriverID, '') <> ISNULL(D.TMWDriverID, '')
                                  OR ISNULL(X.PNetDriverID, '') <> ISNULL(D.PNetDriverID, '')));

    -- Tank drivers (and brokers) the journal pays who are not in DriverAssetInfo
    SELECT EmpCode, EmployeeName, Dept FROM dbo.PayrollEmployeeXref
    WHERE ISNULL(DriverAssetMatch, 0) = 0 AND Active = 1 AND Dept IN ('TKEAST', 'TKWEST', 'BROKERS')
    ORDER BY Dept, EmployeeName;
END
GO

GRANT EXECUTE ON dbo.usp_LinkPayrollDriverAssets TO [import_svc];
IF COL_LENGTH('dbo.DriverAssetInfo', 'Emp #') IS NULL
    RAISERROR('dbo.DriverAssetInfo has no [Emp #] column: the link procedure will fail.', 16, 1);
GO

-- Run now (after a journal has loaded) to see who is not in DriverAssetInfo:
-- EXEC dbo.usp_LinkPayrollDriverAssets;
