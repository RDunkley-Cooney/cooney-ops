----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/01/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[CITYDAT_UPDATE]
@STATE char(2),
@CITY varchar(40),
@LAT smallmoney,
@LNG smallmoney
AS
UPDATE CITYDAT SET[LAT] = @LAT, [LNG] = @LNG
WHERE  ([STATE] = @STATE) AND [CITY] = @CITY
GO
