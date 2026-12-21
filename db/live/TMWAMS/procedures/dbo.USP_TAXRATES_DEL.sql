----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 8/25/2014 JMB (PTS # 80536)  Need to add USP_TAXRATES_DEL to the DB
----------------------------------
CREATE PROCEDURE [dbo].[USP_TAXRATES_DEL]
(
@TAXCODE [CHAR] (12)
)
AS
BEGIN
DELETE FROM [dbo].[TAXRATES]
WHERE  [TAXCODE] = @TAXCODE
END
GO
