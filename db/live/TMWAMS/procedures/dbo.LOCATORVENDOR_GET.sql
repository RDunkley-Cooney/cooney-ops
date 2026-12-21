----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 06/08/2004  MB
----------------------------------
CREATE PROCEDURE [DBO].[LOCATORVENDOR_GET]
@VENDORID INT
AS
SELECT *
FROM [dbo].[LOCATORVENDOR]
WHERE [VENDORID] = @VENDORID
GO
