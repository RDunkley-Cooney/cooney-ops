-- Indexes for dbo.PNetTruckData. Safe to re-run: each index is created only
-- if it doesn't already exist. Not declared UNIQUE -- a bad source file can
-- contain repeat rows that the script needs to detect and log rather than
-- have the engine reject outright.

-- Vehicle lookups (and the old script's dedup lookup).
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_PNetTruckData_VehicleNumber_StartDateTime' AND object_id = OBJECT_ID('dbo.PNetTruckData'))
    CREATE NONCLUSTERED INDEX [IX_PNetTruckData_VehicleNumber_StartDateTime]
    ON [dbo].[PNetTruckData] ([VehicleNumber], [StartDateTime]);
GO

-- The import's dedup lookup: one query per file, scoped to the file's
-- StartDate range (WHERE StartDate BETWEEN @ScopeStart AND @ScopeEnd).
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_PNetTruckData_StartDate' AND object_id = OBJECT_ID('dbo.PNetTruckData'))
    CREATE NONCLUSTERED INDEX [IX_PNetTruckData_StartDate]
    ON [dbo].[PNetTruckData] ([StartDate])
    INCLUDE ([VehicleNumber], [StartDateTime]);
GO
