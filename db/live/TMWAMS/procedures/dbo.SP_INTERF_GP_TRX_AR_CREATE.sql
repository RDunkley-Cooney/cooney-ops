----------------------------------
--- Transman/SQL
--- CHANGED 2/12/2015  MB DT:122 If an Invoice is created in TMT and only contains MISC fees, 
--- it appears puts the misc charges in both the misc column and sales total column
--- Created exception code to trap for this event.  
--- CHANGED 3/29/2012  MB Version Change
--- CHANGED 10/19/2011  MB PCR: Build
--- Created 07/01/2011
----------------------------------
CREATE PROCEDURE [dbo].[SP_INTERF_GP_TRX_AR_CREATE]
		(
			@DOCID [INT] ,
			@TRANSDATE [SMALLDATETIME] ,
			@EXPORTED_DATE [SMALLDATETIME] ,
			@BATCH_ID [VARCHAR](15) ,
			@DOC_NO [INT] ,
			@ENTRYID [INT] ,
			@REFERENCE [VARCHAR](30) ,
			@ERROR_CODE [INT] OUTPUT
		)
AS 
		BEGIN

				DECLARE	@RETURN [INT]
				DECLARE	@ERRCODE [INT]
				DECLARE	@CURRID [INT]
				DECLARE	@LASTID [INT]
				DECLARE	@TEMPID [INT]
				DECLARE	@LINEID [INT]

				DECLARE	@ORDERID [INT]
				DECLARE	@ORDER_SUBTYPE [VARCHAR](12)
				DECLARE	@SHOPID [VARCHAR](12)
				DECLARE	@DECIMALS [INT]
				DECLARE	@USECLOSEDT [CHAR](1)
				DECLARE	@HOLD_ORDER [SMALLINT]
				DECLARE	@DOFORMAT_ACCOUNT_CTG [SMALLINT]
				DECLARE	@SHOP_DEPT [VARCHAR](12)

--entry
				DECLARE	@DOC_TYPE [INT]
				DECLARE	@CUSTOMER [VARCHAR](15)
				DECLARE	@INVOICE_DATE [SMALLDATETIME]
				DECLARE	@INVOICE_NO [VARCHAR](24)
				DECLARE	@PO_NUM [VARCHAR](20)
				DECLARE	@NOTE [VARCHAR](60)

				DECLARE	@SALES_TOTAL [DECIMAL](15, 6)
        DECLARE	@MASTERSALES_TOTAL [DECIMAL](15, 6)				
				DECLARE	@CREDIT_TOTAL [DECIMAL](15, 6)
				DECLARE	@DISCOUNT_TOTAL [DECIMAL](15, 6)
				DECLARE	@COST_TOTAL [DECIMAL](15, 6)
				DECLARE	@MISC_TOTAL [DECIMAL](15, 6)
				DECLARE	@TAX_TOTAL [DECIMAL](15, 6)
				DECLARE	@FREIGHT_TOTAL [DECIMAL](15, 6)

				DECLARE	@CURRENCYID [VARCHAR](12)
				DECLARE	@COMPANY [VARCHAR](12)

--dist
				DECLARE	@ACCOUNT [VARCHAR](75)
				DECLARE	@DIST_TYPE [INT]
				DECLARE	@TRAN_TYPE [CHAR](1)
				DECLARE	@DEBIT_AMT [DECIMAL](15, 6)
				DECLARE	@CREDIT_AMT [DECIMAL](15, 6)
				DECLARE	@LINETYPE [VARCHAR](12)
				DECLARE	@DIST_REF [VARCHAR](30)
				DECLARE	@CHGCATEG [VARCHAR](12)
				DECLARE	@AMOUNT [DECIMAL](15, 6)
				DECLARE	@DEBIT_AMOUNT [DECIMAL](15, 6)
				DECLARE	@CREDIT_AMOUNT [DECIMAL](15, 6)
				DECLARE	@USE_AMOUNT [DECIMAL](15, 6)
				DECLARE	@ACCOUNT_FORMATTED [VARCHAR](75)
				DECLARE	@SHOP_COSTC [VARCHAR](12)
				DECLARE	@UNIT_COSTC [VARCHAR](12)
				DECLARE	@DOFORMAT_ACCOUNT [INT]
				DECLARE	@ACCOUNT_STRUCT [VARCHAR](75)
				DECLARE	@GLB_VALUE [VARCHAR](12)
				DECLARE	@USE_STRUCTURE [SMALLINT]

