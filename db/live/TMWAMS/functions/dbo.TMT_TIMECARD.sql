----------------------------------
--- TMT AMS from TMWSYSTEMS
--- Changed 1/29/2015 PTS 86218 - Was joining multiple rows based on having multiple paygrades.  Expand join, removed the Hourlybase check
--- Changed 1/28/2015 PTS 86218 - Get duplicate record. added "AND PD.HOURLYBASE <> 0"
--- Changed 1/26/2015 RA - PTS 86218  Cannot insert the value NULL into column 'LUNCTIME', table '@TIMECARDTABLE'; column does not allow nulls.
--- Changed 1/23/2015 RA - PTS 86218  Cannot insert the value NULL into column 'JOBTIME', table '@TIMECARDTABLE'; column does not allow nulls.
--- Changed 6/18/2013 RA - changed to look for null or blank shopid on paygrade.
--- CHANGED 11/14/2012  BP PCR 8114
--- CHANGED 10/25/2012  MB PCR:8282
--- CHANGED 9/24/2012  MB PCR:
--- CHANGED 06/11/2011 RA/MB PCR 7123 - ADDED HOURLYBASE
--- CHANGED  06/01/2011 RA/MB  PCR:
--- CHANGED  07/01/2010 MB PCR: 6952
--- CHANGED  05/15/2010 MB PCR: 6952
--- MODIFIED 05/29/2008 NNP
---  CREATED 05/18/2008 NNP
----------------------------------
CREATE FUNCTION [dbo].[TMT_TIMECARD] ( @EMPTIMEID [INTEGER] )
RETURNS @TIMECARD TABLE
    (
      [ROWID] [INTEGER] IDENTITY(1, 1) ,
      [STARTDATE] [DATETIME] NULL ,
      [ENDDATE] [DATETIME] NULL ,
      [JOBTIME] [INTEGER] NOT NULL
                          DEFAULT 0 ,
      [DESCRIPTION] [VARCHAR](60) NULL ,
      [ORDERNUM] [VARCHAR](12) NULL ,
      [SECTIONNUM] [SMALLINT] NULL ,
      [UNITNUMBER] [VARCHAR](24) NULL ,
      [COMPDESC] [VARCHAR](60) NULL ,
      [STATUS] [VARCHAR](12) NULL ,
      [IDLETIME] [INTEGER] NOT NULL
                           DEFAULT 0 ,
      [ROTIME] [INTEGER] NOT NULL
                         DEFAULT 0 ,
      [INDTIME] [INTEGER] NOT NULL
                          DEFAULT 0 ,
      [BREAKTIME] [INTEGER] NOT NULL
                            DEFAULT 0 ,
      [LUNCHTIME] [INTEGER] NOT NULL
                            DEFAULT 0 ,
      [UNITID] [INTEGER] NULL ,
      [TABLENAME] [VARCHAR](24) NULL ,
      [TABLEID] [INTEGER] NULL ,
      [PAYROLLCODE] [VARCHAR](12) NULL ,
      [ACTUALHOURS] [NUMERIC](15, 6) NULL
                                     DEFAULT 0 ,
      [JOBHOURS] [NUMERIC](15, 6) NULL
                                  DEFAULT 0 ,
      [JOBTASKHOURS] [NUMERIC](15, 6) NULL
                                      DEFAULT 0 ,
      [ALLOCATION] [NUMERIC](15, 6) NULL
                                    DEFAULT 0 ,
      [SHOPID] [VARCHAR](12) NULL ,
      [POSITION] [VARCHAR](12) NULL ,
      [HOURLYBASE] [NUMERIC](15, 6) NULL
                                    DEFAULT 0
    )
