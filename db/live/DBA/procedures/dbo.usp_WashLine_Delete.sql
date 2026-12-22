CREATE PROCEDURE dbo.usp_WashLine_Delete @LineID int
AS
BEGIN
    SET NOCOUNT ON;
    SET ANSI_WARNINGS ON; SET ANSI_PADDING ON; SET CONCAT_NULL_YIELDS_NULL ON; SET ARITHABORT ON;
    DECLARE @InvoiceID int;
    SELECT @InvoiceID = InvoiceID FROM dbo.WashLine WHERE LineID = @LineID;
    IF @InvoiceID IS NULL BEGIN RAISERROR('That wash line no longer exists.', 16, 1); RETURN; END
    DELETE FROM dbo.WashLine WHERE LineID = @LineID;

    UPDATE I
    SET FirstWashDate = C.FirstDate, LastWashDate = C.LastDate, TruckUnits = ISNULL(C.Trucks, 0), TrailerUnits = ISNULL(C.Trailers, 0), UnitCount = ISNULL(C.Units, 0), UpdatedDateTime = GETDATE()
    FROM dbo.WashInvoice I
    LEFT JOIN (SELECT L.InvoiceID, MIN(L.WashDate) AS FirstDate, MAX(L.WashDate) AS LastDate,
                      SUM(CASE WHEN L.AssetType = 'Truck' THEN 1 ELSE 0 END) AS Trucks,
                      SUM(CASE WHEN L.AssetType = 'Trailer' THEN 1 ELSE 0 END) AS Trailers,
                      COUNT(*) AS Units
               FROM dbo.WashLine L WHERE L.InvoiceID = @InvoiceID GROUP BY L.InvoiceID) AS C ON C.InvoiceID = I.InvoiceID
    WHERE I.InvoiceID = @InvoiceID;
    SELECT @InvoiceID AS InvoiceID;
END
GO
