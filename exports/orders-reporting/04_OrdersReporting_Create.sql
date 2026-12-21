/*
    dbo.OrdersReporting

    Column names match the Excel export's headers exactly (see
    Export-QueryToExcel.ps1's final SELECT), so anything built against the
    old .xlsx column names should map onto this table with no renaming.

    *** Data types below are reasonable assumptions, NOT pulled from the
    source schema -- verify/adjust before go-live. *** Run this against
    SRVSQL to check actual precision/length on the source columns:

        SELECT COLUMN_NAME, DATA_TYPE, NUMERIC_PRECISION, NUMERIC_SCALE,
               CHARACTER_MAXIMUM_LENGTH
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_NAME = 'vTTSTMW_OrderandInvoiceInformation_Custom';

    Pay particular attention to [Line Haul Revenue], [Fuel Surcharge],
    [Total Weight], [Billed Miles] (decimal precision/scale) and
    [Delivery Month Only] (assumed to be a short text label like "Jan 2026"
    -- confirm it isn't numeric/date).

    Run on CnySQL1, database DBA.
*/

USE [DBA];
GO

CREATE TABLE dbo.OrdersReporting (
    [Bill To ID]                varchar(20)     NULL,
    [Bill To]                   varchar(100)    NULL,
    [Order Number]              varchar(20)     NOT NULL,
    [Delivery Date Only]        date            NULL,
    [Delivery Month Only]       varchar(20)     NULL,
    [Year]                      int             NULL,
    [Shipper ID]                varchar(20)     NULL,
    [Shipper]                   varchar(100)    NULL,
    [Shipper City]              varchar(50)     NULL,
    [Shipper Street Address]    varchar(100)    NULL,
    [Shipper Postal]            varchar(20)     NULL,
    [Shipper Province]          varchar(50)     NULL,
    [Consignee ID]              varchar(20)     NULL,
    [Consignee]                 varchar(100)    NULL,
    [Consignee City]            varchar(50)     NULL,
    [Consignee Street Address]  varchar(100)    NULL,
    [Consignee Postal]          varchar(20)     NULL,
    [Consignee Province]        varchar(50)     NULL,
    [Billed Miles]              decimal(10, 2)  NULL,
    [Currency]                  varchar(5)      NULL,
    [Line Haul Revenue]         decimal(18, 2)  NULL,
    [Total Weight]              decimal(10, 2)  NULL,
    [Fuel Surcharge]            decimal(18, 2)  NULL,
    [Total Revenue Tax Out]     decimal(18, 2)  NULL,
    [Accessorial Revenue Tax Out] decimal(18, 2) NULL,
    [Sales Tax]                 decimal(18, 2)  NULL,
    [CommodityCode]             varchar(20)     NULL,
    [CommodityDescription]      varchar(200)    NULL,
    [Trailer]                   varchar(20)     NULL,
    [Pickup Tractor]            varchar(20)     NULL,
    [Pickup DriverID]          varchar(20)     NULL,
    [Pickup DriverName]         varchar(100)    NULL,
    [Pickup Drv_Type]           varchar(20)     NULL,
    [Delivery Tractor]          varchar(20)     NULL,
    [Delivery DriverID]        varchar(20)     NULL,
    [Delivery DriverName]       varchar(100)    NULL,
    [Delivery Drv_Type]         varchar(20)     NULL,
    -- first pickup / final delivery times (see 04e)
    [Pickup Appt Earliest]      datetime        NULL,
    [Pickup Appt Latest]        datetime        NULL,
    [Pickup Arrival]            datetime        NULL,
    [Pickup Departure]          datetime        NULL,
    [Pickup Minutes Late]       int             NULL,
    [Delivery Appt Earliest]    datetime        NULL,
    [Delivery Appt Latest]      datetime        NULL,
    [Delivery Arrival]          datetime        NULL,
    [Delivery Departure]        datetime        NULL,
    [Delivery Minutes Late]     int             NULL,
    [Stop Count]                int             NULL,
    -- customer location from TMW company (see 04g)
    [Shipper Lat]               decimal(9, 6)   NULL,
    [Shipper Long]              decimal(10, 6)  NULL,
    [Shipper Times Verified]    int             NULL,
    [Shipper LatLong Locked]    bit             NULL,
    [Consignee Lat]             decimal(9, 6)   NULL,
    [Consignee Long]            decimal(10, 6)  NULL,
    [Consignee Times Verified]  int             NULL,
    [Consignee LatLong Locked]  bit             NULL
);
GO

-- Supports the web/reporting layer looking up a single order quickly, and
-- speeds the TRUNCATE+reload job's own joins against the lookup tables.
CREATE INDEX IX_OrdersReporting_OrderNumber ON dbo.OrdersReporting ([Order Number]);
CREATE INDEX IX_OrdersReporting_DeliveryDate ON dbo.OrdersReporting ([Delivery Date Only]);
GO
