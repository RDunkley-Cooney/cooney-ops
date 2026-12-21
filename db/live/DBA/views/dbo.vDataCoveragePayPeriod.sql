CREATE VIEW dbo.vDataCoveragePayPeriod
AS
WITH W AS (SELECT MIN(CovDate) AS WFrom, MAX(CovDate) AS WTo FROM dbo.DataCoverageDriverDay),
PE AS (     -- pay periods per workbook
    SELECT P0.Workbook, P0.PayPeriodEnd AS PeriodEnd,
           ISNULL(DATEADD(day, 1, PV.PrevEnd), DATEADD(day, -13, P0.PayPeriodEnd)) AS PeriodStart
    FROM (SELECT DISTINCT Workbook, CAST(PayPeriodEnd AS date) AS PayPeriodEnd FROM dbo.DriverPaySettlement) P0
    OUTER APPLY (SELECT MAX(CAST(P1.PayPeriodEnd AS date)) AS PrevEnd FROM dbo.DriverPaySettlement P1
                 WHERE P1.Workbook = P0.Workbook AND CAST(P1.PayPeriodEnd AS date) < P0.PayPeriodEnd) PV
), PaidW AS (   -- who was paid in each period (any workbook)
    SELECT PE.PeriodStart, PE.PeriodEnd,
           CAST(UPPER(LTRIM(RTRIM(X.TMWDriverID))) AS varchar(20)) AS DriverID,
           MIN(S.DriverName) AS PaidName, MIN(X.EmpCode) AS EmpCode
    FROM dbo.DriverPaySettlement S
    JOIN PE ON PE.Workbook = S.Workbook AND PE.PeriodEnd = CAST(S.PayPeriodEnd AS date)
    LEFT JOIN dbo.vPayrollEmployeeName N ON N.Workbook = S.Workbook AND N.WorkbookName = S.DriverName
    LEFT JOIN dbo.PayrollEmployeeXref X ON X.EmpCode = N.EmpCode
    GROUP BY PE.PeriodStart, PE.PeriodEnd, CAST(UPPER(LTRIM(RTRIM(X.TMWDriverID))) AS varchar(20)),
             CASE WHEN X.TMWDriverID IS NULL THEN S.DriverName END
), Jn AS (      -- Paymate payroll journal, company tank drivers (2026-11-27 f)
    SELECT J.PeriodStart, J.PeriodEnd, J.EmpCode, J.EmployeeName,
           CAST(UPPER(LTRIM(RTRIM(X.TMWDriverID))) AS varchar(20)) AS DriverID
    FROM dbo.PayrollJournal J
    LEFT JOIN dbo.PayrollEmployeeXref X ON X.EmpCode = J.EmpCode
    WHERE J.Dept IN ('TKEAST', 'TKWEST') OR X.Dept IN ('TKEAST', 'TKWEST')
), Paid AS (    -- paid = on a workbook settlement or in the journal; which of the two it was on
    SELECT W0.PeriodStart, W0.PeriodEnd, W0.DriverID, W0.PaidName, W0.EmpCode, CAST(1 AS bit) AS OnWorkbook,
           CAST(CASE WHEN EXISTS (SELECT 1 FROM Jn WHERE Jn.PeriodEnd = W0.PeriodEnd
                                   AND (Jn.EmpCode = W0.EmpCode OR Jn.DriverID = W0.DriverID)) THEN 1 ELSE 0 END AS bit) AS InJournal,
           CAST(CASE WHEN EXISTS (SELECT 1 FROM dbo.PayrollJournal J2 WHERE J2.PeriodEnd = W0.PeriodEnd) THEN 1 ELSE 0 END AS bit) AS JournalLoaded
    FROM PaidW W0
    UNION ALL
    SELECT Jn.PeriodStart, Jn.PeriodEnd, Jn.DriverID, Jn.EmployeeName, Jn.EmpCode, CAST(0 AS bit), CAST(1 AS bit), CAST(1 AS bit)
    FROM Jn
    WHERE NOT EXISTS (SELECT 1 FROM PaidW W1 WHERE W1.PeriodEnd = Jn.PeriodEnd AND (W1.EmpCode = Jn.EmpCode OR W1.DriverID = Jn.DriverID))
      AND EXISTS (SELECT 1 FROM PaidW W2 WHERE W2.PeriodEnd = Jn.PeriodEnd)     -- only periods whose workbooks are in
), Periods AS (SELECT PeriodStart, PeriodEnd FROM PE UNION SELECT PeriodStart, PeriodEnd FROM Jn),
Act AS (        -- driver activity per period
    SELECT P.PeriodStart, P.PeriodEnd, D.DriverID,
           SUM(CAST(D.Worked AS int)) AS WorkedDays, SUM(CAST(D.Legs AS int)) AS LegsDays,
           SUM(CASE WHEN D.PSGps = 1 OR D.PNetGps = 1 THEN 1 ELSE 0 END) AS GpsDays,
           SUM(CAST(D.PerformX AS int)) AS PerformXDays, SUM(CAST(D.Inspection AS int)) AS InspectionDays
    FROM Periods P
    JOIN dbo.vDataCoverageDriverDay D ON D.CovDate >= P.PeriodStart AND D.CovDate <= P.PeriodEnd
    GROUP BY P.PeriodStart, P.PeriodEnd, D.DriverID
)
SELECT CAST('Driver' AS varchar(14)) AS Kind, CAST(ISNULL(Paid.DriverID, '') AS varchar(50)) AS DriverOrUnit, Paid.PaidName, Paid.EmpCode,
       Paid.PeriodStart, Paid.PeriodEnd, CAST(1 AS bit) AS Paid,
       A.WorkedDays, A.LegsDays, A.GpsDays, A.PerformXDays, A.InspectionDays,
       CAST(CASE WHEN Paid.DriverID IS NULL THEN 'Paid, no TMW ID'
                 WHEN ISNULL(A.WorkedDays, 0) = 0 THEN 'Paid, no activity'
                 WHEN A.LegsDays = 0 THEN 'Paid, no TMW legs'
                 WHEN A.GpsDays = 0 THEN 'Paid, no GPS login'
                 WHEN Paid.OnWorkbook = 0 THEN 'In journal, not on workbook'
                 WHEN Paid.JournalLoaded = 1 AND Paid.InJournal = 0 THEN 'On workbook, not in journal'
                 ELSE 'OK' END AS varchar(30)) AS Result
