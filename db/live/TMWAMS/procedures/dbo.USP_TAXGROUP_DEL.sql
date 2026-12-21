----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 8/27/2013 SJ (PCR: 9189)  Need to add USP_TAXGROUP_DEL to the DB
----------------------------------
CREATE PROCEDURE [dbo].[USP_TAXGROUP_DEL]
(
@TAXGROUPID [INTEGER]
)
AS
BEGIN
DELETE FROM TAXGROUP
WHERE  TAXGROUPID = @TAXGROUPID
END
GO
