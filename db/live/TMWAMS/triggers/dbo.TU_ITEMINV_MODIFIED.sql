/*******************************************************************************************************************
-- PROVIDES TU_ITEMINV_MODIFIED
-- REQUIRES none
-- MINVERSION 18.1
--------------------------------
----------------------------------
---       TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
--- CHANGED 03/06/2018  SA WE-212671  Changed stored procedure to update modifiedBy and modified by column
---    TMT900_Script11.sql
---  CHANGED 05/16/2007 MB
---  CHANGED 08/10/2006 MB
---  CHANGED 06/28/2001 MB
----------------------------------
********************************************************************************************************************/
CREATE TRIGGER [dbo].[TU_ITEMINV_MODIFIED] ON [dbo].[ITEMINV] FOR UPDATE AS
BEGIN
IF @@ROWCOUNT = 0
RETURN
UPDATE [dbo].[ITEMINV] SET
[MODIFIED] = CAST(GETDATE() AS [SMALLDATETIME]),
[MODIFIEDBY] = ISNULL(I.MODIFIEDBY,SUSER_SNAME())
FROM ITEMINV A, INSERTED I
WHERE
A.ITEMID = I.ITEMID

/*  ERRORS HANDLING  */
IF (@@ERROR <> 0)
BEGIN
RAISERROR( 53056,16,1)
RETURN
END

END
GO
