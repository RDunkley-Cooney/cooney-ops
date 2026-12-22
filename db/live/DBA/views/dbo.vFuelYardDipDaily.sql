CREATE VIEW dbo.vFuelYardDipDaily AS
SELECT d.Site, d.DipDate, d.DipTime, d.Tank1L, d.Tank2L, d.TanksKeyed, d.TotalL, p.DipDate AS PrevDate, p.DipTime AS PrevTime, d.TotalL - p.TotalL AS ChangeL, d.Note, d.EnteredBy, d.EnteredAt
FROM (
    SELECT Site, DipDate, MAX(DipTime) AS DipTime,
           MAX(CASE WHEN TankNo = 1 THEN Litres END) AS Tank1L,
           MAX(CASE WHEN TankNo = 2 THEN Litres END) AS Tank2L,
           COUNT(*) AS TanksKeyed,
           CASE WHEN COUNT(*) = 2 THEN SUM(Litres) END AS TotalL,
           MAX(Note) AS Note, MAX(EnteredBy) AS EnteredBy, MAX(EnteredAt) AS EnteredAt
    FROM dbo.FuelYardDip GROUP BY Site, DipDate
) d
OUTER APPLY (
    SELECT TOP (1) x.DipDate, MAX(x.DipTime) AS DipTime, SUM(x.Litres) AS TotalL
    FROM dbo.FuelYardDip x WHERE x.Site = d.Site AND x.DipDate < d.DipDate
    GROUP BY x.DipDate HAVING COUNT(*) = 2 ORDER BY x.DipDate DESC
) p;
GO
