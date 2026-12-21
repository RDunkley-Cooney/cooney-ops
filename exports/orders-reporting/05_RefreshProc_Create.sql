/*
    dbo.usp_RefreshOrdersReporting

    Nightly refresh of dbo.OrdersReporting from SRVSQL via the
    SRVSQL_Reporting linked server (see 01_LinkedServer_Create.sql for why
    this uses a dedicated linked server rather than the shared 'SRVSQL' one).
    Same full-refresh result as the old Excel export.

    Updated 2026-10-10 to match the other refresh procs (scripts 09, 12, 14,
    17, 20, 22):
      * Task-table logging as task 17 (Start Task / log lines / End Task /
        TaskHeader status) through the usp_TaskLog* wrappers from script 25.
        Task tables only: dbo.ExportLog is no longer written. A logging
        failure never stops the refresh.
      * Stage, then swap. The linked-server rows (with the ShipperMap /
        ConsigneeMap / BillToMap renames applied) are pulled into #Stage
        FIRST, outside any transaction. Only then are the truncate and the
        insert from #Stage run in one transaction, so a failure at any point
        leaves yesterday's data in place. (Keeping the OPENQUERY outside the
        transaction also avoids a distributed transaction / MSDTC.)
      * If the source returns 0 rows, the table is NOT emptied: yesterday's
        data is kept, and the run is logged as WARNING
        with a note saying the table was left unchanged. A real day always has orders, so
        0 rows means something is wrong upstream.
    2026-10-10 additions: 0-mile / 0-revenue orders included; tax-out
    columns [Total Revenue Tax Out], [Accessorial Revenue Tax Out] and
    [Sales Tax] (script 04b); dbo.OrderAccessorials (script 04c) reloaded in
    the same transaction, one row per TMW charge line (needs grants 02b).
    2026-10-12: one row per order (the view has one row per invoice; amounts
    summed over credits / rebills, other columns from the latest non-credit
    invoice).
    2026-10-14: stops. dbo.OrderStops (script 04f): one row per pickup /
    delivery with appointment window, arrival / departure, minutes on site,
    minutes late, on time. OrdersReporting gets the first pickup's and final
    delivery's times (script 04e). Needs SELECT on stops (02c).
    2026-10-15: customer location from TMW company: lat / long (cmp_latseconds /
    cmp_longseconds, seconds; longitude stored positive west, so negated),
    Times Verified (cmp_latlongverifications, TMW stops counting at 20) and
    LatLong Locked (verifications = -1: location locked by hand; Times
    Verified then blank). Shipper / consignee on OrdersReporting, the stop
    company on OrderStops (scripts 04g). Visits per year: view 04h.
    2026-10-12: [Bill To ID] / [Bill To] on OrderAccessorials (invoice bill-to,
    BillToMap applied; order row bill-to for lines not invoiced yet). Script 04d.
    2026-10-12: S invoices (MISC invoices with no order) added to
    OrderAccessorials under their parent order (remark PRO#, else BL#, same
    bill-to); joins use the view's numeric [Order Header Number].

    Design note: the remote OPENQUERY pass-through pulls only RAW columns
    (joined to orderheader/company/legheader/manpowerprofile on SRVSQL). The
    ShipperMap/ConsigneeMap/BillToMap renames are applied locally, so a
    mapping change is a plain INSERT/UPDATE on a local table. Embedded quotes
    are doubled; no apostrophes in comments inside the OPENQUERY string.

    Run on CnySQL1, same database as dbo.OrdersReporting,
    AFTER script 25 (the usp_TaskLog* wrappers) and script 27 (the
    TaskHeader row for task 17).
*/

USE [DBA];
GO

-- CREATE OR ALTER needs SQL 2016 SP1+; CnySQL1 is SQL 2012, so drop/create.
IF OBJECT_ID('dbo.usp_RefreshOrdersReporting', 'P') IS NOT NULL
    DROP PROCEDURE dbo.usp_RefreshOrdersReporting;
GO

