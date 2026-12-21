/*
    PMs Due built from the PM schedules -- extra read access. Run on CnySQL1 in
    TMWAMS (the TMT database), after script 07 (which created the user).

    usp_RefreshPMDue (script 17) now reads the schedule tables directly so it
    can include PMs that TMT's PM report leaves out (those under its cut-off).
*/

USE [TMWAMS];
GO

GRANT SELECT ON dbo.PMSCHED           TO [reporting_svc];
GRANT SELECT ON dbo.PMFACTOR          TO [reporting_svc];
GRANT SELECT ON dbo.UNITMTR           TO [reporting_svc];
GRANT SELECT ON dbo.METERDEF          TO [reporting_svc];
GRANT SELECT ON dbo.VIEW_METERREADING TO [reporting_svc];
GO

-- check: should list all five
SELECT OBJECT_NAME(major_id) AS TableName, permission_name
FROM sys.database_permissions
WHERE grantee_principal_id = USER_ID('reporting_svc')
  AND OBJECT_NAME(major_id) IN ('PMSCHED', 'PMFACTOR', 'UNITMTR', 'METERDEF', 'VIEW_METERREADING');
GO
