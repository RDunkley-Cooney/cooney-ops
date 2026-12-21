----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 5/14/2015  MB DS:866
--- CHANGED 4/16/2015    MB DS:866
--- had to replace the AND  ( ISNULL(dbo.TMT_TRIM(@SECCOMMENT), '') = '' )
--- with a much more complex version to deal with the richtext, (LF) and (CR)
--- CHANGED 4/16/2015  MB DS:866 n USP_ORDERSEC_INS   
--- we had to replace AND ( @SECCOMMENT NOT LIKE '' )  
--- with AND  ( ISNULL(dbo.TMT_TRIM(@SECCOMMENT), '') = '' )  
--- this was caused by a spacing issue in the new release of TMT.   
--- I reviewed it with Travis so we could leave it in place at highway transport.
--- CHANGED 5/15/2014  BP PCR:9648 @SECTIONNUM FIX
--- CHANGED 5/1/2012  MB PCR:8005
--- CHANGED 2/7/2012  MB PCR:8005
--- CHANGED 04/15/2011 MB
--- CHANGED 02/01/2009 JP
--- CHANGED 07/12/2008 MB
--- CHANGED 07/10/2008 NNP (PCR:5520)
--- CHANGED 02/07/2008 MB
--- CHANGED 01/02/2008 MB
--- CHANGED 05/21/2007 MB
--- CHANGED 09/29/2006 MB
--- CHANGED 02/22/2006 MB
--- Created 11/17/2005 MB
----------------------------------
CREATE   PROCEDURE [dbo].[USP_ORDERSEC_INS]
	(
		@ORDERID [INTEGER] ,
		@SECTION [INTEGER] OUTPUT ,
		@SECTIONNUM [SMALLINT] = NULL ,
		@BILLABLE [CHAR](1) = NULL ,
		@SECSTATUS [VARCHAR](12) ,
		@OPENED [DATETIME] ,
		@COMPLTDATE [DATETIME] = NULL ,
		@REPREASON [VARCHAR](12) = NULL ,
		@COMPCDKEY [VARCHAR](12) = NULL ,
		@COMPCODE [VARCHAR](12) = NULL ,
		@COMPLAINT [VARCHAR](12) = NULL ,
		@PRIORITY [SMALLINT] = NULL ,
		@DELREASON [VARCHAR](12) = NULL ,
		@WARSTATUS [VARCHAR](12) = NULL ,
		@VENDORID [VARCHAR](12) = NULL ,
		@SECCOMMENT [VARCHAR](MAX) = NULL ,
		@WARRTYPE [VARCHAR](12) = NULL ,
		@INVOICENO [VARCHAR](24) = NULL ,
		@TAXOVERRIDE [CHAR](1) = NULL ,
		@EXTWARRANTY [CHAR](1) = NULL ,
		@CAMPORDERID [INTEGER] = NULL ,
		@CAMPSECTION [INTEGER] = NULL ,
		@REFORDERID [INTEGER] = NULL ,
		@REFSECTION [INTEGER] = NULL ,
		@USERCODEID [INTEGER] = NULL ,
		@USERCODEVALUE [VARCHAR](12) = NULL ,
		@MODIFIEDBY [VARCHAR](40) = NULL

      
		
	)
AS 
	BEGIN
		DECLARE @ORDERTYPE [VARCHAR](12)
		DECLARE @ERRORID [INTEGER]
		DECLARE @UNITID [VARCHAR](12)
		DECLARE @MODIFIED [SMALLDATETIME]
		DECLARE @ORDERASSIGNTASKSID [INTEGER]
		DECLARE @ASSIGNID [INTEGER]
		DECLARE @NO [CHAR](1)
		DECLARE @YES [CHAR](1)
		DECLARE @CURRENTAPP [VARCHAR](40)
		DECLARE @COMMODITIES [CHAR](1)
		DECLARE @ENABLED [CHAR](1)
		DECLARE @INTEGRATIONID [INTEGER]
		DECLARE @SECCOMMENT_TEST [VARCHAR](800)


