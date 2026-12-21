----------------------------------
--- TMT AMS from TMWSYSTEMS
---  Changed PTS 88782 3/28/2015 V15.20 - RA Allow ModifiedBy to be passed in
---  CHANGED 9/30/2011  MB PCR: 7473
---  CREATED 03/04/2009 MB
----------------------------------
CREATE   TRIGGER [dbo].[TU_ORDERLNDISCOUNT_MODIFIED] ON [dbo].[ORDERLNDISCOUNT]
    FOR UPDATE
AS
    BEGIN
        DECLARE @BLANK [CHAR](1)
        SET @BLANK = CHAR(32)

        UPDATE  [dbo].[ORDERLNDISCOUNT]
        SET     [MODIFIED] = CAST(GETDATE() AS [SMALLDATETIME]) ,
                [MODIFIEDBY] = CASE NULLIF(I.[MODIFIEDBY], @BLANK)
                                 WHEN NULL THEN SUSER_SNAME()
                                 ELSE I.[MODIFIEDBY]
                               END
        FROM    [dbo].[ORDERLNDISCOUNT] A
                INNER JOIN INSERTED I ON ( A.[ORDERLNDISCOUNTID] = I.[ORDERLNDISCOUNTID] )

    END
GO
