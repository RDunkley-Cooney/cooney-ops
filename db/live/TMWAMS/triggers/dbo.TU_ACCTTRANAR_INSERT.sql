/*******************************************************************************************************************
Object Description: INsert trigger to ensure PO_Number is not null, blows up export

Revision History:
Date         Name             Label/PTS         Description
-----------  ---------------  ----------        ----------------------------------------
03/01/2016   Skip Kelley      Jira: WE-102726   CREATED

********************************************************************************************************************/
CREATE TRIGGER [dbo].[TU_ACCTTRANAR_INSERT] ON [dbo].[ACCTTRANAR]
FOR INSERT
AS
BEGIN
IF @@ROWCOUNT = 0
RETURN

UPDATE  [dbo].[ACCTTRANAR]
SET     PO_NUMBER = ISNULL(I.PO_NUMBER, '')
FROM    [ACCTTRANAR] A
, [Inserted] I
WHERE   A.[DOCID] = I.[DOCID]
AND A.[ACCOUNTID] = I.[ACCOUNTID]
AND A.[LINEID] = I.[LINEID]

END
GO
