-----------------------------------------
--- TMT AMS from TMWSYSTEMS
--	CHANGED 6/16/2015  <NPAZ>
--	Delete from INTEGRATION_MESSAGE
-----------------------------------------


CREATE PROCEDURE [dbo].[USP_INTEGRATION_MESSAGE_DEL]
(
@INTEGRATION_ID INT = 0, 
@INTEGRATION_MESSAGEID INT = 0,
@PROCESSED INT = NULL
)
AS
BEGIN

  --verify the SP is not deleting rows indistinctly 
  IF @INTEGRATION_ID > 0 
  BEGIN

    DELETE FROM [dbo].[INTEGRATION_MESSAGE]
	WHERE	[INTEGRATIONID] =	@INTEGRATION_ID
	AND		INTMESSAGEID = 
	(  
			CASE @INTEGRATION_MESSAGEID 
			WHEN 0 THEN  
			INTMESSAGEID --this will not influence the where clause				
			ELSE           
            @INTEGRATION_MESSAGEID	
            END
	)
	AND		PROCESSED = 
	(		
			
			CASE ISNULL(@PROCESSED, -1) 
			WHEN -1  THEN  
			PROCESSED --this will not influence the where clause
		    ELSE
		    @PROCESSED
		    END  
	)    
	
  END                       
END
GO
