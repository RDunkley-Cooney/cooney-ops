CREATE VIEW dbo.LocatorVendorTelTypes
--WITH SCHEMABINDING
AS
SELECT     VT.VendorID, VT.TelTypeCode, TT.OrderNo, VT.Telephone, VT.Comment, TT.TelTypeDesc
FROM         dbo.LocatorTelTypes TT INNER JOIN
dbo.LocatorVendorTel VT ON TT.TelTypeCode = VT.TelTypeCode
GO
