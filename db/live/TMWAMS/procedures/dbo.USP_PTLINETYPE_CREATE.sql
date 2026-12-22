----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CREATED 07/07/2014 BP PCR 9714
--- CREATED 09/17/2014 JMB PCR 9714 (missing @LINETYPE of VENDOR)
----------------------------------
CREATE PROCEDURE [dbo].[USP_PTLINETYPE_CREATE]
    @ERRORID INTEGER OUTPUT ,
    @PRICETBLID INT ,
    @LINETYPE VARCHAR(12) ,
    @COSTBASIS VARCHAR(12) ,
    @USEFLAT CHAR(1) ,
    @FLATMARKUP NUMERIC(15, 6)
AS 
    BEGIN

        DECLARE @MODE VARCHAR(10)
        SET @ERRORID = 0
        
        IF NOT EXISTS ( SELECT  1
                        FROM    DBO.PRICETBL
                        WHERE   PRICETBLID = @PRICETBLID ) 
            BEGIN
                SELECT  @ERRORID = 533 -- INVALID PRICETBLID
                GOTO THEEXIT
            END
        
        IF @LINETYPE NOT IN ( 'COMMENT', 'DISCOUNT', 'FEE', 'FREIGHT', 'FUEL',
                              'LABOR', 'MISC', 'PART', 'SERVICES', 'TAX', 'VENDOR' ) 
            BEGIN
                SELECT  @ERRORID = 865 -- INVALID LINETYPE
                GOTO THEEXIT	
            END     
                
        IF EXISTS ( SELECT  1
                    FROM    [DBO].[PTLINETYPE]
                    WHERE   [PRICETBLID] = @PRICETBLID
                            AND [LINETYPE] = @LINETYPE ) 
            BEGIN
                SET @MODE = 'UPDATE'
            END
        ELSE 
            BEGIN
                SET @MODE = 'INSERT'
            END
		
        IF @MODE = 'INSERT' 
            BEGIN
                INSERT  INTO [DBO].[PTLINETYPE]
                        ( PRICETBLID ,
                          LINETYPE ,
                          COSTBASIS ,
                          USEFLAT ,
                          FLATMARKUP
                                
                        )
                        SELECT  @PRICETBLID ,
                                @LINETYPE ,
                                @COSTBASIS ,
                                @USEFLAT ,
                                @FLATMARKUP
			
			
                  
            END
            
        IF @MODE = 'UPDATE' 
            BEGIN
                UPDATE  [DBO].[PTLINETYPE]
                SET     COSTBASIS = @COSTBASIS ,
                        USEFLAT = @USEFLAT ,
                        FLATMARKUP = @FLATMARKUP
                WHERE   [PRICETBLID] = @PRICETBLID
                        AND [LINETYPE] = @LINETYPE 
            END
		
	

        THEEXIT:
           
    END
GO
