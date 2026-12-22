----------------------------------
--- TMT AMS from TMWSYSTEMS
---  CHANGED 05/17/2015 RA PTS 90706 - Changed to make sure there was only one OPEN line for a EMPTIMEID
---  CHANGED 12/22/2008 MB
---  CHANGED 03/31/2003-1 BD
----------------------------------
CREATE PROCEDURE [dbo].[USP_ORDERLNTME_INS]
	(
		@ORDERID [INTEGER] ,
		@SECTION [INTEGER] ,
		@LINEID [INTEGER] ,
		@STARTTIME [DATETIME] ,
		@ENDTIME [DATETIME] = NULL ,
		@STATUS [VARCHAR](12) ,
		@EMPTIMEID [INTEGER] ,
		@MODIFIEDBY [VARCHAR](40) = NULL
    
	)
AS 
	BEGIN
		DECLARE @MODIFIED [DATETIME];
		SET @MODIFIED = CAST(GETDATE() AS SMALLDATETIME);
		SET @MODIFIEDBY = [dbo].[TMT_TRIM](ISNULL(@MODIFIEDBY, SUSER_SNAME()));

		IF (
				 SELECT COUNT(1)
					FROM ORDERLNTME
					WHERE EMPTIMEID = @EMPTIMEID
						AND ( ISNULL(ENDTIME, 0) <> 0 )
						AND STATUS = 'OPEN'
			 ) > 0 
			BEGIN
				UPDATE ORDERLNTME
					SET	STATUS = 'CLOSED' ,
							MODIFIEDBY = 'USP_ORDERLNTME_INS'
					WHERE EMPTIMEID = @EMPTIMEID
						AND ( ISNULL(ENDTIME, 0) <> 0 )
						AND STATUS = 'OPEN';
	
			END;


		IF EXISTS ( SELECT [LINEID]
									FROM [dbo].[ORDERLN]
									WHERE [ORDERID] = @ORDERID
										AND [SECTION] = @SECTION
										AND [LINEID] = @LINEID ) 
			BEGIN
				INSERT INTO [dbo].[ORDERLNTME] WITH ( ROWLOCK )
						( [ORDERID] ,
							[SECTION] ,
							[LINEID] ,
							[STARTTIME] ,
							[ENDTIME] ,
							[STATUS] ,
							[EMPTIMEID] ,
							[MODIFIED] ,
							[MODIFIEDBY]
                        
						)
					VALUES
						( @ORDERID ,
							@SECTION ,
							@LINEID ,
							@STARTTIME ,
							@ENDTIME ,
							@STATUS ,
							@EMPTIMEID ,
							@MODIFIED ,
							@MODIFIEDBY
                        
						);
			END;
	END;
GO
