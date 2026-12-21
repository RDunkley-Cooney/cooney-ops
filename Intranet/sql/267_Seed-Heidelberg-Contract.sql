-- Seeds the Heidelberg Materials NE/MW Canadian bulk agreement (Schedule A, rates effective 2026-04-01 to 2028-03-31): the 22 lanes with their primary and backup plant rates,
-- the Canadian fuel surcharge program and its schedule, the accessorial policy and the business rules. Everything comes from the contract PDF, with the section it came from in each SourceRef.
-- Needs sql/266. Safe to run more than once: each part is skipped when it is already there. If a customer whose name starts with Heidelberg already exists it is used, otherwise it is created.
-- After running it: open the customer (Customer Rates > Customers), set its TMW code (the Bill To ID in TMW) so the Contract Audit can find its orders, and upload the PDF under Documents.
USE [DBA];
SET NOCOUNT ON;
DECLARE @c int, @s int, @p int, @who nvarchar(100);
SET @who = N'Contract import';
SELECT TOP (1) @c = CustomerID FROM dbo.RateCustomer WHERE Name LIKE N'Heidelberg%' ORDER BY CustomerID;
IF @c IS NULL
BEGIN
    INSERT INTO dbo.RateCustomer (Name, RateType, EffectiveDate, ExpiryDate, IsActive, Notes, CreatedBy, LastUpdatedBy)
    VALUES (N'Heidelberg Materials', 'A', '2026-04-01', '2028-03-31', 1, N'Schedule A - Transportation Rate Agreement, Heidelberg Materials NE/MW (Canada bulk). 22 lanes, 192,121 tons awarded.', @who, @who);
    SET @c = CAST(SCOPE_IDENTITY() AS int);
END
ELSE UPDATE dbo.RateCustomer SET EffectiveDate = ISNULL(EffectiveDate, '2026-04-01'), ExpiryDate = ISNULL(ExpiryDate, '2028-03-31') WHERE CustomerID = @c;
PRINT 'Customer ID ' + CAST(@c AS varchar(10));

