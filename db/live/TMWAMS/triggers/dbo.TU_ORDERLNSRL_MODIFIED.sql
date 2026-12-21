----------------------------------
---       TRANSMAN/SQL
---  Changed PTS 88782 3/28/2015 V15.20 - RA Allow ModifiedBy to be passed in
---  CHANGED 05/16/2007 MB
---  CHANGED 12/12/2006  MB
---  CHANGED 08/05/2003  MB
---------------------------------
CREATE TRIGGER [dbo].[TU_ORDERLNSRL_MODIFIED] ON [dbo].[ORDERLNSRL]
    FOR UPDATE
AS
    BEGIN
    
        DECLARE @BLANK [CHAR](1)
        SET @BLANK = CHAR(32)

        UPDATE  [dbo].[ORDERLNSRL]
        SET     [MODIFIED] = CAST(GETDATE() AS [SMALLDATETIME]) ,
                [MODIFIEDBY] = CASE NULLIF(I.[MODIFIEDBY], @BLANK)
                                 WHEN NULL THEN SUSER_SNAME()
                                 ELSE I.[MODIFIEDBY]
                               END
        FROM    [dbo].[ORDERLNSRL] A
                INNER JOIN INSERTED I ON ( A.[ORDERID] = I.[ORDERID]
                                           AND A.[SECTION] = I.[SECTION]
                                           AND A.[LINEID] = I.[LINEID]
                                         )

    END
GO
