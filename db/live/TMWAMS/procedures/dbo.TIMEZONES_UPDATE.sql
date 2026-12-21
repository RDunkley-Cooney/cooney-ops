----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/02/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[TIMEZONES_UPDATE]
@TZID char(1),
@TZDESC varchar(25)
AS
UPDATE TIMEZONES SET [TZDESC] = @TZDESC
WHERE [TZID] = @TZID
GO