AS 
    BEGIN

        DECLARE @MINROWID [INTEGER]
        DECLARE @MAXROWID [INTEGER]
        DECLARE @SUMIDLE [INTEGER]
        DECLARE @TEMPIDLE [INTEGER]
        DECLARE @STARTDATE [DATETIME]
        DECLARE @ENDDATE [DATETIME]
        DECLARE @TMPENDDATE [DATETIME]
        DECLARE @JOBTIME [INTEGER]
        DECLARE @ROTIME [INTEGER]


        DECLARE @TIMECARDTABLE TABLE
            (
              [STARTDATE] [DATETIME] NULL ,
              [ENDDATE] [DATETIME] NULL ,
              [JOBTIME] [INTEGER] NOT NULL
                                  DEFAULT 0 ,
              [DESCRIPTION] [VARCHAR](60) NULL ,
              [ORDERNUM] [VARCHAR](12) NULL ,
              [SECTIONNUM] [SMALLINT] NULL ,
              [UNITNUMBER] [VARCHAR](24) NULL ,
              [COMPDESC] [VARCHAR](60) NULL ,
              [STATUS] [VARCHAR](12) NULL ,
              [ROTIME] [INTEGER] NOT NULL
                                 DEFAULT 0 ,
              [INDTIME] [INTEGER] NOT NULL
                                  DEFAULT 0 ,
              [BREAKTIME] [INTEGER] NOT NULL
                                    DEFAULT 0 ,
              [LUNCHTIME] [INTEGER] NOT NULL
                                    DEFAULT 0 ,
              [UNITID] [INTEGER] NULL ,
              [TABLENAME] [VARCHAR](24) NULL ,
              [TABLEID] [INTEGER] NULL ,
              [PAYROLLCODE] [VARCHAR](12) NULL ,
              [ACTUALHOURS] [NUMERIC](15, 6) NULL
                                             DEFAULT 0 ,
              [JOBCODETIME/HRS] [NUMERIC](15, 6) NULL
                                                 DEFAULT 0 ,
              [JOBTASKTIMES] [NUMERIC](15, 6) NULL
                                              DEFAULT 0 ,
              [ALLOCATION] [NUMERIC](15, 6) NULL
                                            DEFAULT 0 ,
              [SHOPID] [VARCHAR](12) NULL ,
              [POSITION] [VARCHAR](12) NULL ,
              [HOURLYBASE] [NUMERIC](15, 6) NULL
                                            DEFAULT 0
            )

-- Insert employee Clock-in record
        INSERT  INTO @TIMECARDTABLE
                ( [STARTDATE] ,
                  [ENDDATE] ,
                  [DESCRIPTION] ,
                  [STATUS] ,
                  [PAYROLLCODE] ,
                  [SHOPID] ,
                  [POSITION]
                )
                SELECT  [STARTDATE] ,
                        [STARTDATE] ,
                        'Clock-In' ,
                        EMPTIME.[STATUS] ,
                        [dbo].[TMT_GLOBALS_GLBVALUE]('C', 'TMT',
                                                     'PAYROLLDIREC') AS PAYROLLCODE ,
                        E.[SHOPID] ,
                        [EMPCLASS]
                FROM    [dbo].[EMPTIME] (NOLOCK)
                        JOIN [dbo].[EMPLOYEE] E ( NOLOCK ) ON E.[EMPID] = EMPTIME.[EMPID]
                WHERE   [EMPTIMEID] = @EMPTIMEID

