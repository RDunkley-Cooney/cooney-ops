----------------------------------
--- TMT AMS from TMWSYSTEMS
---  Changed PTS 88782 3/28/2015 V15.20 - RA Allow ModifiedBy to be passed in
---  CHANGED 9/30/2011  MB PCR: 7473
---  CHANGED 05/16/2007 MB
---  CHANGED 12/12/2006  MB
---  CHANGED 02/19/2006 MB
---  CHANGED 04/08/2003 MB
----------------------------------
CREATE TRIGGER [dbo].[TU_ORDERSCHARGE_MODIFIED] ON [dbo].[ORDERSCHARGE]
    FOR UPDATE
AS
    BEGIN
        DECLARE @BLANK [CHAR](1)
        SET @BLANK = CHAR(32)

        UPDATE  [dbo].[ORDERSCHARGE]
        SET     [MODIFIED] = CAST(GETDATE() AS [SMALLDATETIME]) ,
                [MODIFIEDBY] = CASE NULLIF(I.[MODIFIEDBY], @BLANK)
                                 WHEN NULL THEN SUSER_SNAME()
                                 ELSE I.[MODIFIEDBY]
                               END
        FROM    [dbo].[ORDERSCHARGE] A
                INNER JOIN INSERTED I ON ( A.[ORDERSCHARGEID] = I.[ORDERSCHARGEID] )

    END -- END OF TRIGGER
GO
