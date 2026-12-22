----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 10/2/2014 MB (TASK: 393)
--- CHANGED 3/29/2012  MB Version Change
--- CHANGED 10/19/2011  MB PCR: Build
--- Created 07/01/2011
----------------------------------
CREATE FUNCTION [dbo].[TMT_INTERF_GP_AR_DOC_TRANS] ( @DOCID [INT] )
RETURNS @TRX_DIST_TBL TABLE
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
			[ACCOUNT_STRUCT] [VARCHAR](75) NULL
		)
AS 
		BEGIN

				DECLARE	@ERROR_CODE INT

				DECLARE	@DECIMALS INT
				DECLARE	@ORDER_SUBTYPE VARCHAR(12)
				DECLARE	@ORDERID INT
				DECLARE	@NEGATIVERO SMALLINT
				DECLARE	@CURRID [INT]
				DECLARE	@LASTID [INT]
				DECLARE	@TEMPID [INT]
				DECLARE	@LINEID [INT]
				DECLARE	@TRANSID [INT]
				DECLARE	@TOT_LINE_DISC [DECIMAL](15, 6)

--dist
				DECLARE	@ACCOUNT VARCHAR(75)
				DECLARE	@DIST_TYPE INT
				DECLARE	@TRAN_TYPE CHAR(1)
				DECLARE	@DEBIT_AMT DECIMAL(15, 6)
				DECLARE	@CREDIT_AMT DECIMAL(15, 6)
				DECLARE	@LINETYPE VARCHAR(12)
				DECLARE	@DIST_REF VARCHAR(30)
				DECLARE	@CHGCATEG VARCHAR(12)

				DECLARE	@COST_REF_DOCID [INT]
				DECLARE	@DEBIT_ACCT [VARCHAR](75)
				DECLARE	@CREDIT_ACCT [VARCHAR](75)
				DECLARE	@AMOUNT [DECIMAL](15, 6)
				DECLARE	@DISC_AMT [DECIMAL](15, 6)
				DECLARE	@AMOUNT_DISCOUNTED [DECIMAL](15, 6)
				DECLARE	@USE_ACCOUNT [VARCHAR](75)
				DECLARE	@USE_AMOUNT [DECIMAL](15, 6)
				DECLARE	@POST_TYPE [CHAR](1)
				DECLARE	@DEBIT_AMOUNT [DECIMAL](15, 6)
				DECLARE	@CREDIT_AMOUNT [DECIMAL](15, 6)
				DECLARE	@ACCOUNT_STRUCT [VARCHAR](75)
				DECLARE	@DEBIT_STRUCT [VARCHAR](75)
				DECLARE	@CREDIT_STRUCT [VARCHAR](75)
				DECLARE	@USE_STRUCT [VARCHAR](75)

--all transactions
				DECLARE	@ALL_TRX_TBL TABLE
						(
							[TEMPID] [INT] IDENTITY(1, 1)
														 NOT NULL ,
							[LINEID] [INT] NULL ,
							[DISC_LINEID] [INT] NULL ,
							[LINETYPE] [VARCHAR](12) NULL ,
							[CHGCATEG] [VARCHAR](12) NULL ,
							[DEBIT_ACCT] [VARCHAR](24) NULL ,
							[CREDIT_ACCT] [VARCHAR](24) NULL ,
							[DISC_ACCOUNTID] [VARCHAR](24) NULL ,
							[AMOUNT] [DECIMAL](15, 6) NULL ,
							[DISC_AMT] [DECIMAL](15, 6) NULL ,
							[DEBIT_STRUCT] [VARCHAR](75) NULL ,
							[CREDIT_STRUCT] [VARCHAR](75) NULL ,
							[DISC_STRUCT] [VARCHAR](75) NULL
						)
--all discounted lines
				DECLARE	@LINE_DISC_TBL TABLE
						(
							[TEMPID] [INT] IDENTITY(1, 1)
														 NOT NULL ,
							[LINEID] [INT] NULL ,
							[LINETYPE] [VARCHAR](12) NULL ,
							[CHGCATEG] [VARCHAR](12) NULL ,
							[DEBIT_ACCT] [VARCHAR](24) NULL ,
							[CREDIT_ACCT] [VARCHAR](24) NULL ,
							[AMOUNT] [DECIMAL](15, 6) NULL ,
							[AMOUNT_DISCOUNTED] [DECIMAL](15, 6) NULL ,
							[DISC_AMT] [DECIMAL](15, 6) NULL ,
							[DEBIT_STRUCT] [VARCHAR](75) NULL ,
							[CREDIT_STRUCT] [VARCHAR](75) NULL ,
							[DISC_STRUCT] [VARCHAR](75) NULL
						)

--discounts applied
				DECLARE	@DISC_TBL TABLE
						(
							[TEMPID] [INT] IDENTITY(1, 1)
														 NOT NULL ,
							[LINETYPE] [VARCHAR](12) NULL ,
							[DISC_ACCOUNTID] [VARCHAR](24) NULL ,
							[DISC_AMT] [DECIMAL](15, 6) NULL ,
							[DISC_STRUCT] [VARCHAR](75) NULL
						)

