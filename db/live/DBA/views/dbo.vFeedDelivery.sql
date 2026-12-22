CREATE VIEW dbo.vFeedDelivery
AS
SELECT D.ExpectID, X.FeedName, X.Category, X.TaskNumber, T.Name AS TaskName, X.Kind, X.Frequency,
       D.SlotDate, D.SlotEnd, DATENAME(weekday, D.SlotDate) AS DayName, D.DueAt, D.Status, D.ReceivedAt, D.Items, D.ItemName, D.Detail,
       CASE WHEN D.ReceivedAt > D.DueAt THEN DATEDIFF(minute, D.DueAt, D.ReceivedAt) END AS MinutesLate,
       D.RefreshedAt
FROM dbo.FeedDelivery D
JOIN dbo.FeedExpectation X ON X.ExpectID = D.ExpectID
LEFT JOIN dbo.TaskHeader T ON T.taskNumber = X.TaskNumber;
GO
