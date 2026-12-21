CREATE VIEW dbo.vFuelReconProof
AS
WITH A AS (
    SELECT D.MonthStart,
        SUM(CASE WHEN D.Tier = 'Monthly' THEN 1 ELSE 0 END) AS mT_n,
        SUM(CASE WHEN D.Tier = 'Monthly' THEN ISNULL(D.Litres, 0) ELSE 0 END) AS mT_l,
        SUM(CASE WHEN D.Tier = 'Monthly' THEN ISNULL(D.Amount, 0) ELSE 0 END) AS mT_a,
        SUM(CASE WHEN D.Tier = 'Monthly' AND D.ReconStatus IN ('Matched', 'Qty differs', 'Cost differs') THEN 1 ELSE 0 END) AS mM_n,
        SUM(CASE WHEN D.Tier = 'Monthly' AND D.ReconStatus IN ('Matched', 'Qty differs', 'Cost differs') THEN ISNULL(D.Litres, 0) ELSE 0 END) AS mM_l,
        SUM(CASE WHEN D.Tier = 'Monthly' AND D.ReconStatus IN ('Matched', 'Qty differs', 'Cost differs') THEN ISNULL(D.Amount, 0) ELSE 0 END) AS mM_a,
        SUM(CASE WHEN D.Tier = 'Monthly' AND D.ReconStatus IN ('Matched', 'Qty differs', 'Cost differs') THEN ISNULL(D.OtherLitres, 0) ELSE 0 END) AS pairDay_l,
        SUM(CASE WHEN D.Tier = 'Monthly' AND D.ReconStatus IN ('Matched', 'Qty differs', 'Cost differs') THEN ISNULL(D.OtherAmount, 0) ELSE 0 END) AS pairDay_a,
        SUM(CASE WHEN D.ReconStatus = 'Monthly only' THEN 1 ELSE 0 END) AS mO_n,
        SUM(CASE WHEN D.ReconStatus = 'Monthly only' THEN ISNULL(D.Litres, 0) ELSE 0 END) AS mO_l,
        SUM(CASE WHEN D.ReconStatus = 'Monthly only' THEN ISNULL(D.Amount, 0) ELSE 0 END) AS mO_a,
        SUM(CASE WHEN D.Tier = 'Daily' THEN 1 ELSE 0 END) AS dT_n,
        SUM(CASE WHEN D.Tier = 'Daily' THEN ISNULL(D.Litres, 0) ELSE 0 END) AS dT_l,
        SUM(CASE WHEN D.Tier = 'Daily' THEN ISNULL(D.Amount, 0) ELSE 0 END) AS dT_a,
        SUM(CASE WHEN D.Tier = 'Daily' AND D.ReconStatus IN ('Matched', 'Qty differs', 'Cost differs') THEN 1 ELSE 0 END) AS dM_n,
        SUM(CASE WHEN D.Tier = 'Daily' AND D.ReconStatus IN ('Matched', 'Qty differs', 'Cost differs') THEN ISNULL(D.Litres, 0) ELSE 0 END) AS dM_l,
        SUM(CASE WHEN D.Tier = 'Daily' AND D.ReconStatus IN ('Matched', 'Qty differs', 'Cost differs') THEN ISNULL(D.Amount, 0) ELSE 0 END) AS dM_a,
        SUM(CASE WHEN D.ReconStatus = 'Daily only' THEN 1 ELSE 0 END) AS dX_n,
        SUM(CASE WHEN D.ReconStatus = 'Daily only' THEN ISNULL(D.Litres, 0) ELSE 0 END) AS dX_l,
        SUM(CASE WHEN D.ReconStatus = 'Daily only' THEN ISNULL(D.Amount, 0) ELSE 0 END) AS dX_a,
        SUM(CASE WHEN D.ReconStatus = 'DEF (no monthly)' THEN 1 ELSE 0 END) AS dF_n,
        SUM(CASE WHEN D.ReconStatus = 'DEF (no monthly)' THEN ISNULL(D.Litres, 0) ELSE 0 END) AS dF_l,
        SUM(CASE WHEN D.ReconStatus = 'DEF (no monthly)' THEN ISNULL(D.Amount, 0) ELSE 0 END) AS dF_a,
        SUM(CASE WHEN D.ReconStatus = 'Pool (bulk only)' THEN 1 ELSE 0 END) AS dP_n,
        SUM(CASE WHEN D.ReconStatus = 'Pool (bulk only)' THEN ISNULL(D.Litres, 0) ELSE 0 END) AS dP_l,
        SUM(CASE WHEN D.ReconStatus = 'Pool (bulk only)' THEN ISNULL(D.Amount, 0) ELSE 0 END) AS dP_a,
        SUM(CASE WHEN D.ReconStatus = 'Waiting for monthly' THEN 1 ELSE 0 END) AS dW_n,
        SUM(CASE WHEN D.ReconStatus = 'Waiting for monthly' THEN ISNULL(D.Litres, 0) ELSE 0 END) AS dW_l,
        SUM(CASE WHEN D.ReconStatus = 'Waiting for monthly' THEN ISNULL(D.Amount, 0) ELSE 0 END) AS dW_a,
        SUM(CASE WHEN D.Counted = 1 THEN 1 ELSE 0 END) AS c_n,
        SUM(CASE WHEN D.Counted = 1 THEN ISNULL(D.Litres, 0) ELSE 0 END) AS c_l,
        SUM(CASE WHEN D.Counted = 1 THEN ISNULL(D.Amount, 0) ELSE 0 END) AS c_a,
        SUM(CASE WHEN D.Counted = 1 AND D.ReconStatus = 'DEF (no monthly)' THEN 1 ELSE 0 END) AS cF_n,
        SUM(CASE WHEN D.Counted = 1 AND D.ReconStatus = 'DEF (no monthly)' THEN ISNULL(D.Litres, 0) ELSE 0 END) AS cF_l,
        SUM(CASE WHEN D.Counted = 1 AND D.ReconStatus = 'DEF (no monthly)' THEN ISNULL(D.Amount, 0) ELSE 0 END) AS cF_a,
        SUM(CASE WHEN D.Counted = 1 AND D.ReconStatus = 'Pool (bulk only)' THEN 1 ELSE 0 END) AS cP_n,
        SUM(CASE WHEN D.Counted = 1 AND D.ReconStatus = 'Pool (bulk only)' THEN ISNULL(D.Litres, 0) ELSE 0 END) AS cP_l,
        SUM(CASE WHEN D.Counted = 1 AND D.ReconStatus = 'Pool (bulk only)' THEN ISNULL(D.Amount, 0) ELSE 0 END) AS cP_a
    FROM dbo.vFuelReconDetail AS D
    GROUP BY D.MonthStart
), B AS (   -- fuel and DEF counted into Broker-owned trucks (this is what should be charged back)
    SELECT CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date) AS MonthStart,
        SUM(CASE WHEN F.ProductType <> 'DEF' THEN 1 ELSE 0 END) AS bD_n,
        SUM(CASE WHEN F.ProductType <> 'DEF' THEN ISNULL(F.Litres, 0) ELSE 0 END) AS bD_l,
        SUM(CASE WHEN F.ProductType <> 'DEF' THEN ISNULL(F.Amount, 0) ELSE 0 END) AS bD_a,
        SUM(CASE WHEN F.ProductType = 'DEF' THEN 1 ELSE 0 END) AS bF_n,
        SUM(CASE WHEN F.ProductType = 'DEF' THEN ISNULL(F.Litres, 0) ELSE 0 END) AS bF_l,
        SUM(CASE WHEN F.ProductType = 'DEF' THEN ISNULL(F.Amount, 0) ELSE 0 END) AS bF_a
    FROM dbo.FuelTransaction AS F
    WHERE F.Direction = 'Truck' AND F.Counted = 1
      AND EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo AS V WHERE V.Owned = 'Broker' AND CAST(V.Number AS varchar(20)) = LTRIM(RTRIM(F.VehicleNumber)))
    GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, F.TransDate), 0) AS date)
), C AS (   -- what the Broker Chargeback page bills: the monthly card file purchases (dbo.FuelDetail) of Broker-owned trucks
    SELECT CAST(DATEADD(month, DATEDIFF(month, 0, fd.PurchaseDate), 0) AS date) AS MonthStart,
        COUNT(*) AS cb_n, SUM(ISNULL(fd.Litres, 0)) AS cb_l
    FROM dbo.FuelDetail AS fd
    WHERE EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo AS V WHERE V.Owned = 'Broker' AND CAST(V.Number AS varchar(20)) = LTRIM(RTRIM(CAST(fd.VehicleNumber AS varchar(20)))))
    GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, fd.PurchaseDate), 0) AS date)
), T AS (   -- the fuel tax company's Unit Tax Grid
    SELECT CAST(PeriodStartDate AS date) AS MonthStart, COUNT(*) AS t_n, SUM(ISNULL(TotalLitres, 0)) AS t_l
    FROM dbo.FuelTaxData GROUP BY CAST(PeriodStartDate AS date)
), K AS (   -- the monthly card file (Fuel Detail)
    SELECT CAST(DATEADD(month, DATEDIFF(month, 0, PurchaseDate), 0) AS date) AS MonthStart, COUNT(*) AS k_n, SUM(ISNULL(Litres, 0)) AS k_l
    FROM dbo.FuelDetail GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, PurchaseDate), 0) AS date)
), G AS (   -- bulk deliveries into the yard tanks, by source
    SELECT CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date) AS MonthStart,
        SUM(CASE WHEN Source = 'YardSheet' THEN 1 ELSE 0 END) AS gS_n,
        SUM(CASE WHEN Source = 'YardSheet' THEN ISNULL(Litres, 0) ELSE 0 END) AS gS_l,
        SUM(CASE WHEN Source = 'YardSheet' THEN ISNULL(Amount, 0) ELSE 0 END) AS gS_a,
        SUM(CASE WHEN Source = 'Invoice' THEN 1 ELSE 0 END) AS gI_n,
        SUM(CASE WHEN Source = 'Invoice' THEN ISNULL(Litres, 0) ELSE 0 END) AS gI_l,
        SUM(CASE WHEN Source = 'Invoice' THEN ISNULL(Amount, 0) ELSE 0 END) AS gI_a,
        SUM(CASE WHEN Source = 'TankMonitor' THEN 1 ELSE 0 END) AS gM_n,
        SUM(CASE WHEN Source = 'TankMonitor' THEN ISNULL(Litres, 0) ELSE 0 END) AS gM_l
    FROM dbo.FuelTransaction WHERE Direction = 'Tank' AND ProductType <> 'DEF'
    GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, TransDate), 0) AS date)
), P AS (   -- litres actually charged to brokers: the fuel lines on the imported broker pay sheets, by purchase month
    SELECT CAST(DATEADD(month, DATEDIFF(month, 0, f.PurchaseDate), 0) AS date) AS MonthStart,
        SUM(CASE WHEN f.FuelType = 'DEF' THEN 0 ELSE 1 END) AS pD_n, SUM(CASE WHEN f.FuelType = 'DEF' THEN 0 ELSE ISNULL(f.Litres, 0) END) AS pD_l,
        SUM(CASE WHEN f.FuelType = 'DEF' THEN 1 ELSE 0 END) AS pF_n, SUM(CASE WHEN f.FuelType = 'DEF' THEN ISNULL(f.Litres, 0) ELSE 0 END) AS pF_l
    FROM dbo.BrokerPayFuel AS f
    GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, f.PurchaseDate), 0) AS date)
), Q AS (   -- dollars deducted on the broker pay sheets, by the month the pay period ends
    SELECT CAST(DATEADD(month, DATEDIFF(month, 0, s.PayPeriodEnd), 0) AS date) AS MonthStart,
        SUM(CASE WHEN i.Category = 'DEF' OR i.Item LIKE '%DEF%' THEN 0 ELSE 1 END) AS qD_n, SUM(CASE WHEN i.Category = 'DEF' OR i.Item LIKE '%DEF%' THEN 0 ELSE ISNULL(i.Amount, 0) END) AS qD_a,
        SUM(CASE WHEN i.Category = 'DEF' OR i.Item LIKE '%DEF%' THEN 1 ELSE 0 END) AS qF_n, SUM(CASE WHEN i.Category = 'DEF' OR i.Item LIKE '%DEF%' THEN ISNULL(i.Amount, 0) ELSE 0 END) AS qF_a
    FROM dbo.BrokerPayItem AS i JOIN dbo.BrokerPaySettlement AS s ON s.SettlementID = i.SettlementID
    WHERE i.ItemType = 'Deduction' AND (i.Category IN ('Fuel', 'DEF') OR i.Item LIKE '%DEF%')
    GROUP BY CAST(DATEADD(month, DATEDIFF(month, 0, s.PayPeriodEnd), 0) AS date)
)
SELECT A.MonthStart, L.Sort, L.Section, L.Line, L.Kind, L.Rows, CAST(L.Litres AS decimal(14, 2)) AS Litres, CAST(L.Amount AS decimal(14, 2)) AS Amount
FROM A
LEFT JOIN B ON B.MonthStart = A.MonthStart
LEFT JOIN C ON C.MonthStart = A.MonthStart
LEFT JOIN T ON T.MonthStart = A.MonthStart
LEFT JOIN K ON K.MonthStart = A.MonthStart
LEFT JOIN G ON G.MonthStart = A.MonthStart
LEFT JOIN P ON P.MonthStart = A.MonthStart
LEFT JOIN Q ON Q.MonthStart = A.MonthStart
CROSS APPLY (VALUES
 (10, 'Monthly fuel tax file (the owner of the fuel)', 'Total on the monthly file',                          'line',  A.mT_n, A.mT_l, A.mT_a),
 (11, 'Monthly fuel tax file (the owner of the fuel)', 'of which matched to a daily record',                 'sub',   A.mM_n, A.mM_l, A.mM_a),
 (12, 'Monthly fuel tax file (the owner of the fuel)', 'of which monthly only (no daily record)',            'sub',   A.mO_n, A.mO_l, A.mO_a),
 (13, 'Monthly fuel tax file (the owner of the fuel)', 'Check: total less the two parts',                    'check', A.mT_n - A.mM_n - A.mO_n, A.mT_l - A.mM_l - A.mO_l, A.mT_a - A.mM_a - A.mO_a),
 (20, 'Daily imports (yard pumps and cardlocks)',      'Total on the daily imports',                         'line',  A.dT_n, A.dT_l, A.dT_a),
 (21, 'Daily imports (yard pumps and cardlocks)',      'of which matched to the monthly file',               'sub',   A.dM_n, A.dM_l, A.dM_a),
 (22, 'Daily imports (yard pumps and cardlocks)',      'of which on no monthly line (Daily only: to review)', 'sub',  A.dX_n, A.dX_l, A.dX_a),
 (23, 'Daily imports (yard pumps and cardlocks)',      'of which DEF (not on the tax file)',                 'sub',   A.dF_n, A.dF_l, A.dF_a),
 (24, 'Daily imports (yard pumps and cardlocks)',      'of which pool: pump fuel that is not a Cooney truck', 'sub',  A.dP_n, A.dP_l, A.dP_a),
 (25, 'Daily imports (yard pumps and cardlocks)',      'of which waiting for the monthly file',              'sub',   A.dW_n, A.dW_l, A.dW_a),
 (26, 'Daily imports (yard pumps and cardlocks)',      'Check: total less the five parts',                   'check', A.dT_n - A.dM_n - A.dX_n - A.dF_n - A.dP_n - A.dW_n, A.dT_l - A.dM_l - A.dX_l - A.dF_l - A.dP_l - A.dW_l, A.dT_a - A.dM_a - A.dX_a - A.dF_a - A.dP_a - A.dW_a),
 (30, 'Do the matched lines agree?',                   'Monthly file side of the matched lines',             'line',  A.mM_n, A.mM_l, A.mM_a),
 (31, 'Do the matched lines agree?',                   'Daily side of the same lines',                       'line',  A.mM_n, A.pairDay_l, A.pairDay_a),
 (32, 'Do the matched lines agree?',                   'Check: difference (yard pump lines carry no cost on the monthly file)', 'check', 0, A.mM_l - A.pairDay_l, A.mM_a - A.pairDay_a),
 (40, 'What is counted as fuel into Cooney trucks',    'Everything counted this month',                      'line',  A.c_n, A.c_l, A.c_a),
 (41, 'What is counted as fuel into Cooney trucks',    'less DEF with no monthly line',                      'sub',   A.cF_n, A.cF_l, A.cF_a),
 (42, 'What is counted as fuel into Cooney trucks',    'less pool (not a Cooney truck)',                     'sub',   A.cP_n, A.cP_l, A.cP_a),
 (43, 'What is counted as fuel into Cooney trucks',    'Counted for Cooney trucks',                          'line',  A.c_n - A.cF_n - A.cP_n, A.c_l - A.cF_l - A.cP_l, A.c_a - A.cF_a - A.cP_a),
 (44, 'What is counted as fuel into Cooney trucks',    'Monthly file total (the owner)',                     'line',  A.mT_n, A.mT_l, A.mT_a),
 (45, 'What is counted as fuel into Cooney trucks',    'Check: counted less owner (Daily only rows and any quantity differences)', 'check', (A.c_n - A.cF_n - A.cP_n) - A.mT_n, (A.c_l - A.cF_l - A.cP_l) - A.mT_l, (A.c_a - A.cF_a - A.cP_a) - A.mT_a),
 (50, 'Broker fuel and DEF (charged back to brokers)', 'Diesel counted into Broker-owned trucks',                 'line',  ISNULL(B.bD_n, 0), ISNULL(B.bD_l, 0), ISNULL(B.bD_a, 0)),
 (51, 'Broker fuel and DEF (charged back to brokers)', 'DEF counted into Broker-owned trucks',                    'line',  ISNULL(B.bF_n, 0), ISNULL(B.bF_l, 0), ISNULL(B.bF_a, 0)),
 (52, 'Broker fuel and DEF (charged back to brokers)', 'Broker diesel on the Broker Chargeback (monthly file)',   'line',  ISNULL(C.cb_n, 0), ISNULL(C.cb_l, 0), 0),
 (53, 'Broker fuel and DEF (charged back to brokers)', 'Check: broker diesel counted but not on the chargeback',  'check', 0, ISNULL(B.bD_l, 0) - ISNULL(C.cb_l, 0), 0),
 (54, 'Broker fuel and DEF (charged back to brokers)', 'Check: broker DEF not on the chargeback (the monthly file has no DEF)', 'check', ISNULL(B.bF_n, 0), ISNULL(B.bF_l, 0), 0),
 (55, 'Broker fuel and DEF (charged back to brokers)', 'Diesel charged on the broker pay sheets (by purchase date)', 'line',  ISNULL(P.pD_n, 0), ISNULL(P.pD_l, 0), 0),
 (56, 'Broker fuel and DEF (charged back to brokers)', 'DEF charged on the broker pay sheets (by purchase date)',    'line',  ISNULL(P.pF_n, 0), ISNULL(P.pF_l, 0), 0),
 (57, 'Broker fuel and DEF (charged back to brokers)', 'Check: broker diesel used less diesel charged on pay sheets', 'check', 0, ISNULL(B.bD_l, 0) - ISNULL(P.pD_l, 0), 0),
 (58, 'Broker fuel and DEF (charged back to brokers)', 'Check: broker DEF used less DEF charged on pay sheets',       'check', 0, ISNULL(B.bF_l, 0) - ISNULL(P.pF_l, 0), 0),
 (59, 'Broker fuel and DEF (charged back to brokers)', 'Fuel deducted on pay sheets (pay periods ending this month)', 'line',  ISNULL(Q.qD_n, 0), 0, ISNULL(Q.qD_a, 0)),
 (60, 'Broker fuel and DEF (charged back to brokers)', 'DEF deducted on pay sheets (pay periods ending this month)',  'line',  ISNULL(Q.qF_n, 0), 0, ISNULL(Q.qF_a, 0)),
 (65, 'Fuel tax company: Unit Tax Grid against the card file', 'Unit Tax Grid litres (units on the grid)',   'line',  ISNULL(T.t_n, 0), ISNULL(T.t_l, 0), 0),
 (66, 'Fuel tax company: Unit Tax Grid against the card file', 'Card file litres (Fuel Detail lines)',     'line',  ISNULL(K.k_n, 0), ISNULL(K.k_l, 0), 0),
 (67, 'Fuel tax company: Unit Tax Grid against the card file', 'Check: grid less card file',               'check', 0, ISNULL(T.t_l, 0) - ISNULL(K.k_l, 0), 0),
 (70, 'Bulk diesel into the yard tanks (diesel only)', 'Delivered per the Yard Fuel sheet',        'line',  ISNULL(G.gS_n, 0), ISNULL(G.gS_l, 0), ISNULL(G.gS_a, 0)),
 (71, 'Bulk diesel into the yard tanks (diesel only)', 'Delivered per supplier invoices',          'line',  ISNULL(G.gI_n, 0), ISNULL(G.gI_l, 0), ISNULL(G.gI_a, 0)),
 (72, 'Bulk diesel into the yard tanks (diesel only)', 'Check: sheet less invoices',               'check', ISNULL(G.gS_n, 0) - ISNULL(G.gI_n, 0), ISNULL(G.gS_l, 0) - ISNULL(G.gI_l, 0), ISNULL(G.gS_a, 0) - ISNULL(G.gI_a, 0)),
 (73, 'Bulk diesel into the yard tanks (diesel only)', 'Deliveries measured by the tank monitor (Brantford)', 'line', ISNULL(G.gM_n, 0), ISNULL(G.gM_l, 0), 0)
) AS L(Sort, Section, Line, Kind, Rows, Litres, Amount);
GO
