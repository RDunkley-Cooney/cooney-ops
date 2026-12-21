-- Creates a single, minimally-privileged SQL login intended for ALL of your scheduled
-- import scripts (not just GPS) — one account, granted access one table at a time as you
-- add more imports.
--
-- Run the CREATE LOGIN / CREATE USER section once. After that, adding a new import just
-- means adding a new GRANT block at the bottom for that table — no need to touch anything
-- that's already working.

USE [master];
GO

CREATE LOGIN [import_svc] WITH PASSWORD = N'REPLACE_WITH_A_STRONG_PASSWORD';
GO

USE [YourDatabaseName]; -- <-- change this to your actual database name
GO

CREATE USER [import_svc] FOR LOGIN [import_svc];
GO

-- ===================================================================
-- Per-table grants — one block per import. Add a new block here each
-- time you wire up another import against this account; don't touch
-- the blocks for tables that are already working.
-- ===================================================================

-- GPS import (PNetGPSData)
-- Note: SqlBulkCopy needs full-table SELECT (not just the dedupe columns) to validate
-- destination schema before it will write — column-scoped SELECT alone throws
-- "Cannot access destination table" even though INSERT is granted.
GRANT INSERT, SELECT ON [dbo].[PNetGPSData] TO [import_svc];
GO

-- Shared import log (dbo.ImportLog) — used by every import script for run history/reporting.
-- Plain INSERT via SqlCommand doesn't need SELECT (that requirement is specific to
-- SqlBulkCopy's schema validation), so this stays INSERT-only.
GRANT INSERT ON [dbo].[ImportLog] TO [import_svc];
GO

-- Shared duplicate-detail log (dbo.ImportLogDuplicates) — loaded via SqlBulkCopy (a file can
-- have hundreds of duplicates), so this needs the same full-table SELECT + INSERT as
-- PNetGPSData above, for the same schema-validation reason.
GRANT INSERT, SELECT ON [dbo].[ImportLogDuplicates] TO [import_svc];
GO

-- Next import goes here, e.g.:
-- GRANT INSERT, SELECT ON [dbo].[SomeOtherTable] TO [import_svc];
-- GO

-- Nothing else is granted account-wide: no UPDATE, DELETE, ALTER, or EXECUTE on anything.
