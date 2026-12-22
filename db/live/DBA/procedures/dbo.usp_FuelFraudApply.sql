CREATE PROCEDURE dbo.usp_FuelFraudApply
    @Recount bit = 1            -- 0 when called from usp_FuelTransactionRefresh, which recounts itself
AS
BEGIN
    SET NOCOUNT ON;
    CREATE TABLE #F (ID int NOT NULL PRIMARY KEY);
    IF OBJECT_ID('dbo.vFuelTransactionFraudMatch', 'V') IS NOT NULL
    BEGIN
        INSERT INTO #F (ID)
        SELECT DISTINCT ID FROM (
            SELECT M.CurrentID AS ID FROM dbo.vFuelTransactionFraudMatch AS M WHERE M.CurrentID IS NOT NULL
            UNION SELECT M.LinkedToID FROM dbo.vFuelTransactionFraudMatch AS M
                  WHERE M.LinkedToID IS NOT NULL AND EXISTS (SELECT 1 FROM dbo.FuelTransaction AS L WHERE L.FuelTransactionID = M.LinkedToID)
        ) AS X;
        -- the same purchase in the other tier
        INSERT INTO #F (ID)
        SELECT DISTINCT F.MatchedToID FROM dbo.FuelTransaction AS F JOIN #F ON #F.ID = F.FuelTransactionID
        WHERE F.MatchedToID IS NOT NULL AND F.Direction = 'Truck' AND NOT EXISTS (SELECT 1 FROM #F AS Y WHERE Y.ID = F.MatchedToID);
    END
    UPDATE F SET IsFraud = CASE WHEN #F.ID IS NULL THEN 0 ELSE 1 END
    FROM dbo.FuelTransaction AS F LEFT JOIN #F ON #F.ID = F.FuelTransactionID
    WHERE F.IsFraud <> CASE WHEN #F.ID IS NULL THEN 0 ELSE 1 END;
    IF @Recount = 1
    BEGIN
        EXEC dbo.usp_FuelTransactionCount;
        SELECT COUNT(*) AS FraudRows FROM #F;      -- only when run on its own: the refresh's caller reads the refresh's own result
    END
END
GO