--cost lines
				DECLARE	@COST_TRX_TBL TABLE
						(
							[TEMPID] [INT] IDENTITY(1, 1)
														 NOT NULL ,
							[AMOUNT] [DECIMAL](15, 6) NULL ,
							[DEBIT_ACCT] [VARCHAR](24) NULL ,
							[CREDIT_ACCT] [VARCHAR](24) NULL ,
							[LINEID] [INT] NULL ,
							[LINETYPE] [VARCHAR](12) NULL ,
							[CHGCATEG] [VARCHAR](12) NULL ,
							[DEBIT_STRUCT] [VARCHAR](75) NULL ,
							[CREDIT_STRUCT] [VARCHAR](75) NULL
						)

				SET @NEGATIVERO = 0
				SET @COST_REF_DOCID = NULL
				SET @DECIMALS = 2
				SET @ERROR_CODE = 0

				SELECT	@ORDERID = [ORDERID] ,
								@ORDER_SUBTYPE = [ORDER_SUBTYPE]
				FROM		[dbo].[ACCTTRANORDER] (NOLOCK)
				WHERE		[DOCID] = @DOCID

--get discounted rec. data
--insert debits and credits
				INSERT	INTO @ALL_TRX_TBL
								( [LINEID] ,
									[DISC_LINEID] ,
									[LINETYPE] ,
									[CHGCATEG] ,
									[DEBIT_ACCT] ,
									[CREDIT_ACCT] ,
									[DISC_ACCOUNTID] ,
									[AMOUNT] ,
									[DISC_AMT] ,
									[DEBIT_STRUCT] ,
									[CREDIT_STRUCT] ,
									[DISC_STRUCT]
								)
								SELECT	ATAR_D.[LINEID] ,
												LDIS.[DISC_LINEID] ,
												ATAR_D.[LINETYPE] ,
												ATAR_D.[CHGCATEG] ,
												ATAR_D.[ACCOUNTID] ,
												ATAR_C.[ACCOUNTID] ,
												( SELECT TOP 1
																		[ACCOUNTID]
													FROM			[dbo].[ACCTTRANAR]
													WHERE			[DOCID] = @DOCID
																		AND [LINEID] = LDIS.[DISC_LINEID]
														-- this has to be the changed for TASK: 393
																		AND TRAN_TYPE = 'C'
																		AND LINETYPE = 'DISCOUNT'
														-- end of the change																		
													
												) ,
												ROUND(ATAR_D.[SALES], @DECIMALS) ,
												ROUND(LDIS.[DISC_AMT], @DECIMALS) ,
												ATAR_D.[ACCOUNTSTRUCT] ,
												ATAR_C.[ACCOUNTSTRUCT] ,
												( SELECT TOP 1
																		[ACCOUNTSTRUCT]
													FROM			[dbo].[ACCTTRANAR]
													WHERE			[DOCID] = @DOCID
																		AND [LINEID] = LDIS.[DISC_LINEID]
														-- this has to be the changed for TASK: 393
																		AND TRAN_TYPE = 'C'
																		AND LINETYPE = 'DISCOUNT'
														-- end of the change																		
													
												)
								FROM		[dbo].[ACCTTRANAR] ATAR_D ( NOLOCK )
												LEFT OUTER JOIN [dbo].[ACCTTRANAR] ATAR_C ON ATAR_C.[DOCID] = @DOCID
																															AND ATAR_C.[LINEID] = ATAR_D.[LINEID]
																															AND ATAR_C.[TRAN_TYPE] = 'C'
												LEFT OUTER JOIN [dbo].[TMT_INVOICE_LINES_DISCOUNTS](@ORDERID) LDIS ON ATAR_D.[DOCID] = @DOCID
																															AND ATAR_D.[LINEID] = LDIS.[LINEID]
								WHERE		ATAR_D.[DOCID] = @DOCID
												AND ATAR_D.[TRAN_TYPE] = 'D'
								ORDER BY ATAR_D.[LINETYPE]

--trx lines
				INSERT	INTO @LINE_DISC_TBL
								( [LINEID] ,
									[LINETYPE] ,
									[CHGCATEG] ,
									[DEBIT_ACCT] ,
									[CREDIT_ACCT] ,
									[AMOUNT] ,
									[AMOUNT_DISCOUNTED] ,
									[DISC_AMT] ,
									[DEBIT_STRUCT] ,
									[CREDIT_STRUCT]
								)
								SELECT --DISTINCT
												[LINEID] ,
												[LINETYPE] ,
												[CHGCATEG] ,
												[DEBIT_ACCT] ,
												[CREDIT_ACCT] ,
												[AMOUNT] ,
												[AMOUNT] ,
												0 ,
												[DEBIT_STRUCT] ,
												[CREDIT_STRUCT]
								FROM		@ALL_TRX_TBL
								WHERE		[LINETYPE] <> 'DISCOUNT'
								ORDER BY [LINETYPE]

				IF @ORDER_SUBTYPE = 'REPAIR' 
						BEGIN
								SELECT	@AMOUNT = SUM([AMOUNT])
								FROM		@ALL_TRX_TBL
								WHERE		[LINETYPE] <> 'DISCOUNT'
								IF @AMOUNT < 0 
										BEGIN
												SET @NEGATIVERO = 1
												SET @ORDER_SUBTYPE = 'CREDIT'
										END
						END

