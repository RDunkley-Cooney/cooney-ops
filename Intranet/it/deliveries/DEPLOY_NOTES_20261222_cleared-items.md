# Data Check: cleared items no longer count (Dec 22, 2026)

The Validation page and the overview counted Data Health items that were already cleared with a note. They now match Data Health;
a check with everything cleared shows Cleared.

- **SQL / grants:** none.
- **Copy to lamp** (`/var/www/intranet`): the changed files under `it/deliveries` (nav, validation, dashboard) and `includes/page-notes.php`.
  Copy them together: validation and dashboard need the new nav.php.
- **Check:** "Feed sent nothing for a day" shows Cleared on Validation while its only item is cleared in Data Health.