--PRINT '>>> SP_INTERF_GP_TRX_AR_CREATE'

--header totals to post
				DECLARE	@HEADER_TOTAL_TBL TABLE
						(
							[TEMPID] [INT] IDENTITY(1, 1)
														 NOT NULL ,
							[DIST_TYPE] [INT] NULL ,
							[AMOUNT] [DECIMAL](15, 6) NULL
						)

--transaction details to post
				DECLARE	@TRX_DIST_SUMMARY_TBL TABLE
						(
							[TEMPID] [INT] IDENTITY(1, 1)
														 NOT NULL ,
							[ACCOUNT] [VARCHAR](75) ,
							[DIST_TYPE] [INT] ,
							[DEBIT_AMOUNT] [DECIMAL](15, 6) ,
							[CREDIT_AMOUNT] [DECIMAL](15, 6) ,
							[DIST_REF] [VARCHAR](30)
						)

--tax detail lines to post
				DECLARE	@TAX_DETAIL_TBL TABLE
						(
							[TEMPID] [INT] IDENTITY(1, 1)
														 NOT NULL ,
							[CHGCATEG] [VARCHAR](12) NULL ,
							[DEBIT_AMT] [DECIMAL](15, 6) NULL ,
							[CREDIT_AMT] [DECIMAL](15, 6) NULL ,
							[TRAN_TYPE] [CHAR](1) NULL ,
							[AMOUNT] [DECIMAL](15, 6) NULL ,
							[TAX_ACCT] [VARCHAR](75) NULL
						)

				DECLARE	@TRX_DIST_DETAIL_TBL TABLE
						(
							[TEMPID] [INT] IDENTITY(1, 1)
														 NOT NULL ,
							[ACCOUNT] [VARCHAR](75) ,
							[DIST_TYPE] [INT] ,
							[DEBIT_AMOUNT] [DECIMAL](15, 6) ,
							[CREDIT_AMOUNT] [DECIMAL](15, 6) ,
							[DIST_REF] [VARCHAR](30) ,
							[TRAN_TYPE] [CHAR](1) ,
							[LINETYPE] [VARCHAR](12) NULL ,
							[CHGCATEG] [VARCHAR](12) NULL ,
							[ORDERID] [INT] NULL ,
							[DOCID] [INT] NULL ,
							[LINEID] [INT] NULL ,
							[ACCOUNT_FORMATTED] [VARCHAR](75) NULL ,
							[ACCOUNT_STRUCT] [VARCHAR](75) NULL
						)

				SET @USECLOSEDT = 'N'
				SET @HOLD_ORDER = 0
				SET @DOFORMAT_ACCOUNT_CTG = 0
				SET @USE_STRUCTURE = 0
				SET @DECIMALS = 2
				SET @ERROR_CODE = 0
				SET @RETURN = 0

				SET @SALES_TOTAL = 0
				SET @DISCOUNT_TOTAL = 0
				SET @COST_TOTAL = 0
				SET @FREIGHT_TOTAL = 0
				SET @MISC_TOTAL = 0
				SET @TAX_TOTAL = 0


				SELECT	@ORDERID = [ORDERID] ,
								@SHOPID = [SHOPID] ,
								@ORDER_SUBTYPE = [ORDER_SUBTYPE]
				FROM		[dbo].[ACCTTRANORDER] (NOLOCK)
				WHERE		[DOCID] = @DOCID
				SELECT	@SHOP_DEPT = [DEPTCODE]
				FROM		[dbo].[SHOP]
				WHERE		[SHOPID] = @SHOPID
				
				

				
				

				IF @ORDER_SUBTYPE = 'REPAIR' 
						BEGIN
								SELECT	@SALES_TOTAL = SUM([SALES])
								FROM		dbo.[ACCTTRANAR]
								WHERE		[DOCID] = @DOCID
												AND [TRAN_TYPE] = 'C'
								IF @SALES_TOTAL < 0 
										SET @ORDER_SUBTYPE = 'CREDIT'
						END
						
			SET @MASTERSALES_TOTAL = 	@SALES_TOTAL		
			

