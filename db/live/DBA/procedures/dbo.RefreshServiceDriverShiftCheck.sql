-- @InvoiceID given: recalculate that invoice.  No parameter: every invoice that has no saved copy yet, plus recent ones (period ended
-- within @RecentDays) whose copy is more than @MaxAgeHours old.
CREATE PROCEDURE dbo.RefreshServiceDriverShiftCheck
    @InvoiceID int = NULL, @RecentDays int = 30, @MaxAgeHours int = 6
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @todo TABLE (InvoiceID int PRIMARY KEY, Vendor varchar(50) NOT NULL, InvoiceNumber varchar(50) NOT NULL);
    IF @InvoiceID IS NOT NULL
        INSERT @todo SELECT InvoiceID, Vendor, InvoiceNumber FROM dbo.ServiceDriverInvoice WHERE InvoiceID = @InvoiceID;
    ELSE
        INSERT @todo
        SELECT i.InvoiceID, i.Vendor, i.InvoiceNumber FROM dbo.ServiceDriverInvoice i
        WHERE NOT EXISTS (SELECT 1 FROM dbo.ServiceDriverShiftCheckSnap s WHERE s.Vendor = i.Vendor AND s.InvoiceNumber = i.InvoiceNumber)
           OR (SELECT MAX(s.CheckedAt) FROM dbo.ServiceDriverShiftCheckSnap s WHERE s.Vendor = i.Vendor AND s.InvoiceNumber = i.InvoiceNumber) < (SELECT modify_date FROM sys.objects WHERE object_id = OBJECT_ID('dbo.vServiceDriverShiftCheck'))
           OR (i.PeriodEnd >= DATEADD(day, -@RecentDays, CAST(GETDATE() AS date))
               AND (SELECT MAX(s.CheckedAt) FROM dbo.ServiceDriverShiftCheckSnap s WHERE s.Vendor = i.Vendor AND s.InvoiceNumber = i.InvoiceNumber) < DATEADD(hour, -@MaxAgeHours, SYSDATETIME()));

    DECLARE @id int, @v varchar(50), @n varchar(50);
    WHILE EXISTS (SELECT 1 FROM @todo)
    BEGIN
        SELECT TOP 1 @id = InvoiceID, @v = Vendor, @n = InvoiceNumber FROM @todo ORDER BY InvoiceID;
        BEGIN TRY
            BEGIN TRANSACTION;
            DELETE FROM dbo.ServiceDriverShiftCheckSnap WHERE Vendor = @v AND InvoiceNumber = @n;
            INSERT INTO dbo.ServiceDriverShiftCheckSnap
                (ShiftID, Vendor, InvoiceNumber, [Work Date], [Driver], [Full Name], [TMW Driver ID], [PNet Driver ID], [Shift Start], [Shift End], Overnight, Hours,
                 [Stops In Shift], [Stops Outside Shift], Pickups, Deliveries, [First Stop], [Last Stop], Tractor, [GPS First], [GPS Last], [GPS Records], [GPS Vehicles],
                 [GPS Hours], [Hours Over GPS], [First Moving], [Last Moving], [Pre-trip Min], [Post-trip Min], [Start To Moving Min], [Stopped To End Min], [Driving Span Hours], [Ignition On Records], [Start Gap Min], [End Gap Min], [Check Status])
            SELECT ShiftID, Vendor, InvoiceNumber, [Work Date], [Driver], [Full Name], [TMW Driver ID], [PNet Driver ID], [Shift Start], [Shift End], Overnight, Hours,
                   [Stops In Shift], [Stops Outside Shift], Pickups, Deliveries, [First Stop], [Last Stop], Tractor, [GPS First], [GPS Last], [GPS Records], [GPS Vehicles],
                   [GPS Hours], [Hours Over GPS], [First Moving], [Last Moving], [Pre-trip Min], [Post-trip Min], [Start To Moving Min], [Stopped To End Min], [Driving Span Hours], [Ignition On Records], [Start Gap Min], [End Gap Min], [Check Status]
            FROM dbo.vServiceDriverShiftCheck WHERE Vendor = @v AND InvoiceNumber = @n;
            -- TMW legs around each shift (3 hours either side of the billed hours, like the GPS window). Positive gaps follow the GPS convention:
            -- start gap = minutes from the billed start to the first leg start; end gap = minutes from the last leg end to the billed end.
            IF OBJECT_ID('dbo.OrderLegs', 'U') IS NOT NULL
                UPDATE s SET [Leg Count] = x.n, [Leg Loaded Mi] = x.lm, [Leg Empty Mi] = x.em, [Leg First Start] = x.fs, [Leg Last End] = x.le,
                             [Leg Start Gap Min] = DATEDIFF(minute, s.[Shift Start], x.fs), [Leg End Gap Min] = DATEDIFF(minute, x.le, s.[Shift End])
                FROM dbo.ServiceDriverShiftCheckSnap s
                CROSS APPLY (SELECT COUNT(*) AS n, SUM(l.[Loaded Miles]) AS lm, SUM(l.[Empty Miles]) AS em, MIN(l.[Leg Start]) AS fs, MAX(ISNULL(l.[Leg End], SYSDATETIME())) AS le
                               FROM dbo.OrderLegs l
                              WHERE l.[Driver ID] = s.[TMW Driver ID] AND l.[Leg Start] < DATEADD(hour, 3, s.[Shift End])
                                AND ISNULL(l.[Leg End], SYSDATETIME()) > DATEADD(hour, -3, s.[Shift Start])) x
                WHERE s.Vendor = @v AND s.InvoiceNumber = @n AND ISNULL(s.[TMW Driver ID], '') <> '';
            COMMIT TRANSACTION;
        END TRY
        BEGIN CATCH
            IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
            DECLARE @msg nvarchar(2000) = ERROR_MESSAGE();
            RAISERROR('RefreshServiceDriverShiftCheck failed for invoice %s: %s', 16, 1, @n, @msg);
            RETURN;
        END CATCH;
        DELETE FROM @todo WHERE InvoiceID = @id;
    END
END
GO
