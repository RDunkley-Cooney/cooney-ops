/*******************************************************************************************************************
-- PROVIDES TD_PSEXPIRE_AUDIT_CAPTURE
-- REQUIRES none
-- MINVERSION 18.2.2


Revision History:
Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
10/08/2018   Skip kelley      AM-302649   Copy deleted records to PSEXPIRE_AUDIT
********************************************************************************************************************/
CREATE TRIGGER [dbo].[TD_PSEXPIRE_AUDIT_CAPTURE]
ON [dbo].[PSEXPIRE]
FOR DELETE
AS
BEGIN
IF @@ROWCOUNT = 0
RETURN

PRINT 'TD_PSEXPIRE_AUDIT_CAPTURE'

INSERT INTO dbo.PSEXPIRE_AUDIT ( [EXPKEY]
, [ORDERID]
, [STATUS]
, [UNITNUMBER]
, [EXPIREID]
, [SECTION]
, [COMPCDKEY]
, [COMPCODE]
, [DUEDATE]
, [MODIFIEDBY]
, [MODIFIED]
, [DAYSINSHOP]
, [PERDUE]
, [PARENT_EXPIREID]
, CREATEDBY
, CREATED )
SELECT [EXPKEY]
, [ORDERID]
, [STATUS]
, [UNITNUMBER]
, [EXPIREID]
, [SECTION]
, [COMPCDKEY]
, [COMPCODE]
, [DUEDATE]
, [MODIFIEDBY]
, [MODIFIED]
, [DAYSINSHOP]
, [PERDUE]
, [PARENT_EXPIREID]
, SUSER_SNAME()
, GETDATE()
FROM   Deleted
END

SET ANSI_NULLS ON
GO
