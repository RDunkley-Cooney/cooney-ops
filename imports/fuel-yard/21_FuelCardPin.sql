/*
    21_FuelCardPin.sql   (2026-12-12)   Run on CnySQL1 in DBA as an admin, after 20. SQL Server 2008-compatible. Safe to re-run.

    Fuel card PINs (current and old), ENCRYPTED, for the card register (dbo.FuelCardRegister, script 20).

      dbo.FuelCardPin            one row per card: the current and old PIN, encrypted (AES-256, key FuelCardPinKey,
                                 protected by certificate FuelCardPinCert and the database master key). No login has
                                 SELECT on it: the PINs are only read or written through the two procedures below.
      dbo.usp_FuelCardPinSet     store a card's PINs. The import (import_svc) calls it on each workbook load; the
                                 Intranet calls it when a PIN is changed. Every change is logged in FuelCardPinLog
                                 (who, when, which card; never the PIN).
      dbo.usp_FuelCardPinGet     show one card's PINs, decrypted. Every call is logged in FuelCardPinLog (who viewed
                                 which card, when). The Intranet connects with one login for everybody, so it must
                                 check its own "View fuel card PINs" permission before calling this, and pass the
                                 user's name as @ViewedBy.
      dbo.FuelCardPinLog         every PIN view and change.

    *** ONE-TIME SETUP: the database master key ***
    The key needs a database master key in DBA. If there isn't one, this script stops and says so. Create it yourself,
    typing a strong password that you keep in the password manager (it isn't needed day to day, only to move or restore
    the database onto another server):
        USE DBA; CREATE MASTER KEY ENCRYPTION BY PASSWORD = '<type it here, do not save the script>';
    Then run this script again. Back up the certificate too (see the end of this script).
*/
USE [DBA];
GO

IF NOT EXISTS (SELECT 1 FROM sys.symmetric_keys WHERE name = '##MS_DatabaseMasterKey##')
BEGIN
    RAISERROR('No database master key in DBA yet. Create it first (see the top of this script), then run this script again.', 16, 1);
    SET NOEXEC ON;
END
GO

IF NOT EXISTS (SELECT 1 FROM sys.certificates WHERE name = 'FuelCardPinCert')
    CREATE CERTIFICATE FuelCardPinCert WITH SUBJECT = 'Fuel card PINs (dbo.FuelCardPin)';
GO
IF NOT EXISTS (SELECT 1 FROM sys.symmetric_keys WHERE name = 'FuelCardPinKey')
    CREATE SYMMETRIC KEY FuelCardPinKey WITH ALGORITHM = AES_256 ENCRYPTION BY CERTIFICATE FuelCardPinCert;
GO

IF OBJECT_ID('dbo.FuelCardPin', 'U') IS NULL
CREATE TABLE dbo.FuelCardPin (
    FuelCardRegisterID int            NOT NULL CONSTRAINT PK_FuelCardPin PRIMARY KEY
                                      CONSTRAINT FK_FuelCardPin_Register REFERENCES dbo.FuelCardRegister (FuelCardRegisterID) ON DELETE CASCADE,
    PinEnc             varbinary(256) NULL,
    OldPinEnc          varbinary(256) NULL,
    Source             varchar(10)    NOT NULL,      -- Workbook / Intranet
    UpdatedBy          varchar(50)    NULL,
    UpdatedAt          datetime       NOT NULL CONSTRAINT DF_FuelCardPin_Upd DEFAULT GETDATE()
);
GO
IF OBJECT_ID('dbo.FuelCardPinLog', 'U') IS NULL
CREATE TABLE dbo.FuelCardPinLog (
    FuelCardPinLogID   int IDENTITY(1,1) NOT NULL CONSTRAINT PK_FuelCardPinLog PRIMARY KEY,
    LoggedAt           datetime       NOT NULL CONSTRAINT DF_FuelCardPinLog_At DEFAULT GETDATE(),
    Action             varchar(10)    NOT NULL,      -- View / Set / Changed
    Supplier           varchar(20)    NULL,
    CardLast6          varchar(6)     NULL,
    ByUser             varchar(50)    NULL,
    Note               varchar(200)   NULL
);
GO

