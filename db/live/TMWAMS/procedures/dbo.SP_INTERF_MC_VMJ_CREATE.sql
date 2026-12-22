----------------------------------  
--- Transman/SQL  
--- CHANGED 7/14/2015  MB DT: 905 McLeod Export File Duplication   
--- CHANGED 7/2/2015  MB DT: 905 McLeod Export File Duplication in INTERF tables add lineid 
--- CHANGED 7/2/2015  MB DT#905 - McLeod prevent Duplicates in INTERF_MC_VMJ need LINEID added to INTERF_MC_VMJ
--- CHANGED 6/26/2015  MB DT#905 - McLeod prevent Duplicates in INTERF_MC_VMJ
--- CHANGED 4/30/2012  MB PCR:Merged GP/McCloud
--- Created 07/01/2011  JA    
---------------------------------- 
 CREATE PROCEDURE [dbo].[SP_INTERF_MC_VMJ_CREATE]
	(
		@ORDERID INT ,
		@ORDERTYPE VARCHAR(12) ,
		@VMJDOCID INT OUTPUT ,
		@ERROR_CODE INT OUTPUT
      
	)
 AS 
	BEGIN

		DECLARE @RETURN INT
		DECLARE @ERRCODE INT

		DECLARE @ORDERSUBTYPE VARCHAR(12)
		DECLARE @DOCID INT
		DECLARE @TRAN_TYPE CHAR(2)
		DECLARE @AMOUNT DECIMAL(15, 6) 
		DECLARE @ACCOUNTID VARCHAR(24) 
		DECLARE @POSTACCT VARCHAR(24)
		DECLARE @TRANSDATE SMALLDATETIME 
		DECLARE @DESCRIP VARCHAR(40)
		DECLARE @SHOPID VARCHAR(12)
		DECLARE @ORDERNUM VARCHAR(12)
		DECLARE @ACCOUNT_TYPE CHAR(2)
		DECLARE @BATCH_ID VARCHAR(12)
		DECLARE @INVOICENO VARCHAR(24)
		DECLARE @EXPORTED_DATE SMALLDATETIME
		DECLARE @XMLNAME VARCHAR(75)
		DECLARE @XMLDISTNAME VARCHAR(75)
		DECLARE @HEADERNAME VARCHAR(75)
		DECLARE @DISTHEADERNAME VARCHAR(75)
		DECLARE @LOGID INT
		DECLARE @DISTLOGID INT
		DECLARE @EXPTYPE VARCHAR(12)
		DECLARE @UNITID INT
		DECLARE @COMPANYNAME VARCHAR(12)
		DECLARE @ICVALUE CHAR(1)
		DECLARE @USEICACCT SMALLINT
		DECLARE @SHOP_DIV VARCHAR(12)
		DECLARE @UNIT_DIV VARCHAR(12)
		DECLARE @SHOP_ICACCT VARCHAR(24)
		DECLARE @UNIT_ICACCT VARCHAR(24)
		DECLARE @LINEID [INTEGER]

		DECLARE @BATCH_CODE VARCHAR(4)
		DECLARE @BATCH_NO INT
		DECLARE @BATCH_SEQ INT

		SET @ERROR_CODE = 0
		SET @RETURN = 0
		SET @USEICACCT = 0
		SET @SHOP_ICACCT = NULL
		SET @UNIT_ICACCT = NULL
		
		DECLARE @DEBUG BIT
		
		SET @DEBUG = 0
    
		IF @DEBUG = 1 
			BEGIN
				PRINT '>>> SP_INTERF_MC_VMJ_CREATE'		
			END
		

--PRINT '>>> SP_INTERF_MC_VMJ_CREATE'

		SET @INVOICENO = '0'
		SET @ORDERSUBTYPE = NULL
		SET @COMPANYNAME = NULL
		SET @ORDERTYPE = RTRIM(LTRIM(@ORDERTYPE))

--get docid
		SELECT @DOCID = DOCID ,
				@ACCOUNT_TYPE = ACCOUNT_TYPE
			FROM [dbo].[ACCTTRANORDER] (NOLOCK)
			WHERE ORDERID = @ORDERID
				AND ORDERTYPE = @ORDERTYPE
		SET @VMJDOCID = @DOCID

