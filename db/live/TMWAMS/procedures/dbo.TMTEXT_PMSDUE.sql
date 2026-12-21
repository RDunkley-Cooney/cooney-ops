----------------------------------
---  TMT AMS from TMWSYSTEMS
--- VERSION 9.20.00 SQL SCRIPT
---    TMT920_Script2.sql
--- CHANGED 03/21/2008  MB
--- CHANGED 10/31/2007 MB
--- CHANGED 07/21/2006 MB
--- CHANGED 02/02/2006 MB
--- CHANGED 05/17/2004 MB
----------------------------------
CREATE PROCEDURE [dbo].[TMTEXT_PMSDUE] (  @UNITID [INTEGER] = NULL,
@SHOPID [VARCHAR](12) = NULL,
@CUSTOMERID [VARCHAR] (12) = NULL,
@PHYLOCATION [VARCHAR](12)  = NULL,
@PHYSHOPLOCATION [VARCHAR](12)  = NULL,
@COSTCENTER [VARCHAR](12)  = NULL,
@MAKE [VARCHAR](12)  = NULL,
@MODEL [VARCHAR](12)  = NULL,
@DIVISIONCD [VARCHAR](12)  = NULL,
@STATUS [VARCHAR](12)  = NULL,
@DEPTCODE [VARCHAR](12)  = NULL,
@ACTIVITY [VARCHAR](12)  = NULL,
@UNITTYPE [VARCHAR](12)  = NULL,
@FLEETID [VARCHAR](12)  = NULL,
@MODELYEAR [INTEGER]  = NULL,
@PMCOMPCODE [VARCHAR](12)  = NULL,
@PMTYPE [VARCHAR](12)  = NULL,
@UNITUSERFLD1 [VARCHAR](12)  = NULL,
@UNITUSERFLD2 [VARCHAR](12)  = NULL,
@UNITUSERFLD3 [VARCHAR](12)  = NULL,
@UNITUSERFLD4 [VARCHAR](12)  = NULL,
@UNITUSERFLD5 [VARCHAR](12)  = NULL,
@UNITUSERFLD6 [VARCHAR](12)  = NULL,
@UNITUSERFLD7 [VARCHAR](12)  = NULL,
@UNITUSERFLD8 [VARCHAR](12)  = NULL,
@STARTDATE [DATETIME] = NULL,
@ENDDATE [DATETIME] = NULL,
@PMPERCENT  [NUMERIC] (15,6) = NULL)
AS
BEGIN
  DECLARE @UNITCOUNT [INTEGER]
  DECLARE @UNITIDINT [INTEGER]
  DECLARE @CUSTID    [INTEGER]
  DECLARE @BLANK [CHAR](1)
  DECLARE @YES [CHAR](1)
  DECLARE @NO [CHAR](1)


  SET @YES =CHAR(89)
  SET @NO = CHAR(78)
  SET @BLANK = CHAR(32)
  SET @UNITCOUNT = 1
  SET @CUSTID =[dbo].[TMT_CUSTID](@CUSTOMERID)
  
  
  IF ISNULL(@UNITID,@BLANK) <> @BLANK
  BEGIN
  
  SET @UNITCOUNT = [dbo].[TMT_UNITNAME_COUNT]
                          (@UNITID,
                          @CUSTID,
                          'TMT',
                          NULL,--@UNITTYPE [VARCHAR](12) = NULL,
                          NULL)--@UNITMAKE [VARCHAR](12) = NULL
  END
  
  IF @UNITCOUNT = 1
  BEGIN
  SELECT @UNITIDINT = [dbo].[TMT_UNITIDFROMUNITNUMBER]
                            (@UNITID,
                            @CUSTID,
                            'TMT',
                            NULL,
                            NULL,
                            @YES)
  
  
  
  IF ISNULL(@UNITIDINT,-1) = -1
  BEGIN
  SELECT @UNITIDINT = [dbo].[TMT_UNITIDFROMUNITNUMBER]
                            (@UNITID,
                            NULL,
                            'TMT',
                            NULL,
                            NULL,
                            @YES)
  END
  
  IF ISNULL(@UNITIDINT,-1) = -1
  BEGIN
    SET @UNITIDINT = NULL
  END
  
  
  
  EXEC [dbo].[SP_PMSDUE]     @UNITIDINT,
                              @SHOPID,
                              'F',
                              @CUSTID,
                              @PHYLOCATION,
                              @PHYSHOPLOCATION,
                              @COSTCENTER,
                              @MAKE,
                              @MODEL,
                              @DIVISIONCD,
                              @STATUS,
                              @DEPTCODE,
                              @ACTIVITY,
                              @UNITTYPE,
                              @FLEETID,
                              @MODELYEAR,
                              @PMCOMPCODE,
                              @PMTYPE,
                              @UNITUSERFLD1,
                              @UNITUSERFLD2,
                              @UNITUSERFLD3,
                              @UNITUSERFLD4,
                              @UNITUSERFLD5,
                              @UNITUSERFLD6,
                              @UNITUSERFLD7,
                              @UNITUSERFLD8,
                              @STARTDATE,
                              @ENDDATE,
                              @PMPERCENT
  END
  ELSE
    BEGIN
      PRINT 'Error: Duplicate Unit Numbers'
    END
END
GO
