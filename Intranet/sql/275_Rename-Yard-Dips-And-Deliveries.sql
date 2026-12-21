-- Fuel > Yard Dips is now "Yard Dips and Deliveries": the name in the permissions list. Safe to run more than once.
USE [DBA];
GO
UPDATE dbo.AppPages SET DisplayName = 'Yard Dips and Deliveries' WHERE PageKey = 'fuel-yard-dips' AND DisplayName <> 'Yard Dips and Deliveries';
GO
SELECT PageKey, DisplayName, RelativePath FROM dbo.AppPages WHERE PageKey = 'fuel-yard-dips';
