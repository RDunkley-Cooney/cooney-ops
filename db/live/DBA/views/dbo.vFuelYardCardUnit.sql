CREATE VIEW dbo.vFuelYardCardUnit
AS
SELECT M.FuelYardCardUnitID, M.VehicleCard, M.PumpUnit, M.UnitNumber, M.FromDate, M.ToDate, M.Source, M.Matches, M.Note,
       D.DriverName, D.LastFill, M.UpdatedBy, M.UpdatedAt
FROM dbo.FuelYardCardUnit M
OUTER APPLY (SELECT TOP (1) F.DriverName, F.TransDate AS LastFill FROM dbo.FuelTransaction F
             WHERE F.Source = 'YardPump' AND F.VehicleCard = M.VehicleCard ORDER BY F.TransDate DESC) D;
GO