--see if orderid exists
		IF ISNULL(@DOCID, '') = '' 
			GOTO THEEXIT

		EXEC @RETURN = [dbo].[SP_INTERF_MC_GETBATCHID] 
			@ACCOUNT_TYPE ,
			@BATCH_NO OUTPUT

		SET @BATCH_SEQ = 1

--set exported date as today
		SET @EXPORTED_DATE = GETDATE()

--set  batchcode for order type
		IF @ORDERTYPE = 'REPAIR' 
			SET @BATCH_CODE = 'REPO'
		ELSE 
			IF @ORDERTYPE = 'PURCHASE' 
				SET @BATCH_CODE = 'PURO'
			ELSE 
				IF @ORDERTYPE = 'INVOICE' 
					SET @BATCH_CODE = 'INV'
				ELSE 
					IF @ORDERTYPE = 'FUEL TICKET' 
						SET @BATCH_CODE = 'FUEL'
					ELSE 
						IF @ORDERTYPE = 'TRANSFER' 
							SET @BATCH_CODE = 'TRAN'
						ELSE 
							IF @ORDERTYPE = 'INDIRECT' 
								SET @BATCH_CODE = 'INDI'
							ELSE 
								IF @ORDERTYPE = 'INVENTRY ADJ' 
									SET @BATCH_CODE = 'IADJ'
								ELSE 
									SET @BATCH_CODE = 'GL'

--GL
		IF @ACCOUNT_TYPE = 'GL' 
			BEGIN
		
			
				DECLARE VMJ_CSR CURSOR FAST_FORWARD
				FOR
					SELECT GL.TRAN_TYPE ,
							GL.AMOUNT ,
							GL.ACCOUNTID ,
							GL.TRANSDATE ,
							GL.DESCRIP ,
							AO.SHOPID ,
							AO.ORDERNUM ,
							AO.UNITID ,
							GL.[LINEID]
						FROM [dbo].[ACCTTRANGL] GL ( NOLOCK ) 
						JOIN 
							[dbo].[ACCTTRANORDER] AO ( NOLOCK )
						ON
							AO.DOCID = GL.DOCID
						WHERE AO.ORDERID = @ORDERID
							AND GL.DOCID = @DOCID
						ORDER BY TRANSID ,
							TRAN_TYPE 
				SET @BATCH_ID = @BATCH_CODE + CONVERT(VARCHAR(12), @BATCH_NO)
			END --gl

