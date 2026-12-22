----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 06/08/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[LOCATORSERVICE_GET]
@SERVICEID INTEGER
AS
SELECT *
FROM [dbo].[LOCATORSERVICE]
WHERE [SERVICEID] = @SERVICEID
GO
