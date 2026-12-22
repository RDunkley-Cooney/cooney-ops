CREATE  VIEW [dbo].[VIEW_METERTYPE]
AS
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 9.20.00 SQL SCRIPT
---    TMT920_Script1.sql
--- CHANGED 02/22/2008  MB
----------------------------------
SELECT [METERTYPE],
[PHYSICAL],
[METERUOM],
[MODIFIED]
FROM [dbo].[METERDEF]
GO
