----------------------------------
--- TMT AMS from TMWSYSTEMS
---  CHANGED 6/17/2015  MB DS#1148:  Only update service 'IN-SERVICE' if all Repair Orders are Closed
---  CREATED 6/9/2015 MB DS#196, PTS#81915 : PMs: the last done date is being updated when a PM section is cancelled.
---  CHANGED 10/20/2014 RA PCR 9853 /PTS 83531
---  CHANGED 8/26/2014  MB TASK: 196 - PMs: the last done date is being updated when a PM section is cancelled
---  CHANGED 07/24/2014  BP PCR 9370 BILLTOID
---  CHANGED 9/30/2011  MB PCR: 7473
---  CHANGED 07/30/2010  MB PCR 7042
---  CHANGED 02/02/2009  JP
---  CHANGED 02/14/2008  MB
---  CHANGED 01/02/2008  MB
---  CHANGED 09/25/2007  MB
---  CHANGED 09/19/2007  MB
---  CHANGED 08/13/2007  MB
---  CHANGED 08/09/2007  MB
---  CHANGED 07/05/2007  MB
---  CHANGED 01/31/2007  MB
---  CHANGED 09/29/2006  MB
---  CHANGED 05/26/2006  MB
---  CHANGED 04/26/2004  MLB
----------------------------------
CREATE  PROCEDURE [dbo].[USP_ORDERS_INS]
    (
      @ORDERID [INTEGER] OUTPUT ,
      @ORDERTYPE [CHAR](12) ,
      @ORDERNUM [VARCHAR](12) OUTPUT ,
      @SHOPID [CHAR](12) ,
      @UNITID [INTEGER] ,
      @COMPANYUNIT [CHAR](1) = 'Y' ,
      @STATUS [CHAR](12) ,
      @OPENED [DATETIME] ,
      @CLOSED [DATETIME] ,
      @PRIORITY [SMALLINT] = 5 ,
      @VENDOR [CHAR](12) ,
      @VENDACCT [CHAR](12) ,
      @AMTPAID [NUMERIC](15, 6) = 0.00 ,
      @AMTUOM [CHAR](12) ,
      @REFORDERID [INTEGER] = 0 ,
      @REFINVOICE [CHAR](12) ,
      @CUSTID [INTEGER] ,
      @TAXOVERRIDE [CHAR](1) = 'F' ,
      @BATCHID [INTEGER] ,
      @OEMWARRANTY [CHAR](1) = 'N' ,
      @REFREPORDER [INTEGER] = NULL ,
      @COMPLTDATE [DATETIME] = NULL ,
      @COMPANYID [VARCHAR](12) = 'TMT' ,
      @MODIFIEDBY [VARCHAR](40) = NULL ,
      @BILLTOID [INTEGER] = NULL ,
      @NET [CHAR](1) = NULL ,
      @CUSTACCTID [INTEGER] = NULL
    )
AS 
    BEGIN
        SET NOCOUNT ON
        DECLARE @CLOSEDBY [VARCHAR](40)
        DECLARE @CLOSEDON [SMALLDATETIME]
        DECLARE @COMPLTBY [VARCHAR](40)
        DECLARE @REFORDERTYPE [VARCHAR](12)
        DECLARE @REFSTATUS [VARCHAR](12)
        DECLARE @COMPCODE [VARCHAR](12)
        DECLARE @COMPCDKEY [VARCHAR](12)
        DECLARE @ERRORID [INTEGER]
        DECLARE @INPHYLOCATION [VARCHAR](12)
        DECLARE @INVPHYLOCATION [VARCHAR](12)
        DECLARE @OUTPHYLOCATION [VARCHAR](12)
        DECLARE @BLANK [CHAR](1)
        DECLARE @YES [CHAR](1)
        DECLARE @NO [CHAR](1)
        DECLARE @PARKFACILITYNAME [VARCHAR](60)
        DECLARE @PARKFACILITY [VARCHAR](24)
        DECLARE @PARKSLOT [VARCHAR](12)
        DECLARE @ASSETNUM [VARCHAR](24)
        DECLARE @OVERRIDE [CHAR](1)
        DECLARE @MODIFIED [SMALLDATETIME]


        SET @INPHYLOCATION = 'IN-SHOP'
        SET @INVPHYLOCATION = 'AT-VENDOR'
        SET @OUTPHYLOCATION = NULL
        SET @YES = CHAR(89)
        SET @NO = CHAR(78)
        SET @BLANK = CHAR(32)
        SET @CLOSEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
        SET @MODIFIED = CAST(GETDATE() AS [SMALLDATETIME])
        SET @COMPLTBY = @CLOSEDBY
        SET @CLOSEDON = CAST(GETDATE() AS SMALLDATETIME)
