/*******************************************************************************************************************
Object Description: Default CreatedBy and CreatedON to ModifiedBY and Modified data

Revision History:
Date         Name             Label/PTS   Description
-----------  ---------------  ----------  ----------------------------------------
04/17/2017   Skip Kelley      WE-206966   Created

********************************************************************************************************************/
CREATE TRIGGER [dbo].[TI_PLANNER_CREATEDBY] ON [dbo].[PLANNER]
FOR INSERT
AS
BEGIN
IF @@ROWCOUNT = 0
RETURN

UPDATE  A
SET     CREATEDON = I.MODIFIED
, CREATEDBY = I.MODIFIEDBY
FROM    [dbo].[PLANNER] A
INNER JOIN INSERTED I
ON      A.[PLANNERID] = I.[PLANNERID]
END
GO
