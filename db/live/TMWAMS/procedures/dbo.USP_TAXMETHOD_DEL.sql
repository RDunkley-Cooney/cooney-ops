----------------------------------
--- TMT AMS from TMWSYSTEMS
---  CREATED 8/25/2014 JMB (PTS # 80536)  Need to add USP_TAXMETHODS_DEL to the DB
----------------------------------
CREATE PROCEDURE [dbo].[USP_TAXMETHOD_DEL]
(
@TAXMETHODID [INT]
)
AS
BEGIN
DELETE  FROM [dbo].[TAXMETHOD]
WHERE   [TAXMETHODID] = @TAXMETHODID
END
GO
