CREATE PROCEDURE dbo.usp_WashLog_Merge
    @LoadID     uniqueidentifier,
    @SourceFile varchar(260) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @VendorsAdded int = 0, @InvoicesAdded int = 0, @LinesAdded int = 0, @LinesStaged int, @NewVendors varchar(2000);

    DELETE FROM dbo.WashLogStage WHERE StagedAt < DATEADD(day, -1, GETDATE());   -- abandoned uploads
    SELECT @LinesStaged = COUNT(*) FROM dbo.WashLogStage WHERE LoadID = @LoadID;

    -- No vendor -> Unknown; no invoice # -> NOINV-yyyymmdd (one per vendor per date)
    UPDATE dbo.WashLogStage SET VendorName = 'Unknown' WHERE LoadID = @LoadID AND VendorName IS NULL;

    -- New vendor names (not a vendor and not an alias)
    DECLARE @New TABLE (VendorName varchar(100));
    INSERT INTO dbo.WashVendor (VendorName)
    OUTPUT INSERTED.VendorName INTO @New
    SELECT DISTINCT S.VendorName
    FROM dbo.WashLogStage S
    WHERE S.LoadID = @LoadID
      AND NOT EXISTS (SELECT 1 FROM dbo.WashVendor V WHERE V.VendorName = S.VendorName)
      AND NOT EXISTS (SELECT 1 FROM dbo.WashVendorAlias A WHERE A.AliasName = S.VendorName);
    SET @VendorsAdded = @@ROWCOUNT;
    SET @NewVendors = STUFF((SELECT ', ' + VendorName FROM @New ORDER BY VendorName FOR XML PATH('')), 1, 2, '');

    UPDATE S SET VendorID = COALESCE(A.VendorID, V.VendorID)
    FROM dbo.WashLogStage S
    LEFT JOIN dbo.WashVendorAlias A ON A.AliasName = S.VendorName
    LEFT JOIN dbo.WashVendor V ON V.VendorName = S.VendorName
    WHERE S.LoadID = @LoadID;

    -- New invoices
    INSERT INTO dbo.WashInvoice (VendorID, InvoiceNumber, NoInvoiceNumber, SourceFile)
    SELECT X.VendorID, X.InvoiceNumber, X.NoInv, @SourceFile
    FROM (SELECT DISTINCT S.VendorID,
                 ISNULL(S.InvoiceNumber, 'NOINV-' + CONVERT(varchar(8), S.WashDate, 112)) AS InvoiceNumber,
                 CASE WHEN S.InvoiceNumber IS NULL THEN 1 ELSE 0 END AS NoInv
          FROM dbo.WashLogStage S WHERE S.LoadID = @LoadID) AS X
    WHERE NOT EXISTS (SELECT 1 FROM dbo.WashInvoice I WHERE I.VendorID = X.VendorID AND I.InvoiceNumber = X.InvoiceNumber);
    SET @InvoicesAdded = @@ROWCOUNT;

    -- Lines: the Nth listing of the same unit + date + invoice is Occurrence N,
    -- so a re-upload of the same log matches what is already there
    INSERT INTO dbo.WashLine (InvoiceID, AssetType, Unit, WashDate, Occurrence, SheetName, SourceRow, SourceFile)
    SELECT Y.InvoiceID, Y.AssetType, Y.Unit, Y.WashDate, Y.Occ, Y.SheetName, Y.SourceRow, @SourceFile
    FROM (
        SELECT I.InvoiceID, S.AssetType, S.Unit, S.WashDate, S.SheetName, S.SourceRow,
               ROW_NUMBER() OVER (PARTITION BY I.InvoiceID, S.AssetType, S.Unit, S.WashDate ORDER BY S.SheetName, S.SourceRow) AS Occ
        FROM dbo.WashLogStage S
        JOIN dbo.WashInvoice I ON I.VendorID = S.VendorID
                              AND I.InvoiceNumber = ISNULL(S.InvoiceNumber, 'NOINV-' + CONVERT(varchar(8), S.WashDate, 112))
        WHERE S.LoadID = @LoadID
    ) AS Y
    WHERE Y.Occ <= 255
      AND NOT EXISTS (SELECT 1 FROM dbo.WashLine L
                      WHERE L.InvoiceID = Y.InvoiceID AND L.AssetType = Y.AssetType AND L.Unit = Y.Unit
                        AND L.WashDate = Y.WashDate AND L.Occurrence = Y.Occ);
    SET @LinesAdded = @@ROWCOUNT;

    -- Invoice dates and unit counts from all their lines
    UPDATE I
    SET FirstWashDate = C.FirstDate, LastWashDate = C.LastDate,
        TruckUnits = C.Trucks, TrailerUnits = C.Trailers, UnitCount = C.Units
    FROM dbo.WashInvoice I
    JOIN (SELECT L.InvoiceID, MIN(L.WashDate) AS FirstDate, MAX(L.WashDate) AS LastDate,
                 SUM(CASE WHEN L.AssetType = 'Truck' THEN 1 ELSE 0 END) AS Trucks,
                 SUM(CASE WHEN L.AssetType = 'Trailer' THEN 1 ELSE 0 END) AS Trailers,
                 COUNT(*) AS Units
          FROM dbo.WashLine L
          WHERE L.InvoiceID IN (SELECT I2.InvoiceID FROM dbo.WashLogStage S
                                JOIN dbo.WashInvoice I2 ON I2.VendorID = S.VendorID
                                 AND I2.InvoiceNumber = ISNULL(S.InvoiceNumber, 'NOINV-' + CONVERT(varchar(8), S.WashDate, 112))
                                WHERE S.LoadID = @LoadID)
          GROUP BY L.InvoiceID) AS C ON C.InvoiceID = I.InvoiceID;

    DELETE FROM dbo.WashLogStage WHERE LoadID = @LoadID;

    SELECT @LinesStaged AS LinesInFile, @LinesAdded AS LinesAdded, @LinesStaged - @LinesAdded AS LinesAlreadyLoaded,
           @InvoicesAdded AS InvoicesAdded, @VendorsAdded AS VendorsAdded, @NewVendors AS NewVendors;
END
GO
