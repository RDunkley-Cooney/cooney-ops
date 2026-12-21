----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.10 SQL SCRIPT
--- TMT1210_Script5.sql
---
---  CREATED 6/30/2011 MB (PCR: 7374)
----------------------------------
CREATE PROCEDURE [dbo].[USP_SGROUP_DEL]
(
@SGROUPID    [INTEGER] OUTPUT
)
AS
BEGIN
DELETE FROM  [dbo].[SGROUP]
WHERE [SGROUPID]  = @SGROUPID
END
GO
