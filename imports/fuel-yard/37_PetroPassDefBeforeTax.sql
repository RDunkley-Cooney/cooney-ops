/*
    37_PetroPassDefBeforeTax.sql   (2026-12-24)   Run on CnySQL1 / DBA, after the new Import-FuelYard.ps1 is in place.  Safe to re-run.

    Petro-Canada's Fuel Pricing Report gives DEF a total of 0.00 and takes the HST off that, so our before-tax amounts were negative.
    Before tax = what we paid (Amount, which matches the price list) less HST and PST. Amount, HST and PricedAmount are not changed.
    The import now does the same for new fills.
*/
USE [DBA];
GO
UPDATE dbo.FuelTransaction
SET SubTotal = Amount - HST - ISNULL(PST, 0), PriceBeforeTax = CAST((Amount - HST - ISNULL(PST, 0)) / Litres AS decimal(9, 4)), UpdatedAt = GETDATE()
WHERE Source = 'PetroPass' AND PricedAmount = 0 AND SubTotal < 0 AND HST > 0 AND Amount > HST AND Litres > 0;
GO

/* ===== A look: StillNegative = 0; SubTotal + HST = Paid; prices about 1.33 to 1.38 ===== */
SELECT ProductType, COUNT(*) AS Fills, SUM(CASE WHEN SubTotal < 0 THEN 1 ELSE 0 END) AS StillNegative, SUM(Amount) AS Paid, SUM(SubTotal) AS SubTotal, SUM(HST) AS HST,
       MIN(PriceBeforeTax) AS LowBeforeTax, MAX(PriceBeforeTax) AS HighBeforeTax
FROM dbo.FuelTransaction WHERE Source = 'PetroPass' AND ProductType = 'DEF' AND SubTotal IS NOT NULL GROUP BY ProductType;
GO
