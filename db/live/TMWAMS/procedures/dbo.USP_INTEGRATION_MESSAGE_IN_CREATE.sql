----------------------------------
---  TMT AMS from TMWSYSTEMS
--- VERSION 10.00.03 SQL SCRIPT
--- TMT1000_Script1.sq
---  CHANEGD 03/17/2009 MB
---  CHANGED 02/19/2009 MB
---  CHANGED 02/02/2009 MB
---  CHANGED 01/28/2008 MB
---  CHANGED 02/05/2007 MB
----------------------------------
CREATE PROCEDURE USP_INTEGRATION_MESSAGE_IN_CREATE
(
@TRACERINID    [INTEGER] OUTPUT ,
@COMPANYID     [VARCHAR](12) = NULL,
@MESSAGETYPE   [VARCHAR](50) = NULL,
@MESSAGETEXT   [VARCHAR](50) = NULL,
@UNITID        [INTEGER]     = NULL,
@UNITNUMBER    [VARCHAR](24) = NULL,
@DRIVERNUM     [VARCHAR](12) = NULL,
@SHOPID        [VARCHAR](12) = NULL,
@ODOMETER      [NUMERIC](15,6) = NULL,
@ODOMETERUOM   [CHAR](1) = 'M',
@ENGINEHOURS   [NUMERIC](15,6) = NULL,
@LOADAMOUNT    [NUMERIC](15,6) = NULL,
@LOADUOM       [CHAR](1) = 'Y',
@LONGITUDE     [NUMERIC](15, 6) =NULL,
@LATITUDE      [NUMERIC](15, 6) =NULL,
@DATE          [DATETIME] = NULL,
@TIME          [DATETIME] = NULL,
@PROCESSED     [SMALLINT] = 0,
@INTEGRATIONID [INTEGER]
)
AS
BEGIN
  DECLARE @ERRORS [INTEGER]
  DECLARE @METERDATE [VARCHAR](24)
  DECLARE @XREFUNITNUMBER [VARCHAR](24)
  DECLARE @SERVERTIMEZONE INT
  DECLARE @SERVERTIME DATETIME
  DECLARE @UCTDATE DATETIME
  SET @MESSAGETEXT = ISNULL(@MESSAGETEXT,'Message text is empty')
  SET @ODOMETERUOM = ISNULL(@ODOMETERUOM,'M')
  SET @LOADUOM = ISNULL(@LOADUOM,'Y')
  SET @ODOMETER = ROUND(@ODOMETER, 0)
  SET @LOADAMOUNT = ROUND(@LOADAMOUNT,0)
  SET @ENGINEHOURS = ROUND(@ENGINEHOURS,0)
  SET @SERVERTIME =  GETDATE()  -- '2009-03-19 16:30:18.640'
  SET @UCTDATE = GETUTCDATE() 


  SELECT @SERVERTIMEZONE = DATEDIFF ( hh ,@UCTDATE,@SERVERTIME ) 


  
  
  IF ISNULL(@TRACERINID,-1) = -1
  BEGIN
      INSERT INTO [dbo].[INTEGRATION_MESSAGE_IN]( [COMPANYID],
                                                  [MESSAGETYPE],
                                                  [MESSAGETEXT],
                                                  [DRIVERNUM],
                                                  [SHOPID],
                                                 -- [ODOMETER],
                                                 -- [ODOMETERUOM],
                                                --  [ENGINEHOURS],
                                                 -- [LOADAMOUNT],
                                                --  [LOADUOM],                                                 
                                                  [DATE],
                                                  [TIME],
                                                  [INTEGRATIONID],
                                                  [UNITID],
                                                  [UNITNUMBER])
      
      VALUES( @COMPANYID,
              @MESSAGETYPE,
              @MESSAGETEXT,
              @DRIVERNUM,
              @SHOPID,
              @DATE,
              @TIME,
              @INTEGRATIONID,
              @UNITID ,
              @UNITNUMBER)
  
  SET @TRACERINID = SCOPE_IDENTITY( )  --- it must be like this
  
  
  SET @METERDATE =  DATENAME(mm,@DATE) +' '+
                    DATENAME(dd,@DATE)+' '+
                    DATENAME(yyyy,@DATE)+' '+
                    DATENAME(hh,@TIME)+':'+
                    DATENAME (MI,@TIME)
  
  SELECT @METERDATE = DATEADD(hh, @SERVERTIMEZONE,@METERDATE)

  IF ISNULL(@UNITID, 0 ) = 0
    BEGIN
      SELECT @XREFUNITNUMBER = [dbo].[TMT_INTEGRATION_XREF](NULL,
                                                            @UNITNUMBER,
                                                            @INTEGRATIONID,
                                                            'UNITID')
    END
  
  IF @XREFUNITNUMBER = 'UNKNOWN'
    BEGIN
      SELECT @UNITNUMBER = [dbo].[TMT_INTEGRATION_XREF](@UNITNUMBER,
      NULL,
      @INTEGRATIONID,
      'UNITID')
      SELECT @UNITID = ISNULL([UNITID],-1)
      FROM [UNITS]
      WHERE [UNITNUMBER] = @UNITNUMBER
    END
    ELSE
    BEGIN
      SELECT @UNITID = ISNULL([UNITID],-1)
      FROM [UNITS]
      WHERE [UNITNUMBER] = @XREFUNITNUMBER
    END
  
  IF @UNITID <> -1
    BEGIN

    EXEC [dbo].[USP_INTEGRATION_MESSAGE_PROCESS_INBOUND]    @ERRORS OUTPUT,
                                                            @TRACERINID,
                                                      @COMPANYID,
                                                            @MESSAGETEXT,
                                                            @DRIVERNUM,
                                                            @SHOPID,
                                                            @MESSAGETYPE,
                                                            @UNITID,
                                                            @ODOMETER,
                                                            @ODOMETERUOM,
                                                            @ENGINEHOURS,
                                                            @LOADAMOUNT,
                                                            @LOADUOM,
                                                            @METERDATE, 
                                                            @LONGITUDE,
                                                            @LATITUDE,                                                         
                                                            @INTEGRATIONID
    END 
  END
END
GO
