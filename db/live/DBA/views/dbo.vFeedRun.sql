CREATE VIEW dbo.vFeedRun
AS
SELECT R.RunID, R.RunGroupID, X.ExpectID, X.FeedName, R.TaskNumber, T.Name AS TaskName, R.ServerName, R.SourceType, R.ItemName,
       R.StartedAt, R.FinishedAt, DATEDIFF(second, R.StartedAt, R.FinishedAt) AS Seconds,
       R.RowsReceived, R.RowsInserted, R.RowsUpdated, R.RowsRejected, R.RowsDuplicate, R.RowsSkipped,
       C.Accounted,
       CAST(CASE WHEN R.Result = 'Failed' THEN 'Failed'
                 WHEN R.RowsReceived IS NOT NULL AND C.Accounted <> R.RowsReceived THEN 'Failed'
                 WHEN ISNULL(R.RowsRejected, 0) > 0 THEN 'Partial'
                 ELSE 'Complete' END AS varchar(10)) AS Status,
       CAST(CASE WHEN R.Result = 'Failed' THEN ISNULL(R.Detail, N'the import failed this file')
                 WHEN R.RowsReceived IS NOT NULL AND C.Accounted <> R.RowsReceived
                 THEN N'counts don''t add up: received ' + CAST(R.RowsReceived AS nvarchar(10)) + N', accounted ' + CAST(C.Accounted AS nvarchar(10))
                 WHEN R.RowsReceived IS NULL THEN N'counts not recorded' + ISNULL(N': ' + R.Detail, N'')
                 WHEN ISNULL(R.RowsRejected, 0) > 0 THEN CAST(R.RowsRejected AS nvarchar(10)) + N' row(s) rejected'
                 WHEN R.Result = 'NotOurs' THEN N'not ours: ' + ISNULL(R.Detail, N'')
                 WHEN R.RowsReceived = 0 THEN N'no data in the file'
                 WHEN R.RowsDuplicate = R.RowsReceived THEN N'every row already loaded'
                 ELSE NULL END AS nvarchar(1000)) AS StatusDetail,
       R.Result, R.Detail, R.DataFrom, R.DataTo, R.FileHash, R.FileSizeBytes, R.FileDate, R.ArchivePath, R.ParentRunID,
       S.SameFileAsRunID,                               -- an earlier run of the very same file (same hash)
       CAST(0 AS bit) AS Stalled
FROM dbo.FeedRun R
LEFT JOIN dbo.TaskHeader T ON T.taskNumber = R.TaskNumber
CROSS APPLY (SELECT ISNULL(R.RowsInserted, 0) + ISNULL(R.RowsUpdated, 0) + ISNULL(R.RowsRejected, 0)
                    + ISNULL(R.RowsDuplicate, 0) + ISNULL(R.RowsSkipped, 0) AS Accounted) C
OUTER APPLY (SELECT TOP 1 E.ExpectID, E.FeedName FROM dbo.FeedExpectation E      -- same match as FeedDeliveryItem; most specific first
             WHERE E.Kind = 'File' AND E.TaskNumber = R.TaskNumber AND UPPER(R.ItemName) LIKE E.Match
             ORDER BY E.Active DESC, LEN(E.Match) DESC) X
OUTER APPLY (SELECT MIN(R2.RunID) AS SameFileAsRunID FROM dbo.FeedRun R2
             WHERE R.FileHash IS NOT NULL AND R2.FileHash = R.FileHash AND R2.RunID < R.RunID) S;
GO