--process receivables
				SET @CURRID = 1
				SELECT	@LASTID = ISNULL(MAX([TEMPID]), 0) + 1
				FROM		@LINE_DISC_TBL
				WHILE @CURRID < @LASTID 
						BEGIN
								SELECT	@LINEID = [LINEID]
								FROM		@LINE_DISC_TBL
								WHERE		[TEMPID] = @CURRID
--get total line discounts
								SELECT	@TOT_LINE_DISC = ROUND(SUM(ISNULL([DISC_AMT], 0)),
																							 @DECIMALS)
								FROM		@ALL_TRX_TBL
								WHERE		[LINEID] = @LINEID

--apply line discounts
								IF ( SELECT	ISNULL([AMOUNT], 0)
										 FROM		@LINE_DISC_TBL
										 WHERE	[TEMPID] = @CURRID
									 ) > 0 
										UPDATE	@LINE_DISC_TBL
										SET			[AMOUNT_DISCOUNTED] = [AMOUNT]
														- ISNULL(@TOT_LINE_DISC, 0) ,
														[DISC_AMT] = @TOT_LINE_DISC
										WHERE		[TEMPID] = @CURRID
								ELSE 
										IF ( SELECT	ISNULL([AMOUNT], 0)
												 FROM		@LINE_DISC_TBL
												 WHERE	[TEMPID] = @CURRID
											 ) < 0 
												UPDATE	@LINE_DISC_TBL
												SET			[AMOUNT_DISCOUNTED] = [AMOUNT]
																+ ISNULL(@TOT_LINE_DISC, 0) ,
																[DISC_AMT] = @TOT_LINE_DISC
												WHERE		[TEMPID] = @CURRID

								SELECT	@LINEID = [LINEID] ,
												@LINETYPE = [LINETYPE] ,
												@CHGCATEG = [CHGCATEG] ,
												@DEBIT_ACCT = [DEBIT_ACCT] ,
												@CREDIT_ACCT = [CREDIT_ACCT] ,
												@AMOUNT = [AMOUNT] ,
												@AMOUNT_DISCOUNTED = [AMOUNT_DISCOUNTED] ,
												@DISC_AMT = [DISC_AMT] ,
												@DEBIT_STRUCT = [DEBIT_STRUCT] ,
												@CREDIT_STRUCT = [CREDIT_STRUCT]
								FROM		@LINE_DISC_TBL
								WHERE		[TEMPID] = @CURRID

--not credit
								IF @ORDER_SUBTYPE <> 'CREDIT' 
										BEGIN
												IF @AMOUNT > 0 
														BEGIN
																SET @POST_TYPE = 'D'
																SET @USE_ACCOUNT = @DEBIT_ACCT
																SET @USE_STRUCT = @DEBIT_STRUCT
																SET @USE_AMOUNT = @AMOUNT_DISCOUNTED
																SET @DIST_REF = 'Receivables'
																SET @DIST_TYPE = 3
														END
--switch acct.
												ELSE 
														IF @AMOUNT < 0 
																BEGIN
																		SET @POST_TYPE = 'C'
																		SET @USE_ACCOUNT = @DEBIT_ACCT
																		SET @USE_STRUCT = @DEBIT_STRUCT
																		SET @USE_AMOUNT = @AMOUNT_DISCOUNTED
																		SET @DIST_REF = 'Receivables'
																		SET @DIST_TYPE = 3
																END
										END --not credit

--credit
								ELSE 
										IF ( @ORDER_SUBTYPE = 'CREDIT' )
												AND ( @NEGATIVERO = 0 ) 
												BEGIN
														IF @AMOUNT < 0 
																BEGIN
																		SET @POST_TYPE = 'C'
																		SET @USE_ACCOUNT = @CREDIT_ACCT
																		SET @USE_STRUCT = @CREDIT_STRUCT
																		SET @USE_AMOUNT = @AMOUNT_DISCOUNTED
																		SET @DIST_REF = 'Receivables'
																		SET @DIST_TYPE = 3
																END
--switch acct.
														ELSE 
																IF @AMOUNT > 0 
																		BEGIN
																				SET @POST_TYPE = 'D'
																				SET @USE_ACCOUNT = @CREDIT_ACCT
																				SET @USE_STRUCT = @CREDIT_STRUCT
																				SET @USE_AMOUNT = @AMOUNT_DISCOUNTED
																				SET @DIST_REF = 'CRMEMO'
																				SET @DIST_TYPE = 19
																		END
												END --credit

--credit and negativero
										ELSE 
												IF ( @ORDER_SUBTYPE = 'CREDIT' )
														AND ( @NEGATIVERO = 1 ) 
														BEGIN
--switch acct., expected
																IF @AMOUNT < 0 
																		BEGIN
																				SET @POST_TYPE = 'C'
																				SET @USE_ACCOUNT = @DEBIT_ACCT
																				SET @USE_STRUCT = @DEBIT_STRUCT
																				SET @USE_AMOUNT = @AMOUNT_DISCOUNTED
																				SET @DIST_REF = 'Receivables'
																				SET @DIST_TYPE = 3
																		END
--no switch acct.
																ELSE 
																		IF @AMOUNT > 0 
																				BEGIN
																						SET @POST_TYPE = 'D'
																						SET @USE_ACCOUNT = @DEBIT_ACCT
																						SET @USE_STRUCT = @DEBIT_STRUCT
																						SET @USE_AMOUNT = @AMOUNT_DISCOUNTED
																						SET @DIST_REF = 'CRMEMO'
																						SET @DIST_TYPE = 19
																				END
														END --credit and negativero