--  SET @COMPLTDATE     = ISNULL(@COMPLTDATE,@MODIFIED)
        SET @COMPANYUNIT = ISNULL(@COMPANYUNIT, @YES)
        SET @PRIORITY = ISNULL(@PRIORITY, 5)
        SET @AMTPAID = ISNULL(@AMTPAID, 0.00)
        SET @TAXOVERRIDE = ISNULL(@TAXOVERRIDE, 'F')
        SET @OEMWARRANTY = ISNULL(@OEMWARRANTY, 'N')
        SET @COMPANYID = ISNULL(@COMPANYID, 'TMT')

        IF @BILLTOID IS NOT NULL 
            BEGIN
                IF NOT EXISTS ( SELECT  1
                                FROM    [dbo].[CUSTOMERS] WITH ( NOLOCK )
                                WHERE   [CUSTID] = @BILLTOID ) 
                    BEGIN
                        RAISERROR ('Invalid BILLTOID',16, 1, @ORDERNUM)
                        GOTO THEEXIT                                                   
                    END
            END
            
        IF @CUSTACCTID IS NOT NULL 
            BEGIN
                IF NOT EXISTS ( SELECT  1
                                FROM    [dbo].[CUSTOMERACCOUNTS] WITH ( NOLOCK )
                                WHERE   [CUSTACCTID] = @CUSTACCTID ) 
                    BEGIN
                        RAISERROR ('Invalid CUSTACCTID',16, 1, @ORDERNUM)
                        GOTO THEEXIT                                                   
                    END
            END
            
        IF ISNULL(@ORDERID, 0) = 0 
            BEGIN
                EXEC [dbo].[SP_NEXT_GEN_ORDERS_ORDERID] 1, @ORDERID OUTPUT
            END


        IF ( ISNULL(@ORDERNUM, @BLANK) = @BLANK ) 
            BEGIN
                EXEC [dbo].[SP_GET_SHOPORDNUM] @SHOPID, @ORDERTYPE,
                    @ORDERNUM OUTPUT
            END


        IF ISNULL(@VENDOR, @BLANK) = @BLANK 
            SET @VENDOR = NULL


        IF @STATUS = 'CLOSED' 
            BEGIN
                SELECT  @COMPLTDATE = [COMPLTDATE] ,
                        @COMPLTBY = ISNULL(COMPLTBY, SYSTEM_USER)
                FROM    [dbo].[ORDERS] (NOLOCK)
                WHERE   ORDERID = @ORDERID

                SET @COMPLTDATE = ISNULL(@COMPLTDATE,
                                         ISNULL(@COMPLTDATE,
                                                ISNULL(@CLOSED,
                                                       CAST(GETDATE() AS SMALLDATETIME))))


                IF UPPER(@ORDERTYPE) = 'INVOICE'
                    AND ISNULL(@REFORDERID, 0) > 0 
                    BEGIN


                        IF UPPER(RTRIM([dbo].[TMT_GLOBALS_GLBVALUE]('C', 'TMT',
                                                              'INVCLOSESRO'))) = @YES 
                            BEGIN
                                SELECT  @REFORDERTYPE = [ORDERTYPE] ,
                                        @REFSTATUS = [STATUS]
                                FROM    [dbo].[ORDERS] (NOLOCK)
                                WHERE   ORDERID = @REFORDERID


                                IF UPPER(@REFORDERTYPE) = 'REPAIR'
                                    AND UPPER(@REFSTATUS) <> 'CLOSED' 
                                    BEGIN
                                        IF UPPER(@REFSTATUS) = 'CANCELED' 
                                            BEGIN
                                                IF ( SELECT COUNT(1)
                                                     FROM   [dbo].[ITEMREQ]
                                                            WITH ( NOLOCK )
                                                     WHERE  [ORDERID] = @REFORDERID
                                                            AND UPPER([REQSTATUS]) <> 'FILLED'
                                                   ) = 0 
                                                    BEGIN
                                                        IF ( SELECT
                                                              COUNT(1)
                                                             FROM
                                                              [dbo].ORDERLN
                                                              WITH ( NOLOCK )
                                                             WHERE
                                                              ORDERID = @REFORDERID
                                                           ) > 0 
                                                            BEGIN
                                                              EXEC [dbo].[USP_ORDERS_CANCELED] 
                                                              @ERRORID OUTPUT,
                                                              @REFORDERID,
                                                              @REFORDERTYPE,
                                                              @MODIFIED,
                                                              @MODIFIEDBY,
                                                              @NET
                                                            END
                                                        --ELSE 
                                                        --    BEGIN
                                                        --      RAISERROR('Cannot Close invoice # %s, The referring Repair Order does not have any lines.',16, 1, @ORDERNUM)
                                                        --      GOTO THEEXIT
                                                        --    END -- The referring Repair Order does not have any lines
                                                    END
                                                 END                                       
                                    
                                        IF UPPER(@REFSTATUS) = 'COMPLETE' 
                                            BEGIN
                                                IF ( SELECT COUNT(1)
                                                     FROM   [dbo].[ITEMREQ]
                                                            WITH ( NOLOCK )
                                                     WHERE  [ORDERID] = @REFORDERID
                                                            AND UPPER([REQSTATUS]) <> 'FILLED'
                                                   ) = 0 
                                                    BEGIN
                                                        IF ( SELECT
                                                              COUNT(1)
                                                             FROM
                                                              [dbo].ORDERLN
                                                              WITH ( NOLOCK )
                                                             WHERE
                                                              ORDERID = @REFORDERID
                                                           ) > 0 
                                                            BEGIN
                                                              EXEC [dbo].[USP_ORDERS_CLOSE] @REFORDERID,
                                                              @REFORDERTYPE,
                                                              @CLOSED,
                                                              @MODIFIED,
                                                              @MODIFIEDBY,
                                                              @NET
                                                            END
                                                        ELSE 
                                                            BEGIN
                                                              RAISERROR('Cannot Close invoice # %s, The referring Repair Order does not have any lines.',16, 1, @ORDERNUM)
                                                              GOTO THEEXIT
                                                            END -- The referring Repair Order does not have any lines
                                                    END
                                                ELSE 
                                                    BEGIN
                                                        RAISERROR('Cannot Close invoice # %s, The referring Repair Order has parts requested.',16, 1, @ORDERNUM)
                                                        GOTO THEEXIT
                                                    END -- The referring Repair Order has parts requested.
                                            END
                                        ELSE 
                                            IF UPPER(@REFORDERTYPE) <> 'REPAIR' 
                                                BEGIN
                                                    RAISERROR('Cannot Close invoice # %s, The referring Repair Order is not in Complete status.',16, 1, @ORDERNUM)
                                                    GOTO THEEXIT
                                                END -- The referring Repair Order is not in Complete status

                                    END  -- is repair and is not closed


                            END -- INVCLOSESRO is turned on
                    END -- ordertype is 'INVOICE'

            END -- status is closed

          IF UPPER(@ORDERTYPE) = 'REPAIR'
              AND UPPER(@STATUS)  = 'CANCELED' 
            BEGIN
              EXEC [dbo].[USP_ORDERS_CANCELED] 
              @ERRORID OUTPUT,
              @REFORDERID,
              @REFORDERTYPE,
              @MODIFIED,
              @MODIFIEDBY,
              @NET
            END




        IF UPPER(@STATUS) IN ( 'COMPLETE', 'RECEIVED' ) 
            BEGIN
                SET @COMPLTDATE = ISNULL(@COMPLTDATE,
                                         ISNULL(@COMPLTDATE,
                                                ISNULL(@CLOSED,
                                                       CAST(GETDATE() AS SMALLDATETIME))))
                SET @COMPLTBY = SYSTEM_USER
                SET @CLOSEDON = NULL
                SET @CLOSEDBY = NULL
            END
        ELSE 
            IF UPPER(@STATUS) NOT IN ( 'COMPLETE', 'RECEIVED', 'CLOSED' ) 
                BEGIN
                    SET @CLOSEDBY = NULL
                    SET @COMPLTDATE = NULL
                    SET @CLOSEDON = NULL
                    SET @COMPLTBY = NULL
                END



        IF UPPER(@STATUS) <> @BLANK 
            BEGIN
                EXEC [dbo].[USP_ORDERS_STATUS_UPD] @ORDERID, NULL, @STATUS,
                    @ORDERTYPE, @YES--,
