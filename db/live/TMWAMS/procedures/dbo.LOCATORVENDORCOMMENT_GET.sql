----------------------------------  
--- TRANSMAN FOR WINDOWS   
--- NATC Service Locator Subset 
--- VERSION 7.00 SQL SCRIPT 
---   TMT700_Build8.sql 
---  CHANGED 11/22/2004  MB   
----------------------------------
CREATE PROCEDURE [dbo].[LOCATORVENDORCOMMENT_GET]
	@VENDORID INT,
    @ACCOUNT INTEGER
AS
SELECT *
  FROM [dbo].[LOCATORVENDORCOMMENT]
 WHERE  [VENDORID] = @VENDORID AND
        [ACCOUNT]  = @ACCOUNT
GO