--insert into temp dist table
								IF @USE_AMOUNT < 0 
										SET @USE_AMOUNT = @USE_AMOUNT * -1

								IF @POST_TYPE = 'D' 
										BEGIN
												SET @DEBIT_AMOUNT = @USE_AMOUNT
												SET @CREDIT_AMOUNT = 0
												SET @ACCOUNT = @USE_ACCOUNT
												SET @ACCOUNT_STRUCT = @USE_STRUCT
										END
								ELSE 
										IF @POST_TYPE = 'C' 
												BEGIN
														SET @CREDIT_AMOUNT = @USE_AMOUNT
														SET @DEBIT_AMOUNT = 0
														SET @ACCOUNT = @USE_ACCOUNT
														SET @ACCOUNT_STRUCT = @USE_STRUCT
												END

								IF ( @DEBIT_AMOUNT <> 0 )
										OR ( @CREDIT_AMOUNT <> 0 ) 
										BEGIN
												INSERT	INTO @TRX_DIST_TBL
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
												VALUES	( @ACCOUNT ,
																	@DIST_TYPE ,
																	@DEBIT_AMOUNT ,
																	@CREDIT_AMOUNT ,
																	@DIST_REF ,
																	@POST_TYPE ,
																	@LINETYPE ,
																	@CHGCATEG ,
																	@ORDERID ,
																	@DOCID ,
																	@LINEID ,
																	@ACCOUNT_STRUCT
																)
										END --insert trx

								SET @CURRID = @CURRID + 1
						END --ALL_TRX

--process sales
				SET @CURRID = 1
				SELECT	@LASTID = ISNULL(MAX([TEMPID]), 0) + 1
				FROM		@LINE_DISC_TBL
				WHILE @CURRID < @LASTID 
						BEGIN

								SELECT	@LINEID = [LINEID] ,
												@LINETYPE = [LINETYPE] ,
												@CHGCATEG = [CHGCATEG] ,
												@DEBIT_ACCT = [DEBIT_ACCT] ,
												@CREDIT_ACCT = [CREDIT_ACCT] ,
												@AMOUNT = [AMOUNT] ,
												@AMOUNT_DISCOUNTED = [AMOUNT_DISCOUNTED] ,
												@DISC_AMT = [DISC_AMT] ,
												@DEBIT_STRUCT = [DEBIT_STRUCT] ,
												@CREDIT_STRUCT = [CREDIT_STRUCT]
								FROM		@LINE_DISC_TBL
								WHERE		[TEMPID] = @CURRID

								IF NOT ( @LINETYPE IN ( 'PART', 'LABOR', 'SERVICES', 'FUEL' ) ) 
										BEGIN
												SET @CURRID = @CURRID + 1
												SET @AMOUNT = 0
												SET @AMOUNT_DISCOUNTED = 0
												CONTINUE
										END

--not credit
								IF @ORDER_SUBTYPE <> 'CREDIT' 
										BEGIN
												IF @ORDER_SUBTYPE = 'REPAIR' 
														BEGIN
																SET @DIST_REF = 'Service'
																SET @DIST_TYPE = 20
														END
												ELSE 
														BEGIN
																SET @DIST_REF = 'Sales'
																SET @DIST_TYPE = 9
														END
												IF @AMOUNT > 0 
														BEGIN
																SET @POST_TYPE = 'C'
																SET @USE_ACCOUNT = @CREDIT_ACCT
																SET @USE_STRUCT = @CREDIT_STRUCT
																SET @USE_AMOUNT = @AMOUNT
														END
--switch acct.
												ELSE 
														IF @AMOUNT < 0 
																BEGIN
																		SET @POST_TYPE = 'D'
																		SET @USE_ACCOUNT = @CREDIT_ACCT
																		SET @USE_STRUCT = @CREDIT_STRUCT
																		SET @USE_AMOUNT = @AMOUNT_DISCOUNTED
																END
										END --not credit

--credit
								ELSE 
										IF ( @ORDER_SUBTYPE = 'CREDIT' )
												AND ( @NEGATIVERO = 0 ) 
												BEGIN
														IF @AMOUNT < 0 
																BEGIN
																		SET @POST_TYPE = 'D'
																		SET @USE_ACCOUNT = @DEBIT_ACCT
																		SET @USE_STRUCT = @DEBIT_STRUCT
																		SET @USE_AMOUNT = @AMOUNT
																		SET @DIST_REF = 'CRMEMO'
																		SET @DIST_TYPE = 19
																END
--switch acct.
														ELSE 
																IF @AMOUNT > 0 
																		BEGIN
																				SET @POST_TYPE = 'C'
																				SET @USE_ACCOUNT = @DEBIT_ACCT
																				SET @USE_STRUCT = @DEBIT_STRUCT
																				SET @USE_AMOUNT = @AMOUNT
																				SET @DIST_REF = 'Sales'
																				SET @DIST_TYPE = 3
																		END
												END --credit

--credit and negativero
										ELSE 
												IF ( @ORDER_SUBTYPE = 'CREDIT' )
														AND ( @NEGATIVERO = 1 ) 
														BEGIN
