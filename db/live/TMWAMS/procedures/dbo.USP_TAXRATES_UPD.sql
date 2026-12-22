----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.20 SQL SCRIPT
--- TMT1220_Script2.sql
---
---  CHANGED 09/29/2014 JMB PTS: 80536
---  CREATED 09/02/2014 SK (PTS: 80536) moved update outside if so it would run
---  CREATED 11/15/2011 MB (PCR: 7488)
----------------------------------
CREATE PROCEDURE [dbo].[USP_TAXRATES_UPD]
    (
      @ERRORID [INTEGER] OUTPUT ,
      @TAXRATEID [INTEGER] ,
      @TAXCODE [VARCHAR](12) ,
      @DESCRIP [VARCHAR](60) = NULL ,
      @TAXPCT [NUMERIC](15, 6) = NULL ,
      @FLATTAX [NUMERIC](15, 6) = NULL ,
      @CHGCATEG [VARCHAR](12) ,
      @MODIFIED [SMALLDATETIME] = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL ,
      @INCLUDETAXINVENTORY [CHAR](1) = NULL ,
      @ACTIVECODE [CHAR](1) = NULL
    )
AS 
    BEGIN
        DECLARE @YES [CHAR](1)
        DECLARE @NO [CHAR](1)
        DECLARE @BLANK [CHAR](1)
        DECLARE @U [CHAR](1)
        SET @U = CHAR(85)
        SET @YES = CHAR(89)
        SET @NO = CHAR(78)
        SET @BLANK = CHAR(32)
        SET @ERRORID = 0
        SET @ACTIVECODE = ISNULL(UPPER(@ACTIVECODE), @YES)
        SET @INCLUDETAXINVENTORY = ISNULL(UPPER(@INCLUDETAXINVENTORY), @YES)
        SET @MODIFIEDBY = UPPER(ISNULL(@MODIFIEDBY, SUSER_SNAME()))
        SET @MODIFIED = ISNULL(@MODIFIED, CAST(GETDATE() AS [SMALLDATETIME]))
        SET @TAXCODE = UPPER([dbo].[TMT_TRIM](@TAXCODE))
        SET @DESCRIP = [dbo].[TMT_TRIM](@DESCRIP)
        SET @CHGCATEG = UPPER([dbo].[TMT_TRIM](@CHGCATEG))


        IF UPPER(ISNULL(@ACTIVECODE, @YES)) NOT IN ( @NO, @YES ) 
            BEGIN
                SELECT  @ERRORID = 575  --'ACTIVECODE must be Y/N'
                GOTO THEEXIT
            END




        IF UPPER(ISNULL(@INCLUDETAXINVENTORY, @YES)) NOT IN ( @NO, @YES ) 
            BEGIN
                SELECT  @ERRORID = 629 -- 'INCLUDETAXINVENTORY must be Y/N'
                GOTO THEEXIT
            END

        IF [dbo].[TMT_CDKEYTYP_ISVALID]('CHGCATEG', @CHGCATEG) = 0 
            BEGIN
                SELECT  @ERRORID = 579 -- INVALID TAX METHOD
                GOTO THEEXIT
            END



        IF ( SELECT COUNT(1)
             FROM   [dbo].[TMTCODES] (NOLOCK)
             WHERE  [CODEKEY] = 'CHGCATEG'
                    AND [CODE] = @TAXCODE
                    AND [ACTIVECODE] = @ACTIVECODE
           ) = 0 
            BEGIN
                INSERT  INTO [dbo].[TMTCODES]
                        ( [CODEKEY] ,
                          [CODE] ,
                          [DESCRIP] ,
                          [TYPE] ,
                          [ACTIVECODE]
                        )
                VALUES  ( 'CHGCATEG' ,
                          @TAXCODE ,
                          @BLANK ,
                          @U ,
                          @ACTIVECODE
                        )

                IF ISNULL(@TAXRATEID, -1) = -1 
                    BEGIN
                        SELECT  @TAXRATEID = [TAXRATEID]
                        FROM    [dbo].[TAXRATES]
                        WHERE   TAXCODE = @TAXCODE
                    END
            END
            
            
        IF @TAXRATEID > 0 
            BEGIN
                UPDATE  TAXRATES
                SET     TAXCODE = @TAXCODE ,
                        DESCRIP = @DESCRIP ,
                        TAXPCT = @TAXPCT ,
                        FLATTAX = @FLATTAX ,
                        CHGCATEG = @CHGCATEG ,
                        MODIFIED = @MODIFIED ,
                        MODIFIEDBY = @MODIFIEDBY ,
                        INCLUDETAXINVENTORY = @INCLUDETAXINVENTORY ,
                        ACTIVECODE = @ACTIVECODE
                WHERE   TAXRATES.TAXRATEID = @TAXRATEID
            END

        THEEXIT:

    END
GO
