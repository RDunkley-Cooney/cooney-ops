----------------------------------  
--- TRANSMAN FOR WINDOWS    
--- VERSION 7.10 SQL SCRIPT 
---   TMT710_SCRIPT3.sql 
---  CHANGED 09/29/2005  MB
----------------------------------
CREATE TRIGGER [dbo].[TD_POINVOIC_INVOICENO] ON dbo.POINVOIC 
FOR DELETE
AS
BEGIN
 IF @@ROWCOUNT = 0
   RETURN
  IF UPDATE(INVOICENO)
   BEGIN
        DECLARE @NUMROWS INTEGER,
                @CHILD VARCHAR(30),
                @SHOPID VARCHAR(12)
        
        SET @NUMROWS = 0


        SELECT @NUMROWS =COUNT(1)
        FROM [dbo].[ORDERSCHARGE] I(NOLOCK), DELETED D
        WHERE  I.[INVOICENO] = D.[INVOICENO]
        SELECT @CHILD = 'ORDERSCHARGE'         


      IF (@NUMROWS = 0) 
        BEGIN
        /*  MODIFY PARENT CODE OF "INVOICENO" FOR ALL CHILDREN IN "ORDERSEC"  */
           UPDATE [ORDERSEC]
            SET   [ORDERSEC].[INVOICENO] = NULL 
            FROM  [ORDERSEC] A, DELETED D
            WHERE  A.[INVOICENO] = D.[INVOICENO]
        END
    
    
      IF (@NUMROWS > 0) 
        BEGIN
               /* CAN NOT DELETE CODE IF CODE IS IN USE */
                DECLARE @VALUE VARCHAR(30)
                DECLARE @PARENT VARCHAR(50)
                DECLARE @TRIGGER VARCHAR(50)
                SET @PARENT = 'POINVOIC'
                SET @TRIGGER = 'TD_POINVOIC_INVOICENO'
                RAISERROR(53124,16,1,@PARENT,@SHOPID,@CHILD,@TRIGGER)         
                RETURN
    
        END
   END
END
GO
