/*******************************************************************************************************************
Object Description: Safe divide

Revision History:
Date         Name             Label/PTS   Description
-----------  ---------------  ----------  ----------------------------------------
06/13/2016   Skip Kelley      PTS:102283  Altered function to return 0 vs dividend if divisor is 0

********************************************************************************************************************/
CREATE FUNCTION [dbo].[TMT_SAFE_DIVISION_NUMERIC]
(
@DIVIDEND [NUMERIC](15, 6)
, @DIVISOR [NUMERIC](15, 6)
)
RETURNS [NUMERIC](15, 6)
AS
BEGIN
DECLARE @TEMP [NUMERIC](15, 6)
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
