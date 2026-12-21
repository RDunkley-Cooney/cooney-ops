CREATE VIEW dbo.vFeedDataSource              -- the Match values Kind = Data can use (the Intranet's dropdown)
AS
SELECT Feed, MIN(DataDate) AS FirstDate, MAX(DataDate) AS LastDate, SUM(ItemRows) AS ItemRows, MAX(FirstLoadedAt) AS LastLoadedAt
FROM dbo.vFeedDataDay GROUP BY Feed;
GO
