CREATE VIEW dbo.vPTORebateClaimCheck
AS
SELECT
    C.ClaimID,
    C.PeriodStart                               AS [Period Start],
    C.PeriodEnd                                 AS [Period End],
    C.ClaimType                                 AS [Claim Type],
    C.Status,
    C.PendingAmount                             AS [Pending],
    C.ReceivedAmount                            AS [Received],
    ISNULL(C.ReceivedAmount, C.PendingAmount)   AS [Claim Amount],
    C.StatusUpdatedOn                           AS [Status Updated On],
    D.Units,
    D.UnitMonths                                AS [Unit Months],
    CAST(ROUND(D.RebateTotal, 2) AS decimal(12,2)) AS [Unit Detail Total],
    CAST(ROUND(D.RebateTotal, 2) AS decimal(12,2)) - ISNULL(C.ReceivedAmount, C.PendingAmount) AS [Difference],
    CASE
        WHEN D.UnitMonths IS NULL THEN 'No unit detail'
        WHEN ISNULL(C.ReceivedAmount, C.PendingAmount) IS NULL THEN 'No claim amount'
        WHEN ABS(ROUND(D.RebateTotal, 2) - ISNULL(C.ReceivedAmount, C.PendingAmount)) <= 0.05 THEN 'OK'
        ELSE 'Different'
    END                                         AS [Check Status]
FROM dbo.PTORebateClaim C
OUTER APPLY (
    SELECT COUNT(DISTINCT M.Unit) AS Units, COUNT(*) AS UnitMonths, SUM(M.Rebate) AS RebateTotal
    FROM dbo.PTORebateMonthly M
    WHERE M.RebateMonth BETWEEN C.PeriodStart AND C.PeriodEnd
    HAVING COUNT(*) > 0
) AS D;
GO
