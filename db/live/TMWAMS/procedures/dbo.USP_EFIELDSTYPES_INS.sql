----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 9.40.00 SQL SCRIPT
---    TMT940_Script1.sql
--- CHANGED 08/08/2008 MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_EFIELDSTYPES_INS](@EFIELDSTYPESID        [INTEGER] OUTPUT,
@EFIELDSID             [INTEGER]  = NULL,
@TYPE                  [VARCHAR](40)

)
AS
BEGIN
SET @TYPE   = UPPER([dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@TYPE))))

INSERT INTO [dbo].[EFIELDSTYPES]( [TYPE],[EFIELDSID])
VALUES(  @TYPE, @EFIELDSID)

SET @EFIELDSTYPESID =  @@IDENTITY
END

PRINT ''
PRINT '==================================================================='
PRINT 'CREATING PROCEDURE USP_EFIELDSTYPES_UPD'
PRINT '==================================================================='
PRINT ''
GO
