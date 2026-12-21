-- Seeds the St. Mary's Cement Accessorial Charges Agreement (effective 2026-04-01 to 2027-03-31): the fuel surcharge program, the accessorial charges and the business rules.
-- Everything comes from the agreement PDF, with the clause it came from in each SourceRef. Needs sql/266. Safe to run more than once: each part is skipped when it is already there.
-- WHICH ACCOUNT: it goes on the first customer whose name starts with @Pattern (default 'Hutton'); if there is none, on one that starts with 'St. Mary' / 'St Mary'; if there is none, a new customer
-- 'St. Marys Cement' is created. Change @Pattern below if it should go on another account. The script prints the account it used.
-- Fuel surcharge: 75% of the prior month's average FCA TL % (the fuel import's weekly table dbo.FuelPriceFcaDetail, 'Canada TL %'). The audit reads it with PriceSource 'FCATL'.
-- After running it: open the customer, set its TMW code (the Bill To ID) so the Contract Audit can find its orders, and upload the agreement PDF under Documents.
USE [DBA];
SET NOCOUNT ON;
DECLARE @Pattern nvarchar(100), @c int, @p int, @who nvarchar(100);
SET @Pattern = N'Hutton';
SET @who = N'Contract import';
SELECT TOP (1) @c = CustomerID FROM dbo.RateCustomer WHERE Name LIKE @Pattern + N'%' ORDER BY IsActive DESC, CustomerID;
IF @c IS NULL SELECT TOP (1) @c = CustomerID FROM dbo.RateCustomer WHERE Name LIKE N'St%Mary%' ORDER BY IsActive DESC, CustomerID;
IF @c IS NULL
BEGIN
    INSERT INTO dbo.RateCustomer (Name, RateType, EffectiveDate, ExpiryDate, IsActive, Notes, CreatedBy, LastUpdatedBy)
    VALUES (N'St. Marys Cement', 'A', '2026-04-01', '2027-03-31', 1, N'Accessorial Charges Agreement 2026-27.', @who, @who);
    SET @c = CAST(SCOPE_IDENTITY() AS int);
END
ELSE UPDATE dbo.RateCustomer SET EffectiveDate = ISNULL(EffectiveDate, '2026-04-01'), ExpiryDate = ISNULL(ExpiryDate, '2027-03-31') WHERE CustomerID = @c;
SELECT 'Account used' AS Info, CustomerID, Name, TMWCode FROM dbo.RateCustomer WHERE CustomerID = @c;

IF NOT EXISTS (SELECT 1 FROM dbo.RateFuelProgram WHERE CustomerID = @c)
    INSERT INTO dbo.RateFuelProgram (CustomerID, Title, BasePrice, FuelPortion, PriceSource, Timing, AppliesTo, Tolerance, EffectiveDate, ExpiryDate, Body, SourceRef, LastUpdatedBy)
    VALUES (@c, N'Fuel surcharge (FCA TL %)', 0, 75, 'FCATL', 'PRIORMONTH', N'Line haul', 0.150, '2026-04-01', '2027-03-31',
            N'The fuel surcharge is set to 75% of the prior month''s average FCA. Read here as 75% of the previous month''s average of the weekly FCA surcharge % for truckload (TL), applied to the line haul. An order picked up in a month gets the surcharge worked out from the month before.',
            N'Accessorial Charges Agreement, clause 11', @who);

