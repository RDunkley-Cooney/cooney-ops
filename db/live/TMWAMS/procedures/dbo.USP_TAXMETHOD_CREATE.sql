----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.20 SQL SCRIPT
--- TMT1220_Script2.sql
---
---  CREATED 09/18/2014 JMB (PTS: 80536)
---  CREATED 09/02/2014 SK (PTS: 80536)
---  CREATED 08/28/2014 SK (PTS: 80536)
---  CREATED 11/15/2011 MB (PCR: 7488)
----------------------------------
CREATE PROCEDURE [dbo].[USP_TAXMETHOD_CREATE]
    (
      @ERRORID [INTEGER] OUTPUT ,
      @TAXMETHODID [INTEGER] OUTPUT ,
      @SHOPID [VARCHAR](12) ,
      @VENDORID [VARCHAR](12) = NULL ,
      @CUSTID [INTEGER] = NULL ,
      @TAXTYPE [CHAR](1) = NULL
    )
AS 
    BEGIN
        DECLARE @YES [CHAR](1)
        DECLARE @NO [CHAR](1)
        DECLARE @BLANK [CHAR](1)
        DECLARE @S [CHAR](1)
        SET @S = CHAR(83)
        SET @YES = CHAR(89)
        SET @NO = CHAR(78)
        SET @BLANK = CHAR(32)
        SET @ERRORID = 0
        SET @TAXMETHODID = ISNULL(@TAXMETHODID, -1)

        IF ( SELECT COUNT([SHOPID])
             FROM   [dbo].[SHOP]  (NOLOCK)
             WHERE  [SHOPID] = @SHOPID
           ) = 0 
            BEGIN
                SELECT  @ERRORID = 512  --'Invalid SHOP'
                GOTO THEEXIT
            END

        IF UPPER(ISNULL(@TAXTYPE, @YES)) NOT IN ( @NO, 'S', 'V', 'C' ) 
            BEGIN
                SELECT  @ERRORID = 629 -- 'TAXTYPE must be S/V/C/N'
                GOTO THEEXIT
            END

        IF ( @VENDORID IS NOT NULL ) 
            BEGIN
                IF ( SELECT COUNT([VENDORID])
                     FROM   [dbo].[VENDORS]
                     WHERE  [VENDORID] = @VENDORID
                   ) > 0 
                    BEGIN
                        UPDATE  [dbo].[VENDORS]
                        SET     [ACTIVECODE] = @YES
                        WHERE   [VENDORID] = @VENDORID
                    END
                ELSE 
                    BEGIN
                        SET @ERRORID = 530-- VENDORID NOT FOUND IN VENDORS
                        GOTO THEEXIT
                    END
            END
		
        IF ISNULL(@CUSTID, -1) = -1
            AND ISNULL(@VENDORID, @BLANK) = @BLANK 
            BEGIN
                SET @ERRORID = 630
                GOTO THEEXIT
            END

		-- lookup by vendor
        IF @TAXMETHODID <= 0
            AND ISNULL(@VENDORID, @BLANK) = @BLANK  
            BEGIN
                SELECT  @TAXMETHODID = TAXMETHODID
                FROM    [dbo].[TAXMETHOD]
                WHERE   SHOPID = @SHOPID
                        AND VENDORID = @VENDORID
            END
		
		-- lookup by customer
        IF @TAXMETHODID <= 0
            AND ISNULL(@CUSTID, -1) > 0 
            BEGIN
                SELECT  @TAXMETHODID = TAXMETHODID
                FROM    [dbo].[TAXMETHOD]
                WHERE   SHOPID = @SHOPID
                        AND CUSTID = @CUSTID				
            END
           
        IF ISNULL(@TAXMETHODID, -1) = -1 
            BEGIN
                SET @TAXMETHODID = NULLIF(@TAXMETHODID, -1)
                EXECUTE [dbo].[USP_TAXMETHOD_INS] @ERRORID OUTPUT,
                    @TAXMETHODID OUTPUT, @SHOPID, @VENDORID, @CUSTID, @TAXTYPE

            END
        ELSE 
            BEGIN
                EXECUTE [dbo].[USP_TAXMETHOD_UPD] @ERRORID OUTPUT,
                    @TAXMETHODID, @SHOPID, @VENDORID, @CUSTID, @TAXTYPE

            END
        THEEXIT:
    END
GO
