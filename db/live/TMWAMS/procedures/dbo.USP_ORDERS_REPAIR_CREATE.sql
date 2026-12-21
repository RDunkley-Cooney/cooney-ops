----------------------------------
---  TMT AMS from TMWSYSTEMS
--- CHANGED 01/19/2016  MA Removed call to take unit out of service since functionality now exists in USP_REPORDER_INS.
--- CHANGED 12/11/2015  SKK PTS 97489 Add ZONAR configuration checks 
--- CHANGED 09/24/2015  MA Added call to take unit out of service
--- CHANGED 05/08/2015  RA  PTS 90352 Had to remove setting of PRICETBLID to 0
--- CHANGED 03/26/2015  NNP PTS 88260 Added column PRICETBLID
--- CHANGED 10/20/2014  RA PCR 9853 /PTS 83531
--- CHANGED 09/2/2014   MB TASK: 196 fixed type in "Could not find stored procedure dbo.USP_ORDER S_UPD"
--- CHANGED 08/26/2014  MB TASK: 196 - PMs: the last done date is being updated when a PM section is cancelled
--- CHANGED 04/23/2013  RA/MB PCR:8889
--- CHANGED 04/25/2011  JL/MB
--- CHANGED 12/08/2010  MB (PCR: 7292)
--- CHANGED 04/13/2010  MB (PCR: 6876)
--- CHANGED 06/22/2009  MB
--- CHANGED 04/20/2009  MB
--- CHANGED 02/11/2009  MB
--- CHANGED 02/07/2008  MB
--- CHANGED 08/14/2006  BD
--- CHANGED 01/03/2006  BD
--- CHANGED 09/21/2003  BD
--- CHANGED 09/10/2003  BD
----------------------------------
CREATE PROCEDURE [dbo].[USP_ORDERS_REPAIR_CREATE]
  (
   @ERRORID [INTEGER] OUTPUT
  ,@ORDERID [INTEGER] OUTPUT
  ,@ORDERNUM [VARCHAR](24) = NULL
  ,@SHOPID [VARCHAR](12)
  ,@UNITID [INTEGER]
  ,@COMPANYUNIT [CHAR](1) = 'Y'
  ,@STATUS [VARCHAR](12) = 'OPEN'
  ,@OPENED [DATETIME] = NULL
  ,@CLOSED [DATETIME] = NULL
  ,@PRIORITY [SMALLINT] = 5
  ,@VENDOR [VARCHAR](12) = NULL
  ,@VENDACCT [VARCHAR](12) = NULL
  ,@AMTPAID [NUMERIC](15, 6) = 0
  ,@AMTUOM [VARCHAR](12) = NULL
  ,@CUSTID [INTEGER] = NULL
  ,@TAXOVERRIDE [CHAR](1) = 'F'
  ,@BATCHID [INTEGER] = NULL
  ,@OEMWARRANTY [CHAR](1) = 'N'
  ,@ROTYPE [VARCHAR](12) = 'STANDARD'
  ,@REPCLASS [VARCHAR](12) = 'SCHEDULED'
  ,@REPSITE [VARCHAR](12) = 'FACILITY'
  ,@ESTIMATE [NUMERIC](15, 6) = 0
  ,@ACTUAL [NUMERIC](15, 6) = 0
  ,@ESTCOST [NUMERIC](15, 6) = 0
  ,@PROMISED [DATETIME] = NULL
  ,@REFINVOICE [INTEGER] = NULL
  ,@INVOICENO [VARCHAR](24) = NULL
  ,@PONUMBER [VARCHAR](24) = NULL
  ,@COSTCTCODE [CHAR](12) = NULL
  ,@COMPANYID [VARCHAR](12) = NULL
  ,@MODIFIEDBY [VARCHAR](40) = NULL
  ,@BILLTOID [INTEGER] = NULL
  ,@NET [CHAR](1) = NULL
  ,@CUSTACCTID [INTEGER] = NULL
  ,@PRICETBLID [INTEGER] = NULL
       
  )
