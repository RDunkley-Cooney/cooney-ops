/*
    Run on SRVSQL BEFORE deploying OrderLegs (04i / 07). Lists the TMW
    columns the legs refresh reads. Every row should say "found"; send back
    any "MISSING" and the refresh is adjusted before it goes in.
*/
USE [Transit_Live];
GO

SELECT X.TableName, X.ColumnName,
       CASE WHEN COL_LENGTH('dbo.' + X.TableName, X.ColumnName) IS NULL THEN 'MISSING' ELSE 'found' END AS Result
FROM (VALUES
    ('legheader', 'lgh_number'), ('legheader', 'mov_number'), ('legheader', 'ord_hdrnumber'),
    ('legheader', 'lgh_outstatus'), ('legheader', 'lgh_startdate'), ('legheader', 'lgh_enddate'),
    ('legheader', 'lgh_tractor'), ('legheader', 'lgh_primary_trailer'), ('legheader', 'lgh_driver1'),
    ('legheader', 'lgh_carrier'), ('legheader', 'cmp_id_start'), ('legheader', 'cmp_id_end'),
    ('stops', 'lgh_number'), ('stops', 'stp_type'), ('stops', 'stp_loadstatus'), ('stops', 'stp_lgh_mileage'),
    ('company', 'cmp_name'), ('company', 'cmp_state'),
    ('manpowerprofile', 'mpp_firstname'), ('manpowerprofile', 'mpp_lastname'), ('manpowerprofile', 'mpp_type1')
) AS X (TableName, ColumnName)
ORDER BY Result DESC, X.TableName, X.ColumnName;
GO

-- What the leg statuses and stop load statuses look like (to confirm empty-move handling)
SELECT lgh_outstatus, COUNT(*) AS Legs,
       SUM(CASE WHEN ord_hdrnumber = 0 THEN 1 ELSE 0 END) AS LegsWithNoOrder
FROM dbo.legheader WHERE lgh_startdate >= '20260901'
GROUP BY lgh_outstatus ORDER BY Legs DESC;

SELECT stp_loadstatus, stp_type, COUNT(*) AS Stops, SUM(ISNULL(stp_lgh_mileage, 0)) AS Miles
FROM dbo.stops WHERE stp_arrivaldate >= '20260901'
GROUP BY stp_loadstatus, stp_type ORDER BY Stops DESC;
GO
