----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 1/23/2015  MB PCR:9221 Broke off Unit from USP_PARTS_RENUMBER
----------------------------------
CREATE PROCEDURE [dbo].[USP_ITEM_RENUMBER]
		(
			@ERRORID [INTEGER] OUTPUT ,
			@PARTID [INTEGER] ,  -- The partid being renumbered (Merging this is the part going away)
			@PARTNUMBER [VARCHAR](24) ,--NEW PART NUMBER  (Merging this is the part going away)
			@DESCRIP [VARCHAR](120) = NULL , --Only changes the Descrip at Part level not Shop item level and is not required.
			@MERGEPARTID [INTEGER] , --(Remaing partid if you are merging parts)
			@MODIFIEDBY [VARCHAR](40) = NULL ,
			@MODIFIED [SMALLDATETIME] = NULL ,
			@DEBUG [BIT] = NULL
		)
AS 
		BEGIN

		
				DECLARE	@OBJTYPE [SMALLINT]
				DECLARE	@OBJID [INT]
				DECLARE	@VENDORID [VARCHAR](12)
				DECLARE	@OLDOBJTYPE [SMALLINT]
				DECLARE	@OLDOBJID [INT]
				DECLARE	@OLDITEMID [INTEGER]				
				DECLARE	@ITEMID [INTEGER]
				DECLARE	@VENDITEMID [INTEGER]
				DECLARE	@MINVENDTEMPID [INTEGER]
				DECLARE	@MAXVENDTEMPID [INTEGER]                                    
				DECLARE	@MINTEMPID [INTEGER]
				DECLARE	@MAXTEMPID [INTEGER]			
				DECLARE	@ITEMINVBINID [VARCHAR](12)
				DECLARE	@ITEMINVITEMID [INTEGER]										
				DECLARE	@STICKYNOTE [VARCHAR](256)
				DECLARE	@PARTSUPPLYID [INTEGER]
				DECLARE	@PRIMSUPPL [CHAR](1)
				DECLARE	@PRICE [NUMERIC](15, 6)
				DECLARE	@PRICEUOM [VARCHAR](12)
				DECLARE	@MINQTY [NUMERIC](15, 6)
				DECLARE	@MINQTYUOM [VARCHAR](12)
				DECLARE	@BIDPRICE [NUMERIC](15, 6)
				DECLARE	@BIDDATE [DATETIME]
				DECLARE	@MFGPARTID [VARCHAR](24)
				DECLARE	@BIDENDDATE [DATETIME]
				DECLARE	@BIDREFNUM [VARCHAR](24)
				DECLARE	@BIDPONUM [VARCHAR](12) 
				DECLARE	@OLDPARTID [INTEGER]
				DECLARE	@ITEMSUPPLYID [INTEGER]
				DECLARE	@MFGCODE [VARCHAR](24)
																
				DECLARE	@BLANK [CHAR](1)
				DECLARE	@NO [CHAR](1)
				DECLARE	@YES [CHAR](1)            
				SET @BLANK = CHAR(32)
				SET @YES = CHAR(89)
				SET @NO = CHAR(78)     								
				SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
				SET @DEBUG = ISNULL(@DEBUG, 0)
				SET @OLDPARTID = @PARTID

				DECLARE	@ITEMLIST TABLE
						(
							TEMPID [INTEGER] IDENTITY ,
							ITEMID [INTEGER] ,
							[OBJTYPE] [SMALLINT] NULL ,
							[OBJID] [INT] NULL
						)
				DECLARE	@ITEMLIST2 TABLE
						(
							TEMPID [INTEGER] IDENTITY ,
							ITEMID [INTEGER] ,
							[OBJTYPE] [SMALLINT] NULL ,
							[OBJID] [INT] NULL
						)


				DECLARE	@ITEMSUPL TABLE
						(
							[TEMPID] [INTEGER] IDENTITY
																 NOT NULL ,
							[SUPPLYID] [int] NOT NULL ,
							[VENDORID] [char](12) NULL ,
							[PRIMSUPPL] [char](1) NULL ,
							[PRICE] [numeric](15, 6) NULL ,
							[PRICEUOM] [char](12) NOT NULL ,
							[MINQTY] [numeric](15, 6) NULL ,
							[MINQTYUOM] [char](12) NOT NULL ,
							[MODIFIED] [smalldatetime] NULL ,
							[MODIFIEDBY] [varchar](40) NULL ,
							[BIDPRICE] [numeric](15, 6) NOT NULL ,
							[BIDDATE] [datetime] NULL ,
							[MFGCODE] [char](12) NULL ,
							[MFGPARTID] [varchar](24) NULL ,
							[BIDENDDATE] [datetime] NULL ,
							[BIDREFNUM] [varchar](24) NULL ,
							[BIDPONUM] [char](12) NULL ,
							[ITEMID] [int] NOT NULL
						)                    

				DECLARE	@ITEMINV TABLE
						(
							[TEMPID] [INTEGER] IDENTITY ,
							[BINID] [char](12) NOT NULL ,
							[ITEMID] [int] NOT NULL
						)





				SET @ERRORID = 0
	
	
				INSERT	INTO @ITEMLIST
								( [ITEMID]

																		
								)
								SELECT	ITEMID
								FROM		[dbo].[ITEM] AS I
								WHERE		[PARTID] = @MERGEPARTID


				INSERT	INTO @ITEMLIST2
								( [ITEMID]

																		
								)
								SELECT	ITEMID
								FROM		[dbo].[ITEM] AS I
								WHERE		[PARTID] = @OLDPARTID
																		
																		
                         --  INSERT INTO @ITEMSUPL																		

