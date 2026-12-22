----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CHANGED 10/14/2013  MB PCR:8653
---  CREATED 2/11/2013 CR (PCR: 8653)
----------------------------------
CREATE PROCEDURE [dbo].[USP_SHOPTOOL_CREATE]
      (
       @ERRORID [INTEGER] OUTPUT
      ,@SHOPTOOLID [INTEGER] OUTPUT
      ,@SHOPID [VARCHAR](12)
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
            SET @SHOPID = dbo.[TMT_TRIM](UPPER(dbo.[TMT_RIPOUTQUOTES](@SHOPID)))
            SET @MFGCODE = NULLIF(dbo.[TMT_TRIM](UPPER(dbo.[TMT_RIPOUTQUOTES](@MFGCODE))),'')
            SET @SERIALNUM = dbo.[TMT_TRIM](dbo.[TMT_RIPOUTQUOTES](@SERIALNUM))





--parameter checking
            IF ( ( SELECT COUNT(1)
                   FROM   [dbo].[SHOP] WITH ( NOLOCK )
                   WHERE  SHOPID = @SHOPID
                 ) = 0 ) 
               BEGIN
                     SET @ERRORID = 512 --Invalid ShopID
               END

            IF ( ( SELECT COUNT(1)
                   FROM   [dbo].[TOOLSMST] WITH ( NOLOCK )
                   WHERE  TOOLID = @TOOLID
                 ) = 0 ) 
               BEGIN
                     SET @ERRORID = 713 -- Make new errorid in LANGFLD for invalid ToolID
               END



            IF ISNULL(@MFGCODE, '') <> '' 
               BEGIN
                     IF [dbo].[TMT_CDKEYTYP_ISVALID]('0034', @MFGCODE) = 0 
                        BEGIN
-- CODE IS NOT FOUND IN MFGCODES
                              SET @ERRORID = 515
                        END
               END


            IF ( @ERRORID = 0 ) 
               BEGIN
                     IF ( SELECT  COUNT(1)
                          FROM    [dbo].[SHOPTOOL] WITH ( NOLOCK )
                          WHERE   SHOPTOOLID = @SHOPTOOLID
                        ) = 0 
                        BEGIN
                              IF ISNULL(@SHOPTOOLID, -1) <= 0 
                                 BEGIN
                                       EXEC [dbo].[SP_NEXT_GEN_SHOPTOOL_SHOPTOOLID] 1, @SHOPTOOLID OUTPUT
                                 END
--insert new record
                              INSERT  INTO [dbo].[SHOPTOOL]
                                      ( 
                                       SHOPTOOLID
                                      ,SHOPID
                                      ,TOOLID
                                      ,MFGCODE
                                      ,QUANTITY
                                      ,SERIALNUM
                                      ,PURCHDATE
                                      ,TOOLVALUE
                                      ,MODIFIED
                                      ,MODIFIEDBY
                                      )
                              VALUES  ( 
                                       @SHOPTOOLID
                                      ,@SHOPID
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
                              UPDATE  [dbo].[SHOPTOOL]
                              SET     SHOPID = @SHOPID
                                     ,TOOLID = @TOOLID
                                     ,MFGCODE = @MFGCODE
                                     ,QUANTITY = @QUANTITY
                                     ,SERIALNUM = @SERIALNUM
                                     ,PURCHDATE = @PURCHDATE
                                     ,TOOLVALUE = @TOOLVALUE
                                     ,MODIFIED = @MODIFIED
                                     ,MODIFIEDBY = @MODIFIEDBY
                              WHERE   SHOPTOOLID = @SHOPTOOLID
                        END
               END
      END
GO
