/*******************************************************************************************************************
Object Description: Inserts or updates records to  [INTEGRATION_XREF]

Revision History:
Date         Name             Label/PTS   Description
-----------  ---------------  ----------  ----------------------------------------
10/13/2016   Skip Kelley      WE-201102   Added null support
10/12/2016   Skip Kelley      WE-201102   Created

********************************************************************************************************************/
CREATE PROCEDURE [dbo].[USPE_INTEGRATION_XREF_CREATE]
(
@XREFID INT = NULL
, @TMTVALUE [VARCHAR](24) = NULL
, @EXTVALUE [VARCHAR](50) = NULL
, @TYPE [VARCHAR](50) = NULL
, @INTEGRATIONID [INTEGER] = NULL
)
AS
BEGIN
IF ISNULL(@INTEGRATIONID, -1) = -1
BEGIN
SELECT  @INTEGRATIONID = [dbo].[TMT_INTEGRATIONID]('TMWSUITE')
END

IF ISNULL(@XREFID, -1) = -1
BEGIN
INSERT  INTO [dbo].[INTEGRATION_XREF]
([TMTVALUE]
, [EXTVALUE]
, [TYPE]
, [INTEGRATIONID])
VALUES  (@TMTVALUE
, @EXTVALUE
, @TYPE
, @INTEGRATIONID)
END
ELSE
BEGIN
UPDATE  [dbo].[INTEGRATION_XREF]
SET     [EXTVALUE] = @EXTVALUE
, TMTVALUE = @TMTVALUE
WHERE   XREFID = @XREFID
END
END
GO
