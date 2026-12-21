----------------------------------
--- CREATED 09/20/2013 BP PCR ?
--- MODIFIED 10/24/2013 RS PCR 9241
--- MODIFIED 01/08/2014 BP PCR 9241 PHYSHOPLOCATION PARAMS FIX
--- MODIFIED 01/10/2014 RS PCR 9241 
--- MODIFIED 01/15/2014 BP PCR 9241 multidealer
--- MODIFIED 01/20/2014 BP PCR 9241 *merged branched code
--- MODIFIED 04/09/2014 BP PCR 9241 *date param bug fix
--- CHANGED 07/01/2014 RA PCR 9683 - REMOVED TMT_CUSTOMERNAME RA
--- Changed 06/26/2015 RS PTS 89972 - Added Multi Currency
--- Changed 06/26/2015 RS PTS 89972 - Changed the join for Multi Currency and added a condition to chose the query based on the currency status of the company 
										-- AND also added diescrioptions of shop, Activity, Vendor Department, UnitType and Division to the SP
----------------------------------
/*
EXEC [dbo].[USP_ORDERS_FUELTICKET_INQUIRIES_GET] @DATEOPENEDFROM= '2010-05-01 00:00:00.000',@DATEOPENEDTO='2010-05-01 00:00:00.000'
*/

CREATE PROCEDURE [dbo].[USP_ORDERS_FUELTICKET_INQUIRIES_GET]
		(
			--@STATUS VARCHAR(MAX) = NULL , --MULTISELECT
			@SHOPID VARCHAR(MAX) = NULL , --MULTISELECT 
      --@CHARGECATEGORY VARCHAR(12) = NULL ,
      --@LINETYPE VARCHAR(MAX) = NULL , --MULTISELECT
      --@EMPLOYEEID VARCHAR(12) = NULL ,
			@VENDORID VARCHAR(12) = NULL ,
			@UNITID VARCHAR(24) = NULL ,
			@PARTNUMBER VARCHAR(24) = NULL ,
			@COMPONENT VARCHAR(12) = NULL ,
			@ORDERCUSTOMER VARCHAR(12) = NULL ,
			@DATEOPENEDFROM DATETIME = NULL ,
			@DATEOPENEDTO DATETIME = NULL ,
			@DATECLOSEDFROM DATETIME = NULL ,
			@DATECLOSEDTO DATETIME = NULL ,
			@TICKETTYPE VARCHAR(12) = NULL ,
			@BATCHID INT = NULL ,
			@FUELTYPE VARCHAR(12) = NULL ,
			@COSTCENTER VARCHAR(12) = NULL ,
			@MAKE VARCHAR(12) = NULL ,
			@UNITSTATUS VARCHAR(12) = NULL ,
			@DOMICILESHOPID VARCHAR(12) = NULL ,
			@DIVISION VARCHAR(12) = NULL ,
			@UNITTYPE VARCHAR(12) = NULL ,
			@DEPARTMENT VARCHAR(12) = NULL ,
			@ACTIVITY VARCHAR(12) = NULL ,
			@UNITCUSTID INT = NULL ,
			@UNITFLEETID INT = NULL ,
			@MODEL VARCHAR(12) = NULL ,
			@MODELYEAR SMALLINT = NULL ,
			@UNITUSERFLD1 VARCHAR(12) = NULL ,
			@UNITUSERFLD2 VARCHAR(12) = NULL ,
			@UNITUSERFLD3 VARCHAR(12) = NULL ,
			@UNITUSERFLD4 VARCHAR(12) = NULL ,
			@UNITUSERFLD5 VARCHAR(12) = NULL ,
			@UNITUSERFLD6 VARCHAR(12) = NULL ,
			@UNITUSERFLD7 VARCHAR(12) = NULL ,
			@UNITUSERFLD8 VARCHAR(12) = NULL ,
			@PHYSICALLOCATION VARCHAR(12) = NULL ,
			@PHYSICALSHOPLOCATION VARCHAR(12) = NULL ,
			@USERSID INT = NULL ,
			@CURRENCY VARCHAR(12) = NULL   --89972   
			  
    )
AS 
		BEGIN

--DETERMINE WHICH MODE DATABASE IS IN
				DECLARE	@MODE VARCHAR(25)
				SET @MODE = COALESCE(( SELECT		dbo.TMT_GBL_ED(GLBVALUE)
															 FROM			GLOBALS
															 WHERE		dbo.TMT_GBL_ED(GLBKEY) = 'OPMODE'
														 ), 'FLEET SERVICES')

--INIT MULTI SELECT PARAMS
        --SET @STATUS = ',' + ISNULL(@STATUS, '') + ',' 
				SET @SHOPID = ',' + ISNULL(@SHOPID, '') + ',' 
        --SET @LINETYPE = ',' + ISNULL(@LINETYPE, '') + ',' 


