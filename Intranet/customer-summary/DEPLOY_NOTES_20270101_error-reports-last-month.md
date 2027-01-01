# Error Reports: Last Month button (2027-01-01)
Drag `customer-summary` from Intranet_20270101_error-reports-last-month.zip onto /var/www/intranet. No SQL, no grants.
Changed: errors.php, and index.php (card text). Back up the two old files first.

- Last Month sits between This Month and This Year, on all four reports.
- Anomalies: the comparison period is still the last 60 days, stretched by a day when needed to reach the 1st of last month.

Check: Customer Summary > Error Reports > Anomalies > Last Month lists December 2026 orders.