--AR
		ELSE 
			IF @ACCOUNT_TYPE = 'AR' 
				BEGIN
  --get order subtype
					IF @ORDERTYPE = 'INVOICE' 
						SELECT @ORDERSUBTYPE = INVTYPE
							FROM [dbo].[INVORDER] (NOLOCK)
							WHERE ORDERID = @ORDERID
					DECLARE VMJ_CSR CURSOR FAST_FORWARD
					FOR
						SELECT AR.TRAN_TYPE ,
								AR.SALES ,
								AR.ACCOUNTID ,
								AO.TRANSDATE ,
								AR.DESCRIP ,
								AO.SHOPID ,
								AO.ORDERNUM ,
								AO.UNITID ,
								AR.[LINEID]
							FROM [dbo].[ACCTTRANAR] AR ( NOLOCK ) 
							JOIN 
								[dbo].[ACCTTRANORDER] AO ( NOLOCK )
							ON
								AO.DOCID = AR.DOCID
							WHERE AO.ORDERID = @ORDERID
								AND AR.DOCID = @DOCID
							ORDER BY TRANSID ,
								TRAN_TYPE 
					SET @BATCH_ID = @BATCH_CODE + CONVERT(VARCHAR(12), @BATCH_NO)
				END


		OPEN VMJ_CSR

		FETCH NEXT FROM VMJ_CSR INTO @TRAN_TYPE, @AMOUNT, @ACCOUNTID, @TRANSDATE,
			@DESCRIP, @SHOPID, @ORDERNUM, @UNITID, @LINEID

		SET @POSTACCT = @ACCOUNTID
	--check for inter-company billing
		EXEC [dbo].[SP_GLOBALS_GLBVALUE_GET] 
			@ICVALUE OUTPUT ,
			'C' ,
			'TMT' ,
			'ICBILLING'
		IF ( @ICVALUE = 'Y' ) 
			BEGIN
			--get companyname for order
				EXEC [dbo].[USP_INTERF_ORDER_DIVISIONS] 
					@ERROR_CODE OUTPUT ,
					@SHOP_DIV OUTPUT ,
					@UNIT_DIV OUTPUT ,
					NULL ,
					@SHOPID ,
					@UNITID
			--only certain order types require i/c transactions
				IF ( @ORDERTYPE IN ( 'REPAIR', 'INVOICE', 'FUEL TICKET' ) ) 
					BEGIN
						IF ( ISNULL(@SHOP_DIV, '') <> '' )
							AND ( ISNULL(@UNIT_DIV, '') <> '' ) 
							BEGIN
								IF @SHOP_DIV <> @UNIT_DIV 
									SET @USEICACCT = 1
					--get icacct
					--divs are diff, use ic accts
								IF @USEICACCT = 1 
									BEGIN
										SELECT @SHOP_ICACCT = act.ACCOUNTID
											FROM [dbo].[GRPCODES] grp ( NOLOCK ) 
											JOIN 
												[dbo].[ACCOUNTS] act ( NOLOCK )
											ON
												act.ACCTTYPE = grp.CODE1
											WHERE CODEKEY = 'DIVISION'
												AND grp.CODE = @SHOP_DIV			

										SELECT @UNIT_ICACCT = act.ACCOUNTID
											FROM [dbo].[GRPCODES] grp ( NOLOCK ) 
											JOIN 
												[dbo].[ACCOUNTS] act ( NOLOCK )
											ON
												act.ACCTTYPE = grp.CODE1
											WHERE CODEKEY = 'DIVISION'
												AND grp.CODE = @UNIT_DIV
						--must have accts. for both
										IF ( ISNULL(@SHOP_ICACCT, '') = '' )
											OR ( ISNULL(@UNIT_ICACCT, '') = '' ) 
											SET @USEICACCT = 0 
									END --useicacct
							END --diff div.
					END --order types that support the extra i/c transactions
			END --icbilling

		WHILE @@FETCH_STATUS = 0 
			BEGIN

				SET @POSTACCT = @ACCOUNTID

				IF @ORDERTYPE = 'REPAIR' 
					BEGIN
						IF @TRAN_TYPE = 'C' 
							BEGIN
			--switch type
								IF @AMOUNT < 0 
									BEGIN
										SET @TRAN_TYPE = 'D'
										SET @AMOUNT = @AMOUNT * -1
									END
			--amount must be neg. for credit
								ELSE 
									IF @AMOUNT > 0 
										SET @AMOUNT = @AMOUNT * -1
							END --C
		--switch
						ELSE 
							IF @TRAN_TYPE = 'D' 
								IF @AMOUNT < 0 
									SET @TRAN_TYPE = 'C'
					END --ro

				ELSE 
					IF @ORDERTYPE = 'INVENTRY ADJ' 
						BEGIN
							IF @TRAN_TYPE = 'D' 
								BEGIN
			--switch type
									IF @AMOUNT > 0 
										BEGIN
											SET @TRAN_TYPE = 'C'
											SET @AMOUNT = @AMOUNT * -1
										END
			--amount must be pos. for debit
									ELSE 
										IF @AMOUNT < 0 
											SET @AMOUNT = @AMOUNT * -1
								END --D
		--switch
							ELSE 
								IF @TRAN_TYPE = 'C' 
									BEGIN
										IF @AMOUNT > 0 
											SET @TRAN_TYPE = 'D'
									END --C
						END --invent.

	--other order types
					ELSE 
						BEGIN
	  --make credit negative
							IF @TRAN_TYPE = 'C' 
								BEGIN
									IF @AMOUNT > 0 
										SET @AMOUNT = @AMOUNT * -1
								END
	  --make debit positive
							ELSE 
								IF @TRAN_TYPE = 'D' 
									IF @AMOUNT < 0 
										SET @AMOUNT = @AMOUNT * -1
						END --other order types

				IF @ICVALUE = 'Y' 
					SET @COMPANYNAME = @SHOP_DIV  

	--use inter-company accounts
				IF @USEICACCT = 1
