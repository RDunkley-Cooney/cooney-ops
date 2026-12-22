-----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 10/01/2014 JMB PTS 80467
--- CHANGED 09/15/2014 JMB PCR 9714
--- CHANGED 09/04/2014 JMB PCR 9714
--- CREATED 06/23/2014 BP PCR 9714
-----------------------------------
CREATE PROCEDURE [dbo].[USP_PTCOMPMU_CREATE]
    @ERRORID INTEGER OUTPUT ,
    @PRICETBLID INT ,
    @LINETYPE VARCHAR(12) ,
    @COMPCDKEY VARCHAR(12) ,
    @COMPCODE VARCHAR(12) ,
    @MARKUP NUMERIC(15, 6) = 0.00
AS 
    BEGIN
        DECLARE @MODE VARCHAR(10)
        SET @ERRORID = 0

        IF EXISTS ( SELECT  1
                    FROM    DBO.PTCOMPMU
                    WHERE   PRICETBLID = @PRICETBLID
                            AND LINETYPE = @LINETYPE
                            AND COMPCDKEY = @COMPCDKEY
                            AND COMPCODE = @COMPCODE ) 
            BEGIN
                SET @MODE = 'UPDATE'
            END
        ELSE 
            BEGIN
                SET @MODE = 'INSERT'
            END			

        IF @MODE = 'INSERT' 
            BEGIN

                --ERROR CHECKING
                IF NOT EXISTS ( SELECT  1
                                FROM    PRICETBL
                                WHERE   PRICETBLID = @PRICETBLID ) 
                    BEGIN
                        SELECT  @ERRORID = 533 -- INVALID PRICETBLID
                        GOTO THEEXIT	
                    END	

                IF @LINETYPE NOT IN ( 'COMMENT', 'DISCOUNT', 'FEE', 'FREIGHT',
                                      'FUEL', 'LABOR', 'MISC', 'PART',
                                      'VENDOR', 'SERVICES', 'TAX' ) 
                    BEGIN
                        SELECT  @ERRORID = 865 -- INVALID LINETYPE
                        GOTO THEEXIT	
                    END       


                IF [dbo].[TMT_CDKEYTYP_ISVALID](@COMPCDKEY, @COMPCODE) <> 1 
                    BEGIN
                        SELECT  @ERRORID = 514 -- INVALID CODE
                        GOTO THEEXIT	        
                    END 


                INSERT  INTO DBO.PTCOMPMU
                        ( PRICETBLID ,
                          LINETYPE ,
                          COMPCDKEY ,
                          COMPCODE ,
                          MARKUP 
                        )
                        SELECT  @PRICETBLID ,
                                @LINETYPE ,
                                @COMPCDKEY ,
                                @COMPCODE ,
                                @MARKUP 
            END

        IF @MODE = 'UPDATE' 
            BEGIN
                UPDATE  DBO.PTCOMPMU
                SET     MARKUP = @MARKUP
                WHERE   PRICETBLID = @PRICETBLID
                        AND LINETYPE = @LINETYPE
                        AND COMPCDKEY = @COMPCDKEY
                        AND COMPCODE = @COMPCODE
            END

        THEEXIT:

    END
GO
