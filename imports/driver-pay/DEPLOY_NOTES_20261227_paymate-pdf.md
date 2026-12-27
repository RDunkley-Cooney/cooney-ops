# Open the Paymate PDF from a driver's pay (2026-12-27)
The import now also keeps a copy of each Paymate payroll journal PDF in dbo.DriverPayFile (same table as the workbooks, no new SQL or grants). A driver's pay page shows "Paymate PDF" next to the workbook; it opens in a new tab. The PDF holds every department's pay, so only administrators see the link or can open it.

1. SYSTEMS-PC: rename C:\PS1\Import-DriverPay.ps1 to Import-DriverPay_20261227.bak, copy the new one in, unblock it and run it once. It stores every PDF still in Processed\. Expect "Workbook and PDF copies: N stored for the Intranet, 0 not in C:\Imports\DriverPay\Processed."
2. lamp: back up payroll and includes in /var/www/intranet (dated copies), then drag `payroll` and `includes` from Intranet_20261227g_paymate-pdf.zip onto /var/www/intranet.

Check: SELECT COUNT(*) FROM dbo.DriverPayFile WHERE FileName LIKE '%.pdf';

Follow-up: Intranet_20261227h_pdf-once.zip (payroll/driver-pay/detail.php only). The same PDF imported twice is listed once.