-- Insert employee misc. times
        INSERT  INTO @TIMECARDTABLE
                ( [STARTDATE] ,
                  [ENDDATE] ,
                  [JOBTIME] ,
                  [BREAKTIME] ,
                  [LUNCHTIME] ,
                  [DESCRIPTION] ,
                  [STATUS] ,
                  [TABLENAME] ,
                  [TABLEID] ,
                  [PAYROLLCODE] ,
                  [SHOPID] ,
                  [POSITION] ,
                  [HOURLYBASE]
                )
                SELECT  EM.[STARTDATE] ,
                        EM.[ENDDATE] ,
                        ISNULL(DATEDIFF(minute, EM.[STARTDATE], EM.[ENDDATE]),
                               0) ,
                        CASE WHEN [MISCTYPE] = 'BREAK'
                             THEN ISNULL(DATEDIFF(minute, EM.[STARTDATE],
                                                  EM.[ENDDATE]), 0)
                             ELSE 0
                        END ,
                        CASE WHEN [MISCTYPE] = 'LUNCH/BREAK'
                             THEN ISNULL(DATEDIFF(minute, EM.[STARTDATE],
                                                  EM.[ENDDATE]), 0)
                             ELSE 0
                        END ,
                        [MISCTYPE] ,
                        CASE WHEN EM.[ENDDATE] >= EM.[STARTDATE] THEN 'CLOSED'
                             ELSE 'OPEN'
                        END ,
                        'EMPMISCTME' ,
                        [EMPMISCTMEID] ,
                        [dbo].[TMT_GLOBALS_GLBVALUE]('C', 'TMT',
                                                     'PAYROLLDIREC') AS PAYROLLCODE ,
                        E.SHOPID ,
                        E.EMPCLASS ,
                        CASE COUNT(PD.HOURLYBASE)
                          WHEN 0 THEN PDNULL.[HOURLYBASE]
                          ELSE PD.[HOURLYBASE]
                        END AS [HOURLYBASE]
                FROM    [dbo].[EMPMISCTME] EM ( NOLOCK )
                        JOIN [dbo].[EMPTIME] ET ( NOLOCK ) ON ET.[EMPTIMEID] = EM.[EMPTIMEID]
                        JOIN [dbo].[EMPLOYEE] E ( NOLOCK ) ON E.[EMPID] = ET.[EMPID]
                        LEFT OUTER JOIN [dbo].PAYGRADEDTL PDNULL ON ( PDNULL.PAYGRADEID = E.PAYGRADEID
                                                              AND ( ISNULL(PDNULL.SHOPID,
                                                              '') = ''   --6/18/13
                                                              AND PDNULL.WRKSHIFTID = E.PRIMSHIFT
                                                              )
                                                              )
                        LEFT OUTER JOIN [dbo].PAYGRADEDTL PD ON ( PD.PAYGRADEID = E.PAYGRADEID
                                                              AND PD.SHOPID = E.SHOPID
                                                              AND PD.WRKSHIFTID = E.PRIMSHIFT
                                                              )
                WHERE   EM.[EMPTIMEID] = @EMPTIMEID
                GROUP BY EM.[EMPMISCTMEID] ,
                        EM.[STARTDATE] ,
                        EM.[ENDDATE] ,
                        EM.[MISCTYPE] ,
                        E.[SHOPID] ,
                        E.[EMPCLASS] ,
                        PD.[HOURLYBASE] ,
                        PDNULL.[HOURLYBASE]

