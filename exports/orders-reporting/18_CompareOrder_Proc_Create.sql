/*
    dbo.usp_CompareOrder -- check one order against the source. Run on CnySQL1 in DBA.

    Shows the order's amounts as they are in the SOURCE (SRVSQL, via the
    SRVSQL_Reporting linked server, with NONE of the export's filters applied)
    next to what is in dbo.OrdersReporting, plus a Difference row. If the order
    is in the source but not in the table, the source row shows its Order
    Status / RevType1 so you can see which export filter excluded it.

        EXEC dbo.usp_CompareOrder @OrderNumber = '12345';

    Run it as sa or reporting_svc (the logins mapped on the linked server).
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.usp_CompareOrder', 'P') IS NOT NULL DROP PROCEDURE dbo.usp_CompareOrder;
GO

CREATE PROCEDURE dbo.usp_CompareOrder
    @OrderNumber varchar(20)
AS
BEGIN
    SET NOCOUNT ON;

    -- The number is placed inside a pass-through query string, so only allow
    -- plain order-number characters.
    IF @OrderNumber IS NULL OR @OrderNumber LIKE '%[^A-Za-z0-9-]%'
    BEGIN
        RAISERROR('Order number may only contain letters, digits and dashes.', 16, 1);
        RETURN;
    END

    CREATE TABLE #Src (
        [Order Number]        varchar(20),
        [Delivery Date Only]  date,
        [Order Status]        varchar(10),
        [RevType1]            varchar(10),
        [Line Haul Revenue]   decimal(18, 2),
        [Fuel Surcharge]      decimal(18, 2),
        [Accessorial Revenue Tax Out] decimal(18, 2),
        [Billed Miles]        decimal(10, 2),
        [Total Weight]        decimal(10, 2)
    );

    DECLARE @inner nvarchar(max) =
        N'SELECT CAST([Order Number] AS varchar(20)) AS [Order Number], [Delivery Date Only], '
      + N'[Order Status], [RevType1], [Line Haul Revenue], [Fuel Surcharge], [Accessorial Revenue Tax Out], [Billed Miles], [Total Weight] '
      + N'FROM [Transit_Live].[dbo].[vTTSTMW_OrderandInvoiceInformation_Custom] '
      + N'WHERE CAST([Order Number] AS varchar(20)) = ''' + @OrderNumber + N'''';

    DECLARE @sql nvarchar(max) =
        N'INSERT INTO #Src SELECT * FROM OPENQUERY(SRVSQL_Reporting, '''
      + REPLACE(@inner, '''', '''''') + N''')';

    EXEC sp_executesql @sql;

    ;WITH Tgt AS (
        SELECT [Order Number], [Delivery Date Only],
               CAST(NULL AS varchar(10)) AS [Order Status], CAST(NULL AS varchar(10)) AS [RevType1],
               [Line Haul Revenue], [Fuel Surcharge], [Accessorial Revenue Tax Out], [Billed Miles], [Total Weight]
        FROM dbo.OrdersReporting
        WHERE [Order Number] = @OrderNumber
    )
    SELECT 1 AS Sort, 'Source (SRVSQL)' AS [Where], * FROM #Src
    UNION ALL
    SELECT 2, 'OrdersReporting', * FROM Tgt
    UNION ALL
    SELECT 3, 'Difference (source - table)', @OrderNumber, NULL, NULL, NULL,
           ISNULL((SELECT SUM([Line Haul Revenue]) FROM #Src), 0) - ISNULL((SELECT SUM([Line Haul Revenue]) FROM Tgt), 0),
           ISNULL((SELECT SUM([Fuel Surcharge])    FROM #Src), 0) - ISNULL((SELECT SUM([Fuel Surcharge])    FROM Tgt), 0),
           ISNULL((SELECT SUM([Accessorial Revenue Tax Out]) FROM #Src), 0) - ISNULL((SELECT SUM([Accessorial Revenue Tax Out]) FROM Tgt), 0),
           ISNULL((SELECT SUM([Billed Miles])      FROM #Src), 0) - ISNULL((SELECT SUM([Billed Miles])      FROM Tgt), 0),
           ISNULL((SELECT SUM([Total Weight])      FROM #Src), 0) - ISNULL((SELECT SUM([Total Weight])      FROM Tgt), 0)
    ORDER BY Sort;
END
GO

GRANT EXECUTE ON dbo.usp_CompareOrder TO [reporting_svc];
GO
