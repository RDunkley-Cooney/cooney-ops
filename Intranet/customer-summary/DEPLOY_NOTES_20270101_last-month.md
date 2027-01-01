# Last Month button: Error Reports and Day / Week / Month Summary (2027-01-01)
Drag `customer-summary` from Intranet_20270101b_last-month.zip onto /var/www/intranet. No SQL, no grants.
It replaces the earlier Intranet_20270101_error-reports-last-month.zip (Error Reports only).
Changed: errors.php, daily.php, and index.php (card text). Back up the three old files first.

- Last Month comes after This Month on both pages (on Error Reports, for all four reports).
- Day / Week / Month Summary: the Whole Month button works for Last Month too.
- Anomalies: the comparison period is still the last 60 days, stretched by a day when needed to reach the 1st of last month.

Check: on both pages, Last Month lists December 2026 orders.
