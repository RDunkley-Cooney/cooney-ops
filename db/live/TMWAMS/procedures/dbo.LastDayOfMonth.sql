----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 06/08/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[LastDayOfMonth] (@DATE DATETIME,
@LASTDAYOFMONTH DATETIME OUTPUT)
AS
BEGIN
SET @LASTDAYOFMONTH = DATEADD(day, -1, DATEADD(month, 1, DATEADD(day, 1 - DATEPART(day, @Date), CONVERT(VARCHAR(10), @Date, 101))))
END
GO
