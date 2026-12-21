----------------------------------
--- TRANSMAN FOR WINDOWS
--- NATC Service Locator Subset
--- VERSION 7.00 SQL SCRIPT
---   TMT700_Build2.sql
---  CHANGED 06/08/2004  MB
----------------------------------
CREATE PROCEDURE [dbo].[LocatorVendor_get_NextID]
@VendorID INT OUTPUT
AS
SELECT @VENDORID = ISNULL(MAX(VENDORID) + 1, 200000)
FROM [dbo].[LOCATORVENDOR]
GO
