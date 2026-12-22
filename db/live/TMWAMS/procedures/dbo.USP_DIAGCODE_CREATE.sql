------------------------------------------------------------------------------------------------------------------------------------------------------
-- PROVIDES USP_DIAGCODE_CREATE
-- REQUIRES none
-- MINVERSION 18.2

---  TMT AMS from TMWSYSTEMS
---  Changed 07/19/2018 TG WE-213659  - Added the Parameter from @HTML
---  Changed 04/26/2017 AS WE-206671  - Renamed the Parameter from @HTML TO @DIAGNOSTIC
---  CREATED 05/21/2015 RR PTS:88673  - Added HTML field Port to .NET for Diag Definitions
------------------------------------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_DIAGCODE_CREATE]
(
@DIAGID [INTEGER] OUTPUT
, @DESCRIP [CHAR](60)
, @DIAGNOSTIC [VARCHAR](MAX) = NULL
, @OBJTYPE [INTEGER] = NULL
, @OBJID [INTEGER] = NULL
, @HTML [VARCHAR](MAX) = NULL
)
AS
BEGIN
IF NOT EXISTS ( SELECT  @DIAGID
FROM    [dbo].[DIAGCODE] (NOLOCK)
WHERE   DIAGID = @DIAGID )
BEGIN
IF ISNULL(@DIAGID, 0) = 0
BEGIN
EXEC [dbo].[SP_NEXT_GEN_DIAGCODE_DIAGID] 1, @DIAGID OUTPUT
END

IF ISNULL(@OBJTYPE, 0) = 0
BEGIN
SET @OBJTYPE = ( SELECT FLDSETID
FROM   [dbo].[ETABLES]
WHERE  TBLNAME = 'DIAGCODE'
)
END

IF ISNULL(@OBJID, 0) = 0
BEGIN
EXEC [dbo].[SP_NEXT_GEN_OBJID] 1, @OBJID OUTPUT
END

EXEC [dbo].[USP_DIAGCODE_INS] @DIAGID OUTPUT, @DESCRIP, @DIAGNOSTIC, @OBJTYPE, @OBJID, @HTML
END
ELSE
BEGIN
EXEC [dbo].[USP_DIAGCODE_UPD] @DIAGID, @DESCRIP, @DIAGNOSTIC, @HTML
END
END
GO
