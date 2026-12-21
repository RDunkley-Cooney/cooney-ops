CREATE PROCEDURE [dbo].[TMWAMSEXT_REPAIRORDER_INVOICE_HEADER_CREATE]
  (
   @ERRORID [INTEGER] OUTPUT
  ,@ERRORMESSAGE [NVARCHAR](500) OUTPUT
  ,@ORDERID [INTEGER] OUTPUT
  ,@UNITID [INTEGER] OUTPUT
  ,@CUSTID [INTEGER] OUTPUT
  ,@ORDERNUM [VARCHAR](24) OUTPUT
  ,  -- if ORDERNUMBER not give will use SHOP+ @INVOICENO
   @INVOICENO [VARCHAR](12) = NULL
  ,@PONUMBER [VARCHAR](24) = NULL
  ,@EXTPONUMBER [VARCHAR](12) = NULL
  ,@INTEGRATIONNAME [VARCHAR](24) = 'LOVES'
  ,@SHOPNAME [VARCHAR](12)
  ,@UNITNUMBER [VARCHAR](24) = NULL
  ,@UNITSERIALNUMBER [VARCHAR](24) = NULL
  ,  -- Look in UNITS 
   @UNITLICNUMBER [VARCHAR](24) = NULL
  ,  -- look at UNITS and UNITLIC
   @UNITMETERREADING [NUMERIC](15, 6) = NULL
  ,@UNITMETERTYPE [VARCHAR](12) = 'ODOMETER'
  ,@UNITMETERUOM [VARCHAR](12) = 'MILES'
  ,@CUSTOMERNAME [VARCHAR](12) = NULL
  ,@CUSTOMERPHONE [VARCHAR](20) = NULL
  , -- [MAINPHONE]
   @CUSTOMERNATIONALACCOUNT [VARCHAR](24) = NULL
  ,@CUSTOMERTCEACCOUNT [VARCHAR](24) = NULL
  ,@ORDERSTATUS [VARCHAR](12) = 'OPEN'
  ,@ORDEROPENED [DATETIME] = NULL -- defaults to Now
  ,@ORDERCLOSED [DATETIME] = NULL
  ,@REPCLASS [VARCHAR](12) = 'SCHEDULED'
  ,@REPSITE [VARCHAR](12) = 'FACILITY'
  ,@REPREASON [VARCHAR](12) = 'DRIVERREPORT'
  ,@COMPLAINT [VARCHAR](12) = 'BROKEN'
  ,@COMPCODE [VARCHAR](12) = '999'
  ,@COMPCDKEY [VARCHAR](12) = '0031'
  ,@ESTIMATE [NUMERIC](15, 6) = NULL
  ,@COSTCENTERCODE [VARCHAR](12) = NULL  -- Use Unit Or Shop Cost center
  ,@COMMENT [VARCHAR](4800) = NULL -- Section Comments
  ,@MODIFIEDBY [VARCHAR](36) = NULL -- default to System user
  ,@LCID [INTEGER] = NULL  -- default to 1033
  )
