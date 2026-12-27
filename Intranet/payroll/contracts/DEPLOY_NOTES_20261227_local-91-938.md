# Union Contracts: Locals 91 and 938 (2026-12-27)
Adds the 2024 to 2028 agreement and the 2018 to 2023 one for Local 91 and Local 938 (one agreement covers both; Local 938 is $1.00 an hour more). Driver Pay then checks their pay against the 2024 contract, with its own rules: ten full holidays, overtime less holiday hours, pension, the June safety allowance, unloading and border crossing.

## Run order
1. lamp: back up `payroll` and `includes` in /var/www/intranet (dated copies), then drag `payroll` and `includes` from Intranet_20261227g_local-91-938.zip onto /var/www/intranet. It also holds everything in 20261227f (Pay Explanations); if that one was not deployed, run `Intranet/sql/289_Create-PayExplanations.sql` first.
2. SSMS, after the files: `Intranet/sql/292_Seed-Contract-Local91-938.sql`. Expect 219 clause rows and 54 rates for each local, hourly rate 30.53 and 31.53. Send the second list back (step 5). No new grants (sql/285 has them).
3. SSMS: `Intranet/sql/293_Seed-Contract-Local91-938-2018.sql`. Expect 231 clause rows each; 92 rates for Local 91 and 93 for Local 938; hourly rate 27.00 and 26.70.
4. Payroll > Union Contracts > Documents: add the PDFs to each local (2018 contract and letters; the 2024 one when a signed PDF is available).
5. Start dates: the 2024 contract gives months only. March 31, 2024 comes from its Letter 1. The May dates (May 11, 2025, May 10, 2026, May 9, 2027, May 7, 2028) are assumed: the first pay period starting in May. The second list of 292 shows when Paymate first paid each rate. Correct the dates at the top of 292 if needed, set @StartsConfirmed = 1, run it again.

Files before scripts: with the old pay-contract.php these drivers would be checked against Local 879's holidays.

## Tested
Page and Highlight changes on stand-in data (SQLite); the check's rules on the October 24, 2026 East workbook. The scripts have not run on SQL Server yet.

## Open
- The 2024 text is the unsigned Word copy ("V9 working copy"). Compare with the signed one when it arrives, then set Status to Signed.
- U.S. mileage for May 2025 is printed as $0.57, less than the $0.58 Canadian rate. Loaded as printed.
- Local 931 (Montreal) has a rate in Schedule A but is not named in clause 2.01, so it has no contract here and is not checked.
- The May 2023 letter ($27.00, 75 miles) is for Local 91 only and our copy has no union signature. Local 938 stays at 26.70 for that year.

## Undo
`DELETE` the four contracts' rows from UnionContractRate, UnionContractClause and UnionContract (any uploaded document first), and put the backup folders back.
