----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 1/6/2016 MB 1/6/2016 MB PTS:97938 include ORDERTEMPLATE in the Procedure USP_ORDERS_DEL
--- CHANGED 3/17/2015  MB TASK:907 Reefer Unit out of Service TMWSUITE
--- CHANGED 02/05/2015 NNP PTS 86698 - New table ORDERREF
--- CHANGED 07/14/2014 MB PCR 9495 - INTEGRATION_MESSAGE needs to have orderid set to null and MODIFIED 
--- and MODIFIEDBY need to be set to the current value
--- CHANGED 07/02/2014 RA PCR 9495 - INTEGRATION_MESSAGE needs to have orderid set to null
--- CHANGED 04/04/2014 BP PCR 9558 EST ORDER DELETION
--- CHANGED 2/11/2014 RA PCR:C683291 
--- CHANGED 5/6/2013  MB PCR:8916
--- CHANGED 7/5/2011  MB PCR: 7673
--- CHANGED 6/16/2011  MB PCR:7363
---  CHANGED 06/10/2011 MB
---  CHANGED 07/23/2010 MB
---  CHNAGED 11/02/2009 MB PCR 6532
---  CHANGED 08/01/2008 MB
---  CHANGED 07/09/2008 RA
---  CHANGED 11/14/2007 JA
---  CHANGED 11/09/2007 MB
---  CHANGED 11/05/2007 MB
---  CHANGED 07/25/2007 MB
---  CHANGED 05/16/2007 MB
---  CHANGED 05/08/2007 MB
---  CHANGED 05/01/2007 MB
---  CHANGED 05/21/2003 MB
----------------------------------
CREATE  PROCEDURE [dbo].[USP_ORDERS_DEL]
		(
			@ORDERID [INTEGER] ,
			@MODIFIEDBY [VARCHAR](40) = NULL ,
			@OLD_MODIFIED [SMALLDATETIME] = NULL ,
			@ADDPARTSTOINV [CHAR](1) = NULL       
      
		)
AS 
		BEGIN
				DECLARE	@MINORDERSECID [INTEGER]
				DECLARE	@MAXORDERSECID [INTEGER]
				DECLARE	@SECTION [INTEGER]
-- DECLARE @TRANSID [INTEGER]
				DECLARE	@REFORDERID [INTEGER]
				DECLARE	@REFORDERTYPE [VARCHAR](12)
				DECLARE	@ROTYPE [VARCHAR](12)
				DECLARE	@MINREFORDERID [INTEGER]
				DECLARE	@MAXREFORDERID [INTEGER]
				DECLARE	@PLANNERID [INTEGER]
				DECLARE	@SHOPID [VARCHAR](12)
				DECLARE	@ORDERTYPE [VARCHAR](12)
				DECLARE	@ORDERNUM [VARCHAR](12)
				DECLARE	@STATUS [VARCHAR](12)
				DECLARE	@MODIFIED [SMALLDATETIME]
            
				SET @MODIFIED = GETDATE()

				DECLARE	@REFORDER TABLE
						(
							[REFORDERID2] [INTEGER] IDENTITY ,
							[REFORDERTYPE] [VARCHAR](12) NULL ,
							[REFORDERID] [INTEGER] NULL
						)
				DECLARE	@ORDERSEC TABLE
						(
							[ORDERSECID] [INTEGER] IDENTITY ,
							[SECTION] [INTEGER] NULL
						)

				IF @ORDERID > 0 
						BEGIN
								IF EXISTS ( SELECT	OC.[ORDERID]
														FROM		[dbo].[ORDERSCHARGE] OC
														WHERE		OC.ORDERID = @ORDERID ) 
										BEGIN
												RAISERROR ('Orders with charge card records cannot be deleted.', 16, 1)

												IF @@TRANCOUNT <= 1 
														BEGIN
																ROLLBACK TRAN
														END
												RETURN
										END


								SELECT	@SHOPID = [SHOPID] ,
												@ORDERTYPE = [ORDERTYPE] ,
												@ORDERNUM = [ORDERNUM] ,
												@STATUS = 'DELETED'
								FROM		[dbo].[ORDERS] WITH ( NOLOCK )
								WHERE		[ORDERID] = @ORDERID


-- delete Sections on order
								INSERT	INTO @ORDERSEC
												( [SECTION]
                              
                            
												)
												SELECT	[SECTION]
												FROM		[dbo].[ORDERSEC] (NOLOCK)
												WHERE		[ORDERID] = @ORDERID

								SELECT	@MINORDERSECID = ISNULL(MIN([ORDERSECID]), 1)
								FROM		@ORDERSEC
								SELECT	@MAXORDERSECID = [dbo].[TMT_INCREMENT](ISNULL(MAX([ORDERSECID]),
																															1))
								FROM		@ORDERSEC
                      
								WHILE @MINORDERSECID <= @MAXORDERSECID 
										BEGIN
												SELECT	@SECTION = [SECTION]
												FROM		@ORDERSEC AS O
												WHERE		[ORDERSECID] = @MINORDERSECID
                                 
												EXEC [dbo].[USP_ORDERSEC_DEL] @ORDERID, @SECTION, NULL
												SET @MINORDERSECID = [dbo].[TMT_INCREMENT](@MINORDERSECID)
												SET @SECTION = NULL
										END

                     
