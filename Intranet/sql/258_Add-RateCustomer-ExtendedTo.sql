-- Customer Rates: an optional "Extended to" date on an account, for when an agreement is extended or renewed past its original Expires date.
-- The Expires date stays as the signed agreement has it; Extended to is the date the account is now covered to.
-- Written for SQL Server 2008. Safe to run more than once. Run in database DBA.
USE [DBA];
GO
IF COL_LENGTH('dbo.RateCustomer', 'ExtendedTo') IS NULL
    ALTER TABLE dbo.RateCustomer ADD ExtendedTo date NULL;
GO
