/*
DECLARE @CLONEFROMSHOPID varchar(12)
DECLARE @CLONETOTYPE varchar(12)
DECLARE @CLONETODEPT varchar(12)
DECLARE @CLONETOSHOPID varchar(12) -- new Param

-- TODO: Set parameter values here.
SET @CLONEFROMSHOPID = '03'
SET @CLONETOTYPE = 'STANDARD'
SET @CLONETODEPT = 'DISTRIBUTION'
SET @CLONETOSHOPID = '05'

EXECUTE [dbo].USP_ORDERS_TEMPLETE_SYNC
@CLONEFROMSHOPID
,@CLONETOTYPE
,@CLONETODEPT
,@CLONETOSHOPID



select * from 


*/

----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---   CHANGED 1/6/2016 MB PTS:97938 Need to rework USP_ORDERS_TEMPLETE_SYNC so that it has a new input param named 
---                                 @CLONETONEWSYSTEM if it is set to 0 then it works like the old system. 
---                                 IF it is set to 1 then we have a new table where it clones from the ORDERTEMPLATE. 
---  CHANGED 2/25/2015  MB (PROJECT: P019218)
---  CHANGED 10/31/2014 MB (PROJECT: P019218)
---  CHANGED 9/18/2014 MB (PROJECT: P018398)
---  CREATED 7/31/2014 MB (PROJECT: P018398)
----------------------------------
CREATE PROCEDURE [dbo].[USP_ORDERS_TEMPLETE_SYNC]
  (
   @CLONEFROMSHOPID VARCHAR(12)
  ,@CLONETOTYPE VARCHAR(12)
  ,@CLONETODEPT VARCHAR(12)
  ,@CLONETOSHOPID VARCHAR(12) = NULL
  ,@CLONETONEWSYSTEM BIT = NULL
		
  )
AS
  BEGIN

--DECLARE @CLONEFROMSHOPID VARCHAR(12),
--@CLONETOTYPE VARCHAR(12) ,
--@CLONETODEPT VARCHAR(12)


--SET @CLONETOTYPE = 'MAIN SHOP'
--SET @CLONETODEPT = 'MAINT'
--SET @CLONEFROMSHOPID = 'SHOP-13899-1'


