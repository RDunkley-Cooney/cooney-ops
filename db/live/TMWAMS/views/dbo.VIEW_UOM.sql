CREATE view [dbo].[VIEW_UOM]
AS
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
---
---  CREATED 4/13/2012 MB (PCR: <PCR>)
----------------------------------
SELECT     UOMID
FROM         dbo.UOM
WHERE     (CATEGORY = 'VOLUME')
GO
