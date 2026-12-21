CREATE PROCEDURE dbo.usp_FuelTransactionCount
AS
BEGIN
    SET NOCOUNT ON;
    UPDATE F
    SET Counted = CASE
            WHEN F.IsFraud = 1 THEN 0                       -- marked as fraud (2026-12-10)
            WHEN F.Source = 'TankMonitor' THEN 0
            WHEN F.Source = 'Invoice' THEN 1
            WHEN F.Source = 'YardSheet' THEN CASE WHEN F.MatchedToID IS NULL THEN 1 ELSE 0 END
            WHEN F.Direction = 'Truck' AND F.Tier = 'Monthly' THEN CASE WHEN M.Status = 'Closed' OR F.MatchedToID IS NULL THEN 1 ELSE 0 END
            WHEN F.Direction = 'Truck' AND F.Tier = 'Daily'   THEN CASE WHEN M.Status = 'Closed' THEN 0 ELSE 1 END
            ELSE 1 END
    FROM dbo.FuelTransaction AS F
    LEFT JOIN dbo.FuelMonth AS M ON M.MonthStart = DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0);
END
GO