--SET @CLONETOTYPE = 'SATELLITE'
--SET @CLONETODEPT = 'CORP OPS'
--SET @CLONEFROMSHOPID = 'ALB6'


    DECLARE @ORDERID [INTEGER]
    DECLARE @ORDERORDERID [INTEGER]
    DECLARE @ROTEMPLATENUM [VARCHAR](12)
    DECLARE @DESCRIP [VARCHAR](60)
    DECLARE @ROTEMPLATETYPE [VARCHAR](12)
    DECLARE @VENDORID [VARCHAR](12)
    DECLARE @STATUS [VARCHAR](12)
    DECLARE @ACTIVE [CHAR](1)
    DECLARE @REPCLASS [VARCHAR](12)
    DECLARE @REPSITE [VARCHAR](12)
    DECLARE @MODIFIED [DATETIME]
    DECLARE @MODIFIEDBY [VARCHAR](40)
    DECLARE @CUSTID [INTEGER]
    DECLARE @ORDERTYPE [VARCHAR](12)
    DECLARE @ORDERNUM [VARCHAR](12)
    DECLARE @SHOPID [VARCHAR](12)
    DECLARE @COMPANYUNIT [CHAR](1)
    DECLARE @ORDERSTATUS [VARCHAR](12)
    DECLARE @OPENED [DATETIME]
    DECLARE @CLOSED [DATETIME]
    DECLARE @PRIORITY [SMALLINT]
    DECLARE @VENDOR [VARCHAR](12)
    DECLARE @VENDACCT [VARCHAR](12)
    DECLARE @TOTALAMT [NUMERIC](15, 6)
    DECLARE @AMTPAID [NUMERIC](15, 6)
    DECLARE @AMTUOM [VARCHAR](12)
    DECLARE @REFORDERID [INTEGER]
    DECLARE @REFINVOICE [VARCHAR](12)
    DECLARE @TAXOVERRIDE [CHAR](1)
    DECLARE @BATCHID [INTEGER]
    DECLARE @CREATEDON [DATETIME]
    DECLARE @CREATEDBY [VARCHAR](40)
    DECLARE @OEMWARRANTY [CHAR](1)
    DECLARE @REFREPORDER [INTEGER]
    DECLARE @CLOSEDBY [VARCHAR](40)
    DECLARE @CLOSEDON [SMALLDATETIME]
    DECLARE @COMPLTDATE [SMALLDATETIME]
    DECLARE @UNITID [INTEGER]
    DECLARE @ORDERCUSTID [INTEGER]
    DECLARE @COMPANYID [VARCHAR](12)
    DECLARE @COMPLTBY [VARCHAR](40)	
    DECLARE @STRCONST [CHAR](4)
    DECLARE @ERRORID [INTEGER]
    DECLARE @NEXTORDNUM [CHAR](12)
    DECLARE @SECTION [INTEGER]
    DECLARE @SECTIONNUM [SMALLINT]
    DECLARE @BILLABLE [CHAR](1)
    DECLARE @SECSTATUS [VARCHAR](12) 
    DECLARE @SECOPENED [VARCHAR](12)
    DECLARE @SECCOMPLTDATE [DATETIME]
    DECLARE @REPREASON [VARCHAR](12)
    DECLARE @COMPCDKEY [VARCHAR](12)
    DECLARE @COMPCODE [VARCHAR](12)
    DECLARE @COMPLAINT [VARCHAR](12)
    DECLARE @SECPRIORITY [SMALLINT]
    DECLARE @DELREASON [VARCHAR](12)
    DECLARE @WARSTATUS [VARCHAR](12)
    DECLARE @SECMODIFIED [SMALLDATETIME]
    DECLARE @SECMODIFIEDBY [VARCHAR](40)
    DECLARE @SECVENDORID [INTEGER]
    DECLARE @SECCOMMENT [VARCHAR](MAX)
    DECLARE @WARRTYPE [VARCHAR](12)
    DECLARE @INVOICENO [VARCHAR](24)
    DECLARE @SECTAXOVERRIDE [CHAR](1)
    DECLARE @EXTWARRANTY [CHAR](1)
    DECLARE @CAMPORDERID [INTEGER]
    DECLARE @CAMPSECTION [INTEGER]
    DECLARE @SECREFORDERID [INTEGER]
    DECLARE @REFSECTION [INTEGER]
    DECLARE @USERCODEID [INTEGER]
    DECLARE @USERCODEVALUE [VARCHAR](12)   
    DECLARE @USERCODEVAL [CHAR](1)
    DECLARE @LINEID [INTEGER]
    DECLARE @LINENUM [SMALLINT]
    DECLARE @LINETYPE [VARCHAR](12)
    DECLARE @LINESTATUS [VARCHAR](12)
    DECLARE @PARTNUMBER [VARCHAR](24)
    DECLARE @LINECOMPCDKEY [VARCHAR](12)
    DECLARE @LINECOMPCODE [VARCHAR](12)
    DECLARE @LINEDESCRIP [VARCHAR](120)
    DECLARE @MECHANIC [VARCHAR](12)
    DECLARE @VENDORLINE [CHAR](1)
    DECLARE @HOURS [NUMERIC](15, 6)
    DECLARE @QTYREQD [NUMERIC](15, 6)
    DECLARE @QTYRCVD [NUMERIC](15, 6)
    DECLARE @QTYUOM [VARCHAR](12)
    DECLARE @CHGAMT [NUMERIC](15, 6)
    DECLARE @CHGUOM [VARCHAR](12)
    DECLARE @CHGCATEG [VARCHAR](12)
    DECLARE @ADDITTYPE [VARCHAR](12)
    DECLARE @TAXABLE [CHAR](1)
    DECLARE @TAXAMT [NUMERIC](15, 6)
    DECLARE @LINEREFORDERID [INTEGER]
    DECLARE @LINEREFSECTION [INTEGER]
    DECLARE @SUBLINEID [INTEGER]
    DECLARE @CHGDATE [DATETIME]
    DECLARE @USERPOSTED [CHAR](1)
    DECLARE @POSTEDYR [INTEGER]
    DECLARE @POSTEDPER [INTEGER]
    DECLARE @REFLINEID [INTEGER]
    DECLARE @ACCTTYPE [VARCHAR](12)
    DECLARE @PAYGRADETYPE [CHAR](1)
    DECLARE @VARIANCE [NUMERIC](15, 6)
    DECLARE @LINETOTAL [NUMERIC](15, 6)
    DECLARE @AFTERMARKET [CHAR](1)
    DECLARE @USERFLD1 [VARCHAR](12)
    DECLARE @USERFLD2 [VARCHAR](12)
    DECLARE @USERFLD3 [VARCHAR](12)
    DECLARE @USERFLD4 [VARCHAR](12)
    DECLARE @MFGCODE [VARCHAR](12)
    DECLARE @ITEMID [INTEGER]
    DECLARE @VENDORITEMID [INTEGER]
    DECLARE @LINEMODIFIEDBY [VARCHAR](40)
    DECLARE @STARTTIME [DATETIME]
    DECLARE @ENDTIME [DATETIME]
    DECLARE @EMPSTATUS [VARCHAR](12)
    DECLARE @EMPTIMEID [INTEGER]
    DECLARE @PARTSTOINV [CHAR](1)
    DECLARE @SECSECTION [INTEGER]
    DECLARE @LINELINEID [INTEGER]

    DECLARE @MINOUTERLOOPID [INTEGER]
    DECLARE @MAXOUTERLOOPID [INTEGER]
    DECLARE @MINSHOPTEMPID [INTEGER]
    DECLARE @MAXSHOPTEMPID [INTEGER]
    DECLARE @MINSECTIONLOOPID [INTEGER]
    DECLARE @MAXSECTIONLOOPID [INTEGER]


	DECLARE @ORDERTEMPLATETEMPLATEID [INTEGER]
    DECLARE @ORDERTEMPLATETEMPLATEGROUPID [INTEGER] 
    DECLARE @ORDERTEMPLATEORDERID [INTEGER] 
    DECLARE @ORDERTEMPLATEORDERTYPE [VARCHAR](12)
    DECLARE @ORDERTEMPLATEDESCRIPTION [VARCHAR](60)
	DECLARE @ORDERTEMPLATETEMPLATEGROUPNAME [varchar] (24) 
	DECLARE @ORDERTEMPLATESHOP_ID [INTEGER] 
	DECLARE @ORDERTEMPLATEDEALERID [INTEGER]




    DECLARE @BLANK [CHAR](1)
	DECLARE @YES [CHAR](1)
				
    SET @BLANK = CHAR(32)	
	SET @YES = CHAR(89)
    SET @CLONETONEWSYSTEM = ISNULL(@CLONETONEWSYSTEM, 0)



    DECLARE @SHOPS TABLE
      (
       [SHOPTEMPID] [INTEGER] IDENTITY(1, 1)
      ,[SHOPID] [VARCHAR](12) NULL
      )                       
    DECLARE @ROTEMPLATEMASTER TABLE
      (
       [ROTEMPLATEMASTERID] [INTEGER] IDENTITY(1, 1)
      ,[ORDERID] [INTEGER] NOT NULL
      ,[ROTEMPLATENUM] [CHAR](12) NOT NULL
      ,[DESCRIP] [VARCHAR](60) NULL
      ,[ROTEMPLATETYPE] [CHAR](12) NOT NULL
      ,[VENDORID] [CHAR](12) NULL
      ,[STATUS] [CHAR](12) NULL
      ,[ACTIVE] [CHAR](1) NULL
      ,[REPCLASS] [CHAR](12) NULL
      ,[REPSITE] [CHAR](12) NULL
      ,[MODIFIED] [DATETIME] NULL
      ,[MODIFIEDBY] [VARCHAR](40) NULL
      ,[CUSTID] [INTEGER] NULL
      ,[ORDERTYPE] [CHAR](12) NOT NULL
      ,[ORDERNUM] [CHAR](12) NULL
      ,[SHOPID] [CHAR](12) NULL
      ,[COMPANYUNIT] [CHAR](1) NULL
      ,[ORDERSTATUS] [CHAR](12) NOT NULL
      ,[OPENED] [DATETIME] NOT NULL
      ,[CLOSED] [DATETIME] NULL
      ,[PRIORITY] [SMALLINT] NULL
      ,[VENDOR] [CHAR](12) NULL
      ,[VENDACCT] [CHAR](12) NULL
      ,[TOTALAMT] [NUMERIC](15, 6) NULL
      ,[AMTPAID] [NUMERIC](15, 6) NULL
      ,[AMTUOM] [CHAR](12) NULL
      ,[REFORDERID] [INTEGER] NULL
      ,[REFINVOICE] [CHAR](12) NULL
      ,[TAXOVERRIDE] [CHAR](1) NULL
      ,[BATCHID] [INTEGER] NULL
      ,[CREATEDON] [DATETIME] NULL
      ,[CREATEDBY] [VARCHAR](40) NULL
      ,[OEMWARRANTY] [CHAR](1) NOT NULL
      ,[REFREPORDER] [INTEGER] NULL
      ,[CLOSEDBY] [VARCHAR](40) NULL
      ,[CLOSEDON] [SMALLDATETIME] NULL
      ,[COMPLTDATE] [SMALLDATETIME] NULL
      ,[UNITID] [INTEGER] NULL
      ,[ORDERCUSTID] [INTEGER] NULL
      ,[COMPANYID] [CHAR](12) NOT NULL
      ,[COMPLTBY] [VARCHAR](40) NULL
      ,PRIMARY KEY CLUSTERED ( [ROTEMPLATEMASTERID] ASC )
      )

    DECLARE @ORDERTEMPLATE TABLE
      (
       [TEMPLATEID] [INTEGER] NOT NULL
      ,[TEMPLATEGROUPID] [INTEGER] NOT NULL
      ,[ORDERID] [INTEGER] NOT NULL
      ,[ORDERTYPE] [VARCHAR](12)
      ,[DESCRIPTION] [VARCHAR](60)
	  ,[TEMPLATEGROUPNAME] [varchar] (24) 
	  ,[SHOP_ID] [INTEGER] NULL
	  ,[DEALERID] [INTEGER] NULL
      ,PRIMARY KEY CLUSTERED ([TEMPLATEID] ASC )
      )


