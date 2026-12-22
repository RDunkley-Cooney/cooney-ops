----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.20 SQL SCRIPT
--- TMT1220_Script2.sql
---
---  CHANGED 09/29/2014 JMB PTS: 80536
---  CREATED 11/15/2011 MB (PCR: 7488)
----------------------------------
CREATE PROCEDURE [dbo].[USP_TAXRATES_CREATE]
    (
      @ERRORID [INTEGER] OUTPUT ,
      @TAXRATEID [INTEGER] OUTPUT ,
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
        SET @TAXRATEID = ISNULL(@TAXRATEID, -1)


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


        IF ISNULL(@TAXRATEID, -1) = -1 
            BEGIN
                SELECT  @TAXRATEID = [TAXRATEID]
                FROM    [dbo].[TAXRATES]
                WHERE   TAXCODE = @TAXCODE
            END



        IF @TAXRATEID = -1 
            BEGIN
                SET @TAXRATEID = NULLIF(@TAXRATEID, -1)
                EXECUTE [dbo].[USP_TAXRATES_INS] @ERRORID OUTPUT,
                    @TAXRATEID OUTPUT, @TAXCODE, @DESCRIP, @TAXPCT, @FLATTAX,
                    @CHGCATEG, @MODIFIED, @MODIFIEDBY, @INCLUDETAXINVENTORY,
                    @ACTIVECODE
            END
        ELSE 
            BEGIN
                EXECUTE [dbo].[USP_TAXRATES_UPD] @ERRORID OUTPUT, @TAXRATEID,
                    @TAXCODE, @DESCRIP, @TAXPCT, @FLATTAX, @CHGCATEG,
                    @MODIFIED, @MODIFIEDBY, @INCLUDETAXINVENTORY, @ACTIVECODE
            END
        THEEXIT:
    END
GO
