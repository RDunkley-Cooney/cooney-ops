CREATE VIEW dbo.vTaskRun
AS
WITH S AS (                 -- every start, and the next start of the same task
    SELECT D.taskID AS RunID, D.taskNumber AS TaskNumber, D.ServerName, D.Description, D.TaskTime AS StartedAt,
           (SELECT MIN(N.TaskTime) FROM dbo.TaskDetails N
            WHERE N.taskNumber = D.taskNumber AND N.TaskStep = 'Start Task' AND N.TaskTime > D.TaskTime) AS NextStartAt
    FROM dbo.TaskDetails D
    WHERE D.TaskStep = 'Start Task'
),
R AS (                      -- its end: the first End Task after it, before the next start
    SELECT S.*, E.EndedAt
    FROM S
    OUTER APPLY (SELECT TOP 1 X.TaskTime AS EndedAt FROM dbo.TaskDetails X
                 WHERE X.taskNumber = S.TaskNumber AND X.TaskStep = 'End Task' AND X.TaskTime >= S.StartedAt
                   AND (S.NextStartAt IS NULL OR X.TaskTime < S.NextStartAt)
                 ORDER BY X.TaskTime) E
),
U AS (                      -- how long the task usually takes: its longest finished run, last 60 days
    SELECT TaskNumber, MAX(DATEDIFF(second, StartedAt, EndedAt)) AS LongestSeconds
    FROM R WHERE EndedAt IS NOT NULL AND StartedAt >= DATEADD(day, -60, GETDATE())
    GROUP BY TaskNumber
),
L AS (                      -- the run's log lines
    SELECT R.*, W.WinEnd, G.Errors, G.Warnings, G.LastLogAt, F.FailedMsg, ST.StatusLine, LL.LastMessage
    FROM R
    CROSS APPLY (SELECT CASE WHEN R.EndedAt IS NOT NULL THEN DATEADD(second, 5, R.EndedAt)
                             ELSE COALESCE(R.NextStartAt, GETDATE()) END AS WinEnd) W
    OUTER APPLY (SELECT SUM(CASE WHEN X.LogLevel = 'ERROR' THEN 1 ELSE 0 END) AS Errors,
                        SUM(CASE WHEN X.LogLevel = 'WARNING' THEN 1 ELSE 0 END) AS Warnings,
                        MAX(X.LogDateTime) AS LastLogAt
                 FROM dbo.TaskExecutionLog X
                 WHERE X.TaskNumber = R.TaskNumber AND X.LogDateTime >= R.StartedAt AND X.LogDateTime < W.WinEnd
                   AND (R.NextStartAt IS NULL OR X.LogDateTime < R.NextStartAt)) G
    OUTER APPLY (SELECT TOP 1 CAST(LEFT(X.LogMessage, 300) AS nvarchar(300)) AS FailedMsg
                 FROM dbo.TaskExecutionLog X
                 WHERE X.TaskNumber = R.TaskNumber AND X.LogDateTime >= R.StartedAt AND X.LogDateTime < W.WinEnd
                   AND (R.NextStartAt IS NULL OR X.LogDateTime < R.NextStartAt) AND X.LogMessage LIKE 'TASK FAILED%'
                 ORDER BY X.LogDateTime) F
    OUTER APPLY (SELECT TOP 1 CAST(LEFT(X.LogMessage, 300) AS nvarchar(300)) AS StatusLine
                 FROM dbo.TaskExecutionLog X
                 WHERE X.TaskNumber = R.TaskNumber AND X.LogDateTime >= R.StartedAt AND X.LogDateTime < W.WinEnd
                   AND (R.NextStartAt IS NULL OR X.LogDateTime < R.NextStartAt) AND X.LogMessage LIKE 'Status: %'
                 ORDER BY X.LogDateTime DESC) ST
    OUTER APPLY (SELECT TOP 1 CAST(LEFT(X.LogMessage, 300) AS nvarchar(300)) AS LastMessage
                 FROM dbo.TaskExecutionLog X
                 WHERE X.TaskNumber = R.TaskNumber AND X.LogDateTime >= R.StartedAt AND X.LogDateTime < W.WinEnd
                   AND (R.NextStartAt IS NULL OR X.LogDateTime < R.NextStartAt)
                 ORDER BY X.LogDateTime DESC) LL
),
V AS (
    SELECT L.*, U.LongestSeconds,
           CASE WHEN ISNULL(3 * U.LongestSeconds, 0) > 3600 THEN 3 * U.LongestSeconds ELSE 3600 END AS StopAfterSeconds,
           CASE WHEN L.StatusLine IS NOT NULL
                THEN SUBSTRING(L.StatusLine, 9, CHARINDEX(' ', L.StatusLine + ' ', 9) - 9) END AS StatusWord
    FROM L LEFT JOIN U ON U.TaskNumber = L.TaskNumber
),
Z AS (
    SELECT V.*,
           CAST(CASE WHEN V.EndedAt IS NOT NULL THEN
                         CASE WHEN V.FailedMsg IS NOT NULL OR V.StatusWord = 'FAILED' THEN 'Failed'
                              WHEN V.StatusWord = 'WARNING' THEN 'Warning'
                              WHEN V.StatusWord = 'OK' THEN 'OK'
                              WHEN ISNULL(V.Errors, 0) > 0 THEN 'Failed'
                              WHEN ISNULL(V.Warnings, 0) > 0 THEN 'Warning'
                              ELSE 'OK' END
                     WHEN V.FailedMsg IS NOT NULL THEN 'Failed'
                     WHEN V.NextStartAt IS NOT NULL THEN 'Stopped'
                     WHEN DATEDIFF(second, V.StartedAt, GETDATE()) > V.StopAfterSeconds THEN 'Stopped'
                     ELSE 'Running' END AS varchar(10)) AS Status
    FROM V
)
SELECT Z.RunID, Z.TaskNumber, T.Name AS TaskName, Z.ServerName, Z.Description,
       Z.StartedAt, Z.EndedAt,
       DATEDIFF(second, Z.StartedAt, COALESCE(Z.EndedAt, CASE WHEN Z.Status = 'Running' THEN GETDATE() END, Z.LastLogAt, Z.StartedAt)) AS Seconds,
       Z.Status,
       CAST(CASE Z.Status
                 WHEN 'Failed'  THEN COALESCE(Z.FailedMsg, Z.StatusLine, CAST(Z.Errors AS nvarchar(10)) + N' error(s) logged')
                 WHEN 'Warning' THEN COALESCE(Z.StatusLine, CAST(Z.Warnings AS nvarchar(10)) + N' warning(s) logged')
                 WHEN 'Stopped' THEN N'No end recorded'
                                     + CASE WHEN Z.NextStartAt IS NOT NULL
                                            THEN N'; the next run started ' + CONVERT(nvarchar(16), Z.NextStartAt, 120)
                                            ELSE N' after ' + CAST(DATEDIFF(minute, Z.StartedAt, GETDATE()) AS nvarchar(10))
                                                 + N' min (it normally takes under '
                                                 + CAST(CEILING(ISNULL(Z.LongestSeconds, 0) / 60.0) AS nvarchar(10)) + N' min)' END
                                     + ISNULL(N'. Last line: ' + Z.LastMessage, N'')
                 WHEN 'Running' THEN N'Running for ' + CAST(DATEDIFF(minute, Z.StartedAt, GETDATE()) AS nvarchar(10)) + N' min'
            END AS nvarchar(700)) AS Reason,
       ISNULL(Z.Errors, 0) AS Errors, ISNULL(Z.Warnings, 0) AS Warnings,
       Z.LastLogAt, Z.LastMessage, Z.NextStartAt, Z.LongestSeconds AS UsualLongestSeconds
FROM Z
LEFT JOIN dbo.TaskHeader T ON T.taskNumber = Z.TaskNumber;
GO