-- ---- lanes: one table; each lane carries the plant it loads from, the tons awarded, and the backup plant with its rate (used when the load comes from the backup plant)
IF NOT EXISTS (SELECT 1 FROM dbo.RateSchedule WHERE CustomerID = @c AND Title LIKE N'Canadian bulk lanes%')
BEGIN
    INSERT INTO dbo.RateSchedule (CustomerID, Kind, Title, RateUnit, SortOrder) VALUES (@c, 'LANE', N'Canadian bulk lanes', N'$/ton', 1);
    SET @s = CAST(SCOPE_IDENTITY() AS int);
    DECLARE @i int;
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'Dundas, ON', N'Item 3499 · Coreslab Structures Ont Inc · 205 Coreslab Dr', 1, '2026-04-01', '2028-03-31', N'CORESLAB STRUCTURES ONT INC', '3499', 23378, 'PRIMARY', N'Picton, ON', 29.9500); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 12.7200);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'Markham, ON', N'Item 3500 · Innocon (Markham Plant) · 2695 14Th Ave', 2, '2026-04-01', '2028-03-31', N'INNOCON (MARKHAM PLANT)', '3500', 20317, 'PRIMARY', N'Picton, ON', 24.5100); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 11.9500);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'North York, ON', N'Item 3501 · Viola Ready Mix · 87 Fenmar Dr', 3, '2026-04-01', '2028-03-31', N'VIOLA READY MIX', '3501', 20713, 'PRIMARY', N'Picton, ON', 25.8400); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 11.0900);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'Brantford, ON', N'Item 3505 · Hanson Rmc - Brantford · 13 Sharp Rd', 4, '2026-04-01', '2028-03-31', N'HANSON RMC - BRANTFORD', '3505', 15452, 'PRIMARY', N'Picton, ON', 32.4500); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 14.5500);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'Brampton, ON', N'Item 3507 · Innocon (Brampton Plant) · 55 Advance Blvd', 5, '2026-04-01', '2028-03-31', N'INNOCON (BRAMPTON PLANT)', '3507', 15170, 'PRIMARY', N'Picton, ON', 25.5300); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 12.3000);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'Milton, ON', N'Item 3509 · Innocon (Milton Plant) · 575 Harrop Dr', 6, '2026-04-01', '2028-03-31', N'INNOCON (MILTON PLANT)', '3509', 13122, 'PRIMARY', N'Picton, ON', 27.0800); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 12.7000);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'Ajax, ON', N'Item 3512 · Innocon Inc (Pickering Plant) · 57 Notion Rd', 7, '2026-04-01', '2028-03-31', N'INNOCON INC (PICKERING PLANT)', '3512', 10548, 'PRIMARY', N'Picton, ON', 23.0000); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 11.9500);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'North York, ON', N'Item 3514 · Innocon Inc (Wilson Ave Plant) · 949 Wilson Ave', 8, '2026-04-01', '2028-03-31', N'INNOCON INC (WILSON AVE PLANT)', '3514', 10810, 'PRIMARY', N'Picton, ON', 25.4400); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 11.8000);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Picton, ON', N'Scarborough, ON', N'Item 3515 · Metrocon Ready Mix · 65 Passmore Ave', 9, '2026-04-01', '2028-03-31', N'METROCON READY MIX', '3515', 8210, 'PRIMARY', N'Toronto, ON', 11.9000); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 24.3900);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Picton, ON', N'Ashton, ON', N'Item 3520 · Hanson Rmc - Ashton · 1535 Ashton Station Rd', 10, '2026-04-01', '2028-03-31', N'HANSON RMC - ASHTON', '3520', 9591, 'PRIMARY', N'Toronto, ON', 35.2000); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 23.8200);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'Brampton, ON', N'Item 3522 · Forest Ready Mix Ltd · 8 Cadetta Rd', 11, '2026-04-01', '2028-03-31', N'FOREST READY MIX LTD', '3522', 9098, 'PRIMARY', N'Picton, ON', 25.6600); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 12.3000);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'North York, ON', N'Item 3525 · Metrocon Ready Mix · 89 Fenmar Dr', 12, '2026-04-01', '2028-03-31', N'METROCON READY MIX', '3525', 7106, 'PRIMARY', N'Picton, ON', 25.8400); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 11.9500);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'Richmond Hill, ON', N'Item 3528 · Innocon (Newkirk) · 50 Newkirk Rd', 13, '2026-04-01', '2028-03-31', N'INNOCON (NEWKIRK)', '3528', 5507, 'PRIMARY', N'Picton, ON', 25.5900); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 12.3000);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'Sudbury, ON', N'Item 3530 · Rainbow Concrete Industries Limite · 2477 Maley Dr', 14, '2026-04-01', '2028-03-31', N'RAINBOW CONCRETE INDUSTRIES LIMITE', '3530', 4854, 'PRIMARY', N'Picton, ON', 56.5000); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 42.0000);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Picton, ON', N'North York, ON', N'Item 3532 · Innocon (North York Plt 1 Murray Rd · 20 Murray Rd', 15, '2026-04-01', '2028-03-31', N'INNOCON (NORTH YORK PLT 1 MURRAY RD', '3532', 3577, 'PRIMARY', N'Toronto, ON', 11.8000); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 26.3500);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Picton, ON', N'Oshawa, ON', N'Item 3533 · Innocon (Oshawa Plant) · 1123 Farewell St', 16, '2026-04-01', '2028-03-31', N'INNOCON (OSHAWA PLANT)', '3533', 3231, 'PRIMARY', N'Toronto, ON', 13.5000); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 19.7500);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Picton, ON', N'Bolton, ON', N'Item 3535 · Advanced Precast Inc · 6 Nixon Rd', 17, '2026-04-01', '2028-03-31', N'ADVANCED PRECAST INC', '3535', 2415, 'PRIMARY', N'Toronto, ON', 13.0500); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 29.9000);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'Concord, ON', N'Item 3536 · Transcrete Haulage · 69 Freshway Dr', 18, '2026-04-01', '2028-03-31', N'TRANSCRETE HAULAGE', '3536', 2881, 'PRIMARY', N'Picton, ON', 26.2600); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 11.9500);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'Brantford, ON', N'Item 3537 · Hanson Rmc - Ancaster · 27 Empey St', 19, '2026-04-01', '2028-03-31', N'HANSON RMC - ANCASTER', '3537', 2425, 'PRIMARY', N'Picton, ON', 32.4500); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 14.5500);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Picton, ON', N'Blainville, QC', N'Item 3543 · Stablex Canada Inc · 760 Boul Industriel', 20, '2026-04-01', '2028-03-31', N'STABLEX CANADA INC', '3543', 1795, 'PRIMARY', N'Toronto, ON', 44.5000); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 38.4000);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Picton, ON', N'North York, ON', N'Item 3784 · Innocon (N. York Plt 2 Murray Rd) · 20 Murray Rd', 21, '2026-04-01', '2028-03-31', N'INNOCON (N. YORK PLT 2 MURRAY RD)', '3784', 1074, 'PRIMARY', N'Toronto, ON', 11.8000); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 26.3500);
    INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, Notes, SortOrder, EffectiveDate, ExpiryDate, ConsigneeName, ExtRef, AllocTons, LaneRole, BackupOrigin, BackupRate) VALUES (@s, N'Toronto, ON', N'North Bay, ON', N'Item 3786 · Rainbow Concrete - North Bay', 22, '2026-04-01', '2028-03-31', N'RAINBOW CONCRETE - NORTH BAY', '3786', 847, 'PRIMARY', N'Backup plant (not named in the contract)', 54.3000); SET @i = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (@i, '2026-04-01', '2026-04-01', 37.9500);
