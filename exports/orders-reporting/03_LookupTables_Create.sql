/*
    dbo.ShipperMap / dbo.ConsigneeMap / dbo.BillToMap

    These replace the VALUES(...) rename-override lists that were embedded
    directly in Export-QueryToExcel.ps1's T-SQL query. Pulling them out into
    real tables means adding or fixing a mapping going forward is a plain
    INSERT/UPDATE/DELETE here instead of editing an embedded SQL string --
    and it keeps the nightly linked-server query itself much simpler (no
    large VALUES lists to pass through OPENQUERY, which would otherwise
    need every embedded quote doubled).

    Run on CnySQL1, same database as dbo.OrdersReporting.
    Data below is migrated verbatim from the PowerShell script's CTEs.
*/

USE [DBA];
GO

CREATE TABLE dbo.ShipperMap (
    OldShipperID    varchar(20) NOT NULL PRIMARY KEY,
    NewShipperID    varchar(20) NOT NULL,
    NewShipperName  varchar(100) NOT NULL,
    NewShipperCity  varchar(50) NULL
);
GO

INSERT INTO dbo.ShipperMap (OldShipperID, NewShipperID, NewShipperName, NewShipperCity) VALUES
    ('LAFBAT', 'AMRBAT', 'AMRIZE BATH CANADA',            NULL),
    ('LAFWOO', 'AMRWOO', 'AMRIZE WOODSTOCK CANADA',       'Woodstock'),
    ('LAFSTO', 'AMRSTO', 'AMRIZE STONEY CREEK CANADA',    NULL),
    ('LAFSAI', 'AMRSAI', 'AMRIZE SAINT CONSTANT CANADA',  NULL),
    ('LAFTOR', 'AMRTOR', 'AMRIZE TORONTO CANADA',         NULL);
GO

CREATE TABLE dbo.ConsigneeMap (
    OldConsigneeID    varchar(20) NOT NULL PRIMARY KEY,
    NewConsigneeID    varchar(20) NOT NULL,
    NewConsigneeName  varchar(100) NOT NULL
);
GO

INSERT INTO dbo.ConsigneeMap (OldConsigneeID, NewConsigneeID, NewConsigneeName) VALUES
    ('LAFLON',    'AMRLON',   'AMRIZE RMX LONDON'),
    ('LAFKEM',    'AMRKEM',   'AMRIZE RMX KEMPTVILLE'),
    ('LAFKIN',    'AMRKIN',   'AMRIZE RMX KINGSTON'),
    ('LAFNAP',    'AMRNAP',   'AMRIZE RMX NAPANEE'),
    ('LAFLIN',    'AMRLIN',   'AMRIZE RMX LINDSAY'),
    ('LAFREN',    'AMRREN',   'AMRIZE RMX RENFREW'),
    ('LAFBRA01',  'AMRBRA01', 'AMRIZE RMX BRACEBRIDGE'),
    ('LAFGLO',    'AMROTT',   'AMRIZE RMX OTTAWA'),
    ('LAFCHA',    'AMRCHA',   'AMRIZE RMX CHATHAM'),
    ('LAFBRO',    'AMRBRO',   'AMRIZE RMX BROCKVILLE'),
    ('LAFCOR',    'AMRCOR',   'AMRIZE RMX CORNWALL'),
    ('LAFBAR',    'AMRBAR',   'AMRIZE RMX BARRIE'),
    ('LAFPET',    'AMRPET',   'AMRIZE RMX PETERBOROUGH'),
    ('LAFWIN02',  'AMRWIN',   'AMRIZE RMX WINDSOR'),
    ('LAFSPR',    'AMRSPR',   'AMRIZE RMX SPRAGGE'),
    ('LAFGAT',    'AMRGAT',   'AMRIZE RMX GATINEAU'),
    ('LAFWOO',    'AMRWOO',   'AMRIZE RMX WOODSTOCK'),
    ('LAFSTO',    'AMRSTO',   'AMRIZE STONEY CREEK CANADA'),
    ('LAFNIA',    'AMRNIA',   'AMRIZE RMX NIAGARA FALLS'),
    ('LAFBEL',    'AMRBEL',   'AMRIZE RMX BELLEVILLE'),
    ('WOOWOO08',  'AMRWOO01', 'AMRIZE RMX WOODSTOCK'),
    ('LAFGUE',    'AMRGUE',   'AMRIZE RMX GUELPH (COUNTY RD 12)'),
    ('LAFBIR',    'AMRBIR',   'AMRIZE RMX WHITEFISH FALLS'),
    ('LAFSTR',    'AMRSTR',   'AMRIZE RMX STRATHROY'),
    ('LAFBUR',    'AMRBUR',   'AMRIZE RMX BURLINGTON'),
    ('LAFKAN',    'AMRKAN',   'AMRIZE RMX KANATA');
GO
-- NOTE: the original PowerShell VALUES list had 'LAFBAT' twice (once here
-- in ConsigneeMap context via a copy-paste from ShipperMap) -- omitted here
-- since OldConsigneeID is the primary key and the two rows had identical
-- values anyway. If LAFBAT really is also a valid Consignee ID (not just a
-- Shipper ID) with the SAME override, no action needed; this one row covers
-- both uses.
INSERT INTO dbo.ConsigneeMap (OldConsigneeID, NewConsigneeID, NewConsigneeName) VALUES
    ('LAFBAT', 'AMRBAT', 'AMRIZE BATH CANADA');
GO

CREATE TABLE dbo.BillToMap (
    OldBillToID  varchar(20) NOT NULL PRIMARY KEY,
    NewBillToID  varchar(20) NOT NULL,
    NewBillTo    varchar(100) NOT NULL
);
GO

INSERT INTO dbo.BillToMap (OldBillToID, NewBillToID, NewBillTo) VALUES
    ('LAFLAV', 'AMRLAV', 'AMRIZE');
GO