FROM Paid
CROSS JOIN W
LEFT JOIN Act A ON A.PeriodStart = Paid.PeriodStart AND A.PeriodEnd = Paid.PeriodEnd AND A.DriverID = Paid.DriverID
WHERE Paid.PeriodStart >= W.WFrom AND Paid.PeriodEnd <= W.WTo
UNION ALL
-- worked (TMW legs) in a period but on no settlement; company tank drivers only (brokers are paid by unit)
-- (2026-11-27 d) a TMW driver who is not in payroll at all: on a broker unit = an owner-operator's driver (paid
-- through the broker), else Not in payroll; only a payroll employee with no settlement is Worked, not paid
SELECT 'Driver', A.DriverID, NULL, X.EmpCode, A.PeriodStart, A.PeriodEnd, CAST(0 AS bit),
       A.WorkedDays, A.LegsDays, A.GpsDays, A.PerformXDays, A.InspectionDays,
       CAST(CASE WHEN X.EmpCode IS NOT NULL THEN 'Worked, not paid'
                 WHEN EXISTS (SELECT 1 FROM dbo.DataCoverageDriverDay DD
                   JOIN (SELECT DISTINCT CAST(CASE WHEN UPPER(LTRIM(RTRIM(Unit))) LIKE '%[0-9]T'
                                                   THEN LEFT(UPPER(LTRIM(RTRIM(Unit))), LEN(UPPER(LTRIM(RTRIM(Unit)))) - 1)
                                                   ELSE UPPER(LTRIM(RTRIM(Unit))) END AS varchar(20)) AS UnitKey
                         FROM dbo.BrokerPaySettlement WHERE NULLIF(LTRIM(RTRIM(Unit)), '') IS NOT NULL) BU ON BU.UnitKey = DD.LegTractor
                   WHERE DD.DriverID = A.DriverID AND DD.CovDate >= A.PeriodStart AND DD.CovDate <= A.PeriodEnd) OR EXISTS (SELECT 1 FROM dbo.DataCoverageDriverStatus DS WHERE DS.DriverID = A.DriverID AND DS.ICDriver = 1) THEN 'Broker driver'
                 ELSE 'Not in payroll' END AS varchar(30))
