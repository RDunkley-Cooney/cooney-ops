CREATE PROCEDURE dbo.usp_FuelYardPriceSync
    @From  date = NULL,       -- invoices dated on or after this; NULL = the last 60 days
    @Apply bit  = 0,          -- 0 = show what would change; 1 = change it
    @Quiet bit  = 0           -- 1 = no result set (the hourly call from usp_FuelTransactionRefresh, script 07)
AS
BEGIN
    SET NOCOUNT ON;
    SET XACT_ABORT ON;
    IF @From IS NULL SET @From = DATEADD(day, -60, CAST(GETDATE() AS date));

    CREATE TABLE #P (Location varchar(50) NOT NULL, StartDate date NOT NULL, Price decimal(9, 4) NOT NULL, InvoiceNo varchar(30) NULL,
                     PRIMARY KEY (Location, StartDate));
    INSERT INTO #P (Location, StartDate, Price, InvoiceNo)
    SELECT X.Location, X.InvoiceDate, X.Price, X.InvoiceNo
    FROM (SELECT CASE WHEN C.CostSite LIKE 'BEL%' THEN 'Belleville Yard' WHEN C.CostSite LIKE 'BRAN%' THEN 'Branford Yard' END AS Location,
                 V.InvoiceDate, V.InvoiceNo,
                 CAST(ROUND((V.TotalDue - ISNULL(V.HST, 0)) / V.Litres, 4) AS decimal(9, 4)) AS Price,
                 ROW_NUMBER() OVER (PARTITION BY C.CostSite, V.InvoiceDate ORDER BY V.FuelYardInvoiceID DESC) AS rn
          FROM dbo.vFuelYardInvoice V
          JOIN dbo.vFuelYardInvoiceCost C ON C.FuelYardInvoiceID = V.FuelYardInvoiceID
          WHERE V.ProductType = 'Diesel' AND V.Litres > 0 AND V.TotalDue > 0 AND V.InvoiceDate >= @From
            AND (C.CostSite LIKE 'BEL%' OR C.CostSite LIKE 'BRAN%')) X
    WHERE X.rn = 1;

    CREATE TABLE #Plan (Action varchar(10), Location varchar(50), StartDate date, OldPrice decimal(9, 4), NewPrice decimal(9, 4), InvoiceNo varchar(30));
    INSERT INTO #Plan
    SELECT CASE WHEN F.FuelPriceID IS NULL THEN 'Insert' ELSE 'Update' END, P.Location, P.StartDate, F.Price, P.Price, P.InvoiceNo
    FROM #P P
    OUTER APPLY (SELECT TOP 1 F.FuelPriceID, F.Price FROM dbo.FuelPrice F
                 WHERE F.Location = P.Location AND F.StartDate = P.StartDate ORDER BY F.FuelPriceID) F
    WHERE F.FuelPriceID IS NULL OR ABS(F.Price - P.Price) >= 0.00005;

    IF @Apply = 1 AND EXISTS (SELECT 1 FROM #Plan)
    BEGIN
        BEGIN TRANSACTION;
        UPDATE F SET Price = P.NewPrice
        FROM dbo.FuelPrice F JOIN #Plan P ON P.Action = 'Update' AND F.Location = P.Location AND F.StartDate = P.StartDate;
        INSERT INTO dbo.FuelPrice (StartDate, Location, Price)
        SELECT StartDate, Location, NewPrice FROM #Plan WHERE Action = 'Insert';
        INSERT INTO dbo.FuelPriceChangeLog (Action, Location, StartDate, OldPrice, NewPrice, InvoiceNo, Reason)
        SELECT Action, Location, StartDate, OldPrice, NewPrice, InvoiceNo, N'From the delivery invoice (unit price + non-HST taxes)' FROM #Plan;
        COMMIT TRANSACTION;
    END

    IF @Quiet = 1 RETURN;
    SELECT CASE WHEN @Apply = 1 THEN 'Done' ELSE 'Would' END AS Mode, Action, Location, StartDate, OldPrice, NewPrice, InvoiceNo
    FROM #Plan ORDER BY Location, StartDate;
END
GO