AS
  BEGIN
    DECLARE @YES [CHAR](1)
    DECLARE @NO [CHAR](1)
    DECLARE @BLANK [CHAR](1)
    DECLARE @COMPANYID [VARCHAR](12)
    DECLARE @STRCONST [CHAR](4)
    DECLARE @VENDOR VARCHAR(12)
    DECLARE @VENDACCT VARCHAR(12)
    DECLARE @AMTPAID NUMERIC(15, 6)
    DECLARE @AMTUOM VARCHAR(12)
    DECLARE @TAXOVERRIDE CHAR(1)
    DECLARE @BATCHID INT
    DECLARE @OEMWARRANTY CHAR(1)
    DECLARE @ACTUAL NUMERIC(15, 6)
    DECLARE @ESTCOST NUMERIC(15, 6)
    DECLARE @OUTORDERID INT
    DECLARE @PROMISED DATETIME
    DECLARE @REFINVOICE INT
    DECLARE @COMPANYUNIT CHAR(1)
    DECLARE @PRIORITY SMALLINT
	
    DECLARE @NET CHAR(1)
    DECLARE @CUSTACCTID INTEGER
    DECLARE @PRICETBLID INTEGER
    DECLARE @BILLTOID INTEGER
    DECLARE @ROTYPE [VARCHAR](12) 
    DECLARE @USERSID [INTEGER];
    DECLARE @INTERADTID [INTEGER];
    DECLARE @MESSAGE [VARCHAR](MAX);


	-- Section
    DECLARE @SECTION INT
    DECLARE @BILLABLE CHAR(1)
    DECLARE @SECSTATUS CHAR(12)
    DECLARE @OPENED DATETIME
    DECLARE @COMPLTDATE DATETIME
    DECLARE @DELREASON CHAR(12)
    DECLARE @WARSTATUS CHAR(12)
    DECLARE @VENDORID CHAR(12)
    DECLARE @WARRTYPE CHAR(12)
    DECLARE @EXTWARRANTY CHAR(1)
    DECLARE @CAMPORDERID INT
    DECLARE @CAMPSECTION INT
    DECLARE @REFORDERID INT
    DECLARE @REFSECTION INT
    DECLARE @USERCODEID INT
    DECLARE @USERCODEVALUE VARCHAR(12)
    DECLARE @DEBUG BIT

	-- METERMAID
    DECLARE @ERRORID2 INT
    DECLARE @ORDERTYPE VARCHAR(12)
    DECLARE @VALIDATEONLY CHAR(1)
    DECLARE @CALLID INT
    DECLARE @INSPRPTID INT
    DECLARE @GATE_ACTIVITYID INT
    DECLARE @INTEGRATIONID INT
    SET @DEBUG = 1
    SET @ERRORID = 0
    SET @NO = CHAR(78)
    SET @YES = CHAR(89)
    SET @BLANK = CHAR(32)
    SET @COMPANYUNIT = @NO
    SET @PRIORITY = 5
    SET @TAXOVERRIDE = 'T'
    SET @NET = @NO
    SET @BILLABLE = @YES
    SET @VALIDATEONLY = CHAR(70)
    SET @ROTYPE = 'STANDARD'
    SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
    SET @INTEGRATIONNAME = ISNULL(@INTEGRATIONNAME, 'LOVES')
    SET @ORDERSTATUS = ISNULL(@ORDERSTATUS, 'OPEN')
    SET @UNITMETERTYPE = ISNULL(@UNITMETERTYPE, 'ODOMETER')
    SET @UNITMETERUOM = ISNULL(@UNITMETERUOM, 'MILES')
    SET @REPCLASS = ISNULL(@REPCLASS, 'SCHEDULED')
    SET @REPSITE = ISNULL(@REPSITE, 'FACILITY')
    SET @REPREASON = ISNULL(@REPREASON, 'DRIVERREPORT')
    SET @COMPLAINT = ISNULL(@COMPLAINT, 'BROKEN')
    SET @COMPCODE = ISNULL(@COMPCODE, '999')
    SET @COMPCDKEY = ISNULL(@COMPCDKEY, '0031')
    SET @LCID = ISNULL(@LCID, 1033)
    SELECT @USERSID = [dbo].[TMT_USERSID]('SYSDBA');

    SET @ORDEROPENED = ISNULL(@ORDEROPENED, GETDATE())
    SET @COMPANYID = 'TMT'

    SELECT @INTEGRATIONID = INTEGRATIONID
      FROM [dbo].[INTEGRATION]
      WHERE [INTNAME] = @INTEGRATIONNAME


    IF ( SELECT COUNT(1)
          FROM [dbo].[INTEGRATION]
          WHERE [INTNAME] = @INTEGRATIONNAME
       ) > 0
      BEGIN
        IF @DEBUG = 1
          BEGIN
            SELECT 'HAVE Integration ID'
          END
	    
        -- need unit look up
        IF ISNULL(@INVOICENO, @BLANK) <> @BLANK
          OR ISNULL(@ORDERNUM, @BLANK) <> @BLANK
          BEGIN
            SELECT @STRCONST = [STRCONST]
              FROM [dbo].[SHOPORDNUM]
              WHERE [ORDERTYPE] = 'REPAIR'
                AND [SHOPID] = @SHOPNAME
          END

        IF @DEBUG = 1
          BEGIN
            SELECT 'STRCONST =' + @STRCONST
          END

        IF ISNULL(@ORDERNUM, @BLANK) <> @BLANK
          AND ISNULL(@STRCONST, @BLANK) <> @BLANK
          BEGIN
            SET @ORDERNUM = @STRCONST + @ORDERNUM
          END
        ELSE
          IF ISNULL(@INVOICENO, @BLANK) <> @BLANK
            AND ISNULL(@STRCONST, @BLANK) <> @BLANK
            BEGIN
              SET @ORDERNUM = @STRCONST + @INVOICENO
            END
          ELSE
            BEGIN
              SET @ORDERNUM = @INVOICENO
            END

        IF @DEBUG = 1
          BEGIN
            SELECT 'ORDERNUM =' + @ORDERNUM
          END


		  --  customer look up
        IF ISNULL(@CUSTOMERNAME, @BLANK) <> @BLANK
          BEGIN
            SELECT @CUSTID = CUSTID
              FROM [dbo].[CUSTOMERS]
              WHERE [CUSTOMERNAME] = @CUSTOMERNAME
                AND [ACTIVECODE] = 'Y'
          END

        IF ISNULL(@CUSTID, -1) = -1
          AND ISNULL(@CUSTOMERPHONE, @BLANK) <> @BLANK
          BEGIN
            SELECT @CUSTID = CUSTID
              FROM [dbo].[CUSTOMERS]
              WHERE [MAINPHONE] = @CUSTOMERPHONE
                AND [ACTIVECODE] = 'Y'
          END


        IF ISNULL(@CUSTID, -1) = -1
          AND ISNULL(@CUSTOMERNATIONALACCOUNT, @BLANK) <> @BLANK
          BEGIN
            SELECT @CUSTID = CUSTID
              FROM [dbo].[CUSTOMERACCOUNTS]
              WHERE [ACCOUNTNUMBER] = @CUSTOMERNATIONALACCOUNT
                AND [ACTIVECODE] = 'Y'
          END

        IF ISNULL(@CUSTID, -1) = -1
          AND ISNULL(@CUSTOMERTCEACCOUNT, @BLANK) <> @BLANK
          BEGIN
            SELECT @CUSTID = CUSTID
              FROM [dbo].[CUSTOMERACCOUNTS]
              WHERE [ACCOUNTNUMBER] = @CUSTOMERTCEACCOUNT
                AND [ACTIVECODE] = 'Y'
          END

        IF @DEBUG = 1
          BEGIN
            SELECT 'CUSTID =' + CAST(ISNULL(@CUSTID, -1) AS VARCHAR(24))
          END

        IF ISNULL(@UNITNUMBER, @BLANK) <> @BLANK AND ISNULL(@CUSTID, -1) > 0
          BEGIN
            SELECT @UNITID = UNITID
              FROM [dbo].[UNITS]
              WHERE [UNITNUMBER] = @UNITNUMBER
			    AND [CUSTID] = @CUSTID
                AND [ACTIVECODE] = @YES
          END
		  ELSE
          BEGIN
            SELECT @UNITID = UNITID
              FROM [dbo].[UNITS]
              WHERE [UNITNUMBER] = @UNITNUMBER
                AND [ACTIVECODE] = @YES
          END

        IF @DEBUG = 1
          BEGIN
            SELECT 'UNITID =' + CAST(ISNULL(@UNITID, -1) AS VARCHAR(24))
          END

        IF ISNULL(@UNITID, -1) = -1
          AND ISNULL(@UNITSERIALNUMBER, @BLANK) <> @BLANK
          BEGIN
            SELECT @UNITID = UNITID
              FROM [dbo].[UNITS]
              WHERE [SERIALNO] = @UNITSERIALNUMBER
                AND [ACTIVECODE] = @YES			       
          END

        IF @DEBUG = 1
          BEGIN
            SELECT 'UNITID =' + CAST(ISNULL(@UNITID, -1) AS VARCHAR(24))
          END

        IF ISNULL(@UNITID, -1) = -1
          AND ISNULL(@UNITLICNUMBER, @BLANK) <> @BLANK
          BEGIN



            SELECT @UNITID = UNITID
              FROM [dbo].[UNITS]
              WHERE [LICENSE] = @UNITLICNUMBER
                AND [ACTIVECODE] = @YES			       
          END

        IF @DEBUG = 1
          BEGIN
            SELECT 'UNITID =' + CAST(ISNULL(@UNITID, -1) AS VARCHAR(24))
          END


        IF ISNULL(@UNITID, -1) = -1
          AND ISNULL(@UNITLICNUMBER, @BLANK) <> @BLANK
          BEGIN
            SELECT @UNITID = UNITID
              FROM [dbo].[UNITLIC]
              WHERE [LICVALUE] = @UNITLICNUMBER			       
          END

        IF @DEBUG = 1
          BEGIN
            SELECT 'UNITID =' + CAST(ISNULL(@UNITID, -1) AS VARCHAR(24))
          END




        IF ( SELECT COUNT(1)
              FROM [dbo].[ORDERS]
              WHERE [ORDERNUM] = @ORDERNUM
                AND [SHOPID] = @SHOPNAME
                AND [ORDERTYPE] = 'REPAIR'
                AND [STATUS] = 'CLOSED'
           ) > 0
          BEGIN
            SELECT @ERRORID = 195  --'Invalid ORDERID '
            GOTO THENEXT

          END


        IF ISNULL(@UNITID, -1) > 0
          AND ISNULL(@CUSTID, -1) > 0
          BEGIN
            SELECT @ORDERID = O.ORDERID
              , @ORDERNUM = ISNULL(@ORDERNUM, O.ORDERNUM)
              , @COMPANYUNIT = ISNULL(@COMPANYUNIT, COMPANYUNIT)
              , @ORDEROPENED = ISNULL(@ORDEROPENED, O.[OPENED])
              , @ORDERCLOSED = ISNULL(@ORDERCLOSED, O.[CLOSED])
              , @PRIORITY = ISNULL(@PRIORITY, O.[PRIORITY])
              , @VENDOR = ISNULL(@VENDOR, O.[VENDOR])
              , @VENDACCT = ISNULL(@VENDACCT, O.[VENDACCT])
              , @AMTUOM = ISNULL(@AMTUOM, O.[AMTUOM])
              , @ROTYPE = ISNULL(@ROTYPE, R.[ROTYPE])
              , @REPCLASS = ISNULL(@REPCLASS, R.[REPCLASS])
              , @REPSITE = ISNULL(@REPSITE, R.[REPSITE])
              , @ESTIMATE = ISNULL(@ESTIMATE, R.[ESTIMATE])
              , @ACTUAL = ISNULL(@ACTUAL, R.[ACTUAL])
              , @PROMISED = ISNULL(@PROMISED, R.[PROMISED])
              , @REFINVOICE = ISNULL(@REFINVOICE, O.[REFINVOICE])
              , @INVOICENO = ISNULL(@INVOICENO, O.[REFINVOICE])
              , @PONUMBER = ISNULL(@PONUMBER, R.[PONUMBER])
              , @COSTCENTERCODE = ISNULL(@COSTCENTERCODE, R.[COSTCTCODE])
              , @BILLTOID = ISNULL(@BILLTOID, O.[BILLTOID])
              , @CUSTACCTID = ISNULL(@CUSTACCTID, O.[CUSTACCTID])
              , @PRICETBLID = ISNULL(@PRICETBLID, R.[PRICETBLID])
              , @TAXOVERRIDE = 'T'
              FROM [dbo].[ORDERS] O
                INNER JOIN [dbo].[REPORDER] R ON O.[ORDERID] = R.[ORDERID]
              WHERE [O].[SHOPID] = @SHOPNAME
                AND [O].[ORDERNUM] = @ORDERNUM

            SET @TAXOVERRIDE = ISNULL(@TAXOVERRIDE, 'T')

            IF @DEBUG = 1
              BEGIN
                SELECT @ORDERNUM
                  , @SHOPNAME
                  , @UNITID
                  , @COMPANYUNIT
                  , @ORDERSTATUS
                  , @ORDEROPENED
                  , @ORDERCLOSED
                  , @PRIORITY
                  , @VENDOR AS VENDOR
                  , @VENDACCT
                  , @AMTPAID
                  , @AMTUOM
                  , @CUSTID
                  , @TAXOVERRIDE AS TAXOVERRIDE
                  , @BATCHID
                  , @OEMWARRANTY
                  , @ROTYPE
                  , @REPCLASS
                  , @REPSITE
                  , @ESTIMATE
                  , @ACTUAL
                  , @ESTCOST
                  , @PROMISED
                  , @REFINVOICE
                  , @INVOICENO
                  , @PONUMBER
                  , @COSTCENTERCODE
                  , @COMPANYID
                  , @MODIFIEDBY
                  , @BILLTOID
                  , @NET
                  , @CUSTACCTID
                  , @PRICETBLID
              END

            EXECUTE [USP_ORDERS_REPAIR_CREATE] @ERRORID OUTPUT,
              @ORDERID OUTPUT, @ORDERNUM, @SHOPNAME, @UNITID, @COMPANYUNIT,
              @ORDERSTATUS, @ORDEROPENED, @ORDERCLOSED, @PRIORITY, @VENDOR,
              @VENDACCT, @AMTPAID, @AMTUOM, @CUSTID, @TAXOVERRIDE, @BATCHID,
              @OEMWARRANTY, @ROTYPE, @REPCLASS, @REPSITE, @ESTIMATE, @ACTUAL,
              @ESTCOST, @PROMISED, @REFINVOICE, @INVOICENO, @PONUMBER,
              @COSTCENTERCODE, @COMPANYID, @MODIFIEDBY, @BILLTOID, @NET,
              @CUSTACCTID, @PRICETBLID

            IF @ERRORID > 0
              BEGIN
                SET @INTERADTID = NULL;
                SELECT @MESSAGE = 'USP_ORDERS_REPAIR_CREATE ERROR:'
                    + 'ERRORID:' + CAST(@ERRORID AS VARCHAR(12))
                    + '  ERROR MESSAGE: '
                    + ISNULL([dbo].[TMT_STRING_TRANS_BY_LCID](@ERRORID, @LCID),
                             @BLANK);
                EXECUTE [dbo].[USP_INTEGRATION_AUDIT_CREATE] @INTERADTID OUTPUT,
                  @USERSID, 'ERROR', @MESSAGE, @INTEGRATIONID;
								
                SELECT @MESSAGE;	     
              END;



            IF @ERRORID = 0
              AND @ORDERID > 0
              BEGIN



                IF ( SELECT COUNT(1)
                      FROM [dbo].[CMPONENT] (NOLOCK)
                      WHERE [CODE] = @COMPCODE
                        AND [ACTIVECODE] = @YES
                   ) = 0
                  BEGIN
                    SET @ERRORID = 560; -- Invalid CMPONENT
                    SET @INTERADTID = NULL;
                                            --PRINT '560';
                    


                    SELECT @MESSAGE = 'USP_ORDERSEC_CREATE ERROR:'
                        + 'ERRORID:' + CAST(@ERRORID AS VARCHAR(12))
                        + '  ERROR MESSAGE: '
                        + ISNULL([dbo].[TMT_STRING_TRANS_BY_LCID](@ERRORID,
                                                              1033), @BLANK);
                    EXECUTE [dbo].[USP_INTEGRATION_AUDIT_CREATE] @INTERADTID OUTPUT,
                      @USERSID, 'ERROR', @MESSAGE, @INTEGRATIONID;			
                    SELECT @MESSAGE;	     
                    GOTO THENEXT;
                  END;


                IF ( SELECT COUNT(1)
                      FROM [dbo].[REASONCD] WITH ( NOLOCK )
                      WHERE [CODE] = @REPREASON
                        AND [ACTIVECODE] = @YES
                   ) = 0
                  BEGIN
                    SET @ERRORID = 559; -- Invalid REPREASON
                    SET @INTERADTID = NULL;
                    SELECT @MESSAGE = 'USP_ORDERSEC_CREATE ERROR:'
                        + 'ERRORID:' + CAST(@ERRORID AS VARCHAR(12))
                        + '  ERROR MESSAGE: '
                        + ISNULL([dbo].[TMT_STRING_TRANS_BY_LCID](@ERRORID,
                                                              1033), @BLANK);
                    EXECUTE [dbo].[USP_INTEGRATION_AUDIT_CREATE] @INTERADTID OUTPUT,
                      @USERSID, 'ERROR', @MESSAGE, @INTEGRATIONID;			
                    SELECT @MESSAGE;	     
                    GOTO THENEXT;
                  END;

                SELECT @SECTION = SECTION
                  FROM [dbo].[ORDERSEC] WITH ( NOLOCK )
                  WHERE [ORDERID] = @ORDERID
                    AND [COMPCODE] = @COMPCODE
                    AND [COMPCDKEY] = @COMPCDKEY;


                EXECUTE [dbo].[USP_ORDERSEC_CREATE] @ERRORID OUTPUT, @ORDERID,
                  @SECTION OUTPUT, @BILLABLE, @SECSTATUS, @ORDEROPENED,
                  @ORDERCLOSED, @REPREASON, @COMPCDKEY, @COMPCODE, @COMPLAINT,
                  @PRIORITY, @DELREASON, @WARSTATUS, @VENDORID, @COMMENT,
                  @WARRTYPE, @INVOICENO, @TAXOVERRIDE, @EXTWARRANTY,
                  @CAMPORDERID, @CAMPSECTION, @REFORDERID, @REFSECTION,
                  @USERCODEID, @USERCODEVALUE, @MODIFIEDBY
              END -- End Section Code


            IF @ERRORID > 0
              BEGIN
                SET @INTERADTID = NULL;
                SELECT @MESSAGE = 'USP_ORDERSEC_CREATE ERROR:' + 'ERRORID:'
                    + CAST(@ERRORID AS VARCHAR(12)) + '  ERROR MESSAGE: '
                    + ISNULL([dbo].[TMT_STRING_TRANS_BY_LCID](@ERRORID, @LCID),
                             @BLANK);
                EXECUTE [dbo].[USP_INTEGRATION_AUDIT_CREATE] @INTERADTID OUTPUT,
                  @USERSID, 'ERROR', @MESSAGE, @INTEGRATIONID;			
                SELECT @MESSAGE;	 
	     
              END;



            IF @ERRORID = 0
              AND @ORDERID > 0
              BEGIN
                SET @ORDERTYPE = 'REPAIR'
                EXECUTE [dbo].[USP_METERMAID_CREATE] @ERRORID2 OUTPUT, @UNITID,
                  @ORDERTYPE, @UNITMETERTYPE, @UNITMETERREADING, @ORDEROPENED,
                  @VALIDATEONLY, @ORDERID, @MODIFIEDBY, @CALLID, @INSPRPTID,
                  @GATE_ACTIVITYID, @INTEGRATIONID, @UNITMETERUOM

			  -- Do not really care if Meter reading does not post @ERRORID2

                IF @ERRORID2 > 0
                  BEGIN
                    SET @INTERADTID = NULL;
                    SELECT @MESSAGE = 'USP_METERMAID_CREATE ERROR:'
                        + 'ERRORID:' + CAST(@ERRORID2 AS VARCHAR(12))
                        + '  ERROR MESSAGE: '
                        + ISNULL([dbo].[TMT_STRING_TRANS_BY_LCID](@ERRORID2,
                                                              @LCID), @BLANK);
                    EXECUTE [dbo].[USP_INTEGRATION_AUDIT_CREATE] @INTERADTID OUTPUT,
                      @USERSID, 'ERROR', @MESSAGE, @INTEGRATIONID;			
                    SELECT @MESSAGE;	 	     
                  END;



              END  -- End Meter Code
          END
        ELSE
          BEGIN
            IF ISNULL(@UNITID, -1) = -1
              BEGIN
                SET @ERRORID = 560 -- INVALID UNITID 
              END
            ELSE
              IF ISNULL(@CUSTID, -1) = -1
                BEGIN
                  SET @ERRORID = 598 -- Invalid CUSTOMER
                END

	      
          END

      END
    ELSE
      BEGIN
        PRINT 'Integration does not exist'
        SET @ERRORID = 999989
      END



    THENEXT:

    IF @ERRORID > 0
      BEGIN
        SELECT @ERRORMESSAGE = [dbo].[TMT_STRING_TRANS_BY_LCID](@ERRORID,
                                                              @LCID)
      END
    ELSE
      BEGIN
        SELECT @ERRORMESSAGE = 'NO ERROR'
      END

  END
GO
