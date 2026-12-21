/*
    Extra read-only grants for report_ro, needed for the Tractor / Trailer /
    DriverID / DriverName / Drv_Type columns. Run on SRVSQL.

    *** ASSUMPTION: these are TMW-style tables. Confirm the column names
    below exist before relying on them (see the check queries at the bottom).
    If your driver/equipment data lives elsewhere, tell me where and I'll
    adjust 05_RefreshProc_Create.sql and this file. ***
*/

USE [Transit_Live];
GO

GRANT SELECT ON dbo.legheader       TO [report_ro];
GRANT SELECT ON dbo.manpowerprofile TO [report_ro];
GO

/* Check the assumed columns exist (should return 11 rows):
SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
WHERE (TABLE_NAME = 'legheader'       AND COLUMN_NAME IN ('ord_hdrnumber','lgh_number','lgh_tractor','lgh_primary_trailer','lgh_driver1','lgh_startdate','lgh_enddate'))
   OR (TABLE_NAME = 'manpowerprofile' AND COLUMN_NAME IN ('mpp_id','mpp_firstname','mpp_lastname','mpp_type1'));
*/
GO
