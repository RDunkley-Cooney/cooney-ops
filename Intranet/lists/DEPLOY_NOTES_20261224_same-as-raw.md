# Gate companies: Same as raw; typing fix (2026-12-24)
Copy `lists` and `includes` (Intranet_20261224g.zip, includes the overview pills of 20261224f) onto /var/www/intranet. No SQL, no grants.
- Gate companies: tick rows, Same as raw = each row's own raw name as its standard name. Rows with a standard name are left alone; a row that fails to save stays ticked.
- Gate companies and Fuel locations: in the Unmapped view a row vanished after the first letter typed, and only that letter was saved. It now stays until you leave the field.
Check for names cut short by the old behaviour (read-only):
```sql
SELECT 'Gate' AS List, RawName, StandardName FROM DBA.dbo.GateCompanyXref WHERE LEN(StandardName) = 1
UNION ALL
SELECT 'Fuel', RawName, StandardName FROM DBA.dbo.FuelLocationXref WHERE LEN(StandardName) = 1;
```
