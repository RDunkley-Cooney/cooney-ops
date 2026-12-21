-- The Yard Check page reads dbo.FuelYardUnitAlias to know that e.g. 823 became 874 (so it stops flagging those fills).
-- sql/247 created the table but did not give the report login permission to read it.
USE DBA;
GO
GRANT SELECT ON dbo.FuelYardUnitAlias TO report_ro;
GRANT SELECT ON dbo.FuelYardUnitAlias TO fuel_editor;
GO
SELECT CardUnit, PumpUnit, Note FROM dbo.FuelYardUnitAlias;
