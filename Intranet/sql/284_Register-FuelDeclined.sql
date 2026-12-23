-- Fuel Reporting > Declined Fuel Cards (/fuel/declined/), and the red bar on Home and the Fuel hub that opens it. Re-runnable.
-- The bar shows to whoever may open this page: everyone, unless restricted in Manage permissions or by their role.
-- Needs: report_ro SELECT on dbo.vFuelCardAuthorization and dbo.FuelCardAuthorization (imports/fuel-yard/25_FuelCardAuthorization.sql grants them).
USE [DBA];
GO
DECLARE @F int = (SELECT PageID FROM dbo.AppPages WHERE PageKey = 'fuel');
IF @F IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.AppPages WHERE PageKey = 'fuel-declined')
    INSERT INTO dbo.AppPages (ParentPageID, PageKey, DisplayName, RelativePath, SortOrder)
    VALUES (@F, 'fuel-declined', 'Declined Fuel Cards', '/fuel/declined/', ISNULL((SELECT MAX(SortOrder) FROM dbo.AppPages WHERE ParentPageID = @F), 0) + 10);
GO
SELECT PageKey, DisplayName, RelativePath, SortOrder FROM dbo.AppPages WHERE PageKey = 'fuel-declined';