IF NOT EXISTS (SELECT 1 FROM dbo.RateRuleItem WHERE CustomerID = @c)
    INSERT INTO dbo.RateRuleItem (CustomerID, Kind, RuleCode, Title, Charge, ChargeUnit, FreeMinutes, IncrementMinutes, IncrementCharge, MaxHours, Body, MatchWords, AuditMode, SourceRef, SortOrder, LastUpdatedBy) VALUES
    (@c, 'ACCESSORIAL', 'DEMURRAGE', N'Demurrage', 110, 'HOUR', 180, 15, 27.5, NULL, N'Hours exceeding free time plus regular loading and unloading time are charged at $110.00 Canadian per hour, or $27.50 per quarter hour. Free time is three hours free of charge COMBINED at the loading and unloading points. Tracked by a "carrier demurrage report" attached to the B.O.L.s by Cooney Transport. (The audit checks the rate and the quarter-hour steps; the combined three hours is not checked against the stop times.)', N'DEMURRAGE,DETENTION,LOADING DETENTION,UNLOADING DETENTION,WAIT,WAITING', 'AUTO', N'Accessorial Charges Agreement, clauses 3 and 4', 1, @who),
    (@c, 'ACCESSORIAL', 'CANCEL', N'Cancellation', 300, 'EACH', NULL, NULL, NULL, NULL, N'$300.00, only if the load is on route and cannot be unloaded elsewhere.', N'CANCEL,CANCELLED,CANCELLATION,TONU,TRUCK ORDERED', 'AUTO', N'Accessorial Charges Agreement, clause 5', 2, @who),
    (@c, 'ACCESSORIAL', 'DROP', N'Drop charge (at customer)', 300, 'EACH', NULL, NULL, NULL, NULL, N'$300.00 per day, plus the entire rate to the furthest point of delivery.', N'DROP,DROP CHARGE', 'AUTO', N'Accessorial Charges Agreement, clause 6', 3, @who),
    (@c, 'ACCESSORIAL', 'HOLSUN', N'Sunday and statutory holiday delivery', 30, 'PCT_RATE', NULL, NULL, NULL, NULL, N'An additional 30% of the line haul rate on Sundays and statutory holidays. (Saturdays are 20%: see Saturday delivery.)', N'HOLIDAY,SUNDAY,SATURDAY,WEEKEND', 'AUTO', N'Accessorial Charges Agreement, clause 7', 4, @who),
    (@c, 'ACCESSORIAL', 'SATURDAY', N'Saturday delivery', 20, 'PCT_RATE', NULL, NULL, NULL, NULL, N'An additional 20% of the line haul rate on Saturdays. The audit takes billed weekend premiums under Sunday and statutory holiday delivery.', NULL, 'AUTO', N'Accessorial Charges Agreement, clause 7', 5, @who),
    (@c, 'ACCESSORIAL', 'OFFLINE', N'Off-line mileage', 5.95, 'MILE', NULL, NULL, NULL, NULL, N'$5.95 per mile. Subject to review at the time of the movement between Cooney and St. Mary''s management.', N'OFF-LINE,OFF LINE,OFFLINE', 'AUTO', N'Accessorial Charges Agreement, clause 8', 6, @who),
    (@c, 'ACCESSORIAL', 'RETURN', N'Return freight', 50, 'PCT_RATE', NULL, NULL, NULL, NULL, N'One half of the original freight charge.', N'RETURN', 'AUTO', N'Accessorial Charges Agreement, clause 9', 7, @who),
    (@c, 'BUSINESS', 'ACC_APPROVAL', N'Approval of accessorial charges', NULL, NULL, NULL, NULL, NULL, NULL, N'St. Mary''s pays accessorial charges as defined in the agreement, subject to complete documentation by the carrier for the charges and approval from St. Mary''s within 5 (five) business days of the occurrence.', NULL, 'MANUAL', N'Accessorial Charges Agreement, clause 1', 8, @who),
    (@c, 'BUSINESS', 'TIME_INCL', N'Loading and unloading time charges', NULL, NULL, NULL, NULL, NULL, NULL, N'Not applicable: included in the rate. Only time beyond the combined free time is charged, as demurrage.', NULL, 'MANUAL', N'Accessorial Charges Agreement, clause 2', 9, @who),
    (@c, 'BUSINESS', 'DEMURRAGE_RPT', N'Carrier demurrage report', NULL, NULL, NULL, NULL, NULL, NULL, N'Demurrage is tracked by a "carrier demurrage report" attached to the B.O.L.s by Cooney Transport.', NULL, 'MANUAL', N'Accessorial Charges Agreement, clause 4', 10, @who),
    (@c, 'BUSINESS', 'MIN_TONS', N'Minimum tonnage invoiced', 35, 'TON', NULL, NULL, NULL, NULL, N'35 metric tons is the minimum tonnage invoiced: a lighter load is invoiced as 35 tons. The audit uses it when it checks the line haul.', NULL, 'AUTO', N'Accessorial Charges Agreement, clause 10', 11, @who);
GO
SELECT 'Fuel program' AS T, COUNT(*) AS Rows FROM dbo.RateFuelProgram p JOIN dbo.RateCustomer c ON c.CustomerID = p.CustomerID WHERE c.Name LIKE N'Hutton%' OR c.Name LIKE N'St%Mary%'
UNION ALL SELECT 'Rules', COUNT(*) FROM dbo.RateRuleItem r JOIN dbo.RateCustomer c ON c.CustomerID = r.CustomerID WHERE c.Name LIKE N'Hutton%' OR c.Name LIKE N'St%Mary%';
