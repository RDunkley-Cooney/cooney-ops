----------------------------------
--- TMT AMS from TMWSYSTEMS
--- Version 12.20 SQL Script
--- TMT1220_Script7.sql
--- CREATED 09/08/2011 JA
----------------------------------
CREATE VIEW [dbo].[VIEW_CODE_ACCOUNT_COMPANIES]
AS
SELECT
[CODE],
[DESCRIP],
[ACTIVECODE]
FROM [dbo].[USERCODE]
WHERE
[CODEKEY] = 'ACCTCOMPANY' AND
[TYPE] = 'U'
GO
