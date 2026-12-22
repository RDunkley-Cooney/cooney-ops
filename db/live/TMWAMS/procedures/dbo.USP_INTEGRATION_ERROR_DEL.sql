----------------------------------------------------
--- TMT AMS from TMWSYSTEMS
--- CREATED 4/2/2015  RA PTS: 88912 
----------------------------------------------------
CREATE PROCEDURE [dbo].[USP_INTEGRATION_ERROR_DEL]
    (
      @INTEGRATION_ERRORID INT
    )
AS 
    BEGIN

        DELETE  FROM [dbo].[INTEGRATION_ERROR]
        WHERE   [INTEGRATION_ERRORID] = @INTEGRATION_ERRORID
    END
GO
