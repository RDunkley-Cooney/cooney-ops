/*******************************************************************************************************************
-- PROVIDES TU_VPARTSUB_MODIFIED
-- REQUIRES none
-- MINVERSION 18.1


Revision History:
Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
12/21/2017   Sujil Anand R   WE-212554    Changed the ModifiedBy column update to pass the parameter value and if it is null pass the system username


----------------------------------
---       TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
--- TMT900_Script11.sql
---  CHANGED 05/16/2007 MB
---  CHANGED 12/12/2006 MB
---  CHANGED 06/28/2001 MB
----------------------------------

********************************************************************************************************************/
CREATE TRIGGER [dbo].[TU_VPARTSUB_MODIFIED]
ON [dbo].[VPARTSUB]
FOR UPDATE
AS
BEGIN
IF @@ROWCOUNT = 0
RETURN

UPDATE [dbo].[VPARTSUB]
SET    [MODIFIED] = CAST(GETDATE() AS [SMALLDATETIME])
, [MODIFIEDBY] = ISNULL( I.MODIFIEDBY, SUSER_SNAME())
FROM   [dbo].[VPARTSUB] A
, INSERTED I
WHERE  A.[PARTID]        = I.[PARTID]
AND A.[SUBPARTID] = I.[SUBPARTID]
END
GO
