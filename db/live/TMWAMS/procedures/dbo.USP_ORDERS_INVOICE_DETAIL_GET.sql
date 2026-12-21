----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 11/18/2015 CJB PTS: 96768 Added Currency for reporting
--- CHANGED 8/20/2013  MB PCR:8879
--- CHANGED 6/27/2013  MB PCR:8879
--- CHANGED 6/26/2013  MB PCR:8879
---  CREATED 6/26/2013 MB (PCR: 8879)
----------------------------------
CREATE PROCEDURE [dbo].[USP_ORDERS_INVOICE_DETAIL_GET] ( @ORDERID [INTEGER] )
AS 
      BEGIN
            SET NOCOUNT ON
            DECLARE @SEMICOMMA [CHAR](1) 
            DECLARE @BLANK [CHAR](1) 
            DECLARE @MININVOICEUPDATEID [INTEGER]
            DECLARE @MAXINVOICEUPDATEID [INTEGER]            
            DECLARE @ORDERID2 [INTEGER]
            DECLARE @TEMPID [INTEGER]
            DECLARE @AMTPAID [NUMERIC](15, 6)
            DECLARE @LINETOTAL [NUMERIC](15, 6)
            DECLARE @SECTION [INTEGER]
            DECLARE @LINEID [INTEGER]
            SET @AMTPAID = NULL            
            SET @SEMICOMMA = CHAR(59)       
            SET @BLANK = CHAR(32)   
            DECLARE @INVOICE TABLE
                    (
                     [TEMPID] [INTEGER] IDENTITY
                    ,[ORDERID] [INTEGER] NULL
                    ,[ORDERNUM] [VARCHAR](24) NULL
                    ,[ORDERTYPE] [VARCHAR](12) NULL
                    ,[CUSTID] [INTEGER] NULL
                    ,[CUSTOMERNAME] [VARCHAR](24) NULL
                    ,[UNITID] [INTEGER] NULL
                    ,[UNITNUMBER] [VARCHAR](24) NULL
                    ,[SECTIONNUM] SMALLINT NULL
                    ,[REPREASON] [VARCHAR](12) NULL
                    ,[COMPCODE] [VARCHAR](12) NULL
                    ,[COMPLAINT] [VARCHAR](12) NULL
                    ,[PRIORITY] SMALLINT NULL
                    ,[LINEID] [INTEGER] NULL
                    ,[LINETYPE] [VARCHAR](12) NULL
                    ,[LINEDESCRIP] [VARCHAR](120) NULL
                    ,[HOURS] [NUMERIC](15, 6) NULL
                    ,[PARTNUMBER] [VARCHAR](24) NULL
                    ,[QTYRCVD] [NUMERIC](15, 6) NULL
                    ,[QTYREQD] [NUMERIC](15, 6) NULL
                    ,[CURRENCY] [VARCHAR](100) NULL                    
                    ,[CHGAMT] [NUMERIC](15, 6) NULL
                    ,[TAXAMT] [NUMERIC](15, 6) NULL
                    ,[LINETOTAL] [NUMERIC](15, 6) NULL
                    ,[COMMENTS] [VARCHAR](MAX) NULL
                    ,[COMPDESCRIP] [VARCHAR](120) NULL
                    ,CAUSE [VARCHAR](1000) NULL
                    ,CORRECTION [VARCHAR](1000) NULL
                    ,JOBCODE [VARCHAR](1000) NULL
                    ,[AMTPAID] [NUMERIC](15, 6) NULL
                    ,[SECTION] [INTEGER] NULL
                    ,PRIMARY KEY ( [TEMPID] )
                    )


            DECLARE @INVOICE2 TABLE
                    (
                     [TEMPID] [INTEGER] IDENTITY
                    ,[ORDERID] [INTEGER] NULL
                    ,[ORDERNUM] [VARCHAR](24) NULL
                    ,[ORDERTYPE] [VARCHAR](12) NULL
                    ,[CUSTID] [INTEGER] NULL
                    ,[CUSTOMERNAME] [VARCHAR](24) NULL
                    ,[UNITID] [INTEGER] NULL
                    ,[UNITNUMBER] [VARCHAR](24) NULL
                    ,[SECTIONNUM] SMALLINT NULL
                    ,[REPREASON] [VARCHAR](12) NULL
                    ,[COMPCODE] [VARCHAR](12) NULL
                    ,[COMPLAINT] [VARCHAR](12) NULL
                    ,[PRIORITY] SMALLINT NULL
                    ,[LINEID] [INTEGER] NULL
                    ,[LINETYPE] [VARCHAR](12) NULL
                    ,[LINEDESCRIP] [VARCHAR](120) NULL
                    ,[HOURS] [NUMERIC](15, 6) NULL
                    ,[PARTNUMBER] [VARCHAR](24) NULL
                    ,[QTYRCVD] [NUMERIC](15, 6) NULL
                    ,[QTYREQD] [NUMERIC](15, 6) NULL
                    ,[CURRENCY] [VARCHAR](100) NULL                    
                    ,[CHGAMT] [NUMERIC](15, 6) NULL
                    ,[TAXAMT] [NUMERIC](15, 6) NULL
                    ,[LINETOTAL] [NUMERIC](15, 6) NULL
                    ,[COMMENTS] [VARCHAR](MAX) NULL
                    ,[COMPDESCRIP] [VARCHAR](120) NULL
                    ,CAUSE [VARCHAR](1000) NULL
                    ,CORRECTION [VARCHAR](1000) NULL
                    ,JOBCODE [VARCHAR](1000) NULL
                    ,[AMTPAID] [NUMERIC](15, 6) NULL
                    ,[SECTION] [INTEGER] NULL
                    ,PRIMARY KEY ( [TEMPID] )
                    )
            DECLARE @ORDERSEC TABLE
                    (
                     [SECTEMPID] [INTEGER] IDENTITY
                    ,[ORDERID] [INTEGER]
                    ,[SECTION] [INTEGER]
                    ,[EXPTYPE] [CHAR](1) NULL
                    ,PRIMARY KEY ( [SECTEMPID] )
                    )         
         
            DECLARE @INVOICEUPDATE TABLE
                    (
                     [INVOICEUPDATEID] [INTEGER] IDENTITY
                    ,[TEMPID] [INTEGER]
                    ,[ORDERID] [INTEGER]
                    ,[SECTION] [INTEGER]
                    ,[LINEID] [INTEGER]
                    ,[AMTPAID] [NUMERIC](15, 6) NULL
                    ,[EXPTYPE] [CHAR](1) NULL
                    ,PRIMARY KEY ( [INVOICEUPDATEID] )
                    )     



            INSERT  INTO @INVOICE
                    ( 
                     [ORDERID]
                    ,[ORDERNUM]
                    ,[ORDERTYPE]
                    ,[CUSTID]
                    ,[CUSTOMERNAME]
                    ,[UNITID]
                    ,[UNITNUMBER]
                    ,[SECTIONNUM]
                    ,[REPREASON]
                    ,[COMPCODE]
                    ,[COMPLAINT]
                    ,[PRIORITY]
                    ,[LINEID]
                    ,[LINETYPE]
                    ,[LINEDESCRIP]
                    ,[HOURS]
                    ,[PARTNUMBER]
                    ,[QTYRCVD]
                    ,[QTYREQD]
                    ,[CURRENCY]                    
                    ,[CHGAMT]
                    ,[TAXAMT]
                    ,[LINETOTAL]
                    ,[COMMENTS]
                    ,[COMPDESCRIP]
                    ,[CAUSE]
                    ,[CORRECTION]
                    ,[JOBCODE]
                    ,[AMTPAID]
                    ,[SECTION]
                    )
                    SELECT DISTINCT
                            O.ORDERID
                           ,O.ORDERNUM
                           ,O.ORDERTYPE
                           ,O.CUSTID
                           ,C.[CUSTOMERNAME]
                           ,O.[UNITID]
                           ,U.[UNITNUMBER]
                           ,S.SECTIONNUM
                           ,S.REPREASON
                           ,S.COMPCODE
                           ,S.COMPLAINT
                           ,S.PRIORITY
                           ,L.LINEID
                           ,CASE WHEN L.LINETYPE IS NULL THEN L.LINETYPE
                                 ELSE UPPER(LEFT(LTRIM(RTRIM(L.LINETYPE)), 1)) + LOWER(RIGHT(LTRIM(RTRIM(L.LINETYPE)), LEN(LTRIM(RTRIM(L.LINETYPE))) - 1))
                            END AS LINETYPE
                           ,L.DESCRIP AS LINEDESCRIP
                           ,L.HOURS
                           ,L.PARTNUMBER
                           ,L.QTYRCVD
                           ,L.QTYREQD
                           ,LTRIM(RTRIM(UOM.UOMID)) + ' - ' + LTRIM(RTRIM(UOM.DESCRIP)) AS CURRENCY
                           ,L.CHGAMT
                           ,L.TAXAMT
                           ,L.LINETOTAL
                           ,[dbo].[TMT_PARSERTF]([SECCOMMENT]) AS COMMENTS
                           ,COM.DESCRIP AS COMPDESCRIP
                           ,V1.CAUSE
                           ,V2.CORRECTION
                           ,V3.JOBCODENUM AS JOBCODE
                           ,O.AMTPAID
                           ,S.SECTION
                    FROM    [dbo].ORDERS O WITH ( NOLOCK )
                    JOIN    [dbo].ORDERSEC S WITH ( NOLOCK )
                    ON      S.ORDERID = O.ORDERID
                            AND O.ORDERID = @ORDERID
                    INNER JOIN [dbo].[CUSTOMERS] AS C
                    ON      O.[CUSTID] = C.[CUSTID]
                    LEFT OUTER JOIN [dbo].[UNITS] AS U
                    ON      O.[UNITID] = U.[UNITID]
                    LEFT JOIN [dbo].ORDERLN L
                    ON      L.ORDERID = O.ORDERID
                            AND L.SECTION = S.SECTION
                    LEFT JOIN dbo.UOM WITH ( NOLOCK)
                    ON		UOM.UOMID = O.AMTUOM
                    LEFT JOIN [dbo].CMPONENT COM
                    ON      COM.CODE = S.COMPCODE
                    LEFT JOIN ( SELECT  DISTINCT
                                        CODETYPE
                                       ,ORDERID
                                       ,SECTION
                                       ,LINEID
                                       ,[dbo].TMT_ORDERLNACT_CAUSE_CORRECTION(CODETYPE, ORDERID, SECTION, LINEID) AS CAUSE
                                FROM    [dbo].ORDERLNACT WITH ( NOLOCK )
                                WHERE   CODETYPE = 'CAUSE'
                              ) V1
                    ON      V1.ORDERID = O.ORDERID
                            AND V1.SECTION = S.SECTION --AND L.LINEID=V1.LINEID
                    LEFT JOIN ( SELECT  DISTINCT
                                        CODETYPE
                                       ,ORDERID
                                       ,SECTION
                                       ,LINEID
                                       ,[dbo].TMT_ORDERLNACT_CAUSE_CORRECTION(CODETYPE, ORDERID, SECTION, LINEID) AS CORRECTION
                                FROM    [dbo].ORDERLNACT WITH ( NOLOCK )
                                WHERE   CODETYPE = 'CORRECTION'
                              ) V2
                    ON      V2.ORDERID = O.ORDERID
                            AND V2.SECTION = S.SECTION --AND L.LINEID=V2.LINEID
                    LEFT JOIN ( SELECT DISTINCT
                                        ORDERID
                                       ,SECTION
                                       ,LINEID
                                       ,[dbo].[TMT_ORDERLNACT_JOBCODES](CODETYPE, ORDERID, SECTION) AS JOBCODENUM
                                FROM    [dbo].ORDERLNACT OLN WITH ( NOLOCK )
                                JOIN    [dbo].JOBCODES J WITH ( NOLOCK )
                                ON      J.JOBCODEID = OLN.JOBCODEID
                                JOIN    [dbo].JOBSFLTER F WITH ( NOLOCK )
                                ON      F.JOBSFLTID = OLN.JOBSFLTID
                                        AND J.JOBCODEID = F.JOBCODEID
                                WHERE   CODETYPE = 'JOBCODE'
                              ) V3
                    ON      V3.ORDERID = O.ORDERID
                            AND V3.SECTION = S.SECTION --and l.LINEID=v3.lineid
                    GROUP BY C.CUSTOMERNAME
                           ,C.CUSTID
                           ,O.ORDERID
                           ,O.ORDERTYPE
                           ,O.ORDERNUM
                           ,O.SHOPID
                           ,O.CUSTID
                           ,O.UNITID
                           ,O.STATUS
                           ,O.AMTPAID
                           ,O.REFORDERID
                           ,O.OPENED
                           ,O.BATCHID
                           ,U.[UNITNUMBER]
                           ,S.SECTIONNUM
                           ,S.REPREASON
                           ,S.[COMPCODE]
                           ,S.[COMPLAINT]
                           ,S.[PRIORITY]
                           ,[L].[LINEID]
                           ,L.[LINETYPE]
                           ,L.[DESCRIP]
                           ,L.[HOURS]
                           ,LTRIM(RTRIM(UOM.UOMID)) + ' - ' + LTRIM(RTRIM(UOM.DESCRIP))
                           ,L.[CHGAMT]
                           ,L.[CHGCATEG]
                           ,L.[PARTNUMBER]
                           ,L.[QTYRCVD]
                           ,L.QTYREQD
                           ,L.[TAXAMT]
                           ,L.[LINETOTAL]
                           ,S.[SECCOMMENT]
                           ,COM.DESCRIP
                           ,S.SECTION
                           ,V1.[CAUSE]
                           ,V2.[CORRECTION]
                           ,V3.[JOBCODENUM]
                           
                           



            INSERT  INTO @ORDERSEC
                    ( 
                     [ORDERID]
                    ,[SECTION]
                    ,[EXPTYPE] 
                      
                    )
                    SELECT DISTINCT
                            OS.[ORDERID]
                           ,OS.[SECTION]
                           ,CTMC.[EXPTYPE]
                    FROM    [dbo].[ORDERSEC] OS
                    INNER JOIN @INVOICE AS I
                    ON      OS.[ORDERID] = I.[ORDERID]
                            AND OS.[SECTION] = I.SECTION
                            AND I.SECTIONNUM > 0
                    INNER JOIN [dbo].[REASONCD] AS R
                    ON      OS.[REPREASON] = R.[CODE]
                    INNER JOIN [dbo].[CUSTOMERTYPEMAP] CTMC
                    ON      CTMC.[EXPTYPE] = R.[EXPTYPE]
                    INNER JOIN [dbo].[TMTCODES] AS T
                    ON      [TMTCODEID] = CTMC.CUSTOMERTYPE_TMTCODEID
                            AND T.[CODEKEY] = 'CUSTOMERTYPE'
                    INNER JOIN [dbo].[CUSTOMERS] AS CC
                    ON      CC.[CUSTTYPE] = T.[CODE]
                            AND CC.CUSTID = I.CUSTID                        
                             

            SET ANSI_WARNINGS ON    
            
            
                       
            INSERT  INTO @INVOICEUPDATE
                    ( 
                     [TEMPID]
                    ,[ORDERID]
                    ,[SECTION]
                    ,[LINEID]
                    ,[AMTPAID]
                      
                    )
                    SELECT  [TEMPID]
                           ,[ORDERID]
                           ,[SECTION]
                           ,[LINEID]
                           ,[AMTPAID]
                    FROM    @INVOICE
                    WHERE   ORDERID IN ( SELECT ORDERID
                                         FROM   @ORDERSEC ) 
                                         
                                         
            IF ( SELECT COUNT(1)
                 FROM   @ORDERSEC
               ) > 0 
               BEGIN
                      --DELETE  FROM @INVOICE
                      --WHERE   ORDERID IN ( SELECT OS.ORDERID
                      --                     FROM   @INVOICE OS2
                      --                     LEFT OUTER JOIN ORDERSEC OS
                      --                     ON     OS.ORDERID = OS2.ORDERID
                      --                            AND OS2.ORDERID NOT IN ( SELECT ORDERID
                      --                                                     FROM   @ORDERSEC )
                      --                     GROUP BY OS.ORDERID
                      --                     HAVING COUNT(OS.[SECTIONNUM]) <= 2 )                            
                            
          
                     DELETE FROM @INVOICE
                     WHERE  ORDERID IN ( SELECT OS.ORDERID
                                         FROM   [dbo].[ORDERSEC] OS
                                         INNER JOIN @INVOICE AS I
                                         ON     OS.[ORDERID] = I.[ORDERID]
                                                AND OS.SECTIONNUM > 0
                                                AND I.ORDERID NOT IN ( SELECT ORDERID
                                                                       FROM   @ORDERSEC )
                                         INNER JOIN [dbo].[REASONCD] AS R
                                         ON     OS.[REPREASON] = R.[CODE]
                                         INNER JOIN [dbo].[CUSTOMERTYPEMAP] CTMC
                                         ON     CTMC.[EXPTYPE] <> R.[EXPTYPE]
                                         INNER JOIN [dbo].[TMTCODES] AS T
                                         ON     [TMTCODEID] = CTMC.CUSTOMERTYPE_TMTCODEID
                                                AND T.[CODEKEY] = 'CUSTOMERTYPE'
                                         INNER JOIN [dbo].[CUSTOMERS] AS CC
                                         ON     CC.[CUSTTYPE] = T.[CODE]
                                                AND CC.CUSTID = I.CUSTID )                        
  
               END
                            
                                                           

            SELECT  @MININVOICEUPDATEID = ISNULL(MIN([INVOICEUPDATEID]), 1)
            FROM    @INVOICEUPDATE
            SELECT  @MAXINVOICEUPDATEID = [dbo].[TMT_INCREMENT](ISNULL(MAX([INVOICEUPDATEID]), 1))
            FROM    @INVOICEUPDATE
          
            IF ( SELECT COUNT(1)
                 FROM   @INVOICE
                 WHERE  ORDERID IN ( SELECT ORDERID
                                     FROM   @INVOICEUPDATE )
               ) > 0 
               BEGIN
                          
               
                     DELETE FROM @INVOICE
                     WHERE  SECTION NOT IN ( SELECT SECTION
                                             FROM   @ORDERSEC )
               
               
                     WHILE @MININVOICEUPDATEID < @MAXINVOICEUPDATEID 
                           BEGIN

                                 SELECT @TEMPID = [TEMPID]
                                       ,@ORDERID2 = [ORDERID]
                                       ,@SECTION = [SECTION]
                                       ,@LINEID = LINEID
                                       ,@AMTPAID = [AMTPAID]
                                 FROM   @INVOICEUPDATE
                                 WHERE  [INVOICEUPDATEID] = @MININVOICEUPDATEID
                                 
                                 
                                 --SELECT @SHOPID2 = [SHOPID]
                                 --      ,@CUSTID2 = CUSTID
                                 --FROM   @INVOICE
                                 --WHERE  [TEMPID] = @TEMPID
                                 
                            
                                 --INSERT INTO @TAXES
                                 --       ( 
                                 --        [TAXID]
                                 --       ,TAXCODE
                                 --       ,DESCRIP
                                 --       ,TAXPCT
                                 --       ,FLATTAX
                                 --       ,CHGCATEG
                                 --       ,TAXGROUPID
                                 --       ,SHOPID
                                 --       ,CUSTID
                                 --       ,VENDORID
                                 --       ,TAXINVPT
                                 --       ,TAXINVLB
                                 --       ,TAXINVSRV
                                 --       ,TAXINVFEE
                                 --       ,TAXSUPPLIES
                                 --       ,TAXFLUIDS
                                 --       ,TAXFORREMOTE
                                 --       ,TAXMETHOD
                                 --       )
                                 --       SELECT  [TAXID]
                                 --              ,TAXCODE
                                 --              ,DESCRIP
                                 --              ,TAXPCT
                                 --              ,FLATTAX
                                 --              ,CHGCATEG
                                 --              ,TAXGROUPID
                                 --              ,SHOPID
                                 --              ,CUSTID
                                 --              ,VENDORID
                                 --              ,TAXINVPT
                                 --              ,TAXINVLB
                                 --              ,TAXINVSRV
                                 --              ,TAXINVFEE
                                 --              ,TAXSUPPLIES
                                 --              ,TAXFLUIDS
                                 --              ,TAXFORREMOTE
                                 --              ,TAXMETHOD
                                 --       FROM    [dbo].[TMT_TAXLIST_INVOICE](@SHOPID2, @CUSTID2)                                                                                
                            
                            

                                 --     SET @MINTAXID = NULL
                                 --     SET @MAXTAXID = NULL
                                 --     SELECT  @MINTAXID = ISNULL(MIN([TAXID]), 1)
                                 --     FROM    @TAXES
                                 --     SELECT  @MAXTAXID = [dbo].[TMT_INCREMENT](ISNULL(MAX([TAXID]), 1))
                                 --     FROM    @TAXES                            
                                                      

                                 --    WHILE @MINTAXID < @MAXTAXID 
                                 --          BEGIN                            
                            
                                 --            SELECT @MINTAXID, [TAXID]
                                 --                  ,TAXCODE
                                 --                  ,DESCRIP
                                 --                  ,TAXPCT
                                 --                  ,FLATTAX
                                 --                  ,CHGCATEG
                                 --                  ,TAXGROUPID
                                 --                  ,SHOPID
                                 --                  ,CUSTID
                                 --                  ,VENDORID
                                 --                  ,TAXINVPT
                                 --                  ,TAXINVLB
                                 --                  ,TAXINVSRV
                                 --                  ,TAXINVFEE
                                 --                  ,TAXSUPPLIES
                                 --                  ,TAXFLUIDS
                                 --                  ,TAXFORREMOTE
                                 --                  ,TAXMETHOD
                                 --             FROM    @TAXES
                                 --             WHERE TAXID = @MINTAXID
                                  
                                  
                                                             
                                 --      SET @MINTAXID = dbo.[TMT_INCREMENT](@MINTAXID)
                                 --  END

                                 SELECT @LINETOTAL = SUM(LINETOTAL)
                                 FROM   [dbo].[ORDERLN] AS OL
                                 WHERE  [ORDERID] = @ORDERID2
                                        AND [SECTION] = @SECTION
                                        AND [LINEID] = @LINEID                                                                             


             
                                 SET @TEMPID = NULL
                                 SET @LINETOTAL = NULL
                                 SET @AMTPAID = NULL
                                 SET @SECTION = NULL
                                 SET @ORDERID2 = NULL
                                -- DELETE FROM @TAXES
                                 SET @MININVOICEUPDATEID = dbo.[TMT_INCREMENT](@MININVOICEUPDATEID)
                           END 
                           
                     DELETE FROM @INVOICE
                     WHERE  SECTIONNUM = 0
                     
                     DELETE FROM @INVOICE
                     WHERE  LINETOTAL IS NULL
                            OR LINETOTAL = 0
               END



            INSERT  INTO @INVOICE2
                    ( [ORDERID]
                    ,[SECTION]
                    ,[LINEID]
                    ,[ORDERNUM]
                    ,[ORDERTYPE]
                    ,[CUSTID]
                    ,[CUSTOMERNAME]
                    ,[UNITID]
                    ,[UNITNUMBER]
                    ,[SECTIONNUM]
                    ,[REPREASON]
                    ,[COMPCODE]
                    ,[COMPLAINT]
                    ,[PRIORITY]
                    ,[LINETYPE]
                    ,[LINEDESCRIP]
                    ,[HOURS]
                    ,[PARTNUMBER]
                    ,[QTYRCVD]
                    ,[QTYREQD]
                    ,[CURRENCY]
                    ,[CHGAMT]
                    ,[TAXAMT]
                    ,[LINETOTAL]
                    ,[COMMENTS]
                    ,[COMPDESCRIP]
                    ,[CAUSE]
                    ,[CORRECTION]
                    ,[JOBCODE]
                    ,[AMTPAID]
                    )
                    SELECT DISTINCT
                            [ORDERID]
                           ,[SECTION]
                           ,[LINEID]
                           ,[ORDERNUM]
                           ,[ORDERTYPE]
                           ,[CUSTID]
                           ,[CUSTOMERNAME]
                           ,[UNITID]
                           ,[UNITNUMBER]
                           ,[SECTIONNUM]
                           ,[REPREASON]
                           ,[COMPCODE]
                           ,[COMPLAINT]
                           ,[PRIORITY]
                           ,[LINETYPE]
                           ,[LINEDESCRIP]
                           ,[HOURS]
                           ,[PARTNUMBER]
                           ,[QTYRCVD]
                           ,[QTYREQD]
                           ,[CURRENCY]
                           ,[CHGAMT]
                           ,[TAXAMT]
                           ,[LINETOTAL]
                           ,[COMMENTS]
                           ,[COMPDESCRIP]
                           ,[CAUSE]
                           ,[CORRECTION]
                           ,[JOBCODE]
                           ,[AMTPAID]
                    FROM    @INVOICE          
             
             
            SET NOCOUNT OFF
       
       
       
            SELECT  [TEMPID]
                   ,[ORDERID]
                   ,[SECTION]
                   ,[LINEID]
                   ,[ORDERNUM]
                   ,[ORDERTYPE]
                   ,[CUSTID]
                   ,[CUSTOMERNAME]
                   ,[UNITID]
                   ,[UNITNUMBER]
                   ,[SECTIONNUM]
                   ,[REPREASON]
                   ,[COMPCODE]
                   ,[COMPLAINT]
                   ,[PRIORITY]
                   ,[LINETYPE]
                   ,[LINEDESCRIP]
                   ,[HOURS]
                   ,[PARTNUMBER]
                   ,[QTYRCVD]
                   ,[QTYREQD]
                   ,[CURRENCY]
                   ,[CHGAMT]
                   ,[TAXAMT]
                   ,[LINETOTAL]
                   ,[COMMENTS]
                   ,[COMPDESCRIP]
                   ,[CAUSE]
                   ,[CORRECTION]
                   ,[JOBCODE]
                   ,[AMTPAID]
            FROM    @INVOICE2       
             --SELECT  @TOTALAMT = SUM(LINETOTAL) FROM @INVOICE   
             --SELECT DISTINCT @AMTPAID = [AMTPAID] FROM @INVOICE      
             --SET @BALDUE = @TOTALAMT - @AMTPAID


      END
GO