--switch acct., expected
																IF @AMOUNT < 0 
																		BEGIN
																				SET @POST_TYPE = 'D'
																				SET @USE_ACCOUNT = @CREDIT_ACCT
																				SET @USE_STRUCT = @CREDIT_STRUCT
																				SET @USE_AMOUNT = @AMOUNT
																				SET @DIST_REF = 'CRMEMO'
																				SET @DIST_TYPE = 19
																		END
--no switch acct.
																ELSE 
																		IF @AMOUNT > 0 
																				BEGIN
																						SET @POST_TYPE = 'C'
																						SET @USE_ACCOUNT = @CREDIT_ACCT
																						SET @USE_STRUCT = @CREDIT_STRUCT
																						SET @USE_AMOUNT = @AMOUNT
																						SET @DIST_REF = 'Sales'
																						SET @DIST_TYPE = 3
																				END
														END --credit and negativero

--insert into temp dist table
								IF @USE_AMOUNT < 0 
										SET @USE_AMOUNT = @USE_AMOUNT * -1

								IF @POST_TYPE = 'D' 
										BEGIN
												SET @DEBIT_AMOUNT = @USE_AMOUNT
												SET @CREDIT_AMOUNT = 0
												SET @ACCOUNT = @USE_ACCOUNT
												SET @ACCOUNT_STRUCT = @USE_STRUCT
										END
								ELSE 
										IF @POST_TYPE = 'C' 
												BEGIN
														SET @CREDIT_AMOUNT = @USE_AMOUNT
														SET @DEBIT_AMOUNT = 0
														SET @ACCOUNT = @USE_ACCOUNT
														SET @ACCOUNT_STRUCT = @USE_STRUCT
												END

								IF ( @DEBIT_AMOUNT <> 0 )
										OR ( @CREDIT_AMOUNT <> 0 ) 
										BEGIN
												INSERT	INTO @TRX_DIST_TBL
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
												VALUES	( @ACCOUNT ,
																	@DIST_TYPE ,
																	@DEBIT_AMOUNT ,
																	@CREDIT_AMOUNT ,
																	@DIST_REF ,
																	@POST_TYPE ,
																	@LINETYPE ,
																	@CHGCATEG ,
																	@ORDERID ,
																	@DOCID ,
																	@LINEID ,
																	@ACCOUNT_STRUCT
																)
										END --insert trx

								SET @CURRID = @CURRID + 1
						END --ALL_TRX

--process non-sales
				SET @CURRID = 1
				SELECT	@LASTID = ISNULL(MAX([TEMPID]), 0) + 1
				FROM		@LINE_DISC_TBL
				WHILE @CURRID < @LASTID 
						BEGIN

								SELECT	@LINEID = [LINEID] ,
												@LINETYPE = [LINETYPE] ,
												@CHGCATEG = [CHGCATEG] ,
												@DEBIT_ACCT = [DEBIT_ACCT] ,
												@CREDIT_ACCT = [CREDIT_ACCT] ,
												@AMOUNT = [AMOUNT] ,
												@DISC_AMT = [DISC_AMT] ,
												@DEBIT_STRUCT = [DEBIT_STRUCT] ,
												@CREDIT_STRUCT = [CREDIT_STRUCT]
								FROM		@LINE_DISC_TBL
								WHERE		[TEMPID] = @CURRID

								IF NOT ( @LINETYPE IN ( 'TAX', 'FREIGHT', 'FEE' ) ) 
										BEGIN
												SET @CURRID = @CURRID + 1
												SET @AMOUNT = 0
												CONTINUE
										END

								SET @USE_AMOUNT = @AMOUNT

								IF @LINETYPE = 'TAX' 
										BEGIN
												SET @DIST_REF = 'TAX'
												SET @DIST_TYPE = 13
										END
								ELSE 
										IF @LINETYPE = 'FREIGHT' 
												BEGIN
														SET @DIST_REF = 'FREIGHT'
														SET @DIST_TYPE = 11
												END
										ELSE 
												IF @LINETYPE = 'FEE' 
														BEGIN
																SET @DIST_REF = 'Misc/FEE'
																SET @DIST_TYPE = 12
														END
												ELSE 
														BEGIN
																SET @DIST_REF = 'Unknown'
																SET @DIST_TYPE = 8
														END

--not credit
								IF @ORDER_SUBTYPE <> 'CREDIT' 
										BEGIN
												IF @AMOUNT > 0 
														BEGIN
																SET @POST_TYPE = 'C'
																SET @USE_ACCOUNT = @CREDIT_ACCT
																SET @USE_STRUCT = @CREDIT_STRUCT
																SET @USE_AMOUNT = @AMOUNT
														END
--switch account
												ELSE 
														BEGIN
																SET @POST_TYPE = 'D'
																SET @USE_ACCOUNT = @CREDIT_ACCT
																SET @USE_STRUCT = @CREDIT_STRUCT
																SET @USE_AMOUNT = @AMOUNT
														END
										END --not credit


--credit
								ELSE 
										IF ( @ORDER_SUBTYPE = 'CREDIT' )
												AND ( @NEGATIVERO = 0 ) 
												BEGIN
														IF @AMOUNT < 0 
																BEGIN
																		SET @POST_TYPE = 'D'
																		SET @USE_ACCOUNT = @DEBIT_ACCT
																		SET @USE_STRUCT = @DEBIT_STRUCT
																		SET @USE_AMOUNT = @AMOUNT
																END

