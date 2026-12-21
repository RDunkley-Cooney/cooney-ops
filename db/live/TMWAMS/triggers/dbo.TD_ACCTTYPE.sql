----------------------------------
--- TRANSMAN FOR WINDOWS
--- VERSION 8.00 SQL SCRIPT
---   TMT800_Script1.sql
---  CHANGED 08/27/2005  MB
----------------------------------
CREATE TRIGGER dbo.TD_ACCTTYPE ON ACCTTYPE FOR DELETE 
AS
BEGIN
  IF @@ROWCOUNT = 0
      RETURN
  PRINT 'TD_ACCTTYPE'
  DECLARE
    @NUMROWS INTEGER,
    @CHILD VARCHAR(12)

     /* Can not delete Code if Code is in use */
        SELECT @NUMROWS = COUNT(1)
          FROM DELETED D, ORDERLN OL (NOLOCK)
          WHERE OL.ACCTTYPE = D.ACCTTYPE
          SET @CHILD = 'ORDERLN'


   IF (@NUMROWS = 0) 
      BEGIN
        SELECT @NUMROWS = COUNT(1)
          FROM DELETED D,ITEM I(NOLOCK)
          WHERE I.ACCTTYPE = D.ACCTTYPE
          SET @CHILD = 'ITEM'
      END

   IF (@NUMROWS = 0) 
      BEGIN
        SELECT @NUMROWS = COUNT(1)
          FROM DELETED D,PARTS P(NOLOCK)
          WHERE P.ACCTTYPE = D.ACCTTYPE
          SET @CHILD = 'PARTS'
      END

   IF (@NUMROWS = 0) 
      BEGIN
        SELECT @NUMROWS = COUNT(1)
          FROM DELETED D,PERBALANCE P(NOLOCK)
          WHERE P.ACCTTYPE = D.ACCTTYPE
          SET @CHILD = 'PERBALANCE'
      END

   IF (@NUMROWS = 0) 
      BEGIN
        SELECT @NUMROWS = COUNT(1)
          FROM DELETED D,PINVITEM P(NOLOCK)
          WHERE P.ACCTTYPE = D.ACCTTYPE
          SET @CHILD = 'PINVITEM'
      END

   IF (@NUMROWS = 0) 
      BEGIN
        SELECT @NUMROWS = COUNT(1)
          FROM DELETED D,ACCTDISBDL A(NOLOCK)
          WHERE A.ACCTTYPE = D.ACCTTYPE
          SET @CHILD = 'ACCTDISBDL'
      END


    IF (@NUMROWS = 0)
       BEGIN 
        SELECT @NUMROWS = COUNT(1)
          FROM DELETED D,PURORDER P(NOLOCK)
          WHERE P.ACCTTYPE = D.ACCTTYPE
          SET @CHILD = 'PURORDER'
       END

  IF (@NUMROWS > 0) 
    BEGIN
           /* Can not delete Code if Code is in use */
            DECLARE @VALUE VARCHAR(30)
            DECLARE @PARENT VARCHAR(50)
            DECLARE @TRIGGER VARCHAR(50)
            SET @PARENT = 'CMPONENT'
            SET @TRIGGER = 'TD_CMPONENT'           
            SET @VALUE = (SELECT ACCTTYPE FROM DELETED)
            RAISERROR(53124,16,1,@PARENT,@VALUE,@CHILD,@TRIGGER)  
            IF @@TRANCOUNT <= 1     
             BEGIN
              ROLLBACK TRANSACTION
             END        
            RETURN
     END
END
GO
