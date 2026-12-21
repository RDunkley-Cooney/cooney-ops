CREATE PROCEDURE dbo.usp_PTORebateClaim_Save
    @PeriodStart        date,
    @PeriodEnd          date,
    @ClaimType          varchar(50),
    @Status             varchar(10),
    @PendingAmount      decimal(12,2) = NULL,
    @ReceivedAmount     decimal(12,2) = NULL,
    @StatusUpdatedOn    date = NULL,
    @SourceFile         varchar(260) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @OldStatus varchar(10), @OldPending decimal(12,2), @OldReceived decimal(12,2), @OldUpdatedOn date;

    SELECT @OldStatus = Status, @OldPending = PendingAmount, @OldReceived = ReceivedAmount, @OldUpdatedOn = StatusUpdatedOn
    FROM dbo.PTORebateClaim WITH (UPDLOCK, HOLDLOCK)
    WHERE PeriodStart = @PeriodStart AND PeriodEnd = @PeriodEnd AND ClaimType = @ClaimType;

    IF @@ROWCOUNT = 0
    BEGIN
        INSERT INTO dbo.PTORebateClaim (PeriodStart, PeriodEnd, ClaimType, Status, PendingAmount, ReceivedAmount, StatusUpdatedOn, SourceFile)
        VALUES (@PeriodStart, @PeriodEnd, @ClaimType, @Status, @PendingAmount, @ReceivedAmount, @StatusUpdatedOn, @SourceFile);
        SELECT 'Inserted' AS Action, CAST(NULL AS varchar(10)) AS OldStatus, CAST(NULL AS decimal(12,2)) AS OldPending,
               CAST(NULL AS decimal(12,2)) AS OldReceived, CAST(NULL AS date) AS OldUpdatedOn;
        RETURN;
    END

    -- An older status sheet never overwrites a newer one
    IF @OldUpdatedOn IS NOT NULL AND @StatusUpdatedOn IS NOT NULL AND @StatusUpdatedOn < @OldUpdatedOn
    BEGIN
        SELECT 'Older' AS Action, @OldStatus AS OldStatus, @OldPending AS OldPending, @OldReceived AS OldReceived, @OldUpdatedOn AS OldUpdatedOn;
        RETURN;
    END

    IF @OldStatus <> @Status
       OR ISNULL(@OldPending, -1) <> ISNULL(@PendingAmount, -1)
       OR ISNULL(@OldReceived, -1) <> ISNULL(@ReceivedAmount, -1)
    BEGIN
        UPDATE dbo.PTORebateClaim
        SET Status = @Status, PendingAmount = @PendingAmount, ReceivedAmount = @ReceivedAmount,
            StatusUpdatedOn = @StatusUpdatedOn, SourceFile = @SourceFile, UpdatedDateTime = GETDATE()
        WHERE PeriodStart = @PeriodStart AND PeriodEnd = @PeriodEnd AND ClaimType = @ClaimType;
        SELECT 'Updated' AS Action, @OldStatus AS OldStatus, @OldPending AS OldPending, @OldReceived AS OldReceived, @OldUpdatedOn AS OldUpdatedOn;
    END
    ELSE
    BEGIN
        -- Same figures: just record the newer "Updated On" date
        IF @StatusUpdatedOn IS NOT NULL AND (@OldUpdatedOn IS NULL OR @StatusUpdatedOn > @OldUpdatedOn)
            UPDATE dbo.PTORebateClaim SET StatusUpdatedOn = @StatusUpdatedOn, SourceFile = @SourceFile
            WHERE PeriodStart = @PeriodStart AND PeriodEnd = @PeriodEnd AND ClaimType = @ClaimType;
        SELECT 'Unchanged' AS Action, @OldStatus AS OldStatus, @OldPending AS OldPending, @OldReceived AS OldReceived, @OldUpdatedOn AS OldUpdatedOn;
    END
END
GO