--no switch acct.
														ELSE 
																IF @AMOUNT > 0 
																		BEGIN
																				SET @POST_TYPE = 'C'
																				SET @USE_ACCOUNT = @CREDIT_ACCT
																				SET @USE_STRUCT = @CREDIT_STRUCT
																				SET @USE_AMOUNT = @AMOUNT
																		END
												END --credit

--credit and negativero
										ELSE 
												IF ( @ORDER_SUBTYPE = 'CREDIT' )
														AND ( @NEGATIVERO = 1 ) 
														BEGIN
--switch acct., expected
																IF @AMOUNT < 0 
																		BEGIN
																				SET @POST_TYPE = 'D'
																				SET @USE_ACCOUNT = @CREDIT_ACCT
																				SET @USE_STRUCT = @CREDIT_STRUCT
																				SET @USE_AMOUNT = @AMOUNT
																		END
--no switch acct.
																ELSE 
																		IF @AMOUNT > 0 
																				BEGIN
																						SET @POST_TYPE = 'C'
																						SET @USE_ACCOUNT = @CREDIT_ACCT
																						SET @USE_STRUCT = @CREDIT_STRUCT
																						SET @USE_AMOUNT = @AMOUNT
																				END
														END --credit and negativero

--insert into temp dist table
								IF @USE_AMOUNT < 0 
										SET @USE_AMOUNT = @USE_AMOUNT * -1

								IF @POST_TYPE = 'D' 
										BEGIN
												SET @DEBIT_AMOUNT = @USE_AMOUNT
												SET @CREDIT_AMOUNT = 0
												SET @ACCOUNT = @USE_ACCOUNT
												SET @ACCOUNT_STRUCT = @USE_STRUCT
										END
								ELSE 
										IF @POST_TYPE = 'C' 
												BEGIN
														SET @CREDIT_AMOUNT = @USE_AMOUNT
														SET @DEBIT_AMOUNT = 0
														SET @ACCOUNT = @USE_ACCOUNT
														SET @ACCOUNT_STRUCT = @USE_STRUCT
												END

								IF ( @DEBIT_AMOUNT <> 0 )
										OR ( @CREDIT_AMOUNT <> 0 ) 
										BEGIN
												INSERT	INTO @TRX_DIST_TBL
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
												VALUES	( @ACCOUNT ,
																	@DIST_TYPE ,
																	@DEBIT_AMOUNT ,
																	@CREDIT_AMOUNT ,
																	@DIST_REF ,
																	@POST_TYPE ,
																	@LINETYPE ,
																	@CHGCATEG ,
																	@ORDERID ,
																	@DOCID ,
																	@LINEID ,
																	@ACCOUNT_STRUCT
																)
										END --insert trx

								SET @CURRID = @CURRID + 1
						END --ALL_TRX

--disc. lines for trade discount
				INSERT	INTO @DISC_TBL
								( [LINETYPE] ,
									[DISC_ACCOUNTID] ,
									[DISC_AMT] ,
									[DISC_STRUCT]
								)
								SELECT	[LINETYPE] ,
												[DISC_ACCOUNTID] ,
												SUM([DISC_AMT]) AS DISC_AMT ,
												[DISC_STRUCT]
								FROM		@ALL_TRX_TBL
								WHERE		[LINETYPE] <> 'DISCOUNT'
												AND [DISC_AMT] > 0
												AND ISNULL([DISC_ACCOUNTID], '') <> ''
								GROUP BY [DISC_ACCOUNTID] ,
												[LINETYPE] ,
												[DISC_STRUCT]

--get applied discount trx
				SET @DIST_TYPE = 10
				SET @DIST_REF = 'Trade discount'
				SET @CURRID = 1
				SELECT	@LASTID = ISNULL(MAX([TEMPID]), 0) + 1
				FROM		@DISC_TBL
				WHILE @CURRID < @LASTID 
						BEGIN

								SELECT	@USE_ACCOUNT = [DISC_ACCOUNTID] ,
												@USE_STRUCT = [DISC_STRUCT] ,
												@USE_AMOUNT = [DISC_AMT] ,
												@LINETYPE = [LINETYPE]
								FROM		@DISC_TBL
								WHERE		[TEMPID] = @CURRID

								SELECT	@CREDIT_ACCT = [CREDIT_ACCT] ,
												@CREDIT_STRUCT = [CREDIT_STRUCT] ,
												@DISC_AMT = [DISC_AMT]
								FROM		@LINE_DISC_TBL
								WHERE		[TEMPID] = @CURRID

--not credit
								IF @ORDER_SUBTYPE <> 'CREDIT' 
										SET @POST_TYPE = 'D'

--credit
								ELSE 
										IF ( @ORDER_SUBTYPE = 'CREDIT' ) 
												SET @POST_TYPE = 'C'

