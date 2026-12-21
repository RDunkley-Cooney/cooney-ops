CREATE PROCEDURE dbo.usp_MaintenanceSnapshot_Capture
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @d date = CAST(GETDATE() AS date);

    -- PM rows for in-scope assets: same rule as the Maintenance pages (a unit in VehicleAssetInfo / TrailerAssetInfo
    -- and Active, or marked Include on Missing Assets; an Exclude always wins).
    ;WITH pm AS (
        SELECT a.[Unit], a.[Component],
               CASE WHEN a.[Due %] IS NULL THEN NULL WHEN a.[Due %] > 100 THEN 'Overdue' WHEN a.[Due %] >= 90 THEN 'Due Soon' ELSE 'OK' END AS St,
               CASE WHEN ISNULL(a.[Unit Type], '') LIKE '%trailer%' THEN ta.Active ELSE va.Active END AS AssetActive,
               CASE WHEN ISNULL(a.[Unit Type], '') LIKE '%trailer%' THEN ta.Number ELSE va.Number END AS AssetNo,
               ex.Decision
        FROM dbo.PMDue a
        OUTER APPLY (SELECT TOP 1 v.Number, v.Active FROM dbo.VehicleAssetInfo v
                     WHERE (v.Number = a.[Unit] OR v.Number + 'T' = a.[Unit]) AND ISNULL(a.[Unit Type], '') NOT LIKE '%trailer%'
                     ORDER BY CASE WHEN v.Number = a.[Unit] THEN 0 ELSE 1 END) va
        OUTER APPLY (SELECT TOP 1 t.Number, t.Active FROM dbo.TrailerAssetInfo t
                     WHERE t.Number = a.[Unit] AND ISNULL(a.[Unit Type], '') LIKE '%trailer%') ta
        OUTER APPLY (SELECT TOP 1 x.Decision FROM dbo.AssetExceptions x WHERE x.Unit = a.[Unit]) ex
    ), keep AS (
        SELECT * FROM pm
        WHERE ISNULL(Decision, '') <> 'Exclude'
          AND ((AssetNo IS NOT NULL AND ISNULL(AssetActive, 1) <> 0) OR Decision = 'Include')
    ), p AS (
        SELECT COUNT(*) AS Items, COUNT(DISTINCT Unit) AS Units,
               SUM(CASE WHEN St = 'Overdue'  THEN 1 ELSE 0 END) AS Ov,
               SUM(CASE WHEN St = 'Due Soon' THEN 1 ELSE 0 END) AS Ds,
               SUM(CASE WHEN St = 'OK'       THEN 1 ELSE 0 END) AS Ok,
               SUM(CASE WHEN Component LIKE '%Annual%' THEN 1 ELSE 0 END) AS AItems,
               SUM(CASE WHEN Component LIKE '%Annual%' AND St = 'Overdue'  THEN 1 ELSE 0 END) AS AOv,
               SUM(CASE WHEN Component LIKE '%Annual%' AND St = 'Due Soon' THEN 1 ELSE 0 END) AS ADs
        FROM keep
    ), w AS (
        SELECT COUNT(*) AS N, COUNT(DISTINCT [Unit]) AS U,
               SUM(CASE WHEN [Days Open] > 30 THEN 1 ELSE 0 END) AS O30,
               SUM(CASE WHEN [Days Open] > 60 THEN 1 ELSE 0 END) AS O60,
               SUM(CASE WHEN [Days Open] > 90 THEN 1 ELSE 0 END) AS O90,
               CAST(AVG(CAST([Days Open] AS float)) AS decimal(9,1)) AS Av
        FROM dbo.OpenWorkOrders
    )
    SELECT p.*, w.* INTO #snap FROM p CROSS JOIN w;

    DELETE FROM dbo.MaintenanceSnapshot WHERE SnapshotDate = @d;
    INSERT INTO dbo.MaintenanceSnapshot (SnapshotDate, CapturedAt, PmItems, PmUnits, PmOverdue, PmDueSoon, PmOk,
        AnnualItems, AnnualOverdue, AnnualDueSoon, OpenWOs, OpenWOUnits, OpenWOOver30, OpenWOOver60, OpenWOOver90, OpenWOAvgDays)
    SELECT @d, GETDATE(), ISNULL(Items,0), ISNULL(Units,0), ISNULL(Ov,0), ISNULL(Ds,0), ISNULL(Ok,0),
           ISNULL(AItems,0), ISNULL(AOv,0), ISNULL(ADs,0), ISNULL(N,0), ISNULL(U,0), ISNULL(O30,0), ISNULL(O60,0), ISNULL(O90,0), Av
    FROM #snap;
    DROP TABLE #snap;
END
GO
