----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 5/7/2015  MB Task: 1216 -- is missing fields TRC_AMS_TYPE and TRl_AMS_TYPE  
---  coming from the the Suite procedure TMW_GATE_IN_OUT_SP. 
--- CHANGED 9/17/2013  MB PCR:7119A
--- CHANGED 9/6/2013  MB PCR:8304
--- CHANGED 6/26/2013  MB PCR:8304
--- CHANGED 6/13/2013  MB PCR:8304
--- CHANGED 6/12/2013  MB PCR:8304
--- CHANGED 6/11/2013  MB PCR:8304
--- CHANGED 6/6/2013  MB PCR:8304
--- CHANGED 3/21/2013  MB PCR:8304
---  CREATED 9/7/2012 MB (PCR: 8304)
----------------------------------
CREATE PROCEDURE [dbo].[USP_TMWSUITE_GATEIN_GET]
	(
		@ERRORID [INTEGER] OUTPUT ,
		@MESSAGE [VARCHAR](256) OUTPUT ,
		@UNITID [INTEGER] = NULL ,
		@UNITNUMBER [VARCHAR](24) = NULL ,
		@CUSTOMERNAME [VARCHAR](24) = NULL
      

       
      
	)
AS 
	BEGIN
		DECLARE @SSTRING [VARCHAR](75)
		DECLARE @SERVER [VARCHAR](35)
		DECLARE @DATABASE [VARCHAR](35)
           -- DECLARE @UNITNUMBER [VARCHAR](24)
		DECLARE @UNITTYPE [VARCHAR](12)
		DECLARE @UNITMAKE [VARCHAR](12)
		DECLARE @TRLUNITID [INTEGER]
		DECLARE @INTEGRATIONID [INTEGER]
		DECLARE @INTERFACEUNIT [CHAR](1)
		DECLARE @COMPANYID [VARCHAR](12)
		DECLARE @BLANK [CHAR](1)
		DECLARE @YES [CHAR](1)
		DECLARE @NO [CHAR](1)
		DECLARE @SQL [NVARCHAR](4000)
		SET @ERRORID = 0
		DECLARE @T1 TABLE
			(
				CURRENTLY_LOADED VARCHAR(1) ,
				LGH_NUMBER [INTEGER] NULL ,
				DUE_OUT DATETIME NULL ,
				ORD_BILLTO [VARCHAR](12) NULL ,
				ORD_MINTEMP [INTEGER] NULL ,
				LGH_DRIVER1 [VARCHAR](12) NULL ,
				TRC_OWNER [VARCHAR](12) NULL ,
				LGH_PRIMARY_TRAILER [VARCHAR](12) NULL ,
				LGH_OUTSTATUS [VARCHAR](12) NULL ,
				TRC_AMS_TYPE [VARCHAR](12) NULL ,
				TRl_AMS_TYPE [VARCHAR](12) NULL
			)




		SET @INTEGRATIONID = [dbo].[TMT_INTEGRATIONID]('TMWSUITE')
		SET @YES = CHAR(89)
		SET @NO = CHAR(78)
		SET @BLANK = CHAR(32)

		SET NOCOUNT ON
		IF ISNULL(@UNITID, -1) < 1
			AND ISNULL(@UNITNUMBER, @BLANK) <> @BLANK 
			BEGIN
				SELECT @UNITID = [dbo].[TMT_UNITIDFROMUNITNUMBER](@UNITNUMBER,
																													@CUSTOMERNAME,
																													@COMPANYID,
																													@UNITTYPE, @UNITMAKE,
																													@YES)
			END
              
            

                     
		SELECT @SERVER = ISNULL([dbo].[TMT_INTEGRATION_INTVALUE](@INTEGRATIONID,
																														 'C', 'TMT',
																														 'SERVER NAME'),
														@BLANK)
		SELECT @DATABASE = ISNULL([dbo].[TMT_INTEGRATION_INTVALUE](@INTEGRATIONID,
																															'C', 'TMT',
																															'DATABASE NAME'),
															@BLANK)

		IF ISNULL(( [dbo].[TMT_INTEGRATION_INTVALUE](@INTEGRATIONID, 'C', 'TMT',
																								 'ENABLED') ), @NO) = @YES
			AND ISNULL(@DATABASE, @BLANK) <> @BLANK 
			BEGIN
				IF ISNULL(@UNITID, -1) > 0 
					BEGIN
               
               
						SELECT @SSTRING = [dbo].[TMT_CREATE_SSTRING](@SERVER, @DATABASE)
						SET @SQL = 'EXEC ' + @SSTRING
							+ '[TMW_GATE_IN_OUT_SP] @localunitnumber, @localMessage OUTPUT'

						SELECT @UNITNUMBER = ISNULL(NULLIF([dbo].[TMT_INTEGRATION_XREF](CAST([UNITID] AS VARCHAR(24)),
																															NULL,
																															@INTEGRATIONID,
																															'UNITID'),
																							 CAST([UNITID] AS VARCHAR(24))),
																				[UNITNUMBER]) ,
								@INTERFACEUNIT = CAST(ISNULL([dbo].[TMT_INTEGRATION_XREF](CAST([UNITID] AS VARCHAR(24)),
																															NULL,
																															@INTEGRATIONID,
																															'USEEXTUNITID'),
																						 @NO) AS CHAR(1))
							FROM [UNITS]
							WHERE [UNITID] = @UNITID
								AND [STATUS] <> ( 'REPORTS ONLY' )
								AND [ACTIVECODE] = 'Y'
							ORDER BY [UNITNUMBER]
                                                          
                              
                              
						IF ISNULL(@UNITNUMBER, '-100') = '-100' 
							BEGIN
								SET @INTERFACEUNIT = ISNULL(@INTERFACEUNIT, @YES)
								SELECT @UNITNUMBER = [UNITNUMBER]
									FROM [dbo].[UNITS] AS U WITH ( NOLOCK )
									WHERE U.[UNITID] = @UNITID
							END
                              
                              

						SET NOCOUNT OFF
						IF ISNULL(@INTERFACEUNIT, @NO) <> @NO 
							BEGIN
								BEGIN TRY

									INSERT INTO @T1
											( CURRENTLY_LOADED ,
												LGH_NUMBER ,
												DUE_OUT ,
												ORD_BILLTO ,
												ORD_MINTEMP ,
												LGH_DRIVER1 ,
												TRC_OWNER ,
												LGH_PRIMARY_TRAILER ,
												LGH_OUTSTATUS ,
												TRC_AMS_TYPE ,
												TRL_AMS_TYPE
											)
											EXEC SP_EXECUTESQL 
												@SQL ,
												N'@LOCALUNITNUMBER VARCHAR(24), @LOCALMESSAGE VARCHAR(256) OUTPUT ' ,
												@UNITNUMBER ,
												@MESSAGE OUTPUT
								END TRY
								BEGIN CATCH
									SET @MESSAGE = 'Not able to connect to TMWSuite'
									SET @ERRORID = 670
								END CATCH

							END
						ELSE 
							BEGIN
								SET @MESSAGE = 'Unit is not Interfaced'
								SET @ERRORID = 827                         
							END
                        
                        
					END
                        

			END
		DECLARE @TRLUNITNUMBER [VARCHAR](24)
		SELECT TOP 1 @TRLUNITNUMBER = ISNULL([dbo].[TMT_INTEGRATION_XREF](NULL,
																															NULLIF([LGH_PRIMARY_TRAILER],
																															'UNKNOWN'),
																															[dbo].[TMT_INTEGRATIONID]('TMWSUITE'),
																															'UNITID'), -100)
			FROM @T1 AS T
            
		SET @TRLUNITID = @TRLUNITNUMBER
                    
		IF @TRLUNITNUMBER = '-100' 
			BEGIN           
               
               
				SELECT TOP 1 @TRLUNITID = UNITID
					FROM [dbo].[UNITS] AS U 
					INNER JOIN @T1 AS T
					ON
						U.[UNITNUMBER] = T.[LGH_PRIMARY_TRAILER]
			END
            

		SELECT UPPER([Currently_loaded]) AS CURRENTLY_LOADED ,
				[lgh_number] ,
				[DUE_OUT] ,
				[ORD_BILLTO] ,
				[ORD_MINTEMP] ,
				[LGH_DRIVER1] ,
				NULLIF([TRC_OWNER], 'UNKNOWN') AS TRC_OWNER ,
				@TRLUNITID AS TRLUNITID ,
				NULLIF([LGH_PRIMARY_TRAILER], 'UNKNOWN') AS LGH_PRIMARY_TRAILER ,
				CASE T.LGH_OUTSTATUS
					WHEN 'PLN' THEN 'Planned'
					WHEN 'DSP' THEN 'Dispatched'
					WHEN 'STD' THEN 'Started'
					ELSE 'Unknown'
				END AS [LGH_DRIVERSTATUS]
			FROM @T1 AS T


	END
GO
