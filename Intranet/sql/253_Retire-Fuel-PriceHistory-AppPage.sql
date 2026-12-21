-- Retires the old Fuel Price History page (fuel-pricing-history, /fuel/pricing/history/). Price history is now a tile on Fuel Pricing (fuel-pricing, /fuel/pricing/).
-- Anyone who was allowed on fuel-pricing-history is first given fuel-pricing (if they do not already have it), so nobody loses access to the prices. Safe to run more than once.
-- Run in SSMS against DBA, after deleting the folder /var/www/intranet/fuel/pricing/history/ on the server.
USE DBA;
GO
DECLARE @OldID int = (SELECT PageID FROM dbo.AppPages WHERE PageKey = 'fuel-pricing-history');
DECLARE @NewID int = (SELECT PageID FROM dbo.AppPages WHERE PageKey = 'fuel-pricing');
IF @OldID IS NOT NULL AND @NewID IS NOT NULL
BEGIN
    INSERT INTO dbo.UserPagePermission (UserID, PageID)
    SELECT DISTINCT p.UserID, @NewID
    FROM dbo.UserPagePermission p
    WHERE p.PageID = @OldID
      AND NOT EXISTS (SELECT 1 FROM dbo.UserPagePermission x WHERE x.UserID = p.UserID AND x.PageID = @NewID);
    DELETE FROM dbo.UserPagePermission WHERE PageID = @OldID;
    DELETE FROM dbo.AppPages WHERE PageID = @OldID;
END
GO
SELECT PageKey, DisplayName FROM dbo.AppPages WHERE PageKey IN ('fuel-pricing', 'fuel-pricing-history');
