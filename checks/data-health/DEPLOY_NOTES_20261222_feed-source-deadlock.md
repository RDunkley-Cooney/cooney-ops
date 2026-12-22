# Feed data list: no more timeouts / deadlocks (Dec 22, 2026)

`dbo.vFeedDataDay` run in parallel deadlocked with itself (Msg 1205) and timed out on Validation (Server health: "Database errors shown
as a reference"). On one processor it takes 5 seconds.
1. **SQL:** `checks/data-health/sql/03_FeedDeliveryRefresh_NoParallel.sql` (ALTER, grants kept). Ends with the run time.
2. **Copy to lamp:** the changed files under `it/deliveries` (validation, dashboard, nav) and `includes/page-notes.php`.
