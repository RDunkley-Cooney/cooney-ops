/*
SELECT
  EMPL_BY_SHOPID, EMPID, CLOCKIN, STATUS,
  RTRIM(LASTNAME) + ', ' + RTRIM(FIRSTNAME) AS FULLNAME,
  UNITNUMBER, ORDERNUM, ESTTIME, SECTIONNUM,
  CALCDESCRIP, WRKSHIFT, RTRIM(LASTNAME) AS LASTNAME,
  RTRIM(FIRSTNAME) AS FIRSTNAME, MISCTIME, LINETIME,
  EMPTIMEID,  ORDERID, UNITID, SECTION
FROM
  [dbo].[TMT_PLANNER_EMPLOYEES_BY_SHOP]('01')
ORDER BY
  EMPID

*/



----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 2/13/2015  MB TD: 848 PTS:86744 -- Shop Scheduler throws error 'String or binary data would be truncated' for the Mechanics.
--- CHANGED 9/12/2012  MB PCR:8433
--- CHANGED 7/9/2012  MB PCR:8114
--- CHANGED 3/28/2012  MB PCR:8057
--- CREATED 03/21/2007  NNP
----------------------------------
CREATE FUNCTION [dbo].[TMT_PLANNER_EMPLOYEES_BY_SHOP] ( @SHOPID [VARCHAR](12) )
RETURNS @PLANNERQUERY TABLE
		(
			[EMPL_BY_SHOPID] [INTEGER] IDENTITY(1, 1) ,
			[EMPDRVID] [INTEGER] NULL ,
			[EMPID] [VARCHAR](12) NULL ,
			[FULLNAME] [VARCHAR](62) NULL ,
			[CLOCKIN] [DATETIME] NULL ,
			[STATUS] [VARCHAR](12) NULL ,
			[UNITNUMBER] [VARCHAR](24) NULL ,
			[ORDERNUM] [VARCHAR](12) NULL ,
			[ESTTIME] [NUMERIC](15, 6) NULL ,
			[SECTIONNUM] [SMALLINT] NULL ,
			[CALCDESCRIP] [VARCHAR](60) NULL ,
			[WRKSHIFT] [VARCHAR](12) NULL ,
			[LASTNAME] [VARCHAR](30) NULL ,
			[FIRSTNAME] [VARCHAR](30) NULL ,
			[MISCTIME] [DATETIME] NULL ,
			[LINETIME] [DATETIME] NULL ,
			[EMPTIMEID] [INTEGER] NULL ,
			[ORDERID] [INTEGER] NULL ,
			[UNITID] [INTEGER] NULL ,
			[SECTION] [INTEGER] NULL
		)
AS 
		BEGIN
				INSERT	INTO @PLANNERQUERY
								( [EMPDRVID] ,
									[EMPID] ,
									[FULLNAME] ,
									[CLOCKIN] ,
									[STATUS] ,
									[UNITNUMBER] ,
									[ORDERNUM] ,
									[ESTTIME] ,
									[SECTIONNUM] ,
									[CALCDESCRIP] ,
									[WRKSHIFT] ,
									[LASTNAME] ,
									[FIRSTNAME] ,
									[MISCTIME] ,
									[LINETIME] ,
									[EMPTIMEID] ,
									[ORDERID] ,
									[UNITID] ,
									[SECTION]
                )
								SELECT	E.[EMPDRVID] ,
												E.[EMPID] ,
												RTRIM(E.[LASTNAME]) + ', ' + RTRIM(E.[FIRSTNAME]) AS FULLNAME ,
												ET.[STARTDATE] AS CLOCKIN ,
												ET.[STATUS] ,
												U.UNITNUMBER AS UNITNUMBER ,
												O.[ORDERNUM] ,
												A.[ESTTIME] ,
												S.[SECTIONNUM] ,
												CASE WHEN ( ET.[STATUS] = 'REPAIR' ) THEN C.[DESCRIP]
														 ELSE TC.[DESCRIP]
												END AS CALCDESCRIP ,
												( SELECT		W.[WRKSHIFTID]
													FROM			[dbo].[ESHIFTS] W ( NOLOCK )
													WHERE			W.[EMPID] = E.[EMPID]
																		AND W.[UNTIL] IS NULL
												) AS WRKSHIFT ,
												RTRIM(E.[LASTNAME]) AS LASTNAME ,
												RTRIM(E.[FIRSTNAME]) AS FIRSTNAME ,
												EM.[STARTDATE] AS MISCTIME ,
												T.[STARTTIME] AS LINETIME ,
												ET.[EMPTIMEID] ,
												O.[ORDERID] ,
												O.[UNITID] ,
												S.[SECTION]
								FROM		[dbo].[EMPLOYEE] E ( NOLOCK )
												LEFT OUTER JOIN [dbo].[EMPTIME] ET ( NOLOCK ) ON E.[EMPDRVID] = ET.[EMPDRVID]
																															AND ET.[STATUS] <> 'CLOSED'
												LEFT OUTER JOIN [dbo].[EMPMISCTME] EM ( NOLOCK ) ON ( EM.[EMPTIMEID] = ET.[EMPTIMEID]
																															AND EM.[ENDDATE] IS NULL
																															)
												LEFT OUTER JOIN [dbo].[ORDERLNTME] T ( NOLOCK ) ON T.[EMPTIMEID] = ET.[EMPTIMEID]
																															AND T.[STATUS] = 'OPEN'
												LEFT OUTER JOIN [dbo].[ORDERS] O ( NOLOCK ) ON O.[ORDERID] = T.[ORDERID]
												LEFT OUTER JOIN [dbo].[UNITS] AS U WITH ( NOLOCK ) ON O.[UNITID] = U.[UNITID]
												LEFT OUTER JOIN [dbo].[ORDERSEC] S ( NOLOCK ) ON S.[ORDERID] = T.[ORDERID]
																															AND S.[SECTION] = T.[SECTION]
												LEFT OUTER JOIN [dbo].[CMPONENT] C ( NOLOCK ) ON C.[CODEKEY] = S.[COMPCDKEY]
																															AND C.[CODE] = S.[COMPCODE]
												LEFT OUTER JOIN [dbo].[ORDERASSMT] A ( NOLOCK ) ON A.[ORDERID] = O.[ORDERID]
																															AND A.[EMPID] = E.[EMPID]
																															AND A.[SECTION] = T.[SECTION]
												LEFT OUTER JOIN [dbo].[ORDERLNACT] LA ( NOLOCK ) ON LA.[LINEID] = T.[LINEID]
												LEFT OUTER JOIN [dbo].[TMTCODES] TC ( NOLOCK ) ON TC.[CODEKEY] = 'INDIRECT'
																															AND TC.[CODE] = LA.[CODE]
								WHERE		E.[SHOPID] = @SHOPID
												AND ( E.[EMPTYPE] <> 1 )
												AND ( E.[ACTIVECODE] = 'Y'
															OR E.[ACTIVECODE] IS NULL
														)
												AND ( E.[STATUS] <> 'TERM' )
								ORDER BY E.[EMPID]
				RETURN
		END
GO
