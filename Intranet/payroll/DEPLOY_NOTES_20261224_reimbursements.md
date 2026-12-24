# Driver Pay: safety allowance and reimbursements (2026-12-24)
Copy `payroll`, `includes` and `lists` (Intranet_20261224k.zip; also holds the Pay not linked change of 20261224j) onto /var/www/intranet. No SQL, no grants (report_ro already reads PayrollJournalLine).
- The workbook's Petty Cash column is receipts paid back, plus the yearly safety allowance (SafeAllow, a payment, not a reimbursement). Both are paid through Paymate; the page no longer says "paid outside payroll".
- List and detail show the Paymate code that paid it. Red "check" when no line matches or only part was paid; a match in the next period (14 days later) is mentioned.
- Checked on the live data since January 2025: only 1023 and GOO001 ($200.00 each, June 6, 2026) have no Paymate payment. Rob to ask payroll.