--DATETIME HANDLING
				DECLARE	@NOW DATETIME
				SET @NOW = GETDATE()
				SET @DATEOPENEDTO = DATEADD(D, 1,
																		DBO.TMT_DATE_REMOVE_TIME(@DATEOPENEDTO))
				SET @DATECLOSEDTO = DATEADD(D, 1,
																		DBO.TMT_DATE_REMOVE_TIME(@DATECLOSEDTO))
		IF (select [dbo].[TMT_GLOBALS_GLBVALUE] ('c','tmt','MULTICURRENC'))='Y'  --89972
		  BEGIN
				IF @MODE = 'FLEET SERVICES' 
						BEGIN         
								SELECT	O.ORDERID ,
												O.ORDERTYPE ,
												O.ORDERNUM ,
												F.TICKETTYPE ,
												O.SHOPID ,
												U.UNITNUMBER ,
												U.DESCRIP AS UNITDESCRIP ,
												O.OPENED ,
												O.VENDOR ,
												L.ADDITTYPE ,
												L.QTYREQD ,
												L.PARTNUMBER ,
												SUM((CASE WHEN L.CHGUOM= @CURRENCY THEN L.LINETOTAL ELSE OLC.LINETOTAL END)) AS LINETOTAL ,--PTS 89972 Gets LineTotal based on the currency chosen
												
												F.TRIPNUM ,
												F.TICKETNUM ,
												O.BATCHID ,
												O.UNITID ,
												U.COSTCTCODE ,
												U.MAKE ,
												U.STATUS AS UNITSTATUS ,
												U.DOMICILE ,
												U.DIVISIONCD ,
												U.TYPE ,
												U.DEPTCODE ,
												U.ACTIVCODE ,
												U.FLEETID ,
												U.MODEL ,
												U.MODELYEAR ,
												U.UNITUSERFLD1 ,
												U.UNITUSERFLD2 ,
												U.UNITUSERFLD3 ,
												U.UNITUSERFLD4 ,
												U.UNITUSERFLD5 ,
												U.UNITUSERFLD6 ,
												U.UNITUSERFLD7 ,
												U.UNITUSERFLD8 ,
												U.PHYLOCATION ,
												U.PHYSHOPLOCATION ,
												CU2.CUSTOMERNAME AS UNITCUSTOMERNAME, --[dbo].TMT_CUSTOMERNAME(U.CUSTID) AS UNITCUSTOMERNAME
												RTRIM(S.NAME) AS SHOPDESCRIP,
												dbo.TMT_TRIM(GRPDCT.DESCRIP) AS [COSTCTDESCRIP],
												dbo.TMT_TRIM(GRPDC.DESCRIP) AS [DEPTDESCRIP],
												dbo.TMT_TRIM(GRPDV.DESCRIP) AS [DIVISIONDESCRIP],
												dbo.TMT_TRIM(TMTACT.DESCRIP) AS [ACTIVDESCRIP],
												dbo.TMT_TRIM(TMTUT.DESCRIP) AS [TYPEDESCRIP], 
												RTRIM(V.NAME) AS VENDORDESCRIP
												
								FROM		ORDERS O ( NOLOCK )
												JOIN FUELORDER F ( NOLOCK ) ON F.ORDERID = O.ORDERID
												LEFT OUTER JOIN ORDERLN L ( NOLOCK ) ON L.ORDERID = O.ORDERID
												LEFT JOIN DBO.ORDERLNCURRENCY OLC WITH (NOLOCK) 
												ON OLC.ORDERID=L.ORDERID AND OLC.SECTION=L.SECTION 
												AND OLC.LINEID=L.LINEID AND OLC.CURRENCYUOM_ID = (SELECT UOM_ID FROM dbo.UOM WHERE CATEGORY = 'CURRENCY' AND UOMID = @CURRENCY)

												LEFT OUTER JOIN UNITS U ( NOLOCK ) ON U.UNITID = O.UNITID
												LEFT OUTER JOIN CUSTOMERS CU ( NOLOCK ) ON CU.CUSTID = O.CUSTID
												LEFT OUTER JOIN CUSTOMERS CU2 ( NOLOCK ) ON CU2.CUSTID = U.CUSTID
												LEFT JOIN SHOP S WITH (NOLOCK) ON S.SHOPID = O.SHOPID 
												LEFT JOIN dbo.GRPCODES GRPDCT WITH (NOLOCK) ON GRPDCT.CODE = U.COSTCTCODE 
															AND GRPDCT.CODEKEY = 'COSTCENTER' 
												LEFT JOIN dbo.GRPCODES GRPDC WITH (NOLOCK) ON GRPDC.CODE = U.DEPTCODE 
															AND GRPDC.CODEKEY = 'DEPT' 
												LEFT JOIN dbo.GRPCODES GRPDV WITH (NOLOCK) ON GRPDV.CODE = U.DIVISIONCD
															AND GRPDV.CODEKEY = 'DIVISION' 
												LEFT JOIN dbo.TMTCODES TMTACT WITH (NOLOCK) ON TMTACT.CODEKEY = 'ACTIVITY' 
															AND TMTACT.CODE = U.ACTIVCODE 
												LEFT JOIN dbo.TMTCODES TMTUT WITH (NOLOCK) ON TMTUT.CODEKEY = 'UNITTYPE' 
															AND TMTUT.CODE = U.[TYPE] 
												LEFT JOIN VENDORS V ON V.VENDORID = O. VENDOR
								WHERE		O.ORDERTYPE = 'FUEL TICKET'
                        /*AND ( @STATUS = ',,'
                              OR CHARINDEX(',' + RTRIM(O.[STATUS]) + ',',
                                           @STATUS) > 0
                            )*/
												AND ( @SHOPID = ',,'
															OR CHARINDEX(',' + RTRIM(O.SHOPID) + ',',
																					 @SHOPID) > 0
														)
                        /*AND ( L.CHGCATEG = @CHARGECATEGORY
                              OR @CHARGECATEGORY IS NULL
                            )
                        AND ( @LINETYPE = ',,'
                              OR CHARINDEX(',' + RTRIM(L.LINETYPE) + ',',
                                           @LINETYPE) > 0
                            )
                        AND ( L.MECHANIC = @EMPLOYEEID
                              OR @EMPLOYEEID IS NULL
                            )*/
												AND ( O.VENDOR = @VENDORID
															OR @VENDORID IS NULL
														)
												AND ( U.UNITID = @UNITID
															OR @UNITID IS NULL
														)
												AND ( O.BATCHID = @BATCHID
															OR @BATCHID IS NULL
														)
												AND ( L.PARTNUMBER = @PARTNUMBER
															OR @PARTNUMBER IS NULL
														)
												AND ( L.COMPCODE LIKE ( '%' + @COMPONENT + '%' )
															OR @COMPONENT IS NULL
														)
												AND ( CU.CUSTOMERNAME = @ORDERCUSTOMER
															OR @ORDERCUSTOMER IS NULL
														)
												AND ( O.OPENED >= @DATEOPENEDFROM
															OR @DATEOPENEDFROM IS NULL
														)
												AND ( O.OPENED < @DATEOPENEDTO
															OR @DATEOPENEDTO IS NULL
														)
												AND ( O.CLOSED >= @DATECLOSEDFROM
															OR @DATECLOSEDFROM IS NULL
														)
												AND ( O.CLOSED < @DATECLOSEDTO
															OR @DATECLOSEDTO IS NULL
														)
												AND ( F.TICKETTYPE = @TICKETTYPE
															OR @TICKETTYPE IS NULL
														)
												AND ( L.ADDITTYPE = @FUELTYPE
															OR @FUELTYPE IS NULL
														)
												AND ( U.COSTCTCODE = @COSTCENTER
															OR @COSTCENTER IS NULL
														)
												AND ( U.MAKE = @MAKE
															OR @MAKE IS NULL
														)
												AND ( U.[STATUS] = @UNITSTATUS
															OR @UNITSTATUS IS NULL
														)
												AND ( U.DOMICILE = @DOMICILESHOPID
															OR @DOMICILESHOPID IS NULL
														)
												AND ( U.DIVISIONCD = @DIVISION
															OR @DIVISION IS NULL
														)
												AND ( U.[TYPE] = @UNITTYPE
															OR @UNITTYPE IS NULL
														)
												AND ( U.DEPTCODE = @DEPARTMENT
															OR @DEPARTMENT IS NULL
														)
												AND ( U.ACTIVCODE = @ACTIVITY
															OR @ACTIVITY IS NULL
														)
												AND ( U.CUSTID = @UNITCUSTID
															OR @UNITCUSTID IS NULL
														)
												AND ( U.FLEETID = @UNITFLEETID
															OR @UNITFLEETID IS NULL
														)
												AND ( U.MODEL = @MODEL
															OR @MODEL IS NULL
														)
												AND ( U.MODELYEAR = @MODELYEAR
															OR @MODELYEAR IS NULL
														)
												AND ( U.UNITUSERFLD1 = @UNITUSERFLD1
															OR @UNITUSERFLD1 IS NULL
														)
												AND ( U.UNITUSERFLD2 = @UNITUSERFLD2
															OR @UNITUSERFLD2 IS NULL
														)
												AND ( U.UNITUSERFLD3 = @UNITUSERFLD3
															OR @UNITUSERFLD3 IS NULL
														)
												AND ( U.UNITUSERFLD4 = @UNITUSERFLD4
															OR @UNITUSERFLD4 IS NULL
														)
												AND ( U.UNITUSERFLD5 = @UNITUSERFLD5
															OR @UNITUSERFLD5 IS NULL
														)
												AND ( U.UNITUSERFLD6 = @UNITUSERFLD6
															OR @UNITUSERFLD6 IS NULL
														)
												AND ( U.UNITUSERFLD7 = @UNITUSERFLD7
															OR @UNITUSERFLD7 IS NULL
														)
												AND ( U.UNITUSERFLD8 = @UNITUSERFLD8
															OR @UNITUSERFLD8 IS NULL
														)
												AND ( U.PHYLOCATION = @PHYSICALLOCATION
															OR @PHYSICALLOCATION IS NULL
														)
												AND ( U.PHYSHOPLOCATION = @PHYSICALSHOPLOCATION
															OR @PHYSICALSHOPLOCATION IS NULL
														)
								GROUP BY O.ORDERID ,
												O.ORDERTYPE ,
												O.ORDERNUM ,
												F.TICKETTYPE ,
												O.SHOPID ,
												U.UNITNUMBER ,
												U.DESCRIP ,
												O.OPENED ,
												O.VENDOR ,
												L.ADDITTYPE ,
												L.QTYREQD ,
												L.PARTNUMBER ,
												F.TRIPNUM ,
												F.TICKETNUM ,
												O.BATCHID ,
												O.UNITID ,
												U.COSTCTCODE ,
												U.MAKE ,
												U.STATUS ,
												U.DOMICILE ,
												U.DIVISIONCD ,
												U.TYPE ,
												U.DEPTCODE ,
												U.ACTIVCODE ,
												U.CUSTID ,
												U.FLEETID ,
												U.MODEL ,
												U.MODELYEAR ,
												U.UNITUSERFLD1 ,
												U.UNITUSERFLD2 ,
												U.UNITUSERFLD3 ,
												U.UNITUSERFLD4 ,
												U.UNITUSERFLD5 ,
												U.UNITUSERFLD6 ,
												U.UNITUSERFLD7 ,
												U.UNITUSERFLD8 ,
												U.PHYLOCATION ,
												U.PHYSHOPLOCATION ,
												CU2.CUSTOMERNAME,
												S.NAME ,
												GRPDCT.DESCRIP ,
												GRPDC.DESCRIP ,
												GRPDV.DESCRIP ,
												TMTACT.DESCRIP,
												TMTUT.DESCRIP , 
												V.NAME
								ORDER BY O.ORDERNUM ,
												O.SHOPID
						END

				IF @MODE = 'DEALER' 
						BEGIN
				--DETERMINE DEALERSHOP
								DECLARE	@FILTEREDDEALERSHOP TABLE
										(
											DEALERID INT ,
											SHOPID VARCHAR(12) ,
											SHOP_ID INT
										)
                    
								INSERT	INTO @FILTEREDDEALERSHOP
												( DEALERID ,
													SHOPID ,
													SHOP_ID
                        )
												SELECT	DEALERID ,
																SHOPID ,
																SHOP_ID
												FROM		dbo.TMT_USER_DEALERSHOP(@USERSID, @NOW)

								SELECT	O.ORDERID ,
												O.ORDERTYPE ,
												O.ORDERNUM ,
												F.TICKETTYPE ,
												O.SHOPID ,
												U.UNITNUMBER ,
												U.DESCRIP AS UNITDESCRIP ,
												O.OPENED ,
												O.VENDOR ,
												L.ADDITTYPE ,
												L.QTYREQD ,
												L.PARTNUMBER ,
												SUM((CASE WHEN L.CHGUOM = @CURRENCY THEN L.LINETOTAL ELSE OLC.LINETOTAL END)) AS LINETOTAL ,--PTS 89972 gets LineTotal based on the currency chosen
												F.TRIPNUM ,
												F.TICKETNUM ,
												O.BATCHID ,
												O.UNITID ,
												U.COSTCTCODE ,
												U.MAKE ,
												U.STATUS AS UNITSTATUS ,
												U.DOMICILE ,
												U.DIVISIONCD ,
												U.TYPE ,
												U.DEPTCODE ,
												U.ACTIVCODE ,
												U.FLEETID ,
												U.MODEL ,
												U.MODELYEAR ,
												U.UNITUSERFLD1 ,
												U.UNITUSERFLD2 ,
												U.UNITUSERFLD3 ,
												U.UNITUSERFLD4 ,
												U.UNITUSERFLD5 ,
												U.UNITUSERFLD6 ,
												U.UNITUSERFLD7 ,
												U.UNITUSERFLD8 ,
												U.PHYLOCATION ,
												U.PHYSHOPLOCATION ,
												CU2.CUSTOMERNAME AS UNITCUSTOMERNAME, --[dbo].TMT_CUSTOMERNAME(U.CUSTID) AS UNITCUSTOMERNAME
												RTRIM(S.NAME) AS SHOPDESCRIP,
												dbo.TMT_TRIM(GRPDCT.DESCRIP) AS [COSTCTDESCRIP],
												dbo.TMT_TRIM(GRPDC.DESCRIP) AS [DEPTDESCRIP],
												dbo.TMT_TRIM(GRPDV.DESCRIP) AS [DIVISIONDESCRIP],
												dbo.TMT_TRIM(TMTACT.DESCRIP) AS [ACTIVDESCRIP],
												dbo.TMT_TRIM(TMTUT.DESCRIP) AS [TYPEDESCRIP], 
												RTRIM(V.NAME) AS VENDORDESCRIP
								FROM		ORDERS O ( NOLOCK )
												JOIN FUELORDER F ( NOLOCK ) ON F.ORDERID = O.ORDERID
												LEFT OUTER JOIN ORDERLN L ( NOLOCK ) ON L.ORDERID = O.ORDERID
												LEFT JOIN DBO.ORDERLNCURRENCY OLC WITH (NOLOCK) 
												ON OLC.ORDERID=L.ORDERID AND OLC.SECTION=L.SECTION 
												AND OLC.LINEID=L.LINEID AND OLC.CURRENCYUOM_ID = (SELECT UOM_ID FROM dbo.UOM WHERE CATEGORY = 'CURRENCY' AND UOMID = @CURRENCY)

												LEFT OUTER JOIN UNITS U ( NOLOCK ) ON U.UNITID = O.UNITID
												LEFT OUTER JOIN CUSTOMERS CU ( NOLOCK ) ON CU.CUSTID = O.CUSTID
												LEFT OUTER JOIN CUSTOMERS CU2 ( NOLOCK ) ON CU2.CUSTID = U.CUSTID
												INNER JOIN SHOP S ( NOLOCK ) ON S.SHOPID = O.SHOPID
												INNER JOIN dbo.DEALERSHOP DS ( NOLOCK ) ON DS.SHOP_ID = S.SHOP_ID
																															AND DS.STARTDATE <= O.OPENED
																															AND COALESCE(DS.ENDDATE,
																															O.OPENED) >= O.OPENED
												INNER JOIN @FILTEREDDEALERSHOP FDS ON FDS.SHOP_ID = DS.SHOP_ID
																															AND FDS.DEALERID = DS.DEALERID
												
												LEFT JOIN dbo.GRPCODES GRPDCT WITH (NOLOCK) ON GRPDCT.CODE = U.COSTCTCODE 
															AND GRPDCT.CODEKEY = 'COSTCENTER' 
												LEFT JOIN dbo.GRPCODES GRPDC WITH (NOLOCK) ON GRPDC.CODE = U.DEPTCODE 
															AND GRPDC.CODEKEY = 'DEPT' 
												LEFT JOIN dbo.GRPCODES GRPDV WITH (NOLOCK) ON GRPDV.CODE = U.DIVISIONCD
															AND GRPDV.CODEKEY = 'DIVISION' 
												LEFT JOIN dbo.TMTCODES TMTACT WITH (NOLOCK) ON TMTACT.CODEKEY = 'ACTIVITY' 
															AND TMTACT.CODE = U.ACTIVCODE 
												LEFT JOIN dbo.TMTCODES TMTUT WITH (NOLOCK) ON TMTUT.CODEKEY = 'UNITTYPE' 
															AND TMTUT.CODE = U.[TYPE] 
												LEFT JOIN VENDORS V ON V.VENDORID = O. VENDOR																			
								WHERE		O.ORDERTYPE = 'FUEL TICKET'
                        /*AND ( @STATUS = ',,'
                              OR CHARINDEX(',' + RTRIM(O.[STATUS]) + ',',
                                           @STATUS) > 0
                            )*/
												AND ( @SHOPID = ',,'
															OR CHARINDEX(',' + RTRIM(O.SHOPID) + ',',
																					 @SHOPID) > 0
														)
                        /*AND ( L.CHGCATEG = @CHARGECATEGORY
                              OR @CHARGECATEGORY IS NULL
                            )
                        AND ( @LINETYPE = ',,'
                              OR CHARINDEX(',' + RTRIM(L.LINETYPE) + ',',
                                           @LINETYPE) > 0
                            )
                        AND ( L.MECHANIC = @EMPLOYEEID
                              OR @EMPLOYEEID IS NULL
                            )*/
												AND ( O.VENDOR = @VENDORID
															OR @VENDORID IS NULL
														)
												AND ( U.UNITID = @UNITID
															OR @UNITID IS NULL
														)
												AND ( L.PARTNUMBER = @PARTNUMBER
															OR @PARTNUMBER IS NULL
														)
												AND ( L.COMPCODE LIKE ( '%' + @COMPONENT + '%' )
															OR @COMPONENT IS NULL
														)
												AND ( CU.CUSTOMERNAME = @ORDERCUSTOMER
															OR @ORDERCUSTOMER IS NULL
														)
												AND ( O.OPENED >= @DATEOPENEDFROM
															OR @DATEOPENEDFROM IS NULL
														)
												AND ( O.OPENED < @DATEOPENEDTO
															OR @DATEOPENEDTO IS NULL
														)
												AND ( O.CLOSED >= @DATECLOSEDFROM
															OR @DATECLOSEDFROM IS NULL
														)
												AND ( O.CLOSED < @DATECLOSEDTO
															OR @DATECLOSEDTO IS NULL
														)
												AND ( F.TICKETTYPE = @TICKETTYPE
															OR @TICKETTYPE IS NULL
														)
												AND ( L.ADDITTYPE = @FUELTYPE
															OR @FUELTYPE IS NULL
														)
												AND ( U.COSTCTCODE = @COSTCENTER
															OR @COSTCENTER IS NULL
														)
												AND ( U.MAKE = @MAKE
															OR @MAKE IS NULL
														)
												AND ( U.[STATUS] = @UNITSTATUS
															OR @UNITSTATUS IS NULL
														)
												AND ( U.DOMICILE = @DOMICILESHOPID
															OR @DOMICILESHOPID IS NULL
														)
												AND ( U.DIVISIONCD = @DIVISION
															OR @DIVISION IS NULL
														)
												AND ( U.[TYPE] = @UNITTYPE
															OR @UNITTYPE IS NULL
														)
												AND ( U.DEPTCODE = @DEPARTMENT
															OR @DEPARTMENT IS NULL
														)
												AND ( U.ACTIVCODE = @ACTIVITY
															OR @ACTIVITY IS NULL
														)
												AND ( U.CUSTID = @UNITCUSTID
															OR @UNITCUSTID IS NULL
														)
												AND ( U.FLEETID = @UNITFLEETID
															OR @UNITFLEETID IS NULL
														)
												AND ( U.MODEL = @MODEL
															OR @MODEL IS NULL
														)
												AND ( U.MODELYEAR = @MODELYEAR
															OR @MODELYEAR IS NULL
														)
												AND ( U.UNITUSERFLD1 = @UNITUSERFLD1
															OR @UNITUSERFLD1 IS NULL
														)
												AND ( U.UNITUSERFLD2 = @UNITUSERFLD2
															OR @UNITUSERFLD2 IS NULL
														)
												AND ( U.UNITUSERFLD3 = @UNITUSERFLD3
															OR @UNITUSERFLD3 IS NULL
														)
												AND ( U.UNITUSERFLD4 = @UNITUSERFLD4
															OR @UNITUSERFLD4 IS NULL
														)
												AND ( U.UNITUSERFLD5 = @UNITUSERFLD5
															OR @UNITUSERFLD5 IS NULL
														)
												AND ( U.UNITUSERFLD6 = @UNITUSERFLD6
															OR @UNITUSERFLD6 IS NULL
														)
												AND ( U.UNITUSERFLD7 = @UNITUSERFLD7
															OR @UNITUSERFLD7 IS NULL
														)
												AND ( U.UNITUSERFLD8 = @UNITUSERFLD8
															OR @UNITUSERFLD8 IS NULL
														)
												AND ( U.PHYLOCATION = @PHYSICALLOCATION
															OR @PHYSICALLOCATION IS NULL
														)
												AND ( U.PHYSHOPLOCATION = @PHYSICALSHOPLOCATION
															OR @PHYSICALSHOPLOCATION IS NULL
														)
								GROUP BY O.ORDERID ,
												O.ORDERTYPE ,
												O.ORDERNUM ,
												F.TICKETTYPE ,
												O.SHOPID ,
												U.UNITNUMBER ,
												U.DESCRIP ,
												O.OPENED ,
												O.VENDOR ,
												L.ADDITTYPE ,
												L.QTYREQD ,
												L.PARTNUMBER ,
												F.TRIPNUM ,
												F.TICKETNUM ,
												O.BATCHID ,
												O.UNITID ,
												U.COSTCTCODE ,
												U.MAKE ,
												U.STATUS ,
												U.DOMICILE ,
												U.DIVISIONCD ,
												U.TYPE ,
												U.DEPTCODE ,
												U.ACTIVCODE ,
												U.CUSTID ,
												U.FLEETID ,
												U.MODEL ,
												U.MODELYEAR ,
												U.UNITUSERFLD1 ,
												U.UNITUSERFLD2 ,
												U.UNITUSERFLD3 ,
												U.UNITUSERFLD4 ,
												U.UNITUSERFLD5 ,
												U.UNITUSERFLD6 ,
												U.UNITUSERFLD7 ,
												U.UNITUSERFLD8 ,
												U.PHYLOCATION ,
												U.PHYSHOPLOCATION ,
												CU2.CUSTOMERNAME,
												S.NAME ,
												GRPDCT.DESCRIP ,
												GRPDC.DESCRIP ,
												GRPDV.DESCRIP ,
												TMTACT.DESCRIP,
												TMTUT.DESCRIP , 
												V.NAME
								ORDER BY O.ORDERNUM ,
												O.SHOPID                                      
						END
   END
   
   IF (select [dbo].[TMT_GLOBALS_GLBVALUE] ('c','tmt','MULTICURRENC'))='N'  --89972
      BEGIN
				IF @MODE = 'FLEET SERVICES' 
						BEGIN         
								SELECT	O.ORDERID ,
												O.ORDERTYPE ,
												O.ORDERNUM ,
												F.TICKETTYPE ,
												O.SHOPID ,
												U.UNITNUMBER ,
												U.DESCRIP AS UNITDESCRIP ,
												O.OPENED ,
												O.VENDOR ,
												L.ADDITTYPE ,
												L.QTYREQD ,
												L.PARTNUMBER ,
												SUM(L.LINETOTAL) AS LINETOTAL ,--PTS 89972 Gets LineTotal based on the currency chosen
												
												F.TRIPNUM ,
												F.TICKETNUM ,
												O.BATCHID ,
												O.UNITID ,
												U.COSTCTCODE ,
												U.MAKE ,
												U.STATUS AS UNITSTATUS ,
												U.DOMICILE ,
												U.DIVISIONCD ,
												U.TYPE ,
												U.DEPTCODE ,
												U.ACTIVCODE ,
												U.FLEETID ,
												U.MODEL ,
												U.MODELYEAR ,
												U.UNITUSERFLD1 ,
												U.UNITUSERFLD2 ,
												U.UNITUSERFLD3 ,
												U.UNITUSERFLD4 ,
												U.UNITUSERFLD5 ,
												U.UNITUSERFLD6 ,
												U.UNITUSERFLD7 ,
												U.UNITUSERFLD8 ,
												U.PHYLOCATION ,
												U.PHYSHOPLOCATION ,
												CU2.CUSTOMERNAME AS UNITCUSTOMERNAME, --[dbo].TMT_CUSTOMERNAME(U.CUSTID) AS UNITCUSTOMERNAME
												RTRIM(S.NAME) AS SHOPDESCRIP,
												dbo.TMT_TRIM(GRPDCT.DESCRIP) AS [COSTCTDESCRIP],
												dbo.TMT_TRIM(GRPDC.DESCRIP) AS [DEPTDESCRIP],
												dbo.TMT_TRIM(GRPDV.DESCRIP) AS [DIVISIONDESCRIP],
												dbo.TMT_TRIM(TMTACT.DESCRIP) AS [ACTIVDESCRIP],
												dbo.TMT_TRIM(TMTUT.DESCRIP) AS [TYPEDESCRIP], 
												RTRIM(V.NAME) AS VENDORDESCRIP
												
								FROM		ORDERS O ( NOLOCK )
												JOIN FUELORDER F ( NOLOCK ) ON F.ORDERID = O.ORDERID
												LEFT OUTER JOIN ORDERLN L ( NOLOCK ) ON L.ORDERID = O.ORDERID
												
												LEFT OUTER JOIN UNITS U ( NOLOCK ) ON U.UNITID = O.UNITID
												LEFT OUTER JOIN CUSTOMERS CU ( NOLOCK ) ON CU.CUSTID = O.CUSTID
												LEFT OUTER JOIN CUSTOMERS CU2 ( NOLOCK ) ON CU2.CUSTID = U.CUSTID
												LEFT JOIN SHOP S WITH (NOLOCK) ON S.SHOPID = O.SHOPID 
												LEFT JOIN dbo.GRPCODES GRPDCT WITH (NOLOCK) ON GRPDCT.CODE = U.COSTCTCODE 
															AND GRPDCT.CODEKEY = 'COSTCENTER' 
												LEFT JOIN dbo.GRPCODES GRPDC WITH (NOLOCK) ON GRPDC.CODE = U.DEPTCODE 
															AND GRPDC.CODEKEY = 'DEPT' 
												LEFT JOIN dbo.GRPCODES GRPDV WITH (NOLOCK) ON GRPDV.CODE = U.DIVISIONCD
															AND GRPDV.CODEKEY = 'DIVISION' 
												LEFT JOIN dbo.TMTCODES TMTACT WITH (NOLOCK) ON TMTACT.CODEKEY = 'ACTIVITY' 
															AND TMTACT.CODE = U.ACTIVCODE 
												LEFT JOIN dbo.TMTCODES TMTUT WITH (NOLOCK) ON TMTUT.CODEKEY = 'UNITTYPE' 
															AND TMTUT.CODE = U.[TYPE] 
												LEFT JOIN VENDORS V ON V.VENDORID = O. VENDOR
								WHERE		O.ORDERTYPE = 'FUEL TICKET'
                        /*AND ( @STATUS = ',,'
                              OR CHARINDEX(',' + RTRIM(O.[STATUS]) + ',',
                                           @STATUS) > 0
                            )*/
												AND ( @SHOPID = ',,'
															OR CHARINDEX(',' + RTRIM(O.SHOPID) + ',',
																					 @SHOPID) > 0
														)
                        /*AND ( L.CHGCATEG = @CHARGECATEGORY
                              OR @CHARGECATEGORY IS NULL
                            )
                        AND ( @LINETYPE = ',,'
                              OR CHARINDEX(',' + RTRIM(L.LINETYPE) + ',',
                                           @LINETYPE) > 0
                            )
                        AND ( L.MECHANIC = @EMPLOYEEID
                              OR @EMPLOYEEID IS NULL
                            )*/
												AND ( O.VENDOR = @VENDORID
															OR @VENDORID IS NULL
														)
												AND ( U.UNITID = @UNITID
															OR @UNITID IS NULL
														)
												AND ( O.BATCHID = @BATCHID
															OR @BATCHID IS NULL
														)
												AND ( L.PARTNUMBER = @PARTNUMBER
															OR @PARTNUMBER IS NULL
														)
												AND ( L.COMPCODE LIKE ( '%' + @COMPONENT + '%' )
															OR @COMPONENT IS NULL
														)
												AND ( CU.CUSTOMERNAME = @ORDERCUSTOMER
															OR @ORDERCUSTOMER IS NULL
														)
												AND ( O.OPENED >= @DATEOPENEDFROM
															OR @DATEOPENEDFROM IS NULL
														)
												AND ( O.OPENED < @DATEOPENEDTO
															OR @DATEOPENEDTO IS NULL
														)
												AND ( O.CLOSED >= @DATECLOSEDFROM
															OR @DATECLOSEDFROM IS NULL
														)
												AND ( O.CLOSED < @DATECLOSEDTO
															OR @DATECLOSEDTO IS NULL
														)
												AND ( F.TICKETTYPE = @TICKETTYPE
															OR @TICKETTYPE IS NULL
														)
												AND ( L.ADDITTYPE = @FUELTYPE
															OR @FUELTYPE IS NULL
														)
												AND ( U.COSTCTCODE = @COSTCENTER
															OR @COSTCENTER IS NULL
														)
												AND ( U.MAKE = @MAKE
															OR @MAKE IS NULL
														)
												AND ( U.[STATUS] = @UNITSTATUS
															OR @UNITSTATUS IS NULL
														)
												AND ( U.DOMICILE = @DOMICILESHOPID
															OR @DOMICILESHOPID IS NULL
														)
												AND ( U.DIVISIONCD = @DIVISION
															OR @DIVISION IS NULL
														)
												AND ( U.[TYPE] = @UNITTYPE
															OR @UNITTYPE IS NULL
														)
												AND ( U.DEPTCODE = @DEPARTMENT
															OR @DEPARTMENT IS NULL
														)
												AND ( U.ACTIVCODE = @ACTIVITY
															OR @ACTIVITY IS NULL
														)
												AND ( U.CUSTID = @UNITCUSTID
															OR @UNITCUSTID IS NULL
														)
												AND ( U.FLEETID = @UNITFLEETID
															OR @UNITFLEETID IS NULL
														)
												AND ( U.MODEL = @MODEL
															OR @MODEL IS NULL
														)
												AND ( U.MODELYEAR = @MODELYEAR
															OR @MODELYEAR IS NULL
														)
												AND ( U.UNITUSERFLD1 = @UNITUSERFLD1
															OR @UNITUSERFLD1 IS NULL
														)
												AND ( U.UNITUSERFLD2 = @UNITUSERFLD2
															OR @UNITUSERFLD2 IS NULL
														)
												AND ( U.UNITUSERFLD3 = @UNITUSERFLD3
															OR @UNITUSERFLD3 IS NULL
														)
												AND ( U.UNITUSERFLD4 = @UNITUSERFLD4
															OR @UNITUSERFLD4 IS NULL
														)
												AND ( U.UNITUSERFLD5 = @UNITUSERFLD5
															OR @UNITUSERFLD5 IS NULL
														)
												AND ( U.UNITUSERFLD6 = @UNITUSERFLD6
															OR @UNITUSERFLD6 IS NULL
														)
												AND ( U.UNITUSERFLD7 = @UNITUSERFLD7
															OR @UNITUSERFLD7 IS NULL
														)
												AND ( U.UNITUSERFLD8 = @UNITUSERFLD8
															OR @UNITUSERFLD8 IS NULL
														)
												AND ( U.PHYLOCATION = @PHYSICALLOCATION
															OR @PHYSICALLOCATION IS NULL
														)
												AND ( U.PHYSHOPLOCATION = @PHYSICALSHOPLOCATION
															OR @PHYSICALSHOPLOCATION IS NULL
														)
								GROUP BY O.ORDERID ,
												O.ORDERTYPE ,
												O.ORDERNUM ,
												F.TICKETTYPE ,
												O.SHOPID ,
												U.UNITNUMBER ,
												U.DESCRIP ,
												O.OPENED ,
												O.VENDOR ,
												L.ADDITTYPE ,
												L.QTYREQD ,
												L.PARTNUMBER ,
												F.TRIPNUM ,
												F.TICKETNUM ,
												O.BATCHID ,
												O.UNITID ,
												U.COSTCTCODE ,
												U.MAKE ,
												U.STATUS ,
												U.DOMICILE ,
												U.DIVISIONCD ,
												U.TYPE ,
												U.DEPTCODE ,
												U.ACTIVCODE ,
												U.CUSTID ,
												U.FLEETID ,
												U.MODEL ,
												U.MODELYEAR ,
												U.UNITUSERFLD1 ,
												U.UNITUSERFLD2 ,
												U.UNITUSERFLD3 ,
												U.UNITUSERFLD4 ,
												U.UNITUSERFLD5 ,
												U.UNITUSERFLD6 ,
												U.UNITUSERFLD7 ,
												U.UNITUSERFLD8 ,
												U.PHYLOCATION ,
												U.PHYSHOPLOCATION ,
												CU2.CUSTOMERNAME,
												S.NAME ,
												GRPDCT.DESCRIP ,
												GRPDC.DESCRIP ,
												GRPDV.DESCRIP ,
												TMTACT.DESCRIP,
												TMTUT.DESCRIP , 
												V.NAME
								ORDER BY O.ORDERNUM ,
												O.SHOPID
						END

				IF @MODE = 'DEALER' 
						BEGIN
				--DETERMINE DEALERSHOP
								DECLARE	@FILTEREDDEALERSHOP1 TABLE
										(
											DEALERID INT ,
											SHOPID VARCHAR(12) ,
											SHOP_ID INT
										)
                    
								INSERT	INTO @FILTEREDDEALERSHOP1
												( DEALERID ,
													SHOPID ,
													SHOP_ID
                        )
												SELECT	DEALERID ,
																SHOPID ,
																SHOP_ID
												FROM		dbo.TMT_USER_DEALERSHOP(@USERSID, @NOW)

								SELECT	O.ORDERID ,
												O.ORDERTYPE ,
												O.ORDERNUM ,
												F.TICKETTYPE ,
												O.SHOPID ,
												U.UNITNUMBER ,
												U.DESCRIP AS UNITDESCRIP ,
												O.OPENED ,
												O.VENDOR ,
												L.ADDITTYPE ,
												L.QTYREQD ,
												L.PARTNUMBER ,
												SUM(L.LINETOTAL) AS LINETOTAL ,--PTS 89972 gets LineTotal based on the currency chosen
												F.TRIPNUM ,
												F.TICKETNUM ,
												O.BATCHID ,
												O.UNITID ,
												U.COSTCTCODE ,
												U.MAKE ,
												U.STATUS AS UNITSTATUS ,
												U.DOMICILE ,
												U.DIVISIONCD ,
												U.TYPE ,
												U.DEPTCODE ,
												U.ACTIVCODE ,
												U.FLEETID ,
												U.MODEL ,
												U.MODELYEAR ,
												U.UNITUSERFLD1 ,
												U.UNITUSERFLD2 ,
												U.UNITUSERFLD3 ,
												U.UNITUSERFLD4 ,
												U.UNITUSERFLD5 ,
												U.UNITUSERFLD6 ,
												U.UNITUSERFLD7 ,
												U.UNITUSERFLD8 ,
												U.PHYLOCATION ,
												U.PHYSHOPLOCATION ,
												CU2.CUSTOMERNAME AS UNITCUSTOMERNAME, --[dbo].TMT_CUSTOMERNAME(U.CUSTID) AS UNITCUSTOMERNAME
												RTRIM(S.NAME) AS SHOPDESCRIP,
												dbo.TMT_TRIM(GRPDCT.DESCRIP) AS [COSTCTDESCRIP],
												dbo.TMT_TRIM(GRPDC.DESCRIP) AS [DEPTDESCRIP],
												dbo.TMT_TRIM(GRPDV.DESCRIP) AS [DIVISIONDESCRIP],
												dbo.TMT_TRIM(TMTACT.DESCRIP) AS [ACTIVDESCRIP],
												dbo.TMT_TRIM(TMTUT.DESCRIP) AS [TYPEDESCRIP], 
												RTRIM(V.NAME) AS VENDORDESCRIP
								FROM		ORDERS O ( NOLOCK )
												JOIN FUELORDER F ( NOLOCK ) ON F.ORDERID = O.ORDERID
												LEFT OUTER JOIN ORDERLN L ( NOLOCK ) ON L.ORDERID = O.ORDERID
												
												LEFT OUTER JOIN UNITS U ( NOLOCK ) ON U.UNITID = O.UNITID
												LEFT OUTER JOIN CUSTOMERS CU ( NOLOCK ) ON CU.CUSTID = O.CUSTID
												LEFT OUTER JOIN CUSTOMERS CU2 ( NOLOCK ) ON CU2.CUSTID = U.CUSTID
												INNER JOIN SHOP S ( NOLOCK ) ON S.SHOPID = O.SHOPID
												INNER JOIN dbo.DEALERSHOP DS ( NOLOCK ) ON DS.SHOP_ID = S.SHOP_ID
																															AND DS.STARTDATE <= O.OPENED
																															AND COALESCE(DS.ENDDATE,
																															O.OPENED) >= O.OPENED
												INNER JOIN @FILTEREDDEALERSHOP1 FDS ON FDS.SHOP_ID = DS.SHOP_ID
																															AND FDS.DEALERID = DS.DEALERID
												
												LEFT JOIN dbo.GRPCODES GRPDCT WITH (NOLOCK) ON GRPDCT.CODE = U.COSTCTCODE 
															AND GRPDCT.CODEKEY = 'COSTCENTER' 
												LEFT JOIN dbo.GRPCODES GRPDC WITH (NOLOCK) ON GRPDC.CODE = U.DEPTCODE 
															AND GRPDC.CODEKEY = 'DEPT' 
												LEFT JOIN dbo.GRPCODES GRPDV WITH (NOLOCK) ON GRPDV.CODE = U.DIVISIONCD
															AND GRPDV.CODEKEY = 'DIVISION' 
												LEFT JOIN dbo.TMTCODES TMTACT WITH (NOLOCK) ON TMTACT.CODEKEY = 'ACTIVITY' 
															AND TMTACT.CODE = U.ACTIVCODE 
												LEFT JOIN dbo.TMTCODES TMTUT WITH (NOLOCK) ON TMTUT.CODEKEY = 'UNITTYPE' 
															AND TMTUT.CODE = U.[TYPE] 
												LEFT JOIN VENDORS V ON V.VENDORID = O. VENDOR																			
								WHERE		O.ORDERTYPE = 'FUEL TICKET'
                        /*AND ( @STATUS = ',,'
                              OR CHARINDEX(',' + RTRIM(O.[STATUS]) + ',',
                                           @STATUS) > 0
                            )*/
												AND ( @SHOPID = ',,'
															OR CHARINDEX(',' + RTRIM(O.SHOPID) + ',',
																					 @SHOPID) > 0
														)
                        /*AND ( L.CHGCATEG = @CHARGECATEGORY
                              OR @CHARGECATEGORY IS NULL
                            )
                        AND ( @LINETYPE = ',,'
                              OR CHARINDEX(',' + RTRIM(L.LINETYPE) + ',',
                                           @LINETYPE) > 0
                            )
                        AND ( L.MECHANIC = @EMPLOYEEID
                              OR @EMPLOYEEID IS NULL
                            )*/
												AND ( O.VENDOR = @VENDORID
															OR @VENDORID IS NULL
														)
												AND ( U.UNITID = @UNITID
															OR @UNITID IS NULL
														)
												AND ( L.PARTNUMBER = @PARTNUMBER
															OR @PARTNUMBER IS NULL
														)
												AND ( L.COMPCODE LIKE ( '%' + @COMPONENT + '%' )
															OR @COMPONENT IS NULL
														)
												AND ( CU.CUSTOMERNAME = @ORDERCUSTOMER
															OR @ORDERCUSTOMER IS NULL
														)
												AND ( O.OPENED >= @DATEOPENEDFROM
															OR @DATEOPENEDFROM IS NULL
														)
												AND ( O.OPENED < @DATEOPENEDTO
															OR @DATEOPENEDTO IS NULL
														)
												AND ( O.CLOSED >= @DATECLOSEDFROM
															OR @DATECLOSEDFROM IS NULL
														)
												AND ( O.CLOSED < @DATECLOSEDTO
															OR @DATECLOSEDTO IS NULL
														)
												AND ( F.TICKETTYPE = @TICKETTYPE
															OR @TICKETTYPE IS NULL
														)
												AND ( L.ADDITTYPE = @FUELTYPE
															OR @FUELTYPE IS NULL
														)
												AND ( U.COSTCTCODE = @COSTCENTER
															OR @COSTCENTER IS NULL
														)
												AND ( U.MAKE = @MAKE
															OR @MAKE IS NULL
														)
												AND ( U.[STATUS] = @UNITSTATUS
															OR @UNITSTATUS IS NULL
														)
												AND ( U.DOMICILE = @DOMICILESHOPID
															OR @DOMICILESHOPID IS NULL
														)
												AND ( U.DIVISIONCD = @DIVISION
															OR @DIVISION IS NULL
														)
												AND ( U.[TYPE] = @UNITTYPE
															OR @UNITTYPE IS NULL
														)
												AND ( U.DEPTCODE = @DEPARTMENT
															OR @DEPARTMENT IS NULL
														)
												AND ( U.ACTIVCODE = @ACTIVITY
															OR @ACTIVITY IS NULL
														)
												AND ( U.CUSTID = @UNITCUSTID
															OR @UNITCUSTID IS NULL
														)
												AND ( U.FLEETID = @UNITFLEETID
															OR @UNITFLEETID IS NULL
														)
												AND ( U.MODEL = @MODEL
															OR @MODEL IS NULL
														)
												AND ( U.MODELYEAR = @MODELYEAR
															OR @MODELYEAR IS NULL
														)
												AND ( U.UNITUSERFLD1 = @UNITUSERFLD1
															OR @UNITUSERFLD1 IS NULL
														)
												AND ( U.UNITUSERFLD2 = @UNITUSERFLD2
															OR @UNITUSERFLD2 IS NULL
														)
												AND ( U.UNITUSERFLD3 = @UNITUSERFLD3
															OR @UNITUSERFLD3 IS NULL
														)
												AND ( U.UNITUSERFLD4 = @UNITUSERFLD4
															OR @UNITUSERFLD4 IS NULL
														)
												AND ( U.UNITUSERFLD5 = @UNITUSERFLD5
															OR @UNITUSERFLD5 IS NULL
														)
												AND ( U.UNITUSERFLD6 = @UNITUSERFLD6
															OR @UNITUSERFLD6 IS NULL
														)
												AND ( U.UNITUSERFLD7 = @UNITUSERFLD7
															OR @UNITUSERFLD7 IS NULL
														)
												AND ( U.UNITUSERFLD8 = @UNITUSERFLD8
															OR @UNITUSERFLD8 IS NULL
														)
												AND ( U.PHYLOCATION = @PHYSICALLOCATION
															OR @PHYSICALLOCATION IS NULL
														)
												AND ( U.PHYSHOPLOCATION = @PHYSICALSHOPLOCATION
															OR @PHYSICALSHOPLOCATION IS NULL
														)
								GROUP BY O.ORDERID ,
												O.ORDERTYPE ,
												O.ORDERNUM ,
												F.TICKETTYPE ,
												O.SHOPID ,
												U.UNITNUMBER ,
												U.DESCRIP ,
												O.OPENED ,
												O.VENDOR ,
												L.ADDITTYPE ,
												L.QTYREQD ,
												L.PARTNUMBER ,
												F.TRIPNUM ,
												F.TICKETNUM ,
												O.BATCHID ,
												O.UNITID ,
												U.COSTCTCODE ,
												U.MAKE ,
												U.STATUS ,
												U.DOMICILE ,
												U.DIVISIONCD ,
												U.TYPE ,
												U.DEPTCODE ,
												U.ACTIVCODE ,
												U.CUSTID ,
												U.FLEETID ,
												U.MODEL ,
												U.MODELYEAR ,
												U.UNITUSERFLD1 ,
												U.UNITUSERFLD2 ,
												U.UNITUSERFLD3 ,
												U.UNITUSERFLD4 ,
												U.UNITUSERFLD5 ,
												U.UNITUSERFLD6 ,
												U.UNITUSERFLD7 ,
												U.UNITUSERFLD8 ,
												U.PHYLOCATION ,
												U.PHYSHOPLOCATION ,
												CU2.CUSTOMERNAME,
												S.NAME ,
												GRPDCT.DESCRIP ,
												GRPDC.DESCRIP ,
												GRPDV.DESCRIP ,
												TMTACT.DESCRIP,
												TMTUT.DESCRIP , 
												V.NAME
								ORDER BY O.ORDERNUM ,
												O.SHOPID                                      
						END
   END

		END
GO
