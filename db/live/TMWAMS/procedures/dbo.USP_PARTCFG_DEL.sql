----------------------------------
---  TMT AMS from TMWSYSTEMS
--- CREATED 10/03/2013 BP PCR 8729
----------------------------------
CREATE PROCEDURE [dbo].[USP_PARTCFG_DEL] ( @PARTCFGID INT )
AS
BEGIN

DELETE  FROM [dbo].[PARTCFG]
WHERE   PARTCFGID = @PARTCFGID

END
GO
