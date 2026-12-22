----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 10/28/2013  MB PCR:9094
---  CREATED 7/19/2013 CR (PCR: 9094)
----------------------------------
CREATE PROCEDURE [dbo].[USP_EMPTOOLS_CREATE]
       (
        @ERRORID [INTEGER] OUTPUT
       ,@EMPTOOLID [INTEGER] OUTPUT
       ,@EMPID [VARCHAR](12)
       ,@TOOLID [INT]
       ,@MFGCODE [VARCHAR](12) = NULL
       ,@QUANTITY [NUMERIC](15, 6) = NULL
       ,@SERIALNUM [VARCHAR](24) = NULL
       ,@PURCHDATE [SMALLDATETIME] = NULL
       ,@TOOLVALUE [NUMERIC](15, 6) = NULL
       ,@MODIFIEDBY [VARCHAR](40) = NULL
       )
AS 
       BEGIN
             DECLARE @MODIFIED [SMALLDATETIME]
             SET @ERRORID = 0


             SET @QUANTITY = ISNULL(@QUANTITY, 1.0)
             SET @TOOLVALUE = ISNULL(@TOOLVALUE, 0.0)
             SET @MODIFIEDBY = dbo.[TMT_TRIM](ISNULL(@MODIFIEDBY, SYSTEM_USER))
             SET @MODIFIED = ISNULL(@MODIFIED, CAST(GETDATE() AS [SMALLDATETIME]))
             SET @EMPID = dbo.[TMT_TRIM](UPPER(dbo.[TMT_RIPOUTQUOTES](@EMPID)))
             SET @MFGCODE = NULLIF(dbo.[TMT_TRIM](UPPER(dbo.[TMT_RIPOUTQUOTES](@MFGCODE))),'')
             SET @SERIALNUM = dbo.[TMT_TRIM](dbo.[TMT_RIPOUTQUOTES](@SERIALNUM))





--parameter checking
             IF ( ( SELECT  COUNT(1)
                    FROM    [dbo].[EMPLOYEE] WITH ( NOLOCK )
                    WHERE   EMPID = @EMPID
                  ) = 0 ) 
                BEGIN
                      SET @ERRORID = 564 --Invalid Employee
                END

             IF ( ( SELECT  COUNT(1)
                    FROM    [dbo].[TOOLSMST] WITH ( NOLOCK )
                    WHERE   TOOLID = @TOOLID
                  ) = 0 ) 
                BEGIN
                      SET @ERRORID = 713 -- Make new errorid in LANGFLD for invalid ToolID
                END
 
            IF ISNULL(@MFGCODE,'') <> ''
             IF [dbo].[TMT_CDKEYTYP_ISVALID]('0034', @MFGCODE) = 0 
                BEGIN
-- CODE IS NOT FOUND IN MFGCODES
                      SET @ERRORID = 515
                END

             IF ( @ERRORID = 0 ) 
                BEGIN
                      IF ( SELECT COUNT(1)
                           FROM   [dbo].[EMPTOOLS] WITH ( NOLOCK )
                           WHERE  EMPTOOLID = @EMPTOOLID
                         ) = 0 
                         BEGIN
                               IF ISNULL(@EMPTOOLID, -1) <= 0 
                                  BEGIN
                                        EXEC [dbo].[SP_NEXT_GEN_EMPTOOLS_EMPTOOLID] 1, @EMPTOOLID OUTPUT
                                  END
--insert new record
                               INSERT INTO [dbo].[EMPTOOLS]
                                      ( 
                                       EMPTOOLID
                                      ,EMPID
                                      ,TOOLID
                                      ,MFGCODE
                                      ,QUANTITY
                                      ,SERIALNUM
                                      ,PURCHDATE
                                      ,TOOLVALUE
                                      ,MODIFIED
                                      ,MODIFIEDBY
                                      )
                               VALUES ( 
                                       @EMPTOOLID
                                      ,@EMPID
                                      ,@TOOLID
                                      ,@MFGCODE
                                      ,@QUANTITY
                                      ,@SERIALNUM
                                      ,@PURCHDATE
                                      ,@TOOLVALUE
                                      ,@MODIFIED
                                      ,@MODIFIEDBY
                                      )
                         END
                      ELSE 
                         BEGIN
--update existing record
                               UPDATE [dbo].[EMPTOOLS]
                               SET    EMPID = @EMPID
                                     ,TOOLID = @TOOLID
                                     ,MFGCODE = @MFGCODE
                                     ,QUANTITY = @QUANTITY
                                     ,SERIALNUM = @SERIALNUM
                                     ,PURCHDATE = @PURCHDATE
                                     ,TOOLVALUE = @TOOLVALUE
                                     ,MODIFIED = @MODIFIED
                                     ,MODIFIEDBY = @MODIFIEDBY
                               WHERE  EMPTOOLID = @EMPTOOLID
                         END
                END
       END
GO