CREATE PROCEDURE dbo.usp_RefreshOrdersReporting
AS
BEGIN
    SET NOCOUNT ON;

    DECLARE @StartTime  datetime2 = SYSDATETIME();
    DECLARE @RowCount   int;
    DECLARE @AccCount   int;
    DECLARE @SCount     int;
    DECLARE @Collapsed  int;
    DECLARE @SUnlinked  int;
    DECLARE @SNoParent  int;
    DECLARE @StopCount  int;
    DECLARE @ErrorMsg   nvarchar(max);
    DECLARE @TaskNumber int = 17;      -- Task tables: see script 25 / 27
    DECLARE @TaskMsg    nvarchar(4000);

    EXEC dbo.usp_TaskLogStart @TaskNumber, 'OrdersReporting refresh';

    BEGIN TRY
        IF OBJECT_ID('tempdb..#Stage') IS NOT NULL DROP TABLE #Stage;

        -- 1. Pull from SRVSQL into #Stage (outside the transaction).
            SELECT
                COALESCE(BM.NewBillToID, R.RawBillToID)             AS [Bill To ID],
                COALESCE(BM.NewBillTo,   R.RawBillTo)               AS [Bill To],
                R.[Order Number],
                R.InvHdr                                            AS [InvHdr],
                R.[Delivery Date Only],
                R.[Delivery Month Only],
                YEAR(R.[Delivery Date Only])                        AS [Year],
                COALESCE(SM.NewShipperID, R.RawShipperID)           AS [Shipper ID],
                COALESCE(SM.NewShipperName, R.ShipperCompanyName)   AS [Shipper],
                COALESCE(SM.NewShipperCity, R.[Origin City])        AS [Shipper City],
                R.ShipperStreetAddress                              AS [Shipper Street Address],
                R.ShipperPostal                                     AS [Shipper Postal],
                R.ShipperProvince                                   AS [Shipper Province],
                COALESCE(CM.NewConsigneeID, R.RawConsigneeID)       AS [Consignee ID],
                COALESCE(CM.NewConsigneeName, R.ConsigneeCompanyName) AS [Consignee],
                R.[Destination City]                                AS [Consignee City],
                R.ConsigneeStreetAddress                            AS [Consignee Street Address],
                R.ConsigneePostal                                   AS [Consignee Postal],
                R.ConsigneeProvince                                 AS [Consignee Province],
                R.[Billed Miles],
                R.[Currency],
                R.[Line Haul Revenue],
                R.[Total Weight],
                R.[Fuel Surcharge],
                R.[Total Revenue Tax Out],
                R.[Accessorial Revenue Tax Out],
                R.[Total Revenue] - R.[Total Revenue Tax Out]           AS [Sales Tax],
                R.CommodityCode,
                R.CommodityDescription,
                R.Trailer,
                R.PickupTractor                                      AS [Pickup Tractor],
                R.PickupDriverID                                     AS [Pickup DriverID],
                R.PickupDriverName                                   AS [Pickup DriverName],
                R.PickupDrvType                                      AS [Pickup Drv_Type],
                R.DeliveryTractor                                    AS [Delivery Tractor],
                R.DeliveryDriverID                                   AS [Delivery DriverID],
                R.DeliveryDriverName                                 AS [Delivery DriverName],
                R.DeliveryDrvType                                    AS [Delivery Drv_Type],
                -- filled from #Stops below (step 1d)
                CAST(NULL AS datetime)                   AS [Pickup Appt Earliest],
                CAST(NULL AS datetime)                   AS [Pickup Appt Latest],
                CAST(NULL AS datetime)                   AS [Pickup Arrival],
                CAST(NULL AS datetime)                   AS [Pickup Departure],
                CAST(NULL AS int)                        AS [Pickup Minutes Late],
                CAST(NULL AS datetime)                   AS [Delivery Appt Earliest],
                CAST(NULL AS datetime)                   AS [Delivery Appt Latest],
                CAST(NULL AS datetime)                   AS [Delivery Arrival],
                CAST(NULL AS datetime)                   AS [Delivery Departure],
                CAST(NULL AS int)                        AS [Delivery Minutes Late],
                CAST(NULL AS int)                        AS [Stop Count],
                -- customer location (TMW company; raw shipper / consignee, before the map renames)
                CAST(NULLIF(R.ShipperLatSec, 0) / 3600.0 AS decimal(9, 6))     AS [Shipper Lat],
                CAST(-NULLIF(R.ShipperLongSec, 0) / 3600.0 AS decimal(10, 6))  AS [Shipper Long],
                CASE WHEN R.ShipperVerif = -1 THEN NULL ELSE R.ShipperVerif END AS [Shipper Times Verified],
                CAST(CASE WHEN R.ShipperVerif = -1 THEN 1 WHEN R.ShipperVerif IS NULL THEN NULL ELSE 0 END AS bit) AS [Shipper LatLong Locked],
                CAST(NULLIF(R.ConsigneeLatSec, 0) / 3600.0 AS decimal(9, 6))    AS [Consignee Lat],
                CAST(-NULLIF(R.ConsigneeLongSec, 0) / 3600.0 AS decimal(10, 6)) AS [Consignee Long],
                CASE WHEN R.ConsigneeVerif = -1 THEN NULL ELSE R.ConsigneeVerif END AS [Consignee Times Verified],
                CAST(CASE WHEN R.ConsigneeVerif = -1 THEN 1 WHEN R.ConsigneeVerif IS NULL THEN NULL ELSE 0 END AS bit) AS [Consignee LatLong Locked]
            INTO #Stage
            FROM OPENQUERY(SRVSQL_Reporting,
            '
            SELECT
                I.[Bill To ID]       AS RawBillToID,
                I.[Bill To]          AS RawBillTo,
                I.[Order Number],
                I.[Invoice Header Number] AS InvHdr,
                I.[Delivery Date Only],
                I.[Delivery Month Only],
                I.[Shipper ID]       AS RawShipperID,
                I.[Origin City],
                I.[Consignee ID]     AS RawConsigneeID,
                I.[Destination City],
                I.[Billed Miles],
                I.[Currency],
                I.[Line Haul Revenue],
                I.[Total Weight],
                I.[Fuel Surcharge],
                I.[Total Revenue],
                I.[Total Revenue Tax Out],
                I.[Accessorial Revenue Tax Out],
                SC.cmp_name          AS ShipperCompanyName,
                SC.cmp_address1      AS ShipperStreetAddress,
                SC.cmp_zip           AS ShipperPostal,
                SC.cmp_state         AS ShipperProvince,
                CC.cmp_name          AS ConsigneeCompanyName,
                CC.cmp_address1      AS ConsigneeStreetAddress,
                CC.cmp_zip           AS ConsigneePostal,
                CC.cmp_state         AS ConsigneeProvince,
                SC.cmp_latseconds    AS ShipperLatSec,
                SC.cmp_longseconds   AS ShipperLongSec,
                SC.cmp_latlongverifications AS ShipperVerif,
                CC.cmp_latseconds    AS ConsigneeLatSec,
                CC.cmp_longseconds   AS ConsigneeLongSec,
                CC.cmp_latlongverifications AS ConsigneeVerif,
                O.cmd_code           AS CommodityCode,
                O.ord_description    AS CommodityDescription,
                -- Single trailer (pickup and delivery are always the same); take
                -- the trailer on the delivery leg, else the one on the pickup leg.
                -- NOTE: no apostrophes in comments here -- this whole block is a
                -- quoted string, and a stray one ends it early.
                COALESCE(LD.lgh_primary_trailer, LP.lgh_primary_trailer) AS Trailer,
                LP.lgh_tractor           AS PickupTractor,
                LP.lgh_driver1           AS PickupDriverID,
                LTRIM(RTRIM(ISNULL(DP.mpp_firstname, '''') + '' '' + ISNULL(DP.mpp_lastname, ''''))) AS PickupDriverName,
                DP.mpp_type1             AS PickupDrvType,
                LD.lgh_tractor           AS DeliveryTractor,
                LD.lgh_driver1           AS DeliveryDriverID,
                LTRIM(RTRIM(ISNULL(DD.mpp_firstname, '''') + '' '' + ISNULL(DD.mpp_lastname, ''''))) AS DeliveryDriverName,
                DD.mpp_type1             AS DeliveryDrvType
            FROM (
                SELECT * FROM [Transit_Live].[dbo].[vTTSTMW_OrderandInvoiceInformation_Custom]
                WHERE
                    [Delivery Date Only] >= ''20250101''
                    AND [Order Status] = ''CMP''
                    AND [RevType1] = ''CBS''
                    AND [Order Header Number] > 0
                    -- 0 miles / 0 revenue orders included (filters removed 2026-10-10)
                    -- Order Header Number > 0 leaves out MISC (S) invoices, which the
                    -- view lists as order 0; their charges go to OrderAccessorials.
            ) AS I
            INNER JOIN [Transit_Live].[dbo].[orderheader] AS O
                ON O.ord_hdrnumber = I.[Order Header Number]
            LEFT JOIN [Transit_Live].[dbo].[company] AS SC
                ON SC.cmp_id = I.[Shipper ID]
            LEFT JOIN [Transit_Live].[dbo].[company] AS CC
                ON CC.cmp_id = I.[Consignee ID]
            -- Pickup leg = first leg of the order (earliest start); delivery leg =
            -- last leg (latest end). One of each per order, so row counts do not
            -- multiply. A single-leg order shows the same driver in both.
            LEFT JOIN (
                SELECT ord_hdrnumber, lgh_tractor, lgh_primary_trailer, lgh_driver1,
                       ROW_NUMBER() OVER (PARTITION BY ord_hdrnumber
                                          ORDER BY lgh_startdate ASC, lgh_number ASC) AS rn
                FROM [Transit_Live].[dbo].[legheader]
            ) AS LP ON LP.ord_hdrnumber = O.ord_hdrnumber AND LP.rn = 1
            LEFT JOIN [Transit_Live].[dbo].[manpowerprofile] AS DP
                ON DP.mpp_id = LP.lgh_driver1
            LEFT JOIN (
                SELECT ord_hdrnumber, lgh_tractor, lgh_primary_trailer, lgh_driver1,
                       ROW_NUMBER() OVER (PARTITION BY ord_hdrnumber
                                          ORDER BY lgh_enddate DESC, lgh_number DESC) AS rn
                FROM [Transit_Live].[dbo].[legheader]
            ) AS LD ON LD.ord_hdrnumber = O.ord_hdrnumber AND LD.rn = 1
            LEFT JOIN [Transit_Live].[dbo].[manpowerprofile] AS DD
                ON DD.mpp_id = LD.lgh_driver1
            ') AS R
            LEFT JOIN dbo.ShipperMap   SM ON SM.OldShipperID   = R.RawShipperID
            LEFT JOIN dbo.ConsigneeMap CM ON CM.OldConsigneeID = R.RawConsigneeID
            LEFT JOIN dbo.BillToMap    BM ON BM.OldBillToID    = R.RawBillToID;

        SET @RowCount = @@ROWCOUNT;

        SET @TaskMsg = 'OrdersReporting: ' + CAST(@RowCount AS varchar(20)) + ' invoice row(s) read from SRVSQL.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

        -- 1a. One row per order. The view has one row per INVOICE, so an order that
        --     was credited and rebilled (784824A / B / C) came through 3 times and
        --     anything joined to it was counted 3 times. Amounts are summed over all
        --     of the order's invoices (credits are negative, so they net out); every
        --     other column comes from the latest invoice that is not a credit (by
        --     Invoice Header Number; credit = negative Line Haul), else the latest.
        IF OBJECT_ID('tempdb..#Amt') IS NOT NULL DROP TABLE #Amt;

        SELECT [Order Number],
               SUM([Line Haul Revenue])           AS LH,
               SUM([Fuel Surcharge])              AS FSC,
               SUM([Total Revenue Tax Out])       AS TRTO,
               SUM([Accessorial Revenue Tax Out]) AS ARTO,
               SUM([Sales Tax])                   AS Tax,
               COUNT(*)                           AS Invoices
        INTO #Amt
        FROM #Stage
        GROUP BY [Order Number];

        ;WITH P AS (
            SELECT ROW_NUMBER() OVER (PARTITION BY [Order Number]
                                      ORDER BY CASE WHEN [Line Haul Revenue] < 0 THEN 1 ELSE 0 END,
                                               [InvHdr] DESC) AS rn
            FROM #Stage
        )
        DELETE FROM P WHERE rn > 1;

        SET @Collapsed = @@ROWCOUNT;

        UPDATE S
        SET [Line Haul Revenue]           = A.LH,
            [Fuel Surcharge]              = A.FSC,
            [Total Revenue Tax Out]       = A.TRTO,
            [Accessorial Revenue Tax Out] = A.ARTO,
            [Sales Tax]                   = A.Tax
        FROM #Stage S
        JOIN #Amt A ON A.[Order Number] = S.[Order Number]
        WHERE A.Invoices > 1;

        SET @RowCount = @RowCount - @Collapsed;
        SET @TaskMsg = 'OrdersReporting: ' + CAST(@RowCount AS varchar(20)) + ' order(s) after combining '
                     + CAST(@Collapsed AS varchar(20)) + ' extra invoice row(s) (credits / rebills).';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

        -- 1b. Charge lines for the same orders into #Acc (outside the transaction).
        --     Invoiced lines when the order has an invoice, otherwise the lines
        --     entered on the order. LI lines only, 0.00 lines left out.
        IF OBJECT_ID('tempdb..#Acc') IS NOT NULL DROP TABLE #Acc;

        SELECT
            A.ivd_number                                        AS [Line ID],
            CAST(A.ord_hdrnumber AS varchar(20))                AS [Order Number],
            A.ivh_invoicenumber                                 AS [Invoice Number],
            A.ivh_definition                                    AS [Invoice Type],
            A.ivh_invoicestatus                                 AS [Invoice Status],
            CAST(A.ivh_billdate AS date)                        AS [Bill Date],
            A.ivd_sequence                                      AS [Line Seq],
            RTRIM(A.cht_itemcode)                               AS [Charge Code],
            RTRIM(A.cht_description)                            AS [Charge Description],
            CASE
                WHEN A.cht_itemcode IN ('GST', 'HST', 'PST', 'QST')
                  OR A.cht_itemcode LIKE 'TAX%'                 THEN 'Tax'
                WHEN A.cht_itemcode LIKE 'FUEL%'                THEN 'Fuel'
                WHEN A.cht_itemcode = 'MIN'                     THEN 'Minimum'
                WHEN A.cht_itemcode IN ('LH', 'LHF', 'LHC', 'LHD', 'LHW',
                                        'METTON', 'HOUR', 'FRT-HR', 'FRT-TR')
                                                                THEN 'Line Haul'
                ELSE 'Accessorial'
            END                                                 AS [Category],
            A.ivd_quantity                                      AS [Quantity],
            A.ivd_rate                                          AS [Rate],
            A.ivd_charge                                        AS [Amount],
            A.ivh_currency                                      AS [Currency],
            CAST(NULL AS varchar(20))                           AS [Source Invoice],
            CAST('Order' AS varchar(10))                        AS [Link Method],
            CAST(COALESCE(BM.NewBillToID, RTRIM(A.ivh_billto)) AS varchar(20))  AS [Bill To ID],
            CAST(COALESCE(BM.NewBillTo,   RTRIM(A.BillToName)) AS varchar(100)) AS [Bill To]
        INTO #Acc
        FROM OPENQUERY(SRVSQL_Reporting,
        '
        SELECT D.ivd_number, D.ord_hdrnumber, D.ivd_sequence, D.cht_itemcode,
               C.cht_description, D.ivd_quantity, D.ivd_rate, D.ivd_charge,
               H.ivh_invoicenumber, H.ivh_definition, H.ivh_invoicestatus,
               H.ivh_billdate, H.ivh_currency,
               H.ivh_billto, BT.cmp_name AS BillToName
        FROM [Transit_Live].[dbo].[invoicedetail] AS D
        LEFT JOIN [Transit_Live].[dbo].[invoiceheader] AS H
            ON H.ivh_hdrnumber = D.ivh_hdrnumber
        LEFT JOIN [Transit_Live].[dbo].[company] AS BT
            ON BT.cmp_id = H.ivh_billto
        LEFT JOIN [Transit_Live].[dbo].[chargetype] AS C
            ON C.cht_itemcode = D.cht_itemcode
        WHERE D.ord_hdrnumber > 0
          AND D.ivd_type = ''LI''
          AND D.ivd_charge <> 0
          AND D.ord_hdrnumber IN (
                SELECT [Order Header Number]
                FROM [Transit_Live].[dbo].[vTTSTMW_OrderandInvoiceInformation_Custom]
                WHERE [Delivery Date Only] >= ''20250101''
                  AND [Order Status] = ''CMP''
                  AND [RevType1] = ''CBS''
                  AND [Order Header Number] > 0)
          AND (   ISNULL(D.ivh_hdrnumber, 0) > 0
               OR NOT EXISTS (SELECT 1
                              FROM [Transit_Live].[dbo].[invoicedetail] AS X
                              WHERE X.ord_hdrnumber = D.ord_hdrnumber
                                AND ISNULL(X.ivh_hdrnumber, 0) > 0))
        ') AS A
        LEFT JOIN dbo.BillToMap BM ON BM.OldBillToID = RTRIM(A.ivh_billto);

        SET @TaskMsg = 'OrderAccessorials: ' + CAST(@@ROWCOUNT AS varchar(20)) + ' charge line(s) read from SRVSQL.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

        -- 1c. S invoices: MISC invoices with no order (the view lists them as order 0).
        --     Parent order = number after the LAST # in the remark (ORIG PRO# 790917),
        --     else an order invoice with the same BL# (ivh_ref_number). Either match
        --     must have the same bill-to. Unlinked lines are kept under the S number,
        --     so they join to nothing in OrdersReporting but stay visible.
        INSERT INTO #Acc
            ([Line ID], [Order Number], [Invoice Number], [Invoice Type], [Invoice Status],
             [Bill Date], [Line Seq], [Charge Code], [Charge Description], [Category],
             [Quantity], [Rate], [Amount], [Currency], [Source Invoice], [Link Method],
             [Bill To ID], [Bill To])
        SELECT
            Q.ivd_number,
            COALESCE(CAST(COALESCE(Q.ProParent, Q.BLParent) AS varchar(20)), RTRIM(Q.ivh_invoicenumber)),
            RTRIM(Q.ivh_invoicenumber),
            Q.ivh_definition,
            Q.ivh_invoicestatus,
            CAST(Q.ivh_billdate AS date),
            Q.ivd_sequence,
            RTRIM(Q.cht_itemcode),
            RTRIM(Q.cht_description),
            CASE
                WHEN Q.cht_itemcode IN ('GST', 'HST', 'PST', 'QST')
                  OR Q.cht_itemcode LIKE 'TAX%'                 THEN 'Tax'
                WHEN Q.cht_itemcode LIKE 'FUEL%'                THEN 'Fuel'
                WHEN Q.cht_itemcode = 'MIN'                     THEN 'Minimum'
                WHEN Q.cht_itemcode IN ('LH', 'LHF', 'LHC', 'LHD', 'LHW',
                                        'METTON', 'HOUR', 'FRT-HR', 'FRT-TR')
                                                                THEN 'Line Haul'
                ELSE 'Accessorial'
            END,
            Q.ivd_quantity,
            Q.ivd_rate,
            Q.ivd_charge,
            Q.ivh_currency,
            RTRIM(Q.ivh_invoicenumber),
            CASE WHEN Q.ProParent IS NOT NULL THEN 'PRO#'
                 WHEN Q.BLParent  IS NOT NULL THEN 'BL#'
                 ELSE 'Unlinked' END,
            COALESCE(BM.NewBillToID, RTRIM(Q.ivh_billto)),
            COALESCE(BM.NewBillTo,   RTRIM(Q.BillToName))
        FROM OPENQUERY(SRVSQL_Reporting,
        '
        SELECT D.ivd_number, D.ivd_sequence, D.cht_itemcode, C.cht_description,
               D.ivd_quantity, D.ivd_rate, D.ivd_charge,
               S.ivh_invoicenumber, S.ivh_definition, S.ivh_invoicestatus,
               S.ivh_billdate, S.ivh_currency,
               S.ivh_billto, BT.cmp_name AS BillToName,
               PO.ord_hdrnumber AS ProParent,
               BL.ord_hdrnumber AS BLParent
        FROM (
            SELECT H.ivh_hdrnumber, H.ivh_invoicenumber, H.ivh_definition, H.ivh_invoicestatus,
                   H.ivh_billdate, H.ivh_currency, H.ivh_billto, H.ivh_ref_number,
                   CASE WHEN LEFT(T.Tail, 1) LIKE ''[0-9]''
                        THEN LEFT(T.Tail, PATINDEX(''%[^0-9]%'', T.Tail + ''X'') - 1) END AS ProNumber
            FROM [Transit_Live].[dbo].[invoiceheader] AS H
            CROSS APPLY (SELECT CASE WHEN CHARINDEX(''#'', H.ivh_remark) > 0
                                     THEN LTRIM(RIGHT(H.ivh_remark, CHARINDEX(''#'', REVERSE(H.ivh_remark)) - 1))
                                     ELSE '''' END AS Tail) AS T
            WHERE H.ivh_invoicenumber LIKE ''S%''
              AND ISNULL(H.ord_hdrnumber, 0) = 0
              AND H.ivh_billdate >= ''20250101''
        ) AS S
        LEFT JOIN [Transit_Live].[dbo].[orderheader] AS PO
            ON PO.ord_number = S.ProNumber
           AND EXISTS (SELECT 1 FROM [Transit_Live].[dbo].[invoiceheader] AS PB
                       WHERE PB.ord_hdrnumber = PO.ord_hdrnumber
                         AND PB.ivh_billto = S.ivh_billto)
        LEFT JOIN (
            SELECT P.ivh_ref_number, P.ivh_billto, P.ord_hdrnumber,
                   ROW_NUMBER() OVER (PARTITION BY P.ivh_ref_number, P.ivh_billto
                                      ORDER BY P.ivh_hdrnumber DESC) AS rn
            FROM [Transit_Live].[dbo].[invoiceheader] AS P
            WHERE ISNULL(P.ord_hdrnumber, 0) > 0
              AND P.ivh_billdate >= ''20240101''
              AND ISNULL(P.ivh_ref_number, '''') NOT IN ('''', ''UNKNOWN'')
        ) AS BL
            ON BL.ivh_ref_number = S.ivh_ref_number
           AND BL.ivh_billto = S.ivh_billto
           AND BL.rn = 1
        JOIN [Transit_Live].[dbo].[invoicedetail] AS D
            ON D.ivh_hdrnumber = S.ivh_hdrnumber
        LEFT JOIN [Transit_Live].[dbo].[company] AS BT
            ON BT.cmp_id = S.ivh_billto
        LEFT JOIN [Transit_Live].[dbo].[chargetype] AS C
            ON C.cht_itemcode = D.cht_itemcode
        WHERE D.ivd_type = ''LI''
          AND D.ivd_charge <> 0
          AND ISNULL(D.ord_hdrnumber, 0) = 0
        ') AS Q
        LEFT JOIN dbo.BillToMap BM ON BM.OldBillToID = RTRIM(Q.ivh_billto);

        SET @SCount = @@ROWCOUNT;

        -- Lines on an order in OrdersReporting (order lines and linked S lines)
        -- take that order row's Bill To ID / Bill To, so the spelling matches
        -- OrdersReporting exactly (also covers lines not invoiced yet). Unlinked
        -- S lines keep their own invoice bill-to (BillToMap applied).
        UPDATE A
        SET [Bill To ID] = S.[Bill To ID],
            [Bill To]    = S.[Bill To]
        FROM #Acc A
        JOIN #Stage S ON S.[Order Number] = A.[Order Number];

        -- Linked S lines whose parent is not in OrdersReporting (not CMP / CBS / before 2025)
        SELECT @SNoParent = COUNT(*)
        FROM #Acc A
        WHERE A.[Link Method] IN ('PRO#', 'BL#')
          AND NOT EXISTS (SELECT 1 FROM #Stage S WHERE S.[Order Number] = A.[Order Number]);

        SELECT @SUnlinked = COUNT(*) FROM #Acc WHERE [Link Method] = 'Unlinked';

        SET @TaskMsg = 'OrderAccessorials: ' + CAST(@SCount AS varchar(20)) + ' S-invoice line(s) read; '
                     + CAST(@SUnlinked AS varchar(20)) + ' unlinked, '
                     + CAST(@SNoParent AS varchar(20)) + ' linked to an order not in OrdersReporting.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

        -- 1d. Stops (pickups / deliveries) for the same orders into #Stops, then the
        --     first pickup and final delivery onto each #Stage order row.
        --     TMW marks "no appointment" as earliest 1950-01-01 / latest 2049-12-31:
        --     treated as blank. Minutes Late = arrival minus the latest appointment
        --     time (negative = early / inside the window), only for stops TMW marks
        --     done (DNE); before that the arrival/departure are TMW's planned times.
        IF OBJECT_ID('tempdb..#Stops') IS NOT NULL DROP TABLE #Stops;

        SELECT
            Q.stp_number                                        AS [Stop Number],
            CAST(Q.ord_hdrnumber AS varchar(20))                AS [Order Number],
            Q.stp_sequence                                      AS [Stop Seq],
            CAST(RTRIM(Q.stp_type) AS varchar(6))               AS [Stop Type],
            CAST(RTRIM(Q.stp_event) AS varchar(6))              AS [Event],
            CAST(RTRIM(Q.stp_status) AS varchar(6))             AS [Stop Status],
            CAST(RTRIM(Q.cmp_id) AS varchar(20))                AS [Company ID],
            CAST(RTRIM(Q.cmp_name) AS varchar(100))             AS [Company],
            CAST(RTRIM(Q.stp_state) AS varchar(6))              AS [Province],
            CAST(RTRIM(Q.stp_zipcode) AS varchar(12))           AS [Postal],
            A.ApptEarliest                                      AS [Appt Earliest],
            A.ApptLatest                                        AS [Appt Latest],
            A.OrigAppt                                          AS [Original Appt],
            Q.stp_arrivaldate                                   AS [Arrival],
            Q.stp_departuredate                                 AS [Departure],
            CASE WHEN Q.stp_arr_confirmed = 'Y' THEN 1 ELSE 0 END AS [Arrival Confirmed],
            CASE WHEN Q.stp_dep_confirmed = 'Y' THEN 1 ELSE 0 END AS [Departure Confirmed],
            CASE WHEN D.Done = 1 AND Q.stp_departuredate IS NOT NULL
                 THEN DATEDIFF(minute, Q.stp_arrivaldate, Q.stp_departuredate) END AS [Minutes On Site],
            CASE WHEN D.Done = 1 AND A.ApptLatest IS NOT NULL
                 THEN DATEDIFF(minute, A.ApptLatest, Q.stp_arrivaldate) END       AS [Minutes Late],
            CASE WHEN D.Done = 1 AND A.ApptLatest IS NOT NULL
                 THEN CASE WHEN Q.stp_arrivaldate <= A.ApptLatest THEN 1 ELSE 0 END END AS [On Time],
            CAST(NULLIF(NULLIF(RTRIM(Q.stp_reasonlate), 'UNK'), '') AS varchar(20)) AS [Reason Late],
            CAST(NULLIF(NULLIF(RTRIM(Q.trl_id), 'UNKNOWN'), '') AS varchar(20))     AS [Trailer],
            CAST(Q.stp_weight AS decimal(12, 2))                AS [Weight],
            Q.lgh_number                                        AS [Leg Number],
            CAST(NULLIF(Q.cmp_latseconds, 0) / 3600.0 AS decimal(9, 6))    AS [Lat],
            CAST(-NULLIF(Q.cmp_longseconds, 0) / 3600.0 AS decimal(10, 6)) AS [Long],
            CASE WHEN Q.cmp_latlongverifications = -1 THEN NULL ELSE Q.cmp_latlongverifications END AS [Times Verified],
            CAST(CASE WHEN Q.cmp_latlongverifications = -1 THEN 1
                      WHEN Q.cmp_latlongverifications IS NULL THEN NULL ELSE 0 END AS bit) AS [LatLong Locked]
        INTO #Stops
        FROM OPENQUERY(SRVSQL_Reporting,
        '
        SELECT S.stp_number, S.ord_hdrnumber, S.stp_sequence, S.stp_type, S.stp_event, S.stp_status,
               S.cmp_id, S.cmp_name, S.stp_state, S.stp_zipcode,
               S.stp_schdtearliest, S.stp_schdtlatest, S.stp_origschdt,
               S.stp_arrivaldate, S.stp_departuredate, S.stp_arr_confirmed, S.stp_dep_confirmed,
               S.stp_reasonlate, S.trl_id, S.stp_weight, S.lgh_number,
               C.cmp_latseconds, C.cmp_longseconds, C.cmp_latlongverifications
        FROM [Transit_Live].[dbo].[stops] AS S
        LEFT JOIN [Transit_Live].[dbo].[company] AS C ON C.cmp_id = S.cmp_id
        WHERE S.stp_type IN (''PUP'', ''DRP'')
          AND S.ord_hdrnumber IN (
                SELECT [Order Header Number]
                FROM [Transit_Live].[dbo].[vTTSTMW_OrderandInvoiceInformation_Custom]
                WHERE [Delivery Date Only] >= ''20250101''
                  AND [Order Status] = ''CMP''
                  AND [RevType1] = ''CBS''
                  AND [Order Header Number] > 0)
        ') AS Q
        CROSS APPLY (
            SELECT CASE WHEN Q.stp_schdtearliest < '19600101' OR Q.stp_schdtearliest >= '20490101'
                        THEN NULL ELSE Q.stp_schdtearliest END AS ApptEarliest,
                   CASE WHEN Q.stp_schdtlatest   < '19600101' OR Q.stp_schdtlatest   >= '20490101'
                        THEN NULL ELSE Q.stp_schdtlatest END   AS ApptLatest,
                   CASE WHEN Q.stp_origschdt     < '19600101' OR Q.stp_origschdt     >= '20490101'
                        THEN NULL ELSE Q.stp_origschdt END     AS OrigAppt
        ) AS A
        CROSS APPLY (
            SELECT CASE WHEN RTRIM(Q.stp_status) = 'DNE' AND Q.stp_arrivaldate IS NOT NULL THEN 1 ELSE 0 END AS Done
        ) AS D;

        SET @StopCount = @@ROWCOUNT;
        CREATE INDEX IX_Stops_Order ON #Stops ([Order Number], [Stop Type], [Stop Seq]);

        UPDATE S
        SET [Pickup Appt Earliest]   = P.[Appt Earliest],
            [Pickup Appt Latest]     = P.[Appt Latest],
            [Pickup Arrival]         = P.[Arrival],
            [Pickup Departure]       = P.[Departure],
            [Pickup Minutes Late]    = P.[Minutes Late],
            [Delivery Appt Earliest] = DL.[Appt Earliest],
            [Delivery Appt Latest]   = DL.[Appt Latest],
            [Delivery Arrival]       = DL.[Arrival],
            [Delivery Departure]     = DL.[Departure],
            [Delivery Minutes Late]  = DL.[Minutes Late],
            [Stop Count]             = C.N
        FROM #Stage AS S
        OUTER APPLY (SELECT TOP 1 X.* FROM #Stops AS X
                     WHERE X.[Order Number] = S.[Order Number] AND X.[Stop Type] = 'PUP'
                     ORDER BY X.[Stop Seq]) AS P          -- first pickup
        OUTER APPLY (SELECT TOP 1 X.* FROM #Stops AS X
                     WHERE X.[Order Number] = S.[Order Number] AND X.[Stop Type] = 'DRP'
                     ORDER BY X.[Stop Seq] DESC) AS DL    -- final delivery
        OUTER APPLY (SELECT COUNT(*) AS N FROM #Stops AS X
                     WHERE X.[Order Number] = S.[Order Number]) AS C;

        SET @TaskMsg = 'OrderStops: ' + CAST(@StopCount AS varchar(20)) + ' pickup / delivery stop(s) read from SRVSQL.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

        -- 2. Nothing came back: keep yesterday's data.
        IF @RowCount = 0
        BEGIN
            SET @TaskMsg = 'OrdersReporting: source returned 0 rows - table left unchanged (previous data kept).';

            EXEC dbo.usp_TaskLog @TaskNumber, 'WARNING', @TaskMsg;
            EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'WARNING', @TaskMsg, 'OrdersReporting refresh';
            RETURN;
        END

        -- 3. Swap: truncate + insert in one transaction.
        BEGIN TRANSACTION;

            TRUNCATE TABLE dbo.OrdersReporting;

            INSERT INTO dbo.OrdersReporting
            (
                [Bill To ID], [Bill To], [Order Number], [Delivery Date Only], [Delivery Month Only], [Year],
                [Shipper ID], [Shipper], [Shipper City], [Shipper Street Address], [Shipper Postal], [Shipper Province],
                [Consignee ID], [Consignee], [Consignee City], [Consignee Street Address], [Consignee Postal], [Consignee Province],
                [Billed Miles], [Currency], [Line Haul Revenue], [Total Weight], [Fuel Surcharge],
                [Total Revenue Tax Out], [Accessorial Revenue Tax Out], [Sales Tax],
                [CommodityCode], [CommodityDescription],
                [Trailer],
                [Pickup Tractor], [Pickup DriverID], [Pickup DriverName], [Pickup Drv_Type],
                [Delivery Tractor], [Delivery DriverID], [Delivery DriverName], [Delivery Drv_Type],
                [Pickup Appt Earliest], [Pickup Appt Latest], [Pickup Arrival], [Pickup Departure], [Pickup Minutes Late],
                [Delivery Appt Earliest], [Delivery Appt Latest], [Delivery Arrival], [Delivery Departure], [Delivery Minutes Late],
                [Stop Count],
                [Shipper Lat], [Shipper Long], [Shipper Times Verified], [Shipper LatLong Locked],
                [Consignee Lat], [Consignee Long], [Consignee Times Verified], [Consignee LatLong Locked]
            )
            SELECT
                [Bill To ID], [Bill To], [Order Number], [Delivery Date Only], [Delivery Month Only], [Year],
                [Shipper ID], [Shipper], [Shipper City], [Shipper Street Address], [Shipper Postal], [Shipper Province],
                [Consignee ID], [Consignee], [Consignee City], [Consignee Street Address], [Consignee Postal], [Consignee Province],
                [Billed Miles], [Currency], [Line Haul Revenue], [Total Weight], [Fuel Surcharge],
                [Total Revenue Tax Out], [Accessorial Revenue Tax Out], [Sales Tax],
                [CommodityCode], [CommodityDescription],
                [Trailer],
                [Pickup Tractor], [Pickup DriverID], [Pickup DriverName], [Pickup Drv_Type],
                [Delivery Tractor], [Delivery DriverID], [Delivery DriverName], [Delivery Drv_Type],
                [Pickup Appt Earliest], [Pickup Appt Latest], [Pickup Arrival], [Pickup Departure], [Pickup Minutes Late],
                [Delivery Appt Earliest], [Delivery Appt Latest], [Delivery Arrival], [Delivery Departure], [Delivery Minutes Late],
                [Stop Count],
                [Shipper Lat], [Shipper Long], [Shipper Times Verified], [Shipper LatLong Locked],
                [Consignee Lat], [Consignee Long], [Consignee Times Verified], [Consignee LatLong Locked]
            FROM #Stage;

            SET @RowCount = @@ROWCOUNT;

            TRUNCATE TABLE dbo.OrderAccessorials;

            INSERT INTO dbo.OrderAccessorials
            (
                [Line ID], [Order Number], [Invoice Number], [Invoice Type], [Invoice Status],
                [Bill Date], [Line Seq], [Charge Code], [Charge Description], [Category],
                [Quantity], [Rate], [Amount], [Currency], [Source Invoice], [Link Method],
                [Bill To ID], [Bill To]
            )
            SELECT
                [Line ID], [Order Number], [Invoice Number], [Invoice Type], [Invoice Status],
                [Bill Date], [Line Seq], [Charge Code], [Charge Description], [Category],
                [Quantity], [Rate], [Amount], [Currency], [Source Invoice], [Link Method],
                [Bill To ID], [Bill To]
            FROM #Acc;

            SET @AccCount = @@ROWCOUNT;

            TRUNCATE TABLE dbo.OrderStops;

            INSERT INTO dbo.OrderStops
            (
                [Stop Number], [Order Number], [Stop Seq], [Stop Type], [Event], [Stop Status], [Company ID],
                [Company], [Province], [Postal], [Appt Earliest], [Appt Latest], [Original Appt], [Arrival],
                [Departure], [Arrival Confirmed], [Departure Confirmed], [Minutes On Site], [Minutes Late],
                [On Time], [Reason Late], [Trailer], [Weight], [Leg Number],
                [Lat], [Long], [Times Verified], [LatLong Locked]
            )
            SELECT
                [Stop Number], [Order Number], [Stop Seq], [Stop Type], [Event], [Stop Status], [Company ID],
                [Company], [Province], [Postal], [Appt Earliest], [Appt Latest], [Original Appt], [Arrival],
                [Departure], [Arrival Confirmed], [Departure Confirmed], [Minutes On Site], [Minutes Late],
                [On Time], [Reason Late], [Trailer], [Weight], [Leg Number],
                [Lat], [Long], [Times Verified], [LatLong Locked]
            FROM #Stops;

        COMMIT TRANSACTION;

        SET @TaskMsg = 'OrdersReporting: ' + CAST(@RowCount AS varchar(20)) + ' row(s) loaded; OrderAccessorials: '
                     + CAST(@AccCount AS varchar(20)) + ' charge line(s) loaded; OrderStops: '
                     + CAST(@StopCount AS varchar(20)) + ' stop(s) loaded.';
        EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'OrdersReporting refresh';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();

        EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;

        THROW;  -- re-raise so the SQL Agent job step/job itself reports failure
    END CATCH
END
GO

-- The Agent job runs as reporting_svc, which doesn't own this proc.
GRANT EXECUTE ON dbo.usp_RefreshOrdersReporting TO [reporting_svc];
GO