/*
credit - disb. rule acct - @shop_div
debit  - @shop_icacct    - @shop_div
also generate
credit - @unit_icacct    - @unit_div
debit  - disb. rule acct - @unit_div
*/ 
					BEGIN
						IF @TRAN_TYPE = 'D' 
							SET @POSTACCT = @SHOP_ICACCT
					END --icacct



				IF (
						 SELECT COUNT(1)
							FROM dbo.INTERF_MC_VMJ
							WHERE DOCID = @DOCID
								AND AMOUNT = @AMOUNT
								AND ACCOUNTID = @POSTACCT
								AND TRAN_TYPE = @TRAN_TYPE
								AND ( CONVERT(CHAR, TRANS_DATE, 110) ) = ( CONVERT(CHAR, @TRANSDATE, 110) )
								AND DESCRIP = @DESCRIP
								AND SHOPID = @SHOPID
								AND ISNULL(COMPANYNAME, 'NOTHING') = ISNULL(@COMPANYNAME,
																														'NOTHING')
								AND ISNULL(LINEID, -1) = ISNULL(@LINEID, -1)
					 ) = 0 
					BEGIN 

						INSERT INTO dbo.INTERF_MC_VMJ
								( DOCID ,
									AMOUNT ,
									ACCOUNTID ,
									TRAN_TYPE ,
									TRANS_DATE ,
									BATCH_CODE ,
									BATCH_NO ,
									BATCH_SEQ ,
									DESCRIP ,
									SHOPID ,
									ORDERNUM ,
									COMPANYNAME ,
									LINEID
                                    
								)
							VALUES
								( @DOCID ,
									@AMOUNT ,
									@POSTACCT ,
									@TRAN_TYPE ,
									@TRANSDATE ,
									@BATCH_CODE ,
									@BATCH_NO ,
									@BATCH_SEQ ,
									@DESCRIP ,
									@SHOPID ,
									@ORDERNUM ,
									@COMPANYNAME ,
									@LINEID
                                    
								)
						SET @ERRCODE = @@ERROR 
					END

				SET @POSTACCT = @ACCOUNTID
	--use inter-company accounts
	--insert second set of transactions
				IF @USEICACCT = 1 
					BEGIN
						SET @COMPANYNAME = @UNIT_DIV
						IF @TRAN_TYPE = 'C' 
							SET @POSTACCT = @UNIT_ICACCT
    --inserting extra trans
 

						IF (
								 SELECT COUNT(1)
									FROM dbo.INTERF_MC_VMJ
									WHERE DOCID = @DOCID
										AND AMOUNT = @AMOUNT
										AND ACCOUNTID = @POSTACCT
										AND TRAN_TYPE = @TRAN_TYPE
										AND ( CONVERT(CHAR, TRANS_DATE, 110) ) = ( CONVERT(CHAR, @TRANSDATE, 110) )
										AND DESCRIP = @DESCRIP
										AND SHOPID = @SHOPID
										AND ISNULL(COMPANYNAME, 'NOTHING') = ISNULL(@COMPANYNAME,
																															'NOTHING')
										AND ISNULL(LINEID, -1) = ISNULL(@LINEID, -1)
							 ) = 0 
							BEGIN     

								INSERT INTO dbo.INTERF_MC_VMJ
										( DOCID ,
											AMOUNT ,
											ACCOUNTID ,
											TRAN_TYPE ,
											TRANS_DATE ,
											BATCH_CODE ,
											BATCH_NO ,
											BATCH_SEQ ,
											DESCRIP ,
											SHOPID ,
											ORDERNUM ,
											COMPANYNAME ,
											LINEID
                                        
										)
									VALUES
										( @DOCID ,
											@AMOUNT ,
											@POSTACCT ,
											@TRAN_TYPE ,
											@TRANSDATE ,
											@BATCH_CODE ,
											@BATCH_NO ,
											@BATCH_SEQ ,
											@DESCRIP ,
											@SHOPID ,
											@ORDERNUM ,
											@COMPANYNAME ,
											@LINEID
                                        
										)
								SET @ERRCODE = @@ERROR 
							END   
					END --icacct

				IF @ERRCODE <> 0 
					BEGIN
						GOTO THEEXIT
					END
				SET @BATCH_SEQ = @BATCH_SEQ + 1
  --update export status
				EXEC @RETURN = [dbo].[SP_TRANORDER_STATUS_UPDATE] 
					@DOCID ,
					@TRANSDATE ,
					NULL , --@SECTIONID,
					@INVOICENO ,
					@BATCH_ID ,
					@EXPORTED_DATE ,
					@ERROR_CODE OUTPUT
				SET @ERRCODE = @@ERROR 
				IF @ERRCODE <> 0 
					GOTO THEEXIT


				FETCH NEXT FROM VMJ_CSR INTO @TRAN_TYPE, @AMOUNT, @ACCOUNTID,
					@TRANSDATE, @DESCRIP, @SHOPID, @ORDERNUM, @UNITID, @LINEID
					
					
					
			END --VMJ_csr

		SET @ERRCODE = @@ERROR 
		IF @ERRCODE <> 0 
			BEGIN
				GOTO THEEXIT
			END	