AS
  BEGIN
    DECLARE @ORDERTYPE [VARCHAR](12);
    DECLARE @REFREPORDER [INTEGER];
    DECLARE @REFORDERID [INTEGER];
    DECLARE @OBJTYPE [INTEGER];
    DECLARE @OBJID [INTEGER];
    DECLARE @COSTUOM [VARCHAR](12);
    DECLARE @BADFIELD [VARCHAR](24);
    DECLARE @BADVALUE [VARCHAR](12);
    DECLARE @OLD_MODIFIED [DATETIME];
    DECLARE @COMPLTDATE [DATETIME];
    DECLARE @VENDORSHOPID [VARCHAR](12);
    DECLARE @BASICINTID INTEGER;
    DECLARE @INTID INTEGER;


    SET @ERRORID = 0;
    SET @OBJTYPE = 1200;
    SET @ORDERTYPE = 'REPAIR';
    SET @BADVALUE = NULL;
    SET @INVOICENO = NULL;
    SET @REFINVOICE = NULL;
    SET @REFREPORDER = NULL;
    SET @REFORDERID = NULL;
    SET @OLD_MODIFIED = NULL;
    SET @COMPLTDATE = NULL;


    SET  @BASICINTID = [dbo].[TMT_INTEGRATIONID]('ZONAR0');
    SET  @INTID = [dbo].[TMT_INTEGRATIONID]('ZONAR1');


    BEGIN TRANSACTION SP_ORDERS_REPAIR;


    SET @ORDERNUM = UPPER([dbo].[TMT_RIPOUTQUOTES](@ORDERNUM));
    SET @SHOPID = UPPER([dbo].[TMT_RIPOUTQUOTES](@SHOPID));
    SET @COMPANYUNIT = ISNULL(UPPER(@COMPANYUNIT), 'Y');
    SET @STATUS = UPPER([dbo].[TMT_RIPOUTQUOTES](@STATUS));
    SET @PRIORITY = ISNULL(@PRIORITY, 5);
    SET @VENDOR = UPPER([dbo].[TMT_RIPOUTQUOTES](@VENDOR));
    SET @VENDACCT = UPPER([dbo].[TMT_RIPOUTQUOTES](@VENDACCT));
    SET @AMTPAID = ISNULL(@AMTPAID, 0);
    SET @AMTUOM = UPPER([dbo].[TMT_RIPOUTQUOTES](@AMTUOM));
    SET @CUSTID = NULLIF(@CUSTID, -1);
    SET @TAXOVERRIDE = ISNULL(UPPER(@TAXOVERRIDE), 'F');
    SET @OEMWARRANTY = ISNULL(UPPER(@OEMWARRANTY), 'N');
    SET @ROTYPE = UPPER([dbo].[TMT_RIPOUTQUOTES](ISNULL(@ROTYPE, 'STANDARD')));
    SET @REPCLASS = UPPER([dbo].[TMT_RIPOUTQUOTES](ISNULL(@REPCLASS,
                                                          'SCHEDULED')));
    SET @REPSITE = UPPER([dbo].[TMT_RIPOUTQUOTES](ISNULL(@REPSITE, 'FACILITY')));
    SET @ESTIMATE = ISNULL(@ESTIMATE, 0);
    SET @ACTUAL = ISNULL(@ACTUAL, 0);
    SET @ESTCOST = ISNULL(@ESTCOST, 0);
    SET @REFINVOICE = NULLIF(@REFINVOICE, 0);
    SET @INVOICENO = UPPER([dbo].[TMT_RIPOUTQUOTES](@INVOICENO));
    SET @COMPANYID = ISNULL(@COMPANYID, 'TMT');


    IF @STATUS = 'CLOSED'
    BEGIN
      SET @PROMISED = NULL;
      IF @CLOSED IS NULL
        OR @CLOSED = ''
      BEGIN
        SET @CLOSED = (CONVERT([SMALLDATETIME], GETDATE()));
      END;
    END;


    SELECT  @COSTCTCODE = ISNULL(@COSTCTCODE, [COSTCTCODE])
    FROM    [dbo].[UNITS] WITH (NOLOCK)
    WHERE   [UNITID] = @UNITID;

