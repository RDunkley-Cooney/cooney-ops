----------------------------------
---  TMT AMS from TMWSYSTEMS
---  Updated 1/19/2015 : MR Sets Posted within ACCTTRAN
---  CREATED 12/18/2014 MR (PCR: Navision Accounting Interface)
    --SET NOCOUNT OFF

---  execute dbo.[USP_CLOSED_REPAIR_ORDERS_GET] 0,'SQAUSER'
----------------------------------
CREATE PROCEDURE [dbo].[USP_CLOSED_REPAIR_ORDERS_GET]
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
        DECLARE @DESCRIPTION VARCHAR(60)
        DECLARE @UDEPTCODE VARCHAR(60)
        DECLARE @UDIVCODE VARCHAR(60)
        DECLARE @UCOSTCTCODE VARCHAR(60)
        DECLARE @UNITNUMBER VARCHAR(60)
        DECLARE @PARTNUMBER VARCHAR(60)
        DECLARE @QTYREQD VARCHAR(15)
        DECLARE @ESTIMATE VARCHAR(15)
        DECLARE @ORDERTYPE VARCHAR(60)
        DECLARE @CUSTOMER VARCHAR(60)
        DECLARE @UNITID VARCHAR(60)
        DECLARE @CURRENCUOM VARCHAR(60)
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
              [DESCRIPTION] VARCHAR(60) NULL,
              [UDEPTCODE] VARCHAR(60) NULL,
              [UDIVCODE] VARCHAR(60) NULL,
              [UCOSTCTCODE] VARCHAR(60) NULL,
              [UNITNUMBER] VARCHAR(60) NULL,
              [PARTNUMBER] VARCHAR(60) NULL,
              [QTYREQD] VARCHAR(15) NULL,
              [ESTIMATE] VARCHAR(15) NULL,
              [ORDERTYPE] VARCHAR(60) NULL,
              [CUSTOMER] VARCHAR(60) NULL,
              [UNITID] VARCHAR(60) NULL,
              [CURRENCUOM] VARCHAR(60) NULL,
              [SERVICELINE] VARCHAR(60) NULL,
              [COMMENTLINE] VARCHAR(60) NULL,
              [PARTLINE] VARCHAR(60) NULL,
              [CLOSEDDATE] DATETIME NULL ,
              [ACTIVCODE] VARCHAR(60) NULL,
              [OLDESCRIPTION] VARCHAR(60) NULL  
            )
    
        DECLARE @OUTPUTRECORD TABLE
            (
              [ROWID] [INTEGER] IDENTITY(1, 1) ,
              [OUTPUTREC] [VARCHAR](MAX) NULL
            )
    

        SET @REEXPORT = ISNULL(@REEXPORT, 0)
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)  
        SET @EXPORTTYPE = 'CLOSED_REPAIR_ORDERS'
        SET @STATUS = ISNULL(@STATUS, 'EXPORTED')
        SET @EXPORTDATE = ISNULL(@EXPORTDATE, GETDATE())


        INSERT  INTO @DATARECORD
                ( [ORDERID],
                  [CREATEDBY],
                  [CLOSEDBY],
                  [OPENED],
                  [SECTION],
                  [ORDERNUM],
                  [POINVNUM],
                  [VENDOR] ,
                  [PAYTERMS],
                  [INVDATE] ,
                  [LINEID],
                  [LINETYPE],
                  [LINETOTAL],
                  [UDEPTCODE],
                  [UDIVCODE],
                  [UCOSTCTCODE],
                  [UNITNUMBER],
                  [PARTNUMBER],
                  [QTYREQD],
                  [ESTIMATE],
                  [ORDERTYPE],
                  [CUSTOMER],
                  [UNITID],
                  [CURRENCUOM],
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
                        P.[INVOICENO] AS POINVNUM ,
                        O.VENDOR,
                        V.[PAYTERMS] AS TERMS,
                        P.[INVDATE] AS INVDATE ,
                        OL.LINEID AS LINEID ,
                        OL.LINETYPE AS LINETYPE ,
                        OL.[LINETOTAL] AS LINETOTAL ,
                        U.[DEPTCODE] AS UDEPTCODE ,
                        U.[DIVISIONCD] AS UDIVCODE,
                        U.[COSTCTCODE] AS UCOSTCTCODE,
                        U.[UNITNUMBER] AS UNITNUMBER,
                        OL.[PARTNUMBER] AS PARTNUMBER,
                        OL.[QTYREQD] AS QTYREQD,
                        RO.[ESTIMATE],
                        O.[ORDERTYPE],
                        O.CUSTID AS CUSTOMER,
                        U.UNITNUMBER AS UNITID,
                        V.CURRENCUOM AS CURRENCUOM,
                        O.[CLOSED] AS CLOSEDDATE,
                        U.ACTIVCODE,
                        replace(SUBSTRING(OL.[DESCRIP],1,120),',','') AS OLDESCRIPTION,
                        replace(SUBSTRING(OL.[DESCRIP],1,120),',','') AS DESCRIP
                FROM    ORDERS O
                        LEFT OUTER JOIN REPORDER RO ( NOLOCK ) ON ( O.ORDERID = RO.ORDERID )
                        LEFT OUTER JOIN VENDORS V ( NOLOCK ) ON ( O.VENDOR = V.VENDORID )
                        JOIN ORDERSEC S ( NOLOCK ) ON ( O.ORDERID = S.ORDERID )
                        LEFT JOIN POINVOIC P ( NOLOCK ) ON ( O.ORDERID = P.ORDERID
                                                        AND S.INVOICENO = P.INVOICENO
                                                      )
                        JOIN ORDERLN OL ( NOLOCK ) ON ( OL.ORDERID = O.ORDERID
                                                        AND S.SECTION = OL.SECTION
                                                      )

                        LEFT OUTER JOIN UNITS U ( NOLOCK ) ON ( O.UNITID = U.UNITID )
                        LEFT OUTER JOIN SHOP SH ( NOLOCK ) ON ( O.SHOPID = SH.SHOPID )
                        LEFT OUTER JOIN REASONCD RC ( NOLOCK ) ON ( S.REPREASON = RC.CODE )
                        LEFT OUTER JOIN EMPLOYEE E ( NOLOCK ) ON ( OL.MECHANIC = E.EMPID )
                        LEFT OUTER JOIN SHOP ES ( NOLOCK ) ON ( E.SHOPID = ES.SHOPID )
                WHERE    O.ORDERTYPE IN ( 'REPAIR' )
                        AND O.STATUS = 'CLOSED'
                        AND O.ORDERID NOT IN ( SELECT  EX.EXPORTVALUE
                                                                            FROM    [EXPORTXREF] EX
                                                                            WHERE   EX.[EXPORTTYPE] = 'CLOSED_REPAIR_ORDERS'
                                                                                    AND EX.[EXPORTVALUE] IS NOT NULL )

                ORDER BY O.ORDERID
       
    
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
                        @CLOSEDBY = [CLOSEDBY] ,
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
                        @UDEPTCODE = [UDEPTCODE],
                        @UDIVCODE = [UDIVCODE],
                        @UCOSTCTCODE = [UCOSTCTCODE],
                        @UNITNUMBER = [UNITNUMBER],
                        @PARTNUMBER = [PARTNUMBER],
                        @QTYREQD = [QTYREQD],
                        @ESTIMATE = [ESTIMATE],
                        @ORDERTYPE = [ORDERTYPE],
                        @CUSTOMER = [CUSTOMER],
                        @UNITID = [UNITID],
                        @CURRENCUOM = [CURRENCUOM],
                        @CLOSEDDATE = [CLOSEDDATE],
                        @ACTIVCODE =[ACTIVCODE],
                        @OLDESCRIPTION = [OLDESCRIPTION] 
                FROM    @DATARECORD
                WHERE   [ROWID] = @MINROWID
              
               
                        INSERT  INTO @OUTPUTRECORD
                                ( [OUTPUTREC]
                                )
                        VALUES  ( CONVERT(VARCHAR(10), @CLOSEDDATE, 101)  
                                  + ','    
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@ORDERNUM AS CHAR(12)), 12,'') )                                  
                                  + ','                                 
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@VENDOR AS CHAR(12)), 12,'') )  
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@OLDESCRIPTION AS CHAR(30)), 30,''))
                                  + ',' 
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@LINETOTAL AS CHAR(12)), 12,'')) 
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@UDIVCODE AS CHAR(12)), 12,'') )
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@UDEPTCODE AS CHAR(12)), 12,'') )
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@UCOSTCTCODE AS CHAR(12)), 12,'') )
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@ACTIVCODE AS CHAR(12)), 12,'')) 
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@UNITNUMBER AS CHAR(12)), 12,'')) 
                                  + ','
                                  + '' 
                                  + ',' 
                                  + '' 
                                  + ',' 
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@CURRENCUOM AS CHAR(12)), 12,'') )
                                  + ','
                                  + '' 
                                  + ',' 
                                  + '' 
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@POINVNUM AS CHAR(12)), 12,''))    
                                  + ','
                                  + '' 
                                  + ','
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@ORDERTYPE AS CHAR(12)), 12,'') )
                                  + ','
                                  + CONVERT(VARCHAR(10), @OPENED, 101)   
                                  + ','
                                  + '' 
                                  + ','
                                  + '' 
                                  + ','                                
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@CREATEDBY AS CHAR(40)), 40,'') )
                                  + ',' 
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@CLOSEDBY AS CHAR(40)), 40,'') )                            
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
