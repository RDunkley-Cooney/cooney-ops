/*
EXEC [dbo].[USP_PART_CHARGE_HISTORY_GET] 
EXEC [dbo].[USP_PART_CHARGE_HISTORY_GET] '053',NULL,'SS','STANDARD','N',NULL,'01/01/2012','01/01/2013',NULL
*/

----------------------------------
--- CHANGED 7/22/2015 RS PTS 89891 - @CURRENCY WAS AN INTEGER, CHANGED IT TO VARCHAR
--- CHANGED 7/20/2015 RS PTS 89891 - Fixed the multicurrency issue, using CHGUOM from ORDERLN instead of CURRENCYUOM_ID
--- CHANGED 06/25/2015 RS  PTS 88252 - Fixed Component Description issue
--- CHANGED 04/29/2015 CJB PTS 89891
--- CHANGED 11/14/2013 RS PCR 9250
--- CHANGED 11/13/2013 BP PCR 9250 
--- CHANGED 11/11/2013 BP PCR 9250 
--- CREATED 11/04/2013 BP PCR 9250
--- CHANGED 08/14/2014 RS PCR 9814
----------------------------------
CREATE PROCEDURE [dbo].[USP_PART_CHARGE_HISTORY_GET]
    (
      @GROUPBY VARCHAR(25),
      @COMPCODE VARCHAR(12) = NULL ,
	  @SHOPID VARCHAR(12)=NULL,
      @PARTNUMBER VARCHAR(24) = NULL ,
      @POTYPE VARCHAR(12) = NULL ,
      @VENDORSUPPLIED VARCHAR(1) = NULL ,
      @MFG VARCHAR(12)=NULL,
      @DATESTART DATETIME = NULL ,
      @DATEEND DATETIME = NULL ,
      @USERSID INT = NULL ,
      @CURRENCY VARCHAR(20) = NULL	
    )
AS 
    BEGIN
----------------------------------------------------------------------------
-- PARAMETER SNIFFING FOR REPORT

DECLARE @GROUPBY2 VARCHAR(25),
      @COMPCODE2 VARCHAR(12) ,
	  @SHOPID2 VARCHAR(12),
      @PARTNUMBER2 VARCHAR(24) ,
      @POTYPE2 VARCHAR(12) ,
      @VENDORSUPPLIED2 VARCHAR(1),
      @MFG2 VARCHAR(12),
      @DATESTART2 DATETIME  ,
      @DATEEND2 DATETIME  ,
      @USERSID2 INT 
      
 
   SET @GROUPBY2=@GROUPBY 
   SET @COMPCODE2=@COMPCODE 
	 SET @SHOPID2=@SHOPID
     SET @PARTNUMBER2=@PARTNUMBER 
     SET @POTYPE2=@POTYPE 
     SET @VENDORSUPPLIED2=@VENDORSUPPLIED 
     SET @MFG2=@MFG 
     SET @DATESTART2=@DATESTART
     SET @DATEEND2=@DATEEND 
     SET @USERSID2 =@USERSID 
 
 -----------------------------------------------------------------------------
 
 
        IF @DATEEND IS NOT NULL 
            BEGIN
                SET @DATEEND = DATEADD(D, 1,
                                       DBO.TMT_DATE_REMOVE_TIME(@DATEEND))
            END