/* ===== Set ========================================================================================================== */
IF OBJECT_ID('dbo.usp_FuelCardPinSet', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_FuelCardPinSet;
GO
CREATE PROCEDURE dbo.usp_FuelCardPinSet
    @Supplier varchar(20), @CardNumber varchar(30), @Pin varchar(20), @OldPin varchar(20) = NULL,
    @By varchar(50), @Source varchar(10) = 'Intranet'
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @id int, @regSource varchar(10), @cur varbinary(256), @curOld varbinary(256), @changed bit = 0;
    SELECT @id = FuelCardRegisterID, @regSource = Source FROM dbo.FuelCardRegister WHERE Supplier = @Supplier AND CardNumber = @CardNumber;
    IF @id IS NULL BEGIN SELECT 'No card' AS Result; RETURN; END
    -- the workbook load never overwrites a card the Intranet has taken over, or PINs the Intranet set
    IF @Source = 'Workbook' AND (@regSource = 'Intranet' OR EXISTS (SELECT 1 FROM dbo.FuelCardPin WHERE FuelCardRegisterID = @id AND Source = 'Intranet'))
    BEGIN SELECT 'Kept (Intranet)' AS Result; RETURN; END

    SET @Pin = NULLIF(LTRIM(RTRIM(@Pin)), ''); SET @OldPin = NULLIF(LTRIM(RTRIM(@OldPin)), '');
    OPEN SYMMETRIC KEY FuelCardPinKey DECRYPTION BY CERTIFICATE FuelCardPinCert;
    SELECT @changed = CASE WHEN ISNULL(CONVERT(varchar(20), DECRYPTBYKEY(PinEnc)), '') <> ISNULL(@Pin, '')
                             OR ISNULL(CONVERT(varchar(20), DECRYPTBYKEY(OldPinEnc)), '') <> ISNULL(@OldPin, '') THEN 1 ELSE 0 END
    FROM dbo.FuelCardPin WHERE FuelCardRegisterID = @id;
    IF @@ROWCOUNT = 0
    BEGIN
        INSERT INTO dbo.FuelCardPin (FuelCardRegisterID, PinEnc, OldPinEnc, Source, UpdatedBy)
        VALUES (@id, ENCRYPTBYKEY(KEY_GUID('FuelCardPinKey'), @Pin), ENCRYPTBYKEY(KEY_GUID('FuelCardPinKey'), @OldPin), @Source, @By);
        SET @changed = 1;
    END
    ELSE IF @changed = 1
        UPDATE dbo.FuelCardPin
        SET PinEnc = ENCRYPTBYKEY(KEY_GUID('FuelCardPinKey'), @Pin), OldPinEnc = ENCRYPTBYKEY(KEY_GUID('FuelCardPinKey'), @OldPin),
            Source = @Source, UpdatedBy = @By, UpdatedAt = GETDATE()
        WHERE FuelCardRegisterID = @id;
    CLOSE SYMMETRIC KEY FuelCardPinKey;

    IF @changed = 1
        INSERT INTO dbo.FuelCardPinLog (Action, Supplier, CardLast6, ByUser, Note) VALUES ('Changed', @Supplier, RIGHT(@CardNumber, 6), @By, @Source);
    SELECT CASE WHEN @changed = 1 THEN 'Changed' ELSE 'Same' END AS Result;
END
GO

/* ===== Get (view one card's PINs; logged) =========================================================================== */
IF OBJECT_ID('dbo.usp_FuelCardPinGet', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_FuelCardPinGet;
GO
CREATE PROCEDURE dbo.usp_FuelCardPinGet
    @FuelCardRegisterID int, @ViewedBy varchar(50)
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    IF NULLIF(LTRIM(RTRIM(@ViewedBy)), '') IS NULL BEGIN RAISERROR('@ViewedBy is required (the Intranet user).', 16, 1); RETURN; END
    INSERT INTO dbo.FuelCardPinLog (Action, Supplier, CardLast6, ByUser)
    SELECT 'View', R.Supplier, RIGHT(R.CardNumber, 6), @ViewedBy FROM dbo.FuelCardRegister R WHERE R.FuelCardRegisterID = @FuelCardRegisterID;
    OPEN SYMMETRIC KEY FuelCardPinKey DECRYPTION BY CERTIFICATE FuelCardPinCert;
    SELECT R.FuelCardRegisterID, R.Supplier, RIGHT(R.CardNumber, 6) AS CardLast6, R.HolderName,
           CONVERT(varchar(20), DECRYPTBYKEY(P.PinEnc)) AS Pin, CONVERT(varchar(20), DECRYPTBYKEY(P.OldPinEnc)) AS OldPin,
           P.UpdatedBy AS PinUpdatedBy, P.UpdatedAt AS PinUpdatedAt
    FROM dbo.FuelCardRegister R LEFT JOIN dbo.FuelCardPin P ON P.FuelCardRegisterID = R.FuelCardRegisterID
    WHERE R.FuelCardRegisterID = @FuelCardRegisterID;
    CLOSE SYMMETRIC KEY FuelCardPinKey;
END
GO

/* ===== Permissions: procedures only; nobody reads the table ======================================================== */
DENY SELECT ON dbo.FuelCardPin TO PUBLIC;
IF DATABASE_PRINCIPAL_ID('import_svc') IS NOT NULL
    GRANT EXECUTE ON dbo.usp_FuelCardPinSet TO import_svc;
IF DATABASE_PRINCIPAL_ID('reporting_svc') IS NOT NULL
BEGIN
    GRANT EXECUTE ON dbo.usp_FuelCardPinSet TO reporting_svc;      -- the Intranet (behind its own PIN permission)
    GRANT EXECUTE ON dbo.usp_FuelCardPinGet TO reporting_svc;
    GRANT SELECT ON dbo.FuelCardPinLog TO reporting_svc;
END
GO

/* ===== Back up the certificate (do once, keep the files and password safe) ==========================================
   Without the certificate, a restored copy of DBA on another server can't read the PINs:
     BACKUP CERTIFICATE FuelCardPinCert TO FILE = 'D:\Backup\Keys\FuelCardPinCert.cer'
       WITH PRIVATE KEY (FILE = 'D:\Backup\Keys\FuelCardPinCert.pvk', ENCRYPTION BY PASSWORD = '<type it, keep it in the password manager>');
*/
SELECT (SELECT COUNT(*) FROM dbo.FuelCardPin) AS CardsWithPin, (SELECT COUNT(*) FROM dbo.FuelCardPinLog) AS LogRows;
GO
SET NOEXEC OFF;
GO