-- SELECT * FROM ITEM WHERE ITEMID IN (146,142)

				SELECT	@MINTEMPID = ISNULL(MIN(TEMPID), 0)
				FROM		@ITEMLIST

				SELECT	@MAXTEMPID = [dbo].[TMT_INCREMENT](ISNULL(MAX(TEMPID), 0))
				FROM		@ITEMLIST


				IF @DEBUG = 1 
						BEGIN
								SELECT	'ITEMLIST' ,
												*
								FROM		@ITEMLIST
								UNION
								SELECT	'ITEMLIST2' ,
												*
								FROM		@ITEMLIST2

						END



				IF ( SELECT	COUNT(1)
						 FROM		@ITEMLIST
					 ) > 0 
						BEGIN

								WHILE @MINTEMPID < @MAXTEMPID 
										BEGIN
												SET @OBJTYPE = NULL
												SET @OBJID = NULL
												SET @OLDOBJTYPE = NULL
												SET @OLDOBJID = NULL
												SET @VENDORID = NULL


												SELECT	@ITEMID = ITEMID ,
																@OBJTYPE = OBJTYPE ,
																@OBJID = @OBJID
												FROM		@ITEMLIST2
												WHERE		[TEMPID] = @MINTEMPID


												SELECT	@OLDITEMID = ITEMID ,
																@OLDOBJTYPE = OBJTYPE ,
																@OLDOBJID = @OBJID
												FROM		@ITEMLIST
												WHERE		[TEMPID] = @MINTEMPID

												UPDATE	[dbo].ITEMREQ
												SET			ITEMID = @ITEMID
												WHERE		ITEMID = @OLDITEMID

												UPDATE	[dbo].ITEMCFG
												SET			ITEMID = @ITEMID
												WHERE		ITEMID = @OLDITEMID

												UPDATE	[dbo].ITEMCFG
												SET			COMPITEMID = @ITEMID
												WHERE		COMPITEMID = @OLDITEMID
																						
		

												UPDATE	[dbo].ITEMCOST
												SET			ITEMID = @ITEMID ,
																[MODIFIED] = @MODIFIED ,
																[MODIFIEDBY] = @MODIFIEDBY
												WHERE		ITEMID = @OLDITEMID


												UPDATE	[dbo].EFLDVALS
												SET			OBJTYPE = @OBJTYPE ,
																OBJID = @OBJID
												WHERE		OBJTYPE = @OLDOBJTYPE
																AND OBJID = @OLDOBJID

--SELECT dbo.TMT_MERGEPARTS_AVGCOST(142, 146) AS AVGCOST


												UPDATE	[dbo].ITEM
												SET			ONHAND = 0.0 ,
																ONORDER = 0.0 ,
																[MODIFIED] = @MODIFIED ,
																[MODIFIEDBY] = @MODIFIEDBY
												WHERE		ITEMID = @OLDITEMID

												UPDATE	[dbo].ORDERLN
												SET			ITEMID = @ITEMID ,
																PARTNUMBER = @PARTNUMBER ,
																[MODIFIED] = @MODIFIED ,
																[MODIFIEDBY] = @MODIFIEDBY
												WHERE		LINESTATUS <> 'CLOSED'
																AND ITEMID = @OLDITEMID


												UPDATE	[dbo].ITEMCOST
												SET			ITEMID = @ITEMID ,
																[MODIFIED] = @MODIFIED ,
																[MODIFIEDBY] = @MODIFIEDBY
												WHERE		ITEMID = @OLDITEMID


												IF ( SELECT	COUNT(1)
														 FROM		[dbo].STICKYNOTES (NOLOCK)
														 WHERE	TABLENAME = 'ITEM'
																		AND ROWID = @ITEMID
													 ) = 0 
														BEGIN
																UPDATE	[dbo].STICKYNOTES
																SET			ROWID = @ITEMID
