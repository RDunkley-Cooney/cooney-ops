----------------------------------
---  TMT AMS from TMWSYSTEMS
--- CHANGED 12/30/2014  MB Issue# 584, PTS:C809792
--- CHANGED 12/9/2013  MB PCR:C661651
--- Created 02/03/2011  JA
--- AccountStruct_Procedures.sql
--- CHANGED 02/07/2008 MB
--- Changed 10/31/2006  JA
--- Created 02/15/2006  JA
----------------------------------
CREATE PROCEDURE [dbo].[USP_EXPORT_ORDER_TRANSACTIONS]
		(
			@LOG_ID [INT] OUTPUT ,
			@ERROR_CODE [INT] OUTPUT ,
			@ORDERID [INT] ,
			@ORDERTYPE [VARCHAR](12) = NULL ,  --'INVENTRY ADJ' OR NULL
			@SECTION [INT] = NULL , --PO section or null
			@MODIFIEDBY [VARCHAR](40) = NULL

		)
AS 
		BEGIN
				PRINT '>>> USP_EXPORT_ORDER_TRANSACTIONS'
				PRINT 'ORDERID ' + CONVERT(VARCHAR(12), @ORDERID)
				PRINT 'SECTIONID ' + CONVERT(VARCHAR(12), @SECTION)

--internal variables
--cursor
				DECLARE	@ACCT_TYPE [CHAR](2)
				DECLARE	@POSTED_DATE [SMALLDATETIME]
				DECLARE	@TRANS_DATE [SMALLDATETIME]
				DECLARE	@INVOICENO [VARCHAR](24)
				DECLARE	@TRX_GL [CHAR](2)
				DECLARE	@TRX_AP [CHAR](2)
				DECLARE	@TRX_AR [CHAR](2)
				DECLARE	@GL_TYPE [VARCHAR](3)
				DECLARE	@ERRMSG [NVARCHAR](255)
				DECLARE	@ERRCODE [INT]
				DECLARE	@NEW_ERRORID [INT]
				DECLARE	@RETURN [INT]

--global
				DECLARE	@HOLD_ORDER SMALLINT
				DECLARE	@MODIFIED [SMALLDATETIME]

				SET @TRX_GL = 'GL'
				SET @TRX_AP = 'AP'
				SET @TRX_AR = 'AR'
				SET @GL_TYPE = NULL
				SET @ERRCODE = 0
				SET @RETURN = 0
				SET @ERROR_CODE = 0
				SET @LOG_ID = 0
				SET @POSTED_DATE = GETDATE()
				SET @ORDERTYPE = LTRIM(RTRIM(@ORDERTYPE))
				SET @MODIFIED = CAST(GETDATE() AS [SMALLDATETIME])
				SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)

--the get order type if order type is null
				IF ISNULL(@ORDERTYPE, '') = '' 
						BEGIN
								SELECT	@ORDERTYPE = ORDERTYPE ,
												@TRANS_DATE = CAST(CONVERT(CHAR, CLOSED, 101) AS SMALLDATETIME)
								FROM		[dbo].[ORDERS] WITH ( NOLOCK )
								WHERE		ORDERID = @ORDERID
						END
				ELSE 
						BEGIN
								SELECT	@TRANS_DATE = CAST(CONVERT(CHAR, CLOSED, 101) AS SMALLDATETIME)
								FROM		[dbo].[ORDERS] WITH ( NOLOCK )
								WHERE		ORDERID = @ORDERID
						END

--get acct_type
--ap
				IF @ORDERTYPE = 'PURCHASE' 
						SET @ACCT_TYPE = @TRX_AP
--ar
				ELSE 
						IF @ORDERTYPE = 'INVOICE' 
								SET @ACCT_TYPE = @TRX_AR
--gl
						ELSE 
								IF @ORDERTYPE NOT IN ( 'PURCHASE', 'INVOICE' ) 
										BEGIN
												SET @ACCT_TYPE = @TRX_GL
												SET @GL_TYPE = 'ORD'
										END

--get trans_date for inv. adj.
				IF @ORDERTYPE = 'INVENTRY ADJ' 
						BEGIN
								SET @GL_TYPE = 'INV'
								SELECT	@TRANS_DATE = CAST(CONVERT(CHAR, INVDATE, 101) AS SMALLDATETIME)
								FROM		[dbo].[PHYSINV] WITH ( NOLOCK )
								WHERE		PHYSINVNO = @ORDERID
						END

--get invoiceno for po
				ELSE 
						IF @ORDERTYPE = 'PURCHASE' 
								BEGIN
										IF ISNULL(@SECTION, 0) <> 0 
												SELECT	@INVOICENO = INVOICENO
												FROM		[dbo].[ORDERSEC] WITH ( NOLOCK )
												WHERE		ORDERID = @ORDERID
																AND [SECTION] = @SECTION
--if no section, then get invoice for Vendor RO
										ELSE 
												SELECT	@INVOICENO = INVOICENO
												FROM		[dbo].[ORDERSEC] WITH ( NOLOCK )
												WHERE		ORDERID = @ORDERID --AND
