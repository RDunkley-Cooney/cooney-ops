# Feeds are judged by their agreed schedule (Dec 22, 2026)

Rob wants one daily list of what is outstanding or missed: Data Health. "Feed not OK" judged a feed only by its own last 90 days, so
often late = normal. A feed that misses its schedule in `dbo.FeedExpectation` is now Overdue whatever its history; missing days in
between show as Behind. Failed files and the learned verdicts still count.

| Feed | Schedule (Rob, Dec 22) |
|---|---|
| Driver service invoices | every 2 weeks, 2 days' grace |
| Broker pay, driver pay (DRI, West, PDF) | every 2 weeks, 3 days' grace |
| Yard pump file | weekdays by 12:00 |
| Esso transactions, Brantford gate card reader | weekdays by 17:00 |
| Yard Fuel workbook (new row) | every 7 days, 3 days' grace |

1. **SQL:** `checks/data-health/sql/02_FeedOutstanding.sql` on CnySQL1 as an admin. Grants are in it. Ends with what is outstanding,
   the same list as Data Health shows it, and the changed schedules. If "Feed not OK" says Broken, raise its MaxItems.
   Then `02b_SqlLogBackup_Schedule.sql` (log backups: judged the next morning, 460 of 480 files).
2. **Copy to lamp** (`/var/www/intranet`), together: the changed files under `it/deliveries` and `includes/page-notes.php`. Validation now uses
   the same verdict (before: a day count). Works with or without step 1; a source with no schedule (Washes) still uses 2 days.

- Data Health runs at about 05:20, so each morning shows what was missed up to the day before.
- A weekday holiday is flagged until the next file comes.
- Tested on a throwaway SQL Server 2022 (compatibility 100) with made-up data; not on the real data.
- Fixed the same day: the first version showed every feed as Behind on the Intranet only (its connection has CONCAT_NULL_YIELDS_NULL OFF).
  Re-run the script if you have that version. Tested with the setting on and off.
