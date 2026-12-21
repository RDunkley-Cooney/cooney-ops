-- Customer Rates: "rates held" becomes a date (held until Mar 31, 2028) instead of a year, because agreements often expire part way through a year.
-- Adds dbo.RateCustomer.RatesHeldUntil and fills it from any existing "held for <year>" (Dec 31 of that year). Safe to run more than once. SQL Server 2008 compatible.
IF COL_LENGTH('dbo.RateCustomer', 'RatesHeldUntil') IS NULL ALTER TABLE dbo.RateCustomer ADD RatesHeldUntil date NULL;
GO
UPDATE dbo.RateCustomer SET RatesHeldUntil = CONVERT(date, CAST(RatesHeldYear AS varchar(4)) + '-12-31', 120) WHERE RatesHeldUntil IS NULL AND RatesHeldYear IS NOT NULL;
GO
