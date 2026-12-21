CREATE VIEW dbo.VIEW_UOM_VOLUME
AS
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 9.20.00 SQL SCRIPT
---    TMT920_Script1.sql
--- CHANGED 02/22/2008  MB
--  CHANGED 06/06/2001 MB
--------------------------------
SELECT     UOMID,
DESCRIP,
MODIFIED
FROM         dbo.UOM
WHERE     (CATEGORY = 'VOLUME')
GO
