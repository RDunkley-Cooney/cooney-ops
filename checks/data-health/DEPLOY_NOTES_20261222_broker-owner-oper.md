# Data Health: broker trucks no longer flagged for OWNER OPER (Dec 22, 2026)

19 of the 20 active broker trucks are OWNER OPER in TMT, which is normal, but the check wanted ACTIVE.

- **Run in SSMS (CnySQL1):** `sql/01_FleetCheck_BrokerOwnerOper.sql`
- **Grants:** none (ALTER VIEW keeps them). **Copy to lamp:** nothing.
- **Check:** the script's last grid lists what is still open; no Broker truck should say "OWNER OPER in TMT".
- **To undo:** run `db/live/DBA/views/dbo.vDataCoverageFleetCheck.sql` with CREATE changed to ALTER.