--insert into temp dist table
								IF @USE_AMOUNT < 0 
										SET @USE_AMOUNT = @USE_AMOUNT * -1

								IF @POST_TYPE = 'D' 
										BEGIN
												SET @DEBIT_AMOUNT = @USE_AMOUNT
												SET @CREDIT_AMOUNT = 0
												SET @ACCOUNT = @USE_ACCOUNT
												SET @ACCOUNT_STRUCT = @USE_STRUCT
										END
								ELSE 
										IF @POST_TYPE = 'C' 
												BEGIN
														SET @CREDIT_AMOUNT = @USE_AMOUNT
														SET @DEBIT_AMOUNT = 0
														SET @ACCOUNT = @USE_ACCOUNT
														SET @ACCOUNT_STRUCT = @USE_STRUCT
												END

								IF ( @DEBIT_AMOUNT <> 0 )
										OR ( @CREDIT_AMOUNT <> 0 ) 
										BEGIN
												INSERT	INTO @TRX_DIST_TBL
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
												VALUES	( @ACCOUNT ,
																	@DIST_TYPE ,
																	@DEBIT_AMOUNT ,
																	@CREDIT_AMOUNT ,
																	@DIST_REF ,
																	@POST_TYPE ,
																	@LINETYPE ,
																	NULL ,
																	@ORDERID ,
																	@DOCID ,
																	@LINEID ,
																	@ACCOUNT_STRUCT
																)
										END --insert trx

								SET @CURRID = @CURRID + 1
						END --@DISC_TBL

--add Cost of Goods Sold
--only for Direct Sale and Credit Invoices
				IF @ORDER_SUBTYPE IN ( 'DIRECTSALE', 'CREDIT' )
						AND ( @NEGATIVERO = 0 ) 
						BEGIN
								SELECT	@COST_REF_DOCID = [DOCID]
								FROM		[dbo].[ACCTTRANORDER] (NOLOCK)
								WHERE		ORDERID = ( SELECT	REFORDERID
																		FROM		[dbo].[ORDERS] (NOLOCK)
																		WHERE		[ORDERID] = ( SELECT
																															[ORDERID]
																													FROM
																															[dbo].[ACCTTRANORDER] (NOLOCK)
																													WHERE
																															[DOCID] = @DOCID
																												)
																	)

								INSERT	INTO @COST_TRX_TBL
												( [AMOUNT] ,
													[DEBIT_ACCT] ,
													[CREDIT_ACCT] ,
													[LINEID] ,
													[LINETYPE] ,
													[CHGCATEG] ,
													[DEBIT_STRUCT] ,
													[CREDIT_STRUCT]
												)
												SELECT	AR_D.[SALES] ,
																AR_D.[ACCOUNTID] ,
																AR_C.[ACCOUNTID] ,
																AR_D.[LINEID] ,
																AR_D.[LINETYPE] ,
																AR_D.[CHGCATEG] ,
																AR_D.[ACCOUNTSTRUCT] ,
																AR_C.[ACCOUNTSTRUCT]
												FROM		[dbo].[ACCTTRANAR] AR_D ( NOLOCK )
																LEFT OUTER JOIN [dbo].[ACCTTRANAR] AR_C ( NOLOCK ) ON AR_C.[DOCID] = @COST_REF_DOCID
																															AND AR_C.[LINEID] = AR_D.[LINEID]
																															AND AR_C.[TRAN_TYPE] = 'C'
												WHERE		AR_D.[DOCID] = @COST_REF_DOCID
																AND AR_D.[TRAN_TYPE] = 'D'

								SET @CURRID = 1
								SELECT	@LASTID = ISNULL(MAX([TEMPID]), 0) + 1
								FROM		@COST_TRX_TBL
								WHILE @CURRID < @LASTID 
										BEGIN
												SELECT	@AMOUNT = [AMOUNT] ,
																@DEBIT_ACCT = [DEBIT_ACCT] ,
																@CREDIT_ACCT = [CREDIT_ACCT] ,
																@LINEID = [LINEID] ,
																@LINETYPE = [LINETYPE] ,
																@CHGCATEG = [CHGCATEG] ,
																@DEBIT_STRUCT = [DEBIT_STRUCT] ,
																@CREDIT_STRUCT = [CREDIT_STRUCT]
												FROM		@COST_TRX_TBL
												WHERE		[TEMPID] = @CURRID

												SET @DIST_TYPE = 14
												SET @DIST_REF = 'COGS'
--not credit
												IF @ORDER_SUBTYPE <> 'CREDIT' 
														BEGIN
																IF @AMOUNT > 0 
																		BEGIN
																				SET @POST_TYPE = 'D'
																				SET @USE_ACCOUNT = @DEBIT_ACCT
																				SET @USE_STRUCT = @DEBIT_STRUCT
																		END
--switch acct.
																ELSE 
																		IF @AMOUNT < 0 
																				BEGIN
																						SET @POST_TYPE = 'C'
																						SET @USE_ACCOUNT = @DEBIT_ACCT
																						SET @USE_STRUCT = @DEBIT_STRUCT
																				END
														END --not credit
--credit
												ELSE 
														IF @ORDER_SUBTYPE = 'CREDIT' 
																BEGIN
																		IF @AMOUNT < 0 
																				BEGIN
																						SET @POST_TYPE = 'D'
																						SET @USE_ACCOUNT = @DEBIT_ACCT
																						SET @USE_STRUCT = @DEBIT_STRUCT
																						IF @LINETYPE IN ( 'PART', 'FUEL' ) 
																								BEGIN
																										SET @DIST_TYPE = 15
																										SET @DIST_REF = 'INV'
																								END
																						ELSE 
																								BEGIN
																										SET @DIST_TYPE = 8
																										SET @DIST_REF = 'OTHER'
																								END
																				END
