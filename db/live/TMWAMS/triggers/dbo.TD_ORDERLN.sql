/*******************************************************************************************************************
Object Description: Update order with modified date for an orderln being deleted

Revision History:
Date         Name             Label/PTS   Description
-----------  ---------------  ----------  ----------------------------------------
10/25/2017   Skip Kelley      WE-211498   CREATED

********************************************************************************************************************/

CREATE TRIGGER [dbo].[TD_ORDERLN]
ON [dbo].[ORDERLN]
FOR DELETE
AS
BEGIN
IF @@ROWCOUNT = 0 RETURN

PRINT 'TD_ORDERLN'

UPDATE dbo.ORDERS
SET    MODIFIED = GETDATE()
WHERE  ORDERID IN ( SELECT ORDERID FROM DELETED )
END
GO
