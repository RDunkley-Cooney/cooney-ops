----------------------------------
-- PROVIDES USPE_IES_ACCTTRAN_DEL
-- REQUIRES none
-- MINVERSION 18.2

--- MODIFIED 07/24/2018 WE-217114 JWH Changes - Fixed Query for @PURGETYPE = 'AR'. A 'NOT' was missing.
--- CREATED 05/15/2017 Soujanya Cherukuri WE-207080  Purge proc for IES transactions -- Soujanya
----------------------------------
--- PURGE AP --- EXEC [dbo].[USP_ACCTTRAN_DEL] 'AP'
--- PURGE AR --- EXEC [dbo].[USP_ACCTTRAN_DEL] 'AR'
--- PURGE GL --- EXEC [dbo].[USP_ACCTTRAN_DEL] 'GL'
----------------------------------
CREATE PROCEDURE [dbo].[Uspe_ies_accttran_del] (@PURGETYPE CHAR(2) = NULL)
AS
BEGIN
SET nocount ON

DECLARE @MINTEMPID [INTEGER]
DECLARE @MAXTEMPID [INTEGER]
DECLARE @DOCID [INTEGER]
DECLARE @TRANSID [INTEGER]

SELECT @PURGETYPE = Upper(Isnull(@PURGETYPE, 'GL'))

IF Object_id('tempdb..#TEMPACCTTRAN_PURGE') IS NULL
BEGIN
CREATE TABLE #tempaccttran_purge
(
[tempaccttran_purgeid] [INTEGER] IDENTITY(1, 1),
[docid]                [INTEGER],
[transid]              [INTEGER]
)
END
ELSE
BEGIN
DELETE FROM #tempaccttran_purge
END

IF @PURGETYPE = 'GL'
BEGIN
INSERT INTO #tempaccttran_purge
([docid],
[transid])
SELECT DISTINCT AGL.docid,
AT.transid
FROM   accttrangl AGL
LEFT OUTER JOIN accttranorder_error ATE
ON ( AGL.docid = ATE.docid )
JOIN accttran AT
ON ( AGL.transid = AT.transid
AND AT.posted IS NOT NULL )
WHERE  ( AGL.docid NOT IN (SELECT docid
FROM   accttranorder_export) )
OR ( AGL.docid IN (SELECT docid
FROM   accttranorder_export
WHERE  export_status = 'STG') )
END
ELSE IF @PURGETYPE = 'AP'
BEGIN
INSERT INTO #tempaccttran_purge
([docid],
[transid])
SELECT DISTINCT AAP.docid,
AT.transid
FROM   accttranap AAP
LEFT OUTER JOIN accttranorder_error ATE
ON ( AAP.docid = ATE.docid )
JOIN accttran AT
ON ( AAP.transid = AT.transid
AND AT.posted IS NOT NULL )
WHERE  ( AAP.docid NOT IN (SELECT docid
FROM   accttranorder_export) )
OR ( AAP.docid IN (SELECT docid
FROM   accttranorder_export
WHERE  export_status = 'STG') )
END
ELSE IF @PURGETYPE = 'AR'
BEGIN
INSERT INTO #tempaccttran_purge
([docid],
[transid])
SELECT DISTINCT AAR.docid,
AT.transid
FROM   accttranar AAR
LEFT OUTER JOIN accttranorder_error ATE
ON ( AAR.docid = ATE.docid )
JOIN accttran AT
ON ( AAR.transid = AT.transid
AND AT.posted IS NOT NULL )
WHERE  ( AAR.docid NOT IN (SELECT docid
FROM   accttranorder_export) )
OR ( AAR.docid IN (SELECT docid
FROM   accttranorder_export
WHERE  export_status = 'STG') )
END

--select * from #TEMPACCTTRAN_PURGE
SELECT @MINTEMPID = Isnull(Min([tempaccttran_purgeid]), 1)
FROM   #tempaccttran_purge

SELECT @MAXTEMPID = [dbo].[Tmt_increment](
Isnull(Max([tempaccttran_purgeid])
, 1))
FROM   #tempaccttran_purge

SET nocount OFF

WHILE @MINTEMPID < @MAXTEMPID
BEGIN
SELECT @DOCID = [docid],
@TRANSID = [transid]
FROM   #tempaccttran_purge
WHERE  tempaccttran_purgeid = @MINTEMPID

IF @PURGETYPE = 'AP'
BEGIN
DELETE FROM [dbo].[accttranap]
WHERE  [docid] = @DOCID
END
ELSE IF @PURGETYPE = 'AR'
BEGIN
DELETE FROM [dbo].[accttranar]
WHERE  [docid] = @DOCID
END
ELSE IF @PURGETYPE = 'GL'
BEGIN
DELETE FROM [dbo].[accttrangl_company]
WHERE  [docid] = @DOCID

DELETE FROM [dbo].[accttrangl]
WHERE  [docid] = @DOCID
END

DELETE FROM [dbo].[accttranorder_company]
WHERE  [docid] = @DOCID

DELETE FROM [dbo].[accttranorder_error]
WHERE  [docid] = @DOCID

DELETE FROM [dbo].[accttranorder_export]
WHERE  [docid] = @DOCID
AND [export_status] = 'STG'

DELETE FROM [dbo].[accttranorder]
WHERE  [docid] = @DOCID

--select @@ROWCOUNT as 'ROWS DELETED'
UPDATE [dbo].[accttran]
SET    [posted] = NULL
WHERE  [transid] = @TRANSID

SET @MINTEMPID = [dbo].[Tmt_increment](@MINTEMPID)
END

SET nocount ON

IF Object_id('tempdb..#TEMPACCTTRAN_PURGE') IS NOT NULL
BEGIN
DROP TABLE #tempaccttran_purge
END

SET nocount OFF
END
GO
