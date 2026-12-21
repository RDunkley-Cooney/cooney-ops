-- Grants for Import-GPSData.ps1 (Task 16, Task-framework logging).
-- Run on CnySQL1. Idempotent.
--
-- import_svc needs SELECT + INSERT on the destination: SqlBulkCopy needs
-- full-table SELECT for schema validation, and the dedup lookup reads the
-- existing key columns.
-- report_ro reads the table for the portal's GPS / Telematics report.
--
-- The GPS import no longer writes dbo.ImportLog / dbo.ImportLogDuplicates.
-- Existing grants on those tables are left alone (harmless; revoke later if
-- the portal's Import Reports pages are retired).
--
-- Logging runs on SQL1 as TaskUser, which already has EXECUTE on
-- InsertTaskDetailRecord / InsertTaskExecutionLog / UpdateTaskHeaderStatus.

USE [DBA];
GO

GRANT SELECT, INSERT ON [dbo].[PNetGPSData] TO [import_svc];
GO

GRANT SELECT ON [dbo].[PNetGPSData] TO [report_ro];
GO
