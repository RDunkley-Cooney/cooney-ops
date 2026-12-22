----------------------------------
-- PROVIDES USP_INTEGRATION_ORDERLN_DEALER_TRACKING_SYNC
-- REQUIRES none
-- MINVERSION 18.2


---  TMT AMS from TMWSYSTEMS
---  CHANGED 06/08/2018 SK WE-216753 Removed code for ORDERLN_DEALER_TRACKING , not used anymore
---  CHANGED 03/24/2016 SKK C988057 Added SET NOCOUNT ON as it was breaking the Delphi App
---	 MODIFIED 1/27/2016	 NPZ PTS:98518 fix validation that inserts only values that don't already exist in the table
---	 MODIFIED 1/25/2016	 NPZ PTS:98518	filter out lines that not realted to MaddenCo external dealer (=Adam) ,
---	                                    filter out non-closed lines that are not 'PART' lines
---                                     in case of Delete, we should look at the original line type and only send PART lines
---										insert lines for 'U' of closed comment, not only 'U' of closed labor
---										add transaction wrap for inserting into table
---										insert only values that do not already exist in the table
---  CREATED 11/18/2015  NPZ PTS:96246 new SP to support dealer tracking of order lines,
---  every line (except ones filtered out) that was added\updated or deleted should
---  have 17 matching lines in the INTEGRATION_ORDERLN_DEALER_TRACKING table (one pre relevant column)
---  in case of a new line - the original value will be null
---  in case of an updated line - the row will contain both original and new values
---  in case of a deleted line - the new values will be 'DELETED'
-------------------------------

CREATE PROCEDURE [dbo].[USP_INTEGRATION_ORDERLN_DEALER_TRACKING_SYNC]
(
@ORDERID          INT
, @SECTION          INT
, @LINEID           INT
, @CONDITION        NCHAR(24)   --U\A\D(Update\Add\Delete)
, @SHOPID           VARCHAR(12) -- not sent over, just used to filter out lines that are not related to an external dealer
, @LINESTATUS       VARCHAR(12) -- not sent over, just used to filter some lines. should have the most updated line status
--new\updated values
, @ADDITTYPE        CHAR(12) = NULL
, @CHGAMT           NUMERIC(15, 6) = NULL
, @CHGCATEG         CHAR(12) = NULL
, @CHGUOM           CHAR(12) = NULL
, @COMPCODE         CHAR(12) = NULL
, @DESCRIP          VARCHAR(120) = NULL
, @HOURS            NUMERIC(15, 6) = NULL
, @ITEMID           INT = NULL
, @LINETYPE         VARCHAR(12) = NULL
, @MECHANIC         CHAR(12) = NULL
, @MFGCODE          CHAR(12) = NULL
, @PARTNUMBER       VARCHAR(24) = NULL
, @QTYRCVD          NUMERIC(15, 6) = NULL
, @QTYREQD          NUMERIC(15, 6) = NULL
, @QTYUOM           CHAR(12) = NULL
, @VENDORITEMID     INT = NULL
, @VENDORLINE       CHAR(1) = NULL

--old values
, @ADDITTYPE_OLD    CHAR(12) = NULL
, @CHGAMT_OLD       NUMERIC(15, 6) = NULL
, @CHGCATEG_OLD     CHAR(12) = NULL
, @CHGUOM_OLD       CHAR(12) = NULL
, @COMPCODE_OLD     CHAR(12) = NULL
, @DESCRIP_OLD      VARCHAR(120) = NULL
, @HOURS_OLD        NUMERIC(15, 6) = NULL
, @ITEMID_OLD       INT = NULL
, @LINETYPE_OLD     VARCHAR(12) = NULL
, @MECHANIC_OLD     CHAR(12) = NULL
, @MFGCODE_OLD      CHAR(12) = NULL
, @PARTNUMBER_OLD   VARCHAR(24) = NULL
, @QTYRCVD_OLD      NUMERIC(15, 6) = NULL
, @QTYREQD_OLD      NUMERIC(15, 6) = NULL
, @QTYUOM_OLD       CHAR(12) = NULL
, @VENDORITEMID_OLD INT = NULL
, @VENDORLINE_OLD   CHAR(1) = NULL
)
AS
BEGIN
SET NOCOUNT ON

