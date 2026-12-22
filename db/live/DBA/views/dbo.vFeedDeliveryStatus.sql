CREATE VIEW dbo.vFeedDeliveryStatus        -- one row per expectation
AS
SELECT X.ExpectID, X.FeedName, X.Category, X.TaskNumber, T.Name AS TaskName, X.Kind, X.Match, X.Frequency, X.WeekDay, X.IntervalDays,
       X.DueDays, X.DueTime, X.MinCount, X.AllowEmpty, X.Active, X.Note,
       L.SlotDate AS LatestSlot, L.Status AS LatestStatus, L.DueAt AS LatestDueAt,
       (SELECT MAX(I.ReceivedAt) FROM dbo.FeedDeliveryItem I WHERE I.ExpectID = X.ExpectID AND I.Result IN ('OK', 'Empty')) AS LastReceivedAt,
       (SELECT MAX(I.ItemDate) FROM dbo.FeedDeliveryItem I WHERE I.ExpectID = X.ExpectID AND I.Result IN ('OK', 'Empty')) AS LastItemDate,
       (SELECT MIN(D.DueAt) FROM dbo.FeedDelivery D WHERE D.ExpectID = X.ExpectID AND D.Status = 'Waiting') AS NextDueAt,
       W.Received7, W.Late7, W.Problems7, W.Received30, W.Late30, W.Problems30,
       CAST(CASE WHEN W.Slots30 > 0 THEN 100.0 * (W.Received30 + W.Late30) / W.Slots30 END AS decimal(5, 1)) AS OnFile30Pct
FROM dbo.FeedExpectation X
LEFT JOIN dbo.TaskHeader T ON T.taskNumber = X.TaskNumber
OUTER APPLY (SELECT TOP 1 D.SlotDate, D.Status, D.DueAt FROM dbo.FeedDelivery D
             WHERE D.ExpectID = X.ExpectID AND D.Status <> 'Waiting' ORDER BY D.SlotDate DESC) L
OUTER APPLY (SELECT SUM(CASE WHEN D.SlotDate >= DATEADD(day, -7, CAST(GETDATE() AS date)) AND D.Status = 'Received' THEN 1 ELSE 0 END) AS Received7,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -7, CAST(GETDATE() AS date)) AND D.Status = 'Late' THEN 1 ELSE 0 END) AS Late7,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -7, CAST(GETDATE() AS date)) AND D.Status IN ('Missing', 'Failed', 'Empty', 'Partial') THEN 1 ELSE 0 END) AS Problems7,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -30, CAST(GETDATE() AS date)) AND D.Status = 'Received' THEN 1 ELSE 0 END) AS Received30,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -30, CAST(GETDATE() AS date)) AND D.Status = 'Late' THEN 1 ELSE 0 END) AS Late30,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -30, CAST(GETDATE() AS date)) AND D.Status IN ('Missing', 'Failed', 'Empty', 'Partial') THEN 1 ELSE 0 END) AS Problems30,
                    SUM(CASE WHEN D.SlotDate >= DATEADD(day, -30, CAST(GETDATE() AS date)) AND D.Status NOT IN ('Waiting', 'Not expected') THEN 1 ELSE 0 END) AS Slots30
             FROM dbo.FeedDelivery D WHERE D.ExpectID = X.ExpectID AND X.Frequency <> 'Interval') W;
GO
