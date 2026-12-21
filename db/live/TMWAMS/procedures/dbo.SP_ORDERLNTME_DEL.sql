----------------------------------
--- TRANSMAN FOR SQL
--- VERSION 5.10 SQL SCRIPT
---     TMT510_Build4.sql
---  CHANGED 03312003-1 BD
----------------------------------
CREATE PROCEDURE [dbo].[SP_ORDERLNTME_DEL]
(
@ORDERID int,
@SECTION int,
@LINEID int
)
AS
BEGIN
DELETE FROM [dbo].[ORDERLNTME]
WHERE [ORDERID] = @ORDERID and
[SECTION] = @SECTION and
[LINEID] = @LINEID
END
GO