--SET NOCOUNT ON
    IF ISNULL(@CLONETOSHOPID, @BLANK) = @BLANK
      BEGIN
        INSERT INTO @SHOPS
            ( [SHOPID]
            )
            SELECT [SHOPID]
              FROM [dbo].[SHOP] AS S
              WHERE [SHOPTYPE] = @CLONETOTYPE
                AND [DEPTCODE] = @CLONETODEPT
                AND [SHOPID] NOT LIKE ( @CLONEFROMSHOPID )
      END
    ELSE
      BEGIN
        INSERT INTO @SHOPS
            ( [SHOPID]
            )
            SELECT [SHOPID]
              FROM [dbo].[SHOP] AS S
              WHERE [SHOPTYPE] = @CLONETOTYPE
                AND [DEPTCODE] = @CLONETODEPT
                AND [SHOPID] NOT LIKE ( @CLONEFROMSHOPID )
                AND SHOPID = @CLONETOSHOPID
      END			 
			 									 



    IF ( SELECT COUNT(1)
          FROM @SHOPS
       ) > 0
      BEGIN


        INSERT INTO @ROTEMPLATEMASTER
            ( [ORDERID]
            ,[ROTEMPLATENUM]
            ,[DESCRIP]
            ,[ROTEMPLATETYPE]
            ,[VENDORID]
            ,[STATUS]
            ,[ACTIVE]
            ,[REPCLASS]
            ,[REPSITE]
            ,[MODIFIED]
            ,[MODIFIEDBY]
            ,[CUSTID]
            ,[ORDERTYPE]
            ,[ORDERNUM]
            ,[SHOPID]
            ,[COMPANYUNIT]
            ,[ORDERSTATUS]
            ,[OPENED]
            ,[CLOSED]
            ,[PRIORITY]
            ,[VENDOR]
            ,[VENDACCT]
            ,[TOTALAMT]
            ,[AMTPAID]
            ,[AMTUOM]
            ,[REFORDERID]
            ,[REFINVOICE]
            ,[TAXOVERRIDE]
            ,[BATCHID]
            ,[CREATEDON]
            ,[CREATEDBY]
            ,[OEMWARRANTY]
            ,[REFREPORDER]
            ,[CLOSEDBY]
            ,[CLOSEDON]
            ,[COMPLTDATE]
            ,[UNITID]
            ,[ORDERCUSTID]
            ,[COMPANYID]
            ,[COMPLTBY]
            )
            SELECT R.[ORDERID]
              , [ROTEMPLATENUM]
              , [DESCRIP]
              , [ROTEMPLATETYPE]
              , [VENDORID]
              , R.[STATUS]
              , [ACTIVE]
              , [REPCLASS]
              , [REPSITE]
              , R.[MODIFIED]
              , R.[MODIFIEDBY]
              , R.[CUSTID]
              , [ORDERTYPE]
              , [ORDERNUM]
              , O.[SHOPID]
              , [COMPANYUNIT]
              , O.[STATUS]
              , [OPENED]
              , [CLOSED]
              , [PRIORITY]
              , [VENDOR]
              , [VENDACCT]
              , [TOTALAMT]
              , [AMTPAID]
              , [AMTUOM]
              , [REFORDERID]
              , [REFINVOICE]
              , [TAXOVERRIDE]
              , [BATCHID]
              , [CREATEDON]
              , [CREATEDBY]
              , [OEMWARRANTY]
              , [REFREPORDER]
              , [CLOSEDBY]
              , [CLOSEDON]
              , [COMPLTDATE]
              , [UNITID]
              , O.[CUSTID]
              , O.[COMPANYID]
              , [COMPLTBY]
              FROM [dbo].[ROTEMPLATE] AS R
                INNER JOIN [dbo].[ORDERS] AS O ON [R].[ORDERID] = [O].[ORDERID]
                                                  AND O.[ORDERTYPE] = 'ROTEMPLATE'
                LEFT OUTER JOIN SHOP AS S ON [O].[SHOPID] = [S].[SHOPID]
                                             AND S.[SHOPTYPE] = @CLONETOTYPE
                                             AND S.[DEPTCODE] = @CLONETODEPT
                                             AND S.[SHOPID] = @CLONEFROMSHOPID 


        IF ISNULL(@CLONETONEWSYSTEM, 0) = 1
          BEGIN
            INSERT INTO @ORDERTEMPLATE
                ( [TEMPLATEID]
                ,[TEMPLATEGROUPID]
                ,[ORDERID]
                ,[ORDERTYPE]
                ,[DESCRIPTION]
                ,[TEMPLATEGROUPNAME]
                ,[SHOP_ID]
                ,[DEALERID]
		        )
                SELECT DISTINCT [OT].[TEMPLATEID]
                  , [OT].[TEMPLATEGROUPID]
                  , [OT].[ORDERID]
                  , [OT].[ORDERTYPE]
                  , [OT].[DESCRIPTION]
                  , [TG].[TEMPLATEGROUPNAME]
                  , [TG].[SHOP_ID]
                  , [TG].[DEALERID]
                  FROM [dbo].[ORDERTEMPLATE] OT
                    INNER JOIN [dbo].[TEMPLATEGROUP] TG ON [TG].[TEMPLATEGROUPID] = [OT].[TEMPLATEGROUPID]
                    INNER JOIN @ROTEMPLATEMASTER O ON OT.[ORDERID] = O.[ORDERID]
					INNER JOIN ORDERS OO ON OT.[ORDERID] = OO.[ORDERID]
                  WHERE OT.[ORDERTYPE] = 'ROTEMPLATE'
                    AND OT.[ACTIVE] = 'Y'
                    AND TG.[ACTIVECODE] = 'Y'
          END


				
		


			
			
        SET @USERCODEVAL = 'N'
