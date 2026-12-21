----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 06/08/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[LOCATORCATEGORY_GET]
@CATEGORYID INTEGER
AS
SELECT *
FROM [dbo].[LOCATORCATEGORY]
WHERE [CATEGORYID] = @CATEGORYID
GO
