-- Index for the GPS import's dedup lookup:
--   SELECT VehicleNumber, DriverIDAlpha, GPSDateTime, GPSSpeed, ECMSpeed, Heading, Location
--   FROM dbo.PNetGPSData WHERE GPSDateTime BETWEEN @ScopeStart AND @ScopeEnd
-- Run on CnySQL1 / DBA. Safe to re-run (skipped if it already exists).
--
-- First check whether an index leading on GPSDateTime already exists under
-- another name -- if so, there's no need for this one:
--   SELECT i.name, c.name AS FirstKeyColumn
--   FROM sys.indexes i
--   JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id AND ic.key_ordinal = 1
--   JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
--   WHERE i.object_id = OBJECT_ID('dbo.PNetGPSData');
--
-- Not UNIQUE: the import detects and logs duplicates itself.

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_PNetGPSData_GPSDateTime' AND object_id = OBJECT_ID('dbo.PNetGPSData'))
    CREATE NONCLUSTERED INDEX [IX_PNetGPSData_GPSDateTime]
    ON [dbo].[PNetGPSData] ([GPSDateTime])
    INCLUDE ([VehicleNumber], [DriverIDAlpha], [GPSSpeed], [ECMSpeed], [Heading], [Location]);
GO
