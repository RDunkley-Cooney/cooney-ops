----------------------------------
--- Transman/SQL
--- Version 11.40 SQL Script
--- TMT1140_AcctStruct_Procs.sql
--- created 11/22/2010
----------------------------------

create FUNCTION TMT_LANG_FILEID (
@LANGFILE [VARCHAR](24))
RETURNS [INTEGER]
AS
BEGIN
DECLARE @LANGFILEID INT
--allow langfile to be blank
--use users language
SELECT @LANGFILE = [LANGFILE]
FROM [dbo].[USERS]
WHERE [USERNAME] = SYSTEM_USER
--if user lang not found, use english
IF ISNULL(@LANGFILE,'') = ''
SET @LANGFILEID = 1

--convert langfile to langfileid
ELSE
SELECT @LANGFILEID = [LANGFILEID]
FROM [dbo].[LANGFILE]
WHERE [LANGFILE] = @LANGFILE

--if not found, set to english
IF ISNULL(@LANGFILEID,-1) = -1
SET @LANGFILEID = 1

RETURN @LANGFILEID
END
GO