--check for use close date flag
				EXEC [dbo].[SP_GLOBALS_GLBVALUE_GET] @USECLOSEDT OUTPUT, 'C', 'TMT',
						'ACCTCLOSEDT'

				EXEC [dbo].[SP_GLOBALS_GLBVALUE_GET] @GLB_VALUE OUTPUT, 'C', 'TMT',
						'ACCTSTRUCT'

				IF @GLB_VALUE = 'Y' 
						SET @USE_STRUCTURE = 1

--check account formatting flag
				IF EXISTS ( SELECT	[INTEGRATIONID]
										FROM		[dbo].[INTEGRATION_CONF] (NOLOCK)
										WHERE		[INTSECTION] = 'GREATPLAINS'
														AND [INTKEY] = 'FORMATACCOUNT'
														AND [INTVALUE] = 'T' ) 
						SET @DOFORMAT_ACCOUNT = 1
--check account formatting flag
				IF EXISTS ( SELECT	INTEGRATIONID
										FROM		[dbo].[INTEGRATION_CONF] (NOLOCK)
										WHERE		INTSECTION = 'GREATPLAINS'
														AND INTKEY = 'FORMATACCOUNTCTG'
														AND INTVALUE = 'T' ) 
						BEGIN
								SET @DOFORMAT_ACCOUNT_CTG = 1
								SET @DOFORMAT_ACCOUNT = 0
						END

				IF @DOFORMAT_ACCOUNT = 1 
						EXEC [dbo].[USP_INTERF_ORDER_COSTCENTERS] @ERROR_CODE OUTPUT,
								@SHOP_COSTC OUTPUT, @UNIT_COSTC OUTPUT, @DOCID

				IF @ORDER_SUBTYPE = 'REPAIR' 
						SET @DOC_TYPE = 4 --SERVICE/REPAIRS
				ELSE 
						IF @ORDER_SUBTYPE IN ( 'DIRECTSALE', 'FUEL TICKET' ) 
								SET @DOC_TYPE = 1 -- SALES/INVOICES
						ELSE 
								IF @ORDER_SUBTYPE = 'CREDIT' 
										SET @DOC_TYPE = 6 -- CREDIT MEMO

--entry
				SELECT DISTINCT
								@CUSTOMER = [CUSTOMER] ,
								@INVOICE_NO = LTRIM(RTRIM([INVOICENO])) ,
								@INVOICE_DATE = [INVOICE_DATE] ,
								@PO_NUM = [PO_NUMBER]
				FROM		[dbo].[ACCTTRANAR] (NOLOCK)
				WHERE		[DOCID] = @DOCID
				SET @ERRCODE = @@ERROR
				IF @ERRCODE <> 0 
						GOTO THEEXIT

------------------------------------
--get currency
				EXEC @RETURN = [dbo].[SP_INTERF_GP_GETCURRENCY] @DOCID,
						@CURRENCYID OUTPUT, @ERROR_CODE OUTPUT

--use close date for invoice date
				IF @USECLOSEDT = 'Y' 
						BEGIN
								SELECT	@ORDERID = [ORDERID]
								FROM		[dbo].[ACCTTRANORDER] (NOLOCK)
								WHERE		[DOCID] = @DOCID
								SELECT	@INVOICE_DATE = CAST(CONVERT(CHAR, ISNULL([CLOSED],
																															@INVOICE_DATE), 101) AS SMALLDATETIME)
								FROM		[dbo].[ORDERS] (NOLOCK)
								WHERE		[ORDERID] = @ORDERID
						END

				IF EXISTS ( SELECT	[INTEGRATIONID]
										FROM		[dbo].[INTEGRATION_CONF] (NOLOCK)
										WHERE		[INTSECTION] = 'GREATPLAINS'
														AND [INTKEY] = 'ARFILTERCUST'
														AND [INTVALUE] = 'T' ) 
						BEGIN
								IF [dbo].[TMT_INTERF_HOLD_ORDER](@DOCID, NULL) = 1 
										BEGIN
												SET @HOLD_ORDER = 1
												GOTO THEUPDATE
										END
						END

				SELECT	@COMPANY = [dbo].[TMT_INTERF_DOC_COMPANY](@DOCID)

