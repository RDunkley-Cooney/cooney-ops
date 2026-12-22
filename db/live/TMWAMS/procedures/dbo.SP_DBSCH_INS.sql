----------------------------------  
--- TRANSMAN FOR SQL
--- VERSION 5.00 SQL SCRIPT
---     TMT500_BUILD1.sql   
---  CHANGED 082802-2 MB  
----------------------------------
CREATE PROCEDURE [DBO].[SP_DBSCH_INS]
 (
   @DBIMPORTID INT,
   @SCHNAME varchar(25),
   @SCHFILE varchar(255),
   @SCHTEXT TEXT,
   @ACTIVE CHAR(1),
   @SCHRUNJOB CHAR(1)
 )
AS
BEGIN


INSERT INTO [dbo].[DBSCH] WITH (ROWLOCK)
  (
         DBIMPORTID,
         SCHNAME,
         SCHFILE,
         SCHTEXT,
         ACTIVE,
         SCHRUNJOB 
  )
VALUES
  (
         @DBIMPORTID,
         @SCHNAME,
         @SCHFILE,
         @SCHTEXT,
         @ACTIVE,
         @SCHRUNJOB 
  )

 SELECT  DBSCHID,
         DBIMPORTID,
         SCHNAME,
         SCHFILE,
         SCHTEXT,
         ACTIVE,
         SCHRUNJOB 
 FROM DBSCH (NOLOCK)
 WHERE DBSCHID = @@IDENTITY
END;
GO
