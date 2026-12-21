----------------------------------
--- TMT AMS from TMWSYSTEMS
---  Changed PTS 88782 3/28/2015 V15.20 - RA Allow ModifiedBy to be passed in
---  CHANGED 9/30/2011  MB PCR: 7473
---  CHANGED 07/02/2007  MB
---  CHANGED 05/16/2007  MB
---  CHANGED 12/12/2006  MB
---  CHANGED 01/27/2006  MB
---  CHANGED 11/04/2004  MB
----------------------------------
CREATE  TRIGGER [dbo].[TU_ORDERASSIGNTASKS_MODIFIED] ON [dbo].[ORDERASSIGNTASKS]
    FOR UPDATE
AS
    BEGIN
        DECLARE @BLANK [CHAR](1)
        SET @BLANK = CHAR(32)

        UPDATE  [dbo].[ORDERASSIGNTASKS]
        SET     [MODIFIED] = CAST(GETDATE() AS [SMALLDATETIME]) ,
                [MODIFIEDBY] = CASE NULLIF(I.[MODIFIEDBY], @BLANK)
                                 WHEN NULL THEN SUSER_SNAME()
                                 ELSE I.[MODIFIEDBY]
                               END
        FROM    [dbo].[ORDERASSIGNTASKS] A
                INNER JOIN INSERTED I ON ( A.[ORDERASSIGNTASKSID] = I.[ORDERASSIGNTASKSID] )

    END
GO
