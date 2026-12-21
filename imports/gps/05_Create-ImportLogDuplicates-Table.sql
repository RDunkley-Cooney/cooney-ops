-- Stores the actual rows that got skipped as duplicates during an import, so they can be
-- reviewed later (e.g. clicking a run in the Recent Runs report) instead of just seeing a
-- count. One row per skipped duplicate, linked back to the ImportLog row for that run.
--
-- Deliberately generic (a human-readable summary + a JSON blob of the key fields) rather
-- than GPS-specific columns, so future imports can log duplicates here too without a schema
-- change — each import just decides what fields matter for its own dedupe key.

USE [YourDatabaseName]; -- <-- change this to your actual database name
GO

IF NOT EXISTS (SELECT 1 FROM sys.tables WHERE name = 'ImportLogDuplicates' AND schema_id = SCHEMA_ID('dbo'))
BEGIN
    CREATE TABLE [dbo].[ImportLogDuplicates] (
        [DuplicateID]   INT IDENTITY(1,1) PRIMARY KEY,
        [LogID]         INT NOT NULL,   -- FK to ImportLog.LogID: which run skipped this row
        [DuplicateType] VARCHAR(20) NOT NULL,   -- 'AlreadyInDb' or 'WithinFile'
        [RowSummary]    NVARCHAR(500) NOT NULL, -- human-readable one-liner, for a quick SSMS query
        [RowDetailJson] NVARCHAR(MAX) NULL,     -- the dedupe key fields as JSON, for the report UI

        CONSTRAINT [FK_ImportLogDuplicates_ImportLog] FOREIGN KEY ([LogID])
            REFERENCES [dbo].[ImportLog] ([LogID])
    );
END
GO

IF NOT EXISTS (
    SELECT 1 FROM sys.indexes WHERE name = 'IX_ImportLogDuplicates_LogID'
    AND object_id = OBJECT_ID('dbo.ImportLogDuplicates')
)
BEGIN
    CREATE INDEX [IX_ImportLogDuplicates_LogID] ON [dbo].[ImportLogDuplicates] ([LogID]);
END
GO
