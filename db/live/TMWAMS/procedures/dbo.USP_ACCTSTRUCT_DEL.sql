----------------------------------
--- Transman/SQL
--- Version 11.40 SQL Script
--- TMT1140_AcctStruct_Procs.sql
--- created 11/22/2010
----------------------------------
CREATE PROCEDURE [dbo].[USP_ACCTSTRUCT_DEL](
@ACCTSTRUCTID [INTEGER])
AS
BEGIN
DECLARE @RETURN [INTEGER]
SET @RETURN = 0
DELETE FROM [dbo].[ACCTSTRUCT]
WHERE [ACCTSTRUCTID] = @ACCTSTRUCTID
RETURN @RETURN
END
GO