-- Insert employee orderln times
        INSERT  INTO @TIMECARDTABLE
                ( [STARTDATE] ,
                  [ENDDATE] ,
                  [JOBTIME] ,
                  [ROTIME] ,
                  [INDTIME] ,
                  [DESCRIPTION] ,
                  [ORDERNUM] ,
                  [SECTIONNUM] ,
                  [UNITNUMBER] ,
                  [COMPDESC] ,
                  [STATUS] ,
                  [UNITID] ,
                  [TABLENAME] ,
                  [TABLEID] ,
                  [PAYROLLCODE] ,
                  [ACTUALHOURS] ,
                  [JOBCODETIME/HRS] ,
                  [JOBTASKTIMES] ,
                  [ALLOCATION] ,
                  [SHOPID] ,
                  [POSITION] ,
                  [HOURLYBASE]
                )
                SELECT  T.[STARTTIME] ,
                        T.[ENDTIME] ,
                        DATEDIFF(minute, T.[STARTTIME], T.[ENDTIME]) AS EMPTIME ,
                        CASE O.[ORDERTYPE]
                          WHEN 'REPAIR'
                          THEN DATEDIFF(minute, T.[STARTTIME], T.[ENDTIME])
                          ELSE 0
                        END AS [REPAIR TIME / MIN] ,
                        CASE O.[ORDERTYPE]
                          WHEN 'INDIRECT'
                          THEN DATEDIFF(minute, T.[STARTTIME], T.[ENDTIME])
                          ELSE 0
                        END AS [INDIRECT TIME / MIN] ,
                        CASE O.[ORDERTYPE]
                          WHEN 'REPAIR' THEN O.[ORDERTYPE]
                          WHEN 'INDIRECT' THEN TC.[DESCRIP]
                        END AS [ORDER TYPE] ,
                        O.[ORDERNUM] ,
                        CASE O.[ORDERTYPE]
                          WHEN 'REPAIR' THEN S.[SECTIONNUM]
                          WHEN 'INDIRECT' THEN ''
                        END ,
                        U.UNITNUMBER --[dbo].TMT_UNITNUMBER(O.UNITID) AS [UNITNUMBER]
                        ,
                        CASE O.[ORDERTYPE]
                          WHEN 'REPAIR' THEN C.[DESCRIP]
                          WHEN 'INDIRECT' THEN ''
                        END ,
                        T.[STATUS] ,
                        O.[UNITID] ,
                        'ORDERLN' ,
                        T.[LINEID] ,
                        ISNULL(TC2.[code],
                               [dbo].[TMT_GLOBALS_GLBVALUE]('S', O.[SHOPID],
                                                            'PAYROLLDIREC')) AS PAYROLLCODE ,
                        SUM(L.HOURS) ,
                        OST.ESTTIME AS [JOBCODETIME/HRS] ,
                        CASE JF.ACTUALHOURSBASED
                          WHEN 'N' THEN SUM(OSTS.SRTTIME)
                          WHEN 'Y'
                          THEN DATEDIFF(MINUTE, T.[STARTTIME], T.[ENDTIME])
                               / 60.0
                        END AS [JOBTASKTIMES] ,
                        OST.JOBCODEALLOC AS [ALLOCATION] ,
                        O.SHOPID ,
                        CASE O.[ORDERTYPE]
                          WHEN 'REPAIR' THEN E.[EMPCLASS]
                          WHEN 'INDIRECT' THEN A.[CODE]
                        END AS [POSITION] ,
                        CASE COUNT(PD.HOURLYBASE)
                          WHEN 0 THEN PDNULL.[HOURLYBASE]
                          ELSE PD.[HOURLYBASE]
                        END AS [HOURLYBASE]
                FROM    [dbo].[ORDERLNTME] T ( NOLOCK )
                        LEFT OUTER JOIN [dbo].[ORDERS] O ( NOLOCK ) ON O.[ORDERID] = T.[ORDERID]
                        LEFT OUTER JOIN [dbo].[ORDERSEC] S ( NOLOCK ) ON S.[SECTION] = T.[SECTION]
                        LEFT OUTER JOIN [dbo].[ORDERLN] L ( NOLOCK ) ON L.[ORDERID] = T.[ORDERID]
                                                              AND L.[SECTION] = T.[SECTION]
                                                              AND L.[LINEID] = T.[LINEID]
                        LEFT OUTER JOIN [dbo].[CMPONENT] C ( NOLOCK ) ON C.[CODE] = L.[COMPCODE]
                                                              AND C.[CODEKEY] = L.[COMPCDKEY]
                        LEFT OUTER JOIN [dbo].[ORDERLNACT] A ( NOLOCK ) ON A.[LINEID] = L.[LINEID]
                                                              AND A.[CODETYPE] = 'INDIRECT'
                        LEFT OUTER JOIN [dbo].[TMTCODES] TC ( NOLOCK ) ON TC.[CODEKEY] = A.[CODETYPE]
                                                              AND TC.[CODE] = A.[CODE]
                        LEFT OUTER JOIN [dbo].[TMTCODES] TC2 ( NOLOCK ) ON TC.[CODE1] = TC2.[CODE]
                                                              AND TC2.CODEKEY = 'PAYROLLCODE'
                        LEFT OUTER JOIN [DBO].EMPLOYEE E ( NOLOCK ) ON E.EMPID = L.MECHANIC
                        LEFT OUTER JOIN [DBO].ORDERASSMT OST ON OST.ORDERID = O.ORDERID
                                                              AND OST.[SECTION] = T.[SECTION]
                                                              AND E.EMPID = OST.EMPID
                        LEFT OUTER JOIN [dbo].JOBSFLTER JF ON OST.JOBCODEID = JF.JOBCODEID
                                                              AND OST.JOBSFLTID = JF.JOBSFLTID
                        LEFT OUTER JOIN [dbo].ORDERASSIGNTASKS OSTS ON T.ORDERID = OSTS.ORDERID
                                                              AND T.SECTION = OSTS.SECTION
                                                              AND OSTS.CHECKED = 'Y'
                        LEFT OUTER JOIN [dbo].PAYGRADEDTL PDNULL ON ( PDNULL.PAYGRADEID = E.PAYGRADEID
                                                              AND ( ISNULL(PDNULL.SHOPID,
                                                              '') = '' )   --6/18/13
                                                              AND PDNULL.WRKSHIFTID = E.PRIMSHIFT
                                                              )
                                                              AND PDNULL.HOURLYBASE <> 0
                        LEFT OUTER JOIN [dbo].PAYGRADEDTL PD ON ( PD.PAYGRADEID = E.PAYGRADEID
                                                              AND PD.SHOPID = E.SHOPID
                                                              AND PD.WRKSHIFTID = E.PRIMSHIFT
                                                              )
                        LEFT JOIN [dbo].[UNITS] U ( NOLOCK ) ON U.UNITID = O.UNITID
                WHERE   T.[EMPTIMEID] = @EMPTIMEID
                GROUP BY T.[STARTTIME] ,
                        T.[ENDTIME] ,
                        O.[ORDERTYPE] ,
                        TC.[DESCRIP] ,
                        S.[SECTIONNUM] ,
                        U.UNITNUMBER ,
                        O.[ORDERNUM] ,
                        C.[DESCRIP] ,
                        T.[STATUS] ,
                        O.[UNITID] ,
                        T.[LINEID] ,
                        JF.ACTUALHOURSBASED ,
                        OST.ESTTIME ,
                        OST.JOBCODEALLOC ,
                        O.[SHOPID] ,
                        TC2.[CODE] ,
                        E.[EMPCLASS] ,
                        A.[CODE] ,
                        PD.HOURLYBASE ,
                        PDNULL.HOURLYBASE


