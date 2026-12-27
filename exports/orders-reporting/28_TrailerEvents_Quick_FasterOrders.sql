/*
    28_TrailerEvents_Quick_FasterOrders.sql   (2026-12-27)   Run on CnySQL1 in DBA as an admin. Safe to re-run.

    usp_RefreshOrderTrailerEvents, quick mode: 96 of the quick order refresh's 102 seconds. It found the live orders through TMW's
    big order view (94.2 s); reading orderheader directly gives the same rows in 0.1 s (Check_TrailerEvents_Timing.sql, 2026-12-27:
    918 rows each way, no differences).

    Changes only that part of the procedure as it is on the server, so anything else in the live copy, and its grants, stay as they are.
    If the part to change is not found exactly once, it stops and changes nothing. Full mode still uses the view, as before.

    To undo: run db/live/DBA/procedures/dbo.usp_RefreshOrderTrailerEvents.sql (its git version before 2026-12-27) with CREATE changed to ALTER.
*/
USE [DBA];
GO
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON;
GO
SET NOCOUNT ON;
DECLARE @Def nvarchar(max), @Old1 nvarchar(max), @New1 nvarchar(max), @Old2 nvarchar(max), @New2 nvarchar(max), @LF nchar(1), @At int;
SET @LF = NCHAR(10);
SET @Def = REPLACE(OBJECT_DEFINITION(OBJECT_ID('dbo.usp_RefreshOrderTrailerEvents')), NCHAR(13) + NCHAR(10), @LF);

-- in the four pieces below ~ stands for a quote
SET @Old1 = N'      FROM [Transit_Live].[dbo].[stops] AS S2 WITH (NOLOCK)
      WHERE S2.ord_hdrnumber IN (
            SELECT [Order Header Number]
            FROM [Transit_Live].[dbo].[vTTSTMW_OrderandInvoiceInformation_Custom] WITH (NOLOCK)
            WHERE [Delivery Date Only] >= ~~~~20250101~~~~
              AND [Order Status] <> ~~~~MST~~~~
              AND [RevType1] = ~~~~CBS~~~~
              AND [Order Header Number] > 0 /*QUICK_ORD*/)) AS M';
SET @New1 = N'      /*LIVE_ORDERS*/) AS M';
SET @Old2 = N'            SET @Sql = REPLACE(@Sql, N~/*QUICK_ORD*/~, @QOrd);';
SET @New2 = N'            -- quick reads orderheader directly: finding the live orders through the TMW order view took 94 s, this 0.1 s, same rows (2026-12-27)
            SET @Sql = REPLACE(@Sql, N~/*LIVE_ORDERS*/~, CASE WHEN @Quick = 1 THEN
N~FROM [Transit_Live].[dbo].[orderheader] AS O WITH (NOLOCK)
      JOIN [Transit_Live].[dbo].[stops] AS S2 WITH (NOLOCK) ON S2.ord_hdrnumber = O.ord_hdrnumber
      WHERE O.ord_revtype1 = ~~~~CBS~~~~ AND O.ord_status <> ~~~~MST~~~~ AND O.ord_hdrnumber > 0~ + REPLACE(@QOrd, N~[Order Header Number]~, N~O.ord_hdrnumber~)
            ELSE
N~FROM [Transit_Live].[dbo].[stops] AS S2 WITH (NOLOCK)
      WHERE S2.ord_hdrnumber IN (
            SELECT [Order Header Number]
            FROM [Transit_Live].[dbo].[vTTSTMW_OrderandInvoiceInformation_Custom] WITH (NOLOCK)
            WHERE [Delivery Date Only] >= ~~~~20250101~~~~
              AND [Order Status] <> ~~~~MST~~~~
              AND [RevType1] = ~~~~CBS~~~~
              AND [Order Header Number] > 0)~ END);';
SELECT @Old1 = REPLACE(REPLACE(@Old1, NCHAR(13), N''), N'~', NCHAR(39)), @New1 = REPLACE(REPLACE(@New1, NCHAR(13), N''), N'~', NCHAR(39)),
       @Old2 = REPLACE(REPLACE(@Old2, NCHAR(13), N''), N'~', NCHAR(39)), @New2 = REPLACE(REPLACE(@New2, NCHAR(13), N''), N'~', NCHAR(39));

IF @Def IS NULL
    RAISERROR('STOPPED, nothing changed: the procedure was not found, or this login cannot read it.', 16, 1);
ELSE IF CHARINDEX(N'/*LIVE_ORDERS*/', @Def) > 0
    PRINT 'Already done: nothing changed.';
ELSE IF DATALENGTH(@Def) - DATALENGTH(REPLACE(@Def, @Old1, N'')) <> DATALENGTH(@Old1)
     OR DATALENGTH(@Def) - DATALENGTH(REPLACE(@Def, @Old2, N'')) <> DATALENGTH(@Old2)
     OR CHARINDEX(N'CREATE PROCEDURE', @Def) = 0
    RAISERROR('STOPPED, nothing changed: the live procedure is not the version this was written for. Tell Claude.', 16, 1);
ELSE
BEGIN
    SET @Def = REPLACE(REPLACE(@Def, @Old1, @New1), @Old2, @New2);
    SET @At = CHARINDEX(N'CREATE PROCEDURE', @Def);
    SET @Def = REPLACE(STUFF(@Def, @At, 6, N'ALTER'), @LF, NCHAR(13) + NCHAR(10));
    EXEC sp_executesql @Def;
    PRINT 'Procedure updated.';
END
GO
-- Check: one quick run of this step (the same thing the job does every few minutes). Expect a few seconds, and "refreshed" in Result.
-- "skipped, another refresh was running" is fine too: run this last part again a minute later.
DECLARE @Start datetime2, @Msg nvarchar(1000);
SET @Start = SYSDATETIME();
EXEC dbo.usp_RefreshOrderTrailerEvents @Mode = 'Quick', @Msg = @Msg OUTPUT;
SELECT CASE WHEN OBJECT_DEFINITION(OBJECT_ID('dbo.usp_RefreshOrderTrailerEvents')) LIKE '%/*LIVE[_]ORDERS*/%' THEN 'Updated' ELSE 'NOT UPDATED' END AS [Procedure],
       CAST(DATEDIFF(millisecond, @Start, SYSDATETIME()) / 1000.0 AS decimal(9, 1)) AS Seconds, @Msg AS Result;
GO
