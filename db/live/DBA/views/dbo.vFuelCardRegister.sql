CREATE VIEW dbo.vFuelCardRegister
AS
SELECT R.FuelCardRegisterID, R.Supplier, R.CardNumber, RIGHT(R.CardNumber, 6) AS CardLast6, R.CardLast,
       R.HolderName,
       -- "Langevin, Hubert (O/O)" -> "Hubert Langevin"
       CAST(CASE WHEN R.HolderName IS NULL THEN NULL
                 WHEN CHARINDEX(',', N.Clean) > 0 THEN LTRIM(RTRIM(SUBSTRING(N.Clean, CHARINDEX(',', N.Clean) + 1, 100))) + N' ' + LTRIM(RTRIM(LEFT(N.Clean, CHARINDEX(',', N.Clean) - 1)))
                 ELSE N.Clean END AS nvarchar(100)) AS DriverName,
       R.DriverType, R.VehicleNumber, R.Issued, R.Status, R.Notes, R.Source, R.SheetName, R.SheetRow, R.SourceFile, R.UpdatedBy, R.UpdatedAt
FROM dbo.FuelCardRegister R
CROSS APPLY (SELECT LTRIM(RTRIM(CASE WHEN CHARINDEX('(', R.HolderName) > 0 THEN LEFT(R.HolderName, CHARINDEX('(', R.HolderName) - 1) ELSE R.HolderName END)) AS Clean) N;
GO
