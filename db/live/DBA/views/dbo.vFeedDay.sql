CREATE VIEW dbo.vFeedDay          -- one row per feed and day, for the calendar: facts only
AS
SELECT I.ExpectID, X.FeedName, X.Kind,
       CAST(CASE WHEN X.Kind = 'File' THEN 'Arrived' ELSE 'Data day' END AS varchar(10)) AS DayMeans,
       I.ItemDate AS Day,
       CAST(MAX(CASE WHEN I.Result IN ('OK', 'Empty') THEN 1 ELSE 0 END) AS bit) AS Complete,
       CAST(MAX(CASE WHEN I.Result = 'Early' THEN 1 ELSE 0 END) AS bit) AS HasEarlyData,
       CAST(MAX(CASE WHEN I.Result = 'Failed' THEN 1 ELSE 0 END) AS bit) AS HasFailed,
       COUNT(*) AS Items, SUM(ISNULL(I.ItemRows, 0)) AS ItemRows,
       MIN(CASE WHEN I.Result IN ('OK', 'Empty') THEN I.ReceivedAt END) AS CompletedAt,
       MAX(I.ItemName) AS ItemName, MAX(I.Detail) AS Detail
FROM dbo.FeedDeliveryItem I
JOIN dbo.FeedExpectation X ON X.ExpectID = I.ExpectID
GROUP BY I.ExpectID, X.FeedName, X.Kind, I.ItemDate;
GO