-- copy rows to return table and order the rows in time sequence
        INSERT  INTO @TIMECARD
                ( [STARTDATE] ,
                  [ENDDATE] ,
                  [JOBTIME] ,
                  [DESCRIPTION] ,
                  [ORDERNUM] ,
                  [SECTIONNUM] ,
                  [UNITNUMBER] ,
                  [COMPDESC] ,
                  [STATUS] ,
                  [ROTIME] ,
                  [INDTIME] ,
                  [BREAKTIME] ,
                  [LUNCHTIME] ,
                  [UNITID] ,
                  [TABLENAME] ,
                  [TABLEID] ,
                  [PAYROLLCODE] ,
                  [ACTUALHOURS] ,
                  [JOBHOURS] ,
                  [JOBTASKHOURS] ,
                  [ALLOCATION] ,
                  [SHOPID] ,
                  [POSITION] ,
                  [HOURLYBASE]
                )
                SELECT  [STARTDATE] ,
                        [ENDDATE] ,
                        ISNULL([JOBTIME], 0) ,
                        [DESCRIPTION] ,
                        [ORDERNUM] ,
                        [SECTIONNUM] ,
                        [UNITNUMBER] ,
                        [COMPDESC] ,
                        [STATUS] ,
                        [ROTIME] ,
                        [INDTIME] ,
                        [BREAKTIME] ,
                        [LUNCHTIME] ,
                        [UNITID] ,
                        [TABLENAME] ,
                        [TABLEID] ,
                        [PAYROLLCODE] ,
                        ISNULL([ACTUALHOURS], 0) ,
                        ISNULL([JOBCODETIME/HRS], 0) ,
                        ISNULL([JOBTASKTIMES], 0) ,
                        ISNULL([ALLOCATION], 0) ,
                        [SHOPID] ,
                        [POSITION] ,
                        [HOURLYBASE]
                FROM    @TIMECARDTABLE
                ORDER BY [STARTDATE] ,
                        [ENDDATE]



