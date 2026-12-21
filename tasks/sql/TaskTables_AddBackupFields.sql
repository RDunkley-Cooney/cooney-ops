-- ============================================================
-- TaskTables_AddBackupFields.sql
-- Adds backup fields to TaskHeader and TaskExecutionLog, plus
-- three procedures used by BackupClarity.ps1.
-- TaskDetails is unchanged.
-- SQL Server 2008 compatible. Safe to re-run.
-- Run BEFORE the first run of BackupClarity.ps1.
--
-- Assumes:
--   * TaskHeader has a TaskNumber column, with a row for each task
--   * TaskExecutionLog has an IDENTITY column (any name)
--   * InsertTaskExecutionLog inserts one row into TaskExecutionLog
-- ============================================================
USE DBA;
GO

-- ------------------------------------------------------------
-- TaskHeader: result of the latest check (NULL for other tasks)
-- ------------------------------------------------------------
IF COL_LENGTH('dbo.TaskHeader', 'LastChecked') IS NULL
    ALTER TABLE dbo.TaskHeader ADD LastChecked DATETIME NULL;         -- When the check last ran

IF COL_LENGTH('dbo.TaskHeader', 'LastStatus') IS NULL
    ALTER TABLE dbo.TaskHeader ADD LastStatus VARCHAR(20) NULL;       -- OK / STALE / MISSING / FAILED

IF COL_LENGTH('dbo.TaskHeader', 'LastFileName') IS NULL
    ALTER TABLE dbo.TaskHeader ADD LastFileName NVARCHAR(260) NULL;   -- Newest backup file

IF COL_LENGTH('dbo.TaskHeader', 'LastFileDate') IS NULL
    ALTER TABLE dbo.TaskHeader ADD LastFileDate DATETIME NULL;        -- Newest backup's write time

IF COL_LENGTH('dbo.TaskHeader', 'LastFileCount') IS NULL
    ALTER TABLE dbo.TaskHeader ADD LastFileCount INT NULL;            -- Files found in archive

IF COL_LENGTH('dbo.TaskHeader', 'LastMessage') IS NULL
    ALTER TABLE dbo.TaskHeader ADD LastMessage NVARCHAR(500) NULL;    -- Status / error text
GO

-- ------------------------------------------------------------
-- TaskExecutionLog: one row per backup file (NULL on normal log lines)
-- ------------------------------------------------------------
IF COL_LENGTH('dbo.TaskExecutionLog', 'FileName') IS NULL
    ALTER TABLE dbo.TaskExecutionLog ADD FileName NVARCHAR(260) NULL;

IF COL_LENGTH('dbo.TaskExecutionLog', 'FilePath') IS NULL
    ALTER TABLE dbo.TaskExecutionLog ADD FilePath NVARCHAR(400) NULL;

IF COL_LENGTH('dbo.TaskExecutionLog', 'FileDate') IS NULL
    ALTER TABLE dbo.TaskExecutionLog ADD FileDate DATE NULL;

IF COL_LENGTH('dbo.TaskExecutionLog', 'FileSizeBytes') IS NULL
    ALTER TABLE dbo.TaskExecutionLog ADD FileSizeBytes BIGINT NULL;

IF COL_LENGTH('dbo.TaskExecutionLog', 'FileType') IS NULL
    ALTER TABLE dbo.TaskExecutionLog ADD FileType VARCHAR(10) NULL;

IF COL_LENGTH('dbo.TaskExecutionLog', 'FileOnDisk') IS NULL
    ALTER TABLE dbo.TaskExecutionLog ADD FileOnDisk VARCHAR(10) NULL;       -- Active / Missing

IF COL_LENGTH('dbo.TaskExecutionLog', 'FileLastChecked') IS NULL
    ALTER TABLE dbo.TaskExecutionLog ADD FileLastChecked DATETIME NULL;     -- Last run that saw the file
GO

-- ------------------------------------------------------------
-- UpsertTaskExecutionFile
-- New file  -> logged through InsertTaskExecutionLog, then the
--              file fields are set on that new row.
-- Known file -> file fields refreshed (Active, size, last seen).
-- ------------------------------------------------------------
IF OBJECT_ID('dbo.UpsertTaskExecutionFile', 'P') IS NOT NULL
    DROP PROCEDURE dbo.UpsertTaskExecutionFile;
GO

CREATE PROCEDURE dbo.UpsertTaskExecutionFile
    @TaskNumber     INT,
    @ServerName     VARCHAR(100),
    @IPAddress      VARCHAR(50),
    @FileName       NVARCHAR(260),
    @FilePath       NVARCHAR(400),
    @FileDate       DATE,
    @FileSizeBytes  BIGINT,
    @FileType       VARCHAR(10),
    @RunStamp       DATETIME,
    @IsNew          BIT = NULL OUTPUT            -- 1 = new row, 0 = existing row updated
