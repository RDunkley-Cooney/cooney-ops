----------------------------------
--- Transman/SQL
--- CHANGED 3/6/2013  RA PCR:8743
--- created 09/14/2009
----------------------------------
CREATE PROCEDURE [dbo].SP_INTERF_GP_FORMATACCOUNT
(
@ACCOUNT VARCHAR(75)
,@DOCID INT
,@NEW_ACCOUNT VARCHAR(75) OUTPUT
)
AS
BEGIN

DECLARE @POS INT
DECLARE @DELIM CHAR(1)
DECLARE @RETURN INT
DECLARE @ERRCODE INT

SET @ERRCODE = 0
SET @RETURN = 0
SET @POS = 0

SET @DELIM = '-'    --account segment delimiter

--The Transman customer can put special formatting code here to format
--the account according to their own rules.

SET @NEW_ACCOUNT = LTRIM(RTRIM(@ACCOUNT))

--default is to do nothing and exit
-- if formatting is needed, then comment out this goto theexit
GOTO THEEXIT

--Account setup is for ####-##. For TMTMasters.
--If the specified account is only the first 4 characters for the first segment,
--then we must add the - to denote the end of the account number and segment.
-- ie. Account #### becomes ####-
--Rule 1: Append a - to account if it does not contain a -.

--see if have a -
SET @POS = CHARINDEX(@DELIM, @NEW_ACCOUNT)
IF @POS = 0
SET @NEW_ACCOUNT = @NEW_ACCOUNT + @DELIM
--see if have one on end
--ELSE IF CHARINDEX(@DELIM,@NEW_ACCOUNT,LEN(@NEW_ACCOUNT)) = 0
--  SET @NEW_ACCOUNT = @NEW_ACCOUNT + @DELIM

SET @ERRCODE = @@ERROR
IF @ERRCODE <> 0
GOTO THEEXIT

THEEXIT:
SET @RETURN = @ERRCODE

IF @ERRCODE > 13000
RAISERROR(@ERRCODE,16,1)
RETURN @RETURN

END --SP_INTERF_GP_FORMATACCOUNT
GO
