/*
BEGIN TRANSACTION

SELECT PARKFACILITY FROM units WHERE unitid = 22

DECLARE @p9 INT
SET @p9 = 0
EXEC USP_UNIT_PHYLOCATION_UPD @UNITID = 22, @LOCATION = 'IN-SHOP',
    @SHOPID = '02', @PARKFACILITYNAME = 'Testing JOE S PARKING GARAGE',
    @PARKFACILITY = 'Testing DOWNTOWN DURHAM', @PARKSLOT = 'C59',
    @ASSETNUM = '100', @OVERRIDE = 'Y', @ERRORID = @p9 OUTPUT
SELECT  @p9

SELECT PARKFACILITY FROM units WHERE unitid = 22

ROLLBACK TRANSACTION
*/



----------------------------------  
--- TMT AMS from TMWSYSTEMS  
--- VERSION 12.30.01 SQL SCRIPT  
--- TMT1230_Script04.sql
--- CHANGED 1/26/2012   MB  PCR: 7540-1
--- CHANGED 05/05/2011  MB (PCR: 7540)
--- CHANGED 10/06/2010  MB (PCR :7149 )  
--- CHANGED 09/24/2010  MB (PCR : 7042 )  
--- CHANGED 08/31/2010  MB (PCR : 7042 )  
--- CHANGED 07/19/2010  MB (PCR : 7042 )  
--- CHANGED 08/12/2008  MB  
--- CHANGED 08/24/2006  MB  
--- CHANGED 06/02/2006  MB  
--- CHANGED 01/27/2006 MB  
--- Created 11/29/2005 MB  
----------------------------------  
-- RETURN ERRORS  
-- 0  -- NO ERROR  
-- 560 -- INVALID UNITID  
-- 561 -- INVALID SHOPID  
-- 562 -- INVALID SHOP LOCATION  
----------------------------------  
CREATE PROCEDURE USP_UNIT_PHYLOCATION_UPD
    (
      @ERRORID [INTEGER] OUTPUT ,
      @UNITID [INTEGER] ,
      @LOCATION [VARCHAR](12) = NULL ,
      @SHOPID [VARCHAR](12) = NULL ,
      @PARKFACILITYNAME [VARCHAR](60) = NULL ,
      @PARKFACILITY [VARCHAR](24) = NULL ,
      @PARKSLOT [VARCHAR](12) = NULL ,
      @ASSETNUM [VARCHAR](24) = NULL ,
      @OVERRIDE [CHAR](1) = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL  
    )
AS 
    BEGIN  
        DECLARE @BLANK [CHAR](1)  
        DECLARE @MODIFIED [DATETIME]  
        SET @MODIFIED = GETDATE()  
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())  
        SET @BLANK = CHAR(32)  
  
  
        SET @OVERRIDE = ISNULL(@OVERRIDE, 'N')  
        SET @LOCATION = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@LOCATION))  
        SET @SHOPID = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@SHOPID))  
        SET @PARKFACILITYNAME = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@PARKFACILITYNAME))  
        SET @PARKFACILITY = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@PARKFACILITY))  
        SET @PARKSLOT = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@PARKSLOT))  
        SET @ASSETNUM = [dbo].[TMT_RIPOUTQUOTES]([dbo].[TMT_TRIM](@ASSETNUM))  
        SET @ERRORID = 0  
  
  
        IF ( EXISTS ( SELECT    [UNITID]
                      FROM      [dbo].[UNITS] WITH ( NOLOCK )
                      WHERE     [UNITID] = @UNITID ) ) 
            BEGIN  
  

                IF ( [dbo].TMT_TRIM(ISNULL([dbo].[TMT_GLOBALS_GLBVALUE]('S',
                                                              @SHOPID,
                                                              'SETUNITPHYLO'),
                                           'N')) = 'Y' )
                    OR @OVERRIDE = 'Y' 
                    BEGIN  


                        IF NOT ( EXISTS ( SELECT    [SHOPID]
                                          FROM      [dbo].[SHOP] (NOLOCK)
                                          WHERE     [SHOPID] = @SHOPID ) )
                            AND ( ISNULL(@SHOPID, @BLANK) <> @BLANK ) 
                            BEGIN  
                                SET @ERRORID = 561  
                                RETURN  
                            END  
        
        
                        IF NOT ( EXISTS ( SELECT    [CODE]
                                          FROM      [TMTCODES]
                                          WHERE     [CODE] = @LOCATION
                                                    AND [CODEKEY] = 'PHYLOCATION' ) )
                            AND ( ISNULL(@LOCATION, @BLANK) <> @BLANK ) 
                            BEGIN  
                                SET @ERRORID = 562  
                                RETURN  
                            END  

                        UPDATE  [dbo].[UNITS]
                          SET   [PARKFACILITY]     = NULLIF(@PARKFACILITY,@BLANK), 
                                [PHYSHOPLOCATION]  = NULLIF(@SHOPID, @BLANK) ,
                                [PHYLOCATION]      = NULLIF(@LOCATION, @BLANK) ,                          
                                [PARKFACILITYNAME] = NULLIF(@PARKFACILITYNAME,@BLANK), 
                                [PARKSLOT]         = NULLIF(@PARKSLOT,@BLANK),
                                [ASSETNUM]         = NULLIF(@ASSETNUM,@BLANK), 
                                [MODIFIED]         = @MODIFIED,  
                                [MODIFIEDBY]       = @MODIFIEDBY                                                                          
                        WHERE   [UNITID] = @UNITID     
                    END

                ELSE 
                    BEGIN 
                        UPDATE  [dbo].[UNITS]
                          SET   [PARKFACILITY]     = NULLIF(@PARKFACILITY,@BLANK), 
                                [PARKFACILITYNAME] = NULLIF(@PARKFACILITYNAME,@BLANK), 
                                [PARKSLOT]         = NULLIF(@PARKSLOT,@BLANK),
                                [ASSETNUM]         = NULLIF(@ASSETNUM,@BLANK), 
                                [MODIFIED]        = @MODIFIED,  
                                [MODIFIEDBY]      = @MODIFIEDBY  
                        WHERE   [UNITID] = @UNITID  
  

                    END  
            END

        ELSE  
--UNIID DID NOT EXIST IN UNIT TABLE
            SET @ERRORID = 560  
    END
GO