-- delete PO for Vendor RO
								INSERT	INTO @REFORDER
												( [REFORDERTYPE] ,
													[REFORDERID]
                              
                            
												)
												SELECT	[ORDERTYPE] AS REFORDERTYPE ,
																[REFORDERID] AS REFORDERID
												FROM		[dbo].[ORDERS] (NOLOCK)
												WHERE		[ORDERID] = @ORDERID

								SELECT	@MINREFORDERID = ISNULL(MIN([REFORDERID2]), 1)
								FROM		@REFORDER

								SELECT	@MAXREFORDERID = [dbo].[TMT_INCREMENT](ISNULL(MAX([REFORDERID2]),
																															1))
								FROM		@REFORDER

								WHILE @MINREFORDERID < @MAXREFORDERID 
										BEGIN
												SELECT	@REFORDERTYPE = [REFORDERTYPE] ,
																@REFORDERID = [REFORDERID]
												FROM		@REFORDER
												WHERE		[REFORDERID2] = @MINREFORDERID

												IF @REFORDERTYPE = 'REPAIR' 
														BEGIN
																SELECT	@ROTYPE = [ROTYPE]
																FROM		[dbo].[REPORDER] (NOLOCK)
																WHERE		[ORDERID] = @ORDERID

																IF @ROTYPE = 'VENDOR RO' 
																		BEGIN
																				EXEC [dbo].[USP_ORDERS_DEL] @REFORDERID,
																						NULL
																		END --vendor ro
														END --repair
												SET @MINREFORDERID = [dbo].[TMT_INCREMENT](@MINREFORDERID)
												SET @REFORDERID = NULL
												SET @REFORDERTYPE = NULL
										END -- WHILE




/*  UPDATE PO REFS IN "ITEMREQ"  */
								UPDATE	[dbo].[ITEMREQ]
								SET			[POORDERID] = NULL ,
												[POSECTION] = NULL ,
												[POLINEID] = NULL ,
												[PURCHPART] = NULL ,
												[REQSTATUS] = 'OPEN'
								FROM		[dbo].[ITEMREQ] WITH ( ROWLOCK )
								WHERE		[POORDERID] = @ORDERID

/*  UPDATE ORDER REFS IN "ITEMREQ"  */
								UPDATE	[dbo].[ITEMREQ]
								SET			[ORDERID] = NULL ,
												[SECTION] = NULL ,
												[LINEID] = NULL
								FROM		[dbo].[ITEMREQ] WITH ( ROWLOCK )
								WHERE		[ORDERID] = @ORDERID

								IF ( SELECT	COUNT(1)
										 FROM		[PLANDTL] (NOLOCK)
										 WHERE	[DESCRIP] LIKE 'Default plan for Repair Order:%'
														AND [ORDERID] = @ORDERID
									 ) > 0 
										BEGIN
												SELECT	@PLANNERID = [PLANNERID]
												FROM		[dbo].[PLANDTL] (NOLOCK)
												WHERE		[ORDERID] = @ORDERID
/*  DELETE ALL CHILDREN IN "PLANNER/PLANDTL"  */
												EXEC [dbo].[SP_PLANNER_DEL] @PLANNERID
										END
								ELSE 
										BEGIN
/*  UPDATE ALL CHILDREN IN "PLANDTL"  */
												UPDATE	[dbo].[PLANDTL]
												SET			[ORDERID] = NULL
												WHERE		[ORDERID] = @ORDERID
										END

/*  UPDATE ALL CHILDREN IN "UNITLONGLAT"  */
								UPDATE	[dbo].[UNITLONGLAT]
								SET			[ORDERID] = NULL
								WHERE		[ORDERID] = @ORDERID

/*  UPDATE ALL CHILDREN IN "PSEXPIRE"  */
								UPDATE	[dbo].[PSEXPIRE]
								SET			[STATUS] = 'DELETED'
								WHERE		[ORDERID] = @ORDERID


/*  UPDATE ALL SUB CHILDREN IN "PSEXPIRE"  */
								UPDATE	[dbo].[PSEXPIRE]
								SET			[STATUS] = 'DELETED'
								WHERE		[PARENT_EXPIREID] IN ( SELECT		[EXPIREID]
																							 FROM			[dbo].[PSEXPIRE] AS P
																							 WHERE		[ORDERID] = @ORDERID )
								 


