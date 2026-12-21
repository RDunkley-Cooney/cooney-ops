CREATE VIEW dbo.vBrokerPaySettlementRepeat
AS
WITH FilePeriod AS (
    SELECT SourceFile, PayPeriodEnd AS FilePPE
    FROM (SELECT SourceFile, PayPeriodEnd,
                 ROW_NUMBER() OVER (PARTITION BY SourceFile ORDER BY COUNT(*) DESC, PayPeriodEnd DESC) AS rn
          FROM dbo.BrokerPaySettlement GROUP BY SourceFile, PayPeriodEnd) AS X
    WHERE rn = 1
),
Cmp AS (
    SELECT
        S.SettlementID, S.Unit, S.PayPeriodEnd, S.CompanyName, S.DriverName, S.EmpID,
        S.TotalEarnings, S.Deductions, S.NetPay, S.SourceFile, FP.FilePPE,
        P.SettlementID AS PrevSettlementID, P.PayPeriodEnd AS PrevPayPeriodEnd, P.DriverName AS PrevDriver,
        P.TotalEarnings AS PrevEarnings, P.NetPay AS PrevNetPay, P.SourceFile AS PrevSourceFile,
        CASE WHEN P.SettlementID IS NOT NULL AND ISNULL(S.DriverName, '') = ISNULL(P.DriverName, '') AND ISNULL(S.EmpID, '') = ISNULL(P.EmpID, '') THEN 1 ELSE 0 END AS SameDriver,
        CASE WHEN P.SettlementID IS NOT NULL AND ISNULL(S.TotalEarnings, 0) = ISNULL(P.TotalEarnings, 0)
              AND ISNULL(S.Deductions, 0) = ISNULL(P.Deductions, 0) AND ISNULL(S.NetPay, 0) = ISNULL(P.NetPay, 0) THEN 1 ELSE 0 END AS SameTotals,
        LC.Lines, ISNULL(LC.LinesRepeated, 0) AS LinesRepeated, FC.Fuel, ISNULL(FC.FuelRepeated, 0) AS FuelRepeated
    FROM dbo.BrokerPaySettlement S
    LEFT JOIN FilePeriod FP ON FP.SourceFile = S.SourceFile
    OUTER APPLY (SELECT TOP 1 P0.SettlementID, P0.PayPeriodEnd, P0.DriverName, P0.EmpID, P0.TotalEarnings, P0.Deductions, P0.NetPay, P0.SourceFile
                 FROM dbo.BrokerPaySettlement P0
                 WHERE P0.Unit = S.Unit AND P0.PayPeriodEnd < S.PayPeriodEnd
                 ORDER BY P0.PayPeriodEnd DESC) AS P
    -- per-row test in a derived table (no SUM over a subquery, Msg 130)
    OUTER APPLY (SELECT COUNT(*) AS Lines, SUM(Y.Rep) AS LinesRepeated
                 FROM (SELECT CASE WHEN EXISTS (SELECT 1 FROM dbo.BrokerPayLine L2
                                                WHERE L2.SettlementID = P.SettlementID
                                                  AND ISNULL(L2.OrderNumber, '') = ISNULL(L.OrderNumber, '')
                                                  AND ISNULL(L2.OrderDateTime, '19000101') = ISNULL(L.OrderDateTime, '19000101')
                                                  AND ISNULL(L2.Total, 0) = ISNULL(L.Total, 0)) THEN 1 ELSE 0 END AS Rep
                       FROM dbo.BrokerPayLine L WHERE L.SettlementID = S.SettlementID) AS Y) AS LC
    OUTER APPLY (SELECT COUNT(*) AS Fuel, SUM(Y.Rep) AS FuelRepeated
                 FROM (SELECT CASE WHEN EXISTS (SELECT 1 FROM dbo.BrokerPayFuel F2
                                                WHERE F2.SettlementID = P.SettlementID AND F2.FuelType = F.FuelType
                                                  AND ISNULL(F2.PurchaseDate, '19000101') = ISNULL(F.PurchaseDate, '19000101')
                                                  AND ISNULL(F2.Litres, 0) = ISNULL(F.Litres, 0)) THEN 1 ELSE 0 END AS Rep
                       FROM dbo.BrokerPayFuel F WHERE F.SettlementID = S.SettlementID) AS Y) AS FC
)
SELECT
    C.SettlementID,
    C.Unit,
    C.PayPeriodEnd                  AS [Pay Period End],
    C.CompanyName                   AS [Company],
    C.DriverName                    AS [Driver],
    C.EmpID                         AS [Emp ID],
    C.TotalEarnings                 AS [Total Earnings],
    C.NetPay                        AS [Net Pay],
    C.PrevSettlementID,
    C.PrevPayPeriodEnd              AS [Previous Period],
    C.PrevDriver                    AS [Previous Driver],
    C.PrevEarnings                  AS [Previous Earnings],
    C.PrevNetPay                    AS [Previous Net Pay],
    C.SameDriver                    AS [Same Driver],
    C.SameTotals                    AS [Same Totals],
    C.Lines                         AS [Lines],
    C.LinesRepeated                 AS [Lines Repeated],
    C.Fuel                          AS [Fuel Purchases],
    C.FuelRepeated                  AS [Fuel Repeated],
    CASE WHEN C.FilePPE IS NOT NULL AND C.FilePPE <> C.PayPeriodEnd THEN C.FilePPE END AS [Workbook Period],
    CASE
        WHEN C.PrevSettlementID IS NOT NULL AND C.SameDriver = 1 AND C.SameTotals = 1
         AND C.LinesRepeated = C.Lines AND C.FuelRepeated = C.Fuel AND (C.Lines > 0 OR C.Fuel > 0) THEN 'Identical'
        WHEN C.PrevSettlementID IS NOT NULL
         AND ((C.Lines > 0 AND C.LinesRepeated * 2 >= C.Lines) OR (C.Fuel > 0 AND C.FuelRepeated * 2 >= C.Fuel)) THEN 'Mostly repeated'
        WHEN C.LinesRepeated > 0 THEN 'Some lines repeated'
        WHEN C.FilePPE IS NOT NULL AND C.FilePPE <> C.PayPeriodEnd THEN 'Odd period'
    END                             AS [Repeat Status],
    C.SourceFile                    AS [Source File],
    C.PrevSourceFile                AS [Previous File]
FROM Cmp C;
GO
