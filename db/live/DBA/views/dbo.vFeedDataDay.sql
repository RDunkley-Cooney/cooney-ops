CREATE VIEW dbo.vFeedDataDay
AS
SELECT Feed, DataDate, SUM(ItemRows) AS ItemRows, MIN(FirstLoadedAt) AS FirstLoadedAt,
       MIN(CompleteAt) AS CompleteAt,       -- first time a file including the day arrived after the day ended (NULL: not yet)
       MAX(CoverFile) AS CoverFile
FROM (
SELECT CAST('Fuel: ' + Source AS varchar(60)) AS Feed, TransDate AS DataDate, COUNT(*) AS ItemRows, MIN(CAST([LoadedAt] AS datetime)) AS FirstLoadedAt, MIN(CASE WHEN CAST([LoadedAt] AS datetime) >= DATEADD(day, 1, CAST(TransDate AS datetime)) THEN CAST([LoadedAt] AS datetime) END) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.[FuelTransaction] WHERE TransDate IS NOT NULL AND ('Fuel: ' + Source) IS NOT NULL
GROUP BY 'Fuel: ' + Source, TransDate
UNION ALL
SELECT CAST('Tank: ' + Site AS varchar(60)) AS Feed, CAST(ReadingTime AS date) AS DataDate, COUNT(*) AS ItemRows, MIN(CAST([LoadedAt] AS datetime)) AS FirstLoadedAt, MIN(CASE WHEN CAST([LoadedAt] AS datetime) >= DATEADD(day, 1, CAST(CAST(ReadingTime AS date) AS datetime)) THEN CAST([LoadedAt] AS datetime) END) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.[FuelTankInventory] WHERE CAST(ReadingTime AS date) IS NOT NULL AND ('Tank: ' + Site) IS NOT NULL
GROUP BY 'Tank: ' + Site, CAST(ReadingTime AS date)
UNION ALL
SELECT CAST('Tank delivery: ' + Site AS varchar(60)) AS Feed, CAST(StartTime AS date) AS DataDate, COUNT(*) AS ItemRows, MIN(CAST([LoadedAt] AS datetime)) AS FirstLoadedAt, MIN(CASE WHEN CAST([LoadedAt] AS datetime) >= DATEADD(day, 1, CAST(CAST(StartTime AS date) AS datetime)) THEN CAST([LoadedAt] AS datetime) END) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.[FuelTankDelivery] WHERE CAST(StartTime AS date) IS NOT NULL AND ('Tank delivery: ' + Site) IS NOT NULL
GROUP BY 'Tank delivery: ' + Site, CAST(StartTime AS date)
UNION ALL
SELECT CAST('Gate: ' + Gate_Location AS varchar(60)) AS Feed, CAST(COALESCE(In_Date, Out_Date) AS date) AS DataDate, COUNT(*) AS ItemRows, MIN(CAST([Date_Log] AS datetime)) AS FirstLoadedAt, MIN(CASE WHEN CAST([Date_Log] AS datetime) >= DATEADD(day, 1, CAST(CAST(COALESCE(In_Date, Out_Date) AS date) AS datetime)) THEN CAST([Date_Log] AS datetime) END) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.[GateData] WHERE CAST(COALESCE(In_Date, Out_Date) AS date) IS NOT NULL AND ('Gate: ' + Gate_Location) IS NOT NULL
GROUP BY 'Gate: ' + Gate_Location, CAST(COALESCE(In_Date, Out_Date) AS date)
UNION ALL
SELECT CAST('PeopleNet driver summary' AS varchar(60)) AS Feed, CAST(ReportDate AS date) AS DataDate, COUNT(*) AS ItemRows, MIN(CAST([ImportDateTime] AS datetime)) AS FirstLoadedAt, MIN(CASE WHEN CAST([ImportDateTime] AS datetime) >= DATEADD(day, 1, CAST(CAST(ReportDate AS date) AS datetime)) THEN CAST([ImportDateTime] AS datetime) END) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.[PNetDriverData] WHERE CAST(ReportDate AS date) IS NOT NULL AND ('PeopleNet driver summary') IS NOT NULL
GROUP BY CAST(ReportDate AS date)
UNION ALL
SELECT CAST('Fuel tax grid' AS varchar(60)) AS Feed, CAST(PeriodEndDate AS date) AS DataDate, COUNT(*) AS ItemRows, MIN(CAST([ImportDateTime] AS datetime)) AS FirstLoadedAt, MIN(CASE WHEN CAST([ImportDateTime] AS datetime) >= DATEADD(day, 1, CAST(CAST(PeriodEndDate AS date) AS datetime)) THEN CAST([ImportDateTime] AS datetime) END) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.[FuelTaxData] WHERE CAST(PeriodEndDate AS date) IS NOT NULL AND ('Fuel tax grid') IS NOT NULL
GROUP BY CAST(PeriodEndDate AS date)
UNION ALL
SELECT CAST('Driver pay: ' + Workbook AS varchar(60)) AS Feed, CAST(PayPeriodEnd AS date) AS DataDate, COUNT(*) AS ItemRows, MIN(CAST([ImportDateTime] AS datetime)) AS FirstLoadedAt, MIN(CASE WHEN CAST([ImportDateTime] AS datetime) >= DATEADD(day, 1, CAST(CAST(PayPeriodEnd AS date) AS datetime)) THEN CAST([ImportDateTime] AS datetime) END) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.[DriverPaySettlement] WHERE CAST(PayPeriodEnd AS date) IS NOT NULL AND ('Driver pay: ' + Workbook) IS NOT NULL
GROUP BY 'Driver pay: ' + Workbook, CAST(PayPeriodEnd AS date)
UNION ALL
SELECT CAST('Broker pay' AS varchar(60)) AS Feed, CAST(PayPeriodEnd AS date) AS DataDate, COUNT(*) AS ItemRows, MIN(CAST([ImportDateTime] AS datetime)) AS FirstLoadedAt, MIN(CASE WHEN CAST([ImportDateTime] AS datetime) >= DATEADD(day, 1, CAST(CAST(PayPeriodEnd AS date) AS datetime)) THEN CAST([ImportDateTime] AS datetime) END) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.[BrokerPaySettlement] WHERE CAST(PayPeriodEnd AS date) IS NOT NULL AND ('Broker pay') IS NOT NULL
GROUP BY CAST(PayPeriodEnd AS date)
UNION ALL
SELECT CAST('Service driver shifts: ' + Vendor AS varchar(60)) AS Feed, CAST(WorkDate AS date) AS DataDate, COUNT(*) AS ItemRows, MIN(CAST([ImportDateTime] AS datetime)) AS FirstLoadedAt, MIN(CASE WHEN CAST([ImportDateTime] AS datetime) >= DATEADD(day, 1, CAST(CAST(WorkDate AS date) AS datetime)) THEN CAST([ImportDateTime] AS datetime) END) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.[ServiceDriverShift] WHERE CAST(WorkDate AS date) IS NOT NULL AND ('Service driver shifts: ' + Vendor) IS NOT NULL
GROUP BY 'Service driver shifts: ' + Vendor, CAST(WorkDate AS date)
UNION ALL
SELECT CAST('Payroll journal' AS varchar(60)) AS Feed, CAST(PeriodEnd AS date) AS DataDate, COUNT(*) AS ItemRows, MIN(CAST([ImportDateTime] AS datetime)) AS FirstLoadedAt, MIN(CASE WHEN CAST([ImportDateTime] AS datetime) >= DATEADD(day, 1, CAST(CAST(PeriodEnd AS date) AS datetime)) THEN CAST([ImportDateTime] AS datetime) END) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.[PayrollJournal] WHERE CAST(PeriodEnd AS date) IS NOT NULL AND ('Payroll journal') IS NOT NULL
GROUP BY CAST(PeriodEnd AS date)
UNION ALL
SELECT CAST('Washes' AS varchar(60)) AS Feed, CAST(WashDate AS date) AS DataDate, COUNT(*) AS ItemRows, MIN(CAST([ImportDateTime] AS datetime)) AS FirstLoadedAt, MIN(CASE WHEN CAST([ImportDateTime] AS datetime) >= DATEADD(day, 1, CAST(CAST(WashDate AS date) AS datetime)) THEN CAST([ImportDateTime] AS datetime) END) AS CompleteAt, CAST(NULL AS nvarchar(260)) AS CoverFile
FROM dbo.[WashLine] WHERE CAST(WashDate AS date) IS NOT NULL AND ('Washes') IS NOT NULL
GROUP BY CAST(WashDate AS date)
UNION ALL
SELECT S.Feed, F.CoverDate, 0, MIN(L.LogDateTime),
       MIN(CASE WHEN L.LogDateTime >= DATEADD(day, 1, CAST(F.CoverDate AS datetime)) THEN L.LogDateTime END), MAX(CAST(L.FileName AS nvarchar(260)))
FROM dbo.FeedFileCoverSource S
JOIN dbo.TaskExecutionLog L ON L.TaskNumber = S.TaskNumber AND L.FileName IS NOT NULL AND UPPER(L.FileName) LIKE S.FileMatch
                           AND L.LogDateTime >= DATEADD(day, -400, GETDATE())
                           AND ISNULL(L.LogMessage, N'') NOT LIKE N'Failed%' AND ISNULL(L.LogMessage, N'') NOT LIKE N'Not ours%'
CROSS APPLY dbo.fnFileCoverDates(L.FileName, COALESCE(L.FileDate, L.LogDateTime)) F
WHERE S.Active = 1
GROUP BY S.Feed, F.CoverDate
UNION ALL
SELECT S.Feed, DATEADD(day, K.number, R.DataFrom), 0, MIN(R.FinishedAt),
       MIN(CASE WHEN R.FinishedAt >= DATEADD(day, K.number + 1, CAST(R.DataFrom AS datetime)) THEN R.FinishedAt END), MAX(R.ItemName)
FROM dbo.FeedFileCoverSource S
JOIN dbo.FeedRun R ON R.TaskNumber = S.TaskNumber AND UPPER(R.ItemName) LIKE S.FileMatch AND R.Result NOT IN ('Failed', 'NotOurs')
                  AND R.DataFrom IS NOT NULL AND R.FinishedAt >= DATEADD(day, -400, GETDATE())
JOIN master.dbo.spt_values K ON K.type = 'P' AND K.number BETWEEN 0 AND 400
                            AND K.number <= DATEDIFF(day, R.DataFrom, ISNULL(R.DataTo, R.DataFrom))
WHERE S.Active = 1
GROUP BY S.Feed, DATEADD(day, K.number, R.DataFrom)
) U
GROUP BY Feed, DataDate;
GO
