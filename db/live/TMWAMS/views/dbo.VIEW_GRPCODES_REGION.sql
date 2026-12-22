CREATE VIEW [dbo].[VIEW_GRPCODES_REGION]
AS
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 9.20.00 SQL SCRIPT
---    TMT920_Script1.sql
--- CHANGED 02/22/2008  MB
--- CREATED 02/03/2006  MB
----------------------------------
SELECT     [CODE],
[DESCRIP],
[MODIFIED]
FROM [dbo].[GRPCODES]
WHERE     ([CODEKEY] = 'REGION') AND
([ACTIVECODE] = 'Y')
GO