-- Insert employee Clock-out record
        SELECT  @ENDDATE = ( SELECT [ENDDATE]
                             FROM   [dbo].[EMPTIME] (NOLOCK)
                             WHERE  [EMPTIMEID] = @EMPTIMEID
                           )
        IF ISNULL(@ENDDATE, 0) > 0 
            BEGIN
                INSERT  INTO @TIMECARD
                        ( [STARTDATE] ,
                          [ENDDATE] ,
                          [DESCRIPTION] ,
                          [STATUS] ,
                          [PAYROLLCODE] ,
                          [SHOPID] ,
                          [POSITION]
                        )
                        SELECT  [ENDDATE] ,
                                [ENDDATE] ,
                                'Clock-Out' ,
                                EMPTIME.[STATUS] ,
                                [dbo].[TMT_GLOBALS_GLBVALUE]('C', 'TMT',
                                                             'PAYROLLDIREC') AS PAYROLLCODE ,
                                E.SHOPID ,
                                E.EMPCLASS
                        FROM    [dbo].[EMPTIME] (NOLOCK)
                                JOIN [dbo].[EMPLOYEE] E ( NOLOCK ) ON E.[EMPID] = EMPTIME.[EMPID]
                        WHERE   [EMPTIMEID] = @EMPTIMEID
            END



---- calculate idle times
        SELECT  @MINROWID = ISNULL(MIN(ROWID), 1)
        FROM    @TIMECARD

        SELECT  @MAXROWID = [dbo].[TMT_INCREMENT](ISNULL(MAX(ROWID), 1))
        FROM    @TIMECARD

        SET @TMPENDDATE = NULL
        SET @SUMIDLE = 0

        WHILE @MINROWID < @MAXROWID 
            BEGIN
                SELECT  @STARTDATE = [STARTDATE] ,
                        @ENDDATE = [ENDDATE]
                FROM    @TIMECARD
                WHERE   [ROWID] = @MINROWID

                IF @TMPENDDATE IS NOT NULL 
                    BEGIN
                        SET @TEMPIDLE = ABS(ISNULL(DATEDIFF(minute,
                                                            @TMPENDDATE,
                                                            @STARTDATE), 0))
                        SET @SUMIDLE = ISNULL(@SUMIDLE, 0) + @TEMPIDLE
                    END

                SET @STARTDATE = NULL
                SET @TEMPIDLE = NULL
                SET @TMPENDDATE = @ENDDATE
                SET @ENDDATE = NULL
                SET @MINROWID = [dbo].[TMT_INCREMENT](@MINROWID)
            END




        IF ISNULL(@SUMIDLE, -1) <> -1 
            BEGIN


                UPDATE  @TIMECARD
                SET     [IDLETIME] = @SUMIDLE--,
--            [JOBTIME] =  @SUMIDLE
                WHERE   [ROWID] = @MAXROWID - 1

            END


        RETURN
    END
GO
