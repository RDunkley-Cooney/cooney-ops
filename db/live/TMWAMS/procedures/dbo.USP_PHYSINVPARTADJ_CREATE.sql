----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 4/14/2015  MB Issue# 605 Force a change
--- CHANGED 12/30/2014  MB Issue# 605, PTS#New 
---  CHANGED 02/10/2010 JA
--- CHANGED 01/22/2009 MB
--- CHANGED 11/03/2008 NP/MB
--- CHANGED 09/18/2008 MB
--- CREATED 09/11/2008 MB
------------------------------
CREATE PROCEDURE [dbo].[USP_PHYSINVPARTADJ_CREATE] @ERRORID [INTEGER] OUTPUT ,
	@SHOPID [VARCHAR](12) ,
	@ITEMID [INTEGER] ,
	@BINID [VARCHAR](12) = NULL ,
	@ACTUAL [NUMERIC](15, 6) ,
	@ADJCOST [NUMERIC](15, 6) ,
	@ONORDER [NUMERIC](15, 6) = NULL ,
	@PHYSINVNOID [INTEGER] = NULL ,
	@ALLOWCLOSE [CHAR](1) = NULL
AS 
	BEGIN
--  DECLARE @PHYSINVNOID     [INTEGER]
		DECLARE @PINVITEMID [INTEGER]
		DECLARE @COUNT [INTEGER]
		DECLARE @INTAX [NUMERIC](15, 6)
		DECLARE @ACCTTYPE [VARCHAR](12)
		DECLARE @NOW [DATETIME]
		DECLARE @OUTQTY [NUMERIC](15, 6)
		DECLARE @OUTCOST [NUMERIC](15, 6)
		DECLARE @OUTTAX [NUMERIC](15, 6)
		DECLARE @CURRENTVALUE [NUMERIC](15, 6)
		DECLARE @RMVQTY [NUMERIC](15, 6)
		DECLARE @ACCTMETHOD [VARCHAR](12)
		DECLARE @OUTORDERID [INTEGER]
		DECLARE @OUTSECTION [INTEGER]
		DECLARE @OUTLINEID [INTEGER]
		DECLARE @ORDERID [INTEGER]
		DECLARE @SECTION [INTEGER]
		DECLARE @LINEID [INTEGER]
		DECLARE @QTYRCVD1 [NUMERIC](15, 6)
		DECLARE @INVCOUNT [NUMERIC](15, 6)
		DECLARE @POSINVCOUNT [NUMERIC](15, 6)
		DECLARE @MINTEMPID [INTEGER]
		DECLARE @MAXTEMPID [INTEGER]
		DECLARE @BLANK [CHAR](1)
		DECLARE @C [CHAR](1)
		DECLARE @O [CHAR](1)
		DECLARE @Y [CHAR](1)
		DECLARE @OUTTAXINVEN [NUMERIC](15, 6)  
		DECLARE @PINVITEM TABLE
			(
				[TEMPID] [INTEGER] IDENTITY(1, 1)
													 NOT NULL ,
				[PINVITEMID] [INTEGER] NULL ,
				[ITEMID] [INTEGER] NULL ,
				[ACTUAL] [NUMERIC](15, 6) NULL ,
				[ADJCOST] [NUMERIC](15, 6) NULL ,
				[BINID] [VARCHAR](12) NULL
			)
  
  
    -- internal comment
		SET @BLANK = CHAR(32)
		SET @Y = CHAR(89)
		SET @ERRORID = 0
		SET @NOW = GETDATE()
		SET @INTAX = 0
		SELECT @ALLOWCLOSE = ISNULL(@ALLOWCLOSE, @Y)
  
		IF ISNULL(@BINID, @BLANK) = @BLANK 
			BEGIN
				SELECT @BINID = [BINID]
					FROM [dbo].[ITEMINV] WITH ( NOLOCK )
					WHERE [ITEMID] = @ITEMID
						AND [PICKORDER] = 0
			END
  
		IF (
				 SELECT [SHOPID]
					FROM [dbo].[SHOP]
					WHERE [SHOPID] = @SHOPID
			 ) = @SHOPID 
			BEGIN
  
				IF (
						 SELECT DISTINCT [ITEMID]
							FROM [dbo].[ITEMINV] WITH ( NOLOCK )
							WHERE [ITEMID] = @ITEMID
					 ) = @ITEMID 
					BEGIN
  
						SELECT @CURRENTVALUE = [ONHAND]
							FROM [dbo].[ITEMINV] WITH ( NOLOCK )
							WHERE [ITEMID] = @ITEMID
								AND [BINID] = @BINID
  
  
						IF ( (
									 SELECT COUNT(1)
										FROM [dbo].[ITEMINV]
										WHERE [ITEMID] = @ITEMID
											AND [BINID] = @BINID
								 ) > 0 ) 
							BEGIN
								IF ISNULL(@PHYSINVNOID, -1) = -1 
									BEGIN
										EXEC [dbo].[SP_NEXT_GEN_PHYSINV_PHYSINVNO] 
											1 ,
											@PHYSINVNOID OUTPUT
    
										EXEC [dbo].[USP_PINVITEM_CREATE] 
											@COUNT OUTPUT ,
											@PHYSINVNOID OUTPUT ,
											@SHOPID ,
											'P' ,
											@BINID ,
											@BINID ,
											@ITEMID ,
											@ITEMID ,
											'0' ,
											@NOW ,
											'0' ,
											@Y ,
											@Y ,
											@BLANK
									END

								IF @CURRENTVALUE > @ACTUAL 
									SET @INVCOUNT = @ACTUAL - @CURRENTVALUE
								ELSE 
									IF @CURRENTVALUE < @ACTUAL 
										SET @INVCOUNT = ABS(@CURRENTVALUE - @ACTUAL)
    



								IF @CURRENTVALUE = @ACTUAL 
									BEGIN
										PRINT 'RETURN'
										RETURN
									END    

								SET @POSINVCOUNT = ABS(@INVCOUNT)



    
								IF ISNULL(@INVCOUNT, -1) > 0
									AND ISNULL(@ITEMID, -1) > 0 
									BEGIN
										SET @ORDERID = 0
										SET @SECTION = 0
										SET @LINEID = 0
										EXEC [dbo].[SP_INVTRANS] 
											@BINID ,
											@ITEMID ,
											@INVCOUNT ,
											@ADJCOST ,
											0 ,
											@ORDERID ,
											@SECTION ,
											@LINEID ,
											NULL ,
											NULL ,
											NULL ,
											@NOW ,
											@OUTQTY OUTPUT ,
											@OUTCOST OUTPUT ,
											@OUTTAX OUTPUT ,
											NULL ,
											@OUTTAXINVEN OUTPUT
    
										IF ISNULL(@ONORDER, -1) > -1 
											BEGIN
												UPDATE [dbo].[ITEM]
													SET	[ONORDER] = ( @ONORDER )
													WHERE [ITEMID] = @ITEMID
											END
									END
								ELSE 
									IF @INVCOUNT < 0 
										BEGIN
    -- DECLARE @RMVQTY [INTEGER]
											SET @RMVQTY = 0

    
											WHILE ( @POSINVCOUNT > 0 ) 
												BEGIN
													EXEC [dbo].[SP_RMVITEMCOST] 
														@ACCTMETHOD ,
														@ITEMID ,
														@POSINVCOUNT ,
														@ORDERID ,
														@OUTQTY OUTPUT ,
														@OUTCOST OUTPUT ,
														@OUTTAX OUTPUT ,
														@OUTORDERID OUTPUT ,
														@OUTSECTION OUTPUT ,
														@OUTLINEID OUTPUT
													SET @RMVQTY = @RMVQTY + @OUTQTY
        
													IF ( @OUTQTY > 0 ) 
														BEGIN
															SET @POSINVCOUNT = ( @POSINVCOUNT - @OUTQTY )
														END
													ELSE 
														BEGIN
															SET @POSINVCOUNT = 0
														END --ELSE
        
												END  -- End While
    
											EXEC [dbo].[SP_RMVITEMINV] 
												@ITEMID ,
												@BINID ,
												@RMVQTY
										END  -- End Else
    
								SELECT @PINVITEMID = [PINVITEMID]
									FROM [dbo].[PINVITEM] WITH ( NOLOCK )
									WHERE [PHYSINVNO] = @PHYSINVNOID
										AND [BINID] = @BINID
										AND [ITEMID] = @ITEMID



    
								SELECT @ACCTTYPE = [ACCTTYPE] ,
										@ADJCOST = ISNULL(@ADJCOST, [LASTCOST])
									FROM [dbo].[ITEM] WITH ( NOLOCK )
									WHERE [ITEMID] = @ITEMID
    
								EXECUTE [dbo].[USP_PINVITEM_UPD] 
									@PINVITEMID ,
									@ITEMID ,
									@BINID ,
									@PHYSINVNOID ,
									@POSINVCOUNT ,
									'1' ,
									@ADJCOST ,
									@ACCTTYPE ,
									NULL
    
								INSERT INTO @PINVITEM
										( [PINVITEMID] ,
											[ACTUAL] ,
											[ADJCOST] ,
											[BINID]
										)
										SELECT [PINVITEMID] ,
												[EXPECTED] ,
												[ADJCOST] ,
												[BINID]
											FROM [dbo].[PINVITEM]
											WHERE [PHYSINVNO] = @PHYSINVNOID
												AND [BINID] <> @BINID
												AND [ITEMID] = @ITEMID
    
								SELECT @MINTEMPID = ISNULL(MIN([TEMPID]), 0)
									FROM @PINVITEM
    
								SELECT @MAXTEMPID = [dbo].[TMT_INCREMENT](ISNULL(MAX([TEMPID]),
																															1))
									FROM @PINVITEM
    
								WHILE @MINTEMPID <= @MAXTEMPID 
									BEGIN
										SELECT @PINVITEMID = [PINVITEMID] ,
												@BINID = [BINID] ,
												@ACTUAL = [ACTUAL] ,
												@ADJCOST = [ADJCOST]
											FROM @PINVITEM
											WHERE [TEMPID] = @MINTEMPID
      
										IF @PINVITEMID IS NOT NULL 
											BEGIN

												EXECUTE [dbo].[USP_PINVITEM_UPD] 
													@PINVITEMID ,
													@ITEMID ,
													@BINID ,
													@PHYSINVNOID ,
													@ACTUAL ,
													'1' ,
													@ADJCOST ,
													@ACCTTYPE ,
													NULL
											END
										SET @PINVITEMID = NULL
										SET @MINTEMPID = [dbo].[TMT_INCREMENT](@MINTEMPID)
									END



								IF @ALLOWCLOSE = @Y 
									BEGIN  
										UPDATE [dbo].[PHYSINV]
											SET	[INVDATE] = @NOW ,
													[STATUS] = 'C'
											WHERE [SHOPID] = @SHOPID
												AND [PHYSINVNO] = @PHYSINVNOID
												AND [INVDATE] = @NOW
												AND [STATUS] = 'O'


										EXECUTE [dbo].[SP_RECALC_ITEM] 
											@ITEMID ,
											@POSINVCOUNT ,
											@ADJCOST ,
											@INTAX
    
    
										EXECUTE [dbo].[SP_ACCTTRANS_INV_CREATE] 
											@PHYSINVNOID ,
											@SHOPID ,
											@ERRORID OUTPUT
									END
                                              
							END -- bins do not match
						ELSE 
							BEGIN
								SET @ERRORID = 700
							END
					END -- ITEMID does not match
				ELSE 
					BEGIN
						SET @ERRORID = 701
					END
  
			END -- SHOPID does not match
		ELSE 
			BEGIN
				SET @ERRORID = 512
			END

	END
GO
