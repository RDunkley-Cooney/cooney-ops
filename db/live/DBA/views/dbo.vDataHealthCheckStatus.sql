CREATE VIEW dbo.vDataHealthCheckStatus       -- one row per check: the summary lines
AS
SELECT C.CheckID, C.CheckName, C.Area, C.CheckType, C.Severity,
       CAST(CASE C.Severity WHEN 1 THEN 'High' WHEN 2 THEN 'Medium' ELSE 'Low' END AS varchar(6)) AS SeverityName,
       C.Owner, C.DetailTab, C.MaxItems, C.Enabled, C.Description, C.SortOrder,
       R.RunAt AS LastRunAt,
       CAST(CASE WHEN C.Enabled = 0 THEN 'Disabled' ELSE ISNULL(R.Status, 'Not run') END AS varchar(10)) AS Status,
       R.Found AS LastFound, R.Message AS RunMessage,
       (SELECT COUNT(*) FROM dbo.DataHealthException E WHERE E.CheckID = C.CheckID AND E.IsOpen = 1) AS OpenItems,
       (SELECT COUNT(*) FROM dbo.DataHealthException E WHERE E.CheckID = C.CheckID AND E.IsOpen = 1
                                                         AND E.FirstSeen >= DATEADD(day, -1, GETDATE())) AS NewToday
FROM dbo.DataHealthCheck C
OUTER APPLY (SELECT TOP 1 RunAt, Status, Found, Message FROM dbo.DataHealthRun R WHERE R.CheckID = C.CheckID ORDER BY RunAt DESC, RunID DESC) R;
GO
