CREATE PROCEDURE [dbo].[InsertTaskDetailRecord] 
       @taskNumber			varchar(3) = NULL, 
       @ServerName			varchar(20) = NULL,
       @ServerIPAddress		varchar(15) = NULL,
       @TaskStep			varchar(10) = NULL,
	   @Duration			varchar(12) = NULL,
	   @Description			varchar(100) = NULL
AS 
BEGIN 
     SET NOCOUNT ON 

     INSERT INTO TaskDetails
          (                    
            taskNumber,
			ServerName,
			ServerIPAddress,
			TaskStep,
			TaskTime,
			Duration,
			Description	         
          ) 
     VALUES 
          ( 
			@taskNumber,
			@ServerName,		
			@ServerIPAddress,
			@TaskStep,
			getdate(),
			@Duration,
			@Description	
          ) 

END
GO
