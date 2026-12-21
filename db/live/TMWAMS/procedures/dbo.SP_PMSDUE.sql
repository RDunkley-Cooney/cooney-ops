----------------------------------
---  TMT AMS from TMWSYSTEMS
--- VERSION 9.20.00 SQL SCRIPT
---    TMT920_Script2.sql
--- CHANGED 03/21/2008 MB
--- CHANGED 02/23/2007 MB
--- CHANGED 02/13/2007 MB
--- CHANGED 06/20/2006 MB
--- CHANGED 06/15/2006 MB
--- CHANGED 05/13/2006 MB
--- CHANGED 05/03/2006 MB
--- CHANGED 02/21/2006 MB
--- CHANGED 02/02/2006 MB
--- Created 01/03/2006 MB
----------------------------------
CREATE  PROCEDURE [dbo].[SP_PMSDUE] ( @UNITID [INTEGER] = NULL,
                                      @SHOPID [VARCHAR](12) = NULL,
                                      @UNITDETAILS [CHAR](1) = 'F',
                                      @CUSTOMERID [INTEGER] = NULL,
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
                                      @PMPERCENT NUMERIC(15,6) = NULL)
AS
BEGIN

  DECLARE @CURRENTDATE [DATETIME]
  SET @CURRENTDATE = GETDATE()
  SET @CUSTOMERID = NULLIF(@CUSTOMERID,-1)

  
  IF @UNITDETAILS = 'F'
  BEGIN
    SELECT
      [UNITID],
      [UNITNUMBER] AS UNITNUMBER,
      [DESCRIPTION] AS [DESCRIPTION],
      [SCHEDTYPE] AS TYPE,
      [LASTDONE],
      [LASTRDING],
      [DUEPERCENT],
      [DEPRANK],
      [INTERVAL],
      [UTILIZATION] AS UTILIZATION,
      [METERTYPE],
      [METERDEFID],
      [COMPCDKEY],
      [COMPCODE],
      [LASTRDINGDATE] AS [LASTREADINGDATE],
      [PMLASTDONEMETER] AS [PMLASTDONEMETER],
      [DUEDATE]
    FROM  [dbo].[TMT_PMSDUE]
                            (@UNITID ,
                            @SHOPID ,
                            @CUSTOMERID ,
                            @CURRENTDATE ,
                            @PHYLOCATION ,
                            @PHYSHOPLOCATION ,
                            @COSTCENTER ,
                            @MAKE ,
                            @MODEL ,
                            @DIVISIONCD,
                            @STATUS,
                            @DEPTCODE ,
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
                            @PMPERCENT)
    ORDER BY [UNITID],[DUEPERCENT]
  END
  ELSE
    BEGIN
      SELECT
      TPM.[UNITID],
      TPM.[UNITNUMBER] AS UNITNUMBER,
      TPM.[DESCRIPTION] AS [DESCRIPTION],
      TPM.[SCHEDTYPE] AS SCHEDTYPE,
      TPM.[LASTDONE],
      TPM.[LASTRDING],
      TPM.[DUEPERCENT],
      TPM.[DEPRANK],
      TPM.[INTERVAL] AS INTERVAL,
      TPM.[UTILIZATION] AS UTILIZATION,
      TPM.[METERTYPE],
      TPM.[METERDEFID],
      TPM.[COMPCDKEY],
      TPM.[COMPCODE],
      TPM.[LASTRDINGDATE] AS [LASTREADINGDATE],
      TPM.[PMLASTDONEMETER] AS [PMLASTDONEMETER],
      TPM.[FLEETID],
      TPM.[DOMICILE],
      TPM.[COSTCTCODE],
      TPM.[DEPTCODE],
      TPM.[ACTIVCODE],
      TPM.[DIVISIONCD],
      TPM.[STATUS],
      TPM.[UNITTYPE] AS UNITTYPE,
      TPM.[MAKE],
      TPM.[MODEL],
      TPM.[MODELYEAR],
      TPM.[CUSTOMERNAME],
      TPM.[INSERVICE],
      TPM.[VENDOR],
      TPM.[UNITUSERFLD1],
      TPM.[UNITUSERFLD2],
      TPM.[UNITUSERFLD3],
      TPM.[UNITUSERFLD4],
      TPM.[UNITUSERFLD5],
      TPM.[UNITUSERFLD6],
      TPM.[UNITUSERFLD7],
      TPM.[UNITUSERFLD8],
      TPM.[PHYLOCATION],
      TPM.[PHYSHOPLOCATION],
      TPM.[UNITDESCRIP] AS UNITDESCRIP,
      TPM.DUEDATE
      FROM  [dbo].[TMT_PMSDUE]
                              (@UNITID ,
                              @SHOPID ,
                              @CUSTOMERID ,
                              @CURRENTDATE ,
                              @PHYLOCATION ,
                              @PHYSHOPLOCATION ,
                              @COSTCENTER ,
                              @MAKE ,
                              @MODEL ,
                              @DIVISIONCD,
                              @STATUS,
                              @DEPTCODE ,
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
                              @PMPERCENT) TPM
                  ORDER BY TPM.[UNITID],TPM.[DUEPERCENT]
     END
END
GO
