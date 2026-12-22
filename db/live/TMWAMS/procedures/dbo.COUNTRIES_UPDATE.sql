----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 06/08/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[COUNTRIES_UPDATE]
@COUNTRY char(2),
@COUNTRYNAME varchar(50)
AS

UPDATE  COUNTRIES SET [COUNTRYNAME] = @COUNTRYNAME
WHERE ([COUNTRY] = @COUNTRY)
GO
