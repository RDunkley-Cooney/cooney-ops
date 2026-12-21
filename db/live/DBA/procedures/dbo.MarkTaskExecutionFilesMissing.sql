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