FROM Act A
CROSS JOIN W
OUTER APPLY (SELECT TOP 1 P.EmpCode, P.Dept FROM dbo.PayrollEmployeeXref P
             WHERE UPPER(P.TMWDriverID) = A.DriverID ORDER BY P.Active DESC, P.EmpCode) X
WHERE A.LegsDays > 0 AND A.PeriodStart >= W.WFrom AND A.PeriodEnd <= W.WTo
  AND ISNULL(X.Dept, '') <> 'BROKERS'
  AND NOT (EXISTS (SELECT 1 FROM dbo.ServiceDriverMap SM WHERE UPPER(LTRIM(RTRIM(SM.TMWDriverID))) = A.DriverID))
  AND NOT EXISTS (SELECT 1 FROM Paid WHERE Paid.PeriodStart = A.PeriodStart AND Paid.PeriodEnd = A.PeriodEnd AND Paid.DriverID = A.DriverID)
UNION ALL
SELECT 'Broker unit', BP.Unit, NULL, NULL, BP.PeriodStart, BP.PeriodEnd,
       CAST(1 AS bit), A.WorkedDays, A.LegsDays, A.GpsDays, A.PerformXDays, A.InspectionDays,
       CAST(CASE WHEN ISNULL(A.WorkedDays, 0) = 0 THEN 'Paid, no activity'
                 WHEN A.WorkedDays > 0 AND A.GpsDays = 0 THEN 'Paid, no GPS'
                 ELSE 'OK' END AS varchar(30))
FROM (
    SELECT B0.Unit, B0.UnitKey, B0.PayPeriodEnd AS PeriodEnd,
           ISNULL(DATEADD(day, 1, PV.PrevEnd), DATEADD(day, -13, B0.PayPeriodEnd)) AS PeriodStart
    FROM (SELECT DISTINCT CAST(LTRIM(RTRIM(Unit)) AS varchar(20)) AS Unit,
                 CAST(CASE WHEN UPPER(LTRIM(RTRIM(Unit))) LIKE '%[0-9]T' THEN LEFT(UPPER(LTRIM(RTRIM(Unit))), LEN(UPPER(LTRIM(RTRIM(Unit)))) - 1)
                           ELSE UPPER(LTRIM(RTRIM(Unit))) END AS varchar(20)) AS UnitKey,
                 CAST(PayPeriodEnd AS date) AS PayPeriodEnd
          FROM dbo.BrokerPaySettlement WHERE NULLIF(LTRIM(RTRIM(Unit)), '') IS NOT NULL) B0
    OUTER APPLY (SELECT MAX(CAST(B1.PayPeriodEnd AS date)) AS PrevEnd FROM dbo.BrokerPaySettlement B1
                 WHERE CAST(B1.PayPeriodEnd AS date) < B0.PayPeriodEnd) PV
) BP
CROSS JOIN W
OUTER APPLY (SELECT SUM(CASE WHEN U.Worked = 1 OR U.Legs = 1 OR U.PSMoved = 1 OR U.PNetMoved = 1 THEN 1 ELSE 0 END) AS WorkedDays,   -- activity (g): worked, or a leg / movement (broker trucks may have their own ELD)
                    SUM(CAST(U.Legs AS int)) AS LegsDays,
                    SUM(CASE WHEN U.PSGps = 1 OR U.PNetGps = 1 THEN 1 ELSE 0 END) AS GpsDays,
                    SUM(CAST(U.PerformX AS int)) AS PerformXDays, SUM(CAST(U.Inspection AS int)) AS InspectionDays
             FROM dbo.vDataCoverageUnitDay U
             WHERE U.UnitKey = BP.UnitKey AND U.CovDate >= BP.PeriodStart AND U.CovDate <= BP.PeriodEnd) A