/*  UPDATE ALL CHILDREN IN "ORDERS"  */
								UPDATE	[dbo].[ORDERS]
								SET			[REFORDERID] = NULL
								WHERE		[REFORDERID] = @ORDERID

/*  UPDATE ALL CHILDREN IN "ORDERS" where REFINVOICE = ORDERID  */
								UPDATE	[dbo].[ORDERS]
								SET			[REFINVOICE] = NULL
								WHERE		[REFINVOICE] = @ORDERID

/*  UPDATE ALL CHILDREN IN "INTEGRATION_MESSAGE" where ORDERID = ORDERID  */
								SELECT	@MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)
								UPDATE	[dbo].[INTEGRATION_MESSAGE]
								SET			[ORDERID] = NULL ,
												[PROCESSED] = 0 ,
												[MODIFIEDBY] = @MODIFIEDBY ,
												[MODIFIED] = @MODIFIED
								WHERE		[ORDERID] = @ORDERID

/*  UPDATE ALL CHILDREN IN "METERRDG"  */
								EXEC [dbo].[USP_METERRDG_ORDER_DELETE] @ORDERID

/*  DELETE ALL CHILDREN IN "PURORDER"  */
								DELETE	[dbo].[PURORDER]
								WHERE		[ORDERID] = @ORDERID

/*  DELETE ALL CHILDREN IN "FUELORDER"  */
								DELETE	[dbo].[FUELORDER]
								WHERE		[ORDERID] = @ORDERID


/*  DELETE ALL CHILDREN IN "ORDERAPPROVAL"  */
								DELETE	[dbo].[ORDERAPPROVAL]
								WHERE		[ORDERID] = @ORDERID



/*  DELETE ALL CHILDREN IN "ORDERNOTES"  */
								DELETE	[dbo].[ORDERNOTES]
								WHERE		[ORDERID] = @ORDERID

/*  DELETE ALL CHILDREN IN "INVORDER"  */
								DELETE	[dbo].[INVORDER]
								WHERE		[ORDERID] = @ORDERID

/*  DELETE ALL CHILDREN IN "TRANSORDER"  */
								DELETE	[dbo].[TRANSORDER]
								WHERE		[ORDERID] = @ORDERID

/*  DELETE ALL CHILDREN IN "CLAIMORDER"  */
								DELETE	[dbo].[CLAIMORDER]
								WHERE		[ORDERID] = @ORDERID

/*  DELETE ALL CHILDREN IN "ORDERSCHARGE"  */
								DELETE	[dbo].[ORDERSCHARGE]
								WHERE		[ORDERID] = @ORDERID

/*  DELETE ALL CHILDREN IN "REPORDER"  */
								DELETE	FROM [dbo].[REPORDER]
								WHERE		[ORDERID] = @ORDERID

/*  DELETE ALL CHILDREN IN "REPORDER"  */
								DELETE	FROM [dbo].[ESTORDER]
								WHERE		[ORDERID] = @ORDERID
                     
/*  DELETE ALL CHILDREN IN "NONCOMP"  */
								DELETE	FROM [dbo].[NONCOMP]
								WHERE		[TABLENAMEID] = @ORDERID
												AND UPPER([TABLENAME]) = 'ORDERS'

/*  DELETE ALL CHILDREN IN "UNITACCESSORIES"  */
								DELETE	FROM [dbo].[UNITACCESSORIES]
								WHERE		[ORDERID] = @ORDERID


/*  DELETE ALL CHILDREN IN "ORDERREF"  */
								DELETE	FROM [dbo].[ORDERREF]
								WHERE		[ORDERID] = @ORDERID
												OR [REFORDERID] = @ORDERID


			/*  DELETE ALL CHILDREN IN "[ORDERTEMPLATE"  */
                                DELETE FROM [dbo].[ORDERTEMPLATE] 
								WHERE [ORDERID] = @ORDERID


/* SET ORDERID TO NULL IN GATE_ACTIVITY*/
								UPDATE	[dbo].[GATE_ACTIVITY]
								SET			[ORDERID] = NULL
								WHERE		[ORDERID] = @ORDERID


								EXEC [dbo].[USP_ORDERNUM_INVALID_CREATE] @ORDERID, @SHOPID,
										@ORDERTYPE, @ORDERNUM, @STATUS, NULL


								IF ( ISNULL(@OLD_MODIFIED, '01/02/1901') = '01/02/1901' ) 
										BEGIN
												DELETE	FROM [dbo].[ORDERS] WITH ( ROWLOCK )
												WHERE		[ORDERID] = @ORDERID
										END
								ELSE 
										BEGIN
												DELETE	FROM [dbo].[ORDERS] WITH ( ROWLOCK )
												WHERE		[ORDERID] = @ORDERID
																AND [MODIFIED] = @OLD_MODIFIED
										END
						END
		END
GO
