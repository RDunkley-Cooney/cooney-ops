----------------------------------
--PROVIDES TMT_PENDINGORDERS_WITHOUT_ITEMREQS_SHOP
--REQUIRES none
--MINVERSION 18.2

--- TMT AMS from TMWSYSTEMS
--- Changed 05/16/2018 GS WE-214567, Added PHYSHOPLOCATION column to result
--- Changed 04/07/2017 SH WE-203488, Added JobCodeNumber column to result
--- Changed 04/03/2017 CJB WE-206635, Last update removed CustomerName and Unitnumber.  Adding them back
--- Changed 03/14/2017 CJB WE-202633, Changed Removed Unions
--- Changed 03/14/2017 CJB WE-202633, Changed removal section to not use a while loop
--- Changed 07/27/2016 SK WE: 200617, changed [WARSTATUS] from CHAR(1) to CHAR(12)
--- Changed 06/13/2016 SK PTS: 102284, changed unit number from CHAR(12) to CHAR(24)
--- CREATED 04/14/2015  RA PTS: 87515 - Old version was not filtering by shopid (TMT_PENDINGORDERS_WITHOUT_ITEMREQS) so created new Function to not break C/S
---						Now allows null for all shops
----------------------------------

CREATE FUNCTION [dbo].[TMT_PENDINGORDERS_WITHOUT_ITEMREQS_SHOP] ( @UNITID [INTEGER] = NULL, @SHOPID [VARCHAR](12) = NULL )
RETURNS @TEMPTABLE TABLE
(
[TEMPID]          [INTEGER]        IDENTITY(1, 1) NOT NULL
, [ORDERID]         [INTEGER]        NULL
, [ORDERNUM]        [CHAR](12)       NOT NULL
, [SHOPID]          [CHAR](12)       NULL
, [OPENED]          [DATETIME]       NULL
, [PRIORITY]        [INTEGER]        NULL
, [OPRIORITY]       [INTEGER]        NULL
, [COMPCDKEY]       [CHAR](12)       NULL
, [COMPCODE]        [CHAR](12)       NULL
, [COMPLAINT]       [CHAR](12)       NULL
, [REPREASON]       [CHAR](12)       NULL
, [WARSTATUS]       [CHAR](12)       NULL
, [VENDORID]        [CHAR](12)       NULL
, [CUSTID]          [CHAR](12)       NULL
, [NAME]            [VARCHAR](60)    NULL
, [CUSTOMERNAME]    [VARCHAR](12)    NULL --WE-206635
, [DELREASON]       [CHAR](12)       NULL
, [SECCOMMENT]      [VARCHAR](5000)  NULL
, [SECTION]         [INTEGER]        NULL
, [CAMPORDERID]     [INTEGER]        NULL
, [CAMPSECTION]     [INTEGER]        NULL
, [WARRTYPE]        [CHAR](12)       NULL
, [BILLABLE]        [CHAR](1)        NULL
, [UNITID]          [INTEGER]        NULL
, [UNITNUMBER]      [VARCHAR](24)    NULL --WE-206635
, [UNITDESC]        [VARCHAR](60)    NULL
, [CAMPNUMBER]      [VARCHAR](12)    NULL
, [COMPDESC]        [VARCHAR](60)    NULL
, [SECTIONNUM]      [VARCHAR](12)    NULL
, [ESTTIME]         [NUMERIC](15, 6) NULL
, [STATUS]          [VARCHAR](12)    NULL
, [EMPID]           [VARCHAR](12)    NULL
, [JOBCODENUMBER]   [VARCHAR](26)    NULL
, [PHYSHOPLOCATION] [CHAR](12)       NULL --WE-214567
,
PRIMARY KEY CLUSTERED ( [TEMPID] )
)
AS
BEGIN
/*TABLE OF RECORDS TO BE DROPPED WE-202633*/
DECLARE @DROP TABLE ( TEMPID INT )

/* FILL TEMP TABLE WITH ROWS FROM QUERY */
IF @SHOPID = ''
SET @SHOPID = NULL

IF @UNITID = ''
SET @UNITID = NULL