--get all distribution lines
				INSERT	INTO @TRX_DIST_DETAIL_TBL
								( [ACCOUNT] ,
									[DIST_TYPE] ,
									[DEBIT_AMOUNT] ,
									[CREDIT_AMOUNT] ,
									[DIST_REF] ,
									[TRAN_TYPE] ,
									[LINETYPE] ,
									[CHGCATEG] ,
									[ORDERID] ,
									[DOCID] ,
									[LINEID] ,
									[ACCOUNT_STRUCT]
								)
								SELECT	[ACCOUNT] ,
												[DIST_TYPE] ,
												[DEBIT_AMOUNT] ,
												[CREDIT_AMOUNT] ,
												[DIST_REF] ,
												[TRAN_TYPE] ,
												[LINETYPE] ,
												[CHGCATEG] ,
												[ORDERID] ,
												[DOCID] ,
												[LINEID] ,
												[ACCOUNT_STRUCT]
								FROM		[dbo].[TMT_INTERF_GP_AR_DOC_TRANS](@DOCID)



--apply account formatting
				SET @CURRID = 1
				SELECT	@LASTID = ISNULL(MAX([TEMPID]), 0) + 1
				FROM		@TRX_DIST_DETAIL_TBL
				WHILE @CURRID < @LASTID 
						BEGIN
								SELECT	@ACCOUNT = [ACCOUNT] ,
												@TRAN_TYPE = [TRAN_TYPE] ,
												@ACCOUNT_STRUCT = [ACCOUNT_STRUCT]
								FROM		@TRX_DIST_DETAIL_TBL
								WHERE		[TEMPID] = @CURRID

								SET @ACCOUNT_FORMATTED = @ACCOUNT

--use structure
								IF @USE_STRUCTURE = 1 
										BEGIN
												IF ISNULL(@ACCOUNT_STRUCT, '') <> '' 
														SET @ACCOUNT_FORMATTED = @ACCOUNT_STRUCT
										END
--use normal account
								ELSE 
										BEGIN
												IF @DOFORMAT_ACCOUNT = 1 
														EXEC [dbo].[USP_INTERF_ACCOUNT_COMPLETE] @ACCOUNT_FORMATTED OUTPUT,
																@ERROR_CODE OUTPUT, @ACCOUNT, 'INVOICE', --@ORDERTYPE,
																@TRAN_TYPE, --@TRAN_TYPE,
																NULL, --@SHOP_COSTC,
																NULL --@UNIT_COSTC

												IF @DOFORMAT_ACCOUNT_CTG = 1 
														EXEC [dbo].[USP_INTERF_GP_FORMATACCOUNT_CTG] @ACCOUNT_FORMATTED OUTPUT,
																@ERROR_CODE OUTPUT, @ACCOUNT_FORMATTED,
																'INVOICE', @TRAN_TYPE, @SHOP_DEPT, NULL --@UNIT_DEPT
										END --strucures not used

--add '-' to account number if needed
								EXEC @RETURN = [dbo].[SP_INTERF_GP_FORMATACCOUNT] @ACCOUNT_FORMATTED,
										@DOCID, @ACCOUNT_FORMATTED OUTPUT

								UPDATE	@TRX_DIST_DETAIL_TBL
								SET			[ACCOUNT_FORMATTED] = @ACCOUNT_FORMATTED
								WHERE		[TEMPID] = @CURRID

								SET @CURRID = @CURRID + 1
						END --@TRX_DIST_DETAIL_TBL



