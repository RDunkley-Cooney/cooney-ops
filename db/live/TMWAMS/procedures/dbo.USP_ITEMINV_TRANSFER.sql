----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 9/22/2014 AJT PCR: 9230 fixed capacity check on receiving bin
--- CHANGED 9/11/2013  MB PCR:XXXX
---  CREATED 9/9/2013 MB (PCR: XXXXXX)
----------------------------------
CREATE PROCEDURE [dbo].[USP_ITEMINV_TRANSFER]
	  @ERRORID [INTEGER] OUTPUT
	 ,@ITEMINVIDFROM [INTEGER]
	 ,@ITEMINVIDTO [INTEGER]
	 ,@QUANTITY [NUMERIC](15, 6)
AS 
	  BEGIN
		 DECLARE @ITEMMAXTO [NUMERIC](15,6)
		 DECLARE @ONHANDFROM [NUMERIC](15,6)
		 DECLARE @ONHANDTO [NUMERIC](15,6)
		 SET @ERRORID = 0
		 SET @QUANTITY = ISNULL(@QUANTITY,0)
		 
				 SELECT @ONHANDFROM = ISNULL([ONHAND],0)
				 FROM   [dbo].[ITEMINV]
				 WHERE  [ITEMINVID] = @ITEMINVIDFROM         
				 
				 SELECT @ONHANDTO = ISNULL([ONHAND],0)
				 FROM   [dbo].[ITEMINV]
				 WHERE  [ITEMINVID] = @ITEMINVIDTO         
		 
			--does "from" bin have enough onhand to transfer the quantity?
			IF ( @ONHANDFROM
			   ) >= @QUANTITY 
			   BEGIN
			   
						  SELECT  @ITEMMAXTO = ISNULL([ITEMMAX],0)
						  FROM    [dbo].[ITEMINV]
						  WHERE   [ITEMINVID] = @ITEMINVIDTO
						  SET @ITEMMAXTO = ISNULL(@ITEMMAXTO,0)
									
					 --does "to" bin have enough room to receive the quantity?
					 IF (@ITEMMAXTO >= (@QUANTITY + @ONHANDTO)) OR (@ITEMMAXTO = 0)  
						BEGIN
							  UPDATE  [dbo].[ITEMINV]
							  SET     [ONHAND] = [ONHAND] - @QUANTITY
							  WHERE   [ITEMINVID] = @ITEMINVIDFROM
							  UPDATE  [dbo].[ITEMINV]
							  SET     [ONHAND] = [ONHAND] + @QUANTITY
							  WHERE   [ITEMINVID] = @ITEMINVIDTO
						END
					 ELSE 
						BEGIN
							  SET @ERRORID = 836 -- this transfer would exceed the item max of the bin being transferred to
						END
			   END
			ELSE 
			   BEGIN
					 SET @ERRORID = 837 -- Transfer ammount cannot exceed the onhand from the transfering bin
			   END
	  END
GO
