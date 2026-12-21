----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/01/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[COUNTRIES_INSERT]
@COUNTRY char(2),
@COUNTRYNAME varchar(50)
AS

INSERT INTO COUNTRIES ([COUNTRY], [COUNTRYNAME])
VALUES (@COUNTRY, @COUNTRYNAME)
GO
