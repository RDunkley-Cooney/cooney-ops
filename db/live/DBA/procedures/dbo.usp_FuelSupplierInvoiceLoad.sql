CREATE PROCEDURE dbo.usp_FuelSupplierInvoiceLoad
    @LoadID uniqueidentifier
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    DECLARE @ins int = 0, @upd int = 0, @same int = 0;

    -- one row per invoice in the load (the last one listed wins)
    SELECT * INTO #S FROM (SELECT S.*, ROW_NUMBER() OVER (PARTITION BY S.Supplier, S.InvoiceNo ORDER BY S.StagedAt DESC) AS rn
                           FROM dbo.FuelSupplierInvoiceStage S WHERE S.LoadID = @LoadID) X WHERE X.rn = 1;

    BEGIN TRANSACTION;
    UPDATE T SET InvoiceDate = S.InvoiceDate, LastTransDate = S.LastTransDate, PeriodStart = S.PeriodStart, PeriodEnd = S.PeriodEnd,
                 Company = S.Company, TransactionFee = ISNULL(S.TransactionFee, 0), DefTotal = ISNULL(S.DefTotal, 0),
                 ReeferTotal = ISNULL(S.ReeferTotal, 0), Oil = ISNULL(S.Oil, 0), CashAdvance = ISNULL(S.CashAdvance, 0),
                 MoneyCode = ISNULL(S.MoneyCode, 0), ManualCharge = ISNULL(S.ManualCharge, 0), SubTotal = S.SubTotal, Tax = S.Tax,
                 InvoiceAmount = S.InvoiceAmount, Currency = S.Currency, Status = S.Status, SourceFile = S.SourceFile, UpdatedAt = GETDATE()
    FROM dbo.FuelSupplierInvoice T JOIN #S S ON S.Supplier = T.Supplier AND S.InvoiceNo = T.InvoiceNo
    WHERE NOT (T.InvoiceDate = S.InvoiceDate AND T.PeriodStart = S.PeriodStart AND T.PeriodEnd = S.PeriodEnd
               AND T.SubTotal = S.SubTotal AND T.Tax = S.Tax AND T.InvoiceAmount = S.InvoiceAmount
               AND T.DefTotal = ISNULL(S.DefTotal, 0) AND T.TransactionFee = ISNULL(S.TransactionFee, 0)
               AND ISNULL(T.Status, '') = ISNULL(S.Status, '') AND ISNULL(T.LastTransDate, '19000101') = ISNULL(S.LastTransDate, '19000101'));
    SET @upd = @@ROWCOUNT;

    INSERT INTO dbo.FuelSupplierInvoice (Supplier, InvoiceNo, InvoiceDate, LastTransDate, PeriodStart, PeriodEnd, Company, TransactionFee, DefTotal,
                                         ReeferTotal, Oil, CashAdvance, MoneyCode, ManualCharge, SubTotal, Tax, InvoiceAmount, Currency, Status, SourceFile)
    SELECT S.Supplier, S.InvoiceNo, S.InvoiceDate, S.LastTransDate, S.PeriodStart, S.PeriodEnd, S.Company, ISNULL(S.TransactionFee, 0), ISNULL(S.DefTotal, 0),
           ISNULL(S.ReeferTotal, 0), ISNULL(S.Oil, 0), ISNULL(S.CashAdvance, 0), ISNULL(S.MoneyCode, 0), ISNULL(S.ManualCharge, 0),
           S.SubTotal, S.Tax, S.InvoiceAmount, S.Currency, S.Status, S.SourceFile
    FROM #S S
    WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelSupplierInvoice T WHERE T.Supplier = S.Supplier AND T.InvoiceNo = S.InvoiceNo);
    SET @ins = @@ROWCOUNT;

    DELETE FROM dbo.FuelSupplierInvoiceStage WHERE LoadID = @LoadID OR StagedAt < DATEADD(day, -2, GETDATE());
    COMMIT TRANSACTION;

    SELECT @same = COUNT(*) - @ins - @upd FROM #S;
    SELECT @ins AS Inserted, @upd AS Updated, @same AS Unchanged;
END
GO
