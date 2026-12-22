----------------------------------
---  TMT AMS from TMWSYSTEMS
---  Changed MR 2/16/15 PTS : 87155 Customer Requested change for ORDERLN.CHGAMT instead of ORDERLN.LINETOTAL
---  CREATED 12/18/2014 MR (PCR: Navision Accounting Interface)
    --SET NOCOUNT OFF

---  execute dbo.[USP_CLOSED_PURCHASE_ORDERS_GET] 0,'SQAUSER'
----------------------------------
CREATE PROCEDURE [dbo].[USP_CLOSED_PURCHASE_ORDERS_GET]
    (
      @REEXPORT [TINYINT] = NULL,
      @MODIFIEDBY [VARCHAR](120) = NULL ,
      @PROCESSDATE [DATETIME] = NULL
    )
AS 
    BEGIN
        DECLARE @EXPORTTYPE [VARCHAR](24)
        DECLARE @EXPORTID [INTEGER]
        DECLARE @ORDERID [INTEGER]
        DECLARE @CHARORDERID [VARCHAR](24)
        DECLARE @CREATEDBY VARCHAR(40)
        DECLARE @CLOSEDBY VARCHAR(40)
        DECLARE @OPENED DATETIME
        DECLARE @SECTION INTEGER
        DECLARE @OLDORDERID INTEGER
        DECLARE @OLDPOINVNUM VARCHAR(60)
        DECLARE @LINENUM [INTEGER]
        DECLARE @ORDERNUM VARCHAR(60)
        DECLARE @ACCOUNTNUMBER VARCHAR(60) 
        DECLARE @COSTCENTER VARCHAR(60)
        DECLARE @POINVNUM VARCHAR(60)
        DECLARE @VENDOR VARCHAR(60)
        DECLARE @PAYTERMS VARCHAR(12)
        DECLARE @INVDATE DATETIME
        DECLARE @LINEID [INTEGER] 
        DECLARE @LINETYPE VARCHAR(12) 
        DECLARE @LINETOTAL NUMERIC(15, 2)
        DECLARE @DESCRIPTION VARCHAR(120)
        DECLARE @SHDEPTCODE VARCHAR(60)
        DECLARE @SHDIVCODE VARCHAR(60)
        DECLARE @SHCOSTCTCODE VARCHAR(60)
        DECLARE @PARTNUMBER VARCHAR(60)
        DECLARE @QTYRCVD VARCHAR(15)
        DECLARE @ESTIMATE VARCHAR(15)
        DECLARE @ORDERTYPE VARCHAR(60)
        DECLARE @CUSTOMER VARCHAR(60)
        DECLARE @UNITID VARCHAR(60)
        DECLARE @SERVICELINE VARCHAR(60)
        DECLARE @COMMENTLINE VARCHAR(60)
        DECLARE @PARTLINE VARCHAR(60)
        DECLARE @CLOSEDDATE DATETIME
        DECLARE @ACTIVCODE VARCHAR(60)
        DECLARE @OLDESCRIPTION VARCHAR(120)
        DECLARE @RECCOUNT INTEGER
        DECLARE @STATUS VARCHAR(12)
        DECLARE @EXPORTDATE DATETIME
        DECLARE @BATCHID [INTEGER]
        DECLARE @NEWROWID INTEGER
        DECLARE @MINROWID [INTEGER]
        DECLARE @MAXROWID [INTEGER]
        DECLARE @NEXTID [INTEGER]
        DECLARE @DATARECORD TABLE
            (
              [ROWID] [INTEGER] IDENTITY(1, 1) ,
              [ORDERID] [INTEGER] NULL ,
              [CREATEDBY] VARCHAR(40) NULL ,
              [CLOSEDBY] VARCHAR(40) NULL ,
              [OPENED] DATETIME NULL ,
              [SECTION] [INTEGER] NULL,
              [ORDERNUM] VARCHAR(60) NULL ,
              [ACCOUNTNUMBER] VARCHAR(60) NULL ,
              [COSTCENTER] VARCHAR(60) NULL ,
              [POINVNUM] VARCHAR(60) NULL ,
              [VENDOR] VARCHAR(60) NULL ,
              [PAYTERMS] VARCHAR(12) NULL,
              [INVDATE] DATETIME NULL ,
              [LINEID] [INTEGER] NULL ,
              [LINETYPE] VARCHAR(12) NULL ,
              [LINETOTAL] NUMERIC(15, 2) NULL ,
              [DESCRIPTION] VARCHAR(120) NULL,
              [SHDEPTCODE] VARCHAR(60) NULL,
              [SHDIVCODE] VARCHAR(60) NULL,
              [SHCOSTCTCODE] VARCHAR(60) NULL,
              [PARTNUMBER] VARCHAR(60) NULL,
              [QTYRCVD] VARCHAR(15) NULL,
              [ESTIMATE] VARCHAR(15) NULL,
              [ORDERTYPE] VARCHAR(60) NULL,
              [CUSTOMER] VARCHAR(60) NULL,
              [UNITID] VARCHAR(60) NULL,
              [SERVICELINE] VARCHAR(60) NULL,
              [COMMENTLINE] VARCHAR(60) NULL,
              [PARTLINE] VARCHAR(60) NULL,
              [CLOSEDDATE] DATETIME NULL ,
              [ACTIVCODE] VARCHAR(60) NULL,
              [OLDESCRIPTION] VARCHAR(120) NULL  
            )
    
        DECLARE @OUTPUTRECORD TABLE
            (
              [ROWID] [INTEGER] IDENTITY(1, 1) ,
              [OUTPUTREC] [VARCHAR](MAX) NULL
            )
    

        SET @REEXPORT = ISNULL(@REEXPORT, 0)
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)  
        SET @EXPORTTYPE = 'CLOSED_PURCHASE_ORDERS'
        SET @STATUS = ISNULL(@STATUS, 'EXPORTED')
        SET @EXPORTDATE = ISNULL(@EXPORTDATE, GETDATE())


        INSERT  INTO @DATARECORD
                ( [ORDERID],
                  [CREATEDBY],
                  [CLOSEDBY],
                  [OPENED],
                  [SECTION],
                  [ORDERNUM],
                  [ACCOUNTNUMBER],
                  [COSTCENTER],
                  [POINVNUM],
                  [VENDOR] ,
                  [PAYTERMS],
                  [INVDATE] ,
                  [LINEID],
                  [LINETYPE],
                  [LINETOTAL],
                  [SHDEPTCODE],
                  [SHDIVCODE],
                  [SHCOSTCTCODE],
                  [PARTNUMBER],
                  [QTYRCVD],
                  [ESTIMATE],
                  [ORDERTYPE],
                  [CUSTOMER],
                  [UNITID],
                  [SERVICELINE],
                  [COMMENTLINE],
                  [PARTLINE],
                  [CLOSEDDATE],
                  [ACTIVCODE],
                  [OLDESCRIPTION],
                  [DESCRIPTION]
                )
                SELECT DISTINCT
                        O.[ORDERID] ,
                        O.[CREATEDBY] ,
                        O.[CLOSEDBY],
                        O.[OPENED] ,
                        S.SECTION,
                        O.[ORDERNUM] AS ORDERNUM ,
                                    CASE WHEN (ISNULL(AD.ACCOUNTSTRUCT,'') = '')
                                          THEN AD.ACCOUNTID
                        ELSE AD.ACCOUNTSTRUCT 
                        END AS ACCOUNTNUMBER,
                        CASE WHEN ( PO.POTYPE = 'VENDORRO' ) THEN U.COSTCTCODE
                             ELSE SH.COSTCTCODE
                        END AS COSTCENTER ,
                        P.[INVOICENO] AS POINVNUM ,
                        O.VENDOR AS VENDOR ,
                        V.[PAYTERMS] AS TERMS,
                        P.[INVDATE] AS INVDATE ,
                        OL.LINEID AS LINEID ,
                        OL.LINETYPE AS LINETYPE ,
                        OL.[CHGAMT] AS LINETOTAL ,
                        SH.[DEPTCODE] AS SHDEPTCODE ,
                        SH.[DIVCODE] AS SHDIVCODE,
                        SH.[COSTCTCODE] AS SHCOSTCTCODE,
                        OL.[PARTNUMBER] AS PARTNUMBER,
                        OL.[QTYRCVD] AS [QTYRCVD],
                        RO.[ESTIMATE],
                        PO.[POTYPE],
                        O.CUSTID AS CUSTOMER,
                        U.UNITNUMBER AS UNITID,
                        CASE WHEN ( OL.LINETYPE = 'SERVICES' ) THEN OL.LINETYPE
                             ELSE ''
                        END AS SERVICELINE,
                        CASE WHEN ( OL.LINETYPE = 'COMMENT' ) THEN OL.LINETYPE
                             ELSE ''
                        END AS COMMENTLINE,
                        CASE WHEN ( OL.LINETYPE = 'PART' ) THEN OL.LINETYPE
                             ELSE ''
                        END AS PARTLINE,
                        O.[CLOSED] AS CLOSEDDATE,
                        U.ACTIVCODE,
                        replace(SUBSTRING(OL.[DESCRIP],1,120),',','') AS OLDESCRIPTION,
                        replace(SUBSTRING(OL.[DESCRIP],1,120),',','') AS DESCRIP
                FROM    ORDERS O
                        LEFT OUTER JOIN REPORDER RO ( NOLOCK ) ON ( O.ORDERID = RO.ORDERID )
                        LEFT OUTER JOIN PURORDER PO ( NOLOCK ) ON ( O.ORDERID = PO.ORDERID )
                        LEFT OUTER JOIN VENDORS V ( NOLOCK ) ON ( O.VENDOR = V.VENDORID )
                        JOIN ORDERSEC S ( NOLOCK ) ON ( O.ORDERID = S.ORDERID )
                        JOIN POINVOIC P ( NOLOCK ) ON ( O.ORDERID = P.ORDERID
                                                        AND S.INVOICENO = P.INVOICENO
                                                      )
                        JOIN ORDERLN OL ( NOLOCK ) ON ( OL.ORDERID = O.ORDERID
                                                        AND S.SECTION = OL.SECTION
                                                      )
                        JOIN ACCTTRAN AT ( NOLOCK ) ON ( OL.ORDERID = AT.ORDERID
                                                         AND OL.SECTION = AT.SECTION
                                                         AND OL.LINEID = AT.LINEID
                                                       )
                        JOIN ATRANDET AD ( NOLOCK ) ON ( AT.TRANSID = AD.TRANSID AND AD.TRNSACTTYPE = 'D')
                        LEFT OUTER JOIN UNITS U ( NOLOCK ) ON ( O.UNITID = U.UNITID )
                        LEFT OUTER JOIN SHOP SH ( NOLOCK ) ON ( O.SHOPID = SH.SHOPID )
                        LEFT OUTER JOIN REASONCD RC ( NOLOCK ) ON ( S.REPREASON = RC.CODE )
                        LEFT OUTER JOIN EMPLOYEE E ( NOLOCK ) ON ( OL.MECHANIC = E.EMPID )
                        LEFT OUTER JOIN SHOP ES ( NOLOCK ) ON ( E.SHOPID = ES.SHOPID )
                WHERE    O.ORDERTYPE IN ( 'PURCHASE' )
                        AND O.STATUS = 'CLOSED'
                        AND OL.LINETYPE IN ('SERVICES','COMMENT','PART')
                        AND O.ORDERID NOT IN ( SELECT  EX.EXPORTVALUE
                                                                            FROM    [EXPORTXREF] EX
                                                                            WHERE   EX.[EXPORTTYPE] = 'CLOSED_PURCHASE_ORDERS'
                                                                                    AND EX.[EXPORTVALUE] IS NOT NULL )

                ORDER BY O.ORDERID,
                         OL.LINEID
       
    
        SET NOCOUNT ON

        SELECT  @MINROWID = ISNULL(MIN([ROWID]), 1)
        FROM    @DATARECORD
        SELECT  @MAXROWID = [dbo].[TMT_INCREMENT](ISNULL(MAX([ROWID]), 0))
        FROM    @DATARECORD

        IF ( SELECT COUNT(*)
             FROM   @DATARECORD
           ) = 0 
            BEGIN
                INSERT  INTO @OUTPUTRECORD
                        ( [OUTPUTREC] )
                VALUES  ( '' )
            END
      
        WHILE @MINROWID < @MAXROWID 
            BEGIN 
        
                SELECT  @ORDERID = [ORDERID] ,
                        @CREATEDBY = [CREATEDBY] ,
                        @CLOSEDBY = [CLOSEDBY],
                        @OPENED = [OPENED] ,
                        @SECTION = [SECTION],
                        @ORDERNUM = [ORDERNUM] ,
                        @ACCOUNTNUMBER = [ACCOUNTNUMBER] ,
                        @COSTCENTER = ISNULL([COSTCENTER],'') ,
                        @POINVNUM = [POINVNUM] ,
                        @VENDOR = [VENDOR] ,
                        @PAYTERMS = ISNULL([PAYTERMS],''),
                        @INVDATE = [INVDATE] ,
                        @LINEID = [LINEID] ,
                        @LINETYPE = [LINETYPE] ,
                        @LINETOTAL = [LINETOTAL] ,
                        @DESCRIPTION = [DESCRIPTION],
                        @SHDEPTCODE = [SHDEPTCODE],
                        @SHDIVCODE = [SHDIVCODE],
                        @SHCOSTCTCODE = [SHCOSTCTCODE],
                        @PARTNUMBER = [PARTNUMBER],
                        @QTYRCVD = [QTYRCVD],
                        @ESTIMATE = [ESTIMATE],
                        @ORDERTYPE = [ORDERTYPE],
                        @CUSTOMER = [CUSTOMER],
                        @UNITID = [UNITID],
                        @SERVICELINE = [SERVICELINE],
                        @COMMENTLINE = [COMMENTLINE],
                        @PARTLINE = [PARTLINE],
                        @CLOSEDDATE = [CLOSEDDATE],
                        @ACTIVCODE =[ACTIVCODE],
                        @OLDESCRIPTION = [OLDESCRIPTION] 
                FROM    @DATARECORD
                WHERE   [ROWID] = @MINROWID
              
               
                        INSERT  INTO @OUTPUTRECORD
                                ( [OUTPUTREC]
                                )
                        VALUES  (  [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@ORDERNUM AS CHAR(12)), 12,'') )
                                  + ','   
                                  + '' 
                                  + ','                                 
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@VENDOR AS CHAR(12)), 12,'') )  
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@CREATEDBY AS CHAR(40)), 40,'') )
                                                  + ','  
                                  + CONVERT(VARCHAR(10), @OPENED, 101) 
                                  + ','  
                                  + '' 
                                  + ',' 
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@SHDEPTCODE AS CHAR(12)), 12,'') )
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@SHDIVCODE AS CHAR(12)), 12,'') )
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@SHCOSTCTCODE AS CHAR(12)), 12,'') )
                                  + ','
                                  + '' 
                                  + ',' 
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@CLOSEDBY AS CHAR(40)), 40,'') )
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@ACCOUNTNUMBER AS CHAR(24)), 24,'') )
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@SERVICELINE AS CHAR(12)), 12,'') )
                                  + ','
                                  + ''
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@ESTIMATE AS CHAR(12)), 12,'') )
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@ORDERTYPE AS CHAR(12)), 12,'') )
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@COMMENTLINE AS CHAR(12)), 12,'') )
                                  + ','
                                  + ''
                                  + ','
                                  + ''
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@PARTLINE AS CHAR(12)), 12,'') )
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@PARTNUMBER AS CHAR(24)), 24,''))
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@OLDESCRIPTION AS CHAR(120)), 120,''))
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@QTYRCVD AS CHAR(12)), 12,''))    
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@LINETOTAL AS CHAR(12)), 12,'')) 
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@ACTIVCODE AS CHAR(12)), 12,'')) 
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@UNITID AS CHAR(12)), 12,''))
                                  + ','
                                  + ''
                                  + ','
                                  + ''
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@POINVNUM AS CHAR(24)), 24,''))    
                                  + ','
                                  + CONVERT(VARCHAR(10), @INVDATE, 101)   
                                  + ','
                                  + CONVERT(VARCHAR(10), @CLOSEDDATE, 101)                           
                                )                                                                           
                          
                    --END
          --          END
              
                SET @MINROWID = [dbo].[TMT_INCREMENT](@MINROWID)

            END -- WHILE 
            
    
        SET NOCOUNT OFF
        
  -- IF @REEXPORT 1 THEN INSERT RECORDS
        IF ( @REEXPORT = 1 ) 
            BEGIN
                SET NOCOUNT ON

                SELECT  @MINROWID = ISNULL(MIN([ROWID]), 1)
                FROM    @DATARECORD
                SELECT  @MAXROWID = [dbo].[TMT_INCREMENT](ISNULL(MAX([ROWID]),
                                                              0))
                FROM    @DATARECORD
      
                WHILE @MINROWID < @MAXROWID 
                    BEGIN  
                        SELECT  @ORDERID = [ORDERID]
                        FROM    @DATARECORD
                        WHERE   [ROWID] = @MINROWID
          
          --MARK RECORDS AS REEXPORT
                        UPDATE  ACCTTRAN
                        SET     POSTED = GETDATE()
                        WHERE   ORDERID = @ORDERID

                        SET @CHARORDERID = CAST(@ORDERID AS VARCHAR(24))
                         EXEC [dbo].[SP_NEXT_GEN_EXPORTXREF_EXPORTID] 1, @EXPORTID OUTPUT

                         IF ( @CHARORDERID IS NOT NULL )
                            AND ( @REEXPORT = 1 ) 
                            BEGIN
                                  EXEC [dbo].[USP_EXPORTXREF_INS] @EXPORTID, @CHARORDERID, @EXPORTTYPE, @BATCHID, @EXPORTDATE, @STATUS
                            END

                         SET @ORDERID = NULL
                         SET @CHARORDERID = NULL
                         SET @EXPORTID = NULL
                         SET @MINROWID = [dbo].[TMT_INCREMENT](@MINROWID)
                    END 
        
                SET NOCOUNT OFF
            END -- IS REEXPORT  = 1


        SELECT  [OUTPUTREC]
        FROM    @OUTPUTRECORD
        ORDER BY ROWID


    END
GO