-- PCR 3633 If the unit has linked customer information and no
-- customer was provided then bring that over to the order.
    IF ISNULL(@CUSTID, 0) = 0
      SELECT  @CUSTID = [CUSTID]
      FROM    [dbo].[UNITS] WITH (NOLOCK)
      WHERE   [UNITID] = @UNITID;



    IF @COMPANYUNIT NOT IN ('Y', 'N')
    BEGIN
      SET @BADFIELD = 'COMPANYUNIT';
      SET @BADVALUE = @COMPANYUNIT;
      GOTO THEEXIT;
    END;


    IF @TAXOVERRIDE NOT IN ('T', 'F')
    BEGIN
      SET @BADFIELD = 'TAXOVERRIDE';
      SET @BADVALUE = @TAXOVERRIDE;
      GOTO THEEXIT;
    END;


    IF @OEMWARRANTY NOT IN ('N', 'E', 'I')
    BEGIN
      SET @BADFIELD = 'OEMWARRANTY';
      SET @BADVALUE = @OEMWARRANTY;
      GOTO THEEXIT;
    END;


    IF (ISNULL(@ORDERID, 0) <> 0)
    BEGIN
      IF EXISTS ( SELECT  [ORDERID]
                  FROM    [dbo].[ORDERS] WITH (NOLOCK)
                  WHERE   [ORDERID] = @ORDERID
                          AND [ORDERTYPE] = 'REPAIR' )
      BEGIN
		-- check to see if ZONAR is properly configured
        IF ([dbo].[TMT_INTEGRATION_INTVALUE](@BASICINTID, 'C', 'TMT',
                                             'CUSTOMERCODE') <> ''
            AND ([dbo].[TMT_INTEGRATION_INTVALUE](@BASICINTID, 'C', 'TMT',
                                                  'USERNAME') <> '')
            AND ([dbo].[TMT_INTEGRATION_INTVALUE](@BASICINTID, 'C', 'TMT',
                                                  'PASSWORD') <> ''))
        BEGIN
		  -- If the order is being closed then check for required meters.
          IF @STATUS = 'CLOSED'
          BEGIN
            IF NOT EXISTS ( SELECT  UM.[UMETERID]
                            FROM    [dbo].[UNITMTR] UM WITH (NOLOCK)
                                   ,[dbo].[METERDEF] M WITH (NOLOCK)
                            WHERE   UM.[UNITID] = @UNITID
                                    AND UM.[METERDEFID] = M.[METERDEFID]
                                    AND UM.[REQRO] = 'Y' )
            BEGIN
              SET @BADFIELD = 'METER';
              GOTO THEEXIT;
            END;
          END;
        END;

        SELECT  @OBJID = [OBJID]
        FROM    [dbo].[REPORDER] WITH (NOLOCK)
        WHERE   [ORDERID] = @ORDERID;

        IF ISNULL(@ORDERNUM, '') = ''
          SELECT  @ORDERNUM = [ORDERNUM]
          FROM    [dbo].[ORDERS] WITH (NOLOCK)
          WHERE   [ORDERID] = @ORDERID
                  AND [ORDERTYPE] = 'REPAIR';
      END;

    END;

    IF NOT EXISTS ( SELECT  [SHOPID]
                    FROM    [dbo].[SHOP] WITH (NOLOCK)
                    WHERE   [SHOPID] = @SHOPID
                            AND [ACTIVECODE] = 'Y' )
    BEGIN
      SET @BADFIELD = 'SHOPID ';
      SET @BADVALUE = @SHOPID;
      SET @ERRORID = 517;
      GOTO THEEXIT;
    END;

    IF NOT EXISTS ( SELECT  [UNITID]
                    FROM    [dbo].[UNITS] WITH (NOLOCK)
                    WHERE   [UNITID] = @UNITID
                            AND [ACTIVECODE] = 'Y' )
    BEGIN
      SET @BADFIELD = 'UNITID';
      SET @BADVALUE = @UNITID;
      SET @ERRORID = 512;
      GOTO THEEXIT;
    END;

    IF NOT EXISTS ( SELECT  [ORDSTATUS]
                    FROM    [dbo].[ORDERCODES] WITH (NOLOCK)
                    WHERE   [ORDERTYPE] = 'REPAIR'
                            AND [CODEKEY] = 'ORDSTATUS'
                            AND [ORDSTATUS] = @STATUS )
    BEGIN
      SET @BADFIELD = 'STATUS';
      SET @BADVALUE = @STATUS;
      GOTO THEEXIT;
    END;

    IF ISNULL(@REFINVOICE, '') <> ''
    BEGIN
      IF NOT EXISTS ( SELECT  [ORDERID]
                      FROM    [dbo].[ORDERS] WITH (NOLOCK)
                      WHERE   [ORDERID] = CAST(@REFINVOICE AS VARCHAR)
                              AND [ORDERTYPE] = 'INVOICE' )
      BEGIN
        SET @BADFIELD = 'REFINVOICE';
        SET @BADVALUE = @REFINVOICE;
        GOTO THEEXIT;
      END;
    END;

    IF @BATCHID IS NOT NULL
    BEGIN
      IF EXISTS ( SELECT  [GLBVALUE]
                  FROM    [dbo].[GLOBALS]
                  WHERE   [GLBMAPTYPE] = 'C'
                          AND [GLBMAPPING] = 'TMT'
                          AND [GLBSECTION] = 'BATCH'
                          AND [GLBKEY] = 'ROBATCH'
                          AND [GLBVALUE] = 'Y' )
      BEGIN
        IF NOT EXISTS ( SELECT  [BATCHID]
                        FROM    [dbo].[ORDERBTH] WITH (NOLOCK)
                        WHERE   [BATCHID] = @BATCHID
                                AND [SHOPID] = @SHOPID
                                AND ([BATCHDATE] IS NULL
                                     OR [BATCHDATE] = '') )
        BEGIN
          SET @BADFIELD = 'BATCHID';
          SET @BADVALUE = CAST(@BATCHID AS VARCHAR);
          SET @ERRORID = 590;
          GOTO THEEXIT;
        END;
      END;
      ELSE
      BEGIN
        SET @BATCHID = NULL;
      END;
    END;


    IF ISNULL(@AMTUOM, '') = ''
    BEGIN
      SELECT  @AMTUOM = [CURRENCUOM]
      FROM    [dbo].[SHOP] WITH (NOLOCK)
      WHERE   [SHOPID] = @SHOPID;
    END;



    IF ISNULL(@OPENED, '') = ''
    BEGIN
      SET @OPENED = (CONVERT([SMALLDATETIME], GETDATE()));
    END;




    SET @COSTUOM = @AMTUOM;



    IF ISNULL(@ORDERID, 0) = 0  -- NEW ORDER
    BEGIN
