-- Lists > Fuel cards (/lists/fuel-cards/): registers the page and a second permission, "View fuel card PINs", under Intranet IT > Lists. Re-runnable.
-- Read: dbo.vFuelCardRegister and dbo.vFuelCardRegisterCheck (SELECT for report_ro, from the Data side's scripts 20 and 21).
-- PINs: dbo.usp_FuelCardPinGet / usp_FuelCardPinSet / dbo.FuelCardPinLog, used by /lists/fuel-cards/pin.php as fuel_editor.
-- The Data side must also run: GRANT SELECT ON dbo.vFuelCardRegister, dbo.vFuelCardRegisterCheck, dbo.FuelCardPinLog TO report_ro;
--                              GRANT EXECUTE ON dbo.usp_FuelCardPinGet, dbo.usp_FuelCardPinSet TO fuel_editor;
-- The first two procedures are granted to reporting_svc only, which the Intranet does not use.
-- View fuel card PINs is OFF for everyone until you grant it in Manage Permissions (an administrator always has it).
USE [DBA];
GO
DECLARE @P int = (SELECT PageID FROM dbo.AppPages WHERE PageKey = 'it-lists');
IF @P IS NULL SET @P = (SELECT PageID FROM dbo.AppPages WHERE PageKey = 'it');
IF @P IS NULL RAISERROR('Neither it-lists nor it is in dbo.AppPages.', 16, 1);
ELSE
BEGIN
    DECLARE @S int = ISNULL((SELECT MAX(SortOrder) FROM dbo.AppPages WHERE ParentPageID = @P), 0);
    IF NOT EXISTS (SELECT 1 FROM dbo.AppPages WHERE PageKey = 'fuel-card-register')
        INSERT INTO dbo.AppPages (ParentPageID, PageKey, DisplayName, RelativePath, SortOrder) VALUES (@P, 'fuel-card-register', 'Fuel Card Register', '/lists/fuel-cards/', @S + 10);
    IF NOT EXISTS (SELECT 1 FROM dbo.AppPages WHERE PageKey = 'fuel-card-pins')
        INSERT INTO dbo.AppPages (ParentPageID, PageKey, DisplayName, RelativePath, SortOrder) VALUES (@P, 'fuel-card-pins', 'View fuel card PINs', '/lists/fuel-cards/', @S + 20);
END
GO
SELECT PageKey, DisplayName, RelativePath, SortOrder FROM dbo.AppPages WHERE PageKey IN ('it-lists', 'fuel-card-register', 'fuel-card-pins');
