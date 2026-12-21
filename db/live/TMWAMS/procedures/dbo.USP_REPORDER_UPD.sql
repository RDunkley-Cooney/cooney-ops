----------------------------------
--- TMT AMS from TMWSYSTEMS
---  CHANGED 04/02/2015 NNP PTS 88260 Was Setting PRICETBLID to zero
---  CHANGED 03/26/2015  NNP PTS 88260 Added column PRICETBLID
---  CHANGED 12/16/2010  MB
---  CHANGED 07/20/2010  MB
---  CHANGED 08/15/2006  MB
---  CHANGED 05/21/2003  MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_REPORDER_UPD]
    (
      @ERRORID [INTEGER] OUTPUT,
      @ORDERID [INTEGER],
      @ORDERNUM [CHAR](12),
      @ROTYPE [CHAR](12),
      @REPCLASS [CHAR](12),
      @REPSITE [CHAR](12),
      @ESTIMATE [NUMERIC](15, 6) = NULL,
      @ACTUAL [NUMERIC](15, 6) = NULL,
      @ESTCOST [NUMERIC](15, 6) = NULL,
      @COSTUOM [CHAR](12),
      @PROMISED [DATETIME],
      @OBJTYPE [SMALLINT] = NULL,
      @OBJID [INTEGER] = NULL,
      @PONUMBER [CHAR](12),
      @CUSTID [INTEGER] = NULL,
      @COSTCTCODE [CHAR](12) = NULL,
      @MODIFIEDBY [VARCHAR](40) = NULL,
      @OLD_MODIFIED [SMALLDATETIME] = NULL,
      @PRICETBLID [INTEGER] = NULL
    )
AS 
    BEGIN

        SET NOCOUNT ON
        DECLARE @MODIFIED [SMALLDATETIME]
        DECLARE @NO [CHAR](1)
        SET @NO = CHAR(78)
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
        SET @MODIFIED = GETDATE()
--SET @COMMODITIES       = ISNULL(@COMMODITIES,@NO)
        SET @ESTIMATE = ISNULL(@ESTIMATE, 0.00)
        SET @ACTUAL = ISNULL(@ACTUAL, 0.00)
        SET @ESTCOST = ISNULL(@ESTCOST, 0.00)
        SET @OBJID = ISNULL(@OBJID, 0)
        SET @OBJTYPE = ISNULL(@OBJTYPE, 1200)
        IF @OBJID = 0 
            BEGIN
                SELECT  @OBJID = [OBJID]
                FROM    [dbo].[REPORDER]
                WHERE   [ORDERID] = @ORDERID
            END


        SET NOCOUNT OFF

        IF ( ISNULL(@OLD_MODIFIED, '') = '' ) 
            BEGIN


                IF ( ISNULL(@REPSITE, '') <> '' ) 
                    UPDATE  [dbo].[REPORDER]
                    SET     REPSITE = @REPSITE
                    WHERE   REPORDER.ORDERID = @ORDERID


                IF ( ISNULL(@REPSITE, '') <> '' ) 
                    UPDATE  [dbo].[REPORDER]
                    SET     ACTUAL = @ACTUAL
                    WHERE   REPORDER.ORDERID = @ORDERID



                UPDATE  [dbo].[REPORDER]
                SET     ORDERNUM = @ORDERNUM,
                        ROTYPE = NULLIF(@ROTYPE, ''),
                        REPCLASS = NULLIF(@REPCLASS, ''),
                        ESTIMATE = @ESTIMATE,
                        OBJTYPE = @OBJTYPE,
                        OBJID = @OBJID,
                        CUSTID = @CUSTID,
                        PONUMBER = @PONUMBER,
                        PROMISED = @PROMISED,
                        COSTUOM = @COSTUOM,
                        ESTCOST = @ESTCOST,
                        MODIFIED = @MODIFIED,
                        MODIFIEDBY = @MODIFIEDBY,
                        PRICETBLID = @PRICETBLID
                WHERE   REPORDER.ORDERID = @ORDERID





                IF ( ISNULL(@COSTCTCODE, '') <> '' ) 
                    UPDATE  [dbo].[REPORDER]
                    SET     COSTCTCODE = @COSTCTCODE,
                            MODIFIED = @MODIFIED,
                            MODIFIEDBY = @MODIFIEDBY
                    WHERE   REPORDER.ORDERID = @ORDERID
                ELSE 
                    BEGIN
                        SELECT  @COSTCTCODE = [COSTCTCODE]
                        FROM    [dbo].[UNITS] WITH ( NOLOCK )
                        WHERE   [UNITID] IN (
                                SELECT  [UNITID]
                                FROM    [dbo].[ORDERS] WITH ( NOLOCK )
                                WHERE   [ORDERID] = @ORDERID )


                        IF ( ISNULL(@COSTCTCODE, '') <> '' ) 
                            UPDATE  [dbo].[REPORDER]
                            SET     COSTCTCODE = @COSTCTCODE,
                                    MODIFIED = @MODIFIED,
                                    MODIFIEDBY = @MODIFIEDBY
                            WHERE   REPORDER.ORDERID = @ORDERID
                        ELSE 
                            UPDATE  [dbo].[REPORDER]
                            SET     COSTCTCODE = NULL,
                                    MODIFIED = @MODIFIED,
                                    MODIFIEDBY = @MODIFIEDBY
                            WHERE   REPORDER.ORDERID = @ORDERID

                    END


            END
        ELSE 
            BEGIN
                UPDATE  [dbo].[REPORDER] WITH ( ROWLOCK )
                SET     ORDERID = @ORDERID,
                        ORDERNUM = @ORDERNUM,
                        ROTYPE = @ROTYPE,
                        REPCLASS = @REPCLASS,
                        REPSITE = @REPSITE,
                        ESTIMATE = @ESTIMATE,
                        ACTUAL = @ACTUAL,
                        ESTCOST = @ESTCOST,
                        COSTUOM = @COSTUOM,
                        PROMISED = @PROMISED,
                        OBJTYPE = @OBJTYPE,
                        OBJID = @OBJID,
                        PONUMBER = @PONUMBER,
                        CUSTID = @CUSTID,
                        COSTCTCODE = @COSTCTCODE,
                        PRICETBLID = @PRICETBLID
                WHERE   REPORDER.ORDERID = @ORDERID
                        AND REPORDER.MODIFIED = @OLD_MODIFIED
            END
    END
GO
