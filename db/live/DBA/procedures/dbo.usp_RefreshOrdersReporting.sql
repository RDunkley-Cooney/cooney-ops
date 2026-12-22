CREATE PROCEDURE dbo.usp_RefreshOrdersReporting
    @Mode       varchar(10)    = 'Full',   -- 'Full' (truncate + reload) or 'Quick' (live orders only)
    @QuickDays  int            = 7,        -- Quick: also orders delivered / invoiced in the last N days
    @Msg        nvarchar(1000) = NULL OUTPUT   -- Quick: one-line result for usp_RefreshOrdersQuick
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @StageMsg varchar(400);
    DECLARE @Quick bit = CASE WHEN @Mode = 'Quick' THEN 1 ELSE 0 END;
    DECLARE @Sql nvarchar(max), @QOrd nvarchar(max) = N'', @QLeg nvarchar(max) = N'';
    DECLARE @QRemote nvarchar(2000), @QMin int, @QCount int = 0, @QList nvarchar(max), @Ago nvarchar(10) = CAST(@QuickDays AS nvarchar(10));
    DECLARE @Lock int, @LockWait int = CASE WHEN @Mode = 'Quick' THEN 0 ELSE 1800000 END;  -- quick never waits; full waits up to 30 min

    DECLARE @StartTime  datetime2 = SYSDATETIME();
    DECLARE @RowCount   int;
    DECLARE @AccCount   int;
    DECLARE @SCount     int;
    DECLARE @AudCount   int = 0;
    DECLARE @AudList    nvarchar(max);
    DECLARE @Collapsed  int;
    DECLARE @SUnlinked  int;
    DECLARE @SNoParent  int;
    DECLARE @StopCount  int;
    DECLARE @ErrorMsg   nvarchar(max);
    DECLARE @TaskNumber int = CASE WHEN @Mode = 'Quick' THEN 26 ELSE 17 END;   -- 17 full (script 27), 26 quick (script 08)
    DECLARE @TaskMsg    nvarchar(4000);

    -- One refresh at a time (full / quick, orders / legs share the lock). A quick
    -- run skips when a full one is busy; a full run waits for a quick one.
    EXEC @Lock = sp_getapplock @Resource = N'DBA.OrdersRefresh', @LockMode = 'Exclusive',
                               @LockOwner = 'Session', @LockTimeout = @LockWait;
    IF @Lock < 0
    BEGIN
        SET @Msg = N'Orders: skipped, another refresh was running.';
        IF @Quick = 0
            EXEC dbo.usp_TaskLog 17, 'WARNING', N'OrdersReporting full refresh skipped: another refresh held the lock for 30 minutes.';
        RETURN;
    END

    IF @Quick = 0
        EXEC dbo.usp_TaskLogStart @TaskNumber, 'OrdersReporting refresh';

    BEGIN TRY
        -- Quick: 1) one small query to TMW for the order numbers still moving: not
        -- finished, not transferred to invoicing (PND / AVL), delivered / invoiced in
        -- the last @QuickDays days, or changed since the start of yesterday (order,
        -- invoice or stop last_updatedate). 2) the pulls below then filter on the
        -- order number only, which TMW can seek: "from order @QMin up" plus up to
        -- 50 older ones by number (keeps the OPENQUERY text under 8,000 characters). (Filtering the pulls with the ORs directly made
        -- TMW work through every order: as slow as a full refresh.)
        IF @Quick = 1
        BEGIN
            SET @QRemote =
                  N'SELECT O.ord_hdrnumber FROM [Transit_Live].[dbo].[orderheader] AS O '
                + N'WHERE O.ord_revtype1 = ''CBS'' AND (O.ord_status NOT IN (''CMP'', ''CAN'') '
                + N'OR O.ord_invoicestatus IN (''PND'', ''AVL'') '
                + N'OR O.ord_completiondate >= DATEADD(day, -' + @Ago + N', GETDATE()) '
                + N'OR O.last_updatedate >= DATEADD(day, DATEDIFF(day, 0, GETDATE()) - 1, 0)) '
                + N'UNION SELECT H.ord_hdrnumber FROM [Transit_Live].[dbo].[invoiceheader] AS H '
                + N'WHERE H.ord_hdrnumber > 0 AND (H.ivh_billdate >= DATEADD(day, -' + @Ago + N', GETDATE()) '
                + N'OR H.last_updatedate >= DATEADD(day, DATEDIFF(day, 0, GETDATE()) - 1, 0)) '
                + N'UNION SELECT S.ord_hdrnumber FROM [Transit_Live].[dbo].[stops] AS S '
                + N'WHERE S.ord_hdrnumber > 0 AND S.last_updatedate >= DATEADD(day, DATEDIFF(day, 0, GETDATE()) - 1, 0)';

            IF OBJECT_ID('tempdb..#QOrders') IS NOT NULL DROP TABLE #QOrders;
            CREATE TABLE #QOrders (ord_hdrnumber int NOT NULL PRIMARY KEY);
            SET @Sql = N'INSERT INTO #QOrders (ord_hdrnumber) SELECT DISTINCT ord_hdrnumber FROM OPENQUERY(SRVSQL_Reporting, '''
                     + REPLACE(@QRemote, N'''', N'''''') + N''') WHERE ord_hdrnumber IS NOT NULL';
            EXEC sp_executesql @Sql;

            SELECT @QCount = COUNT(*) FROM #QOrders;
            IF @QCount > 50
                SELECT @QMin = ord_hdrnumber
                FROM (SELECT ord_hdrnumber, ROW_NUMBER() OVER (ORDER BY ord_hdrnumber) AS rn FROM #QOrders) AS X
                WHERE rn = 51;
            SET @QList = STUFF((SELECT N', ' + CAST(ord_hdrnumber AS nvarchar(12))
                                FROM #QOrders
                                WHERE @QMin IS NULL OR ord_hdrnumber < @QMin
                                ORDER BY ord_hdrnumber
                                FOR XML PATH('')), 1, 2, N'');
            SET @QOrd = N' AND (' + CASE WHEN @QMin IS NOT NULL
                                        THEN N'[Order Header Number] >= ' + CAST(@QMin AS nvarchar(12)) + N' OR ' ELSE N'' END
                      + N'[Order Header Number] IN (' + ISNULL(@QList, N'0') + N'))';
            SET @QLeg = REPLACE(@QOrd, N'[Order Header Number]', N'ord_hdrnumber');
        END

        IF OBJECT_ID('tempdb..#Stage') IS NOT NULL DROP TABLE #Stage;

        -- 1. Pull from SRVSQL into #Stage (outside the transaction).
            -- empty copy of only the loaded columns (not [Refreshed At] etc., whose defaults SELECT INTO drops)
            SELECT TOP 0 [Bill To ID], [Bill To], [Order Number], [Order Status], [Invoice Status], [Order Stage], [Delivery Date Only], [Delivery Month Only], [Year], [Shipper ID], [Shipper], [Shipper City], [Shipper Street Address], [Shipper Postal], [Shipper Province], [Consignee ID], [Consignee], [Consignee City], [Consignee Street Address], [Consignee Postal], [Consignee Province], [Billed Miles], [Currency], [Line Haul Revenue], [Total Weight], [Fuel Surcharge], [Total Revenue Tax Out], [Accessorial Revenue Tax Out], [Sales Tax], [CommodityCode], [CommodityDescription], [Trailer], [Pickup Tractor], [Pickup DriverID], [Pickup DriverName], [Pickup Drv_Type], [Delivery Tractor], [Delivery DriverID], [Delivery DriverName], [Delivery Drv_Type], [Pickup Appt Earliest], [Pickup Appt Latest], [Pickup Arrival], [Pickup Departure], [Pickup Minutes Late], [Delivery Appt Earliest], [Delivery Appt Latest], [Delivery Arrival], [Delivery Departure], [Delivery Minutes Late], [Stop Count], [Shipper Lat], [Shipper Long], [Shipper Times Verified], [Shipper LatLong Locked], [Consignee Lat], [Consignee Long], [Consignee Times Verified], [Consignee LatLong Locked], [BOL Number], [Pickup Number]
            INTO #Stage FROM dbo.OrdersReporting;
            ALTER TABLE #Stage ADD [InvHdr] int NULL;

            SET @Sql = N'INSERT INTO #Stage ([Bill To ID], [Bill To], [Order Number], [Order Status], [Invoice Status], [Order Stage], [InvHdr], [Delivery Date Only], [Delivery Month Only], [Year], [Shipper ID], [Shipper], [Shipper City], [Shipper Street Address], [Shipper Postal], [Shipper Province], [Consignee ID], [Consignee], [Consignee City], [Consignee Street Address], [Consignee Postal], [Consignee Province], [Billed Miles], [Currency], [Line Haul Revenue], [Total Weight], [Fuel Surcharge], [Total Revenue Tax Out], [Accessorial Revenue Tax Out], [Sales Tax], [CommodityCode], [CommodityDescription], [Trailer], [Pickup Tractor], [Pickup DriverID], [Pickup DriverName], [Pickup Drv_Type], [Delivery Tractor], [Delivery DriverID], [Delivery DriverName], [Delivery Drv_Type], [Pickup Appt Earliest], [Pickup Appt Latest], [Pickup Arrival], [Pickup Departure], [Pickup Minutes Late], [Delivery Appt Earliest], [Delivery Appt Latest], [Delivery Arrival], [Delivery Departure], [Delivery Minutes Late], [Stop Count], [Shipper Lat], [Shipper Long], [Shipper Times Verified], [Shipper LatLong Locked], [Consignee Lat], [Consignee Long], [Consignee Times Verified], [Consignee LatLong Locked])
SELECT
                COALESCE(BM.NewBillToID, R.RawBillToID)             AS [Bill To ID],
                COALESCE(BM.NewBillTo,   R.RawBillTo)               AS [Bill To],
                R.[Order Number],
                CAST(RTRIM(R.OrdStatus) AS varchar(6))              AS [Order Status],
                CAST(RTRIM(R.OrdInvStatus) AS varchar(6))           AS [Invoice Status],
                CAST(CASE WHEN RTRIM(R.OrdStatus) = ''CAN'' THEN ''Cancelled''
                          -- In Yard: the first leg (nothing planned) or the delivery leg (loaded, dropped in
                          -- the yard) is not started and sits at the TMW 23:59 placeholder
                          WHEN RTRIM(R.OrdStatus) <> ''CMP''
                           AND (   (ISNULL(RTRIM(R.FirstLegStatus), '''') NOT IN (''STD'', ''CMP'')
                                    AND (CONVERT(char(5), R.FirstLegStart, 108) = ''23:59'' OR CONVERT(char(5), R.FirstLegEnd, 108) = ''23:59''))
                                OR (ISNULL(RTRIM(R.LastLegStatus), '''') NOT IN (''STD'', ''CMP'')
                                    AND (CONVERT(char(5), R.LastLegStart, 108) = ''23:59'' OR CONVERT(char(5), R.LastLegEnd, 108) = ''23:59'')))
                               THEN ''In Yard''
                          WHEN RTRIM(R.OrdStatus) <> ''CMP'' THEN ''Open''
                          WHEN RTRIM(R.OrdInvStatus) = ''PPD'' THEN ''Transferred''
                          WHEN RTRIM(R.OrdInvStatus) = ''XIN'' THEN ''No invoice''
                          ELSE ''Completed'' END AS varchar(12))     AS [Order Stage],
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
            FROM OPENQUERY(SRVSQL_Reporting,
            ''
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
                O.ord_status         AS OrdStatus,
                O.ord_invoicestatus  AS OrdInvStatus,
                O.cmd_code           AS CommodityCode,
                O.ord_description    AS CommodityDescription,
                -- Single trailer (pickup and delivery are always the same); take
                -- the trailer on the delivery leg, else the one on the pickup leg.
                -- NOTE: no apostrophes in comments here -- this whole block is a
                -- quoted string, and a stray one ends it early.
                COALESCE(LD.lgh_primary_trailer, LP.lgh_primary_trailer) AS Trailer,
                LP.lgh_startdate         AS FirstLegStart,
                LP.lgh_enddate           AS FirstLegEnd,
                LP.lgh_outstatus         AS FirstLegStatus,
                LD.lgh_startdate         AS LastLegStart,
                LD.lgh_enddate           AS LastLegEnd,
                LD.lgh_outstatus         AS LastLegStatus,
                LP.lgh_tractor           AS PickupTractor,
                LP.lgh_driver1           AS PickupDriverID,
                LTRIM(RTRIM(ISNULL(DP.mpp_firstname, '''''''') + '''' '''' + ISNULL(DP.mpp_lastname, ''''''''))) AS PickupDriverName,
                DP.mpp_type1             AS PickupDrvType,
                LD.lgh_tractor           AS DeliveryTractor,
                LD.lgh_driver1           AS DeliveryDriverID,
                LTRIM(RTRIM(ISNULL(DD.mpp_firstname, '''''''') + '''' '''' + ISNULL(DD.mpp_lastname, ''''''''))) AS DeliveryDriverName,
                DD.mpp_type1             AS DeliveryDrvType
            FROM (
                SELECT * FROM [Transit_Live].[dbo].[vTTSTMW_OrderandInvoiceInformation_Custom]
                WHERE
                    [Delivery Date Only] >= ''''20250101''''
                    AND [Order Status] <> ''''MST''''
                    -- every status since 2026-10-30 (was CMP only); MST = master order templates
                    AND [RevType1] = ''''CBS''''
                    AND [Order Header Number] > 0
                    /*QUICK_ORD*/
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
                SELECT ord_hdrnumber, lgh_tractor, lgh_primary_trailer, lgh_driver1, lgh_startdate, lgh_enddate, lgh_outstatus,
                       ROW_NUMBER() OVER (PARTITION BY ord_hdrnumber
                                          ORDER BY lgh_startdate ASC, lgh_number ASC) AS rn
                FROM [Transit_Live].[dbo].[legheader]
                WHERE 1 = 1 /*QUICK_LEG*/
            ) AS LP ON LP.ord_hdrnumber = O.ord_hdrnumber AND LP.rn = 1
            LEFT JOIN [Transit_Live].[dbo].[manpowerprofile] AS DP
                ON DP.mpp_id = LP.lgh_driver1
            LEFT JOIN (
                SELECT ord_hdrnumber, lgh_tractor, lgh_primary_trailer, lgh_driver1, lgh_startdate, lgh_enddate, lgh_outstatus,
                       ROW_NUMBER() OVER (PARTITION BY ord_hdrnumber
                                          ORDER BY lgh_enddate DESC, lgh_number DESC) AS rn
                FROM [Transit_Live].[dbo].[legheader]
                WHERE 1 = 1 /*QUICK_LEG*/
            ) AS LD ON LD.ord_hdrnumber = O.ord_hdrnumber AND LD.rn = 1
            LEFT JOIN [Transit_Live].[dbo].[manpowerprofile] AS DD
                ON DD.mpp_id = LD.lgh_driver1
            '') AS R
            LEFT JOIN dbo.ShipperMap   SM ON SM.OldShipperID   = R.RawShipperID
            LEFT JOIN dbo.ConsigneeMap CM ON CM.OldConsigneeID = R.RawConsigneeID
            LEFT JOIN dbo.BillToMap    BM ON BM.OldBillToID    = R.RawBillToID;';
            SET @Sql = REPLACE(REPLACE(@Sql, N'/*QUICK_ORD*/', @QOrd), N'/*QUICK_LEG*/', @QLeg);
            EXEC sp_executesql @Sql;

        SELECT @RowCount = COUNT(*) FROM #Stage;

        SET @TaskMsg = 'OrdersReporting: ' + CAST(@RowCount AS varchar(20)) + ' invoice row(s) read from SRVSQL.';
        IF @Quick = 0 EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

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
        -- counts by stage, e.g. "130 Open, 380 Completed, 690 Transferred, 77 Cancelled"
        -- (FOR XML PATH: adding rows onto a variable with ORDER BY keeps only one row)
        SET @StageMsg = STUFF((
            SELECT ', ' + CAST(COUNT(*) AS varchar(20)) + ' ' + ISNULL([Order Stage], '?')
            FROM #Stage
            GROUP BY [Order Stage]
            ORDER BY CASE [Order Stage] WHEN 'In Yard' THEN 0 WHEN 'Open' THEN 1 WHEN 'Completed' THEN 2 WHEN 'Transferred' THEN 3
                                        WHEN 'No invoice' THEN 4 ELSE 5 END
            FOR XML PATH('')), 1, 2, '');
        SET @TaskMsg = 'OrdersReporting: ' + CAST(@RowCount AS varchar(20)) + ' order(s) after combining '
                     + CAST(@Collapsed AS varchar(20)) + ' extra invoice row(s) (credits / rebills). By stage: '
                     + ISNULL(@StageMsg, 'none') + '.';
        IF @Quick = 0 EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

        -- 1b. Charge lines for the same orders into #Acc (outside the transaction).
        --     Invoiced lines when the order has an invoice, otherwise the lines
        --     entered on the order. LI lines only, 0.00 lines left out.
        IF OBJECT_ID('tempdb..#Acc') IS NOT NULL DROP TABLE #Acc;

        SELECT TOP 0 [Line ID], [Order Number], [Invoice Number], [Invoice Type], [Invoice Status], [Bill Date], [Line Seq], [Charge Code], [Charge Description], [Category], [Quantity], [Rate], [Amount], [Currency], [Source Invoice], [Link Method], [Bill To ID], [Bill To], [Remarks], [Unit], [Scope]
        INTO #Acc FROM dbo.OrderAccessorials;

        SET @Sql = N'INSERT INTO #Acc ([Line ID], [Order Number], [Invoice Number], [Invoice Type], [Invoice Status], [Bill Date], [Line Seq], [Charge Code], [Charge Description], [Category], [Quantity], [Rate], [Amount], [Currency], [Source Invoice], [Link Method], [Bill To ID], [Bill To], [Remarks], [Unit], [Scope])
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
                WHEN A.cht_itemcode IN (''GST'', ''HST'', ''PST'', ''QST'')
                  OR A.cht_itemcode LIKE ''TAX%''                 THEN ''Tax''
                WHEN A.cht_itemcode LIKE ''FUEL%''                THEN ''Fuel''
                WHEN A.cht_itemcode = ''MIN''                     THEN ''Minimum''
                WHEN A.cht_itemcode IN (''LH'', ''LHF'', ''LHC'', ''LHD'', ''LHW'',
                                        ''METTON'', ''HOUR'', ''FRT-HR'', ''FRT-TR'')
                                                                THEN ''Line Haul''
                ELSE ''Accessorial''
            END                                                 AS [Category],
            A.ivd_quantity                                      AS [Quantity],
            A.ivd_rate                                          AS [Rate],
            A.ivd_charge                                        AS [Amount],
            A.ivh_currency                                      AS [Currency],
            CAST(NULL AS varchar(20))                           AS [Source Invoice],
            CAST(''Order'' AS varchar(10))                        AS [Link Method],
            CAST(COALESCE(BM.NewBillToID, RTRIM(A.ivh_billto)) AS varchar(20))  AS [Bill To ID],
            CAST(COALESCE(BM.NewBillTo,   RTRIM(A.BillToName)) AS varchar(100)) AS [Bill To],
            CAST(NULLIF(RTRIM(A.ivh_remark), '''') AS varchar(254))            AS [Remarks],
            CAST(NULLIF(RTRIM(A.ivd_unit), '''') AS varchar(6))                AS [Unit],
            CAST(''Orders'' AS varchar(10))                                     AS [Scope]
        FROM OPENQUERY(SRVSQL_Reporting,
        ''
        SELECT D.ivd_number, D.ord_hdrnumber, D.ivd_sequence, D.cht_itemcode,
               C.cht_description, D.ivd_quantity, D.ivd_rate, D.ivd_charge, D.ivd_unit,
               H.ivh_invoicenumber, H.ivh_definition, H.ivh_invoicestatus,
               H.ivh_billdate, H.ivh_currency, H.ivh_remark,
               H.ivh_billto, BT.cmp_name AS BillToName
        FROM [Transit_Live].[dbo].[invoicedetail] AS D
        LEFT JOIN [Transit_Live].[dbo].[invoiceheader] AS H
            ON H.ivh_hdrnumber = D.ivh_hdrnumber
        LEFT JOIN [Transit_Live].[dbo].[company] AS BT
            ON BT.cmp_id = H.ivh_billto
        LEFT JOIN [Transit_Live].[dbo].[chargetype] AS C
            ON C.cht_itemcode = D.cht_itemcode
        WHERE D.ord_hdrnumber > 0
          AND D.ivd_type = ''''LI''''
          AND D.ivd_charge <> 0
          AND D.ord_hdrnumber IN (
                SELECT [Order Header Number]
                FROM [Transit_Live].[dbo].[vTTSTMW_OrderandInvoiceInformation_Custom]
                WHERE [Delivery Date Only] >= ''''20250101''''
                  AND [Order Status] <> ''''MST''''
                  AND [RevType1] = ''''CBS''''
                  AND [Order Header Number] > 0 /*QUICK_ORD*/)
          AND (   ISNULL(D.ivh_hdrnumber, 0) > 0
               OR NOT EXISTS (SELECT 1
                              FROM [Transit_Live].[dbo].[invoicedetail] AS X
                              WHERE X.ord_hdrnumber = D.ord_hdrnumber
                                AND ISNULL(X.ivh_hdrnumber, 0) > 0))
        '') AS A
        LEFT JOIN dbo.BillToMap BM ON BM.OldBillToID = RTRIM(A.ivh_billto);';
        SET @Sql = REPLACE(@Sql, N'/*QUICK_ORD*/', @QOrd);
        EXEC sp_executesql @Sql;

        SELECT @AccCount = COUNT(*) FROM #Acc;
        SET @TaskMsg = 'OrderAccessorials: ' + CAST(@AccCount AS varchar(20)) + ' charge line(s) read from SRVSQL.';
        IF @Quick = 0 EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

        -- 1c. S invoices: MISC invoices with no order (the view lists them as order 0).
        --     Parent order = number after the LAST # in the remark (ORIG PRO# 790917),
        --     else an order invoice with the same BL# (ivh_ref_number). Either match
        --     must have the same bill-to. Unlinked lines are kept under the S number,
        --     so they join to nothing in OrdersReporting but stay visible.
        IF @Quick = 0      -- quick mode leaves the S lines as they are until the next full refresh
        BEGIN
        INSERT INTO #Acc
            ([Line ID], [Order Number], [Invoice Number], [Invoice Type], [Invoice Status],
             [Bill Date], [Line Seq], [Charge Code], [Charge Description], [Category],
             [Quantity], [Rate], [Amount], [Currency], [Source Invoice], [Link Method],
             [Bill To ID], [Bill To], [Remarks], [Unit], [Scope])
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
            COALESCE(BM.NewBillTo,   RTRIM(Q.BillToName)),
            CAST(NULLIF(RTRIM(Q.ivh_remark), '') AS varchar(254)),
            CAST(NULLIF(RTRIM(Q.ivd_unit), '') AS varchar(6)),
            'Orders'
        FROM OPENQUERY(SRVSQL_Reporting,
        '
        SELECT D.ivd_number, D.ivd_sequence, D.cht_itemcode, C.cht_description,
               D.ivd_quantity, D.ivd_rate, D.ivd_charge, D.ivd_unit,
               S.ivh_invoicenumber, S.ivh_definition, S.ivh_invoicestatus,
               S.ivh_billdate, S.ivh_currency, S.ivh_remark,
               S.ivh_billto, BT.cmp_name AS BillToName,
               PO.ord_hdrnumber AS ProParent,
               BL.ord_hdrnumber AS BLParent
        FROM (
            SELECT H.ivh_hdrnumber, H.ivh_invoicenumber, H.ivh_definition, H.ivh_invoicestatus,
                   H.ivh_billdate, H.ivh_currency, H.ivh_billto, H.ivh_ref_number, H.ivh_remark,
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
        END
        ELSE SET @SCount = 0;

        -- Lines on an order in OrdersReporting (order lines and linked S lines)
        -- take that order row's Bill To ID / Bill To, so the spelling matches
        -- OrdersReporting exactly (also covers lines not invoiced yet). Unlinked
        -- S lines keep their own invoice bill-to (BillToMap applied).
        UPDATE A
        SET [Bill To ID] = S.[Bill To ID],
            [Bill To]    = S.[Bill To]
        FROM #Acc A
        JOIN #Stage S ON S.[Order Number] = A.[Order Number];

        -- Linked S lines whose parent is not in OrdersReporting (not CBS / before 2025)
        SELECT @SNoParent = COUNT(*)
        FROM #Acc A
        WHERE A.[Link Method] IN ('PRO#', 'BL#')
          AND NOT EXISTS (SELECT 1 FROM #Stage S WHERE S.[Order Number] = A.[Order Number]);

        SELECT @SUnlinked = COUNT(*) FROM #Acc WHERE [Link Method] = 'Unlinked';

        SET @TaskMsg = 'OrderAccessorials: ' + CAST(@SCount AS varchar(20)) + ' S-invoice line(s) read; '
                     + CAST(@SUnlinked AS varchar(20)) + ' unlinked, '
                     + CAST(@SNoParent AS varchar(20)) + ' linked to an order not in OrdersReporting.';
        IF @Quick = 0 EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

        -- 1c2. Contract Audit (2026-12-09): the Customer Rates bill-tos' invoiced charge
        --      lines on orders outside the Orders scope (Scope = 'Audit'). The bill-to list
        --      is RateCustomer.TMWCode plus the old TMW IDs that BillToMap renames to one of
        --      them, put into the remote query text. Lines already in #Acc are skipped.
        --      Full refresh only (like the S lines).
        IF @Quick = 0 AND OBJECT_ID('dbo.RateCustomer', 'U') IS NOT NULL AND COL_LENGTH('dbo.RateCustomer', 'TMWCode') IS NOT NULL
        BEGIN
            IF OBJECT_ID('tempdb..#AudCode') IS NOT NULL DROP TABLE #AudCode;
            CREATE TABLE #AudCode (Code varchar(20) COLLATE DATABASE_DEFAULT NOT NULL PRIMARY KEY);
            EXEC (N'INSERT INTO #AudCode (Code)
                    SELECT DISTINCT C FROM (
                        SELECT CAST(LTRIM(RTRIM(TMWCode)) AS varchar(20)) AS C FROM dbo.RateCustomer WHERE LTRIM(RTRIM(ISNULL(TMWCode, ''''))) <> ''''
                        UNION
                        SELECT CAST(LTRIM(RTRIM(B.OldBillToID)) AS varchar(20)) FROM dbo.BillToMap B
                        JOIN dbo.RateCustomer R ON LTRIM(RTRIM(R.TMWCode)) = LTRIM(RTRIM(B.NewBillToID))
                    ) X WHERE C <> '''' AND CHARINDEX('''''''', C) = 0;');
            -- each code as ''CODE'' inside the remote query string
            SET @AudList = STUFF((SELECT N', ''''' + Code + N'''''' FROM #AudCode ORDER BY Code FOR XML PATH(''), TYPE).value('.', 'nvarchar(max)'), 1, 2, N'');

            IF @AudList IS NOT NULL
            BEGIN
                IF OBJECT_ID('tempdb..#Aud') IS NOT NULL DROP TABLE #Aud;
                SELECT TOP 0 * INTO #Aud FROM #Acc;

                SET @Sql = N'INSERT INTO #Aud ([Line ID], [Order Number], [Invoice Number], [Invoice Type], [Invoice Status], [Bill Date], [Line Seq], [Charge Code], [Charge Description], [Category], [Quantity], [Rate], [Amount], [Currency], [Source Invoice], [Link Method], [Bill To ID], [Bill To], [Remarks], [Unit], [Scope])
SELECT
            A.ivd_number, CAST(A.ord_hdrnumber AS varchar(20)), RTRIM(A.ivh_invoicenumber), A.ivh_definition, A.ivh_invoicestatus,
            CAST(A.ivh_billdate AS date), A.ivd_sequence, RTRIM(A.cht_itemcode), RTRIM(A.cht_description),
            CASE
                WHEN A.cht_itemcode IN (''GST'', ''HST'', ''PST'', ''QST'')
                  OR A.cht_itemcode LIKE ''TAX%''                 THEN ''Tax''
                WHEN A.cht_itemcode LIKE ''FUEL%''                THEN ''Fuel''
                WHEN A.cht_itemcode = ''MIN''                     THEN ''Minimum''
                WHEN A.cht_itemcode IN (''LH'', ''LHF'', ''LHC'', ''LHD'', ''LHW'',
                                        ''METTON'', ''HOUR'', ''FRT-HR'', ''FRT-TR'')
                                                                THEN ''Line Haul''
                ELSE ''Accessorial''
            END,
            A.ivd_quantity, A.ivd_rate, A.ivd_charge, A.ivh_currency,
            CAST(NULL AS varchar(20)), CAST(''Order'' AS varchar(10)),
            CAST(COALESCE(BM.NewBillToID, RTRIM(A.ivh_billto)) AS varchar(20)),
            CAST(COALESCE(BM.NewBillTo,   RTRIM(A.BillToName)) AS varchar(100)),
            CAST(NULLIF(RTRIM(A.ivh_remark), '''') AS varchar(254)),
            CAST(NULLIF(RTRIM(A.ivd_unit), '''') AS varchar(6)),
            CAST(''Audit'' AS varchar(10))
        FROM OPENQUERY(SRVSQL_Reporting,
        ''
        SELECT D.ivd_number, D.ord_hdrnumber, D.ivd_sequence, D.cht_itemcode,
               C.cht_description, D.ivd_quantity, D.ivd_rate, D.ivd_charge, D.ivd_unit,
               H.ivh_invoicenumber, H.ivh_definition, H.ivh_invoicestatus,
               H.ivh_billdate, H.ivh_currency, H.ivh_remark,
               H.ivh_billto, BT.cmp_name AS BillToName
        FROM [Transit_Live].[dbo].[invoiceheader] AS H
        JOIN [Transit_Live].[dbo].[invoicedetail] AS D
            ON D.ivh_hdrnumber = H.ivh_hdrnumber
        LEFT JOIN [Transit_Live].[dbo].[company] AS BT
            ON BT.cmp_id = H.ivh_billto
        LEFT JOIN [Transit_Live].[dbo].[chargetype] AS C
            ON C.cht_itemcode = D.cht_itemcode
        WHERE H.ivh_billto IN (/*AUDIT_BILLTO*/)
          AND H.ivh_billdate >= ''''20250101''''
          AND D.ord_hdrnumber > 0
          AND D.ivd_type = ''''LI''''
          AND D.ivd_charge <> 0
        '') AS A
        LEFT JOIN dbo.BillToMap BM ON BM.OldBillToID = RTRIM(A.ivh_billto);';
                SET @Sql = REPLACE(@Sql, N'/*AUDIT_BILLTO*/', @AudList);
                EXEC sp_executesql @Sql;

                DELETE U FROM #Aud U WHERE EXISTS (SELECT 1 FROM #Acc A WHERE A.[Line ID] = U.[Line ID]);
                INSERT INTO #Acc SELECT * FROM #Aud;
                SET @AudCount = @@ROWCOUNT;
            END

            SET @TaskMsg = 'OrderAccessorials: ' + CAST(@AudCount AS varchar(20)) + ' Contract Audit line(s) added (Customer Rates bill-tos, orders outside the Orders scope; '
                         + CAST((SELECT COUNT(*) FROM #AudCode) AS varchar(10)) + ' bill-to code(s)).';
            EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        END

        -- 1d. Stops (pickups / deliveries) for the same orders into #Stops, then the
        --     first pickup and final delivery onto each #Stage order row.
        --     TMW marks "no appointment" as earliest 1950-01-01 / latest 2049-12-31:
        --     treated as blank. Minutes Late = arrival minus the latest appointment
        --     time (negative = early / inside the window), only for stops TMW marks
        --     done (DNE); before that the arrival/departure are TMW's planned times.
        IF OBJECT_ID('tempdb..#Stops') IS NOT NULL DROP TABLE #Stops;

        SELECT TOP 0 [Stop Number], [Order Number], [Stop Seq], [Stop Type], [Event], [Stop Status], [Company ID], [Company], [Province], [Postal], [Appt Earliest], [Appt Latest], [Original Appt], [Arrival], [Departure], [Arrival Confirmed], [Departure Confirmed], [Minutes On Site], [Minutes Late], [On Time], [Reason Late], [Trailer], [Weight], [Leg Number], [Lat], [Long], [Times Verified], [LatLong Locked]
        INTO #Stops FROM dbo.OrderStops;

        SET @Sql = N'INSERT INTO #Stops ([Stop Number], [Order Number], [Stop Seq], [Stop Type], [Event], [Stop Status], [Company ID], [Company], [Province], [Postal], [Appt Earliest], [Appt Latest], [Original Appt], [Arrival], [Departure], [Arrival Confirmed], [Departure Confirmed], [Minutes On Site], [Minutes Late], [On Time], [Reason Late], [Trailer], [Weight], [Leg Number], [Lat], [Long], [Times Verified], [LatLong Locked])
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
            CASE WHEN Q.stp_arr_confirmed = ''Y'' THEN 1 ELSE 0 END AS [Arrival Confirmed],
            CASE WHEN Q.stp_dep_confirmed = ''Y'' THEN 1 ELSE 0 END AS [Departure Confirmed],
            CASE WHEN D.Done = 1 AND Q.stp_departuredate IS NOT NULL
                 THEN DATEDIFF(minute, Q.stp_arrivaldate, Q.stp_departuredate) END AS [Minutes On Site],
            CASE WHEN D.Done = 1 AND A.ApptLatest IS NOT NULL
                 THEN DATEDIFF(minute, A.ApptLatest, Q.stp_arrivaldate) END       AS [Minutes Late],
            CASE WHEN D.Done = 1 AND A.ApptLatest IS NOT NULL
                 THEN CASE WHEN Q.stp_arrivaldate <= A.ApptLatest THEN 1 ELSE 0 END END AS [On Time],
            CAST(NULLIF(NULLIF(RTRIM(Q.stp_reasonlate), ''UNK''), '''') AS varchar(20)) AS [Reason Late],
            CAST(NULLIF(NULLIF(RTRIM(Q.trl_id), ''UNKNOWN''), '''') AS varchar(20))     AS [Trailer],
            CAST(Q.stp_weight AS decimal(12, 2))                AS [Weight],
            Q.lgh_number                                        AS [Leg Number],
            CAST(NULLIF(Q.cmp_latseconds, 0) / 3600.0 AS decimal(9, 6))    AS [Lat],
            CAST(-NULLIF(Q.cmp_longseconds, 0) / 3600.0 AS decimal(10, 6)) AS [Long],
            CASE WHEN Q.cmp_latlongverifications = -1 THEN NULL ELSE Q.cmp_latlongverifications END AS [Times Verified],
            CAST(CASE WHEN Q.cmp_latlongverifications = -1 THEN 1
                      WHEN Q.cmp_latlongverifications IS NULL THEN NULL ELSE 0 END AS bit) AS [LatLong Locked]
        FROM OPENQUERY(SRVSQL_Reporting,
        ''
        SELECT S.stp_number, S.ord_hdrnumber, S.stp_sequence, S.stp_type, S.stp_event, S.stp_status,
               S.cmp_id, S.cmp_name, S.stp_state, S.stp_zipcode,
               S.stp_schdtearliest, S.stp_schdtlatest, S.stp_origschdt,
               S.stp_arrivaldate, S.stp_departuredate, S.stp_arr_confirmed, S.stp_dep_confirmed,
               S.stp_reasonlate, S.trl_id, S.stp_weight, S.lgh_number,
               C.cmp_latseconds, C.cmp_longseconds, C.cmp_latlongverifications
        FROM [Transit_Live].[dbo].[stops] AS S
        LEFT JOIN [Transit_Live].[dbo].[company] AS C ON C.cmp_id = S.cmp_id
        WHERE S.stp_type IN (''''PUP'''', ''''DRP'''')
          AND S.ord_hdrnumber IN (
                SELECT [Order Header Number]
                FROM [Transit_Live].[dbo].[vTTSTMW_OrderandInvoiceInformation_Custom]
                WHERE [Delivery Date Only] >= ''''20250101''''
                  AND [Order Status] <> ''''MST''''
                  AND [RevType1] = ''''CBS''''
                  AND [Order Header Number] > 0 /*QUICK_ORD*/)
        '') AS Q
        CROSS APPLY (
            SELECT CASE WHEN Q.stp_schdtearliest < ''19600101'' OR Q.stp_schdtearliest >= ''20490101''
                        THEN NULL ELSE Q.stp_schdtearliest END AS ApptEarliest,
                   CASE WHEN Q.stp_schdtlatest   < ''19600101'' OR Q.stp_schdtlatest   >= ''20490101''
                        THEN NULL ELSE Q.stp_schdtlatest END   AS ApptLatest,
                   CASE WHEN Q.stp_origschdt     < ''19600101'' OR Q.stp_origschdt     >= ''20490101''
                        THEN NULL ELSE Q.stp_origschdt END     AS OrigAppt
        ) AS A
        CROSS APPLY (
            SELECT CASE WHEN RTRIM(Q.stp_status) = ''DNE'' AND Q.stp_arrivaldate IS NOT NULL THEN 1 ELSE 0 END AS Done
        ) AS D;';
        SET @Sql = REPLACE(@Sql, N'/*QUICK_ORD*/', @QOrd);
        EXEC sp_executesql @Sql;

        SELECT @StopCount = COUNT(*) FROM #Stops;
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
        IF @Quick = 0 EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;

        -- 1e. Reference numbers (2026-10-30): BOL (BL#) and pickup / PIN (PUPPIN, older
        --     PICUP#), from TMW referencenumber on the order header. Several of one type
        --     are joined with "; " in TMW sequence order.
        IF OBJECT_ID('tempdb..#Refs') IS NOT NULL DROP TABLE #Refs;
        CREATE TABLE #Refs (ord_hdrnumber int NOT NULL, ref_type varchar(6) COLLATE DATABASE_DEFAULT NOT NULL,
                            ref_number varchar(100) COLLATE DATABASE_DEFAULT NULL, ref_sequence int NULL);

        SET @Sql = N'INSERT INTO #Refs (ord_hdrnumber, ref_type, ref_number, ref_sequence)
SELECT Q.ord_hdrnumber, CAST(RTRIM(Q.ref_type) AS varchar(6)), CAST(LTRIM(RTRIM(Q.ref_number)) AS varchar(100)), Q.ref_sequence
FROM OPENQUERY(SRVSQL_Reporting,
''
SELECT R.ord_hdrnumber, R.ref_type, R.ref_number, R.ref_sequence
FROM [Transit_Live].[dbo].[referencenumber] AS R
WHERE R.ref_table = ''''orderheader''''
  AND R.ref_type IN (''''BL#'''', ''''PUPPIN'''', ''''PICUP#'''')
  AND R.ord_hdrnumber IN (SELECT ord_hdrnumber FROM [Transit_Live].[dbo].[orderheader]
                          WHERE ord_revtype1 = ''''CBS'''' AND ord_completiondate >= ''''20241201'''' /*QUICK_LEG*/)
'') AS Q
WHERE LTRIM(RTRIM(ISNULL(Q.ref_number, ''''))) <> ''''';
        SET @Sql = REPLACE(@Sql, N'/*QUICK_LEG*/', @QLeg);
        EXEC sp_executesql @Sql;

        UPDATE S
        SET [BOL Number] = LEFT(STUFF((SELECT '; ' + R.ref_number FROM #Refs AS R
                                       WHERE CAST(R.ord_hdrnumber AS varchar(20)) = LTRIM(RTRIM(S.[Order Number]))
                                         AND R.ref_type = 'BL#'
                                       ORDER BY R.ref_sequence
                                       FOR XML PATH(''), TYPE).value('.', 'varchar(400)'), 1, 2, ''), 100),
            [Pickup Number] = LEFT(STUFF((SELECT '; ' + R.ref_number FROM #Refs AS R
                                          WHERE CAST(R.ord_hdrnumber AS varchar(20)) = LTRIM(RTRIM(S.[Order Number]))
                                            AND R.ref_type IN ('PUPPIN', 'PICUP#')
                                          ORDER BY R.ref_sequence
                                          FOR XML PATH(''), TYPE).value('.', 'varchar(400)'), 1, 2, ''), 100)
        FROM #Stage AS S;

        -- 2. Nothing came back: keep yesterday's data.
        IF @RowCount = 0
        BEGIN
            SET @TaskMsg = 'OrdersReporting: source returned 0 rows - table left unchanged (previous data kept).';

            IF @Quick = 0
            BEGIN
                EXEC dbo.usp_TaskLog @TaskNumber, 'WARNING', @TaskMsg;
                EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'WARNING', @TaskMsg, 'OrdersReporting refresh';
            END
            SET @Msg = CASE WHEN @Quick = 1 THEN N'Orders: nothing to refresh (' + CAST(@QCount AS nvarchar(12)) + N' live).'
                            ELSE N'Orders: source returned 0 rows, nothing changed.' END;
            EXEC sp_releaseapplock @Resource = N'DBA.OrdersRefresh', @LockOwner = 'Session';
            RETURN;
        END

        -- 3. Swap in one transaction. Full: truncate + insert. Quick: delete the
        --    refreshed orders' rows, then insert them again (S lines kept).
        BEGIN TRANSACTION;

            IF @Quick = 0 TRUNCATE TABLE dbo.OrdersReporting;
            ELSE DELETE T FROM dbo.OrdersReporting AS T
                 WHERE EXISTS (SELECT 1 FROM #Stage AS S WHERE S.[Order Number] = T.[Order Number]);

            INSERT INTO dbo.OrdersReporting
            (
                [Bill To ID], [Bill To], [Order Number], [Order Status], [Invoice Status], [Order Stage],
                [Delivery Date Only], [Delivery Month Only], [Year],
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
                [Consignee Lat], [Consignee Long], [Consignee Times Verified], [Consignee LatLong Locked],
                [BOL Number], [Pickup Number]
            )
            SELECT
                [Bill To ID], [Bill To], [Order Number], [Order Status], [Invoice Status], [Order Stage],
                [Delivery Date Only], [Delivery Month Only], [Year],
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
                [Consignee Lat], [Consignee Long], [Consignee Times Verified], [Consignee LatLong Locked],
                [BOL Number], [Pickup Number]
            FROM #Stage;

            SET @RowCount = @@ROWCOUNT;

            -- Quick: also any row whose line comes in again (e.g. an Audit line whose order
            -- has now moved into the Orders scope), so the primary key can't clash.
            IF @Quick = 0 TRUNCATE TABLE dbo.OrderAccessorials;
            ELSE DELETE T FROM dbo.OrderAccessorials AS T
                 WHERE (T.[Link Method] = 'Order' AND T.[Scope] = 'Orders'
                        AND EXISTS (SELECT 1 FROM #Stage AS S WHERE S.[Order Number] = T.[Order Number]))
                    OR EXISTS (SELECT 1 FROM #Acc AS A WHERE A.[Line ID] = T.[Line ID]);

            INSERT INTO dbo.OrderAccessorials
            (
                [Line ID], [Order Number], [Invoice Number], [Invoice Type], [Invoice Status],
                [Bill Date], [Line Seq], [Charge Code], [Charge Description], [Category],
                [Quantity], [Rate], [Amount], [Currency], [Source Invoice], [Link Method],
                [Bill To ID], [Bill To], [Remarks], [Unit], [Scope]
            )
            SELECT
                [Line ID], [Order Number], [Invoice Number], [Invoice Type], [Invoice Status],
                [Bill Date], [Line Seq], [Charge Code], [Charge Description], [Category],
                [Quantity], [Rate], [Amount], [Currency], [Source Invoice], [Link Method],
                [Bill To ID], [Bill To], [Remarks], [Unit], [Scope]
            FROM #Acc;

            SET @AccCount = @@ROWCOUNT;

            IF @Quick = 0 TRUNCATE TABLE dbo.OrderStops;
            ELSE DELETE T FROM dbo.OrderStops AS T
                 WHERE EXISTS (SELECT 1 FROM #Stage AS S WHERE S.[Order Number] = T.[Order Number]);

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
                     + CAST(@AccCount AS varchar(20)) + ' charge line(s) loaded (' + CAST(@AudCount AS varchar(20)) + ' for the Contract Audit); OrderStops: '
                     + CAST(@StopCount AS varchar(20)) + ' stop(s) loaded.';
        IF @Quick = 0 EXEC dbo.usp_TaskLog @TaskNumber, 'INFO', @TaskMsg;
        IF @Quick = 0
            EXEC dbo.usp_TaskLogEnd @TaskNumber, @StartTime, 'OK', @TaskMsg, 'OrdersReporting refresh';
        SET @Msg = N'Orders: ' + CAST(@QCount AS nvarchar(20)) + N' live, ' + CAST(@RowCount AS nvarchar(20)) + N' refreshed (' + ISNULL(@StageMsg, N'none')
                 + N'), ' + CAST(@AccCount AS nvarchar(20)) + N' charge lines, ' + CAST(@StopCount AS nvarchar(20)) + N' stops.';
        EXEC sp_releaseapplock @Resource = N'DBA.OrdersRefresh', @LockOwner = 'Session';
    END TRY
    BEGIN CATCH
        IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;

        SET @ErrorMsg = ERROR_MESSAGE();

        IF APPLOCK_MODE('public', N'DBA.OrdersRefresh', 'Session') <> 'NoLock'
            EXEC sp_releaseapplock @Resource = N'DBA.OrdersRefresh', @LockOwner = 'Session';

        IF @Quick = 0
            EXEC dbo.usp_TaskLogFailed @TaskNumber, @StartTime, @ErrorMsg;
        ELSE
            EXEC dbo.usp_TaskLog @TaskNumber, 'ERROR', @ErrorMsg;

        THROW;  -- re-raise so the SQL Agent job step/job itself reports failure
    END CATCH
END
GO
