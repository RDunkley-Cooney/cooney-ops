-- IT > Phone Calls (/it/phone-calls/): registers the page and a second permission, "Phone Calls - full numbers", under Intranet IT. Re-runnable.
-- Read only: dbo.vPhoneCall, vPhoneCallLeg, vPhoneCallDaily, PhoneExtension and PhoneCallDay (SELECT already granted to report_ro by the Data side).
-- Phone Calls shows call counts, names and extensions, but only the LAST FOUR digits of an outside phone number.
-- Grant Phone Calls - full numbers (same page address) in Manage Permissions only to the people who may see whole numbers and search by number.
USE [DBA];
GO
DECLARE @P int = (SELECT PageID FROM dbo.AppPages WHERE PageKey = 'it');
IF @P IS NULL RAISERROR('The it page is not in dbo.AppPages.', 16, 1);
ELSE
BEGIN
    DECLARE @S int = ISNULL((SELECT MAX(SortOrder) FROM dbo.AppPages WHERE ParentPageID = @P), 0);
    IF NOT EXISTS (SELECT 1 FROM dbo.AppPages WHERE PageKey = 'it-phone-calls')
        INSERT INTO dbo.AppPages (ParentPageID, PageKey, DisplayName, RelativePath, SortOrder) VALUES (@P, 'it-phone-calls', 'Phone Calls', '/it/phone-calls/', @S + 10);
    IF NOT EXISTS (SELECT 1 FROM dbo.AppPages WHERE PageKey = 'it-phone-calls-detail')
        INSERT INTO dbo.AppPages (ParentPageID, PageKey, DisplayName, RelativePath, SortOrder) VALUES (@P, 'it-phone-calls-detail', 'Phone Calls - full numbers', '/it/phone-calls/', @S + 20);
END
GO
SELECT PageKey, DisplayName, RelativePath, SortOrder FROM dbo.AppPages WHERE PageKey IN ('it', 'it-phone-calls', 'it-phone-calls-detail');
