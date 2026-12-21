----------------------------------  
--- TMWAMS     
--- VERSION 12.30.00 SQL SCRIPT
---   TMT1230_Script4.sql    
--- CHANGED 1/27/2012  MB PCR: 7997
---  CHANGED 06/28/2001 MB  
----------------------------------
CREATE TRIGGER [dbo].[TD_PAYROLLTIMECODE] ON [dbo].PAYROLLTIMECODE
    FOR DELETE
AS
    BEGIN
        IF @@ROWCOUNT = 0 
            RETURN
     
        /*  DELETE ALL CHILDREN IN "PAYROLLTIME"  */     
        DELETE  PAYROLLTIME
        FROM    PAYROLLTIME PT ,
                DELETED D
        WHERE   PT.PAYROLLTIMEID = D.PAYROLLTIMEID
    END
GO