--DETERMINE WHICH MODE DATABASE IS IN
        DECLARE @MODE VARCHAR(25)
        SET @MODE = COALESCE(( SELECT   dbo.TMT_GBL_ED(GLBVALUE)
                               FROM     GLOBALS
                               WHERE    dbo.TMT_GBL_ED(GLBKEY) = 'OPMODE'
                             ), 'FLEET SERVICES')

        IF @MODE = 'FLEET SERVICES' 
            BEGIN                             
                SELECT  O.SHOPID ,
						--S.NAME AS SHOPDESCRIP,
                        O.ORDERID,
                        O.ORDERNUM ,
                        PUR.POTYPE ,
                        L.CHGDATE ,
                        L.ITEMID,
                        L.PARTNUMBER ,
                        L.DESCRIP ,
                        L.COMPCODE AS 'COMPONENT',
                        C.DESCRIP AS COMPDESCRIP,
                        --RTRIM(L.COMPCODE) + ': ' + C.DESCRIP 'COMPONENT' ,
                        L.QTYRCVD ,
                        L.CHGAMT ,
                          CASE WHEN (select [dbo].[TMT_GLOBALS_GLBVALUE] ('c','tmt','MULTICURRENC'))='N'
                        THEN L.LINETOTAL ELSE
                        (CASE WHEN L.CHGUOM = @CURRENCY THEN L.LINETOTAL ELSE OLC.LINETOTAL END) END AS  LINETOTAL ,--89891
                        L.VENDORLINE 'VENDORPART',
                        L.MFGCODE,M.DESCRIP AS MFGDESCRIP,
                        CASE @GROUPBY WHEN 'Component' THEN RTRIM(L.COMPCODE)
                        WHEN 'Part Number' THEN RTRIM(L.PARTNUMBER)
                        WHEN 'Shop' THEN RTRIM(O.SHOPID) END GROUPBY,
                          CASE @GROUPBY WHEN 'Component' THEN RTRIM(C.DESCRIP)
                        WHEN 'Part Number' THEN RTRIM(L.DESCRIP)
                        WHEN 'Shop' THEN RTRIM(S.NAME) END GROUPBYDESCRIP
                        
                FROM    ORDERS O WITH ( NOLOCK )
                        LEFT JOIN ORDERLN L WITH ( NOLOCK ) ON O.ORDERID = L.ORDERID
                        LEFT JOIN CMPONENT C WITH ( NOLOCK ) ON L.COMPCODE = C.CODE
                        LEFT JOIN PURORDER PUR WITH ( NOLOCK ) ON PUR.ORDERID = O.ORDERID
                        LEFT JOIN SHOP S WITH (NOLOCK) ON S.SHOPID=O.SHOPID
                        LEFT JOIN MFGCODES M WITH (NOLOCK) ON M.CODE=L.MFGCODE
						LEFT JOIN DBO.ORDERLNCURRENCY OLC WITH (NOLOCK) 
						ON OLC.ORDERID=L.ORDERID AND OLC.SECTION=L.SECTION AND OLC.LINEID=L.LINEID
						AND OLC.CURRENCYUOM_ID = (SELECT UOM_ID FROM dbo.UOM WHERE CATEGORY = 'CURRENCY' AND UOMID = @CURRENCY)                       
                WHERE   ( L.CHGDATE >= @DATESTART2
                          OR @DATESTART2 IS NULL
                        )
                        AND ( L.CHGDATE < @DATEEND2
                              OR @DATEEND2 IS NULL
                            )
                        AND ( L.COMPCODE LIKE ( @COMPCODE2 + '%' )
                              OR @COMPCODE2 IS NULL
                            )
                        AND O.[STATUS] = 'CLOSED'
                        AND L.LINESTATUS = 'CLOSED'
                        AND L.LINETYPE = 'PART'
                        AND L.QTYRCVD <> 0
                        AND O.ORDERTYPE = 'PURCHASE'
                        AND ( L.PARTNUMBER = @PARTNUMBER2
                              OR @PARTNUMBER2 IS NULL
                            )
                        AND (O.SHOPID=@SHOPID2
                            OR @SHOPID2 IS NULL
                            )
                        AND ( PUR.POTYPE = @POTYPE2
                              OR @POTYPE2 IS NULL
                            )
                        AND ( L.VENDORLINE = @VENDORSUPPLIED2
                              OR @VENDORSUPPLIED2 IS NULL
                            )
                        AND (L.MFGCODE=@MFG2
                        OR @MFG2 IS NULL
                        )
                ORDER BY O.SHOPID ,
                        O.ORDERNUM ,
                        L.PARTNUMBER ,
                        L.CHGDATE
            END

        IF @MODE = 'DEALER' 
            BEGIN
				--DETERMINE DEALERID
                DECLARE @DEALERID INT
                SET @DEALERID = DBO.TMT_USER_DEALER(@USERSID2)


                SELECT  O.SHOPID ,
						--S.NAME AS SHOPDESCRIP,
						O.ORDERID,
                        O.ORDERNUM ,
                        PUR.POTYPE ,
                        L.CHGDATE ,
                        L.ITEMID,
                        L.PARTNUMBER ,
                        L.DESCRIP ,
                        L.COMPCODE AS 'COMPONENT',
                        C.DESCRIP AS COMPDESCRIP,
                        --RTRIM(L.COMPCODE) + ': ' + C.DESCRIP 'COMPONENT' ,
                        L.QTYRCVD ,
                        L.CHGAMT ,
                        CASE WHEN (select [dbo].[TMT_GLOBALS_GLBVALUE] ('c','tmt','MULTICURRENC'))='N'
                        THEN L.LINETOTAL ELSE
                        (CASE WHEN L.CHGUOM = @CURRENCY THEN L.LINETOTAL ELSE OLC.LINETOTAL END) END AS  LINETOTAL ,--89891
                        L.VENDORLINE 'VENDORPART',
                        L.MFGCODE,
                        M.DESCRIP AS MFGDESCRIP,
                        L.MFGCODE,M.DESCRIP AS MFGDESCRIP,
                        CASE @GROUPBY WHEN 'Component' THEN RTRIM(L.COMPCODE)
                        WHEN 'Part Number' THEN RTRIM(L.PARTNUMBER)
                        WHEN 'Shop' THEN RTRIM(O.SHOPID) END GROUPBY,
                          CASE @GROUPBY WHEN 'Component' THEN RTRIM(C.DESCRIP)
                        WHEN 'Part Number' THEN RTRIM(L.DESCRIP)
                        WHEN 'Shop' THEN RTRIM(S.NAME) END GROUPBYDESCRIP
                FROM    ORDERS O WITH ( NOLOCK )
                        LEFT JOIN ORDERLN L WITH ( NOLOCK ) ON O.ORDERID = L.ORDERID
                        LEFT JOIN CMPONENT C WITH ( NOLOCK ) ON L.COMPCODE = C.CODE
                        LEFT JOIN PURORDER PUR WITH ( NOLOCK ) ON PUR.ORDERID = O.ORDERID
                        INNER JOIN ( SELECT SH.SHOPID ,
                                            DS.STARTDATE ,
                                            DS.ENDDATE
                                     FROM   DEALERSHOP DS ( NOLOCK )
                                            INNER JOIN SHOP SH ( NOLOCK ) ON SH.SHOP_ID = DS.SHOP_ID
                                                              AND DS.DEALERID = @DEALERID
                                   ) V1 ON V1.SHOPID = O.SHOPID
                                           AND V1.STARTDATE <= O.OPENED
                                           AND ( V1.ENDDATE IS NULL
                                                 OR V1.ENDDATE > O.OPENED
                                               )
                        LEFT JOIN SHOP S WITH (NOLOCK) ON S.SHOPID=O.SHOPID
                        LEFT JOIN MFGCODES M WITH (NOLOCK) ON M.CODE=L.MFGCODE
                        LEFT JOIN DBO.ORDERLNCURRENCY OLC WITH (NOLOCK) 
						ON OLC.ORDERID=L.ORDERID AND OLC.SECTION=L.SECTION AND OLC.LINEID=L.LINEID
						AND OLC.CURRENCYUOM_ID = (SELECT UOM_ID FROM dbo.UOM WHERE CATEGORY = 'CURRENCY' AND UOMID = @CURRENCY)

                WHERE   ( L.CHGDATE >= @DATESTART2
                          OR @DATESTART2 IS NULL
                        )
                        AND ( L.CHGDATE < @DATEEND2
                              OR @DATEEND2 IS NULL
                            )
                        AND ( L.COMPCODE LIKE ( @COMPCODE2 + '%' )
                              OR @COMPCODE2 IS NULL
                            )
                        AND O.[STATUS] = 'CLOSED'
                        AND L.LINESTATUS = 'CLOSED'
                        AND L.LINETYPE = 'PART'
                        AND L.QTYRCVD <> 0
                        AND O.ORDERTYPE = 'PURCHASE'
                        AND ( L.PARTNUMBER = @PARTNUMBER2
                              OR @PARTNUMBER2 IS NULL
                            )
                         AND (O.SHOPID=@SHOPID2
                            OR @SHOPID2 IS NULL
                            )
                        AND ( PUR.POTYPE = @POTYPE2
                              OR @POTYPE2 IS NULL
                            )
                        AND ( L.VENDORLINE = @VENDORSUPPLIED2
                              OR @VENDORSUPPLIED2 IS NULL
                            )
                          AND (L.MFGCODE=@MFG2
                              OR @MFG2 IS NULL
                        )
                ORDER BY O.SHOPID ,
                        O.ORDERNUM ,
                        L.PARTNUMBER ,
                        L.CHGDATE
                                     
            END

    END
GO