INSERT INTO @TEMPTABLE ( [ORDERID]
, [ORDERNUM]
, [SHOPID]
, [OPENED]
, [PRIORITY]
, [OPRIORITY]
, [COMPCDKEY]
, [COMPCODE]
, [COMPLAINT]
, [REPREASON]
, [WARSTATUS]
, [VENDORID]
, [CUSTID]
, [NAME]
, [CUSTOMERNAME] --WE-206635
, [DELREASON]
, [SECCOMMENT]
, [SECTION]
, [CAMPORDERID]
, [CAMPSECTION]
, [WARRTYPE]
, [BILLABLE]
, [UNITID]
, [UNITNUMBER]   --WE-206635
, [PHYSHOPLOCATION] --WE-214567
, [UNITDESC]
, [CAMPNUMBER]
, [COMPDESC]
, [SECTIONNUM]
, [ESTTIME]
, [STATUS]
, [EMPID]
, [JOBCODENUMBER] )
SELECT          O.[ORDERID]                                                                                                          AS ORDERID
, O.[ORDERNUM]                                                                                                         AS ORDERNUM
, O.[SHOPID]                                                                                                           AS SHOPID
, S.[OPENED]                                                                                                           AS OPENED
, S.[PRIORITY]                                                                                                         AS PRIORITY
, O.[PRIORITY]                                                                                                         AS OPRIORITY
, S.[COMPCDKEY]                                                                                                        AS COMPCDKEY
, S.[COMPCODE]                                                                                                         AS COMPCODE
, S.[COMPLAINT]                                                                                                        AS COMPLAINT
, S.[REPREASON]                                                                                                        AS REPREASON
, S.[WARSTATUS]                                                                                                        AS WARSTATUS
, S.[VENDORID]                                                                                                         AS VENDORID
, O.[CUSTID]                                                                                                           AS CUSTID
, C.NAME                                                                                                               AS [NAME]
, C.CUSTOMERNAME                                                                                                       AS [CUSTOMERNAME]
, S.[DELREASON]                                                                                                        AS DELREASON
, S.[SECCOMMENT]                                                                                                       AS SECCOMMENT
, S.[SECTION]                                                                                                          AS SECTION
, S.[CAMPORDERID]                                                                                                      AS CAMPORDERID
, S.[CAMPSECTION]                                                                                                      AS CAMPSECTION
, S.[WARRTYPE]                                                                                                         AS WARRTYPE
, S.[BILLABLE]                                                                                                         AS BILLABLE
, O.[UNITID]                                                                                                           AS UNITID
, U.UNITNUMBER --WE-206635
, U.[PHYSHOPLOCATION]                                                                                                  AS PHYSHOPLOCATION --WE-214567
, ( SELECT [DESCRIP] FROM [dbo].[UNITS] WITH ( NOLOCK ) WHERE [UNITID] = O.[UNITID] )                                  AS [UNITDESC]
, ( SELECT [CAMPNUMBER] FROM [dbo].[CAMPORDER] WITH ( NOLOCK ) WHERE [ORDERID] = S.[CAMPORDERID] )                     AS CAMPNUMBER
, ( SELECT [DESCRIP] FROM [dbo].[CMPONENT] WITH ( NOLOCK ) WHERE [CODE] = S.[COMPCODE] AND [CODEKEY] = S.[COMPCDKEY] ) AS COMPDESC
, S.[SECTIONNUM]                                                                                                       AS SECTIONNUM
, A.[ESTTIME]                                                                                                          AS ESTTIME
, A.[STATUS]                                                                                                           AS STATUS
, A.[EMPID]                                                                                                            AS EMPID
, ( SELECT [JOBCODENUM] FROM [dbo].JOBCODES WITH ( NOLOCK ) WHERE [JOBCODEID] = A.[JOBCODEID] )                        AS JOBCODENUMBER
FROM            ORDERS        O WITH ( NOLOCK )
INNER JOIN      ORDERSEC      S WITH ( NOLOCK )
ON S.ORDERID     = O.ORDERID
INNER JOIN      dbo.UNITS     U WITH ( NOLOCK )
--WE-206635
ON U.UNITID      = O.UNITID
LEFT OUTER JOIN dbo.CUSTOMERS C WITH ( NOLOCK )
--WE-206635
ON C.CUSTID      = O.CUSTID
LEFT JOIN       ORDERASSMT    A WITH ( NOLOCK )
ON A.ORDERID     = S.ORDERID
AND A.SECTION = S.SECTION
WHERE           ( O.[ORDERID]       = S.[ORDERID] )
AND ( O.[ORDERTYPE] = 'REPAIR' )
AND ( O.[STATUS]    = 'PENDING' )
AND ( O.[UNITID]    = @UNITID OR @UNITID IS NULL )
AND ( O.SHOPID      = @SHOPID OR @SHOPID IS NULL )
AND ( S.[SECSTATUS] IN ( 'OPEN', 'PENDING' ))

/* IF A SECTION HAS ITEMS ON ORDER THEN REMOVE THAT ROW, WE-202633 UPDATE MADE HERE */
INSERT INTO @DROP
SELECT     T.TEMPID
FROM       @TEMPTABLE  T
INNER JOIN dbo.ITEMREQ IQ ( NOLOCK )
ON IQ.ORDERID     = T.ORDERID
AND IQ.SECTION = T.SECTION
WHERE      IQ.REQSTATUS IN ( 'OPEN', 'ORDERED' )

INSERT INTO @DROP
SELECT     T.TEMPID
FROM       @TEMPTABLE  T
INNER JOIN dbo.ORDERLN L ( NOLOCK )
ON L.ORDERID     = T.ORDERID
AND L.SECTION = T.SECTION
WHERE      L.LINETYPE     = 'PART'
AND L.LINESTATUS NOT IN ( 'RECEIVED', 'CLOSED' )
AND ( L.SHOPID = @SHOPID OR @SHOPID IS NULL )

INSERT INTO @DROP
SELECT     T.TEMPID
FROM       @TEMPTABLE  T
INNER JOIN dbo.ORDERS  O ( NOLOCK )
ON O.ORDERID        = T.ORDERID
INNER JOIN dbo.ORDERLN L ( NOLOCK )
ON L.REFORDERID     = T.ORDERID
AND L.REFSECTION = T.SECTION
WHERE      O.ORDERTYPE      = 'PURCHASE'
AND L.LINESTATUS = 'OPEN'
AND ( O.SHOPID   = @SHOPID OR @SHOPID IS NULL )

INSERT INTO @DROP
SELECT     T.TEMPID
FROM       @TEMPTABLE  T
INNER JOIN dbo.ITEMREQ IQ ( NOLOCK )
ON IQ.ORDERID     = T.ORDERID
AND IQ.SECTION = T.SECTION
WHERE      IQ.REQSTATUS <> 'FILLED'

INSERT INTO @DROP
SELECT     T.TEMPID
FROM       @TEMPTABLE  T
INNER JOIN dbo.PMSCHED P ( NOLOCK )
ON P.UNITID       = T.UNITID
AND P.COMPCODE = T.COMPCODE
WHERE      P.PMSTATUS = 'OPEN'

DELETE FROM @TEMPTABLE
WHERE TEMPID IN ( SELECT DISTINCT TEMPID FROM @DROP )

RETURN
END
GO
