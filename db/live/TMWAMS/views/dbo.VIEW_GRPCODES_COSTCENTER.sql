CREATE VIEW [dbo].[VIEW_GRPCODES_COSTCENTER]
AS
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 9.20.00 SQL SCRIPT
---    TMT920_Script1.sql
--- CHANGED 02/22/2008  MB
----------------------------------
SELECT     [CODE],
[DESCRIP],
[MODIFIED]
FROM         [dbo].[GRPCODES]
WHERE     ([CODEKEY] = 'COSTCENTER')  AND
[ACTIVECODE] = 'Y'
GO
