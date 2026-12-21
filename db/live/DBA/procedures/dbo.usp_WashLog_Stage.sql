CREATE PROCEDURE dbo.usp_WashLog_Stage
    @LoadID     uniqueidentifier,
    @Xml        xml         -- <r><l t="Truck" s="2026" n="12" d="2026-09-12" u="2054" i="5523" v="Done-Right Cleaners - Prescott"/>...</r>
AS
BEGIN
    SET NOCOUNT ON;
    INSERT INTO dbo.WashLogStage (LoadID, AssetType, SheetName, SourceRow, WashDate, Unit, InvoiceNumber, VendorName)
    SELECT @LoadID,
           X.l.value('@t', 'varchar(7)'),
           X.l.value('@s', 'varchar(50)'),
           X.l.value('@n', 'int'),
           X.l.value('@d', 'date'),
           X.l.value('@u', 'varchar(10)'),
           NULLIF(LTRIM(RTRIM(X.l.value('@i', 'varchar(30)'))), ''),
           NULLIF(LTRIM(RTRIM(X.l.value('@v', 'varchar(100)'))), '')
    FROM @Xml.nodes('/r/l') AS X (l);
    SELECT @@ROWCOUNT AS Staged;
END
GO
