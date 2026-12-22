# Data Check: sources are judged by their own schedule (Dec 22, 2026)

Validation called every source "behind" after 2 days, wrong for anything that arrives every few weeks or monthly. It now uses
the feed's own schedule (`dbo.FeedExpectation`, directly or through `dbo.FeedFileCoverSource`), or the learned "usually this far behind"
(`dbo.vFeedLastSeen`) when that is longer. A source with no active expectation (e.g. Washes) still uses 2 days. The overview matches.

- **SQL / grants:** none new (`imports/fuel-yard/01_FeedDelivery.sql` already grants these tables to report_ro). If they can't be read, every
  source falls back to 2 days and the PHP error log says `dc_source_days`.
- **Copy to lamp** (`/var/www/intranet`), together: the changed files under `it/deliveries` (nav, validation, dashboard) and `includes/page-notes.php`.
- **Check:** Service driver shifts: UNDER THE LEAF shows Up to date; pointing at it says "more than 40 days old" (or more).