AS
BEGIN
    SET NOCOUNT ON;
    SET @IsNew = 0;

    IF EXISTS (SELECT 1 FROM dbo.TaskExecutionLog
               WHERE FileName = @FileName AND FilePath = @FilePath)
    BEGIN
        UPDATE dbo.TaskExecutionLog
        SET    FileOnDisk      = 'Active',
               FileSizeBytes   = @FileSizeBytes,
               FileDate        = @FileDate,
               FileLastChecked = @RunStamp
        WHERE  FileName = @FileName
          AND  FilePath = @FilePath;
        RETURN;
    END

    DECLARE @Msg NVARCHAR(500);
    DECLARE @NewId NUMERIC(38, 0);

    SET @Msg = N'Backup file recorded: ' + @FileName;

    EXEC dbo.InsertTaskExecutionLog @TaskNumber, @ServerName, @IPAddress, 'INFO', @Msg;

    SET @NewId = @@IDENTITY;

    IF @NewId IS NULL
    BEGIN
        RAISERROR('UpsertTaskExecutionFile: no identity returned from InsertTaskExecutionLog.', 16, 1);
        RETURN;
    END

    SET @IsNew = 1;

    UPDATE dbo.TaskExecutionLog
    SET    FileName        = @FileName,
           FilePath        = @FilePath,
           FileDate        = @FileDate,
           FileSizeBytes   = @FileSizeBytes,
           FileType        = @FileType,
           FileOnDisk      = 'Active',
           FileLastChecked = @RunStamp
    WHERE  $IDENTITY = @NewId;
END
GO

-- ------------------------------------------------------------
-- MarkTaskExecutionFilesMissing
-- Files under @PathRoot not seen by the run at @RunStamp.
-- ------------------------------------------------------------
IF OBJECT_ID('dbo.MarkTaskExecutionFilesMissing', 'P') IS NOT NULL
    DROP PROCEDURE dbo.MarkTaskExecutionFilesMissing;
GO

CREATE PROCEDURE dbo.MarkTaskExecutionFilesMissing
    @PathRoot       NVARCHAR(400),
    @RunStamp       DATETIME,
    @MarkedMissing  INT = NULL OUTPUT
AS
BEGIN
    SET NOCOUNT ON;

    UPDATE dbo.TaskExecutionLog
    SET    FileOnDisk = 'Missing'
    WHERE  FileName IS NOT NULL
      AND  FileOnDisk = 'Active'
      AND  FilePath LIKE @PathRoot + N'%'
      AND  (FileLastChecked IS NULL OR FileLastChecked < @RunStamp);

    SET @MarkedMissing = @@ROWCOUNT;
END
GO

-- ------------------------------------------------------------
-- UpdateTaskHeaderStatus
-- Fails if the task has no TaskHeader row.
-- ------------------------------------------------------------
IF OBJECT_ID('dbo.UpdateTaskHeaderStatus', 'P') IS NOT NULL
    DROP PROCEDURE dbo.UpdateTaskHeaderStatus;
GO

CREATE PROCEDURE dbo.UpdateTaskHeaderStatus
    @TaskNumber     INT,
    @Status         VARCHAR(20),
    @Message        NVARCHAR(500),
    @FileName       NVARCHAR(260) = NULL,
    @FileDate       DATETIME      = NULL,
    @FileCount      INT           = NULL,
    @RunStamp       DATETIME
AS
BEGIN
    SET NOCOUNT ON;

    UPDATE dbo.TaskHeader
    SET    LastChecked   = @RunStamp,
           LastStatus    = @Status,
           LastMessage   = @Message,
           LastFileName  = COALESCE(@FileName,  LastFileName),
           LastFileDate  = COALESCE(@FileDate,  LastFileDate),
           LastFileCount = COALESCE(@FileCount, LastFileCount)
    WHERE  TaskNumber = @TaskNumber;

    IF @@ROWCOUNT = 0
        RAISERROR('UpdateTaskHeaderStatus: TaskNumber %d not found in TaskHeader.', 16, 1, @TaskNumber);
END
GO

-- ------------------------------------------------------------
-- Permissions for the task login
-- ------------------------------------------------------------
GRANT EXECUTE ON dbo.UpsertTaskExecutionFile       TO TaskUser;
GRANT EXECUTE ON dbo.MarkTaskExecutionFilesMissing TO TaskUser;
GRANT EXECUTE ON dbo.UpdateTaskHeaderStatus        TO TaskUser;
GO
