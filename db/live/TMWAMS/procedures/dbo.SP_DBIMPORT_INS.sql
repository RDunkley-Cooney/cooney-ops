----------------------------------  
--- TRANSMAN FOR SQL
--- VERSION 5.00 SQL SCRIPT
---     TMT500_BUILD1.sql   
---  CHANGED 082802-2 MB  
----------------------------------
CREATE PROCEDURE [DBO].[SP_DBIMPORT_INS]
 (
  @IMPORTCLASS  VARCHAR(25)= NULL
 )
AS
BEGIN

----------------------------------  
--- TRANSMAN FOR SQL
--- VERSION 5.00 SQL SCRIPT
---     TMT500_BUILD1.sql   
---  CHANGED 082802-2 MB  
----------------------------------
INSERT INTO [dbo].[DBIMPORT] WITH (ROWLOCK)
  (
  IMPORTCLASS
  )
VALUES
  (
  @IMPORTCLASS
  )

 SELECT  DBIMPORTID,
         IMPORTCLASS  
 FROM DBIMPORT (NOLOCK)
 WHERE DBIMPORTID = @@IDENTITY

END;
GO
