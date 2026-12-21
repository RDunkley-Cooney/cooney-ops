-- Customer Rates: each lane / mileage band gets its own Effective date (when that rate took effect or was added) and Expires date.
-- Written for SQL Server 2008. Safe to run more than once. Run in database DBA.
USE [DBA];
GO
IF COL_LENGTH('dbo.RateItem', 'EffectiveDate') IS NULL ALTER TABLE dbo.RateItem ADD EffectiveDate date NULL;
GO
IF COL_LENGTH('dbo.RateItem', 'ExpiryDate') IS NULL ALTER TABLE dbo.RateItem ADD ExpiryDate date NULL;
GO