RETURN

----do not process lines that are not related to an external dealer that is MaddenCo
--DECLARE @EXTPOSNAME VARCHAR(24)

--SET @EXTPOSNAME =
--  (
--    SELECT     EXTPOSNAME
--    FROM       dbo.SHOP           S ( NOLOCK )
--    INNER JOIN dbo.DEALERSHOP     DS ( NOLOCK )
--      ON DS.SHOP_ID  = S.SHOP_ID
--    INNER JOIN dbo.DEALER         D ( NOLOCK )
--      ON D.DEALERID  = DS.DEALERID
--    INNER JOIN dbo.DEALERPOS_XREF DX ( NOLOCK )
--      ON DX.DEALERID = D.DEALERID
--    WHERE      DS.[CURRENT] = 1
--               AND S.SHOPID = @SHOPID
--  )
--SET @EXTPOSNAME = LTRIM( RTRIM( UPPER( @EXTPOSNAME )))

--IF ( @EXTPOSNAME ) <> 'MADDENCO'
--  BEGIN
--    GOTO THEEXIT
--  END

----do not process lines that are not part of a REPAIR order
--IF ( SELECT ORDERTYPE FROM dbo.ORDERS ( NOLOCK ) WHERE ORDERID = @ORDERID ) NOT IN ( 'REPAIR' )
--  BEGIN
--    GOTO THEEXIT
--  END

----do not process lines that are not closed, unless they are part lines
--IF @CONDITION = 'U'
--   OR @CONDITION = 'A'
--  BEGIN
--    IF NOT ( @LINETYPE = 'PART' OR @LINESTATUS = 'CLOSED' )
--      GOTO THEEXIT
--  END
--ELSE IF @CONDITION = 'D' -- in case of Delete, we should look at the original line type and only send PART lines
--       BEGIN
--         IF NOT ( @LINETYPE_OLD = 'PART' )
--           GOTO THEEXIT
--       END

----begin processing
--DECLARE @TEMP_TRACK TABLE
--  (
--    ORDERID       BIGINT
--  , SECTION       INT
--  , LINEID        INT
--  , CONDITION     NCHAR(24)
--  , CHANGEFIELD   NCHAR(24)
--  , ORIGINALVALUE VARCHAR(MAX)
--  , CHANGEVALUE   VARCHAR(MAX)
--  , CHANGEDATE    SMALLDATETIME
--  );

--INSERT INTO @TEMP_TRACK ( CHANGEFIELD, CHANGEVALUE, ORIGINALVALUE )
--VALUES ( 'ADDITTYPE', @ADDITTYPE, @ADDITTYPE_OLD )
--     , ( 'CHGAMT', CAST(@CHGAMT AS VARCHAR(MAX)), CAST(@CHGAMT_OLD AS VARCHAR(MAX)))
--     , ( 'CHGCATEG', @CHGCATEG, @CHGCATEG_OLD )
--     , ( 'CHGUOM', @CHGUOM, @CHGUOM_OLD )
--     , ( 'COMPCODE', @COMPCODE, @COMPCODE_OLD )
--     , ( 'DESCRIP', @DESCRIP, @DESCRIP_OLD )
--     , ( 'HOURS', CAST(@HOURS AS VARCHAR(MAX)), CAST(@HOURS_OLD AS VARCHAR(MAX)))
--     , ( 'ITEMID', CAST(@ITEMID AS VARCHAR(MAX)), CAST(@ITEMID_OLD AS VARCHAR(MAX)))
--     , ( 'LINETYPE', @LINETYPE, @LINETYPE_OLD )
--     , ( 'MECHANIC', @MECHANIC, @MECHANIC_OLD )
--     , ( 'MFGCODE', @MFGCODE, @MFGCODE_OLD )
--     , ( 'PARTNUMBER', @PARTNUMBER, @PARTNUMBER_OLD )
--     , ( 'QTYRCVD', CAST(@QTYRCVD AS VARCHAR(MAX)), CAST(@QTYRCVD_OLD AS VARCHAR(MAX)))
--     , ( 'QTYREQD', CAST(@QTYREQD AS VARCHAR(MAX)), CAST(@QTYREQD_OLD AS VARCHAR(MAX)))
--     , ( 'QTYUOM', @QTYUOM, @QTYUOM_OLD )
--     , ( 'VENDORITEMID', CAST(@VENDORITEMID AS VARCHAR(MAX)), CAST(@VENDORITEMID_OLD AS VARCHAR(MAX)))
--     , ( 'VENDORLINE', @VENDORLINE, @VENDORLINE_OLD )