--switch acct.
																		ELSE 
																				IF @AMOUNT > 0 
																						BEGIN
																								SET @POST_TYPE = 'C'
																								SET @USE_ACCOUNT = @DEBIT_ACCT
																								SET @USE_STRUCT = @DEBIT_STRUCT
																								SET @DIST_TYPE = 14
																								SET @DIST_REF = 'COGS'
																						END
																END --credit

												IF @POST_TYPE = 'D' 
														BEGIN
																SET @DEBIT_AMOUNT = @AMOUNT
																SET @CREDIT_AMOUNT = 0
																SET @ACCOUNT = @USE_ACCOUNT
																SET @ACCOUNT_STRUCT = @USE_STRUCT
														END
												ELSE 
														IF @POST_TYPE = 'C' 
																BEGIN
																		SET @CREDIT_AMOUNT = @AMOUNT
																		SET @DEBIT_AMOUNT = 0
																		SET @ACCOUNT = @USE_ACCOUNT
																		SET @ACCOUNT_STRUCT = @USE_STRUCT
																END

												IF @DEBIT_AMOUNT < 0 
														SET @DEBIT_AMOUNT = @DEBIT_AMOUNT * -1
												IF @CREDIT_AMOUNT < 0 
														SET @CREDIT_AMOUNT = @CREDIT_AMOUNT * -1

												IF ( @AMOUNT <> 0 ) 
														BEGIN
--debit
																INSERT	INTO @TRX_DIST_TBL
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
																VALUES	( @ACCOUNT ,
																					@DIST_TYPE ,
																					@DEBIT_AMOUNT ,
																					@CREDIT_AMOUNT ,
																					@DIST_REF ,
																					@POST_TYPE ,
																					@LINETYPE ,
																					@CHGCATEG ,
																					@ORDERID ,
																					@DOCID ,
																					@LINEID ,
																					@ACCOUNT_STRUCT
																				)

--credit
																IF @LINETYPE IN ( 'PART', 'FUEL' ) 
																		BEGIN
																				SET @DIST_TYPE = 15
																				SET @DIST_REF = 'INV'
																		END
																ELSE 
																		BEGIN
																				SET @DIST_TYPE = 8
																				SET @DIST_REF = 'OTHER'
																		END
--not credit
																IF @ORDER_SUBTYPE <> 'CREDIT' 
																		BEGIN
																				IF @AMOUNT > 0 
																						BEGIN
																								SET @POST_TYPE = 'C'
																								SET @USE_ACCOUNT = @CREDIT_ACCT
																								SET @USE_STRUCT = @CREDIT_STRUCT
																						END
--switch acct.
																				ELSE 
																						IF @AMOUNT < 0 
																								BEGIN
																										SET @POST_TYPE = 'D'
																										SET @USE_ACCOUNT = @CREDIT_ACCT
																										SET @USE_STRUCT = @CREDIT_STRUCT
																								END
																		END --not credit
--credit
																ELSE 
																		IF @ORDER_SUBTYPE = 'CREDIT' 
																				BEGIN
																						IF @AMOUNT < 0 
																								BEGIN
																										SET @POST_TYPE = 'C'
																										SET @USE_ACCOUNT = @CREDIT_ACCT
																										SET @USE_STRUCT = @CREDIT_STRUCT
																										SET @DIST_TYPE = 14
																										SET @DIST_REF = 'COGS'
																								END
--switch acct.
																						ELSE 
																								IF @AMOUNT > 0 
																										BEGIN
																												SET @POST_TYPE = 'D'
																												SET @USE_ACCOUNT = @CREDIT_ACCT
																												SET @USE_STRUCT = @CREDIT_STRUCT
																										END
																				END --credit

																IF @AMOUNT < 0 
																		SET @AMOUNT = @AMOUNT * -1

																IF @POST_TYPE = 'D' 
																		BEGIN
																				SET @DEBIT_AMOUNT = @AMOUNT
																				SET @CREDIT_AMOUNT = 0
																				SET @ACCOUNT = @USE_ACCOUNT
																				SET @ACCOUNT_STRUCT = @USE_STRUCT
																		END
																ELSE 
																		IF @POST_TYPE = 'C' 
																				BEGIN
																						SET @CREDIT_AMOUNT = @AMOUNT
																						SET @DEBIT_AMOUNT = 0
																						SET @ACCOUNT = @USE_ACCOUNT
																						SET @ACCOUNT_STRUCT = @USE_STRUCT
																				END

																INSERT	INTO @TRX_DIST_TBL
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
																VALUES	( @ACCOUNT ,
																					@DIST_TYPE ,
																					@DEBIT_AMOUNT ,
																					@CREDIT_AMOUNT ,
																					@DIST_REF ,
																					@POST_TYPE ,
																					@LINETYPE ,
																					@CHGCATEG ,
																					@ORDERID ,
																					@DOCID ,
																					@LINEID ,
																					@ACCOUNT_STRUCT
																				)
														END --amt

												SET @CURRID = @CURRID + 1
										END --costs while
						END --issue order

				THEEXIT:

				RETURN
		END
--TMT_INTERF_GP_AR_DOC_TRANS
GO
