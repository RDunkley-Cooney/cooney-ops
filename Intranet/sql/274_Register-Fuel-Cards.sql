-- Fuel Reporting > Fuel Cards (/fuel/cards/). Re-runnable.
-- After running, grant the page in Manage permissions to whoever should see which truck and driver is using which fuel card.
-- Needs: report_ro SELECT on dbo.vFuelCardUsage, vFuelCardUnit, vFuelCardCheck, FuelCardHistory, vFuelTransaction (script 15 grants them).
USE [DBA];
GO
DECLARE @F int = (SELECT PageID FROM dbo.AppPages WHERE PageKey = 'fuel');
IF @F IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.AppPages WHERE PageKey = 'fuel-cards')
    INSERT INTO dbo.AppPages (ParentPageID, PageKey, DisplayName, RelativePath, SortOrder)
    VALUES (@F, 'fuel-cards', 'Fuel Cards', '/fuel/cards/', ISNULL((SELECT MAX(SortOrder) FROM dbo.AppPages WHERE ParentPageID = @F), 0) + 10);
GO
SELECT PageKey, DisplayName, RelativePath, SortOrder FROM dbo.AppPages WHERE PageKey = 'fuel-cards';
