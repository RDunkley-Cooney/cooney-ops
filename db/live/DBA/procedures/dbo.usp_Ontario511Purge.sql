CREATE PROCEDURE dbo.usp_Ontario511Purge
    @Years int = 3
WITH EXECUTE AS OWNER
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Cut datetime = DATEADD(year, -@Years, GETDATE());
    DECLARE @E int, @EH int, @R int, @RH int, @A int, @C int;

    DELETE P FROM dbo.Ontario511EventPoint P JOIN dbo.Ontario511Event E ON E.EventID = P.EventID WHERE E.ClearedAt < @Cut;
    DELETE FROM dbo.Ontario511Event WHERE ClearedAt < @Cut;
    SET @E = @@ROWCOUNT;
    DELETE FROM dbo.Ontario511EventHistory WHERE RecordedAt < @Cut;
    SET @EH = @@ROWCOUNT;
    DELETE P FROM dbo.Ontario511RoadConditionPoint P JOIN dbo.Ontario511RoadCondition R ON R.RoadConditionID = P.RoadConditionID WHERE R.ClearedAt < @Cut;
    DELETE H FROM dbo.Ontario511RoadConditionHistory H JOIN dbo.Ontario511RoadCondition R ON R.RoadConditionID = H.RoadConditionID WHERE R.ClearedAt < @Cut;
    DELETE FROM dbo.Ontario511RoadCondition WHERE ClearedAt < @Cut;
    SET @R = @@ROWCOUNT;
    DELETE FROM dbo.Ontario511RoadConditionHistory WHERE RecordedAt < @Cut;
    SET @RH = @@ROWCOUNT;
    DELETE FROM dbo.Ontario511Alert WHERE ClearedAt < @Cut;
    SET @A = @@ROWCOUNT;
    DELETE P FROM dbo.Ontario511ConstructionPoint P JOIN dbo.Ontario511Construction C ON C.ProjectID = P.ProjectID WHERE C.ClearedAt < @Cut;
    DELETE FROM dbo.Ontario511Construction WHERE ClearedAt < @Cut;
    SET @C = @@ROWCOUNT;

    SELECT @E AS EventsRemoved, @EH AS EventHistoryRemoved, @R AS SegmentsRemoved, @RH AS SegmentHistoryRemoved,
           @A AS AlertsRemoved, @C AS ProjectsRemoved;
END
GO
