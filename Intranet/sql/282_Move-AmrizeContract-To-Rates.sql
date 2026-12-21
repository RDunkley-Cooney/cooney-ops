-- The Amrize Contract Check moved from Fuel Reporting to Customer Rates (/rates/amrize-contract/). The page key stays
-- 'fuel-amrize-contract', so everyone who could open it still can; only its place in the page catalog changes. Safe to run more than once.
USE [DBA];
GO
DECLARE @R int = (SELECT PageID FROM dbo.AppPages WHERE PageKey = 'customer-rates');
IF @R IS NOT NULL
    UPDATE dbo.AppPages SET ParentPageID = @R, RelativePath = '/rates/amrize-contract/',
           SortOrder = ISNULL((SELECT MAX(SortOrder) FROM dbo.AppPages WHERE ParentPageID = @R), 0) + 1
    WHERE PageKey = 'fuel-amrize-contract';
GO
SELECT PageKey, DisplayName, RelativePath, ParentPageID, SortOrder FROM dbo.AppPages WHERE PageKey IN ('customer-rates', 'fuel-amrize-contract');