-- GET ORDERNUM
      IF ISNULL(@ORDERNUM, '') = ''
      BEGIN
        SET @VENDORSHOPID = dbo.[TMT_VENDORS_SHOP](@VENDOR); 
                        
        IF (ISNULL(@VENDORSHOPID, '') <> '')
          AND (ISNULL([dbo].[TMT_GLOBALS_SEC_GLBVALUE]('C', 'TMT', 'VIS',
                                                       'VISINVRONUM'), 'N') = 'Y')
        BEGIN
          EXEC [dbo].[USP_GET_SHOPORDNUM] @ERRORID OUTPUT, @ORDERNUM OUTPUT,
            @VENDORSHOPID, @ORDERTYPE;
        END;
        ELSE
        BEGIN
          EXEC [dbo].[USP_GET_SHOPORDNUM] @ERRORID OUTPUT, @ORDERNUM OUTPUT,
            @SHOPID, @ORDERTYPE;                                      
        END;

      END;

      EXEC [dbo].[SP_NEXT_GEN_ORDERS_ORDERID] 1, @ORDERID OUTPUT;

      EXEC [dbo].[SP_NEXT_GEN_OBJID] 1, @OBJID OUTPUT;


      EXEC [dbo].[USP_ORDERS_INS] @ORDERID OUTPUT, @ORDERTYPE,
        @ORDERNUM OUTPUT, @SHOPID, @UNITID, @COMPANYUNIT, @STATUS, @OPENED,
        @CLOSED, @PRIORITY, @VENDOR, @VENDACCT, @AMTPAID, @AMTUOM, @REFORDERID,
        @REFINVOICE, @CUSTID, @TAXOVERRIDE, @BATCHID, @OEMWARRANTY,
        @REFREPORDER, @COMPLTDATE, @COMPANYID, @MODIFIEDBY, @BILLTOID, @NET,
        @CUSTACCTID;

      EXEC [dbo].[USP_REPORDER_INS] @ERRORID OUTPUT, @ORDERID, @ORDERNUM,
        @ROTYPE, @REPCLASS, @REPSITE, @ESTIMATE, @ACTUAL, @ESTCOST, @COSTUOM,
        @PROMISED, @OBJTYPE, @OBJID, @PONUMBER, @CUSTID, @COSTCTCODE,
        @MODIFIEDBY, @PRICETBLID;


    END;
    ELSE -- UPDATE ORDER
    BEGIN
      SELECT  @REFORDERID = [REFORDERID]
      FROM    [dbo].[ORDERS] WITH (NOLOCK)
      WHERE   [ORDERID] = @ORDERID
              AND [ORDERTYPE] = @ORDERTYPE;

      EXEC [dbo].[USP_ORDERS_UPD] @ORDERID, @ORDERTYPE, @ORDERNUM, @SHOPID,
        @UNITID, @COMPANYUNIT, @STATUS, @OPENED, @CLOSED, @PRIORITY, @VENDOR,
        @VENDACCT, @AMTPAID, @AMTUOM, @REFORDERID, @REFINVOICE, @CUSTID,
        @TAXOVERRIDE, @BATCHID, @OEMWARRANTY, @REFREPORDER, @OLD_MODIFIED,
        @COMPLTDATE, @COMPANYID, @MODIFIEDBY, @BILLTOID, @NET, @CUSTACCTID;

      EXEC [dbo].[USP_REPORDER_UPD] @ERRORID OUTPUT, @ORDERID, @ORDERNUM,
        @ROTYPE, @REPCLASS, @REPSITE, @ESTIMATE, @ACTUAL, @ESTCOST, @COSTUOM,
        @PROMISED, @OBJTYPE, @OBJID, @PONUMBER, @CUSTID, @COSTCTCODE,
        @MODIFIEDBY, @OLD_MODIFIED, @PRICETBLID;
    END;
            
   --         DECLARE @OUTOFSERVICEID INTEGER	
			--DECLARE @REASONID INTEGER
            
   --         --If it's a standard repair and option is enabled, log out of service 
			--IF ((@ROTYPE = 'STANDARD') AND ([dbo].TMT_GLOBALS_GLBVALUE('C', 'MISC', 'ROOPENOOS') = 'Y'))
			--BEGIN
			--	SELECT TOP 1 @REASONID = TMTCODEID FROM [dbo].TMTCODES WHERE CODEKEY='OUTOFSERVICE' AND CODE='REPAIRORDER'
			--	EXECUTE [dbo].[USP_OUTOFSERVICE_CREATE] @ERRORID OUTPUT, @OUTOFSERVICEID OUTPUT, @UNITID, 'Y',
			--		@OPENED, @MODIFIEDBY, 'REPAIRORDER', 'REPORDER', @ORDERID, @REASONID, 'N'
			--END  
			
			----If it's a vendor repair and option is enabled, log out of service 
			--IF ((@ROTYPE = 'VENDOR RO') AND ([dbo].TMT_GLOBALS_GLBVALUE('C', 'MISC', 'VROOPENOOS') = 'Y'))
			--BEGIN
			--	SELECT TOP 1 @REASONID = TMTCODEID FROM [dbo].TMTCODES WHERE CODEKEY='OUTOFSERVICE' AND CODE='VENDORREPAIR'
			--	EXECUTE [dbo].[USP_OUTOFSERVICE_CREATE] @ERRORID OUTPUT, @OUTOFSERVICEID OUTPUT, @UNITID, 'Y',
			--		@OPENED, @MODIFIEDBY, 'VENDORREPAIR', 'REPORDER', @ORDERID, @REASONID, 'N'
			--END  

    GOTO THEEXIT;
----------------------------------------------------------------------------------------------
    THEEXIT:
    BEGIN
      IF ((@BADFIELD IS NOT NULL)
          OR (@@ERROR <> 0))
      BEGIN
        RAISERROR(56002,16,1, @BADFIELD);
                  --  PRINT 'ROLLBACK'
        ROLLBACK TRANSACTION SP_ORDERS_REPAIR;
      END;
      ELSE
      BEGIN
                  --  PRINT 'COMMIT'
        COMMIT TRANSACTION SP_ORDERS_REPAIR;
      END;
    END;
  END;
GO