--  SET NOCOUNT ON
		SET @YES = CHAR(89)
		SET @NO = CHAR(78)
		SET @PRIORITY = ISNULL(@PRIORITY, 5)
		SET @BILLABLE = UPPER(ISNULL(@BILLABLE, @YES))
		SET @TAXOVERRIDE = UPPER(ISNULL(@TAXOVERRIDE, 'F'))
		SET @EXTWARRANTY = UPPER(ISNULL(@EXTWARRANTY, @NO))
		SET @SECTION = ISNULL(@SECTION, 0)
		SET @PRIORITY = ISNULL(@PRIORITY, 5)
		SET @MODIFIED = CAST(GETDATE() AS [SMALLDATETIME])
		SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)
		SET @CURRENTAPP = APP_NAME()


		SELECT @INTEGRATIONID = [dbo].[TMT_INTEGRATIONID]('TMWSUITE')
		SELECT @COMMODITIES = ISNULL([dbo].[TMT_INTEGRATION_INTVALUE](@INTEGRATIONID,
																															'C', 'TMT',
																															'COMMODITIES'),
																 @NO)

		SET @ENABLED = ISNULL(( [dbo].[TMT_INTEGRATION_INTVALUE](@INTEGRATIONID,
																														 'C', 'TMT',
																														 'ENABLED') ), @NO)



		SELECT @ORDERTYPE = [ORDERTYPE]
			FROM [dbo].[ORDERS] WITH ( NOLOCK )
			WHERE [ORDERID] = @ORDERID


		IF ( ( @ENABLED = @YES )
				 AND ( @COMMODITIES = @YES )
				 AND ( @CURRENTAPP <> 'DIS' )
				-- AND ( @ORDERTYPE <> 'PURCHASE')
			 ) 
			BEGIN
			
			  IF ( @ORDERTYPE = 'REPAIR' )
			   BEGIN

				SET @SECCOMMENT_TEST = ISNULL([dbo].[TMT_RIPOUTVALUE]([dbo].[TMT_RIPOUTVALUE]([dbo].[TMT_RIPOUTVALUE](RTRIM([dbo].[TMT_PARSERTF](CAST(@SECCOMMENT AS VARCHAR(100)))),
																															CHAR(10)),
																															CHAR(13)),
																															CHAR(59)),
																			CHAR(32)) 				

				SET @SECCOMMENT_TEST = RTRIM(REPLACE(@SECCOMMENT_TEST,
																						 '{\colortbl{\colortbl\blue{\colortblll\blue{\colortblll\blue\\',
																						 CHAR(32)))
			



					IF ( @SECCOMMENT_TEST = CHAR(32) ) 
					BEGIN
						EXEC [dbo].[USP_TMWSUITE_COMMODITIES_VALID] 
							@SECCOMMENT OUTPUT ,
							'REPORDER' ,
							@ORDERID ,
							@COMPCODE

					END
                END  -- is repair
			END




		IF ( @ORDERTYPE = 'REPAIR' )
			AND ( (@REPREASON = 'PM') ) 
			BEGIN
				EXEC [dbo].[USP_CREATEPMHISTORY] 
					@ORDERID ,
					@SECTION ,
					@COMPCDKEY ,
					@COMPCODE ,
					@COMPLTDATE
			END

		IF ISNULL(@SECTION, 0) = 0 
			BEGIN
				EXEC [dbo].[SP_NEXT_GEN_ORDERSEC_SECTION] 
					1 ,
					@SECTION OUTPUT
			END

		IF ISNULL(@SECTIONNUM, -1) = -1 
			BEGIN
				SELECT @SECTIONNUM = ( ISNULL(MAX([SECTIONNUM]), 0) + 1 )
					FROM [dbo].[ORDERSEC] WITH ( NOLOCK )
					WHERE [ORDERID] = @ORDERID
			END

		SET NOCOUNT OFF

		INSERT INTO [dbo].[ORDERSEC] WITH ( ROWLOCK )
				( [ORDERID] ,
					[SECTION] ,
					[SECTIONNUM] ,
					[BILLABLE] ,
					[SECSTATUS] ,
					[OPENED] ,
					[COMPLTDATE] ,
					[REPREASON] ,
					[COMPCDKEY] ,
					[COMPCODE] ,
					[COMPLAINT] ,
					[PRIORITY] ,
					[DELREASON] ,
					[WARSTATUS] ,
					[VENDORID] ,
					[SECCOMMENT] ,
					[WARRTYPE] ,
					[INVOICENO] ,
					[TAXOVERRIDE] ,
					[EXTWARRANTY] ,
					[CAMPORDERID] ,
					[CAMPSECTION] ,
					[REFORDERID] ,
					[REFSECTION] ,
					[USERCODEID] ,
					[USERCODEVALUE] ,
					[MODIFIED] ,
					[MODIFIEDBY]

                    
								
				)
			VALUES
				( @ORDERID ,
					@SECTION ,
					@SECTIONNUM ,
					@BILLABLE ,
					@SECSTATUS ,
					@OPENED ,
					@COMPLTDATE ,
					@REPREASON ,
					@COMPCDKEY ,
					@COMPCODE ,
					@COMPLAINT ,
					@PRIORITY ,
					@DELREASON ,
					@WARSTATUS ,
					@VENDORID ,
					@SECCOMMENT ,
					@WARRTYPE ,
					@INVOICENO ,
					@TAXOVERRIDE ,
					@EXTWARRANTY ,
					@CAMPORDERID ,
					@CAMPSECTION ,
					@REFORDERID ,
					@REFSECTION ,
					@USERCODEID ,
					@USERCODEVALUE ,
					@MODIFIED ,
					@MODIFIEDBY

                    
								
				)
		SET NOCOUNT ON

		IF @SECSTATUS IN ( 'OPEN', 'CLOSED', 'COMPLETE', 'PENDING', 'CANCELED' ) 
			BEGIN