END
GO
USE [DBA];
SET NOCOUNT ON;
DECLARE @c int, @p int, @who nvarchar(100);
SET @who = N'Contract import';
SELECT TOP (1) @c = CustomerID FROM dbo.RateCustomer WHERE Name LIKE N'Heidelberg%' ORDER BY CustomerID;
IF @c IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.RateFuelProgram WHERE CustomerID = @c)
BEGIN
    INSERT INTO dbo.RateFuelProgram (CustomerID, Title, BasePrice, FuelPortion, PriceSource, Timing, AppliesTo, Tolerance, EffectiveDate, ExpiryDate, Body, SourceRef, LastUpdatedBy)
    VALUES (@c, N'Canadian fuel surcharge', 0.8000, 20.700, 'FCA', 'LASTTHU', N'Line haul (rate x tons). Not on holiday / Sunday or returned-product premiums.', 0.150, '2026-04-01', '2028-03-31', N'The base rate is built on a diesel price of $0.80 per litre (GST excluded). As the price changes a fuel surcharge is added to the transportation charge using the modified Canadian Domestic Fuel Surcharge Formula: (FCA price - $0.80) / $0.80 x 20.7 = surcharge %. FCA is the price per litre without GST published by the Freight Carriers Association of Canada; 20.7 is the percent of total costs that fuel represents (rounded up or down). The surcharge takes effect on the first day of each month for the whole month and is based on the FCA price issued on the last Thursday of the previous month. It is charged on all movements, whether the price is above or below $0.80 (below $0.80 it is a credit). Premiums (holiday / Sunday, returned product) are on the rate per ton and do not carry a fuel surcharge.',
            N'Schedule A, Canadian Fuel Surcharge Program (p.2) and Fuel Schedule (p.3)', @who);
    SET @p = CAST(SCOPE_IDENTITY() AS int);
    INSERT INTO dbo.RateFuelStep (ProgramID, Price, Pct, Notes) VALUES
    (@p, 0.3500, -11.600, NULL),
    (@p, 0.3600, -11.400, NULL),
    (@p, 0.3700, -11.100, NULL),
    (@p, 0.3800, -10.900, NULL),
    (@p, 0.3900, -10.600, NULL),
    (@p, 0.4000, -10.400, NULL),
    (@p, 0.4100, -10.100, NULL),
    (@p, 0.4200, -9.800, NULL),
    (@p, 0.4300, -9.600, NULL),
    (@p, 0.4400, -9.300, NULL),
    (@p, 0.4500, -9.100, NULL),
    (@p, 0.4600, -8.800, NULL),
    (@p, 0.4700, -8.500, NULL),
    (@p, 0.4800, -8.300, NULL),
    (@p, 0.4900, -8.000, NULL),
    (@p, 0.5000, -7.800, NULL),
    (@p, 0.5100, -7.500, NULL),
    (@p, 0.5200, -7.200, NULL),
    (@p, 0.5300, -7.000, NULL),
    (@p, 0.5400, -6.700, NULL),
    (@p, 0.5500, -6.500, NULL),
    (@p, 0.5600, -6.200, NULL),
    (@p, 0.5700, -6.000, NULL),
    (@p, 0.5800, -5.700, NULL),
    (@p, 0.5900, -5.400, NULL),
    (@p, 0.6000, -5.200, NULL),
    (@p, 0.6100, -4.900, N'Printed without a minus sign in the contract; the formula gives a surcharge below zero, so it is stored as a credit.'),
    (@p, 0.6200, -4.700, N'Printed without a minus sign in the contract; the formula gives a surcharge below zero, so it is stored as a credit.'),
    (@p, 0.6300, -4.400, N'Printed without a minus sign in the contract; the formula gives a surcharge below zero, so it is stored as a credit.'),
    (@p, 0.6400, -4.100, N'Printed without a minus sign in the contract; the formula gives a surcharge below zero, so it is stored as a credit.'),
    (@p, 0.6500, -3.900, NULL),
    (@p, 0.6600, -3.600, NULL),
    (@p, 0.6700, -3.400, NULL),
    (@p, 0.6800, -3.100, NULL),
    (@p, 0.6900, -2.800, NULL),
    (@p, 0.7000, -2.600, NULL),
    (@p, 0.7100, -2.300, NULL),
    (@p, 0.7200, -2.100, NULL),
    (@p, 0.7300, -1.800, NULL),
    (@p, 0.7400, -1.600, NULL),
    (@p, 0.7500, -1.300, NULL),
    (@p, 0.7600, -1.000, NULL),
    (@p, 0.7700, -0.800, NULL),
    (@p, 0.7800, -0.500, NULL),
    (@p, 0.7900, -0.300, NULL),
    (@p, 0.8000, 0.000, NULL),
    (@p, 0.8100, 0.300, NULL),
    (@p, 0.8200, 0.500, NULL),
    (@p, 0.8300, 0.800, NULL),
    (@p, 0.8400, 1.000, NULL),
    (@p, 0.8500, 1.300, NULL),
    (@p, 0.8600, 1.600, NULL),
    (@p, 0.8700, 1.800, NULL),
    (@p, 0.8800, 2.100, NULL),
    (@p, 0.8900, 2.300, NULL),
    (@p, 0.9000, 2.600, NULL),
    (@p, 0.9100, 2.800, NULL),
    (@p, 0.9200, 3.100, NULL),
    (@p, 0.9300, 3.400, NULL),
    (@p, 0.9400, 3.600, NULL),
    (@p, 0.9500, 3.900, NULL),
    (@p, 0.9600, 4.100, NULL),
    (@p, 0.9700, 4.400, NULL),
    (@p, 0.9800, 4.700, NULL),
    (@p, 0.9900, 4.900, NULL),
    (@p, 1.0000, 5.200, NULL),
    (@p, 1.0100, 5.400, NULL),
    (@p, 1.0200, 5.700, NULL),
    (@p, 1.0300, 6.000, NULL),
    (@p, 1.0400, 6.200, NULL),
    (@p, 1.0500, 6.500, NULL),
    (@p, 1.0600, 6.700, NULL),
    (@p, 1.0700, 7.000, NULL),
    (@p, 1.0800, 7.200, NULL),
    (@p, 1.0900, 7.500, NULL),
    (@p, 1.1000, 7.800, NULL),
    (@p, 1.1100, 8.000, NULL),
    (@p, 1.1200, 8.300, NULL),
    (@p, 1.1300, 8.500, NULL),
    (@p, 1.1400, 8.800, NULL),
    (@p, 1.1500, 9.100, NULL),
    (@p, 1.1600, 9.300, NULL),
    (@p, 1.1700, 9.600, NULL),
    (@p, 1.1800, 9.800, NULL),
    (@p, 1.1900, 10.100, NULL),
    (@p, 1.2000, 10.400, NULL),
    (@p, 1.2100, 10.600, NULL),
    (@p, 1.2200, 10.900, NULL),
    (@p, 1.2300, 11.100, NULL),
    (@p, 1.2400, 11.400, NULL),
    (@p, 1.2500, 11.600, NULL),
    (@p, 1.2600, 11.900, NULL),
    (@p, 1.2700, 12.200, NULL),
    (@p, 1.2800, 12.400, NULL),
    (@p, 1.2900, 12.700, NULL),
    (@p, 1.3000, 12.900, NULL),
    (@p, 1.3100, 13.200, NULL),
    (@p, 1.3200, 13.500, NULL),
    (@p, 1.3300, 13.700, NULL),
    (@p, 1.3400, 14.000, NULL),
    (@p, 1.3500, 14.200, NULL),
    (@p, 1.3600, 14.500, NULL),
    (@p, 1.3700, 14.700, NULL),
    (@p, 1.3800, 15.000, NULL),
    (@p, 1.3900, 15.300, NULL),
    (@p, 1.4000, 15.500, NULL),
    (@p, 1.4100, 15.800, NULL),
    (@p, 1.4200, 16.000, NULL),
    (@p, 1.4300, 16.300, NULL),
    (@p, 1.4400, 16.600, NULL),
    (@p, 1.4500, 16.800, NULL),
    (@p, 1.4600, 17.100, NULL),
    (@p, 1.4700, 17.300, NULL),
    (@p, 1.4800, 17.600, NULL),
    (@p, 1.4900, 17.900, NULL),
    (@p, 1.5000, 18.100, NULL),
    (@p, 1.5100, 18.400, NULL),
    (@p, 1.5200, 18.600, NULL),
    (@p, 1.5300, 18.900, NULL),
    (@p, 1.5400, 19.100, NULL),
    (@p, 1.5500, 19.400, NULL),
    (@p, 1.5600, 19.700, NULL),
    (@p, 1.5700, 19.900, NULL),
    (@p, 1.5800, 20.200, NULL),
    (@p, 1.5900, 20.400, NULL),
    (@p, 1.6000, 20.700, NULL),
    (@p, 1.6100, 21.000, NULL),
    (@p, 1.6200, 21.200, NULL),
    (@p, 1.6300, 21.500, NULL),
    (@p, 1.6400, 21.700, NULL),
    (@p, 1.6500, 22.000, NULL),
    (@p, 1.6600, 22.300, NULL),
    (@p, 1.6700, 22.500, NULL),
    (@p, 1.6800, 22.800, NULL),
    (@p, 1.6900, 23.000, NULL),
    (@p, 1.7000, 23.300, NULL),
    (@p, 1.7100, 23.500, NULL),
    (@p, 1.7200, 23.800, NULL),
    (@p, 1.7300, 24.100, NULL),
    (@p, 1.7400, 24.300, NULL),
    (@p, 1.7500, 24.600, NULL),
    (@p, 1.7600, 24.800, NULL),
    (@p, 1.7700, 25.100, NULL),
    (@p, 1.7800, 25.400, NULL),
    (@p, 1.7900, 25.600, NULL),
    (@p, 1.8000, 25.900, NULL),
    (@p, 1.8100, 26.100, NULL),
    (@p, 1.8200, 26.400, NULL),
    (@p, 1.8300, 26.700, NULL),
    (@p, 1.8400, 26.900, NULL),
    (@p, 1.8500, 27.200, NULL),
    (@p, 1.8600, 27.400, NULL),
    (@p, 1.8700, 27.700, NULL),
    (@p, 1.8800, 27.900, NULL),
    (@p, 1.8900, 28.200, NULL),
    (@p, 1.9000, 28.500, NULL),
    (@p, 1.9100, 28.700, NULL),
    (@p, 1.9200, 29.000, NULL),
    (@p, 1.9300, 29.200, NULL),
    (@p, 1.9400, 29.500, NULL),
    (@p, 1.9500, 29.800, NULL),
    (@p, 1.9600, 30.000, NULL),
    (@p, 1.9700, 30.300, NULL),
    (@p, 1.9800, 30.500, NULL),
    (@p, 1.9900, 30.800, NULL),
    (@p, 2.0000, 31.100, NULL),
    (@p, 2.0100, 31.300, NULL),
    (@p, 2.0200, 31.600, NULL),
    (@p, 2.0300, 31.800, NULL),
    (@p, 2.0400, 32.100, NULL),
    (@p, 2.0500, 32.300, NULL),
    (@p, 2.0600, 32.600, NULL),
    (@p, 2.0700, 32.900, NULL),
    (@p, 2.0800, 33.100, NULL),
    (@p, 2.0900, 33.400, NULL),
    (@p, 2.1000, 33.600, NULL),
    (@p, 2.1100, 33.900, NULL),
    (@p, 2.1200, 34.200, NULL),
    (@p, 2.1300, 34.400, NULL),
    (@p, 2.1400, 34.700, NULL),
    (@p, 2.1500, 34.900, NULL),
    (@p, 2.1600, 35.200, NULL),
    (@p, 2.1700, 35.400, NULL),
    (@p, 2.1800, 35.700, NULL),
    (@p, 2.1900, 36.000, NULL),
    (@p, 2.2000, 36.200, NULL),
    (@p, 2.2100, 36.500, NULL),
    (@p, 2.2200, 36.700, NULL),
    (@p, 2.2300, 37.000, NULL),
    (@p, 2.2400, 37.300, NULL),
    (@p, 2.2500, 37.500, NULL),
    (@p, 2.2600, 37.800, NULL),
    (@p, 2.2700, 38.000, NULL),
    (@p, 2.2800, 38.300, NULL),
    (@p, 2.2900, 38.600, NULL),
    (@p, 2.3000, 38.800, NULL),
    (@p, 2.3100, 39.100, NULL),
    (@p, 2.3200, 39.300, NULL);
