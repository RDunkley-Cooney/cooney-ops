CREATE VIEW dbo.vDataHealthWorkList          -- open problems, all checks, one shape
AS
SELECT E.ExceptionID, E.CheckID, C.CheckName, C.Area, C.CheckType, C.Owner, C.DetailTab,
       E.Severity, CAST(CASE E.Severity WHEN 1 THEN 'High' WHEN 2 THEN 'Medium' ELSE 'Low' END AS varchar(6)) AS SeverityName,
       E.ItemType, E.ItemID, E.ItemDate, E.Message,
       E.FirstSeen, E.LastSeen, DATEDIFF(day, E.FirstSeen, GETDATE()) AS DaysOpen, E.TimesReopened,
       C.SortOrder
FROM dbo.DataHealthException E
JOIN dbo.DataHealthCheck C ON C.CheckID = E.CheckID
OUTER APPLY (SELECT TOP 1 R.Status FROM dbo.DataHealthRun R WHERE R.CheckID = C.CheckID ORDER BY R.RunAt DESC, R.RunID DESC) LR
WHERE E.IsOpen = 1 AND C.Enabled = 1
  AND ISNULL(LR.Status, '') <> 'Broken';      -- a broken check's old rows are hidden (its status line says Broken)
GO