-- Get the Unit from the ORDERS
				SELECT @UNITID = [UNITID] ,
						@ORDERTYPE = [ORDERTYPE]
					FROM [dbo].[ORDERS] WITH ( NOLOCK )
					WHERE [ORDERID] = @ORDERID



				IF @ORDERTYPE = 'REPAIR' 
					BEGIN
						IF ISNULL(@COMPLTDATE, 0) = 0 
							BEGIN
								SET @COMPLTDATE = @MODIFIED
							END


						EXEC [dbo].[USP_TMWSUITE_CREATE] 
							@ORDERID ,
							@SECTION ,
							@SECTIONNUM ,
							@SECSTATUS ,
							@UNITID ,
							NULL ,
							@COMPCODE ,
							@COMPCDKEY ,
							@COMPLTDATE ,
							@REPREASON ,
							NULL ,
							NULL





						IF UPPER(@SECSTATUS) IN ( 'CLOSED', 'COMPLETE' ) 
							BEGIN
								EXEC [dbo].[USP_ORDERS_INTEGRATION_CREATE] 
									@ORDERID ,
									@SECTION ,
									@ORDERTYPE ,
									@SECSTATUS ,
									@MODIFIED ,
									@MODIFIEDBY ,
									@MODIFIED ,
									@MODIFIEDBY
							END







						IF @SECSTATUS = 'CLOSED' 
							BEGIN
								EXEC [dbo].[USP_UPDATEPMSCHEDULE_CREATE] 
									@ERRORID OUTPUT ,
									@ORDERID ,
									@UNITID ,
									@COMPCDKEY ,
									@COMPCODE ,
									@SECSTATUS ,
									@COMPLTDATE ,
									@MODIFIEDBY
							END
					END
			END

		IF ( @ORDERTYPE = 'INVOICE' ) 
			BEGIN
				IF ( ISNULL(@REFORDERID, -1) > 0 )
					AND ( ISNULL(@REFSECTION, -1) > 0 ) 
					BEGIN
						EXEC [dbo].[USP_ORDERASSMT_COPY] 
							@ASSIGNID OUTPUT ,
							@ORDERID ,
							@SECTION ,
							@REFORDERID ,
							@REFSECTION



						EXEC [dbo].[USP_ORDERASSIGNTASKS_COPY] 
							@ORDERASSIGNTASKSID OUTPUT ,
							@ORDERID ,
							@SECTION ,
							@REFORDERID ,
							@REFSECTION
					END
			END


		EXEC [dbo].[USP_ORDERSEC_STATUS_CREATE] 
			@ORDERID ,
			@SECTION ,
			@SECSTATUS ,
			@MODIFIED ,
			@MODIFIED ,
			@MODIFIEDBY

-- if PO status is "PENDING" log as "Pending" (PCR:5520)
		IF UPPER(@ORDERTYPE) = 'PURCHASE' 
			BEGIN
				IF (
						 SELECT STATUS
							FROM [dbo].[ORDERS] O WITH ( NOLOCK )
							WHERE O.ORDERID = @ORDERID
					 ) = 'PENDING' 
					BEGIN
						EXEC [dbo].[USP_ORDERSEC_STATUS_CREATE] 
							@ORDERID ,
							@SECTION ,
							'PENDING' ,
							@MODIFIED ,
							@MODIFIED ,
							@MODIFIEDBY
					END
				ELSE 
					BEGIN
						EXEC [dbo].[USP_ORDERSEC_STATUS_CREATE] 
							@ORDERID ,
							@SECTION ,
							@SECSTATUS ,
							@MODIFIED ,
							@MODIFIED ,
							@MODIFIEDBY
					END
			END


		SET NOCOUNT OFF
	END
GO
