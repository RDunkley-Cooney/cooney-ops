/*
    Wash vendor list: fill in each vendor's details and run (CnySQL1 / DBA, admin
    or wash_upload). One block per vendor on the wash logs. Leave NULL for
    anything you don't have yet. Each block sets exactly what's written in it,
    so keep this file as your master copy and re-run it after edits.

    TruckRate / TrailerRate (optional): price per wash before fuel surcharge and
    tax. With a rate, each unit's share of an invoice follows the rates and
    vWashInvoiceCheck compares the invoice to them; without, the invoice is
    split evenly across its units.

    Two names for one vendor (e.g. California Sunshine / California Truck Wash):
      EXEC dbo.usp_WashVendor_Merge @FromVendorID = <old>, @ToVendorID = <keep>;
*/

USE [DBA];
GO

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Blue Beacon';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'California Sunshine';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'California Truck Wash';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Chads Mobile';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Craigs Mobile Wash';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Done-Right Cleaners - Prescott';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'HydraForce - Brantford';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Multi';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Northern Touch Truck Wash';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Prime Mobile Wash';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Primetime Truck Shine - Kingston';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Pro Pressure Wash - Kingston';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Professional Mobile Wash - Ottawa';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'R&S Supreme Mobile Wash - Toronto';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Rai Mobile Wash - Ottawa';

UPDATE dbo.WashVendor SET
    Address1 = NULL, Address2 = NULL, City = NULL, Province = NULL, PostalCode = NULL,
    ContactName = NULL, Phone = NULL, Email = NULL,
    TruckRate = NULL, TrailerRate = NULL, Active = 1,
    UpdatedDateTime = GETDATE(), UpdatedBy = SUSER_SNAME()
WHERE VendorName = 'Unknown';

GO

SELECT VendorID, VendorName, Address1, City, Province, PostalCode, ContactName, Phone, Email, TruckRate, TrailerRate, Active, Notes
FROM dbo.WashVendor ORDER BY VendorName;
