----------------------------------
--- Transman/SQL
--- Version 11.40 SQL Script
--- TMT1140_AcctStruct_Procs.sql
--- created 11/22/2010
----------------------------------
create FUNCTION TMT_GRPLKDEF_BY_NAME (
@DEFNAME [VARCHAR](24), @LANGFILE [VARCHAR](24))
RETURNS @DEF TABLE (
[RESULTID] [INTEGER] IDENTITY(1,1) NOT NULL,
[GRPLKDEFID]           [INTEGER]                  NOT NULL,
[GRPLKDEFNAME]         [VARCHAR](24)          null,
[INTEGRATIONID]        [INTEGER]                  null,
[KEY1LKFLDID]          [INTEGER]                  null,
[KEY1FILTER]           [VARCHAR](24)          null,
[KEY2LKFLDID]          [INTEGER]                  null,
[KEY2FILTER]           [VARCHAR](24)          null,
[KEY3LKFLDID]          [INTEGER]                  null,
[KEY3FILTER]           [VARCHAR](24)          null,
[ASSIGNLKFLDID]        [INTEGER]                  null,
[ASSIGNFILTER]         [VARCHAR](24)          null,
[GRPLKTYPE]            [CHAR](12)             null,
[ACTIVECODE]           [CHAR](1)              null,
[FLAGS]                [VARCHAR](24)          null,
[OPTIONS]              [VARCHAR](24)          null,
[DESCRIPLANGFLDID]     [INTEGER]                  null,
[KEY1LABEL]            [VARCHAR](24)          null,
[KEY2LABEL]            [VARCHAR](24)          null,
[KEY3LABEL]            [VARCHAR](24)          null,
[ASSIGNLABEL]          [VARCHAR](24)          null
)

AS
BEGIN
DECLARE @DEFID [INTEGER]

SELECT @DEFID = [GRPLKDEFID]
FROM [dbo].[GRPLKDEF]
WHERE [GRPLKDEFNAME] = @DEFNAME

INSERT @DEF
SELECT
GRPLKDEFID,
GRPLKDEFNAME,
INTEGRATIONID,
KEY1LKFLDID,
KEY1FILTER,
KEY2LKFLDID,
KEY2FILTER,
KEY3LKFLDID,
KEY3FILTER,
ASSIGNLKFLDID,
ASSIGNFILTER,
GRPLKTYPE,
ACTIVECODE,
FLAGS,
OPTIONS,
DESCRIPLANGFLDID,
KEY1LABEL,
KEY2LABEL,
KEY3LABEL,
ASSIGNLABEL
FROM [dbo].[TMT_GRPLKDEF_BY_ID](@DEFID, @LANGFILE)

RETURN
END
GO
