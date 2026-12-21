----------------------------------
---       TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
---    TMT900_Script9.sql
---  CHANGED 05/30/2006  MB
--- 08/21/2003  DN
----------------------------------
CREATE PROCEDURE [dbo].[SP_FIXEDCOST_TOTAL_DATERANGE]
(
@BEGINDATE [DATETIME] = NULL,
@ENDDATE [DATETIME] = NULL,
@BEGINPERIOD [INTEGER] = NULL,
@ENDPERIOD [INTEGER] = NULL,
@UNITID [INTEGER],
@TOTAL [NUMERIC](15,6) OUTPUT
)
AS
BEGIN

DECLARE @DATE1 [VARCHAR](12)
DECLARE @DATE2 [VARCHAR](12)
DECLARE @PERIOD1 [VARCHAR](12)
DECLARE @PERIOD2 [VARCHAR](12)
DECLARE @NOERROR [INTEGER]

SET @NOERROR = 0

--date check
IF (@ENDDATE = '')
BEGIN
RAISERROR('End date can not be blank!', 1, 1)
SET @NOERROR = (@NOERROR + 1)
END

ELSE IF (@BEGINDATE = '')
BEGIN
RAISERROR('Begin date can not be blank!', 1, 1)
SET @NOERROR = (@NOERROR + 1)
END

ELSE IF (@BEGINDATE > @ENDDATE)
BEGIN
RAISERROR('Begin date can not be before end year.', 1, 1)
SET @NOERROR = (@NOERROR + 1)
END

--period check
IF (@ENDPERIOD = '')
BEGIN
RAISERROR('End period can not be blank!', 1, 1)
SET @NOERROR = (@NOERROR + 1)
END

ELSE IF (@BEGINPERIOD = '')
BEGIN
RAISERROR('Begin period can not be blank!', 1, 1)
SET @NOERROR = (@NOERROR + 1)
END

IF (@BEGINPERIOD > @ENDPERIOD)
BEGIN
RAISERROR('Begin period can not be before end period.', 1, 1)
SET @NOERROR = (@NOERROR + 1)
END
--period range and date range check - one or the other has to have values
IF (@BEGINPERIOD IS NULL) AND (@ENDPERIOD IS NULL) AND (@BEGINDATE IS NULL) AND (@ENDDATE IS NULL)
BEGIN
RAISERROR('Either a  period range or date range has to be specified for reporting purposes.', 1, 1)
SET @NOERROR = (@NOERROR + 1)
END

IF @NOERROR = 0
BEGIN
SET @TOTAL = [dbo].[TMT_FIXEDCOST_TOTAL_BYDATERANGE] (@BEGINDATE,
@ENDDATE,
@BEGINPERIOD,
@ENDPERIOD,
@UNITID)



END
END
RETURN
GO