-- [SECTION] = @SECTION
								END

--hold Order?
--EXEC [dbo].[SP_TRAN_ORDER_CANHOLD]
--not implemented in other procedures yet
				SET @HOLD_ORDER = 0

--create log entry
				EXEC @RETURN = [dbo].[USP_ACCTTRANORDER_LOG_CREATE] @LOG_ID OUTPUT,
						@ERROR_CODE OUTPUT, @POSTED_DATE, @ACCT_TYPE, @GL_TYPE, @ORDERID,
						NULL, --@START_DATE,
						NULL, --@END_DATE,
						@MODIFIEDBY

--start transaction
				BEGIN TRAN TRN_ORDER_TRANSACTIONS

--Create Order Transactions
				EXEC @RETURN = [dbo].[USP_TRAN_ORDER_CREATE] @ORDERID, @ACCT_TYPE,
						@TRANS_DATE, @ORDERTYPE, @HOLD_ORDER, @LOG_ID, @MODIFIEDBY
				SET @ERRCODE = @@ERROR
				IF @RETURN > 0 
						SET @ERRCODE = @RETURN

--if no error
				IF @ERRCODE = 0
--if McLeod interface
						IF EXISTS ( SELECT	i.INTEGRATIONID
												FROM		[dbo].[INTEGRATION] i ( NOLOCK )
																JOIN [dbo].[INTEGRATION_CONF] ic ( NOLOCK ) ON ic.INTEGRATIONID = i.INTEGRATIONID
												WHERE		i.INTNAME = 'MCLEOD'
																AND ic.INTSECTION = 'MCLEODINT'
																AND ic.INTKEY = 'ACTIVE'
																AND ic.INTVALUE = 'T' )
								AND ( SELECT		COUNT(1)
											FROM			dbo.ACCTTRAN EITH ( NOLOCK )
											WHERE			ORDERID = @ORDERID
																AND POSTED IS NULL
										) > 0                
--export to McLeod Interface tables
								BEGIN
										EXEC @RETURN = [dbo].[SP_INTERF_MC_EXPORT_ORDER] @ORDERID,
												@ORDERTYPE, @INVOICENO, @ERROR_CODE OUTPUT

										SET @ERRCODE = @@ERROR
										IF @RETURN > 0 
												SET @ERRCODE = @RETURN
								END --mcleod

--if problem with order, then skip it
--if 999 then already logged
				IF ( @ERRCODE <> 0 )
						AND ( @ERRCODE <> 999 ) 
						BEGIN
								PRINT '  Rolling back transaction for order.'
								ROLLBACK TRAN TRN_ORDER_TRANSACTIONS
--display error information
								PRINT '---Error log entry:---'
								PRINT 'Transdate: ' + CONVERT(VARCHAR(20), @TRANS_DATE)
								PRINT 'Account Type: ' + @ACCT_TYPE
								PRINT 'OrderType: ' + @ORDERTYPE
								PRINT 'OrderID: ' + CONVERT(VARCHAR(12), @ORDERID)
								PRINT 'Error: ' + CONVERT(VARCHAR(12), @ERRCODE)
--get error message
								SELECT	@ERRMSG = ( SELECT	description
																		FROM		[master].[dbo].[sysmessages]
																		WHERE		error = @errcode
																	)
								PRINT 'Message: ' + @ERRMSG

--record the error
								IF ISNULL(@LOG_ID, -1) <> -1 
										BEGIN
												EXEC @RETURN = [dbo].[USP_ACCTTRANORDER_ERROR_INS] @NEW_ERRORID OUTPUT,
														@LOG_ID, NULL, --@DOCID,
														@ORDERID, NULL, --@SECTION_ID
														@ORDERTYPE, @ERRCODE, NULL, --@ERROR_SEV
														@ERRMSG, @MODIFIEDBY

												PRINT 'Error ID: ' + CONVERT(VARCHAR(12), @NEW_ERRORID)
										END
								PRINT '-----------------------'
						END --error

--no error
				ELSE 
						BEGIN
--mark trx as exported
								UPDATE	[dbo].[ACCTTRAN] WITH ( ROWLOCK )
								SET			POSTED = @POSTED_DATE ,
												[MODIFIED] = @MODIFIED ,
												[MODIFIEDBY] = @MODIFIEDBY
								WHERE		ORDERID = @ORDERID
												AND ORDERTYPE = @ORDERTYPE

--commit transaction
								COMMIT TRAN TRN_ORDER_TRANSACTIONS
						END

				THEEXIT:
				SET @RETURN = @ERRCODE
				SET @ERROR_CODE = @RETURN

--PRINT '<< USP_EXPORT_TRANSACTIONS'
				IF @ERRCODE > 13000 
						RAISERROR(@ERRCODE,16,1)
				RETURN @RETURN

		END
 --USP_EXPORT_ORDER_TRANSACTIONS
GO