--------------------------------------
--get header totals

--non-credit subtype (use credit)
--not recv, cost, discount
				IF @ORDER_SUBTYPE <> 'CREDIT' 
						BEGIN
								INSERT	INTO @HEADER_TOTAL_TBL
												( [DIST_TYPE] ,
													[AMOUNT]
												)
												SELECT	[DIST_TYPE] ,
																( SUM([CREDIT_AMOUNT]) )
																- ( SUM([DEBIT_AMOUNT]) ) AS ADJ_CREDIT
												FROM		@TRX_DIST_DETAIL_TBL
												WHERE		[DIST_TYPE] NOT IN ( 3, 8, 10, 14, 15 )
												GROUP BY [DIST_TYPE]
						END --non-credit

--credit subtype (use debit)
--not recv, cost, discount
				ELSE 
						IF @ORDER_SUBTYPE = 'CREDIT' 
								BEGIN
										INSERT	INTO @HEADER_TOTAL_TBL
														( [DIST_TYPE] ,
															[AMOUNT]
														)
														SELECT	[DIST_TYPE] ,
																		( SUM([DEBIT_AMOUNT]) )
																		- ( SUM([CREDIT_AMOUNT]) ) AS ADJ_DEBIT
														FROM		@TRX_DIST_DETAIL_TBL
														WHERE		[DIST_TYPE] NOT IN ( 3, 8, 10, 14, 15 )
														GROUP BY [DIST_TYPE]
								END --credit

--non-credit subtype (use debit)
--discount
				IF @ORDER_SUBTYPE <> 'CREDIT' 
						BEGIN
								INSERT	INTO @HEADER_TOTAL_TBL
												( [DIST_TYPE] ,
													[AMOUNT]
												)
												SELECT	[DIST_TYPE] ,
																SUM([DEBIT_AMOUNT])
												FROM		@TRX_DIST_DETAIL_TBL
												WHERE		[DIST_TYPE] = 10
												GROUP BY [DIST_TYPE]
						END --non-credit discount

--credit subtype (use credit)
--discount
				ELSE 
						IF @ORDER_SUBTYPE = 'CREDIT' 
								BEGIN
										INSERT	INTO @HEADER_TOTAL_TBL
														( [DIST_TYPE] ,
															[AMOUNT]
														)
														SELECT	[DIST_TYPE] ,
																		SUM([CREDIT_AMOUNT])
														FROM		@TRX_DIST_DETAIL_TBL
														WHERE		[DIST_TYPE] = 10
														GROUP BY [DIST_TYPE]
								END --credit discount

--non-credit subtype (use credit)
--COGS
				IF @ORDER_SUBTYPE <> 'CREDIT' 
						BEGIN
								INSERT	INTO @HEADER_TOTAL_TBL
												( [DIST_TYPE] ,
													[AMOUNT]
												)
												SELECT	[DIST_TYPE] ,
																( SUM([DEBIT_AMOUNT]) )
																- ( SUM([CREDIT_AMOUNT]) )
												FROM		@TRX_DIST_DETAIL_TBL
												WHERE		[DIST_TYPE] = 14
												GROUP BY [DIST_TYPE]
						END --non-credit GOGS

--credit subtype (use debit)
--COGS
				ELSE 
						IF @ORDER_SUBTYPE = 'CREDIT' 
								BEGIN
										INSERT	INTO @HEADER_TOTAL_TBL
														( [DIST_TYPE] ,
															[AMOUNT]
														)
														SELECT	[DIST_TYPE] ,
																		( SUM([CREDIT_AMOUNT]) )
																		- ( SUM([DEBIT_AMOUNT]) )
														FROM		@TRX_DIST_DETAIL_TBL
														WHERE		[DIST_TYPE] = 14
														GROUP BY DIST_TYPE
								END --credit COGS

