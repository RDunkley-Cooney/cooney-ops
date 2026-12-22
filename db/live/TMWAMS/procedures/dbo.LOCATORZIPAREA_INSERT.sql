----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 08/02/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[LOCATORZIPAREA_INSERT]
@ZIP char(5),
@AREACODE char(3),
@STATE char(2) ,
@TIMEZONE char (3)
AS

INSERT INTO [dbo].[ZIPAREA] ([ZIP], [AREACODE], [STATE], [TIMEZONE])
VALUES (@ZIP, @AREACODE, @STATE, @TIMEZONE)
GO