---- delete code

        IF ISNULL(@CLONETOSHOPID, @BLANK) = @BLANK
          BEGIN
            DECLARE DELETE_CURSOR CURSOR FAST_FORWARD READ_ONLY
            FOR
              SELECT O.ORDERID
                FROM [dbo].[ROTEMPLATE] AS R
                  INNER JOIN [dbo].[ORDERS] AS O ON [R].[ORDERID] = [O].[ORDERID]
                                                    AND O.[ORDERTYPE] = 'ROTEMPLATE'
                  INNER JOIN SHOP AS S ON [O].[SHOPID] = [S].[SHOPID]
                                          AND S.[SHOPTYPE] = @CLONETOTYPE
                                          AND S.[DEPTCODE] = @CLONETODEPT
                                          AND S.[SHOPID] <> @CLONEFROMSHOPID 
            OPEN DELETE_CURSOR

            FETCH NEXT FROM DELETE_CURSOR INTO @ORDERID
            WHILE @@FETCH_STATUS = 0
              BEGIN
                EXEC [dbo].[USP_ORDERS_DEL] @ORDERID 


                FETCH NEXT FROM DELETE_CURSOR INTO @ORDERID

              END

            CLOSE DELETE_CURSOR
            DEALLOCATE DELETE_CURSOR
          END	
        ELSE
          BEGIN

            
            DECLARE DELETE_CURSOR CURSOR FAST_FORWARD READ_ONLY
            FOR
              SELECT O.ORDERID
                FROM [dbo].[ROTEMPLATE] AS R
                  INNER JOIN [dbo].[ORDERS] AS O ON [R].[ORDERID] = [O].[ORDERID]
                                                    AND O.[ORDERTYPE] = 'ROTEMPLATE'
                  INNER JOIN SHOP AS S ON [O].[SHOPID] = [S].[SHOPID]
                                          AND S.[SHOPTYPE] = @CLONETOTYPE
                                          AND S.[DEPTCODE] = @CLONETODEPT
                                          AND S.[SHOPID] <> @CLONEFROMSHOPID
                                          AND S.SHOPID = @CLONETOSHOPID
            OPEN DELETE_CURSOR

            FETCH NEXT FROM DELETE_CURSOR INTO @ORDERID
            WHILE @@FETCH_STATUS = 0
              BEGIN
                EXEC [dbo].[USP_ORDERS_DEL] @ORDERID 


                FETCH NEXT FROM DELETE_CURSOR INTO @ORDERID

              END

            CLOSE DELETE_CURSOR
            DEALLOCATE DELETE_CURSOR
          END				
				



 

        DELETE FROM @ROTEMPLATEMASTER;
		DELETE FROM @ORDERTEMPLATE;


        INSERT INTO @ROTEMPLATEMASTER
            ( [ORDERID]
            ,[ROTEMPLATENUM]
            ,[DESCRIP]
            ,[ROTEMPLATETYPE]
            ,[VENDORID]
            ,[STATUS]
            ,[ACTIVE]
            ,[REPCLASS]
            ,[REPSITE]
            ,[MODIFIED]
            ,[MODIFIEDBY]
            ,[CUSTID]
            ,[ORDERTYPE]
            ,[ORDERNUM]
            ,[SHOPID]
            ,[COMPANYUNIT]
            ,[ORDERSTATUS]
            ,[OPENED]
            ,[CLOSED]
            ,[PRIORITY]
            ,[VENDOR]
            ,[VENDACCT]
            ,[TOTALAMT]
            ,[AMTPAID]
            ,[AMTUOM]
            ,[REFORDERID]
            ,[REFINVOICE]
            ,[TAXOVERRIDE]
            ,[BATCHID]
            ,[CREATEDON]
            ,[CREATEDBY]
            ,[OEMWARRANTY]
            ,[REFREPORDER]
            ,[CLOSEDBY]
            ,[CLOSEDON]
            ,[COMPLTDATE]
            ,[UNITID]
            ,[ORDERCUSTID]
            ,[COMPANYID]
            ,[COMPLTBY]
            )
            SELECT R.[ORDERID]
              , [ROTEMPLATENUM]
              , [DESCRIP]
              , [ROTEMPLATETYPE]
              , [VENDORID]
              , R.[STATUS]
              , [ACTIVE]
              , [REPCLASS]
              , [REPSITE]
              , R.[MODIFIED]
              , R.[MODIFIEDBY]
              , R.[CUSTID]
              , [ORDERTYPE]
              , [ORDERNUM]
              , O.[SHOPID]
              , [COMPANYUNIT]
              , O.[STATUS]
              , [OPENED]
              , [CLOSED]
              , [PRIORITY]
              , [VENDOR]
              , [VENDACCT]
              , [TOTALAMT]
              , [AMTPAID]
              , [AMTUOM]
              , [REFORDERID]
              , [REFINVOICE]
              , [TAXOVERRIDE]
              , [BATCHID]
              , [CREATEDON]
              , [CREATEDBY]
              , [OEMWARRANTY]
              , [REFREPORDER]
              , [CLOSEDBY]
              , [CLOSEDON]
              , [COMPLTDATE]
              , [UNITID]
              , O.[CUSTID]
              , [COMPANYID]
              , [COMPLTBY]
              FROM [dbo].[ROTEMPLATE] AS R
                INNER JOIN [dbo].[ORDERS] AS O ON [R].[ORDERID] = [O].[ORDERID]
                                                  AND [SHOPID] = @CLONEFROMSHOPID
                                                  AND O.[ORDERTYPE] = 'ROTEMPLATE'


        IF ISNULL(@CLONETONEWSYSTEM, 0) = 1
          BEGIN
            INSERT INTO @ORDERTEMPLATE
                ( [TEMPLATEID]
                ,[TEMPLATEGROUPID]
                ,[ORDERID]
                ,[ORDERTYPE]
                ,[DESCRIPTION]
                ,[TEMPLATEGROUPNAME]
                ,[SHOP_ID]
                ,[DEALERID]
		        )
                SELECT DISTINCT [OT].[TEMPLATEID]
                  , [OT].[TEMPLATEGROUPID]
                  , [OT].[ORDERID]
                  , [OT].[ORDERTYPE]
                  , [OT].[DESCRIPTION]
                  , [TG].[TEMPLATEGROUPNAME]
                  , [TG].[SHOP_ID]
                  , [TG].[DEALERID]
                  FROM [dbo].[ORDERTEMPLATE] OT
                    INNER JOIN [dbo].[TEMPLATEGROUP] TG ON [TG].[TEMPLATEGROUPID] = [OT].[TEMPLATEGROUPID]
                    INNER JOIN @ROTEMPLATEMASTER O ON OT.[ORDERID] = O.[ORDERID]
					INNER JOIN ORDERS OO ON OT.[ORDERID] = OO.[ORDERID]
                  WHERE OT.[ORDERTYPE] = 'ROTEMPLATE'
                    AND OT.[ACTIVE] = 'Y'
                    AND TG.[ACTIVECODE] = 'Y'
          END

				
