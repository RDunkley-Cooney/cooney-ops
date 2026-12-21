----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/01/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[CITYDAT_INSERT]
@STATE char(2),
@CITY varchar(40),
@LAT smallmoney,
@LNG smallmoney
AS

INSERT INTO CITYDAT ([STATE], [CITY], [LAT], [LNG])
VALUES(@STATE, @CITY, @LAT, @LNG)
GO
