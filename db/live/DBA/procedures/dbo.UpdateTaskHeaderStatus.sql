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
