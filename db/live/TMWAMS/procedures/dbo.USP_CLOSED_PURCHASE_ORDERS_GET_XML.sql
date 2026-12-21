----------------------------------
---  TMT AMS from TMWSYSTEMS
---  CHANGED 4/7/2015  MA Detect blank/null cost center and default to ''. PTS 89068.
---  CHANGED 4/6/2015  MA If component code is blank, use line type. Link cost center back to repair order ID for the PO. PTS 89068.
---  CHANGED 3/11/2015 MA Prefix file name with ShopID. PTS 88083.
---  CHANGED 3/9/2015  MB Put wait for delay after writing file
---  CHANGED 2/27/2015 MA (Remove requirement for accounting module by making those tables left outer joined.
---               Also explicitly exclude comment line items.) 
---  Created 02/02/2015  Mario A PTS - 85980 - PO Export in XML Output for Famous Software 
---  CREATED 1/26/2015 MA (PCR: Navision Accounting Interface)
    --SET NOCOUNT OFF

---  execute dbo.[USP_CLOSED_PURCHASE_ORDERS_GET_XML] 0,'SQAUSER'
----------------------------------
CREATE PROCEDURE [dbo].[USP_CLOSED_PURCHASE_ORDERS_GET_XML]
		(
			@REEXPORT [TINYINT] = NULL ,
			@MODIFIEDBY [VARCHAR](120) = NULL ,
			@PROCESSDATE [DATETIME] = NULL
    )
