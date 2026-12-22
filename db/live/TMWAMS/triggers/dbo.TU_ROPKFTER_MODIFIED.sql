----------------------------------
---       TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
--- TMT900_Script11.sql
---  MODIFIED 12/07/2015 RR PTS:97126 MODIFIEDBY now writes passed in name
---  CHANGED 05/16/2007 MB
---  CHANGED 12/12/2006  MB
---  CHANGED 06/28/2001 MB
----------------------------------
CREATE TRIGGER [dbo].[TU_ROPKFTER_MODIFIED] ON [dbo].[ROPKFTER]
    FOR UPDATE
AS
    BEGIN
        DECLARE @BLANK [CHAR](1)
        SET @BLANK = CHAR(32)
        IF @@ROWCOUNT = 0 
            RETURN

        UPDATE  [dbo].[ROPKFTER]
        SET     [MODIFIED] = CAST(GETDATE() AS [SMALLDATETIME]) ,
                [MODIFIEDBY] = CASE NULLIF(I.[MODIFIEDBY], @BLANK)
                                 WHEN NULL THEN SUSER_SNAME()
                                 ELSE I.[MODIFIEDBY]
                               END
        FROM    [dbo].[ROPKFTER] A ,
                INSERTED I
        WHERE   A.[ROPKFTERID] = I.[ROPKFTERID]
    END
GO
