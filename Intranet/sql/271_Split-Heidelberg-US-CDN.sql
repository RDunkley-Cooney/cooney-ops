-- 271_Split-Heidelberg-US-CDN.sql
-- Heidelberg Materials is billed on two TMW accounts, one in US$ and one in CDN$, so it is two accounts on Customer Rates:
--   "Heidelberg Materials - CDN$": the Canadian bulk agreement (its lanes, fuel program, rules, documents, contacts, terms) -- the existing account, renamed.
--   "Heidelberg Materials - US$":  a new account that takes the add-on lane rates (the Picton to New York lanes, a flat rate per load) and the TMW code the account has now.
-- The existing account's TMW code moves to the US$ account and is cleared on the CDN$ one: type the CDN$ Bill To ID on the CDN$ account (Customer Rates > account > TMW account code), or set @CdnCode below.
-- Run in the DBA database. Safe to run twice (the second run changes nothing). Nothing is deleted.
USE [DBA];
GO
SET NOCOUNT ON;
DECLARE @CdnCode varchar(30) = NULL;     -- the TMW Bill To ID of the CDN$ account, if you want it set here (else enter it on the account's page)
DECLARE @cdn int, @us int, @who nvarchar(100) = N'sql 271', @code varchar(30);
SELECT TOP (1) @cdn = CustomerID, @code = TMWCode FROM dbo.RateCustomer WHERE Name LIKE N'Heidelberg%' AND Name NOT LIKE N'%US$%' ORDER BY CustomerID;
IF @cdn IS NULL BEGIN RAISERROR('No Heidelberg account was found on Customer Rates.', 16, 1); RETURN; END
SELECT TOP (1) @us = CustomerID FROM dbo.RateCustomer WHERE Name = N'Heidelberg Materials - US$';
IF @us IS NULL
BEGIN
    INSERT INTO dbo.RateCustomer (Name, TMWCode, RateType, IsActive, Notes, CreatedBy, LastUpdatedBy)
    SELECT N'Heidelberg Materials - US$', @code, RateType, 1, N'US$ account: the add-on lane rates (Picton to New York).', @who, @who FROM dbo.RateCustomer WHERE CustomerID = @cdn;
    SET @us = SCOPE_IDENTITY();
    IF @code IS NOT NULL UPDATE dbo.RateCustomer SET TMWCode = @CdnCode WHERE CustomerID = @cdn AND TMWCode = @code;   -- the code goes with the US$ account
END
-- the add-on lane tables (lanes with no lane role: not part of the awarded agreement) move to the US$ account
UPDATE s SET CustomerID = @us FROM dbo.RateSchedule s
WHERE s.CustomerID = @cdn AND s.Kind = 'LANE' AND EXISTS (SELECT 1 FROM dbo.RateItem t WHERE t.ScheduleID = s.ScheduleID)
  AND NOT EXISTS (SELECT 1 FROM dbo.RateItem t WHERE t.ScheduleID = s.ScheduleID AND t.LaneRole IS NOT NULL);
UPDATE dbo.RateCustomer SET Name = N'Heidelberg Materials - CDN$', LastUpdated = GETDATE(), LastUpdatedBy = @who WHERE CustomerID = @cdn AND Name = N'Heidelberg Materials';
UPDATE dbo.RateCustomer SET LastUpdated = GETDATE(), LastUpdatedBy = @who WHERE CustomerID = @us;
GO
SELECT c.CustomerID, c.Name, c.TMWCode, (SELECT COUNT(*) FROM dbo.RateSchedule s WHERE s.CustomerID = c.CustomerID) AS Tables,
       (SELECT COUNT(*) FROM dbo.RateItem t JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID WHERE s.CustomerID = c.CustomerID) AS Lanes
FROM dbo.RateCustomer c WHERE c.Name LIKE N'Heidelberg%' ORDER BY c.CustomerID;
