----------------------------------
--- TMT AMS from TMWSYSTEMS
---  CHANGED 1/21/2015  MB TASK: 553 change procedure to prevent more then one record in Orderln table so we can call this from a trigger.
---  CHANGED 1/19/2015  MB TASK: 553 change procedure to prevent more then one record in Orderln table so we can call this from a trigger.
---  CHANGED 02/17/2010 MB PCR 6629
---  CHNAGED 11/02/2009 MB PCR 6532
---  CHANGED 08/10/2004 MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_ORDERNUM_INVALID_CREATE]
		(
			@ORDERID [INTEGER] ,
			@SHOPID [VARCHAR](12) ,
			@ORDERTYPE [VARCHAR](12) ,
			@ORDERNUM [VARCHAR](12) ,
			@STATUS [VARCHAR](12) ,
			@MODIFIEDBY [VARCHAR](40) = NULL

		)
AS 
		BEGIN
				DECLARE	@MODIFIED [SMALLDATETIME]
				DECLARE	@EXISTING [INTEGER]
				SET @MODIFIED = CAST(GETDATE() AS [SMALLDATETIME])
				SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)
				SELECT	@EXISTING = COUNT(1)
				FROM		[dbo].[INVALORDNUM] WITH ( NOLOCK )
				WHERE		[ORDERID] = @ORDERID


				IF ( @EXISTING > 0 ) 
						BEGIN
								IF ISNULL(@SHOPID, '') <> '' 
										UPDATE	[dbo].[INVALORDNUM]
										SET			[SHOPID] = @SHOPID ,
														[MODIFIED] = @MODIFIED ,
														[MODIFIEDBY] = @MODIFIEDBY
										WHERE		[ORDERID] = @ORDERID


								IF ISNULL(@ORDERTYPE, '') <> '' 
										UPDATE	[dbo].[INVALORDNUM]
										SET			[ORDERTYPE] = @ORDERTYPE ,
														[MODIFIED] = @MODIFIED ,
														[MODIFIEDBY] = @MODIFIEDBY
										WHERE		[ORDERID] = @ORDERID


								IF ISNULL(@ORDERNUM, '') <> '' 
										UPDATE	[dbo].[INVALORDNUM]
										SET			[ORDERNUM] = @ORDERNUM ,
														[MODIFIED] = @MODIFIED ,
														[MODIFIEDBY] = @MODIFIEDBY
										WHERE		[ORDERID] = @ORDERID


								IF ISNULL(@STATUS, '') <> '' 
										UPDATE	[dbo].[INVALORDNUM]
										SET			[STATUS] = @STATUS ,
														[MODIFIED] = @MODIFIED ,
														[MODIFIEDBY] = @MODIFIEDBY
										WHERE		[ORDERID] = @ORDERID


/*Delete the Meterrdg */
								DELETE	FROM [dbo].[METERRDG]
								WHERE		ORDERID = @ORDERID
						END
				ELSE 
						BEGIN
								IF ( SELECT	COUNT(1)
										 FROM		[dbo].[INVALORDNUM]
										 WHERE	ORDERID = @ORDERID
									 ) = 0 
										BEGIN
												INSERT	INTO [dbo].[INVALORDNUM]
																( [ORDERID] ,
																	[SHOPID] ,
																	[ORDERTYPE] ,
																	[ORDERNUM] ,
																	[STATUS] ,
																	[MODIFIED] ,
																	[MODIFIEDBY]
																)
												VALUES	( @ORDERID ,
																	@SHOPID ,
																	@ORDERTYPE ,
																	@ORDERNUM ,
																	@STATUS ,
																	@MODIFIED ,
																	@MODIFIEDBY
																)
										END
						END
		END
GO
