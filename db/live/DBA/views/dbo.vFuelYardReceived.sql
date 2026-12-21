CREATE VIEW dbo.vFuelYardReceived
AS
SELECT T.FuelYardTransID, T.AccessID, T.PCUID, T.TankID, TK.TankCode, TK.Description AS TankDescription,
       CAST(COALESCE(TN.TankName, NULLIF(LTRIM(RTRIM(TK.TankCode)), ''), 'Tank ' + CAST(T.TankID AS varchar(10))) AS varchar(50)) AS TankName,
       CAST(CASE WHEN UPPER(L.Location) LIKE '%BELLEVILLE%' OR UPPER(L.City) LIKE '%BELLEVILLE%' THEN 'BELLEVILLE'
                 WHEN UPPER(L.Location) LIKE '%BRANTFORD%' OR UPPER(L.City) LIKE '%BRANTFORD%' THEN 'BRANTFORD'
                 ELSE UPPER(ISNULL(LTRIM(RTRIM(L.Location)), 'UNKNOWN')) END AS varchar(30)) AS Site,
       CAST(CASE WHEN P.Product LIKE '%DEF%' OR P.Product LIKE '%EXHAUST%' OR P.Product LIKE '%UREA%' OR P.Product LIKE '%BLUE%'
                 THEN 'DEF' ELSE 'Diesel' END AS varchar(10)) AS ProductType,
       T.TransDateTime AS ReceivedAt, CAST(T.TransDateTime AS date) AS ReceivedDate,
       CAST(T.FuelReceived AS decimal(12, 2)) AS Litres, T.Processed
FROM dbo.FuelYardTrans AS T
LEFT JOIN dbo.FuelYardTank AS TK ON TK.TankID = T.TankID
LEFT JOIN dbo.FuelYardPCU AS PC ON PC.PCUID = T.PCUID
LEFT JOIN dbo.FuelYardLocation AS L ON L.LocationID = COALESCE(TK.LocationID, PC.LocationID)
LEFT JOIN dbo.FuelYardProduct AS P ON P.ProductID = TK.ProductID
LEFT JOIN dbo.FuelYardTankName AS TN ON TN.TankID = T.TankID
WHERE T.FuelReceived > 0;
GO