--get total amounts

				IF @ORDER_SUBTYPE <> 'CREDIT' 
						BEGIN
								IF @ORDER_SUBTYPE = 'REPAIR' 
										BEGIN
										   IF (SELECT Count(1) 		
										       FROM		@HEADER_TOTAL_TBL
												WHERE		[DIST_TYPE] = 20) > 0
                           BEGIN
												SELECT	@SALES_TOTAL = ISNULL([AMOUNT], 0)
												FROM		@HEADER_TOTAL_TBL
												WHERE		[DIST_TYPE] = 20
												SET @SALES_TOTAL = ISNULL(@SALES_TOTAL, 0)
												  END
												ELSE 
												  BEGIN
												   SET @SALES_TOTAL = 0
												  END  
												
																		
												
										END
								ELSE 
										BEGIN						

                      	SELECT	@SALES_TOTAL = ISNULL([AMOUNT], 0)
												FROM		@HEADER_TOTAL_TBL
												WHERE		[DIST_TYPE] = 9
												SET @SALES_TOTAL = ISNULL(@SALES_TOTAL, 0)
										END
									
										
								SELECT	@CREDIT_TOTAL = ISNULL([AMOUNT], 0)
								FROM		@HEADER_TOTAL_TBL
								WHERE		[DIST_TYPE] = 19
								SET @CREDIT_TOTAL = ISNULL(@CREDIT_TOTAL, 0)
								IF @CREDIT_TOTAL < 0 
										SET @CREDIT_TOTAL = @CREDIT_TOTAL * -1
								SET @SALES_TOTAL = @SALES_TOTAL - @CREDIT_TOTAL
								IF @SALES_TOTAL < 0 
										SET @SALES_TOTAL = @SALES_TOTAL * -1
						END
				ELSE 
						IF @ORDER_SUBTYPE = 'CREDIT' 
								SELECT	@SALES_TOTAL = ISNULL([AMOUNT], 0)
								FROM		@HEADER_TOTAL_TBL
								WHERE		[DIST_TYPE] = 19
	
--summarize taxes
				INSERT	INTO @TAX_DETAIL_TBL
								( [CHGCATEG] ,
									[TAX_ACCT] ,
									[DEBIT_AMT] ,
									[CREDIT_AMT] ,
									[TRAN_TYPE]
								)
								SELECT	[CHGCATEG] ,
												[ACCOUNT_FORMATTED] ,
												SUM([DEBIT_AMOUNT]) ,
												SUM([CREDIT_AMOUNT]) ,
												[TRAN_TYPE]
								FROM		@TRX_DIST_DETAIL_TBL
								WHERE		[DIST_TYPE] = 13
								GROUP BY [ACCOUNT_FORMATTED] ,
												[CHGCATEG] ,
												[TRAN_TYPE]
												
																										

--process taxes for tax detail table
				SET @CURRID = 1
				SELECT	@LASTID = ISNULL(MAX([TEMPID]), 0) + 1
				FROM		@TAX_DETAIL_TBL
				WHILE @CURRID < @LASTID 
						BEGIN
								SELECT	@ACCOUNT = [TAX_ACCT] ,
												@CHGCATEG = [CHGCATEG] ,
												@CREDIT_AMOUNT = [CREDIT_AMT] ,
												@DEBIT_AMOUNT = [DEBIT_AMT] ,
												@TRAN_TYPE = [TRAN_TYPE]
								FROM		@TAX_DETAIL_TBL
								WHERE		[TEMPID] = @CURRID
								
							

								IF @TRAN_TYPE = 'D' 
										SET @USE_AMOUNT = @DEBIT_AMOUNT
								ELSE 
										IF @TRAN_TYPE = 'C' 
												SET @USE_AMOUNT = @CREDIT_AMOUNT

--update amount temp TAX table
								UPDATE	@TAX_DETAIL_TBL
								SET			[AMOUNT] = ISNULL(@USE_AMOUNT, 0)
								WHERE		[TEMPID] = @CURRID

								SET @CURRID = @CURRID + 1
						END --while @LINE_DISC_TBL

				SELECT	@MISC_TOTAL = ISNULL([AMOUNT], 0)
				FROM		@HEADER_TOTAL_TBL
				WHERE		[DIST_TYPE] = 12
		
				
		
				IF ( @ORDER_SUBTYPE = 'CREDIT' )
						AND ( @MISC_TOTAL < 0 ) 
						BEGIN
