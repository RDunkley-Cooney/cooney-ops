----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/02/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[LOCATORFONE_UPDATE]
@NPA char(3),
@NXX char(3),
@CITY varchar(28),
@STATE char(2),
@LAT smallmoney,
@LNG smallmoney,
@NEW_NPA char(3),
@CTRY char(1)
AS
UPDATE [dbo].[FONE] SET [CITY] = @CITY, [STATE] = @STATE, [LAT] = @LAT, [LNG] = @LNG, [NEW_NPA] = @NEW_NPA, [CTRY] = @CTRY
WHERE [NPA] = @NPA AND NXX = @NXX
GO
