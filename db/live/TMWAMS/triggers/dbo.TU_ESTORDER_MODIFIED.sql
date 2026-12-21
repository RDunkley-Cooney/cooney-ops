----------------------------------
---       TRANSMAN/SQL
---  Changed PTS 88782 3/28/2015 V15.20 - RA Allow ModifiedBy to be passed in
---  CHANGED 05/16/2007 MB
---  CHANGED 12/12/2006 MB
---  CHANGED 080802-1 MB
----------------------------------
CREATE TRIGGER [dbo].[TU_ESTORDER_MODIFIED] ON [dbo].[ESTORDER]
    FOR UPDATE
AS
    BEGIN
    
        DECLARE @BLANK [CHAR](1)
        SET @BLANK = CHAR(32)

        UPDATE  [dbo].[ESTORDER]
        SET     [MODIFIED] = CAST(GETDATE() AS [SMALLDATETIME]) ,
                [MODIFIEDBY] = CASE NULLIF(I.[MODIFIEDBY], @BLANK)
                                 WHEN NULL THEN SUSER_SNAME()
                                 ELSE I.[MODIFIEDBY]
                               END
        FROM    [dbo].[ESTORDER] A
                INNER JOIN INSERTED I ON ( A.[ORDERID] = I.[ORDERID] )

    END
GO