END
GO
USE [DBA];
SET NOCOUNT ON;
DECLARE @c int, @who nvarchar(100);
SET @who = N'Contract import';
SELECT TOP (1) @c = CustomerID FROM dbo.RateCustomer WHERE Name LIKE N'Heidelberg%' ORDER BY CustomerID;
IF @c IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.RateRuleItem WHERE CustomerID = @c)
BEGIN
    INSERT INTO dbo.RateRuleItem (CustomerID, Kind, RuleCode, Title, Charge, ChargeUnit, FreeMinutes, IncrementMinutes, IncrementCharge, MaxHours, Body, MatchWords, AuditMode, SourceRef, SortOrder, LastUpdatedBy) VALUES
    (@c, 'ACCESSORIAL', 'LOAD_DET', N'Loading detention', 90, 'HOUR', 90, 15, 22.5, 8, N'Per hour; the first 1.5 hours are free; paid in quarter-hour increments ($22.50 per quarter hour). Back-up documentation (BOL and trip sheet) must be provided. Maximum 8 hours. Loading detention for all locations is negotiated and paid by the plant or terminal; invoices still go through Sales Admin for processing. Must show arrival time, departure time and the loader''s signature on the BOL.', N'LOADING DETENTION,LOAD DETENTION,LOAD WAIT,LOADING WAIT', 'AUTO', N'Schedule A, Canadian Accessorial Policy (p.4) and Canadian Business Rules (p.7)', 1, @who),
    (@c, 'ACCESSORIAL', 'UNLOAD_DET', N'Unloading detention', 90, 'HOUR', 120, 15, 22.5, 8, N'Per hour; the first 2 hours are free (Customer Service must be told when the time is approaching 2 hours). Time starts at the appointment time unless arrival is later or plant staff allow an early unload. Paid in quarter-hour increments ($22.50 per quarter hour). Back-up documentation (BOL and trip sheet) required. Maximum 8 hours. Must be reported to Heidelberg Customer Service within 24 hours of the occurrence. The customer must sign the BOL next to the appointment, arrival and departure times.', N'UNLOADING DETENTION,UNLOAD DETENTION,UNLOAD WAIT,DETENTION,WAIT TIME,WAITING', 'AUTO', N'Schedule A, Canadian Accessorial Policy (p.4) and Canadian Business Rules (p.7)', 2, @who),
    (@c, 'ACCESSORIAL', 'TONU', N'Truck ordered, not used', 200, 'EACH', NULL, NULL, NULL, NULL, N'$200 per occurrence. A load is ordered, loaded and then cancelled on the scheduled delivery date, with no option for another delivery.', N'TONU,TRUCK ORDERED,ORDERED NOT USED', 'AUTO', N'Schedule A, Canadian Accessorial Policy (p.4) and Canadian Business Rules (p.7)', 3, @who),
    (@c, 'ACCESSORIAL', 'SPLIT', N'Split load / stop off', 50, 'EACH', NULL, NULL, NULL, NULL, N'$50 per occurrence.', N'SPLIT,STOP OFF,STOPOFF,STOP-OFF', 'AUTO', N'Schedule A, Canadian Accessorial Policy (p.4)', 4, @who),
    (@c, 'ACCESSORIAL', 'HOLSUN', N'Holiday and Sunday delivery', 25, 'PCT_RATE', NULL, NULL, NULL, NULL, N'25% premium on the rate per ton. Does not apply to the fuel surcharge. Ontario holidays: New Year''s Day, Family Day, Good Friday, Victoria Day, Canada Day, Civic Holiday, Labour Day, Thanksgiving, Christmas Day, Boxing Day. Quebec holidays: New Year''s Day, Easter Monday, Victoria Day, St-Jean-Baptiste Day, Canada Day, Labour Day, Thanksgiving, Christmas Day, Boxing Day. (The contract''s Quebec list has a stray "Day" after New Year''s Day, read here as a typing slip.)', N'HOLIDAY,SUNDAY', 'AUTO', N'Schedule A, Canadian Accessorial Policy (p.4)', 5, @who),
    (@c, 'ACCESSORIAL', 'RETURN', N'Return product', 50, 'PCT_RATE', NULL, NULL, NULL, NULL, N'50% premium on the rate per ton, on the actual tonnage of product returned to the plant after an attempted delivery. Does not apply to the fuel surcharge.', N'RETURN', 'AUTO', N'Schedule A, Canadian Accessorial Policy (p.4)', 6, @who),
    (@c, 'ACCESSORIAL', 'OOR', N'Out of route miles', 2.5, 'MILE', NULL, NULL, NULL, NULL, N'$2.50 per mile. If the out of route miles come from a diversion or re-consignment, payment is considered case by case.', N'OUT OF ROUTE,OUT-OF-ROUTE,OOR,EXTRA MILES', 'AUTO', N'Schedule A, Canadian Accessorial Policy (p.5)', 7, @who),
    (@c, 'ACCESSORIAL', 'DEADHEAD', N'Deadhead', 90, 'HOUR', NULL, NULL, NULL, NULL, N'$90 per hour. When the driver has to drop the tank at the customer and return another day to unload, Heidelberg pays the time to drive from the customer to home / yard and back to the customer. Reviewed case by case.', N'DEADHEAD,DEAD HEAD', 'AUTO', N'Schedule A, Canadian Accessorial Policy (p.5)', 8, @who),
    (@c, 'ACCESSORIAL', 'RECONSIGN', N'Re-consignment', 50, 'EACH', NULL, NULL, NULL, NULL, N'$50. The load arrives at its destination and is refused or redirected in route, and the driver delivers it to another customer or location the same day. The carrier is paid the per ton rate to the further destination; out of route miles are handled under Out of route miles.', N'RECONSIGN,RE-CONSIGN,REDIRECT', 'AUTO', N'Schedule A, Canadian Accessorial Policy (p.5)', 9, @who),
    (@c, 'BUSINESS', 'FREIGHT_INV', N'Freight invoices', NULL, NULL, NULL, NULL, NULL, NULL, N'Not required for outbound cement deliveries or stock transfer orders (STOs): Heidelberg Materials assesses payment of freight, including fuel surcharges, itself. So the freight and fuel surcharge Cooney bills should equal what the contract gives; the Contract Audit checks this.', NULL, 'MANUAL', N'Canadian Business Rules (p.6)', 10, @who),
    (@c, 'BUSINESS', 'ACC_INVOICE', N'Accessorial and balance-due invoices', NULL, NULL, NULL, NULL, NULL, NULL, N'Must be received within 90 calendar days of the shipment date or payment will not be made. Invoices for the last 90 days of the year must be received by December 15 of that year. Send them to the Sales Admin; invoice customer deliveries and STOs separately. Mandatory for payment: the original BOL signed by loader, driver and customer, documentation kept on file as regulations require, and a freight invoice showing ship date, BOL number, explanation of charges, unit rate and total charge (otherwise payment is rejected). The Orders data has no invoice date, so the audit cannot check this; the Contract Audit shows the December 15 cut-off.', NULL, 'MANUAL', N'Canadian Business Rules (p.6)', 11, @who),
    (@c, 'BUSINESS', 'DISPUTES', N'Payment disputes', NULL, NULL, NULL, NULL, NULL, NULL, N'Contact Sales Admin within 90 days of the shipment date with the BOL date and number. For several shipments paid wrong, say when it started (date and BOL number). For a rate discrepancy give the rate per ton paid against the rate claimed; for a quantity dispute give tons paid and a copy of the BOL showing tons shipped; for a fuel surcharge discrepancy give the surcharge paid against the surcharge claimed. For a calculation error include the page of the report showing the load.', NULL, 'MANUAL', N'Canadian Business Rules (p.6)', 12, @who),
    (@c, 'BUSINESS', 'UNPAID', N'Unpaid deliveries', NULL, NULL, NULL, NULL, NULL, NULL, N'Heidelberg must be notified within 90 days of shipment or payment is refused. The same documentation as for accessorial invoices is mandatory.', NULL, 'MANUAL', N'Canadian Business Rules (p.7)', 13, @who),
    (@c, 'BUSINESS', 'RATE_NEG', N'Freight rate negotiations', NULL, NULL, NULL, NULL, NULL, NULL, N'All rate negotiations must be with the Heidelberg Materials Logistics Department or the rates are not honoured. Rates and effective dates in the contract govern. Lanes negotiated after the start of a contract cycle are subject to further review and may not be included in the next increase.', NULL, 'MANUAL', N'Canadian Business Rules (p.7)', 14, @who),
    (@c, 'BUSINESS', 'DELAYED', N'Delayed loads', NULL, NULL, NULL, NULL, NULL, NULL, N'Carrier must tell Heidelberg Customer Service (phone or e-mail) of any potential delivery delay before the scheduled delivery time. Failure to report may cause charges to be resolved between Heidelberg and the carrier.', NULL, 'MANUAL', N'Canadian Business Rules (p.7)', 15, @who),
    (@c, 'BUSINESS', 'STO', N'Stock transfer orders', NULL, NULL, NULL, NULL, NULL, NULL, N'A carrier hauling STOs that cannot meet its obligations must contact Heidelberg Supply Planning to confirm the change to its commitment.', NULL, 'MANUAL', N'Canadian Business Rules (p.7)', 16, @who),
    (@c, 'BUSINESS', 'DET_DOCS', N'Detention paperwork', NULL, NULL, NULL, NULL, NULL, NULL, N'Say whether detention is for loading or unloading. Loading detention: arrival time at the plant, departure time and the loader''s signature on the BOL; charges are calculated after 1.5 hours; negotiated and paid by the plant or terminal. Unloading detention: customer signature on the BOL next to appointment, arrival and departure times; calculated from the appointment time unless arrival is later or plant staff allow an early unload; tell Customer Service within 24 hours and contact them when approaching 2 hours. Contact Sales Admin with any question before invoicing.', NULL, 'MANUAL', N'Canadian Business Rules (p.7-8)', 17, @who),
    (@c, 'BUSINESS', 'REDELIVERY', N'Redeliveries, returns and re-consignments', NULL, NULL, NULL, NULL, NULL, NULL, N'Notify Heidelberg Customer Service immediately (phone or e-mail) and report them again by noon of the next business day on the shipment report. Failing to report a deviation from the BOL may cause charges to be resolved between Heidelberg and the carrier.', NULL, 'MANUAL', N'Canadian Business Rules (p.8)', 18, @who),
    (@c, 'BUSINESS', 'BACKCHARGE', N'Carrier back charges', NULL, NULL, NULL, NULL, NULL, NULL, N'Heidelberg Materials reserves the right to back charge expenses caused directly by the carrier.', NULL, 'MANUAL', N'Canadian Business Rules (p.8)', 19, @who),
    (@c, 'BUSINESS', 'BLIMPS', N'Storage blimps', NULL, NULL, NULL, NULL, NULL, NULL, N'All storage blimp negotiations must be with the Heidelberg Materials Logistics Department or the charges are not honoured.', NULL, 'MANUAL', N'Canadian Business Rules (p.8)', 20, @who),
    (@c, 'BUSINESS', 'PRELOADS', N'Pre-loads', NULL, NULL, NULL, NULL, NULL, NULL, N'Trailers pre-loaded with no customer assigned must be arranged with Heidelberg Customer Service and follow its stock-load procedures.', NULL, 'MANUAL', N'Canadian Business Rules (p.8)', 21, @who),
    (@c, 'BUSINESS', 'POD', N'Proof of delivery', NULL, NULL, NULL, NULL, NULL, NULL, N'BOL signed by loader, driver and customer; customer and driver signatures must be legible (otherwise print name and date on all copies). Keep documentation as regulations require. If proof of delivery cannot be provided the carrier is responsible for the cost of the product and the freight is not paid.', NULL, 'MANUAL', N'Canadian Business Rules (p.8)', 22, @who);
END
GO
SELECT 'Heidelberg lanes' AS T, COUNT(*) AS Rows FROM dbo.RateItem i JOIN dbo.RateSchedule s ON s.ScheduleID = i.ScheduleID JOIN dbo.RateCustomer c ON c.CustomerID = s.CustomerID WHERE c.Name LIKE N'Heidelberg%'
UNION ALL SELECT 'Fuel steps', COUNT(*) FROM dbo.RateFuelStep UNION ALL SELECT 'Rules', COUNT(*) FROM dbo.RateRuleItem;