WHERE BP.PeriodStart >= W.WFrom AND BP.PeriodEnd <= W.WTo
UNION ALL
SELECT 'Service driver', CAST(COALESCE(UPPER(LTRIM(RTRIM(M.TMWDriverID))), S.DriverName) AS varchar(50)),
       S.DriverName + ' (' + I.InvoiceNumber + ')', NULL, I.PeriodStart, I.PeriodEnd, CAST(1 AS bit),
       A.WorkedDays, A.LegsDays, A.GpsDays, A.PerformXDays, A.InspectionDays,
       CAST(CASE WHEN NULLIF(LTRIM(RTRIM(M.TMWDriverID)), '') IS NULL THEN 'Not mapped'
                 WHEN ISNULL(A.WorkedDays, 0) = 0 THEN 'Billed, no activity'
                 WHEN B.Days > 0 THEN 'Billed, no activity: ' + CAST(B.Days AS varchar(5)) + ' days'
                 WHEN C.Days > 0 THEN 'Worked, not billed: ' + CAST(C.Days AS varchar(5)) + ' days'
                 ELSE 'OK' END AS varchar(30))
FROM (SELECT InvoiceID, Vendor, DriverName FROM dbo.ServiceDriverShift GROUP BY InvoiceID, Vendor, DriverName) S
JOIN dbo.ServiceDriverInvoice I ON I.InvoiceID = S.InvoiceID
LEFT JOIN dbo.ServiceDriverMap M ON M.Vendor = S.Vendor AND M.DriverName = S.DriverName
CROSS JOIN W
OUTER APPLY (SELECT SUM(CASE WHEN D.Legs = 1 OR D.PSGps = 1 OR D.PNetGps = 1 OR D.PerformX = 1 OR D.Inspection = 1 THEN 1 ELSE 0 END) AS WorkedDays,
                    SUM(CAST(D.Legs AS int)) AS LegsDays,
                    SUM(CASE WHEN D.PSGps = 1 OR D.PNetGps = 1 THEN 1 ELSE 0 END) AS GpsDays,
                    SUM(CAST(D.PerformX AS int)) AS PerformXDays, SUM(CAST(D.Inspection AS int)) AS InspectionDays
             FROM dbo.DataCoverageDriverDay D
             WHERE D.DriverID = UPPER(LTRIM(RTRIM(M.TMWDriverID))) AND D.CovDate >= I.PeriodStart AND D.CovDate <= I.PeriodEnd) A
OUTER APPLY (SELECT COUNT(DISTINCT SH.WorkDate) AS Days      -- billed days with nothing on the day (or the next, if overnight)
             FROM dbo.ServiceDriverShift SH
             WHERE SH.InvoiceID = S.InvoiceID AND SH.DriverName = S.DriverName
               AND NOT EXISTS (SELECT 1 FROM dbo.DataCoverageDriverDay D
                               WHERE D.DriverID = UPPER(LTRIM(RTRIM(M.TMWDriverID)))
                                 AND D.CovDate >= SH.WorkDate AND D.CovDate <= DATEADD(day, CASE WHEN SH.Overnight = 1 THEN 1 ELSE 0 END, SH.WorkDate)
                                 AND (D.Legs = 1 OR D.PSGps = 1 OR D.PNetGps = 1 OR D.PerformX = 1 OR D.Inspection = 1))) B
OUTER APPLY (SELECT COUNT(*) AS Days                          -- worked days in the period that no shift covers (any invoice)
             FROM dbo.DataCoverageDriverDay D
             WHERE D.DriverID = UPPER(LTRIM(RTRIM(M.TMWDriverID))) AND D.CovDate >= I.PeriodStart AND D.CovDate <= I.PeriodEnd
               AND (D.Legs = 1 OR D.PerformX = 1 OR D.Inspection = 1 OR D.PSGps = 1)
               AND NOT EXISTS (SELECT 1 FROM dbo.ServiceDriverShift SH2
                               JOIN dbo.ServiceDriverMap M2 ON M2.Vendor = SH2.Vendor AND M2.DriverName = SH2.DriverName
                               WHERE UPPER(LTRIM(RTRIM(M2.TMWDriverID))) = D.DriverID
                                 AND (SH2.WorkDate = D.CovDate OR (SH2.Overnight = 1 AND DATEADD(day, 1, SH2.WorkDate) = D.CovDate)))) C
WHERE I.PeriodStart >= W.WFrom AND I.PeriodEnd <= W.WTo;
GO
