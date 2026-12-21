CREATE PROCEDURE [dbo].[USP_REPLENISHMENT_PROCESS] AS
BEGIN
-- This will run through all items with replenishment settings and update their replenishment points. This is intended
-- to initially be called from the Inven/Requisition List/Automatic requisitions form when the user runs the requisition
-- report for the automatic requisitions. It can also be set up as a scheduled task within SQL Server.

DECLARE @ITEMID INTEGER
DECLARE [REP_CURSOR] CURSOR FAST_FORWARD FOR SELECT [ITEMID] FROM [dbo].[ITEM_REPLENISHMENT] WITH (NOLOCK) WHERE [SERVICE_LEVEL] >= 50
OPEN [REP_CURSOR]

FETCH NEXT FROM [REP_CURSOR]
INTO @ITEMID;

WHILE @@FETCH_STATUS = 0
BEGIN
EXEC [dbo].[USP_REPLENISHMENT_GET] @ITEMID, 0

FETCH NEXT FROM [REP_CURSOR]
INTO @ITEMID;
END;
END;
GO
