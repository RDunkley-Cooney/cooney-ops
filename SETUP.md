# Setting up the combined Claude Code project (2026-12-21)

## 1. Create the repo
1. On GitHub, make a **private** repository, e.g. `cooney-ops`.
2. On SYSTEMS-PC install **Git for Windows** and **Claude Code** (https://docs.claude.com/en/docs/claude-code/overview),
   or use the Claude desktop app's Code tab. SYSTEMS-PC is the right machine: it reaches CnySQL1 and has the imports.
3. `git clone https://github.com/<you>/cooney-ops.git C:\Repos\cooney-ops`
4. Copy into it from this starter zip: `CLAUDE.md`, `.gitignore`, `SETUP.md`, `tools\`.

## 2. Put the code in
| Repo folder | Copy from |
|---|---|
| `imports\`, `checks\`, `exports\`, `tasks\` | the zips from the Data chat you've kept, plus `C:\PS1` and `C:\Imports\Lib` (the live scripts win where they differ) |
| `imports\<feed>\` Python loaders | lamp: the loader folders (not `/etc/...` env files) |
| `intranet\` | lamp: `/var/www/intranet` (the `.gitignore` leaves out the config with passwords; check `git status` before the first commit) |
| `db\live\` | run `.\tools\Export-DbObjects.ps1` (and `-Database TMWAMS`): every view / proc / function as it is on CnySQL1 |

Before the first commit: `git status`, and search the folder for `Password=` / `pwd` to be sure no password
went in. Then `git add -A`, `git commit -m "Initial import"`, `git push`.

## 3. A read-only login for Claude Code
So Claude Code can check data itself instead of you pasting results:
```sql
-- run as admin on CnySQL1; put the password in Windows Credential Manager, not in the repo
CREATE LOGIN claude_ro WITH PASSWORD = '<typed by you>', CHECK_POLICY = ON;
USE [DBA];    CREATE USER claude_ro FOR LOGIN claude_ro; EXEC sp_addrolemember 'db_datareader', 'claude_ro';
              GRANT VIEW DEFINITION TO claude_ro;
USE [TMWAMS]; CREATE USER claude_ro FOR LOGIN claude_ro; EXEC sp_addrolemember 'db_datareader', 'claude_ro';
```
Or let it use your own Windows login with `sqlcmd -S CnySQL1 -d DBA -E` and approve each query it runs.
Changes are still scripts you run in SSMS (that rule is in CLAUDE.md).

## 4. First session
Open Claude Code in `C:\Repos\cooney-ops` and start with:
> Read CLAUDE.md. Compare db/live with the numbered scripts in imports/, checks/ and exports/ and list objects
> that have no script or whose script differs from the server. Don't change anything yet.

## 5. Afterwards
- Keep the claude.ai project "SQL / Excel / Data Transfers" as the archive; stop adding to it.
- Run `tools\Export-DbObjects.ps1` after each deploy and commit, so `db\live` stays current.
