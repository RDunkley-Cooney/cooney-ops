----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 04/21/2014  MB PCR:9247 - When the user tries to charge out a part (accessory), 
--                                   the IN-SERVICE DATE on the ACCESSORIES tab is always the current date
--- CHANGED 11/1/2013  MB PCR:9247 - When the user tries to charge out a part (accessory), 
--                                   the IN-SERVICE DATE on the ACCESSORIES tab is always the current date
--- CHANGED 5/9/2013  MB PCR:8717
--- CHANGED 2/14/2013  MB PCR:8084
--- CHANGED 9/27/2012  MB PCR:8235
--- CHANGED 8/13/2012  MB PCR:8235
--- CHANGED 9/27/2011  MB PCR:7473
---  CHANGED 11/15/2010  MB
---  CHANGED 08/24/2010  MB (PCR: 6999)
---  CHANGED 09/25/2008  MB
---  CHANGED 08/18/2003  MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_ORDERLNSRL_UPD]
      (
       @OLDITEMSERIALID [INTEGER] OUTPUT
      ,@NEWITEMSERIALID [INTEGER] OUTPUT
      ,@ORDERLNSRLID [INTEGER]
      ,@ORDERID [INTEGER]
      ,@SECTION [INTEGER]
      ,@LINEID [INTEGER]
      ,@OLDSERIALNO [VARCHAR](40) = NULL
      ,@NEWSERIALNO [VARCHAR](40)
      ,@ITEMID [INTEGER] = NULL
      ,@POSITIONID [VARCHAR](12) = NULL
      ,@SERIALTYPE [VARCHAR](12) = NULL
      ,@OLDSERIALSTATUS [VARCHAR](12) = NULL
      ,@SERIALSTATUS [VARCHAR](12) = NULL
      ,@MODIFIEDBY [VARCHAR](40) = NULL
      ,@TRACKSERIAL [CHAR](1) = NULL
      ,@UNITID [INTEGER] = NULL
      ,@VENDORITEMID [INTEGER] = NULL
       
      )
AS 
      BEGIN
            PRINT 'USP_ORDERLNSRL_UPD'
            DECLARE @QUANTITY [NUMERIC](15, 6)
            DECLARE @UNITACCESSORIESID [INTEGER]
            DECLARE @MODIFIED [SMALLDATETIME]
            DECLARE @PARTID [INTEGER]
            DECLARE @DESCRIP [VARCHAR](120)
            DECLARE @TYPE [VARCHAR](12)
            DECLARE @ORDERTYPE [VARCHAR](12)
            DECLARE @ERRORID [INTEGER]
            DECLARE @CHGDATE [DATETIME]

            SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
            SET @MODIFIED = GETDATE()
            SET @SERIALTYPE = ISNULL(@SERIALTYPE, 'STANDARD')
            SET @SERIALSTATUS = ISNULL(@SERIALSTATUS, 'INUSE')
            SET @OLDSERIALSTATUS = ISNULL(@OLDSERIALSTATUS, 'REMOVED')
            SET @TRACKSERIAL = ISNULL(@TRACKSERIAL, CHAR(78))
            SET @ERRORID = 0


            IF ISNULL(@ITEMID, -1) = -1 
               BEGIN
                     SELECT @ITEMID = [ITEMID]
                     FROM   [dbo].[ORDERLN] WITH ( NOLOCK )
                     WHERE  [LINEID] = @LINEID
                            AND [SECTION] = @SECTION
                            AND [ORDERID] = @ORDERID
               END


            IF ISNULL(@OLDSERIALNO, '') <> '' 
               BEGIN

                     EXECUTE [dbo].[USP_ITEMSERIAL_CREATE] @ERRORID OUTPUT, @OLDITEMSERIALID OUTPUT, @ITEMID, @OLDSERIALNO, @SERIALTYPE, @OLDSERIALSTATUS,
                      @MODIFIEDBY, @VENDORITEMID
               END


            IF ISNULL(@NEWSERIALNO, '') <> '' 
               BEGIN
                     EXECUTE [dbo].[USP_ITEMSERIAL_CREATE] @ERRORID OUTPUT, @NEWITEMSERIALID OUTPUT, @ITEMID, @NEWSERIALNO, @SERIALTYPE, @SERIALSTATUS,
                      @MODIFIEDBY, @VENDORITEMID
               END


            SET NOCOUNT OFF
            IF ISNULL(@UNITID, -1) <> -1
               OR ISNULL(@UNITID, -1) <> 0 
               BEGIN
                     SELECT @UNITID = [UNITID]
                           ,@ORDERTYPE = [ORDERTYPE]
                     FROM   [dbo].[ORDERS] (NOLOCK)
                     WHERE  [ORDERID] = @ORDERID
               END
            ELSE 
               BEGIN
                     SET @ORDERTYPE = 'INDIRECT'
               END


            SELECT  @PARTID = [PARTID]
            FROM    [dbo].[ITEM] (NOLOCK)
            WHERE   ITEMID = @ITEMID

            SELECT  @TYPE = [PARTTYPE]
            FROM    [dbo].[PARTS]
            WHERE   [PARTID] = @PARTID

            SELECT  @UNITACCESSORIESID = ISNULL([UNITACCESSORIESID], -1)
            FROM    [dbo].[UNITACCESSORIES] WITH ( NOLOCK )
            WHERE   [UNITID] = @UNITID
                    AND [LINEID] = @LINEID
                    AND [SECTION] = @SECTION
                    AND [ORDERID] = @ORDERID
                    AND [PARTID] = @PARTID
                    AND ISNULL(ITEMSERIALID, -1) = ISNULL(@NEWITEMSERIALID, -1)


            SELECT  @UNITACCESSORIESID = ISNULL([UNITACCESSORIESID], -1)
            FROM    [dbo].[UNITACCESSORIES] WITH ( NOLOCK )
            WHERE   [UNITID] = @UNITID
                    AND [PARTID] = @PARTID
                    AND ISNULL(ITEMSERIALID, -1) = ISNULL(@NEWITEMSERIALID, -1)
                    AND POSITIONID = @POSITIONID


            IF ISNULL(@UNITACCESSORIESID, -1) = -1
               AND ISNULL(@NEWITEMSERIALID, -1) = -1 
               SELECT @UNITACCESSORIESID = ISNULL([UNITACCESSORIESID], -1)
               FROM   [dbo].[UNITACCESSORIES] WITH ( NOLOCK )
               WHERE  [UNITID] = @UNITID
                      AND [LINEID] = @LINEID
                      AND [SECTION] = @SECTION
                      AND [ORDERID] = @ORDERID
                      AND [PARTID] = @PARTID

            IF ISNULL(@UNITACCESSORIESID, -1) = -1
               AND ISNULL(@NEWITEMSERIALID, -1) = -1 
               SELECT @UNITACCESSORIESID = ISNULL([UNITACCESSORIESID], -1)
               FROM   [dbo].[UNITACCESSORIES] WITH ( NOLOCK )
               WHERE  [UNITID] = @UNITID
                      AND [LINEID] = @LINEID
                      AND [ORDERID] = @ORDERID
                      AND [PARTID] = @PARTID


            IF ISNULL(@UNITACCESSORIESID, -1) = -1
               AND ISNULL(@NEWITEMSERIALID, -1) <> -1 
               SELECT @UNITACCESSORIESID = ISNULL([UNITACCESSORIESID], -1)
               FROM   [dbo].[UNITACCESSORIES] WITH ( NOLOCK )
               WHERE  [UNITID] = @UNITID
                      AND [PARTID] = @PARTID
                      AND POSITIONID = @POSITIONID


            IF ISNULL(@UNITACCESSORIESID, -1) = -1
               AND ISNULL(@NEWITEMSERIALID, -1) <> -1 
               SELECT @UNITACCESSORIESID = ISNULL([UNITACCESSORIESID], -1)
               FROM   [dbo].[UNITACCESSORIES] WITH ( NOLOCK )
               WHERE  [UNITID] = @UNITID
