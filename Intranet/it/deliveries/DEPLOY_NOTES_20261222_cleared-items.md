# Data Check: cleared items no longer count (Dec 22, 2026)

The Validation page and the overview counted Data Health items that were already cleared with a note. They now match Data Health;
a check with everything cleared shows Cleared, and a check that is turned off shows Disabled with no open items.

- **SQL / grants:** none.
- **Copy to lamp** (`/var/www/intranet`): the changed files under `it/deliveries` (nav, validation, dashboard) and `includes/page-notes.php`.
  Copy them together: validation and dashboard need the new nav.php.
- **Check:** "Feed sent nothing for a day" shows Cleared or Disabled on Validation, with 0 open items, when Data Health lists nothing for it.
