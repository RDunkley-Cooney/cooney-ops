/*******************************************************************************************************************
-- PROVIDES USP_ORDERS_SET_AMTPAID
-- REQUIRES none
-- MINVERSION 18.2


Revision History:
Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
07/19/2018   Skip Kelley      WE-207890   CREATED

********************************************************************************************************************/

CREATE PROCEDURE DBO.USP_ORDERS_SET_AMTPAID
@ORDERID    INT
, @AMTPAID    NUMERIC(15, 5)
, @AMTUOM     CHAR(12)
, @MODIFIEDBY VARCHAR(40) = NULL
AS
BEGIN
SET @AMTPAID = ISNULL( @AMTPAID, 0.00 )

IF @AMTPAID >= 0
BEGIN
UPDATE [dbo].[ORDERS]
SET    [AMTPAID] = @AMTPAID
, [AMTUOM] = @AMTUOM
, [MODIFIEDBY] = ISNULL( @MODIFIEDBY, SUSER_SNAME())
WHERE  [ORDERID] = @ORDERID
END
END
GO
