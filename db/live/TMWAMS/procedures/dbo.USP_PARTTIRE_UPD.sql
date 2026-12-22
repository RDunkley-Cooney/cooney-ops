----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.20 SQL SCRIPT
--- TMT1230_Script03.sql
---
--- CHANGED 3/8/2012  MB PCR: 7975
--- CHANGED 1/17/2012  MB PCR:
---  CREATED 8/5/2011 MB (PCR: 7473)
----------------------------------
CREATE PROCEDURE [dbo].[USP_PARTTIRE_UPD]
    (
      @ERRORID [INTEGER] OUTPUT ,
      @PARTTIREID [INTEGER] OUTPUT ,
      @PARTID [INTEGER] ,
      @TIRESIZE [VARCHAR](12) ,
      @TIRELOADRATING [CHAR](2) ,
      @TIREPLYRATING [INTEGER] ,
      @TIREWEIGHT [NUMERIC](15, 6) ,
      @TIREMAXSPEED [INTEGER] ,
      @TIREPRESSURE [INTEGER] ,
      @TIREPERCENTNITROGEN [INTEGER] ,
      @TIRETREADTYPE [CHAR](12) ,
      @TIRETHREADEPTH_32S [INTEGER] ,
      @TIREDOTNUMBER [VARCHAR](40) ,
      @TIRETYPE_TMTCODEID [INTEGER] = NULL,       
   --   @TIRERATETABLE [CHAR](12) ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS 
    BEGIN
        DECLARE @MODIFIED [DATETIME]
        DECLARE @YES [CHAR](1)
        DECLARE @NO [CHAR](1)
        DECLARE @BLANK [CHAR](1)

        SET @BLANK = CHAR(32)
        SET @NO = CHAR(78)
        SET @YES = CHAR(89)
        SET @ERRORID = 0
        SET @MODIFIED = GETDATE()
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
--SET @ITEMSERIALID   = ISNULL(@ITEMSERIALID,-1)

        IF ( SELECT COUNT([PARTID])
             FROM   [dbo].[PARTS] WITH ( NOLOCK )
             WHERE  [PARTID] = @PARTID
           ) = 0 
            BEGIN
                SELECT  @ERRORID = 627  --'Part Does not exist  '
                GOTO THEEXIT
            END

        IF ISNULL(@TIRETREADTYPE, @BLANK) <> @BLANK 
            BEGIN
                IF [dbo].[TMT_CDKEYTYP_ISVALID]('TIREREADTYPE', @TIRETREADTYPE) = 0 
                    BEGIN
                        SELECT  @ERRORID = 640  --'TIRETREADTYPE type not found in TMTCodes'
                        GOTO THEEXIT
                    END

            END

        --IF ISNULL(@TIRERATETABLE, @BLANK) <> @BLANK 
        --    BEGIN
        --        IF [dbo].[TMT_CDKEYTYP_ISVALID]('TIRERATE', @TIRERATETABLE) = 0 
        --            BEGIN
        --                SELECT  @ERRORID = 99999999  --'TIRERATETABLE type not found in TMTCodes'
        --                GOTO THEEXIT
        --            END

        --    END


--       @TIRETYPE_TMTCODEID [INTEGER] = NULL, 
        UPDATE  [dbo].[PARTTIRE]
        SET     [PARTID] = @PARTID ,
                [SIZE] = @TIRESIZE ,
                [LOADRATING] = @TIRELOADRATING ,
                [PLYRATING] = @TIREPLYRATING ,
                [WEIGHT] = @TIREWEIGHT ,
                [MAXSPEED] = @TIREMAXSPEED ,
                [PRESSURE] = @TIREPRESSURE ,
                [PERCENTNITROGEN] = @TIREPERCENTNITROGEN ,
                [TREADTYPE] = @TIRETREADTYPE ,
                [THREADEPTH_32S] = @TIRETHREADEPTH_32S ,
                [DOTNUMBER] = @TIREDOTNUMBER ,
            --    [RATETABLE] = @TIRERATETABLE ,
                [TIRETYPE_TMTCODEID] =  @TIRETYPE_TMTCODEID,
                [MODIFIEDBY] = @MODIFIEDBY ,
                [MODIFIED] = @MODIFIED
        WHERE   PARTTIREID = @PARTTIREID


        THEEXIT:
    END
GO
