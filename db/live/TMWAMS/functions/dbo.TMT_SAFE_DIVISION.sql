/*******************************************************************************************************************
Object Description: Safe divide

Revision History:
Date         Name             Label/PTS   Description
-----------  ---------------  ----------  ----------------------------------------
06/13/2016   Skip Kelley      PTS:102283  Altered function to return 0 vs dividend if divisor is 0

********************************************************************************************************************/

-- SELECT [dbo].[TMT_SAFE_DIVISION](500,0)
-- SELECT [dbo].[TMT_SAFE_DIVISION](500,3)
-- SELECT [dbo].[TMT_SAFE_DIVISION](500,4)
CREATE FUNCTION [dbo].[TMT_SAFE_DIVISION]
(
@DIVIDEND [INTEGER] ,
@DIVISOR [INTEGER]
)
RETURNS [INTEGER]
AS
BEGIN
DECLARE @TEMP [INTEGER]
IF @DIVISOR = 0
BEGIN
SELECT @DIVIDEND = 0
END
ELSE
BEGIN
SELECT @TEMP = @DIVIDEND / ISNULL(NULLIF(@DIVISOR,0),1)
SELECT @DIVIDEND = @TEMP
END

RETURN @DIVIDEND
END
GO
