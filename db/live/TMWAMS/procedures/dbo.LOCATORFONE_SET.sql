----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/02/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[LOCATORFONE_SET]
@NPA char(3),
@NXX char(3),
@CITY varchar(28),
@STATE char(2),
@LAT smallmoney,
@LNG smallmoney,
@NEW_NPA char(3),
@CTRY char(1)
AS

IF EXISTS (
SELECT *
FROM [dbo].[FONE]
WHERE [NPA]  =  @NPA AND NXX = @NXX
)
BEGIN
EXEC LOCATORFONE_UPDATE @NPA , @NXX, @CITY, @STATE, @LAT, @LNG, @NEW_NPA, @CTRY
END

ELSE
BEGIN
EXEC LOCATORFONE_INSERT @NPA , @NXX, @CITY, @STATE, @LAT, @LNG, @NEW_NPA, @CTRY
END
GO
