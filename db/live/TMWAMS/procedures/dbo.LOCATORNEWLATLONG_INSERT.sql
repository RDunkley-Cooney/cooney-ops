----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/02/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[LOCATORNEWLATLONG_INSERT]
@VENDORID INTEGER,
@LAT smallmoney = NULL ,
@LONG smallmoney = NULL ,
@CITYLAT smallmoney = NULL ,
@CITYLONG smallmoney = NULL ,
@TELLAT smallmoney = NULL ,
@TELLONG smallmoney = NULL
AS

INSERT INTO LOCATORNEWLATLONG (VENDORID, LAT, LONG, CITYLAT, CITYLONG, TELLAT, TELLONG)
VALUES (@VENDORID, @LAT, @LONG, @CITYLAT, @CITYLONG, @TELLAT, @TELLONG)
GO
