----------------------------------
---  TMT AMS from TMWSYSTEMS
--- CHANGED 10/14/2013 BP PCR 9272
----------------------------------
CREATE PROCEDURE [dbo].[USP_PARTUNITXREF_DEL]
(
@XREFID INT)
AS
BEGIN

DELETE FROM [dbo].[PARTUNITXREF]
WHERE XREFID=@XREFID

END
GO
