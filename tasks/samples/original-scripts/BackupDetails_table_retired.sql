-- Retired table (no longer written to). Kept for reference only.
-- Backups now record into TaskHeader / TaskDetails / TaskExecutionLog.
CREATE TABLE [dbo].[BackupDetails](
	[FileDate] [date] NULL,
	[FileName] [varchar](max) NULL,
	[FileSize] [decimal](10, 2) NULL,
	[FileUnit] [varchar](max) NULL,
	[FileType] [varchar](max) NULL,
	[JobType] [varchar](max) NULL,
	[JobRunDateTime] [datetime] NULL,
	[FileOnDisk] [varchar](max) NULL,
	[FilePath] [nvarchar](400) NULL,
	[FileSizeBytes] [bigint] NULL,
	[LastChecked] [datetime] NULL
) ON [PRIMARY] TEXTIMAGE_ON [PRIMARY]
GO
