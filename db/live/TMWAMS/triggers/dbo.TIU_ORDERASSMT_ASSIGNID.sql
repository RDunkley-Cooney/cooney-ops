----------------------------------
---       TRANSMAN/SQL
--- VERSION 6.10.00 SQL SCRIPT
---     TMT610_Build1.sql
---  CHANGED 11/18/2003 MB
----------------------------------
CREATE  TRIGGER [dbo].[TIU_ORDERASSMT_ASSIGNID] on [dbo].[ORDERASSMT] for 
INSERT,UPDATE
 AS
BEGIN
  IF @@ROWCOUNT = 0
    RETURN


DECLARE @CHILD VARCHAR(30)
DECLARE @KEYID VARCHAR(30)
DECLARE @PARENT VARCHAR(50)
DECLARE @TRIGGER VARCHAR(50)

  IF UPDATE(ASSIGNID)
   BEGIN
    IF (NOT EXISTS
        (
          SELECT [ASSIGNID] FROM [dbo].[ORDERASSMT]
          WHERE [ASSIGNID] IN
          (SELECT [ASSIGNID] FROM INSERTED)
        )
        )
            BEGIN
                SET @CHILD = 'ITEMREQ'
                SET @KEYID = 'ASSIGNID'
                SET @PARENT = 'ORDERASSMT'
                SET @TRIGGER = 'TIU_ORDERASSMT_ASSIGNID'
                RAISERROR(53123,16,1,@CHILD,@KEYID,@KEYID,@PARENT,@TRIGGER)
                IF @@TRANCOUNT <= 1     
                 BEGIN
                  ROLLBACK TRANSACTION
                 END
                RETURN
             END
  END
END
GO
