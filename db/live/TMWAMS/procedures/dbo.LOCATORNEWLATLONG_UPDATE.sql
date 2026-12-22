----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/02/2004  MB
----------------------------------
CREATE PROCEDURE  [dbo].[LOCATORNEWLATLONG_UPDATE]
@VENDORID INTEGER,
@LAT smallmoney = NULL ,
@LONG smallmoney = NULL ,
@CITYLAT smallmoney = NULL ,
@CITYLONG smallmoney = NULL ,
@TELLAT smallmoney = NULL ,
@TELLONG smallmoney = NULL
AS

UPDATE LOCATORNEWLATLONG SET [VENDORID] = @VENDORID, [LAT] =@LAT , [LONG] = @LONG, [CITYLAT] = @CITYLAT,
[CITYLONG] = @CITYLONG, [TELLAT] = @TELLAT, [TELLONG] = @TELLONG
GO
