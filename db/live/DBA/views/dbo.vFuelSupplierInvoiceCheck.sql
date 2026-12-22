-- 2026-12-17: Esso invoices can overlap: a day split between two weekly invoices (Oct 31 on 17-128689 / 17-128901), or a
-- late invoice spanning other weeks (17-109442, Jun 27 - Jul 13 2025, over 17-108785). Purchases in an overlap are counted
-- on each invoice, so each invoice is also checked as a group with every invoice that overlaps it: GroupBilled = their fuel
-- subtotals, GroupLoaded = the purchases from the group's first day to its last. 'Match (overlapping invoices)' when the
-- group adds up.
CREATE VIEW dbo.vFuelSupplierInvoiceCheck
AS
WITH B AS (
    SELECT I.*, CAST(I.SubTotal - (I.TransactionFee + I.Oil + I.CashAdvance + I.MoneyCode + I.ManualCharge) AS decimal(12, 2)) AS FuelSub
    FROM dbo.FuelSupplierInvoice I
), G AS (
    SELECT B.*, L.Purchases, L.Litres, L.SubTotal AS LSub, L.HST AS LHST, L.DefSubTotal, L.FraudPurchases,
           O.Overlaps, O.GroupBilled, GL.SubTotal AS GroupLoaded
    FROM B
    OUTER APPLY (SELECT COUNT(*) AS Purchases, SUM(F.Litres) AS Litres, SUM(F.SubTotal) AS SubTotal, SUM(F.HST) AS HST,
                        SUM(CASE WHEN F.ProductType = 'DEF' THEN F.SubTotal END) AS DefSubTotal,
                        SUM(CASE WHEN F.IsFraud = 1 THEN 1 ELSE 0 END) AS FraudPurchases
                 FROM dbo.FuelTransaction F
                 WHERE F.Source = B.Supplier AND F.TransDate BETWEEN B.PeriodStart AND B.PeriodEnd) L
    OUTER APPLY (SELECT COUNT(*) - 1 AS Overlaps, SUM(O.FuelSub) AS GroupBilled, MIN(O.PeriodStart) AS GStart, MAX(O.PeriodEnd) AS GEnd
                 FROM B O
                 WHERE O.Supplier = B.Supplier AND O.PeriodStart <= B.PeriodEnd AND O.PeriodEnd >= B.PeriodStart) O
    OUTER APPLY (SELECT SUM(F.SubTotal) AS SubTotal FROM dbo.FuelTransaction F
                 WHERE F.Source = B.Supplier AND F.TransDate BETWEEN O.GStart AND O.GEnd) GL
), H AS (
    -- a chain of overlaps (17-108785 inside 17-109442, which also overlaps the next week): an invoice is fine when any
    -- group it belongs to adds up
    SELECT G.*, CASE WHEN EXISTS (SELECT 1 FROM G G2
                                  WHERE G2.Supplier = G.Supplier AND G2.PeriodStart <= G.PeriodEnd AND G2.PeriodEnd >= G.PeriodStart
                                    AND G2.Overlaps > 0 AND ABS(G2.GroupBilled - ISNULL(G2.GroupLoaded, 0)) <= 1) THEN 1 ELSE 0 END AS GroupOK
    FROM G
)
SELECT FuelSupplierInvoiceID, Supplier, InvoiceNo, InvoiceDate, PeriodStart, PeriodEnd, Status,
       SubTotal, Tax, InvoiceAmount, DefTotal, ReeferTotal,
       CAST(TransactionFee + Oil + CashAdvance + MoneyCode + ManualCharge AS decimal(12, 2)) AS NonFuelCharges,
       FuelSub AS FuelSubTotal,
       ISNULL(Purchases, 0) AS LoadedPurchases, Litres AS LoadedLitres,
       CAST(ISNULL(LSub, 0) AS decimal(12, 2)) AS LoadedSubTotal, CAST(ISNULL(LHST, 0) AS decimal(12, 2)) AS LoadedHST,
       CAST(ISNULL(DefSubTotal, 0) AS decimal(12, 2)) AS LoadedDefSubTotal, ISNULL(FraudPurchases, 0) AS FraudPurchases,
       CAST(FuelSub - ISNULL(LSub, 0) AS decimal(12, 2)) AS Diff,
       ISNULL(Overlaps, 0) AS OverlappingInvoices,
       CAST(GroupBilled AS decimal(12, 2)) AS GroupBilled, CAST(ISNULL(GroupLoaded, 0) AS decimal(12, 2)) AS GroupLoaded,
       CAST(GroupBilled - ISNULL(GroupLoaded, 0) AS decimal(12, 2)) AS GroupDiff,
       CAST(CASE WHEN ISNULL(Purchases, 0) = 0 THEN 'No purchases loaded'
                 WHEN ABS(FuelSub - ISNULL(LSub, 0)) <= 1 THEN 'Match'
                 WHEN Overlaps > 0 AND GroupOK = 1 THEN 'Match (overlapping invoices)'
                 WHEN Overlaps > 0 AND GroupBilled > ISNULL(GroupLoaded, 0) THEN 'Missing purchases (group)'
                 WHEN Overlaps > 0 THEN 'More loaded than billed (group)'
                 WHEN FuelSub > ISNULL(LSub, 0) THEN 'Missing purchases'
                 ELSE 'More loaded than billed' END AS varchar(40)) AS CheckStatus,
       SourceFile, LoadedAt, UpdatedAt
FROM H;
GO
