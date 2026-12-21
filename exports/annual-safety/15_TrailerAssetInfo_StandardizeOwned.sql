/*
    One-time cleanup: standardize [Owned] on 'Company'. Run on CnySQL1 in DBA.
    The refresh proc (script 14) now inserts 'Company' for company units; the
    MERGE never updates existing rows, so rows already loaded as 'Owned' need
    this. Safe to re-run. Add more variants to the IN list if the check shows
    others.
*/

USE [DBA];
GO

SELECT [Owned], COUNT(*) AS Units FROM dbo.TrailerAssetInfo GROUP BY [Owned];   -- before

UPDATE dbo.TrailerAssetInfo
SET [Owned] = 'Company'
WHERE [Owned] IN ('Owned', 'Company Owned', 'Company-Owned', 'Co');

SELECT [Owned], COUNT(*) AS Units FROM dbo.TrailerAssetInfo GROUP BY [Owned];   -- after
GO
