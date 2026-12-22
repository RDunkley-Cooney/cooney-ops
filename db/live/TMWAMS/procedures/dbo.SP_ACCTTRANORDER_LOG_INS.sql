----------------------------------  
--- Transman/SQL    
--- VERSION 8.10 SQL SCRIPT 
--- TMT810_Script2.sql 
--- Created 02/15/2006  JA   
----------------------------------
CREATE PROCEDURE [dbo].[SP_ACCTTRANORDER_LOG_INS]
(
  @EXPORT_DATE DATETIME,
  @PARAMS VARCHAR(40),
  @NEW_LOGID INT OUTPUT
)
AS
BEGIN
INSERT INTO [dbo].[ACCTTRANORDER_LOG] WITH (ROWLOCK)
(
  EXPORT_DATE, PARAMS) VALUES (
  @EXPORT_DATE, @PARAMS)
--return the id
SET @NEW_LOGID = @@IDENTITY
END
GO
