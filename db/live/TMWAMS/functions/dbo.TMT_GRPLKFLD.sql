----------------------------------
--- Transman/SQL
--- Version 11.40 SQL Script
--- TMT1140_AcctStruct_Procs.sql
--- created 11/22/2010
----------------------------------
create FUNCTION TMT_GRPLKFLD (
@FLDID [INTEGER])
RETURNS @FIELD_TBL TABLE (
[RESULTID]       [INTEGER] IDENTITY(1,1) NOT NULL,
[GRPLKFLDID]     [INTEGER]         not null,
[LKTABLE]        [VARCHAR](24) null,
[LKFLD]          [VARCHAR](24) null,
[LKFILTERFLD]    [VARCHAR](24) null,
[LKSRCFLD]       [VARCHAR](24) null,
[LKDISPLAYFLD]   [VARCHAR](24) null,
[LKTYPE]         [VARCHAR](12) null
)
AS
BEGIN
INSERT @FIELD_TBL
SELECT
[GRPLKFLDID],
[LKTABLE],
[LKFLD],
[LKFILTERFLD],
[LKSRCFLD],
[LKDISPLAYFLD],
[LKTYPE]
FROM [dbo].[GRPLKFLD]
WHERE [GRPLKFLDID] = @FLDID

RETURN
END
GO
