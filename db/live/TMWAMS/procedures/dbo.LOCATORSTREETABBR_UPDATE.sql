----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/02/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[LOCATORSTREETABBR_UPDATE]
@ABBREVIATION varchar(10),
@EXPANSION varchar(20)
AS

UPDATE [dbo].[STREETABBR] SET [EXPANSION] = @EXPANSION
WHERE [ABBREVIATION] = @ABBREVIATION
GO
