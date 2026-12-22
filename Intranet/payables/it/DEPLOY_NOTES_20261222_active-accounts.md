# IT Payables: Add invoice lists active accounts only (Dec 22, 2026)

The Account dropdown on the + Add invoice form now leaves out inactive accounts. The filters still list every
account, so old invoices can be found.

- **SQL / grants:** none.
- **Copy to lamp** (`/var/www/intranet`): `payables/it/index.php`, `includes/page-notes.php`.
- **Check:** the dropdown should have as many accounts as this returns:

```sql
SELECT COUNT(*) FROM DBA.dbo.ITAccount WHERE Active = 1;
```
