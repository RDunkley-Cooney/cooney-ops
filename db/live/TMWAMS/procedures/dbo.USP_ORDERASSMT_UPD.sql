----------------------------------
---  TMT AMS from TMWSYSTEMS
---   CHANGED 05/17/2015 RA PTS 90582 - Set Status to CLOSED if closing a section.
---   CHANGED 02/05/2009 NP/MB
---   CHANGED 12/30/2008 NP/MB
---   CHANGED 09/09/2007 MB
---   CHANGED 05/21/2003 MB
----------------------------------
CREATE  PROCEDURE [dbo].[USP_ORDERASSMT_UPD]
    (
      @ASSIGNID [INTEGER] ,
      @ORDERID [INTEGER] ,
      @SECTION [INTEGER] ,
      @EMPID [VARCHAR](12) ,
      @JOBCODEID [INTEGER] ,
      @JOBSFLTID [INTEGER] ,
      @ESTTIME [NUMERIC](15, 6) ,
      @USERDEFTIME [CHAR](1) ,
      @STATUS [VARCHAR](12) ,
      @OLD_MODIFIED [SMALLDATETIME] = NULL ,
      @FIXEDPRICE [CHAR](1) = 'N' ,
      @FIXEDPRICEAMOUNT [NUMERIC](15, 6) = NULL ,
      @JOBCODEALLOC [SMALLINT] = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS
    BEGIN
        SET NOCOUNT ON;
        DECLARE @MODIFIED [SMALLDATETIME];
        SET @MODIFIED = CAST(GETDATE() AS [SMALLDATETIME]);
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER);
        SET @ESTTIME = ISNULL(@ESTTIME, 0);
        SET @USERDEFTIME = ISNULL(@USERDEFTIME, 'N');
        SET @FIXEDPRICE = ISNULL(@FIXEDPRICE, 'N');
        SET @JOBCODEALLOC = ISNULL(@JOBCODEALLOC, 100);
        SET NOCOUNT OFF;

        IF ( ISNULL(@OLD_MODIFIED, '') <> '' )
            BEGIN
                UPDATE  [dbo].[ORDERASSMT]
                SET     [ASSIGNID] = @ASSIGNID ,
                        [ORDERID] = @ORDERID ,
                        [SECTION] = @SECTION ,
                        [EMPID] = @EMPID ,
                        [JOBCODEID] = @JOBCODEID ,
                        [JOBSFLTID] = @JOBSFLTID ,
                        [ESTTIME] = @ESTTIME ,
                        [USERDEFTIME] = @USERDEFTIME ,
                        [STATUS] = @STATUS ,
                        [FIXEDPRICE] = @FIXEDPRICE ,
                        [FIXEDPRICEAMOUNT] = @FIXEDPRICEAMOUNT ,
                        [JOBCODEALLOC] = @JOBCODEALLOC ,
                        [MODIFIED] = @MODIFIED ,
                        [MODIFIEDBY] = @MODIFIEDBY
                WHERE   [ASSIGNID] = @ASSIGNID
                        AND [MODIFIED] = @OLD_MODIFIED;
            END;
        ELSE
            BEGIN
                UPDATE  [dbo].[ORDERASSMT]
                SET     [ASSIGNID] = @ASSIGNID ,
                        [ORDERID] = @ORDERID ,
                        [SECTION] = @SECTION ,
                        [EMPID] = @EMPID ,
                        [JOBCODEID] = @JOBCODEID ,
                        [JOBSFLTID] = @JOBSFLTID ,
                        [ESTTIME] = @ESTTIME ,
                        [USERDEFTIME] = @USERDEFTIME ,
                        [STATUS] = @STATUS ,
                        [FIXEDPRICE] = @FIXEDPRICE ,
                        [FIXEDPRICEAMOUNT] = @FIXEDPRICEAMOUNT ,
                        [JOBCODEALLOC] = @JOBCODEALLOC ,
                        [MODIFIED] = @MODIFIED ,
                        [MODIFIEDBY] = @MODIFIEDBY
                WHERE   [ASSIGNID] = @ASSIGNID;

            END;
            
        IF ( SELECT COUNT(1)
             FROM   ORDERASSMT
             WHERE  ORDERID = @ORDERID
                    AND SECTION = @SECTION
                    AND STATUS = 'OPEN'
           ) > 0
            AND @STATUS = 'CLOSED'
            BEGIN
                UPDATE  ORDERASSMT
                SET     STATUS = 'CLOSED' ,
                        MODIFIEDBY = 'USP_ORDERASSMT_UPD'
                WHERE   ORDERID = @ORDERID
                        AND SECTION = @SECTION
                        AND STATUS = 'OPEN';
	
            END;          
    END;
GO
