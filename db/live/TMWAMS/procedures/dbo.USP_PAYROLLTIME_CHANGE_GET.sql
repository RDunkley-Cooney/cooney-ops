----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 9.30 SQL SCRIPT
--- TMT930_Script2.sql
---  MODIFIED 06/18/2008 NNP
---  CREATED 05/06/2008  MB
---------------------------------
--- Exec [dbo].[USP_PAYROLLTIME_CHANGE_GET] 11
CREATE  PROCEDURE [dbo].[USP_PAYROLLTIME_CHANGE_GET]
(
  @INTEGRATIONID [INTEGER]
)
AS
BEGIN
 -- SET NOCOUNT ON
  DECLARE @MIN_PAYROLL_CHANGESID  [INTEGER]
  DECLARE @MAX_PAYROLL_CHANGESID  [INTEGER]
  DECLARE @INSIDE_LOOP_COUNT      [INTEGER] 
  DECLARE @PAYROLL_CHANGESID      [INTEGER]
  DECLARE @INTEGRATION_STAGINGID  [INTEGER]
  DECLARE @PAYROLLTIMEID          [INTEGER]
  DECLARE @INTERADTID             [INTEGER]
  DECLARE @STATUS                 [VARCHAR] (12)
  DECLARE @MESSAGE                [VARCHAR] (6000)
  DECLARE @DEPARTMENT             [VARCHAR] (6)
  DECLARE @TYPE                   [VARCHAR] (12)
  DECLARE @SQL                    [NVARCHAR](4000)
  DECLARE @SERVER                 [VARCHAR] (24)
  DECLARE @DATABASE               [VARCHAR] (24)
  DECLARE @SSTRING                [VARCHAR] (50)
  DECLARE @SOURCESYS	            [VARCHAR] (15)
  DECLARE @DATEIN                 [DATETIME]
  DECLARE @TIMEIN	                [DATETIME]
  DECLARE @USERIN                 [VARCHAR] (15)
  DECLARE @USERID                 [INTEGER]
  DECLARE @GPSTATUS               [VARCHAR] (15)
  DECLARE @PAYPERIOD              [SMALLDATETIME]
  DECLARE @GPEMPLOYEEID           [VARCHAR] (15)
  DECLARE @EMPLOYEECLASS          [VARCHAR] (15)
  DECLARE @JOBTITLE               [VARCHAR] (6)
  DECLARE @PAYCODE                [VARCHAR] (6)
  DECLARE @DIRECT_MINUTES         [NUMERIC] (15,6)
  DECLARE @INDIRECT_MINUTES       [NUMERIC] (15,6)
  DECLARE @QTY                    [NUMERIC] (15,6)
  DECLARE @IMPORTED               [TINYINT]
  DECLARE @SOURCEEMPLOYEEID       [VARCHAR] (15)
  DECLARE @UNITAMT                [VARCHAR] (15)
  DECLARE @CREATEDDATE            [SMALLDATETIME]
  DECLARE @NOW                    [DATETIME]

  DECLARE @XT_PRTIMESHEET  TABLE ([PAYROLL_CHANGESID]     [INTEGER] IDENTITY (1, 1) NOT NULL,
                                  [PAYROLLTIMEID]         [INTEGER]                 NOT NULL,
                                  [INTEGRATION_STAGINGID] [INTEGER]                 NOT NULL, 
                                  [PAYPERIOD]             [SMALLDATETIME]           NOT NULL,
                                  [GPEMPLOYEEID]          [VARCHAR](15)             NOT NULL,
                                  [DIRECT_MINUTES]        [INTEGER]                     NULL,
                                  [INDIRECT_MINUTES]      [INTEGER]                     NULL,  
                                  [SOURCEEMPLOYEEID]      [VARCHAR](15)                 NULL,
                                  [CREATEDDATE]           [SMALLDATETIME]           NOT NULL,
                                  [USERID]                [INTEGER]                 NOT NULL
                                 )

  SET @STATUS  = 'SEND'
  SET @TYPE    = [dbo].[TMT_TRIM](ISNULL([dbo].[TMT_INTEGRATION_INTVALUE](@INTEGRATIONID, 'C', 'TMT', 'ENTERLOGIX'),'N'))
  SET @NOW     = GETDATE()
  
  IF @TYPE = 'Y'
  BEGIN
    SET @SOURCESYS       = 'TMT'
    SET @DATEIN          = [dbo].[TMT_DATE_REMOVE_TIME](@NOW)
    SET @TIMEIN          = [dbo].[TMT_DATE_REMOVE_DATE](@NOW)
    SET @USERIN          = 'sa'
    SET @GPSTATUS        = 'NEW'
    SET @DEPARTMENT      = '160000'
    SET @UNITAMT         = '0'
    SET @EMPLOYEECLASS   = 'Hourly'

    SET @SERVER          = ISNULL([dbo].[TMT_INTEGRATION_INTVALUE]( @INTEGRATIONID,
                                                                    'C',
                                                                    'TMT',
                                                                    'SERVER NAME' ),'')
    SET @DATABASE        = ISNULL([dbo].[TMT_INTEGRATION_INTVALUE]( @INTEGRATIONID,
                                                                    'C',
                                                                    'TMT',
                                                                    'DATABASE NAME' ),'')
    SET @SSTRING         = [dbo].[TMT_CREATE_SSTRING] (@SERVER ,@DATABASE) -- GET SERVER STRING                                                                              ),'')
  END


  INSERT INTO @XT_PRTIMESHEET ([INTEGRATION_STAGINGID],
                               [PAYROLLTIMEID],
                               [PAYPERIOD],
                               [GPEMPLOYEEID],
                               [DIRECT_MINUTES],
                               [INDIRECT_MINUTES],
                               [SOURCEEMPLOYEEID],
                               [CREATEDDATE],
                               [USERID])
    SELECT SO.[INTEGRATION_STAGINGID],
           P.[PAYROLLTIMEID],
           [dbo].[TMT_DATE_REMOVE_TIME](P.[WEEKENDING]),
           E.[SSN],
           P.[DIRECTHOURS],
           P.[INDIRECTHOURS],
           P.[EMPDRVID],
           SO.[CREATEDDATE],
           SO.USERSID
    FROM PAYROLLTIME P
    INNER JOIN INTEGRATION_STAGING_OUT SO ON
      SO.TABLENAMEID = P.PAYROLLTIMEID AND
      SO.TABLENAME = 'PAYROLLTIME' AND
      SO.PROCESSED = 0
    LEFT OUTER JOIN EMPLOYEE E ON
      E.EMPDRVID = P.EMPDRVID


  SELECT @MIN_PAYROLL_CHANGESID = ISNULL(MIN([PAYROLL_CHANGESID]),1) 
  FROM @XT_PRTIMESHEET
  SELECT @MAX_PAYROLL_CHANGESID = [dbo].[TMT_INCREMENT](ISNULL(MAX([PAYROLL_CHANGESID]),1))
  FROM @XT_PRTIMESHEET      


  WHILE  @MIN_PAYROLL_CHANGESID < @MAX_PAYROLL_CHANGESID
  BEGIN
    SELECT @INTEGRATION_STAGINGID = [INTEGRATION_STAGINGID],
           @PAYROLLTIMEID         = [PAYROLLTIMEID],
           @PAYPERIOD             = [PAYPERIOD],   
           @PAYROLL_CHANGESID     = [PAYROLL_CHANGESID],   
           @GPEMPLOYEEID          = ISNULL([GPEMPLOYEEID],''),
           @DIRECT_MINUTES        = ISNULL([DIRECT_MINUTES],0),
           @INDIRECT_MINUTES      = ISNULL([INDIRECT_MINUTES],0),
           @SOURCEEMPLOYEEID      = ISNULL([SOURCEEMPLOYEEID],''),
           @CREATEDDATE           = [CREATEDDATE],
           @USERID                = ISNULL([USERID],-1)
    FROM @XT_PRTIMESHEET
    WHERE [PAYROLL_CHANGESID] = @MIN_PAYROLL_CHANGESID

    SET @INSIDE_LOOP_COUNT = 1

    WHILE @INSIDE_LOOP_COUNT <= 2 
    BEGIN
      -- Log to Audit table
      SET @MESSAGE = '<TMTOUTMESSAGE>'+
                          [dbo].[TMT_XML_ELEMENT_CREATE]('MESSAGETYPE','GETPAYROLLTIMECHANGES')+
                          [dbo].[TMT_XML_ELEMENT_CREATE]('SOURCEEMPLOYEEID',@SOURCEEMPLOYEEID)+
                          [dbo].[TMT_XML_ELEMENT_CREATE]('GPEMPLOYEEID',@GPEMPLOYEEID)+
                          [dbo].[TMT_XML_ELEMENT_CREATE]('DIRECT_MINUTES',@DIRECT_MINUTES)+
                          [dbo].[TMT_XML_ELEMENT_CREATE]('INDIRECT_MINUTES',@INDIRECT_MINUTES)+
                     '</TMTOUTMESSAGE>'

      SET @MESSAGE = ISNULL(@MESSAGE,'ERROR')
      EXEC [USP_INTEGRATION_AUDIT_CREATE] @INTERADTID OUTPUT , 
                                          @USERID, 
                                          @STATUS, 
                                          @MESSAGE, 
                                          @INTEGRATIONID

      IF @TYPE = 'Y'
      BEGIN
        IF @INSIDE_LOOP_COUNT = 1
        BEGIN
          SET @PAYCODE = 'DR'
          SET @QTY     =  @DIRECT_MINUTES / 60
        END

        ELSE
        BEGIN
          SET @PAYCODE = 'IR'
          SET @QTY     =  @INDIRECT_MINUTES / 60
        END 

        SET @SQL = 'INSERT INTO '+RTRIM(@SSTRING)+'[XT_PRTimeSheet]( [SOURCESYS], '+
                                                                    '[DATEIN], '+
                                                                    '[TIMEIN], '+
                                                                    '[USERIN], '+
                                                                    '[GPSTATUS], '+ 
                                                                    '[PAYPERIOD], '+
                                                                    '[GPEMPLOYEEID], '+
                                                                    '[EMPLOYEECLASS], '+
                                                                    '[DEPARTMENT], '+
                                                                    '[PAYCODE], '+
                                                                    '[QTY], '+
                                                                    '[UNITAMT], '+
                                                                    '[SOURCEEMPLOYEEID] )'+
                   'VALUES(''' + [dbo].[TMT_TRIM](ISNULL(@SourceSys,''))                       +''','+
                           ''''+ [dbo].[TMT_TRIM](ISNULL(CAST(@DATEIN AS VARCHAR(20)),''))     +''','+
                           ''''+ [dbo].[TMT_TRIM](ISNULL(CAST(@TIMEIN AS VARCHAR(20)),''))     +''','+
                           ''''+ [dbo].[TMT_TRIM](ISNULL(CAST(@USERIN AS VARCHAR(15)),''))     +''','+
                           ''''+ [dbo].[TMT_TRIM](ISNULL(@GPSTATUS,''))                        +''','+
                           ''''+ [dbo].[TMT_TRIM](ISNULL(CAST(@PAYPERIOD AS VARCHAR(20)),''))  +''','+
                           ''''+ [dbo].[TMT_TRIM](ISNULL(@GPEMPLOYEEID,''))                    +''','+
                           ''''+ [dbo].[TMT_TRIM](ISNULL(@EMPLOYEECLASS,''))                   +''','+
                           ''''+ [dbo].[TMT_TRIM](ISNULL(@DEPARTMENT,''))                      +''','+
                           ''''+ [dbo].[TMT_TRIM](ISNULL(@PAYCODE,''))                         +''','+ 
                               + [dbo].[TMT_TRIM](ISNULL(@QTY,0))                              +','+  
                               + [dbo].[TMT_TRIM](ISNULL(@UNITAMT,0))                          +','+  
                           ''''+ [dbo].[TMT_TRIM](ISNULL(CAST(@SOURCEEMPLOYEEID AS VARCHAR(15)),'')) +''')'

        PRINT @SQL
        EXEC sp_executesql @SQL  
      END
      
      SET @INSIDE_LOOP_COUNT = [dbo].[TMT_INCREMENT](@INSIDE_LOOP_COUNT) 
    END
   
    IF (CONVERT(DATETIME,@CREATEDDATE, 101) < CONVERT(DATETIME, (@NOW - 14), 101))
      BEGIN
        EXEC [dbo].[USP_INTEGRATION_STAGING_OUT_DEL] @INTEGRATION_STAGINGID
  
        DELETE FROM [dbo].[INTEGRATION_AUDIT] 
        WHERE [CREATED] < CONVERT(DATETIME, (@NOW - 14), 101) AND 
                [INTEGRATIONID] = @INTEGRATIONID                                              
      END
    ELSE
      BEGIN
        EXEC  [dbo].[USP_INTEGRATION_STAGING_OUT_UPD] @INTEGRATION_STAGINGID,1
      END    

    UPDATE [dbo].[PAYROLLTIME]
    SET [PROCESSED] = 1
    WHERE [PAYROLLTIMEID] = @PAYROLLTIMEID

  
    SET @MIN_PAYROLL_CHANGESID = [dbo].[TMT_INCREMENT](@MIN_PAYROLL_CHANGESID)

  END

END
GO
