CREATE PROCEDURE dbo.usp_FuelMonthSet
    @MonthStart date, @Status varchar(12), @By varchar(50), @Notes varchar(1000) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    IF @Status NOT IN ('Open', 'Reconciled', 'Closed') BEGIN RAISERROR('Status must be Open, Reconciled or Closed.', 16, 1); RETURN; END
    SET @MonthStart = DATEADD(month, DATEDIFF(month, 0, @MonthStart), 0);

    IF NOT EXISTS (SELECT 1 FROM dbo.FuelMonth WHERE MonthStart = @MonthStart)
        INSERT INTO dbo.FuelMonth (MonthStart, Status) VALUES (@MonthStart, 'Open');

    UPDATE dbo.FuelMonth
    SET Status = @Status,
        ReconciledBy = CASE WHEN @Status IN ('Reconciled', 'Closed') AND ReconciledBy IS NULL THEN @By WHEN @Status = 'Open' THEN NULL ELSE ReconciledBy END,
        ReconciledAt = CASE WHEN @Status IN ('Reconciled', 'Closed') AND ReconciledAt IS NULL THEN GETDATE() WHEN @Status = 'Open' THEN NULL ELSE ReconciledAt END,
        ClosedBy = CASE WHEN @Status = 'Closed' THEN @By ELSE NULL END,
        ClosedAt = CASE WHEN @Status = 'Closed' THEN GETDATE() ELSE NULL END,
        Notes = COALESCE(@Notes, Notes), UpdatedBy = @By, UpdatedAt = GETDATE()
    WHERE MonthStart = @MonthStart;

    EXEC dbo.usp_FuelTransactionCount;
    SELECT * FROM dbo.FuelMonth WHERE MonthStart = @MonthStart;
END
GO
