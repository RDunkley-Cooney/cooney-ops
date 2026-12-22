CREATE VIEW dbo.vFeedRowException
AS
SELECT E.ExceptionID, E.RunID, R.ExpectID, R.FeedName, R.TaskNumber, R.ItemName, R.FinishedAt AS RunFinishedAt,
       E.SourceRow, E.RecordKey, E.FieldName, E.OriginalValue, E.ErrorCode, E.ErrorText, E.DetectedAt,
       E.ResolutionStatus, E.ResolutionNote, E.ResolvedBy, E.ResolvedAt, E.OriginalLine
FROM dbo.FeedRowException E
LEFT JOIN dbo.vFeedRun R ON R.RunID = E.RunID;      -- an Open exception outlives its run (2-year run purge)
GO
