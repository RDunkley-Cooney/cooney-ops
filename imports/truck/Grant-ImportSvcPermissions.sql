-- Grants for Import-TruckData.ps1 (Task 15, Task-framework logging).
--
-- import_svc needs SELECT + INSERT on the destination: SqlBulkCopy needs
-- full-table SELECT for schema validation, and the dedup lookup reads the
-- existing (VehicleNumber, StartDateTime) keys.
-- report_ro reads the table for the portal's Truck Trip Summary report.
--
-- The Truck import no longer writes dbo.ImportLog / dbo.ImportLogDuplicates.
-- import_svc's grants on those tables are deliberately NOT revoked here --
-- the GPS import still uses them.
--
-- Logging runs on SQL1 as TaskUser, which already has EXECUTE on
-- InsertTaskDetailRecord / InsertTaskExecutionLog / UpdateTaskHeaderStatus.

USE [DBA];
GO

GRANT SELECT, INSERT ON [dbo].[PNetTruckData] TO [import_svc];
GO

GRANT SELECT ON [dbo].[PNetTruckData] TO [report_ro];
GO
