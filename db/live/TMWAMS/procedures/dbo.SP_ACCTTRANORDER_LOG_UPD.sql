----------------------------------  
--- Transman/SQL    
--- VERSION 8.10 SQL SCRIPT 
--- TMT810_Script2.sql 
--- Created 02/15/2006  JA   
----------------------------------
CREATE PROCEDURE [dbo].[SP_ACCTTRANORDER_LOG_UPD]
(
  @LOG_ID INT,
  @DOCIDS INT,
  @EXPORT_DATE DATETIME 
)
AS
BEGIN
UPDATE [dbo].[ACCTTRANORDER_LOG] WITH (ROWLOCK)
  SET DOCIDS      = @DOCIDS,
      EXPORT_DATE = @EXPORT_DATE
  WHERE LOG_ID = @LOG_ID
END
GO
