CREATE PROCEDURE dbo.usp_PTORebate_Save
    @Unit               varchar(10),
    @RebateMonth        date,
    @Rebate             decimal(14,6),
    @ClaimPeriodStart   date = NULL,
    @ClaimPeriodEnd     date = NULL,
    @SheetName          varchar(50) = NULL,
    @SourceFile         varchar(260) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Old decimal(14,6), @Month date;
    SET @Month = DATEADD(month, DATEDIFF(month, 0, @RebateMonth), 0);

    SELECT @Old = Rebate FROM dbo.PTORebateMonthly WITH (UPDLOCK, HOLDLOCK)
    WHERE Unit = @Unit AND RebateMonth = @Month;

    IF @@ROWCOUNT = 0
    BEGIN
        INSERT INTO dbo.PTORebateMonthly (Unit, RebateMonth, Rebate, ClaimPeriodStart, ClaimPeriodEnd, SheetName, SourceFile)
        VALUES (@Unit, @Month, @Rebate, @ClaimPeriodStart, @ClaimPeriodEnd, @SheetName, @SourceFile);
        SELECT 'Inserted' AS Action, CAST(NULL AS decimal(14,6)) AS OldRebate;
    END
    ELSE IF ABS(@Old - @Rebate) > 0.000001
    BEGIN
        UPDATE dbo.PTORebateMonthly
        SET Rebate = @Rebate, ClaimPeriodStart = @ClaimPeriodStart, ClaimPeriodEnd = @ClaimPeriodEnd,
            SheetName = @SheetName, SourceFile = @SourceFile, UpdatedDateTime = GETDATE()
        WHERE Unit = @Unit AND RebateMonth = @Month;
        SELECT 'Updated' AS Action, @Old AS OldRebate;
    END
    ELSE
        SELECT 'Unchanged' AS Action, @Old AS OldRebate;
END
GO
