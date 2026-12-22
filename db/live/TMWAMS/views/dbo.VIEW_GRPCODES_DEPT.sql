create view VIEW_GRPCODES_DEPT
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
FROM   [dbo].[GRPCODES]
WHERE     ([CODEKEY] = 'DEPT')  AND
[ACTIVECODE] = 'Y'
GO
