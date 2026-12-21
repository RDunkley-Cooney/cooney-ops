----------------------------------
--- TMT AMS from TMWSYSTEMS
---  CHANGED 1/21/2015  MB TASK: 553 change procedure to prevent more then one record in Orderln table so we can call this from a trigger.
---  changed 07/21/2010 MB
---  CHANGED 10/28/2008 JP/MB
---  CHANGED 05/16/2007 MB
---  CHANGED 06/30/2006 MB
--- Created 11/29/2005 MB
----------------------------------
CREATE  TRIGGER [dbo].[TD_ORDERS] ON [dbo].[ORDERS]
		FOR DELETE
AS
		BEGIN
				IF @@ROWCOUNT = 0 
						RETURN
				DECLARE	@MINORDERID [INTEGER]
				DECLARE	@MAXORDERID [INTEGER]
				DECLARE	@ORDERID [INTEGER]
				DECLARE	@SHOPID [VARCHAR](12)
				DECLARE	@ORDERTYPE [VARCHAR](12)
				DECLARE	@ORDERNUM [VARCHAR](24)
				DECLARE	@STATUS [VARCHAR](12)
				DECLARE	@ORDERS TABLE
						(
							[TEMPID] [INTEGER] IDENTITY(1, 1)
																 NOT NULL ,
							[ORDERID] [INTEGER] NOT NULL ,
							[SHOPID] [VARCHAR](12) NULL ,
							[ORDERTYPE] [VARCHAR](12) NULL ,
							[ORDERNUM] [VARCHAR](24) NULL ,
							[STATUS] [VARCHAR](12) NULL
						)

				INSERT	INTO @ORDERS
								( [ORDERID] ,
									[SHOPID] ,
									[ORDERTYPE] ,
									[ORDERNUM] ,
									[STATUS] 
								)
								SELECT	[ORDERID] ,
												[SHOPID] ,
												[ORDERTYPE] ,
												[ORDERNUM] ,
												[STATUS]
								FROM		DELETED


				SELECT	@MINORDERID = ISNULL(MIN([TEMPID]), 1)
				FROM		@ORDERS
				SELECT	@MAXORDERID = [dbo].[TMT_INCREMENT](ISNULL(MAX([TEMPID]), 1))
				FROM		@ORDERS

				WHILE @MINORDERID < @MAXORDERID 
						BEGIN
								SELECT	@ORDERID = [ORDERID] ,
												@SHOPID = [SHOPID] ,
												@ORDERTYPE = [ORDERTYPE] ,
												@ORDERNUM = [ORDERNUM] ,
												@STATUS = [STATUS]
								FROM		@ORDERS
								WHERE		[TEMPID] = @MINORDERID

								BEGIN TRY
                
										EXEC [dbo].[USP_ORDERS_DEL] @ORDERID

										IF ( SELECT	COUNT(1)
												 FROM		[dbo].[INVALORDNUM]
												 WHERE	[ORDERID] = @ORDERID
												   AND  [ORDERTYPE] = @ORDERTYPE
											 ) = 0 
												BEGIN
														EXEC [dbo].[USP_ORDERNUM_INVALID_CREATE] @ORDERID,
																@SHOPID, @ORDERTYPE, @ORDERNUM, @STATUS, NULL                
												END								
								
								
								
								
								END TRY
								BEGIN CATCH
										PRINT 'You need to use USP_ORDERS_DEL to delete this record'
								END CATCH
								SET @ORDERID = NULL
								SET @SHOPID = NULL
								SET @ORDERTYPE = NULL
								SET @STATUS = NULL
								SET @MINORDERID = [dbo].[TMT_INCREMENT](@MINORDERID)
						END
		END
GO
