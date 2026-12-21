----------------------------------
--- Transman/SQL
--- Version 12.10 SQL SCRIPT
--- TMT1210_MC_Procs.sql
--- Created 07/01/2011  JA
----------------------------------

CREATE PROCEDURE [dbo].[SP_INTERF_MC_VMJ_DELETE] (
@DOCID INT
)
AS
BEGIN

DECLARE @ERROR_CODE INT
DECLARE @ERRCODE INT

SET @ERROR_CODE = 0

--PRINT '>>> SP_INTERF_MC_VMJ_DELETE'

--delete for one doc
IF ISNULL(@DOCID,'') <> ''
DELETE FROM [dbo].[INTERF_MC_VMJ]
WHERE DOCID = @DOCID

--delete all interface records
ELSE
DELETE FROM [dbo].[INTERF_MC_VMJ]

SET @ERRCODE = @@ERROR
IF @ERRCODE <> 0
GOTO THEEXIT

THEEXIT:
SET @ERROR_CODE = @ERRCODE

--PRINT '<< SP_INTERF_MC_VMJ_DELETE'
IF @ERRCODE > 13000
RAISERROR(@ERRCODE,16,1)
RETURN @ERRCODE

END --sp_interf_mc_vmj_delete
GO