--UPDATE @TEMP_TRACK
--SET    ORDERID = @ORDERID
--     , SECTION = @SECTION
--     , LINEID = @LINEID
--     , CONDITION = @CONDITION
--     , CHANGEDATE = GETDATE()

--DECLARE @HASCHANGES INT = 1

--IF @CONDITION = 'U'
--  BEGIN

--    --DO NOT UPDATE WHEN ALL TRACKED FIELDS TOGETHER HAVE NO NET CHANGES, unless it is a closed labor\comment line
--    SET @HASCHANGES = 0

--    IF EXISTS
--      (
--        SELECT *
--        FROM   @TEMP_TRACK
--        WHERE  (( ORIGINALVALUE <> CHANGEVALUE )
--                OR ( ORIGINALVALUE IS NULL AND CHANGEVALUE IS NOT NULL )
--                OR ( ORIGINALVALUE IS NOT NULL AND CHANGEVALUE IS NULL )
--               )
--      )
--       OR ( @LINETYPE = 'LABOR' AND @LINESTATUS = 'CLOSED' )
--       OR ( @LINETYPE = 'COMMENT' AND @LINESTATUS = 'CLOSED' )
--      SET @HASCHANGES = 1
--  END
--ELSE IF @CONDITION = 'D'
--       BEGIN
--         UPDATE @TEMP_TRACK
--         SET    CHANGEVALUE = 'DELETED'
--       END
--ELSE IF @CONDITION = 'A'
--       BEGIN
--         UPDATE @TEMP_TRACK
--         SET    ORIGINALVALUE = NULL
--       END

--IF @HASCHANGES = 1
--  BEGIN
--    IF EXISTS -- values that do not already exist in the table
--      (
--        SELECT    T.ORDERID
--                , T.[SECTION]
--                , T.LINEID
--                , T.CONDITION
--                , T.CHANGEFIELD
--                , T.ORIGINALVALUE
--                , T.CHANGEVALUE
--                , T.CHANGEDATE
--        FROM      @TEMP_TRACK                         T
--        LEFT JOIN INTEGRATION_ORDERLN_DEALER_TRACKING I
--          ON T.ORDERID           = I.ORDERID
--             AND T.[SECTION]     = I.[SECTION]
--             AND T.LINEID        = I.LINEID
--             AND T.CONDITION     = I.CONDITION
--             AND T.CHANGEFIELD   = I.CHANGEFIELD
--             AND ( T.CHANGEVALUE = I.CHANGEVALUE OR ( T.CHANGEVALUE IS NULL AND I.CHANGEVALUE IS NULL ))
--        WHERE     I.ORDERID IS NULL
--      )
--      BEGIN
--        BEGIN TRANSACTION

--        INSERT INTO INTEGRATION_ORDERLN_DEALER_TRACKING
--        SELECT T.ORDERID
--             , T.[SECTION]
--             , T.LINEID
--             , T.CONDITION
--             , T.CHANGEFIELD
--             , T.ORIGINALVALUE
--             , T.CHANGEVALUE
--             , T.CHANGEDATE
--        FROM   @TEMP_TRACK T

--        IF @@ERROR = 0
--          COMMIT TRANSACTION
--        ELSE
--          ROLLBACK TRANSACTION
--      END
--  END

--THEEXIT:
END
GO
