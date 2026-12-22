------------------------------------------------------------
---       TRANSMAN/SQL
---  Changed PTS 86399 1/24/2015 V15.20 - RA Allow ModifiedBy to be passed in
---  CHANGED 05/16/2007 MB
---  CHANGED 12/12/2006  MB
---  CHANGED 06/28/2001 MB
------------------------------------------------------------
CREATE TRIGGER [dbo].[TU_STDFLUIDS_MODIFIED] ON [dbo].[STDFLUIDS]
    FOR UPDATE
AS
    BEGIN
        DECLARE @BLANK [CHAR](1)
        SET @BLANK = CHAR(32) --Blank
       

        UPDATE  [dbo].[STDFLUIDS]
        SET     [MODIFIED] = CAST(GETDATE() AS [SMALLDATETIME]) ,
                [MODIFIEDBY] = CASE NULLIF(I.[MODIFIEDBY], @BLANK)
                                 WHEN NULL THEN SUSER_SNAME()
                                 ELSE I.[MODIFIEDBY]
                               END
        FROM    [dbo].[STDFLUIDS] A
                INNER JOIN INSERTED I ON ( A.[UNITTYPE] = I.[UNITTYPE] AND
A.[GROUPENTRY] = I.[GROUPENTRY] )

    END
GO