AS 
		BEGIN
				DECLARE	@EXPORTTYPE [VARCHAR](24)
				DECLARE	@EXPORTID [INTEGER]
				DECLARE	@ORDERID [INTEGER]
				DECLARE	@CHARORDERID [VARCHAR](24)
				DECLARE	@MINROWID [INTEGER]
				DECLARE	@MAXROWID [INTEGER]
				DECLARE	@STATUS VARCHAR(12)
				DECLARE	@EXPORTDATE DATETIME
				DECLARE	@BATCHID [INTEGER]

				DECLARE	@FILEPATH [VARCHAR](100)
				DECLARE	@FULLFILENAME [VARCHAR](300)
				DECLARE	@ORDERNUM [VARCHAR](15)
				DECLARE @SHOPID [CHAR](12)

    --Get the file path from the integration settings
				SELECT	@FILEPATH = ( SELECT TOP 1
																				INTVALUE
															FROM			INTEGRATION_CONF
															WHERE			INTSECTION = 'XMLEXPORT'
																				AND INTKEY = 'FILEEXPORTPATH'
																				AND INTEGRATIONID IN (
																				SELECT	INTEGRATIONID
																				FROM		INTEGRATION
																				WHERE		INTNAME = 'FAMOUS' )
														)
				IF RIGHT(@FILEPATH, 1) <> '\' 
						SELECT	@FILEPATH = @FILEPATH + '\' 

				DECLARE	@return_value INT

	--SOME NOTES REGARDING FINDINGS WHEN USING XML AUTO:
	--
	--   The XML generator can recognize sublevels within the result set, for example, ORDERLNs within ORDERS. 
	--   The presence of a column from the new table in the select list is sufficient to generate tags for the new table. 
	--   However, functions such as RTRIM and LEFT called on columns remove the table's identity, as only a scalar value is returned from the. 
	--   function. So RTRIM(OrderLn.COMPCODE) appearing as the first column in the new sublevel does not generate the new table tag, but 
	--	 rather keeps it at the previous level, in this case ORDER. Instead, an explicit column such as OrderLn.LineID is needed to 
	--	 create the new table tag. Therefore care should be used when listing columns.  
	--
	--   The XML generates elements equivalent to table names (or their aliases), so ORDERS joined with PURORDER (OR REPORDER) appear as separate elements:
	--     <ORDER><PURORDER> ... </PURORDER></ORDER> 
	--	 whereas we want PURODER fields to be within ORDER.
	--	 Resolved the problem by using an embedded query for the tables so they appear to XML as one table and are at the same level in the XML file. 
	--				
	--	It seems that some ordering is required to order to produce XML that is grouped hierarchically. Without the ORDER BY, XML is produced 
	--	in the order that records are retrieved which may result in data for a given Order being scattered throughout the file.  

	--First build a list of OrderIDs that we need. They will be used to generate XML and optionally mark that OrderIDs have been processed.
				DECLARE	@tblOrderIDs TABLE
						(
							[ROWID] [INTEGER] IDENTITY(1, 1) ,
							OrderID INT
						)
				INSERT	INTO @tblOrderIDs
								SELECT DISTINCT
												ORDERS.ORDERID
								FROM		ORDERS --Just use the inner joins from the main query below.
												JOIN ORDERSEC (NOLOCK) ON ( [Orders].ORDERID = ORDERSEC.ORDERID )
												JOIN POINVOIC P ( NOLOCK ) ON ( [Orders].ORDERID = P.ORDERID
																												AND ORDERSEC.INVOICENO = P.INVOICENO
																											)
												JOIN ORDERLN AS OrderLn ( NOLOCK ) ON ( OrderLn.ORDERID = [Orders].ORDERID
																															AND ORDERSEC.SECTION = OrderLn.SECTION
																															)
												LEFT OUTER JOIN ACCTTRAN AT ( NOLOCK ) ON ( OrderLn.ORDERID = AT.ORDERID
																															AND OrderLn.SECTION = AT.SECTION
																															AND OrderLn.LINEID = AT.LINEID
																															)
												LEFT OUTER JOIN ATRANDET AD ( NOLOCK ) ON ( AT.TRANSID = AD.TRANSID
																															AND AD.TRNSACTTYPE = 'D'
																															)
								WHERE		ORDERS.ORDERTYPE IN ( 'PURCHASE' )
												AND [STATUS] = 'CLOSED'
												AND ORDERS.ORDERID NOT IN (
												SELECT	EX.EXPORTVALUE
												FROM		[EXPORTXREF] EX
												WHERE		EX.[EXPORTTYPE] = 'CLOSED_PURCHASE_ORDERS'
																AND EX.[EXPORTVALUE] IS NOT NULL )

	--	and ORDERS.orderid < 10  --for testing																													
								ORDER BY ORDERS.ORDERID

				SET @REEXPORT = ISNULL(@REEXPORT, 0)
				SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)  
				SET @EXPORTTYPE = 'CLOSED_PURCHASE_ORDERS'
				SET @STATUS = ISNULL(@STATUS, 'EXPORTED')
				SET @EXPORTDATE = ISNULL(@EXPORTDATE, GETDATE())

				SET NOCOUNT ON

			--Loop to generate XML file for each PO
				SELECT	@MINROWID = ISNULL(MIN([ROWID]), 1)
				FROM		@tblOrderIDs
				SELECT	@MAXROWID = [dbo].[TMT_INCREMENT](ISNULL(MAX([ROWID]), 0))
				FROM		@tblOrderIDs

				WHILE @MINROWID < @MAXROWID 
						BEGIN
								SELECT	@ORDERID = [ORDERID]
								FROM		@tblOrderIDs
								WHERE		[ROWID] = @MINROWID

                    --Get the external order number (PO) for the file name.
								SELECT	@ORDERNUM = OrderNum
								FROM		Orders
								WHERE		OrderID = @ORDERID
								
					--Get the ShopID for use in the file name.
								SELECT @ShopID = ShopID
								FROM		Orders
								WHERE		OrderID = @ORDERID								

                   --Build file name from prefix and OrderID
								SELECT	@FULLFILENAME = RTRIM(@ShopID) + '.' + RTRIM(ISNULL(@ORDERNUM, 'Undefined PO'))
												+ '.xml'
								DECLARE	@SQLXML NVARCHAR(4000)
								SELECT	@SQLXML = N'SELECT 
							[Order].OrderID,
							ISNULL(RTRIM([Order].VENDOR), '''') AS Vendor,
							ISNULL([Order].[ORDERNUM], '''') AS OrderNum,
							ISNULL(RTRIM([Order].SHOPID), '''') AS ShopID,
							ISNULL([Order].ESTDELIV, '''') AS EstDeliv,
							ISNULL([Order].CLOSED, '''') AS OrderDate,		                       
							ISNULL(RTRIM(VENDORS.[PAYTERMS]), '''') AS PayTerms,
							''TMT'' AS Salesperson,
							ORDERSEC.SECTION AS Section,
							ISNULL(SECTIONNUM, '''') AS SectionNum, 
							OrderLn.LineID, 
							''No'' AS Inventory,                        
							RTRIM(CASE WHEN OrderLn.COMPCODE IS NULL THEN OrderLn.LineType
								ELSE  OrderLn.COMPCODE
							END) AS Compcode,
							OrderLn.[QTYRCVD] AS QtyRcvd,
							OrderLn.CHGAMT AS ChgAmt,
							OrderLn.[QTYRCVD] AS [RecQnt],
							OrderLn.CHGAMT AS RecCost,
							ISNULL((SELECT UNITNUMBER FROM UNITS WHERE UNITID IN (SELECT UNITID FROM ORDERS WHERE ORDERID = OrderLn.REFORDERID)), '''') AS CostCenter
					FROM    
					(
                		SELECT ORDERS.OrderID, ORDERS.OrderNum, ShipToID, EstDeliv, Closed, Vendor, UnitID, ShopID, OrderType, [Status]
						FROM ORDERS 
						LEFT OUTER JOIN REPORDER ( NOLOCK ) ON ( ORDERS.ORDERID = REPORDER.ORDERID )
						LEFT OUTER JOIN PURORDER ( NOLOCK ) ON ( PURORDER.OrderID = ORDERS.OrderID )                             
					)
					[Order] 
							LEFT OUTER JOIN VENDORS  ( NOLOCK ) ON ( [Order].VENDOR = VENDORS.VENDORID )
							JOIN ORDERSEC AS OrderSec ( NOLOCK ) ON ( [Order].ORDERID = ORDERSEC.ORDERID )
							JOIN POINVOIC P ( NOLOCK ) ON ( [Order].ORDERID = P.ORDERID
															AND ORDERSEC.INVOICENO = P.INVOICENO )

							JOIN ORDERLN AS OrderLn ( NOLOCK ) ON ( OrderLn.ORDERID = [Order].ORDERID
															AND ORDERSEC.SECTION = OrderLn.SECTION
														  )
							LEFT OUTER JOIN ACCTTRAN AT ( NOLOCK ) ON ( OrderLn.ORDERID = AT.ORDERID
															 AND OrderLn.SECTION = AT.SECTION
															 AND OrderLn.LINEID = AT.LINEID
														   )
							LEFT OUTER JOIN ATRANDET AD ( NOLOCK ) ON ( AT.TRANSID = AD.TRANSID AND AD.TRNSACTTYPE = ''D'')
							LEFT OUTER JOIN UNITS ( NOLOCK ) ON ( [Order].UNITID = UNITS.UNITID )
							LEFT OUTER JOIN SHOP ( NOLOCK ) ON ( [Order].SHOPID = SHOP.SHOPID )
							LEFT OUTER JOIN REASONCD RC ( NOLOCK ) ON ( ORDERSEC.REPREASON = RC.CODE )
							LEFT OUTER JOIN EMPLOYEE E ( NOLOCK ) ON ( OrderLn.MECHANIC = E.EMPID )
							LEFT OUTER JOIN SHOP ES ( NOLOCK ) ON ( E.SHOPID = ES.SHOPID )
							WHERE    [Order].ORDERTYPE IN ( ''PURCHASE'')	
							AND [Order].OrderID = ' + CAST(@OrderID AS VARCHAR(10))
												+ ' AND [Order].[STATUS] = ''CLOSED''
							AND [Order].ORDERID NOT IN ( SELECT  EX.EXPORTVALUE
									 FROM    [EXPORTXREF] EX
									 WHERE   EX.[EXPORTTYPE] = ''CLOSED_PURCHASE_ORDERS''
										AND EX.[EXPORTVALUE] IS NOT NULL )
									AND					
							OrderLn.LINETYPE NOT IN (''COMMENT'')
							ORDER BY [order].orderid, sectionnum, orderln.lineid'

                    --Generate XML
								BEGIN TRY    
                    
										EXEC @return_value = [dbo].[USP_SAVEXMLOUTPUT_EXPLICIT_HEADER] @SQL = @SQLXML,
												@PATH = @FILEPATH, @FILENAME = @FULLFILENAME,
												@HEADER = NULL --N'Orders'              
										WAITFOR DELAY '000:00:01' 
                
								END TRY
								BEGIN CATCH
										PRINT 'Exception writing file ' + @FULLFILENAME
										GOTO THEEND
								END CATCH
                
                
               			 -- IF @REEXPORT 1 THEN INSERT RECORDS
								IF ( @REEXPORT = 1 ) 
										BEGIN   
                
												UPDATE	ACCTTRAN
												SET			POSTED = GETDATE()
												WHERE		ORDERID = @ORDERID

												SET @CHARORDERID = CAST(@ORDERID AS VARCHAR(24))
												EXEC [dbo].[SP_NEXT_GEN_EXPORTXREF_EXPORTID] 1,
														@EXPORTID OUTPUT

												IF ( @CHARORDERID IS NOT NULL )
														AND ( @REEXPORT = 1 ) 
														BEGIN
																EXEC [dbo].[USP_EXPORTXREF_INS] @EXPORTID,
																		@CHARORDERID, @EXPORTTYPE, @BATCHID,
																		@EXPORTDATE, @STATUS
														END                
                
										END  
								SET @ORDERID = NULL
								SET @CHARORDERID = NULL
								SET @EXPORTID = NULL
              
              
              
								SET @MINROWID = [dbo].[TMT_INCREMENT](@MINROWID)
						END  -- WHILE


				SET NOCOUNT OFF
				
				
				THEEND:

		END
GO
