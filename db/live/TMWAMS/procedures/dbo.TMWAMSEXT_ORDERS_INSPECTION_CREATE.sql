----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
---     PCR8005.sql
--- CHANGED 09/29/2015 MA Added SET NOCOUNT ON
--- CHANGED 2/6/2012  MB PCR:8005
--- CHANGED 03/18/2011 JDP PCR7400
--- CHANGED 03/04/2011 JDP PCR7400
--- CHANGED 06/09/2010 SR6712:MB
--- CHANGED 02/04/2010 SR6712:MB
--- CREATED 01/11/2010 SR6712:MB
----------------------------------
CREATE PROCEDURE [dbo].[TMWAMSEXT_ORDERS_INSPECTION_CREATE]
@INSPRPTID INT OUTPUT ,
@ERRORID INT OUTPUT ,
@UNITID VARCHAR(24) ,
@CUSTID VARCHAR(12) = NULL ,
@EMPID VARCHAR(12) ,
@DRIVERID VARCHAR(12) = NULL ,
@INSPECTTYPE VARCHAR(12) = NULL ,
@INSPECTDATE DATETIME = NULL ,
@REMARKS VARCHAR(255) = NULL ,
@ISSUEFAILCATEGORY VARCHAR(MAX) = NULL ,
@ISSUEFAILCOMMET VARCHAR(MAX) = NULL ,
@ISSUEFAILCOMPLTID VARCHAR(MAX) = NULL
AS
BEGIN

DECLARE @UNITIDINT [INTEGER]
DECLARE @CUSTIDINT [INTEGER]
DECLARE @UNITCOUNT [INTEGER]

SET NOCOUNT ON

SET @ERRORID = 0
/*Added test to see if @@CUSTID was blank, if so make it null*/
SET @CUSTID = NULLIF(@CUSTID,'')

IF ISNULL(@UNITID, '') <> ''
BEGIN
/*PCR7400 - Changed to send customername to unitname count for case in PCR7400 where
dup units are present and user is passing in customername. the customer
differentiates duplicate units so if the customer is passed in only one
unit should return */
SET @UNITCOUNT = ISNULL([dbo].[TMT_UNITNAME_COUNT](@UNITID,
@CUSTID, 'TMT',
NULL,--@UNITTYPE [VARCHAR](12) = NULL,
NULL), -1)--@UNITMAKE [VARCHAR](12) = NULL

END

/*PCR7400 - Moved this outside of the if statement because the customerid is needed farther down and for the
else statement in the following if statment */
SET @CUSTIDINT = NULLIF(ISNULL([dbo].[TMT_CUSTID](@CUSTID), -1), -1)

IF @UNITCOUNT < 2
BEGIN
SELECT  @UNITIDINT = ISNULL([dbo].[TMT_UNITIDFROMUNITNUMBER](@UNITID,
@CUSTID, 'TMT',
NULL, NULL, 'Y'),
-4)

IF @UNITIDINT = -1
BEGIN
SET @UNITIDINT = -4
END
END
ELSE
BEGIN
/*PCR7400 - Added this test for duplicate units. Since you can only have one customer per unit,
you will either have a unique customer or no customer at all and you not have duplicate unit
numbers without a customer on more than one unit, so if the customername is null then it will
retrieve only one unit*/
SELECT  @UNITIDINT = UNITID
FROM    [dbo].[UNITS]
WHERE   [UNITNUMBER] = @UNITID
AND ISNULL([CUSTID], '') = ISNULL(@CUSTIDINT, '')
END

IF NOT EXISTS ( SELECT  [UNITID]
FROM    [dbo].[UNITS] (NOLOCK)
WHERE   [UNITID] = @UNITIDINT
AND [ACTIVECODE] = 'Y' )
BEGIN
SET @UNITIDINT = -1
SET @ERRORID = 517 -- INVALID UNITID
--PRINT 'UNITDID'
END

IF ISNULL(@CUSTIDINT, -1) > 0
BEGIN
IF NOT EXISTS ( SELECT  [CUSTID]
FROM    [dbo].[CUSTOMERS] (NOLOCK)
WHERE   [CUSTID] = @CUSTIDINT
AND [ACTIVECODE] = 'Y' )
BEGIN
SET @UNITIDINT = -1
SET @ERRORID = 563 -- Invalid CUSTID
END
END

IF @UNITIDINT > 0
BEGIN
EXEC [dbo].[USP_ORDERS_INSPECTION_CREATE] @INSPRPTID OUTPUT,
@ERRORID OUTPUT, @UNITIDINT, @EMPID, @DRIVERID,
@INSPECTTYPE, @INSPECTDATE, @REMARKS, @ISSUEFAILCATEGORY,
@ISSUEFAILCOMMET, @ISSUEFAILCOMPLTID
END

END
GO