--- NOTE = @PARTNUMBER + ' Sticky Note'
																WHERE		TABLENAME = 'ITEM'
																				AND ROWID = @OLDITEMID
														END
												ELSE 
														BEGIN
																SELECT	@STICKYNOTE = [NOTE]
																FROM		[dbo].[STICKYNOTES] AS S
																WHERE		TABLENAME = 'ITEM'
																				AND ROWID = @OLDITEMID


																UPDATE	[dbo].STICKYNOTES
																SET			[NOTE] = SUBSTRING([NOTE] + @BLANK
																													 + @STICKYNOTE, 0,
																													 256)
																WHERE		TABLENAME = 'ITEM'
																				AND ROWID = @ITEMID                                              


																DELETE	FROM [dbo].STICKYNOTES
																WHERE		TABLENAME = 'ITEM'
																				AND ROWID = @OLDITEMID

																SET @STICKYNOTE = NULL        

														END  


												DELETE	FROM [dbo].ROPKITEM
												WHERE		ITEMID = @OLDITEMID
																AND ROPKLISTID IN ( SELECT	ROPKLISTID
																										FROM		[dbo].ROPKITEM
																										WHERE		ITEMID = @ITEMID )

												UPDATE	[dbo].ROPKITEM
												SET			ITEMID = @ITEMID ,
																[MODIFIED] = @MODIFIED ,
																[MODIFIEDBY] = @MODIFIEDBY
												WHERE		ITEMID = @OLDITEMID

												UPDATE	[dbo].ITEM
												SET			ACTIVECODE = @NO ,
																[MODIFIED] = @MODIFIED ,
																[MODIFIEDBY] = @MODIFIEDBY
												WHERE		ITEMID = @OLDITEMID


												SELECT	@MINTEMPID = [dbo].[TMT_INCREMENT](@MINTEMPID)


										END

						END


				INSERT	INTO @ITEMINV
								( [BINID] ,
									[ITEMID]
				                              
								)
								SELECT	I.[BINID] ,
												I.[ITEMID]
								FROM		[dbo].[ITEMINV] AS I
												INNER JOIN [dbo].[ITEM] AS I2 ON I.[ITEMID] = [I2].[ITEMID]
																												 AND I2.[PARTID] = @OLDPARTID
					

				SELECT	@MINVENDTEMPID = ISNULL(MIN(TEMPID), 0)
				FROM		@ITEMINV

				SELECT	@MAXVENDTEMPID = [dbo].[TMT_INCREMENT](ISNULL(MAX(TEMPID), 0))
				FROM		@ITEMINV


				IF ( SELECT	COUNT(1)
						 FROM		@ITEMINV
					 ) > 0 
						BEGIN                    
								WHILE @MINVENDTEMPID < @MAXVENDTEMPID 
										BEGIN					
												SELECT	@ITEMINVBINID = [BINID] ,
																@ITEMINVITEMID = [ITEMID]
												FROM		@ITEMINV AS I
												WHERE		TEMPID = @MINVENDTEMPID						
					
	
					
												IF ( SELECT	COUNT(1)
														 FROM		[dbo].[ITEMINV] AS I
														 WHERE	BINID = @ITEMINVBINID
																		AND ITEMID = @OLDITEMID
													 ) > 0 
														BEGIN                     
																UPDATE	[dbo].ITEMINV
																SET			ONHAND = ONHAND
																				+ ( SELECT	ISNULL(INVA.ONHAND, 0)
																						FROM		[dbo].ITEMINV INVA ( NOLOCK )
																						WHERE		INVA.BINID = @ITEMINVBINID
																										AND INVA.ITEMID = @OLDITEMID
																					) ,
																				[MODIFIED] = @MODIFIED ,
																				[MODIFIEDBY] = @MODIFIEDBY
																WHERE		BINID = @ITEMINVBINID
																				AND ITEMID = @ITEMINVITEMID
														END        
																										

												SET @MINVENDTEMPID = [dbo].[TMT_INCREMENT](@MINVENDTEMPID)
										END          

						END 

	
        UPDATE ITEM 
        SET PARTID = @MERGEPARTID
        WHERE [PARTID] = @OLDPARTID				
																			
																						
				INSERT	INTO @ITEMSUPL
								( [SUPPLYID] ,
									[VENDORID] ,
									[PRIMSUPPL] ,
									[PRICE] ,
									[PRICEUOM] ,
									[MINQTY] ,
									[MINQTYUOM] ,
									[MODIFIED] ,
									[MODIFIEDBY] ,
									[BIDPRICE] ,
									[BIDDATE] ,
									[MFGCODE] ,
									[MFGPARTID] ,
									[BIDENDDATE] ,
									[BIDREFNUM] ,
									[BIDPONUM] ,
									[ITEMID] 					
				                                          	
								)
								SELECT	[SUPPLYID] ,
												[VENDORID] ,
												[PRIMSUPPL] ,
												[PRICE] ,
												[PRICEUOM] ,
												[MINQTY] ,
												[MINQTYUOM] ,
												I.[MODIFIED] ,
												I.[MODIFIEDBY] ,
												[BIDPRICE] ,
												[BIDDATE] ,
												I.[MFGCODE] ,
												I.[MFGPARTID] ,
												[BIDENDDATE] ,
												[BIDREFNUM] ,
												[BIDPONUM] ,
												I.[ITEMID]
								FROM		[dbo].[ITEMSUPL] AS I
												INNER JOIN [dbo].[ITEM] AS I2 ON I.[ITEMID] = [I2].[ITEMID]
																												 AND I2.[PARTID] = @OLDPARTID				
				


				SELECT	@MINVENDTEMPID = ISNULL(MIN(TEMPID), 0)
				FROM		@ITEMSUPL

				SELECT	@MAXVENDTEMPID = [dbo].[TMT_INCREMENT](ISNULL(MAX(TEMPID), 0))
				FROM		@ITEMSUPL


				IF ( SELECT	COUNT(1)
						 FROM		@ITEMSUPL
					 ) > 0 
						BEGIN                    
								WHILE @MINVENDTEMPID < @MAXVENDTEMPID 
										BEGIN  
                                                               


												SELECT	@ITEMSUPPLYID = [SUPPLYID] ,
																@VENDORID = [VENDORID] ,
																@VENDITEMID = ITEMID,
																@PRIMSUPPL = [PRIMSUPPL] ,
																@PRICE = [PRICE] ,
																@PRICEUOM = [PRICEUOM] ,
																@MINQTY = [MINQTY] ,
																@MINQTYUOM = [MINQTYUOM] ,
																@BIDPRICE = [BIDPRICE] ,
																@BIDDATE = [BIDDATE] ,
																@MFGCODE = [MFGCODE] ,
																@MFGPARTID = [MFGPARTID] ,
																@BIDENDDATE = [BIDENDDATE] ,
																@BIDREFNUM = [BIDREFNUM] ,
																@BIDPONUM = [BIDPONUM] ,
																@MODIFIEDBY = [MODIFIEDBY]
												FROM		@ITEMSUPL
												WHERE		TEMPID = @MINVENDTEMPID
																															
																													

																		

												--IF ( SELECT	COUNT(1)
												--		 FROM		[dbo].[ITEMSUPL] AS I
												--		 WHERE	I.ITEMID = @VENDITEMID
												--				--		AND I.[VENDORID] = @VENDORID
												--	 ) = 0 
													
																EXECUTE [dbo].[USP_SUPPLIER_CREATE] @ITEMSUPPLYID OUTPUT,
																		@PARTSUPPLYID OUTPUT, @MERGEPARTID, @VENDITEMID,
																		@VENDORID, @PRIMSUPPL, @PRICE, @PRICEUOM,
																		@MINQTY, @MINQTYUOM, @BIDPRICE, @BIDDATE,
																		@MFGCODE, @MFGPARTID, @BIDENDDATE,
																		@BIDREFNUM, @BIDPONUM, @MODIFIEDBY

														
												SELECT	@PARTSUPPLYID = NULL ,
																@ITEMSUPPLYID = NULL ,
																@VENDORID = NULL ,
																@PRIMSUPPL = NULL ,
																@PRICE = NULL ,
																@PRICEUOM = NULL ,
																@MINQTY = NULL ,
																@MINQTYUOM = NULL ,
																@BIDPRICE = NULL ,
																@BIDDATE = NULL ,
																@MFGCODE = NULL ,
																@MFGPARTID = NULL ,
																@BIDENDDATE = NULL ,
																@BIDREFNUM = NULL ,
																@BIDPONUM = NULL ,
																@MODIFIEDBY = NULL 														

												SET @MINVENDTEMPID = [dbo].[TMT_INCREMENT](@MINVENDTEMPID)
										END          

						END              


         
        


				UPDATE	ITEMINV
				SET			ONHAND = 0
				FROM		ITEM
				WHERE		ITEM.PARTID = @OLDPARTID
								AND ITEM.ITEMID = ITEMINV.ITEMID

	
		END
GO