--export new records to XML file
--do not export AR records here, CustInv_Create will export them for non-Direct Issue
--GL
		IF ( @ACCOUNT_TYPE = 'GL' )
			OR ( ( @ACCOUNT_TYPE = 'AR' )
					 AND ( @ORDERSUBTYPE = 'DIRECTISSUE' )
				 )
			OR ( ( @ACCOUNT_TYPE = 'AR' )
					 AND ( @ORDERSUBTYPE = 'CREDITISSUE' )
				 ) 
			BEGIN
  --direct issue has special name
				IF @ORDERSUBTYPE = 'DIRECTISSUE' 
					SET @EXPTYPE = 'DIRECTISSJ'
  --credit issue has special name
				ELSE 
					IF @ORDERSUBTYPE = 'CREDITISSUE' 
						SET @EXPTYPE = 'CREDITISSJ'
					ELSE 
						SET @EXPTYPE = 'VMJ'

  --get export filenames
				EXEC @RETURN = [dbo].[SP_INTERF_MC_GET_EXPORT_NAMES] 
					@EXPTYPE ,
					@XMLNAME OUTPUT ,
					@XMLDISTNAME OUTPUT ,
					@HEADERNAME OUTPUT ,
					@DISTHEADERNAME OUTPUT ,
					@DISTLOGID OUTPUT ,
					@LOGID OUTPUT ,
					@ERRCODE OUTPUT
				SET @ERRCODE = @@ERROR 
				IF @ERRCODE <> 0 
					GOTO THEEXIT
				EXEC @RETURN = [dbo].[SP_INTERF_MC_VMJ_EXPORT_XML] 
					@DOCID ,
					@XMLNAME ,
					@HEADERNAME ,
					@ERRCODE OUTPUT
				SET @ERRCODE = @@ERROR 
				IF @ERRCODE <> 0 
					GOTO THEEXIT

  --update log file for this document
				UPDATE [dbo].[INTERF_MC_EXPORT_LOG]
					SET	DOCID = @DOCID
					WHERE LOGID = @LOGID
			END --GL XML output

		THEEXIT:
		IF @ACCOUNT_TYPE IN ( 'GL', 'AR' ) 
			BEGIN
				DEALLOCATE VMJ_CSR
			END	

		IF ISNULL(@ERRCODE, -1) <> -1 
			BEGIN
				SET @RETURN = @ERRCODE
			END	
		SET @ERROR_CODE = @RETURN

--PRINT '<< SP_INTERF_MC_VMJ_CREATE'
		IF @ERRCODE > 13000 
			RAISERROR(@ERRCODE,16,1)
		RETURN @RETURN

	END
GO