--must reduce by misc.
								SET @SALES_TOTAL = @SALES_TOTAL + @MISC_TOTAL
--cannot put into header
								SET @MISC_TOTAL = 0
						END
						
				--IF ( @ORDER_SUBTYPE = 'REPAIR' )
				--		AND ( @MISC_TOTAL > 0 )  AND @MASTERSALES_TOTAL <> @SALES_TOTAL + @MISC_TOTAL
				--		BEGIN
				--				SET @SALES_TOTAL = @SALES_TOTAL + @MISC_TOTAL
				--		END						
						



				SELECT	@DISCOUNT_TOTAL = ISNULL([AMOUNT], 0)
				FROM		@HEADER_TOTAL_TBL
				WHERE		[DIST_TYPE] = 10

				SELECT	@COST_TOTAL = ISNULL([AMOUNT], 0)
				FROM		@HEADER_TOTAL_TBL
				WHERE		[DIST_TYPE] = 14

				SELECT	@FREIGHT_TOTAL = ISNULL([AMOUNT], 0)
				FROM		@HEADER_TOTAL_TBL
				WHERE		[DIST_TYPE] = 11

				SELECT	@TAX_TOTAL = SUM(ISNULL([AMOUNT], 0))
				FROM		@TAX_DETAIL_TBL

				SET @SALES_TOTAL = ISNULL(@SALES_TOTAL, 0)
				SET @DISCOUNT_TOTAL = ISNULL(@DISCOUNT_TOTAL, 0)
				SET @COST_TOTAL = ISNULL(@COST_TOTAL, 0)
				SET @FREIGHT_TOTAL = ISNULL(@FREIGHT_TOTAL, 0)
				SET @TAX_TOTAL = ISNULL(@TAX_TOTAL, 0)

--sum distributions for posting
				INSERT	INTO @TRX_DIST_SUMMARY_TBL
								( [ACCOUNT] ,
									[DIST_TYPE] ,
									[DEBIT_AMOUNT] ,
									[CREDIT_AMOUNT] ,
									[DIST_REF]
								)
								SELECT	[ACCOUNT_FORMATTED] ,
												[DIST_TYPE] ,
												SUM([DEBIT_AMOUNT]) ,
												SUM([CREDIT_AMOUNT]) ,
												[DIST_REF]
								FROM		@TRX_DIST_DETAIL_TBL
								GROUP BY [ACCOUNT_FORMATTED] ,
												[DIST_TYPE] ,
												[DIST_REF]
								ORDER BY [DIST_REF]

--------------------------------------
--insert entry record
				EXEC @RETURN = [dbo].[SP_INTERF_GP_AR_ENTRY_INS] @ENTRYID, @DOC_NO,
						@DOCID, @TRANSDATE, @BATCH_ID, @DOC_TYPE, @CUSTOMER, @INVOICE_DATE,
						@INVOICE_NO, @SALES_TOTAL, @DISCOUNT_TOTAL, @TAX_TOTAL,
						@FREIGHT_TOTAL, @MISC_TOTAL, @COST_TOTAL, @PO_NUM, @REFERENCE,
						@NOTE, @COMPANY, NULL, --flag
						@CURRENCYID, @SHOPID
						

						

				SET @ERRCODE = @@ERROR
				IF @ERRCODE <> 0 
						GOTO THEEXIT

---------------------------------------------------
--insert all the transctions into the table
				SET @DEBIT_AMT = 0
				SET @CREDIT_AMT = 0

				SET @CURRID = 1
				SELECT	@LASTID = ISNULL(MAX([TEMPID]), 0) + 1
				FROM		@TRX_DIST_SUMMARY_TBL
				WHILE @CURRID < @LASTID 
						BEGIN
								SELECT	@TEMPID = [TEMPID] ,
												@ACCOUNT_FORMATTED = [ACCOUNT] ,
												@DEBIT_AMT = [DEBIT_AMOUNT] ,
												@CREDIT_AMT = [CREDIT_AMOUNT] ,
												@DIST_TYPE = [DIST_TYPE] ,
												@DIST_REF = [DIST_REF]
								FROM		@TRX_DIST_SUMMARY_TBL
								WHERE		[TEMPID] = @CURRID

