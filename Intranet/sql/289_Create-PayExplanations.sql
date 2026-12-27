/* Payroll > Pay Explanations (/payroll/driver-pay/explanations.php) and the reason on "Mark reviewed".
   1. dbo.DriverPayReview.Note: why a pay that does not match is correct ("Final pay, entered after he left").
   2. Registers the page. It shows pay by driver, so everyone except administrators is restricted from it the first time
      (a new page is otherwise open to all). Open it per person in Manage Permissions. A user added later must be restricted by hand.
   Order: 1. this script (after imports/driver-pay/07b)   2. the Intranet files. Safe to run again. SQL Server 2008 compatible. */
USE [DBA];
GO
IF OBJECT_ID('dbo.DriverPayReview', 'U') IS NULL
    RAISERROR('dbo.DriverPayReview is not there. Send this message to Claude.', 16, 1);
ELSE IF COL_LENGTH('dbo.DriverPayReview', 'Note') IS NULL
    ALTER TABLE dbo.DriverPayReview ADD Note varchar(200) NULL;
GO
DECLARE @P int;
SELECT @P = PageID FROM dbo.AppPages WHERE PageKey = 'payroll';
IF @P IS NULL RAISERROR('payroll is not in dbo.AppPages.', 16, 1);
ELSE IF NOT EXISTS (SELECT 1 FROM dbo.AppPages WHERE PageKey = 'payroll-pay-explanations')
BEGIN
    BEGIN TRANSACTION;
    INSERT INTO dbo.AppPages (ParentPageID, PageKey, DisplayName, RelativePath, SortOrder)
    VALUES (@P, 'payroll-pay-explanations', 'Pay Explanations', '/payroll/driver-pay/explanations.php', ISNULL((SELECT MAX(SortOrder) FROM dbo.AppPages WHERE ParentPageID = @P), 0) + 10);
    INSERT INTO dbo.UserPagePermission (UserID, PageID)
    SELECT U.UserID, N.PageID FROM dbo.AppUsers U CROSS JOIN dbo.AppPages N
    WHERE N.PageKey = 'payroll-pay-explanations' AND ISNULL(U.IsAdmin, 0) = 0;
    COMMIT TRANSACTION;
END
GO
-- Check: ReasonReady = Yes, PageReady = Yes, and CanOpen = the administrators only (until you open it for others)
SELECT CASE WHEN COL_LENGTH('dbo.DriverPayReview', 'Note') IS NULL THEN 'No' ELSE 'Yes' END AS ReasonReady,
       CASE WHEN EXISTS (SELECT 1 FROM dbo.AppPages WHERE PageKey = 'payroll-pay-explanations') THEN 'Yes' ELSE 'No' END AS PageReady,
       (SELECT COUNT(*) FROM dbo.AppUsers U WHERE U.IsActive = 1 AND NOT EXISTS (SELECT 1 FROM dbo.UserPagePermission X JOIN dbo.AppPages P ON P.PageID = X.PageID
            WHERE X.UserID = U.UserID AND P.PageKey = 'payroll-pay-explanations')) AS CanOpen,
       (SELECT COUNT(*) FROM dbo.AppUsers U WHERE U.IsActive = 1 AND U.IsAdmin = 1) AS Administrators;
GO
