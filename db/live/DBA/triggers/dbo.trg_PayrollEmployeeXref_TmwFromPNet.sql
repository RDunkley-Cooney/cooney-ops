CREATE TRIGGER dbo.trg_PayrollEmployeeXref_TmwFromPNet ON dbo.PayrollEmployeeXref
WITH EXECUTE AS OWNER
AFTER INSERT, UPDATE
AS
BEGIN
    SET NOCOUNT ON;
    UPDATE x SET TMWDriverID = LTRIM(RTRIM(x.PNetDriverID))
    FROM dbo.PayrollEmployeeXref x
    JOIN inserted i ON i.EmpCode = x.EmpCode AND ISNULL(i.Workbook, '') = ISNULL(x.Workbook, '') AND ISNULL(i.PNetDriverID, '') = ISNULL(x.PNetDriverID, '')
    WHERE ISNULL(LTRIM(RTRIM(x.PNetDriverID)), '') <> '' AND ISNULL(LTRIM(RTRIM(x.TMWDriverID)), '') = '';
END;
GO
