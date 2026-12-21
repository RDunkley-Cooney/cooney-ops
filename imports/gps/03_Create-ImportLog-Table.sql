-- Shared log table for ALL import scripts (GPS and future imports). One row per file
-- processed (plus a row when a run finds no files at all), so daily reports can be built
-- straight off it grouped by ImportName + RunDate.

USE [YourDatabaseName]; -- <-- change this to your actual database name
GO

IF NOT EXISTS (SELECT 1 FROM sys.tables WHERE name = 'ImportLog' AND schema_id = SCHEMA_ID('dbo'))
BEGIN
    CREATE TABLE [dbo].[ImportLog] (
        [LogID]                    INT IDENTITY(1,1) PRIMARY KEY,
        [ImportName]               VARCHAR(50)  NOT NULL,   -- e.g. 'GPS Import' — identifies which import routine ran
        [SourceFileName]           VARCHAR(260) NULL,       -- NULL for a "no files found" run entry
        [StartDateTime]            DATETIME     NOT NULL,
        [EndDateTime]              DATETIME     NULL,
        [RunDate]                  AS (CAST([StartDateTime] AS DATE)) PERSISTED,  -- for daily grouping/reports
        [Status]                   VARCHAR(20)  NOT NULL,   -- 'Success', 'Failed', 'NoData'
        [RowsInFile]               INT NULL,
        [RowsImported]             INT NULL,
        [RowsSkippedExcluded]      INT NULL,
        [RowsSkippedDuplicateDb]   INT NULL,
        [RowsSkippedDuplicateFile] INT NULL,
        [ErrorMessage]             VARCHAR(MAX) NULL,
        [MachineName]              VARCHAR(100) NULL,
        [RunByAccount]             VARCHAR(100) NULL
    );
END
GO

IF NOT EXISTS (
    SELECT 1 FROM sys.indexes WHERE name = 'IX_ImportLog_ImportName_RunDate'
    AND object_id = OBJECT_ID('dbo.ImportLog')
)
BEGIN
    CREATE INDEX [IX_ImportLog_ImportName_RunDate] ON [dbo].[ImportLog] ([ImportName], [RunDate]);
END
GO

-- Daily summary, ready to query or drop into a report/dashboard:
--   SELECT * FROM dbo.vw_ImportDailySummary WHERE RunDate = CAST(GETDATE() AS DATE);
--   SELECT * FROM dbo.vw_ImportDailySummary WHERE ImportName = 'GPS Import' ORDER BY RunDate DESC;
IF EXISTS (SELECT 1 FROM sys.views WHERE name = 'vw_ImportDailySummary' AND schema_id = SCHEMA_ID('dbo'))
BEGIN
    DROP VIEW [dbo].[vw_ImportDailySummary];
END
GO

CREATE VIEW [dbo].[vw_ImportDailySummary] AS
SELECT
    ImportName,
    RunDate,
    COUNT(*)                                              AS FilesProcessed,
    SUM(CASE WHEN Status = 'Success' THEN 1 ELSE 0 END)   AS FilesSucceeded,
    SUM(CASE WHEN Status = 'Failed'  THEN 1 ELSE 0 END)   AS FilesFailed,
    SUM(CASE WHEN Status = 'NoData'  THEN 1 ELSE 0 END)   AS FilesNoData,
    SUM(ISNULL(RowsInFile, 0))                            AS TotalRowsInFiles,
    SUM(ISNULL(RowsImported, 0))                          AS TotalRowsImported,
    SUM(ISNULL(RowsSkippedExcluded, 0))                   AS TotalExcluded,
    SUM(ISNULL(RowsSkippedDuplicateDb, 0))                AS TotalDuplicatesAlreadyInDb,
    SUM(ISNULL(RowsSkippedDuplicateFile, 0))              AS TotalDuplicatesWithinFile
FROM [dbo].[ImportLog]
GROUP BY ImportName, RunDate;
GO
