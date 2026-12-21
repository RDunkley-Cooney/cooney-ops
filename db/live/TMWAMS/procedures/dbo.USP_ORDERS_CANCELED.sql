----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 6/9/2015 MB DS#196, PTS#81915 : PMs: the last done date is being updated when a PM section is cancelled.
----------------------------------
CREATE PROCEDURE [dbo].[USP_ORDERS_CANCELED]
		(
		  @ERRORID [INTEGER] OUTPUT,
			@ORDERID [INTEGER] ,
			@ORDERTYPE [VARCHAR](12) ,			
			@MODIFIED [DATETIME] = NULL ,
			@MODIFIEDBY [VARCHAR](40) = NULL ,
			@NET [CHAR](1) = NULL 
)
AS
BEGIN			
				DECLARE	@PMI [INTEGER]
				DECLARE	@PMMAX [INTEGER]			
				DECLARE	@DEBUG [BIT]           
				DECLARE	@BLANK [CHAR](1)
				DECLARE	@YES [CHAR](1)
				DECLARE	@NO [CHAR](1)
				DECLARE	@COMPCDKEY [VARCHAR](12)
				DECLARE	@STATUSDATE [DATETIME]
				DECLARE	@COMPCODE [VARCHAR](12)
				DECLARE	@REPREASON [VARCHAR](12)	
				DECLARE	@SECTION [INTEGER]			
				DECLARE	@SECSTATUS [VARCHAR](12)								
				DECLARE	@UNITID [INTEGER]				
				DECLARE	@CANCELEDSATUS [VARCHAR](12)					
				
				DECLARE	@PMSCHEDULE TABLE
						(
							[PMTEMPID] [INT] IDENTITY(1, 1)
															 NOT NULL ,
							[COMPCDKEY] [VARCHAR](12) NULL ,
							[COMPCODE] [VARCHAR](12) NULL ,
							[STATUSDATE] [DATETIME] NULL ,
							[REPREASON] [VARCHAR](12) NULL ,
							[SECTION] [INTEGER] NULL ,
							[SECSTATUS] [VARCHAR](12) NULL
						)

				SET @YES = CHAR(89)
				SET @NO = CHAR(78)
				SET @BLANK = CHAR(32)
				SET @DEBUG = 0 -- Set @DEBUG = 0 for off and @DEBUG = 1 for on  	
				SET @CANCELEDSATUS = 'CANCELED'
        SET @ERRORID = 0


-- start PMSCHEDULE
												IF @NET = @YES AND @ORDERTYPE = 'REPAIR'
														BEGIN

																DELETE	FROM @PMSCHEDULE
																INSERT	INTO @PMSCHEDULE
																				SELECT	[COMPCDKEY] AS [COMPCDKEY] ,
																								[COMPCODE] AS [COMPCODE] ,
																								[COMPLTDATE] AS [STATUSDATE] ,
																								[REPREASON] AS [REPREASON] ,
																								[SECTION] AS [SECTION] ,
																								[SECSTATUS] AS [SECSTATUS]
																				FROM		[dbo].[ORDERSEC] OS
																				WHERE		[ORDERID] = @ORDERID





																SELECT	@PMI = MIN(PMTEMPID)
																FROM		@PMSCHEDULE
																SELECT	@PMI = ISNULL(@PMI, 0)
																SELECT	@PMMAX = MAX(PMTEMPID) + 1
																FROM		@PMSCHEDULE
																SELECT	@PMMAX = ISNULL(@PMMAX, 1)

																WHILE @PMI < @PMMAX 
																		BEGIN
																				SELECT	@COMPCDKEY = [dbo].[TMT_TRIM]([COMPCDKEY]) ,
																								@COMPCODE = [dbo].[TMT_TRIM]([COMPCODE]) ,
																								@STATUSDATE = [STATUSDATE] ,
																								@REPREASON = [dbo].[TMT_TRIM]([REPREASON]) ,
																								@SECTION = [SECTION] ,
																								@SECSTATUS = [dbo].[TMT_TRIM]([SECSTATUS])
																				FROM		@PMSCHEDULE
																				WHERE		[PMTEMPID] = @PMI




																				IF ISNULL(@UNITID, -1) = -1 
																						BEGIN
																								SELECT	@UNITID = UNITID
																								FROM		[dbo].[ORDERS] AS O
																												WITH ( NOLOCK )
																								WHERE		[ORDERID] = @ORDERID

																						END

																				IF @SECSTATUS = @CANCELEDSATUS 
																						BEGIN
																								EXEC [dbo].[USP_UPDATEPMSCHEDULE_CREATE] @ERRORID OUTPUT,
																										@ORDERID, @UNITID,
																										@COMPCDKEY, @COMPCODE,
																										@CANCELEDSATUS,
																										@STATUSDATE, @MODIFIEDBY

																								DELETE	FROM [dbo].[INTEGRATION_PMDUE]
																								WHERE		[UNITID] = @UNITID
																												AND [COMPCDKEY] = @COMPCDKEY
																												AND [COMPCODE] = @COMPCODE
																												AND [INTEGRATIONID] = [dbo].[TMT_INTEGRATIONID]('TMWAMS')
																												AND [CREATEDON] = CAST(ISNULL([dbo].[TMT_INTEGRATION_SEC_INTVALUE]([dbo].[TMT_INTEGRATIONID]('TMWAMS'),
																															'C', 'TMT',
																															'TMW AMS',
																															'LASTRUN'),
																															'01/02/1901') AS DATETIME)

																						END

																								
																								
																				IF @DEBUG = 1 
																						BEGIN
																								PRINT 'END PMSCHEDULE'
																						END	
																										
																				SELECT	@PMI = [dbo].[TMT_INCREMENT](@PMI)			

--	SET @WARSTATUS = 0 
																		END
--- End Warranty Code 
																																							
--SELECT @PMI AS PMIcount
														END   -- END PMSCHEDULE			
														
														
END  -- end procedure
GO
