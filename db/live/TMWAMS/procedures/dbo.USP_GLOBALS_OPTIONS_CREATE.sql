----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 10/4/2013  MB PCR:9256 Change to allow null for display order
--- CHANGED 8/21/2013  MB PCR:
--- MODIFIED 07/01/2013 AJT PCR: 8696 Added WARNING and WARNINGVALUE
--- MODFIFIED 06/04/2013 CP PCR: 8696 Added PRODUCTSUBCATEGORY
--- CREATED 11/15/2011 MB (PCR: 7677)
--- CHANGED 8/19/2011  MB PCR:7420
--- MODIFIED 02/24/2011 SK - display order auto-incremented (when NULL)
--- CREATED 02/14/2011  MB
---
----------------------------------
CREATE PROCEDURE [dbo].[USP_GLOBALS_OPTIONS_CREATE]
      (
       @ERRORID [INTEGER] OUTPUT
      ,@GLOBALS_OPTIONSID [INTEGER] OUTPUT
      ,@GLBMAPTYPE [CHAR](1)
      ,@GLBSECTION [VARCHAR](12)
      ,@GLBKEY [VARCHAR](12)
      ,@DESCRIP [VARCHAR](60)
      ,@FIELDDESCRIPID [INT] = NULL
      ,@DISPLAYSTATUSID [TINYINT] = NULL
      ,@DISPLAYORDER [INT] = NULL
      ,@PRODUCT [VARCHAR](50) = NULL
      ,@PRODUCTCATEGORY [VARCHAR](50) = NULL
      ,@ACTIVECODE [CHAR](1) = NULL
      ,@PRODUCTSUBCATEGORY [VARCHAR](50) = NULL
      ,@WARNING [VARCHAR](254) = NULL
      ,@WARNINGVALUE [VARCHAR](254) = NULL
      ,@MODULE [VARCHAR](50) = NULL
      ,@HINT [VARCHAR](254) = NULL
      )
AS 
      BEGIN
            SET @ERRORID = 0

-- get next display order available (adds to end, unless otherwise specified)
            --DECLARE @DISPLAYORDER1 AS [INTEGER]

            --SET @DISPLAYORDER1 = ISNULL(@DISPLAYORDER, -1)

            --IF ISNULL(@DISPLAYORDER, -1) = -1 
            --   BEGIN
            --         IF ( SELECT  COUNT(1)
            --              FROM    GLOBALS_OPTIONS
            --              WHERE   PRODUCT = @PRODUCT
            --                      AND ISNULL(PRODUCTCATEGORY, '') = ISNULL(@PRODUCTCATEGORY, '')
            --            ) > 0 
            --            BEGIN
                          
            --                  SELECT  @DISPLAYORDER1 = MAX(ISNULL(DISPLAYORDER,0)) + 1
            --                  FROM    GLOBALS_OPTIONS
            --                  WHERE   PRODUCT = @PRODUCT
            --                          AND PRODUCTCATEGORY = @PRODUCTCATEGORY
                                                                   
                                      
            --            END
            --   END

            IF ISNULL(@GLOBALS_OPTIONSID, -1) = -1 
               BEGIN
                     SELECT @GLOBALS_OPTIONSID = [GLOBALS_OPTIONSID]
                     FROM   [dbo].[GLOBALS_OPTIONS]
                     WHERE  GLBMAPTYPE = @GLBMAPTYPE
                            AND GLBSECTION = @GLBSECTION
                            AND GLBKEY = @GLBKEY
               END

            IF ISNULL(@GLOBALS_OPTIONSID, -1) = -1 
               BEGIN
                     EXEC [dbo].[USP_GLOBALS_OPTIONS_INS] @ERRORID OUTPUT, @GLOBALS_OPTIONSID OUTPUT, @GLBMAPTYPE, @GLBSECTION, @GLBKEY, @DESCRIP,
                      @FIELDDESCRIPID, @DISPLAYSTATUSID, @DISPLAYORDER, @PRODUCT, @PRODUCTCATEGORY, @ACTIVECODE, @PRODUCTSUBCATEGORY, @WARNING, @WARNINGVALUE,
                      @MODULE, @HINT

               END
            ELSE 
               BEGIN
                     EXEC [dbo].[USP_GLOBALS_OPTIONS_UPD] @ERRORID OUTPUT, @GLOBALS_OPTIONSID, @GLBMAPTYPE, @GLBSECTION, @GLBKEY, @DESCRIP, @FIELDDESCRIPID,
                      @DISPLAYSTATUSID, @DISPLAYORDER, @PRODUCT, @PRODUCTCATEGORY, @ACTIVECODE, @PRODUCTSUBCATEGORY, @WARNING, @WARNINGVALUE, @MODULE, @HINT
               END
      END
GO