--balance out the amounts
								SET @USE_AMOUNT = @DEBIT_AMT - @CREDIT_AMT
								IF @USE_AMOUNT > 0 
										BEGIN
												SET @DEBIT_AMT = @USE_AMOUNT
												SET @CREDIT_AMT = 0
										END
								ELSE 
										IF @USE_AMOUNT < 0 
												BEGIN
														SET @USE_AMOUNT = @USE_AMOUNT * -1
														SET @CREDIT_AMT = @USE_AMOUNT
														SET @DEBIT_AMT = 0
												END
										ELSE 
												IF @USE_AMOUNT = 0 
														BEGIN
																SET @DEBIT_AMT = 0
																SET @CREDIT_AMT = 0
														END

--insert dist records
								IF ( ISNULL(@ACCOUNT_FORMATTED, '') <> '' )
										AND ( ( @DEBIT_AMT <> 0 )
													OR ( @CREDIT_AMT <> 0 )
												) 
										BEGIN
												EXEC @RETURN = [dbo].[SP_INTERF_GP_AR_DIST_INS] @ENTRYID,
														@DOC_NO, @ACCOUNT_FORMATTED, @DIST_TYPE,
														@DEBIT_AMT, @CREDIT_AMT, @DIST_REF
												SET @ERRCODE = @@ERROR
												IF @ERRCODE <> 0 
														GOTO THEEXIT
										END

								SET @CURRID = @CURRID + 1
						END --while @TRX_DIST_SUMMARY_TBL

--------------------------------
--insert tax records
				SET @CURRID = 1
				SELECT	@LASTID = ISNULL(MAX([TEMPID]), 0) + 1
				FROM		@TAX_DETAIL_TBL
				WHILE @CURRID < @LASTID 
						BEGIN
								SELECT	@CHGCATEG = [CHGCATEG] ,
												@AMOUNT = [AMOUNT] ,
												@ACCOUNT = [TAX_ACCT]
								FROM		@TAX_DETAIL_TBL
								WHERE		[TEMPID] = @CURRID

								IF ( @AMOUNT > 0 ) 
										BEGIN
												EXEC @RETURN = [dbo].[SP_INTERF_GP_AR_TAX_INS] @ENTRYID,
														@DOC_NO, @CHGCATEG, @AMOUNT, @SALES_TOTAL,
														@ACCOUNT
												SET @CURRID = @CURRID + 1
										END --while @TAX_DETAIL_TBL

								SET @ERRCODE = @@ERROR
								IF @ERRCODE <> 0 
										GOTO THEEXIT
						END

				THEUPDATE:
--update export status
				EXEC @RETURN = [dbo].[USP_TRANORDER_STATUS_UPDATE] @ERROR_CODE OUTPUT,
						@DOCID, @INVOICE_DATE, NULL, --@SECTION_ID,
						'0', --must pass a fake invoiceno
						@BATCH_ID, @EXPORTED_DATE, NULL

				SET @ERRCODE = @@ERROR
				IF @ERRCODE <> 0 
						GOTO THEEXIT

				IF @HOLD_ORDER = 1 
						UPDATE	[dbo].[ACCTTRANORDER_EXPORT]
						SET			EXPORT_STATUS = 'HOLD'
						WHERE		DOCID = @DOCID
										AND ISNULL(EXPORT_STATUS, '') <> 'HOLD'

				THEEXIT:
				SET @RETURN = @ERRCODE
				SET @ERROR_CODE = @RETURN

--PRINT '<< SP_INTERF_GP_TRX_AR_CREATE'
				IF @ERRCODE > 13000 
						RAISERROR(@ERRCODE,16,1)
				RETURN @RETURN

		END
--SP_INTERF_GP_TRX_AR_CREATE
GO
