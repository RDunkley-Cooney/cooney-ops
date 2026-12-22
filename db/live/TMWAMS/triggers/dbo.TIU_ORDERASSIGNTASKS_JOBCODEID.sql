----------------------------------  
--- TRANSMAN / SQL   
--- VERSION 8.10 SQL SCRIPT 
--- TMT810_Script1.sql
--- CHANGED 01/27/2006  MB
----------------------------------
CREATE  TRIGGER dbo.[TIU_ORDERASSIGNTASKS_JOBCODEID] ON [ORDERASSIGNTASKS]
FOR  INSERT,UPDATE
AS
BEGIN
IF @@ROWCOUNT = 0
RETURN
IF UPDATE(JOBCODEID)
    BEGIN
        DECLARE @CHILD VARCHAR(30)
        DECLARE @KEYID VARCHAR(30)
        DECLARE @PARENT VARCHAR(50)
        DECLARE @TRIGGER VARCHAR(50)
        IF ((SELECT DISTINCT [JOBCODEID] FROM INSERTED) IS NOT NULL) AND
        ((SELECT DISTINCT [JOBCODEID] FROM INSERTED) <> '')
            BEGIN
                IF (NOT EXISTS
                (
                SELECT [JOBCODEID] FROM [JOBCODES] (NOLOCK)
                WHERE [JOBCODEID] =
                (SELECT DISTINCT [JOBCODEID] FROM INSERTED)
                )
                )
                    BEGIN
                        SET @CHILD = 'ORDERASSIGNTASKS'
                        SET @KEYID = 'JOBCODEID'
                        SET @PARENT = 'JOBSFLTER'
                        SET @TRIGGER = 'TIU_ORDERASSIGNTASKS_JOBCODEID'
                        RAISERROR(53123,16,1,@CHILD,@KEYID,@KEYID,@PARENT,@TRIGGER)
                        IF @@TRANCOUNT <= 1
                            BEGIN
                                ROLLBACK TRANSACTION
                            END
                        RETURN
                    END
            END
    END
END
GO
