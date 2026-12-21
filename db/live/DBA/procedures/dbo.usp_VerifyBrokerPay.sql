CREATE PROCEDURE dbo.usp_VerifyBrokerPay
    @Unit           varchar(10),
    @PayPeriodEnd   date,
    @Tractor        varchar(20) = NULL,
    @PeriodDays     int = 14,
    @Tolerance      decimal(9, 2) = 0.05
AS
BEGIN
    SET NOCOUNT ON;

    DECLARE @SID int, @PeriodStart date;
    SELECT @SID = SettlementID FROM dbo.BrokerPaySettlement WHERE Unit = @Unit AND PayPeriodEnd = @PayPeriodEnd;
    IF @SID IS NULL
    BEGIN
        RAISERROR('No settlement for unit %s and that pay period end. Loaded periods for this unit are listed below.', 16, 1, @Unit);
        SELECT PayPeriodEnd, SourceFile, SheetName FROM dbo.BrokerPaySettlement WHERE Unit = @Unit ORDER BY PayPeriodEnd;
        RETURN;
    END
    SET @Tractor = ISNULL(@Tractor, @Unit + 'T');
    SET @PeriodStart = DATEADD(day, 1 - @PeriodDays, @PayPeriodEnd);

    -- 1. Settlement
    SELECT * FROM dbo.BrokerPaySettlement WHERE SettlementID = @SID;

    -- Totals used by the checks
    DECLARE @S TABLE (MilesLD decimal(12,2), MilesMT decimal(12,2), Cement decimal(12,2), Hourly decimal(12,2), Bonus decimal(12,2),
                      Weekend decimal(12,2), Other decimal(12,2), Earn decimal(12,2), Ded decimal(12,2), Net decimal(12,2),
                      YardCost decimal(12,2), RoadCost decimal(12,2), DEFCost decimal(12,2));
    INSERT INTO @S
    SELECT ISNULL(MilesLoadedPay,0), ISNULL(MilesEmptyPay,0), ISNULL(CementGross,0), ISNULL(HourlyPay,0), ISNULL(BonusPay,0),
           ISNULL(WeekendPay,0), ISNULL(OtherEarnings,0), TotalEarnings, ISNULL(Deductions,0), NetPay,
           FuelYardCost, FuelRoadCost, DEFCost
    FROM dbo.BrokerPaySettlement WHERE SettlementID = @SID;

    DECLARE @LineGross decimal(12,2), @LineHourly decimal(12,2), @LineBonus decimal(12,2), @LineWeekend decimal(12,2), @LineTotal decimal(12,2);
    SELECT @LineGross = ISNULL(SUM(Gross),0), @LineHourly = ISNULL(SUM(Hourly),0), @LineBonus = ISNULL(SUM(Bonus),0),
           @LineWeekend = ISNULL(SUM(Weekend),0), @LineTotal = ISNULL(SUM(Total),0)
    FROM dbo.BrokerPayLine WHERE SettlementID = @SID;

    DECLARE @DedItems decimal(12,2), @FuelDed decimal(12,2), @DEFDed decimal(12,2), @PayAdj decimal(12,2),
            @HstActual decimal(12,2), @HstExpected decimal(12,2), @Ins35 decimal(12,2);
    SELECT @DedItems = ISNULL(SUM(CASE WHEN ItemType = 'Deduction' THEN Total END), 0),
           @FuelDed  = SUM(CASE WHEN ItemType = 'Deduction' AND Category = 'Fuel' THEN Total END),
           @DEFDed   = SUM(CASE WHEN ItemType = 'Deduction' AND Category = 'DEF' THEN Total END),
           @PayAdj   = ISNULL(SUM(CASE WHEN ItemType = 'Earning' AND Category = 'Payroll Adjustment' THEN Total END), 0),
           @HstActual   = ISNULL(SUM(CASE WHEN ItemType = 'Deduction' AND ISNULL(HST, 0) <> 0 THEN HST END), 0),
           @HstExpected = ISNULL(SUM(CASE WHEN ItemType = 'Deduction' AND ISNULL(HST, 0) <> 0 THEN ROUND(Amount * 0.13, 2) END), 0),
           @Ins35    = SUM(CASE WHEN ItemType = 'Deduction' AND Item LIKE '%3.5%' THEN Amount END)
    FROM dbo.BrokerPayItem WHERE SettlementID = @SID;

    DECLARE @FuelBought decimal(12,2), @DEFBought decimal(12,2);
    SELECT @FuelBought = SUM(CASE WHEN FuelType = 'Diesel' THEN Total END),
           @DEFBought  = SUM(CASE WHEN FuelType = 'DEF' THEN Total END)
    FROM dbo.BrokerPayFuel WHERE SettlementID = @SID;

    DECLARE @NotInTMW int, @PaidTwice int, @OtherTractor int, @NotPaid int, @NotDone int;
    SELECT @NotInTMW     = SUM(CASE WHEN [Order Number] IS NOT NULL AND [In TMW] = 0 THEN 1 ELSE 0 END),
           @PaidTwice    = SUM(CASE WHEN [Check Status] = 'Paid more than once' THEN 1 ELSE 0 END),
           @OtherTractor = SUM(CASE WHEN [Check Status] = 'Different tractor' THEN 1 ELSE 0 END),
           @NotDone      = SUM(CASE WHEN [Check Status] IN ('Not completed', 'Cancelled in TMW') THEN 1 ELSE 0 END)
    FROM dbo.vBrokerPayLineCheck WHERE SettlementID = @SID;

    -- TMW orders on the tractor in the pay period (legs started in the period, or
    -- pickup / delivery tractor with a delivery date in it)
    IF OBJECT_ID('tempdb..#TmwOrders') IS NOT NULL DROP TABLE #TmwOrders;
    SELECT DISTINCT X.[Order Number]
    INTO #TmwOrders
    FROM (
        SELECT G.[Order Number] FROM dbo.OrderLegs G
        WHERE G.[Tractor] = @Tractor AND G.[Order Number] IS NOT NULL
          AND G.[Status] IN ('STD', 'CMP')                    -- driven legs only
          AND G.[Leg Start] >= @PeriodStart AND G.[Leg Start] < DATEADD(day, 1, @PayPeriodEnd)
        UNION
        SELECT R.[Order Number] FROM dbo.OrdersReporting R
        WHERE @Tractor IN (R.[Pickup Tractor], R.[Delivery Tractor])
          AND R.[Order Status] = 'CMP'                        -- completed orders only
          AND R.[Delivery Date Only] BETWEEN @PeriodStart AND @PayPeriodEnd
    ) AS X;
    SELECT @NotPaid = COUNT(*) FROM #TmwOrders T
    WHERE NOT EXISTS (SELECT 1 FROM dbo.BrokerPayLine L WHERE L.Unit = @Unit AND L.OrderNumber = T.[Order Number]);

    -- 2. Checks
    DECLARE @C TABLE (Seq int IDENTITY(1,1), [Check] varchar(100), Expected decimal(14,2), Actual decimal(14,2), Note varchar(200));
    INSERT INTO @C ([Check], Expected, Actual, Note)
    SELECT 'Payment lines Gross = Cement Gross',            Cement,  @LineGross,   NULL FROM @S UNION ALL
    SELECT 'Payment lines Hourly = Hourly pay',             Hourly,  @LineHourly,  NULL FROM @S UNION ALL
    SELECT 'Payment lines Bonus = Bonus pay',               Bonus,   @LineBonus,   NULL FROM @S UNION ALL
    SELECT 'Payment lines Weekend = Weekend pay',           Weekend, @LineWeekend, NULL FROM @S UNION ALL
    SELECT 'Total earnings = pay types + other earnings',   MilesLD + MilesMT + Cement + Hourly + Bonus + Weekend + Other, Earn,
           'mileage + cement + hourly + bonus + weekend + training / adjustments / company truck' FROM @S UNION ALL
    SELECT 'Deduction items = Deductions',                  Ded, @DedItems, NULL FROM @S UNION ALL
    SELECT 'Net pay = total earnings - deductions',         Earn - Ded, Net, NULL FROM @S UNION ALL
    SELECT 'HST on deductions = 13% of amount',             @HstExpected, @HstActual, 'items charged HST' UNION ALL
    SELECT 'Insurance 3.5% = 3.5% of gross + weekend + adjustments',
           ROUND(0.035 * (MilesLD + MilesMT + Cement + Hourly + Bonus + Weekend + @PayAdj), 2), @Ins35,
           CASE WHEN @Ins35 IS NULL THEN 'no Ins- 3.5% deduction on the sheet' END FROM @S UNION ALL
    SELECT 'Fuel deductions = fuel summary (yard + road)',  ISNULL(YardCost, 0) + ISNULL(RoadCost, 0), ISNULL(@FuelDed, 0), NULL FROM @S UNION ALL
    SELECT 'Fuel purchases listed = fuel summary',          ISNULL(YardCost, 0) + ISNULL(RoadCost, 0), ISNULL(@FuelBought, 0), 'a purchase missing from the sheet''s sum shows here' FROM @S UNION ALL
    SELECT 'DEF deduction = fuel summary DEF',              ISNULL(DEFCost, 0), ISNULL(@DEFDed, 0), NULL FROM @S UNION ALL
    SELECT 'DEF purchases listed = fuel summary DEF',       ISNULL(DEFCost, 0), ISNULL(@DEFBought, 0), NULL FROM @S UNION ALL
    SELECT 'Paid orders not found in TMW',                  0, ISNULL(@NotInTMW, 0), 'count; see result set 3' UNION ALL
    SELECT 'Paid orders not completed / cancelled in TMW',  0, ISNULL(@NotDone, 0), 'count; see result set 3' UNION ALL
    SELECT 'Orders paid more than once',                    0, ISNULL(@PaidTwice, 0), 'count; see result set 3' UNION ALL
    SELECT 'Paid on a tractor not on the TMW order',        0, ISNULL(@OtherTractor, 0), 'count; see result set 3' UNION ALL
    SELECT 'TMW orders on ' + @Tractor + ' in the period not paid', 0, @NotPaid, 'count; see result set 4';

    SELECT [Check], Expected, Actual, Actual - Expected AS Difference,
           CASE WHEN ABS(ISNULL(Actual, 0) - ISNULL(Expected, 0)) <= @Tolerance THEN 'PASS' ELSE 'CHECK' END AS Result,
           Note
    FROM @C ORDER BY Seq;

    -- 3. Payment lines against TMW
    SELECT * FROM dbo.vBrokerPayLineCheck WHERE SettlementID = @SID ORDER BY [Line];

    -- 4. TMW orders on the tractor in the period that are on no pay line for this unit
    SELECT R.[Order Number], R.[Delivery Date Only] AS [TMW Delivery Date], R.[Bill To], R.[Shipper City], R.[Consignee City],
           R.[Line Haul Revenue], R.[Pickup Tractor], R.[Pickup DriverName], R.[Delivery Tractor], R.[Delivery DriverName],
           CASE WHEN R.[Order Number] IS NULL THEN 'leg only (order not in OrdersReporting)' END AS Note
    FROM #TmwOrders T
    LEFT JOIN dbo.OrdersReporting R ON R.[Order Number] = T.[Order Number]
    WHERE NOT EXISTS (SELECT 1 FROM dbo.BrokerPayLine L WHERE L.Unit = @Unit AND L.OrderNumber = T.[Order Number])
    ORDER BY R.[Delivery Date Only], T.[Order Number];

    -- 5. Earnings and deductions, with the HST check
    SELECT ItemType, Item, Category, Amount, HST, Total,
           CASE WHEN ISNULL(HST, 0) <> 0 AND ABS(HST - ROUND(Amount * 0.13, 2)) > 0.01 THEN 'HST is not 13%' END AS [HST Check],
           CASE WHEN ABS(ISNULL(Total, 0) - ISNULL(Amount, 0) - ISNULL(HST, 0)) > 0.01 THEN 'Total <> Amount + HST' END AS [Total Check]
    FROM dbo.BrokerPayItem WHERE SettlementID = @SID
    ORDER BY ItemType DESC, Category, Item;

    -- 6. Fuel and DEF purchases
    SELECT FuelType, PurchaseDate, Location, Vendor, YardQty, RoadQty, Litres, PricePerLitre, Subtotal, HST, Total,
           CASE WHEN PurchaseDate < DATEADD(day, -31, @PeriodStart) OR PurchaseDate > DATEADD(day, 14, @PayPeriodEnd)
                THEN 'outside the pay period' END AS [Date Check]
    FROM dbo.BrokerPayFuel WHERE SettlementID = @SID
    ORDER BY FuelType DESC, PurchaseDate;
END
GO
