-- Customer Rates: a second phone number on each contact. Phone = the primary (office) number, Mobile = the mobile number.
-- Written for SQL Server 2008. Safe to run more than once. Run in database DBA.
USE [DBA];
GO
IF COL_LENGTH('dbo.RateContact', 'Mobile') IS NULL
    ALTER TABLE dbo.RateContact ADD Mobile nvarchar(80) NULL;
GO
