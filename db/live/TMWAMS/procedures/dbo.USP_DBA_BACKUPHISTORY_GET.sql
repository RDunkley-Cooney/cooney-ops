----------------------------------
--- TMW_DBA
--- VERSION 1.00.00 SQL SCRIPT
---
--- Created 05/05/2011
--------------------------------
-- EXEC [dbo].[USP_DBA_BACKUPHISTORY_GET]  'T1231mbouc135'
CREATE PROCEDURE [dbo].[USP_DBA_BACKUPHISTORY_GET] (@TMW_DATABASENAME [varchar](50))
AS
BEGIN
select 	SUBSTRING(s.name,1,40)			AS	'Database',
CAST(b.backup_start_date AS char(11)) 	AS 	'Backup Date  ',
CASE WHEN b.backup_start_date > DATEADD(dd,-1,getdate())
THEN 'Backup is current within a day'
WHEN b.backup_start_date > DATEADD(dd,-7,getdate())
THEN 'Backup is current within a week'
WHEN b.backup_start_date > DATEADD(dd,-14,getdate())
THEN 'Backup is current within two weeks'
WHEN b.backup_start_date > DATEADD(dd,-31,getdate())
THEN 'Backup is current within one month'
ELSE 'No Backup found!'
END
AS Comment
from 	master..sysdatabases	s
LEFT OUTER JOIN	msdb..backupset b
ON s.name = b.database_name AND
b.backup_start_date = (SELECT MAX(backup_start_date)
FROM msdb..backupset
WHERE database_name = b.database_name AND  type = 'D')
WHERE	s.name <> 'tempdb' AND S.[name] = @TMW_DATABASENAME
ORDER BY 	s.name
END
GO
