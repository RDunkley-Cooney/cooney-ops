# Driver Pay: a "Corrected" label read as a driver (2026-12-28)
The West workbook "BRADLEY April 26, 2025.xlsx" has "Corrected" typed in the name column above METCALFE, BRADLEY (7.75 h on April 15, $226.69). The import loaded it as a driver.

1. CnySQL1 (SSMS): run imports/driver-pay/09_DriverPay_Remove-CorrectedRow_20261228.sql. StillListed 0, KeptInDeleted 1, second list empty. The row moves to the ...Deleted tables and can be put back with usp_ArchiveDriverPaySettlement @Restore = 1.
2. SYSTEMS-PC: compare C:\PS1\Import-DriverPay.ps1 with the repo's previous version first (Get-FileHash, SHA256 in the commit before this one). Then rename it to Import-DriverPay_20261228.bak, copy the new one in and unblock it.

Import change: a West summary name that is only a label (Corrected, Correction, Adjusted, Adjustment, Revised; no comma) is skipped with a WARNING that gives the row and its total.

Not settled: Paymate paid METCALFE the first workbook's total. No line through June 21, 2025 is marked as this correction (June 7 has an unexplained "Pay Adju" of $67.84). Rob, 2026-12-28: Metcalfe is no longer an employee.
