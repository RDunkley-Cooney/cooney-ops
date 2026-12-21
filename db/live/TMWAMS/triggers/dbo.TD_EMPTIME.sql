----------------------------------  
--- TMWAMS     
--- VERSION 12.30.00 SQL SCRIPT
---   TMT1230_Script4.sql       
--- CHANGED 1/27/2012  MB PCR: 7997
---  CHANGED 06/28/2001 MB  
----------------------------------
CREATE TRIGGER [dbo].[TD_EMPTIME] ON [dbo].[EMPTIME]
    FOR DELETE
AS
    BEGIN
        IF @@ROWCOUNT = 0 
            RETURN
     

     
        /*  DELETE ALL CHILDREN IN "PAYROLLTIMECODE"  */     
        DELETE  PAYROLLTIMECODE
        FROM    PAYROLLTIMECODE P ,
                DELETED D
        WHERE   P.EMPTIMEID = D.EMPTIMEID
     
     --   /*  DELETE ALL CHILDREN IN "PAYROLLTIME"  */     
     --   DELETE  PAYROLLTIME
     --   FROM    PAYROLLTIME PT ,
     --           DELETED D
     --   WHERE   PT.PAYROLLTIMEID = D.PAYROLLTIMEID
     --       AND PT.PAYROLLTIMEID  =   @PAYROLLTIMEID


    /*  DELETE ALL CHILDREN IN "EMPMISCTME"  */
        DELETE  EMPMISCTME
        FROM    EMPMISCTME E ,
                DELETED D
        WHERE   E.EMPTIMEID = D.EMPTIMEID

/*  ERRORS HANDLING  */
        IF ( @@ERROR <> 0 ) 
            BEGIN
                RAISERROR( 53039,16,1)
                RETURN
            END
    END
GO
