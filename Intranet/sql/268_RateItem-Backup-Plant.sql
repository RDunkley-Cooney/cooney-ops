-- Customer Rates: backup plant and rate become columns of the lane (one table instead of a primary table and a backup table), and the tons awarded is a column of its own.
-- Adds RateItem.BackupOrigin / BackupRate (RateItem.AllocTons came with sql/266), then folds the lanes sql/267 loaded as a separate "backup plant" table into the primary lanes and removes that table.
-- Safe to run more than once. SQL Server 2008 compatible. Run in the DBA database, after sql/266.
USE [DBA];
GO
IF COL_LENGTH('dbo.RateItem', 'BackupOrigin') IS NULL ALTER TABLE dbo.RateItem ADD BackupOrigin nvarchar(120) NULL;
IF COL_LENGTH('dbo.RateItem', 'BackupRate') IS NULL ALTER TABLE dbo.RateItem ADD BackupRate decimal(12,4) NULL;
GO
-- copy each backup lane's plant and (latest) rate onto the primary lane with the same customer item number
UPDATE p SET p.BackupOrigin = b.Origin,
             p.BackupRate = (SELECT TOP (1) x.Rate FROM dbo.RatePrice x WHERE x.ItemID = b.ItemID AND x.Rate IS NOT NULL ORDER BY x.EffectiveDate DESC, x.Period DESC)
FROM dbo.RateItem p
JOIN dbo.RateSchedule ps ON ps.ScheduleID = p.ScheduleID
JOIN dbo.RateItem b ON b.ExtRef = p.ExtRef AND b.LaneRole = 'BACKUP'
JOIN dbo.RateSchedule bs ON bs.ScheduleID = b.ScheduleID AND bs.CustomerID = ps.CustomerID
WHERE p.LaneRole = 'PRIMARY' AND p.BackupRate IS NULL;
GO
-- remove the backup lanes that were folded in (their prices go with them), then the empty backup table
DELETE b FROM dbo.RateItem b JOIN dbo.RateSchedule bs ON bs.ScheduleID = b.ScheduleID
WHERE b.LaneRole = 'BACKUP' AND EXISTS (SELECT 1 FROM dbo.RateItem p JOIN dbo.RateSchedule ps ON ps.ScheduleID = p.ScheduleID
                                        WHERE p.ExtRef = b.ExtRef AND p.LaneRole = 'PRIMARY' AND p.BackupRate IS NOT NULL AND ps.CustomerID = bs.CustomerID);
DELETE FROM dbo.RateSchedule WHERE Title = N'Canadian bulk lanes (backup plant)' AND NOT EXISTS (SELECT 1 FROM dbo.RateItem i WHERE i.ScheduleID = dbo.RateSchedule.ScheduleID);
UPDATE dbo.RateSchedule SET Title = N'Canadian bulk lanes' WHERE Title = N'Canadian bulk lanes (primary plant)';
-- the tons awarded now has its own column, so take it out of the note ("... · 23,378 tons awarded")
UPDATE dbo.RateItem SET Notes = LEFT(Notes, LEN(Notes) - CHARINDEX(N' · ', REVERSE(Notes)) - 2) WHERE Notes LIKE N'Item %' AND Notes LIKE N'%tons awarded' AND CHARINDEX(N' · ', REVERSE(Notes)) > 0;
GO
SELECT s.Title, COUNT(*) AS Lanes, SUM(CASE WHEN i.BackupRate IS NOT NULL THEN 1 ELSE 0 END) AS WithBackup, SUM(i.AllocTons) AS TonsAwarded
FROM dbo.RateItem i JOIN dbo.RateSchedule s ON s.ScheduleID = i.ScheduleID WHERE i.LaneRole IS NOT NULL GROUP BY s.Title;