-- AND [PARTID] = @PARTID
                      AND POSITIONID = @POSITIONID




--IF @UNITACCESSORIESID > 0
            BEGIN
                  SELECT  @QUANTITY = [QTYRCVD]
                         ,@DESCRIP = [DESCRIP]
                  FROM    [dbo].[ORDERLN] WITH ( NOLOCK )
                  WHERE   [LINEID] = @LINEID
                          AND [SECTION] = @SECTION
                          AND [ORDERID] = @ORDERID


                  UPDATE  [dbo].[ORDERLNSRL]
                  SET     [MODIFIED] = @MODIFIED
                         ,[MODIFIEDBY] = @MODIFIEDBY
                         ,[OLDITEMSERIALID] = @OLDITEMSERIALID
                         ,[NEWITEMSERIALID] = @NEWITEMSERIALID
                         ,[POSITIONID] = @POSITIONID
                         ,[SERIALTYPE] = @SERIALTYPE
                  WHERE   [ORDERID] = @ORDERID
                          AND [SECTION] = @SECTION
                          AND [LINEID] = @LINEID
                          AND [ORDERLNSRLid] = @ORDERLNSRLID





                  IF ( ISNULL(@ORDERID, -1) > 0
                       AND ISNULL(@LINEID, -1) > 0
                       AND ISNULL(@SECTION, -1) > 0
                       AND ISNULL(@NEWSERIALNO, '') <> ''
                     )
                     AND UPPER(@ORDERTYPE) IN ( 'REPAIR', 'INDIRECT' )
                     AND @UNITID IS NOT NULL 
                     BEGIN

                           IF @TRACKSERIAL = 'Y' 
                              BEGIN
                                    SET @QUANTITY = 1
                              END


                           IF ( ISNULL(@TYPE, '') <> ''
                                AND ISNULL(@PARTID, -1) > 0
                                AND @TRACKSERIAL = 'Y'
                              )
                              OR ( ISNULL(@TYPE, '') <> ''
                                   AND ISNULL(@PARTID, -1) > 0
                                   AND @TRACKSERIAL = 'N'
                                   AND ( SELECT COUNT(1)
                                         FROM   [dbo].[ITEM] WITH ( NOLOCK )
                                         WHERE  [ITEMID] = @ITEMID
                                                AND [ITEMTYPE] IN ( 'ACCESSORY', 'TIRE' )
                                       ) > 0
                                 ) 
                              BEGIN
                                    SET @QUANTITY = ISNULL(@QUANTITY, 1)
                                    SELECT  @CHGDATE = ISNULL([CHGDATE], GETDATE())
                                    FROM    [dbo].[ORDERLN] AS OL WITH ( NOLOCK )
                                    WHERE   [LINEID] = @LINEID
                                            AND [SECTION] = @SECTION
                                            AND [ORDERID] = @ORDERID                                      
                                    EXEC [dbo].[USP_UNITACCESSORIES_CREATE] @UNITACCESSORIESID OUTPUT, @TYPE, @UNITID, NULL, @ORDERID, @LINEID, @PARTID,
                                      @DESCRIP, @NEWSERIALNO, @CHGDATE, @QUANTITY, NULL, 'Y', @SECTION, @MODIFIEDBY, @POSITIONID, @NEWITEMSERIALID
                              END
                     END


            END

            SET NOCOUNT OFF
      END
GO