-- CREATE code




        SELECT @MINSHOPTEMPID = ISNULL(MIN([SHOPTEMPID]), 1)
          FROM @SHOPS
        SELECT @MAXSHOPTEMPID = ISNULL(MAX([SHOPTEMPID]), 1)
          FROM @SHOPS
        WHILE @MINSHOPTEMPID <= @MAXSHOPTEMPID
          AND ( SELECT ISNULL(MAX([SHOPTEMPID]), 0)
                  FROM @SHOPS
              ) > 0
          BEGIN

            SELECT @SHOPID = [SHOPID]
              FROM @SHOPS
              WHERE [SHOPTEMPID] = @MINSHOPTEMPID
            SET @STRCONST = NULL
            SET @NEXTORDNUM = NULL
            SET @ERRORID = NULL
            SET @ORDERNUM = NULL

								
            IF ISNULL(@SHOPID, '') <> ''
              BEGIN	


                SELECT @MINOUTERLOOPID = ISNULL(MIN(ROTEMPLATEMASTERID), 1)
                  FROM @ROTEMPLATEMASTER
                SELECT @MAXOUTERLOOPID = ISNULL(MAX(ROTEMPLATEMASTERID), 1)
                  FROM @ROTEMPLATEMASTER
                        
                        
                   
                                                         

                WHILE @MINOUTERLOOPID <= @MAXOUTERLOOPID
                  AND ( SELECT ISNULL(MAX(ROTEMPLATEMASTERID), 0)
                          FROM @ROTEMPLATEMASTER
                      ) > 0
                  BEGIN
                    SELECT @ORDERORDERID = [ORDERID]
                      , @DESCRIP = [DESCRIP]
                      , @ROTEMPLATETYPE = [ROTEMPLATETYPE]
                      , @VENDORID = [VENDORID]
                      , @STATUS = [STATUS]
                      , @ACTIVE = [ACTIVE]
                      , @REPCLASS = [REPCLASS]
                      , @REPSITE = [REPSITE]
                      , @MODIFIED = [MODIFIED]
                      , @MODIFIEDBY = [MODIFIEDBY]
                      , @CUSTID = [CUSTID]
                      , @ORDERTYPE = [ORDERTYPE]
                      , @COMPANYUNIT = [COMPANYUNIT]
                      , @ORDERSTATUS = [ORDERSTATUS]
                      , @OPENED = [OPENED]
                      , @CLOSED = [CLOSED]
                      , @PRIORITY = [PRIORITY]
                      , @VENDOR = [VENDOR]
                      , @VENDACCT = [VENDACCT]
                      , @TOTALAMT = [TOTALAMT]
                      , @AMTPAID = [AMTPAID]
                      , @AMTUOM = [AMTUOM]
                      , @REFORDERID = [REFORDERID]
                      , @REFINVOICE = [REFINVOICE]
                      , @TAXOVERRIDE = [TAXOVERRIDE]
                      , @BATCHID = [BATCHID]
                      , @CREATEDON = [CREATEDON]
                      , @CREATEDBY = [CREATEDBY]
                      , @OEMWARRANTY = [OEMWARRANTY]
                      , @REFREPORDER = [REFREPORDER]
                      , @CLOSEDBY = [CLOSEDBY]
                      , @CLOSEDON = [CLOSEDON]
                      , @COMPLTDATE = [COMPLTDATE]
                      , @UNITID = [UNITID]
                      , @ORDERCUSTID = [ORDERCUSTID]
                      , @COMPANYID = [COMPANYID]
                      , @COMPLTBY = [COMPLTBY]
                      , @ERRORID = 0
                      FROM @ROTEMPLATEMASTER
                      WHERE [ROTEMPLATEMASTERID] = @MINOUTERLOOPID	
					  
					  
					  SELECT @ORDERTEMPLATETEMPLATEID = [TEMPLATEID]
                            ,@ORDERTEMPLATETEMPLATEGROUPID = [TEMPLATEGROUPID]
                            ,@ORDERTEMPLATEORDERID = [ORDERID]
                            ,@ORDERTEMPLATEORDERTYPE =  [ORDERTYPE]
                            ,@ORDERTEMPLATEDESCRIPTION = [DESCRIPTION]
                            ,@ORDERTEMPLATETEMPLATEGROUPNAME = [TEMPLATEGROUPNAME]
                            ,@ORDERTEMPLATESHOP_ID = [SHOP_ID]
                            ,@ORDERTEMPLATEDEALERID = [DEALERID] 
							FROM @ORDERTEMPLATE 
					  WHERE [ORDERID] = 	@ORDERORDERID


              
                    IF @ERRORID = 0
                      AND ISNULL(@SHOPID, '') <> ''
                      BEGIN
                        SET @NEXTORDNUM = NULL
                        SET @ORDERID = NULL
                        EXEC [dbo].[USP_NEXT_SHOPORDNUM] @ERRORID OUTPUT,
                          @NEXTORDNUM OUTPUT, @STRCONST OUTPUT, @SHOPID,
                          @ORDERTYPE       
 										    
       										    
 										    
 										    
 										    
                        IF LEN(ISNULL(@STRCONST, '')) > 0
                          BEGIN
                            SELECT @NEXTORDNUM = [dbo].[TMT_STR_PAD_LEFT](@NEXTORDNUM,
                                                              11
                                                              - ( ISNULL(LEN(@STRCONST),
                                                              0) + 1 ), '0')
																															
                            SET @ORDERNUM = dbo.[TMT_TRIM](dbo.[TMT_TRIM](@STRCONST)
                                                           + '-'
                                                           + CAST(@NEXTORDNUM AS VARCHAR(24)))   																													
                          END
                        ELSE
                          BEGIN															
																															
                            SET @ORDERNUM = [dbo].[TMT_STR_PAD_LEFT](@NEXTORDNUM,
                                                              12, '0')
                          END	  
																			
																			
																											 
															 
                        EXECUTE [dbo].[USP_ORDERS_INS] @ORDERID OUTPUT,
                          @ORDERTYPE, @ORDERNUM OUTPUT, @SHOPID, @UNITID,
                          @COMPANYUNIT, @ORDERSTATUS, @OPENED, @CLOSED,
                          @PRIORITY, @VENDOR, @VENDACCT, @AMTPAID, @AMTUOM,
                          @REFORDERID, @REFINVOICE, @ORDERCUSTID, @TAXOVERRIDE,
                          @BATCHID, @OEMWARRANTY, @REFREPORDER, @COMPLTDATE,
                          @COMPANYID, @MODIFIEDBY
																		
																		

                        EXECUTE [dbo].[SP_ROTEMPLATE_INS] @ORDERID, @ORDERNUM,
                          @DESCRIP, @ROTEMPLATETYPE, @VENDORID, @STATUS,
                          @ACTIVE, @REPCLASS, @REPSITE, @CUSTID



						IF ISNULL(@CLONETONEWSYSTEM, 0) = 1
						  BEGIN
						    INSERT INTO [dbo].[ORDERTEMPLATE]
						        ( [TEMPLATEGROUPID]
						        ,[ORDERID]
						        ,[ORDERTYPE]
						        ,[DESCRIPTION]
						        ,[ACTIVE]
						        )
						      VALUES
						        ( @ORDERTEMPLATETEMPLATEGROUPID 
						        ,@ORDERID 
						        ,@ORDERTEMPLATEORDERTYPE 
						        ,@ORDERTEMPLATEDESCRIPTION 
						        ,@YES
						        )


						  END



                      END
                  
                  

                -- Creaste Sections
                
                    DECLARE ORDERSEC_CURSOR CURSOR FAST_FORWARD READ_ONLY
                    FOR
                      SELECT [SECTION]
                        , [SECTIONNUM]
                        , [BILLABLE]
                        , [SECSTATUS]
                        , [OPENED]
                        , [COMPLTDATE]
                        , [REPREASON]
                        , [COMPCDKEY]
                        , [COMPCODE]
                        , [COMPLAINT]
                        , [PRIORITY]
                        , [DELREASON]
                        , [WARSTATUS]
                        , [MODIFIED]
                        , [MODIFIEDBY]
                        , [VENDORID]
                        , [SECCOMMENT]
                        , [WARRTYPE]
                        , [INVOICENO]
                        , [TAXOVERRIDE]
                        , [EXTWARRANTY]
                        , [CAMPORDERID]
                        , [CAMPSECTION]
                        , [REFORDERID]
                        , [REFSECTION]
                        , [USERCODEID]
                        , [USERCODEVALUE]
                        FROM [dbo].[ORDERSEC]
                        WHERE [ORDERID] = @ORDERORDERID 
                
                
                    OPEN ORDERSEC_CURSOR
                
                    FETCH NEXT FROM ORDERSEC_CURSOR INTO @SECSECTION,
                      @SECTIONNUM, @BILLABLE, @SECSTATUS, @SECOPENED,
                      @COMPLTDATE, @REPREASON, @COMPCDKEY, @COMPCODE,
                      @COMPLAINT, @PRIORITY, @DELREASON, @WARSTATUS,
                      @SECMODIFIED, @SECMODIFIEDBY, @VENDORID, @SECCOMMENT,
                      @WARRTYPE, @INVOICENO, @TAXOVERRIDE, @EXTWARRANTY,
                      @CAMPORDERID, @CAMPSECTION, @REFORDERID, @REFSECTION,
                      @USERCODEID, @USERCODEVAL
                
                    WHILE @@FETCH_STATUS = 0
                      BEGIN
                        SET @SECTION = NULL                
                        SET @ERRORID = 0
												

                        EXECUTE [dbo].[USP_ORDERSEC_CREATE] @ERRORID OUTPUT,
                          @ORDERID, @SECTION OUTPUT, @BILLABLE, @SECSTATUS,
                          @SECOPENED, @COMPLTDATE, @REPREASON, @COMPCDKEY,
                          @COMPCODE, @COMPLAINT, @PRIORITY, @DELREASON,
                          @WARSTATUS, @VENDORID, @SECCOMMENT, @WARRTYPE,
                          @INVOICENO, @TAXOVERRIDE, @EXTWARRANTY, @CAMPORDERID,
                          @CAMPSECTION, @REFORDERID, @REFSECTION, @USERCODEID,
                          @USERCODEVALUE, @SECMODIFIEDBY
                     
                        IF @ERRORID = 0
                          BEGIN
																																													
                            DECLARE ORDERLN_CURSOR CURSOR FAST_FORWARD READ_ONLY
                            FOR
                              SELECT [LINENUM]
                                , [LINETYPE]
                                , [LINESTATUS]
                                , [COMPCDKEY]
                                , [COMPCODE]
                                , [DESCRIP]
                                , [MECHANIC]
                                , [VENDORLINE]
                                , [HOURS]
                                , [QTYREQD]
                                , [QTYRCVD]
                                , [QTYUOM]
                                , [CHGAMT]
                                , [CHGUOM]
                                , [CHGCATEG]
                                , [ADDITTYPE]
                                , [TAXABLE]
                                , [TAXAMT]
                                , [REFORDERID]
                                , [REFSECTION]
                                , [SUBLINEID]
                                , [CHGDATE]
                                , [MODIFIEDBY]
                                , [USERPOSTED]
                                , [POSTEDYR]
                                , [POSTEDPER]
                                , [REFLINEID]
                                , [ACCTTYPE]
                                , [PAYGRADETYPE]
                                , [VARIANCE]
                                , [LINETOTAL]
                                , [AFTERMARKET]
                                , [USERFLD1]
                                , [USERFLD2]
                                , [USERFLD3]
                                , [USERFLD4]
                                , [PARTNUMBER]
                                , [ITEMID]
                                , [VENDORITEMID]
                                , [MFGCODE]
                                FROM [dbo].[ORDERLN] AS OL
                                WHERE OL.[SECTION] = @SECSECTION
                                  AND OL.ORDERID = @ORDERORDERID
 

                            OPEN ORDERLN_CURSOR

                            FETCH NEXT FROM ORDERLN_CURSOR INTO @LINENUM,
                              @LINETYPE, @LINESTATUS, @LINECOMPCDKEY,
                              @LINECOMPCODE, @LINEDESCRIP, @MECHANIC,
                              @VENDORLINE, @HOURS, @QTYREQD, @QTYRCVD, @QTYUOM,
                              @CHGAMT, @CHGUOM, @CHGCATEG, @ADDITTYPE,
                              @TAXABLE, @TAXAMT, @LINEREFORDERID,
                              @LINEREFSECTION, @SUBLINEID, @CHGDATE,
                              @LINEMODIFIEDBY, @USERPOSTED, @POSTEDYR,
                              @POSTEDPER, @REFLINEID, @ACCTTYPE, @PAYGRADETYPE,
                              @VARIANCE, @LINETOTAL, @AFTERMARKET, @USERFLD1,
                              @USERFLD2, @USERFLD3, @USERFLD4, @PARTNUMBER,
                              @ITEMID, @VENDORITEMID, @MFGCODE

                            WHILE @@FETCH_STATUS = 0
                              BEGIN
                                SET @LINEID = NULL
																								
                                SELECT @ITEMID = ITEMID
                                  FROM ITEM
                                  WHERE PARTNUMBER = @PARTNUMBER
                                    AND SHOPID = @SHOPID
																								
																		
                                EXECUTE [dbo].[USP_ORDERLN_CREATE] @ERRORID OUTPUT,
                                  @ORDERID, @SECTION, @LINEID OUTPUT, @LINENUM,
                                  @LINETYPE, @LINESTATUS, @SHOPID, @PARTNUMBER,
                                  @LINECOMPCDKEY, @LINECOMPCODE, @LINEDESCRIP,
                                  @MECHANIC, @VENDORLINE, @HOURS, @QTYREQD,
                                  @QTYRCVD, @QTYUOM, @CHGAMT, @CHGUOM,
                                  @CHGCATEG, @ADDITTYPE, @TAXABLE, @TAXAMT,
                                  @LINEREFORDERID, @LINEREFSECTION, @SUBLINEID,
                                  @CHGDATE, @USERPOSTED, @POSTEDYR, @POSTEDPER,
                                  @REFLINEID, @ACCTTYPE, @PAYGRADETYPE,
                                  @VARIANCE, @LINETOTAL, @AFTERMARKET,
                                  @USERFLD1, @USERFLD2, @USERFLD3, @USERFLD4,
                                  @MFGCODE, @ITEMID, @VENDORITEMID,
                                  @LINEMODIFIEDBY, @STARTTIME, @ENDTIME,
                                  @EMPSTATUS, @EMPTIMEID

                                FETCH NEXT FROM ORDERLN_CURSOR INTO @LINENUM,
                                  @LINETYPE, @LINESTATUS, @LINECOMPCDKEY,
                                  @LINECOMPCODE, @LINEDESCRIP, @MECHANIC,
                                  @VENDORLINE, @HOURS, @QTYREQD, @QTYRCVD,
                                  @QTYUOM, @CHGAMT, @CHGUOM, @CHGCATEG,
                                  @ADDITTYPE, @TAXABLE, @TAXAMT,
                                  @LINEREFORDERID, @LINEREFSECTION, @SUBLINEID,
                                  @CHGDATE, @LINEMODIFIEDBY, @USERPOSTED,
                                  @POSTEDYR, @POSTEDPER, @REFLINEID, @ACCTTYPE,
                                  @PAYGRADETYPE, @VARIANCE, @LINETOTAL,
                                  @AFTERMARKET, @USERFLD1, @USERFLD2,
                                  @USERFLD3, @USERFLD4, @PARTNUMBER, @ITEMID,
                                  @VENDORITEMID, @MFGCODE

                              END

                            CLOSE ORDERLN_CURSOR
                            DEALLOCATE ORDERLN_CURSOR
                          END -- ORDERLN

                
                        FETCH NEXT FROM ORDERSEC_CURSOR INTO @SECSECTION,
                          @SECTIONNUM, @BILLABLE, @SECSTATUS, @SECOPENED,
                          @COMPLTDATE, @REPREASON, @COMPCDKEY, @COMPCODE,
                          @COMPLAINT, @PRIORITY, @DELREASON, @WARSTATUS,
                          @SECMODIFIED, @SECMODIFIEDBY, @VENDORID, @SECCOMMENT,
                          @WARRTYPE, @INVOICENO, @TAXOVERRIDE, @EXTWARRANTY,
                          @CAMPORDERID, @CAMPSECTION, @REFORDERID, @REFSECTION,
                          @USERCODEID, @USERCODEVAL
                
                      END  --  END ORDERSEC
                
                    CLOSE ORDERSEC_CURSOR
                    DEALLOCATE ORDERSEC_CURSOR 
                  


                    SET @ORDERORDERID = NULL
											--	SET @ORDERID = NULL                
                    SET @ROTEMPLATENUM = NULL
                    SET @DESCRIP = NULL
                    SET @ROTEMPLATETYPE = NULL
                    SET @VENDORID = NULL
                    SET @STATUS = NULL
                    SET @ACTIVE = NULL
                    SET @REPCLASS = NULL
                    SET @REPSITE = NULL
                    SET @MODIFIED = NULL
                    SET @MODIFIEDBY = NULL
                    SET @CUSTID = NULL
                    SET @ORDERTYPE = NULL
                    SET @ORDERNUM = NULL				
                    SET @COMPANYUNIT = NULL
                    SET @ORDERSTATUS = NULL
                    SET @OPENED = NULL
                    SET @CLOSED = NULL
                    SET @PRIORITY = NULL
                    SET @VENDOR = NULL
                    SET @VENDACCT = NULL
                    SET @TOTALAMT = NULL
                    SET @AMTPAID = NULL
                    SET @AMTUOM = NULL
                    SET @REFORDERID = NULL
                    SET @REFINVOICE = NULL
                    SET @TAXOVERRIDE = NULL
                    SET @BATCHID = NULL
                    SET @CREATEDON = NULL
                    SET @CREATEDBY = NULL
                    SET @OEMWARRANTY = NULL
                    SET @REFREPORDER = NULL
                    SET @CLOSEDBY = NULL
                    SET @CLOSEDON = NULL
                    SET @COMPLTDATE = NULL
                    SET @UNITID = NULL
                    SET @ORDERCUSTID = NULL
                    SET @COMPANYID = NULL
                    SET @COMPLTBY = NULL
											--	SET @ORDERID = NULL
                    SET @MINOUTERLOOPID = [dbo].[TMT_INCREMENT](@MINOUTERLOOPID)

                  END
 

              END
            SET @SHOPID = NULL  
            SET @MINSHOPTEMPID = [dbo].[TMT_INCREMENT](@MINSHOPTEMPID)
          END  -- End Shop Loop
        PRINT 'Shop loop end'
 
      END
 
    SET NOCOUNT OFF
  END
GO
