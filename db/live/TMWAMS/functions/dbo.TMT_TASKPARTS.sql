----------------------------------
---  TMT AMS from TMWSYSTEMS
--- CHANGED 2/19/2015  MB TD:461 SoftDelete/ActiveCode for Jobcodes /Client and Database Change
--- had to expand JOBCDDESC,TASKDESC and PARTDESC to prevent truncate.
--- CHANGED 05/11/2010  MB PCR: 6935
--- CREATED 08/21/2007  NNP
----------------------------------
-- SAMPLE USAGE
--  select * from [dbo].[TMT_TASKPARTS]()
--
CREATE FUNCTION [dbo].[TMT_TASKPARTS] ( )
RETURNS @TASKPARTSQUERY TABLE
		(
			[TASKPARTID] [INTEGER] IDENTITY(1, 1) ,
			[JOBCODEID] [INTEGER] NULL ,
			[JOBCODENUM] [VARCHAR](26) NULL ,
			[JOBCDDESC] [VARCHAR](255) NULL ,
			[TASKASSIGNID] [INTEGER] NULL ,
			[TASKMSTID] [INTEGER] NULL ,
			[TASKDESC] [VARCHAR](255) NULL ,
			[TASKPARTSID] [INTEGER] NULL ,
			[PARTID] [INTEGER] NULL ,
			[PARTNUMBER] [VARCHAR](24) NULL ,
			[QTY] [NUMERIC](15, 6) NULL ,
			[PARTDESC] [VARCHAR](120) NULL ,
			[FIXEDPRICE] [CHAR](1) NULL ,
			[REQUIRED] [CHAR](1) NULL ,
			[SEQNUMBER] [INTEGER] NULL ,
			[JOBCODESACTIVECODE] [CHAR](1) NULL ,
			[PARTSACTIVECODE] [CHAR](1) NULL
		)
AS 
		BEGIN
				INSERT	INTO @TASKPARTSQUERY
								( [JOBCODEID] ,
									[JOBCODENUM] ,
									[JOBCDDESC] ,
									[TASKASSIGNID] ,
									[TASKMSTID] ,
									[TASKDESC] ,
									[TASKPARTSID] ,
									[PARTID] ,
									[PARTNUMBER] ,
									[QTY] ,
									[PARTDESC] ,
									[FIXEDPRICE] ,
									[REQUIRED] ,
									[SEQNUMBER] ,
									[JOBCODESACTIVECODE] ,
									[PARTSACTIVECODE]
  							)
								SELECT	J.[JOBCODEID] ,
												J.[JOBCODENUM] ,
												J.[DESCRIP] AS JOBCDDESC ,
												A.[TASKASSIGNID] ,
												A.[TASKMSTID] ,
												M.[DESCRIP] AS TASKDESC ,
												P.[TASKPARTSID] ,
												P.[PARTID] ,
												PM.[PARTNUMBER] ,
												P.[QTY] ,
												PM.[DESCRIP] AS PARTDESC ,
												P.[FIXEDPRICE] ,
												P.[REQUIRED] ,
												A.[SEQNUMBER] ,
												J.[ACTIVECODE] AS JOBCODESACTIVECODE ,
												[PM].[ACTIVECODE] AS PARTSACTIVECODE
								FROM		[dbo].[JOBCODES] J ( NOLOCK )
												LEFT OUTER JOIN [dbo].[TASKASSIGN] A ( NOLOCK ) ON ( A.[JOBCODEID] = J.[JOBCODEID]
																															AND A.[ACTIVECODE] = 'Y'
																															)
												LEFT OUTER JOIN [dbo].[TASKPARTS] P ( NOLOCK ) ON ( P.[TASKASSIGNID] = A.[TASKASSIGNID] )
												LEFT OUTER JOIN [dbo].[TASKMST] M ( NOLOCK ) ON ( M.[TASKMSTID] = A.[TASKMSTID]
																															AND M.[ACTIVECODE] = 'Y'
																															)
												LEFT OUTER JOIN [dbo].[PARTS] PM ( NOLOCK ) ON ( P.[PARTID] = PM.[PARTID] )
								GROUP BY J.[JOBCODEID] ,
												J.[JOBCODENUM] ,
												J.[DESCRIP] ,
												A.[TASKASSIGNID] ,
												A.[TASKMSTID] ,
												M.[DESCRIP] ,
												P.[TASKPARTSID] ,
												P.[PARTID] ,
												PM.[PARTNUMBER] ,
												P.[QTY] ,
												PM.[DESCRIP] ,
												P.[FIXEDPRICE] ,
												P.[REQUIRED] ,
												A.[SEQNUMBER] ,
												J.[ACTIVECODE] ,
												[PM].[ACTIVECODE]
				RETURN
		END
GO
