CREATE VIEW dbo.vFuelLoadedThrough
AS
SELECT S.Source, S.LoadedThrough, S.LastRowLoadedAt, S.TaskNumber, T.Name AS TaskName,
       T.LastChecked AS LastImportRunAt, T.LastStatus AS LastImportStatus
FROM (
    SELECT CAST('CardFile' AS varchar(20)) AS Source, MAX(PurchaseDate) AS LoadedThrough, MAX(ImportDateTime) AS LastRowLoadedAt, 3 AS TaskNumber
    FROM dbo.FuelDetail
    UNION ALL
    SELECT 'TaxGrid', MAX(CAST(PeriodEndDate AS date)), MAX(ImportDateTime), 3 FROM dbo.FuelTaxData
    UNION ALL
    SELECT F.Source, MAX(F.TransDate), MAX(COALESCE(F.UpdatedAt, F.LoadedAt)), 31
    FROM dbo.FuelTransaction AS F
    WHERE F.Source IN ('PetroPass', 'YardPump', 'Stinson', 'Esso', 'Ultramar')
    GROUP BY F.Source
) AS S
LEFT JOIN dbo.TaskHeader AS T ON T.taskNumber = S.TaskNumber;
GO
