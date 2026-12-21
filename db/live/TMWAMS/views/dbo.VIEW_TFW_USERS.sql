CREATE  VIEW [dbo].[VIEW_TFW_USERS](USERCOUNT)
AS
----------------------------------
--- TRANSMAN / SQL
--- VERSION 8.20 SQL SCRIPT
--- TMT820_Script1.sql
--- CHANGED 09/06/2006 RA
--- CHANGED 04/11/2006 JA
--- CHANGED 03/23/2005 JA
--- changed 08/31/2006 JA
----------------------------------
SELECT
COUNT(DISTINCT HOSTNAME) USERCOUNT
FROM [MASTER].[dbo].[SYSPROCESSES]   (NOLOCK)
WHERE
[PROGRAM_NAME] = 'Transman / SQL' or
[PROGRAM_NAME] = 'Mechanic Workstation' or
[PROGRAM_NAME] = 'Road Calls' or
[PROGRAM_NAME] = 'Shop Planner' or
[PROGRAM_NAME] = 'Parts Department Workstation'
GO
