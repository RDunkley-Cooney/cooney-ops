----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 6/22/2015 MB DT: 653 Build system wide .net warranty processing in the database tied to Order Creation and Update
----------------------------------
CREATE PROCEDURE [dbo].[USP_ORDERS_WARRANTY_CLAIM_DEL]
	(
		@ERRORID [INTEGER] OUTPUT ,
		@ORDERID [INTEGER]
	)
AS 
	BEGIN

		DECLARE @CLAIMTYPE [VARCHAR](12)
		DECLARE @STATUS [VARCHAR](12)
		DECLARE @REFORDERID [INTEGER]
    DECLARE @LINEREFORDERID [INTEGER]
    DECLARE @LINESECTION [INTEGER]    
-- Only OPEN claims may be deleted


		DECLARE ORDERS_WARRANTY_CLAIM CURSOR FAST_FORWARD READ_ONLY
		FOR
			SELECT [CLAIMTYPE] ,
					[STATUS]
				FROM dbo.CLAIMORDER (NOLOCK)
				WHERE ORDERID = @ORDERID
					AND [STATUS] = 'OPEN'

		OPEN ORDERS_WARRANTY_CLAIM

		FETCH NEXT FROM ORDERS_WARRANTY_CLAIM INTO @CLAIMTYPE, @STATUS

		WHILE @@FETCH_STATUS = 0 
			BEGIN
				SELECT @REFORDERID = O.[REFORDERID]
					FROM dbo.ORDERS O ( NOLOCK )
					WHERE O.[ORDERID] = @ORDERID

         IF ISNULL(@CLAIMTYPE,'UNKNOWN') = 'REPAIR'
          BEGIN
          	SELECT DISTINCT 
          	@LINEREFORDERID = L.[REFORDERID], 
          	@LINESECTION = L.REFSECTION
            FROM dbo.ORDERLN L 
            WHERE L.ORDERID = @ORDERID
            
            UPDATE dbo.UPOTWARR 
            SET WARRSTATUS = 'POTENTIAL' 
            WHERE ONORDERID = @LINEREFORDERID 
            AND ONSECTION = @LINESECTION 
            AND WARRSTATUS <> 'POTENTIAL'
          	
          END
          ELSE IF ISNULL(@CLAIMTYPE,'UNKNOWN') <> 'REPAIR'
            BEGIN            	
            	EXECUTE [dbo].[USP_ORDERS_DEL] 
            		@ORDERID , 
            		NULL , -- varchar(40)
            		 NULL , -- smalldatetime
            		 NULL
            		 
            	EXECUTE [dbo].[USP_ORDERS_DEL] 
            		@REFORDERID , 
            		NULL , -- varchar(40)
            		 NULL , -- smalldatetime
            		 NULL            		 
            		 
            END
         

				FETCH NEXT FROM ORDERS_WARRANTY_CLAIM INTO @CLAIMTYPE, @STATUS

			END

		CLOSE ORDERS_WARRANTY_CLAIM
		DEALLOCATE ORDERS_WARRANTY_CLAIM



	END
GO
