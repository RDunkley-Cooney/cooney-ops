/*
    39_FuelIndexTidy.sql   (2026-12-27)   Run on CnySQL1 in DBA as an admin. Safe to re-run. Changes indexes only, no data.
    Run it between fuel yard imports (every 3 hours): each step locks its table for a moment.

    From the server's own usage counts (checks/index-review/sql/01_IndexReview_ReadOnly.sql, run 2026-12-27):
      1. dbo.FuelTransaction: ADD IX_FuelTransaction_SourceID. The refresh and the fraud filter look rows up by
         Source + SourceID, and nothing was indexed for that (SQL Server's most repeated missing-index hints).
      2. dbo.FuelTransaction: DROP two duplicates. Each is covered by an index that stays:
           IX_FuelTransaction_Tier_TransDate       same as    IX_FuelTransaction_Tier
           IX_FuelTransaction_Direction_TransDate  inside     IX_FuelTransaction_Truck (same key, more columns)
      3. dbo.FuelDetail: ADD its missing primary key on id (3,731 full reads of the table since Nov 14).

    To undo:
      DROP INDEX IX_FuelTransaction_SourceID ON dbo.FuelTransaction;
      ALTER TABLE dbo.FuelDetail DROP CONSTRAINT PK_FuelDetail;
      CREATE INDEX IX_FuelTransaction_Tier_TransDate ON dbo.FuelTransaction (Tier, TransDate);
      CREATE INDEX IX_FuelTransaction_Direction_TransDate ON dbo.FuelTransaction (Direction, TransDate)
          INCLUDE (Tier, Source, Counted, Litres, Amount, Supplier, Site, MatchedToID);
*/
USE [DBA];
GO
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ARITHABORT ON;     -- needed because FuelTransaction has an indexed computed column (Tier)
GO
-- 1) the missing lookup
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_FuelTransaction_SourceID' AND object_id = OBJECT_ID('dbo.FuelTransaction'))
    CREATE INDEX IX_FuelTransaction_SourceID ON dbo.FuelTransaction (Source, SourceID)
        INCLUDE (TransDate, VehicleNumber, ProductType, Litres, Location, IsFraud);
GO
-- 2) the duplicates: dropped only while the index that covers them is there
IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_FuelTransaction_Tier' AND object_id = OBJECT_ID('dbo.FuelTransaction') AND is_disabled = 0)
   AND EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_FuelTransaction_Tier_TransDate' AND object_id = OBJECT_ID('dbo.FuelTransaction'))
    DROP INDEX IX_FuelTransaction_Tier_TransDate ON dbo.FuelTransaction;
IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_FuelTransaction_Truck' AND object_id = OBJECT_ID('dbo.FuelTransaction') AND is_disabled = 0)
   AND EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_FuelTransaction_Direction_TransDate' AND object_id = OBJECT_ID('dbo.FuelTransaction'))
    DROP INDEX IX_FuelTransaction_Direction_TransDate ON dbo.FuelTransaction;
GO
-- 3) FuelDetail's primary key (id is an identity; checked for repeats first all the same)
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.FuelDetail') AND (is_primary_key = 1 OR type = 1))
BEGIN
    IF EXISTS (SELECT id FROM dbo.FuelDetail GROUP BY id HAVING COUNT(*) > 1)
        PRINT 'STOP: dbo.FuelDetail has repeated ids, so the primary key was not added. Tell Claude.';
    ELSE
        ALTER TABLE dbo.FuelDetail ADD CONSTRAINT PK_FuelDetail PRIMARY KEY CLUSTERED (id);
END
GO
-- Check: every row should say OK
SELECT X.TableName, X.IndexName, X.Wanted,
       CASE WHEN (CASE WHEN I.name IS NULL THEN 'Gone' ELSE 'There' END) = X.Wanted THEN 'OK' ELSE 'LOOK AT THIS' END AS Result
FROM (SELECT 'FuelTransaction' AS TableName, 'IX_FuelTransaction_SourceID' AS IndexName, 'There' AS Wanted
      UNION ALL SELECT 'FuelTransaction', 'IX_FuelTransaction_Tier', 'There'
      UNION ALL SELECT 'FuelTransaction', 'IX_FuelTransaction_Truck', 'There'
      UNION ALL SELECT 'FuelTransaction', 'IX_FuelTransaction_Tier_TransDate', 'Gone'
      UNION ALL SELECT 'FuelTransaction', 'IX_FuelTransaction_Direction_TransDate', 'Gone'
      UNION ALL SELECT 'FuelDetail', 'PK_FuelDetail', 'There') AS X
LEFT JOIN sys.indexes AS I ON I.object_id = OBJECT_ID('dbo.' + X.TableName) AND I.name = X.IndexName;
GO