--  NULL,
--  @MODIFIED,
--  @CLOSEDBY
            END

        IF UPPER(@STATUS) IN ( 'OPEN', 'PENDING', 'CLOSED', 'COMPLETE',
                               'CANCELED' )
            AND UPPER(@ORDERTYPE) = 'REPAIR'
            AND ISNULL(@UNITID, -1) <> -1 
            BEGIN
                SET @ERRORID = 0
                IF UPPER(@STATUS) IN ( 'OPEN' ) 
                    BEGIN
                        IF EXISTS ( SELECT  [CODE]
                                    FROM    [TMTCODES] WITH ( NOLOCK )
                                    WHERE   [CODEKEY] = 'PHYLOCATION'
                                            AND [CODE] = @INVPHYLOCATION )
                            AND ISNULL(@VENDOR, @BLANK) <> @BLANK 
                            BEGIN
                                SET @INPHYLOCATION = @INVPHYLOCATION
                            END
                        ELSE 
                            IF EXISTS ( SELECT  [CODE]
                                        FROM    [TMTCODES] WITH ( NOLOCK )
                                        WHERE   [CODEKEY] = 'PHYLOCATION'
                                                AND [CODE] = @INPHYLOCATION )
                                AND ISNULL(@VENDOR, @BLANK) = @BLANK 
                                BEGIN
                                    SET @INPHYLOCATION = @INPHYLOCATION
                                END





                        IF ( SELECT COUNT(1)
                             FROM   ORDERS WITH ( NOLOCK )
                             WHERE  ORDERTYPE = 'REPAIR'
                                    AND STATUS = 'OPEN'
                                    AND UNITID = @UNITID
                           ) < 1 
                            BEGIN

                                SELECT  @PARKFACILITYNAME = [PARKFACILITYNAME] ,
                                        @PARKFACILITY = [PARKFACILITY] ,
                                        @PARKSLOT = [PARKSLOT] ,
                                        @ASSETNUM = [ASSETNUM] ,
                                        @OVERRIDE = 'N'
                                FROM    [dbo].[UNITS] WITH ( NOLOCK )
                                WHERE   [UNITID] = @UNITID


                                EXEC [DBO].[USP_UNIT_PHYLOCATION_UPD] @ERRORID OUTPUT,
                                    @UNITID, @INPHYLOCATION, @SHOPID,
                                    @PARKFACILITYNAME, @PARKFACILITY,
                                    @PARKSLOT, @ASSETNUM, @OVERRIDE,
                                    @MODIFIEDBY


                            END


                    END

                EXEC [dbo].[USP_TMWSUITE_CREATE] @ORDERID, NULL, NULL, @STATUS,
                    @UNITID, NULL, @COMPCODE, @COMPCDKEY, @CLOSED, NULL, NULL,
                    NULL
            END


        SET NOCOUNT OFF
        INSERT  INTO [dbo].[ORDERS] WITH ( ROWLOCK )
                ( ORDERID ,
                  ORDERTYPE ,
                  ORDERNUM ,
                  SHOPID ,
                  UNITID ,
                  COMPANYUNIT ,
                  STATUS ,
                  OPENED ,
                  CLOSED ,
                  PRIORITY ,
                  VENDOR ,
                  VENDACCT ,
                  AMTPAID ,
                  AMTUOM ,
                  REFORDERID ,
                  REFINVOICE ,
                  CUSTID ,
                  TAXOVERRIDE ,
                  BATCHID ,
                  OEMWARRANTY ,
                  REFREPORDER ,
                  CLOSEDBY ,
                  CLOSEDON ,
                  COMPLTDATE ,
                  [COMPLTBY] ,
                  [COMPANYID] ,
                  [MODIFIEDBY] ,
                  [MODIFIED] ,
                  CREATEDON ,
                  CREATEDBY ,
                  BILLTOID ,
                  CUSTACCTID
                )
        VALUES  ( @ORDERID ,
                  @ORDERTYPE ,
                  @ORDERNUM ,
                  @SHOPID ,
                  @UNITID ,
                  @COMPANYUNIT ,
                  @STATUS ,
                  @OPENED ,
                  @CLOSED ,
                  @PRIORITY ,
                  @VENDOR ,
                  @VENDACCT ,
                  @AMTPAID ,
                  @AMTUOM ,
                  @REFORDERID ,
                  @REFINVOICE ,
                  @CUSTID ,
                  @TAXOVERRIDE ,
                  @BATCHID ,
                  @OEMWARRANTY ,
                  @REFREPORDER ,
                  @CLOSEDBY ,
                  @CLOSEDON ,
                  @COMPLTDATE ,
                  @COMPLTBY ,
                  @COMPANYID ,
                  @MODIFIEDBY ,
                  @MODIFIED ,
                  @MODIFIED ,
                  @MODIFIEDBY ,
                  @BILLTOID ,
                  @CUSTACCTID
                )


        IF UPPER(@STATUS) IN ( 'PENDING', 'CLOSED', 'COMPLETE', 'CANCELED' )
            AND UPPER(@ORDERTYPE) = 'REPAIR' 
            BEGIN --  free Unit
            
            


                IF ( SELECT COUNT(1)
                     FROM   ORDERS WITH ( NOLOCK )
                     WHERE  ORDERTYPE = 'REPAIR'
                            AND STATUS = 'OPEN'
                            AND UNITID = @UNITID
                   ) = 0 
                    BEGIN
                        SELECT TOP 1
                                @OUTPHYLOCATION = ISNULL([GROUPCODE], 'AT-VENDOR')
                        FROM    [UGROUP] WITH ( NOLOCK )
                        WHERE   [GROUPKEY] = 'PHYLOCATION'
                                AND [UNITID] = @UNITID
                                AND [UNTIL] IS NOT NULL
                                AND [GROUPCODE] NOT LIKE ( @INPHYLOCATION )
                        ORDER BY UGROUPID DESC
                        SET @OUTPHYLOCATION = ISNULL(@OUTPHYLOCATION, 'IN-SERVICE')
                    
                    
                    
                        SELECT  @PARKFACILITYNAME = [PARKFACILITYNAME] ,
                                @PARKFACILITY = [PARKFACILITY] ,
                                @PARKSLOT = [PARKSLOT] ,
                                @ASSETNUM = [ASSETNUM] ,
                                @OVERRIDE = 'N'
                        FROM    [dbo].[UNITS] WITH ( NOLOCK )
                        WHERE   [UNITID] = @UNITID

                        EXEC [DBO].[USP_UNIT_PHYLOCATION_UPD] @ERRORID OUTPUT,
                            @UNITID, @OUTPHYLOCATION, NULL, -- @SHOPID
                            @PARKFACILITYNAME, @PARKFACILITY, @PARKSLOT,
                            @ASSETNUM, @OVERRIDE, @MODIFIEDBY

                       END  -- Only update service 'IN-SERVICE' if all Repair Orders are Closed

                        IF UPPER(@STATUS) IN ( 'CLOSED', 'COMPLETE' ) 
                            BEGIN
                                IF UPPER(@STATUS) = 'COMPLETE' 
                                    BEGIN
                                        SET @CLOSEDBY = ISNULL(@CLOSEDBY,
                                                              @COMPLTBY)
                                        SET @CLOSED = ISNULL(@CLOSED,
                                                             @COMPLTDATE)
                                    END

                                EXEC [dbo].[USP_ORDERS_INTEGRATION_CREATE] @ORDERID,
                                    NULL, @ORDERTYPE, @STATUS, @CLOSED,
                                    @CLOSEDBY, @MODIFIED, @MODIFIEDBY
                            END




            END



        THEEXIT:


    END
GO
