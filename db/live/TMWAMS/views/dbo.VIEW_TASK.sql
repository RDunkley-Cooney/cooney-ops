CREATE VIEW [dbo].[VIEW_TASK]
AS
----------------------------------  
--- TRANSMAN / SQL   
--- VERSION 8.10 SQL SCRIPT 
--- TMT810_Script3.sql
--- Created 01/24/2006 MB
----------------------------------
SELECT     TA.[TASKASSIGNID], 
           TM.[TASKMSTID], 
           TA.[JOBCODEID], 
           TA.[SEQNUMBER], 
           TA.[ACTIVECODE], 
           TM.[DESCRIP], 
           TM.[REQCOMMENT], 
           TM.[REQUIRED], 
           TM.[ACTIVECODE] AS TASKASSIGNACTIVECODE
FROM         [dbo].[TASKASSIGN] TA LEFT OUTER JOIN
                      [dbo].[TASKMST] TM ON 
           TA.[TASKMSTID] = TM.[TASKMSTID]
GO
