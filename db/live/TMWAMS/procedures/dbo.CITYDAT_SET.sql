----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/01/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[CITYDAT_SET]
@STATE char(2),
@CITY varchar(40),
@LAT smallmoney,
@LNG smallmoney
AS
IF EXISTS(
SELECT *
FROM CITYDAT
WHERE ([STATE] = @STATE) AND ([CITY] = @CITY)
)
BEGIN
EXEC CITYDAT_UPDATE @STATE, @CITY, @LAT, @LNG
END
BEGIN
EXEC CITYDAT_INSERT @STATE, @CITY, @LAT, @LNG
END
GO
