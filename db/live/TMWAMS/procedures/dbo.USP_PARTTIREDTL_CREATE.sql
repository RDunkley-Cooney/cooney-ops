----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.20 SQL SCRIPT
--- TMT1220_Script5.sql
---
--- CREATED 2/16/2012  MB PCR:7975
----------------------------------
CREATE PROCEDURE [dbo].[USP_PARTTIREDTL_CREATE] ( @ERRORID [INTEGER] OUTPUT,
                                               @PARTTIREDTLID [INTEGER] OUTPUT,
                                               @PARTTIREID [INTEGER]  ,
                                               @AXLETYPE_TMTCODEID  [INTEGER] ,
                                               @DEPTHWARNING [INTEGER],
                                               @DEPTHREPLACE [INTEGER],
                                               @ACTIVECODE [CHAR](1) = NULL,
                                               @MODIFIEDBY  [VARCHAR](40) = NULL
    )
AS 
    BEGIN
        DECLARE @YES [CHAR](1)
        DECLARE @NO [CHAR](1)
        DECLARE @BLANK [CHAR](1)

        SET @BLANK = CHAR(32)
        SET @NO = CHAR(78)
        SET @YES = CHAR(89)
        SET @ERRORID = 0
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
        SET @PARTTIREID = ISNULL(@PARTTIREID,-1)
        SET @ACTIVECODE = ISNULL(@ACTIVECODE,@YES)
        
        IF ISNULL(@PARTTIREID,-1 ) > 0 
          BEGIN        
            IF ( SELECT COUNT(1)
                 FROM   dbo.PARTTIRE
                 WHERE  PARTTIREID = @PARTTIREID
               ) = 0 
                BEGIN              
                    SET @ERRORID = 514
                END
         END            
        
        
        
        IF ISNULL(@AXLETYPE_TMTCODEID,-1 ) > 0 
          BEGIN        
            IF ( SELECT COUNT(1)
                 FROM   dbo.TMTCODES
                 WHERE  TMTCODEID = @AXLETYPE_TMTCODEID
               ) = 0 
                BEGIN              
                    SET @ERRORID = 514
                END
         END              
        
        IF @ERRORID = 0 
          BEGIN
           IF (SELECT COUNT(1) 
               FROM dbo.PARTTIREDTL
               WHERE PARTTIREDTLID = ISNULL(@PARTTIREDTLID,-1)) = 0
             BEGIN
                  SET @PARTTIREDTLID = NULL
                  EXECUTE [dbo].[USP_PARTTIREDTL_INS] 
                     @ERRORID OUTPUT
                    ,@PARTTIREDTLID OUTPUT
                    ,@PARTTIREID
                    ,@AXLETYPE_TMTCODEID
                    ,@DEPTHWARNING
                    ,@DEPTHREPLACE
                    ,@ACTIVECODE
                    ,@MODIFIEDBY
             	
             END
            ELSE
             BEGIN
              EXECUTE [dbo].[USP_PARTTIREDTL_UPD] 
                 @ERRORID OUTPUT
                ,@PARTTIREDTLID
                ,@PARTTIREID
                ,@AXLETYPE_TMTCODEID
                ,@DEPTHWARNING
                ,@DEPTHREPLACE
                ,@ACTIVECODE
                ,@MODIFIEDBY             	
             END
          END
  END
GO
