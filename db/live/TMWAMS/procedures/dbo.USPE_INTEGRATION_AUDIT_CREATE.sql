/*******************************************************************************************************************
Object Description: Insert records into INTEGRATION_AUDIT

Revision History:
Date         Name             Label/PTS   Description
-----------  ---------------  ----------  ----------------------------------------
02/14/2017   Matt Smucker     WE-204300   Created

********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USPE_INTEGRATION_AUDIT_CREATE]
(
@INTERADTID INT OUTPUT
, @USERSID INT
, @STATUS VARCHAR(12)
, @MESSAGE TEXT
, @INTEGRATIONID INT
, @MESSAGE_HEADERID INT = NULL
)
AS
BEGIN
INSERT  INTO [dbo].[INTEGRATION_AUDIT]
( [USERSID]
, [STATUS]
, [MESSAGE]
, [INTEGRATIONID]
, [MESSAGE_HEADERID] )
VALUES  ( @USERSID
, @STATUS
, @MESSAGE
, @INTEGRATIONID
, @MESSAGE_HEADERID )

SET @INTERADTID = @@IDENTITY  --- it must me like this END
END
GO
