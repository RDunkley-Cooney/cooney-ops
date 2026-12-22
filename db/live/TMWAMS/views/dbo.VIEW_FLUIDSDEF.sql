CREATE VIEW [dbo].[VIEW_FLUIDSDEF]
AS
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 9.20.00 SQL SCRIPT
---    TMT920_Script1.sql
--- CHANGED 02/22/2008  MB
----------------------------------
SELECT [FLUIDTYPE],
[DESCRIP],
[MODIFIED]
FROM [dbo].[FLUIDSDEF]
GO
