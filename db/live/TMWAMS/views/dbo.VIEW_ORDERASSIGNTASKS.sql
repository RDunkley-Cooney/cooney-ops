/*******************************************************************************************************************
-- PROVIDES VIEW_ORDERASSIGNTASKS
-- REQUIRES WE-214325
-- MINVERSION 18.2

----------------------------------
---  TMT AMS from TMWSYSTEMS

--- CHANGED 08/02/2018 JJ WE-214325  Added new column 'USERCHGABLE' in 'ORDERASSIGNTASKS' table
--- VERSION 12.20.00 SQL SCRIPT
--- TMT1220_Script4.sql
--- CHANGED 10/3/2011  MB PCR:7807
---  CHANGED 6/23/2011  MB PCR:7648
--- CHANGED 02/03/2011 MB PCR: 7299
--- Changed 02/10/2006 MB
--- Created 02/07/2006 NNP
********************************************************************************************************************/
CREATE  VIEW [dbo].[VIEW_ORDERASSIGNTASKS]
AS
SELECT  [ORDERASSIGNTASKSID] ,
[ORDERID] ,
[SECTION] ,
[LINEID] ,
[JOBCODEID] ,
[JOBSFLTID] ,
[DESCRIP] ,
[REQCOMMENT] ,
[REQUIRED] ,
[COMMENT] ,
[CHECKED] ,
[EMPDRVID] ,
[CHECKEDDATE] ,
[DIAGID],
[SRTTIME],
[USERCHGABLE]
FROM    [dbo].[ORDERASSIGNTASKS]
GO
