----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/02/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[LOCATORCITYABBR_UPDATE]
@ABBREVIATION varchar(10),
@EXPANSION varchar(20)
AS
UPDATE [dbo].[CITYABBR] SET [EXPANSION] = @EXPANSION
WHERE [ABBREVIATION] = @ABBREVIATION

PRINT ''
PRINT '==================================================================='
PRINT 'Creating Procedure LOCATORCITYABBR_SET'
PRINT '==================================================================='
PRINT ''
GO
