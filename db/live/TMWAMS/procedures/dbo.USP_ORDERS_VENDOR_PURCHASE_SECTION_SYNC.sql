----------------------------------
--- TMT AMS from TMWSYSTEMS
---  CHANGED 04/13/2015 RA/SG - PTS 87945 : Changes for New VRO process for .NET
---  CHANGED 04/03/2015 RA/SG - PTS 87945 : Changes for New VRO process for .NET
---  CHANGED 09/01/2009 MR/MB
---  CHANGED 08/04/2009 MB
---  CHANGED 01/19/2009 MB
---  CHANGED 03/14/2003 JA
---  CHANGED 01/19/2009 JA
----------------------------------
CREATE  PROCEDURE [dbo].[USP_ORDERS_VENDOR_PURCHASE_SECTION_SYNC]
    (
      @RO_ORDERID [INTEGER] ,
      @ORDERSTATUS [VARCHAR](12) ,
      @PO_ORDERID [INTEGER] OUTPUT ,
      @MODIFIED [SMALLDATETIME] = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS 
    BEGIN

        DECLARE @RETURN [INTEGER] ,
            @ERRCODE [INTEGER] ,
            @ERRSTR [VARCHAR](80) ,
            @ERRPARAM [VARCHAR](15)

        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
        SET @MODIFIED = ISNULL(@MODIFIED, CAST(GETDATE() AS [SMALLDATETIME]))

--PRINT '>>SP_ORDERS_VENDOR_PURCHASE_SECTION_SYNC'

        SET @RETURN = 0
        SET @ERRCODE = 0

--VALIDATE PARAMETERS
        IF ( ISNULL(@RO_ORDERID, '') = '' ) 
            BEGIN
                SET @ERRCODE = 56001
                SET @ERRPARAM = 'RO_ORDERID'
                GOTO THEEXIT
            END
--MAKE SURE THE ORDER IS A VENDOR RO

        DECLARE @RO_ORDERSTATUS [VARCHAR](12)
        DECLARE @ROSEC_REFORDERID [INTEGER]
        DECLARE @RO_ORDERCLOSED [DATETIME]
        DECLARE @POSTATUS [VARCHAR](12)
        DECLARE @ROSEC_SECTION [INTEGER]
        DECLARE @ROSEC_REFSECTION [INTEGER]
        DECLARE @ROSEC_SECTIONNUM [INTEGER]
        DECLARE @NEWPOSECTION [INTEGER]
        DECLARE @NEWPOLINEID [INTEGER]
        DECLARE @SECTIONUPDATED [INTEGER]

        DECLARE @MAIN_VENDORID [VARCHAR](12)
        DECLARE @MAINPO_ORDERID [INTEGER]
        DECLARE @NEWPO_ORDERID [INTEGER]
        DECLARE @NEWPO_SECTION [INTEGER]
        DECLARE @ROSEC_VENDORID [VARCHAR](12)
        DECLARE @RO_REFORDERID [INTEGER]
        DECLARE @PO_SECTION [INTEGER]

--SYNC RO SECTIONS TO THE PO

--GET LINKED PO
--DECLARE ORDERCURSOR CURSOR FOR
        SELECT  @RO_ORDERSTATUS = [STATUS] ,
                @MAINPO_ORDERID = [REFORDERID] ,
                @MAIN_VENDORID = [VENDOR] ,
                @RO_ORDERCLOSED = [CLOSED]
        FROM    [dbo].[ORDERS]
        WHERE   [ORDERID] = @RO_ORDERID





        SET @ERRCODE = @@ERROR
        IF @ERRCODE <> 0 
            GOTO THEEXIT
        IF @MAINPO_ORDERID IS NULL 
            BEGIN
                SET @ERRCODE = 56002 --'REFERENCED ORDERID IS BLANK'
                GOTO THEEXIT
            END

--LIST OF SECTIONS  FOR RO
        DECLARE ROSEC_CURSOR CURSOR FAST_FORWARD
        FOR
            SELECT  [VENDORID] ,
                    [SECTION] ,
                    [REFORDERID] ,
                    [REFSECTION] ,
                    [SECTIONNUM]
            FROM    [dbo].[ORDERSEC]
            WHERE   ORDERID = @RO_ORDERID
            ORDER BY SECTIONNUM

        OPEN ROSEC_CURSOR
        FETCH NEXT FROM ROSEC_CURSOR INTO @ROSEC_VENDORID, @ROSEC_SECTION,
            @ROSEC_REFORDERID, @ROSEC_REFSECTION, @ROSEC_SECTIONNUM
        SET @ERRCODE = @@ERROR
        IF @ERRCODE <> 0 
            GOTO THEEXIT

        SET @SECTIONUPDATED = 0
--FOR ALL RO SECTIONS
        WHILE @@FETCH_STATUS = 0 
            BEGIN
                SET @RO_REFORDERID = @MAINPO_ORDERID
                SET @PO_SECTION = NULL
--NEW RO SECTION
--ONLY UPDATE OR CREATE FOR FIRST SECTION, WE ONLY HAVE ONE SECTION FOR EACH PO
                IF ( ISNULL(@ROSEC_REFSECTION, 0) = 0 ) 
                    BEGIN
--PRINT ' SECTION WITHOUT A LINK'
--SET VENDOR ON SECTION IF NULL
                        IF ISNULL(@ROSEC_VENDORID, '') = ''
                            OR ( @ROSEC_VENDORID <> @MAIN_VENDORID ) 
                            BEGIN
                                SET @ROSEC_VENDORID = @MAIN_VENDORID
                                UPDATE  [dbo].[ORDERSEC]
                                SET     [VENDORID] = @MAIN_VENDORID ,
                                        [MODIFIED] = @MODIFIED ,
                                        [MODIFIEDBY] = @MODIFIEDBY
                                WHERE   [ORDERID] = @RO_ORDERID
                                        AND [SECTION] = @ROSEC_SECTION
                            END

--SEE IF VENDOR IS THE SAME AS THE ORDER VENDOR
                        IF @ROSEC_VENDORID = @MAIN_VENDORID 
                            BEGIN
--PRINT ' VENDOR IS SAME AS MAIN VENDOR'
-- SEE IF THERE ALREADY EXISTS ANOTHER SECTION FROM THIS ORDER WITH A DEFINED PO
                                SELECT  @RO_REFORDERID = [REFORDERID] ,
                                        @ROSEC_REFSECTION = [REFSECTION]
                                FROM    [dbo].[ORDERSEC]
                                WHERE   [ORDERID] = @RO_ORDERID
                                        AND [VENDORID] = @ROSEC_VENDORID
                                        AND [SECTIONNUM] IS NOT NULL
                                        AND [REFORDERID] IS NOT NULL
                                        AND [REFSECTION] IS NOT NULL
--IF ONE EXISTS, THEN LINK TO IT'S SECTION
                                IF @@ROWCOUNT > 0 
                                    BEGIN
--PRINT ' FOUND AN EXISTING SECTION WHICH IS LINKED'
                                        SET @PO_SECTION = @ROSEC_REFSECTION
                                    END
--CREATE NEW PO SECTION
                                ELSE 
                                    BEGIN
--PRINT ' CREATING NEW PO SECTION'
--PRINT 'CALL SP_ORDERSEC_COPY CREATE NEW SECTION'
                                        EXEC @RETURN = [dbo].[USP_ORDERSEC_COPY] @RO_ORDERID,
                                            @ROSEC_SECTION, @ORDERSTATUS,
                                            @MAINPO_ORDERID, NULL,
                                            @NEWPO_SECTION OUTPUT,
                                            @ERRSTR OUTPUT, @MODIFIED,
                                            @MODIFIEDBY
                                        SET @ERRCODE = @@ERROR
                                        IF @ERRCODE <> 0 
                                            BEGIN
--PRINT 'ORDERSEC_COPY FAILED'
                                                GOTO THEEXIT
                                            END
                                        IF @RETURN <> 0 
                                            BEGIN
                                                SET @ERRCODE = @RETURN
                                                GOTO THEEXIT
                                            END
                                        SET @PO_SECTION = @NEWPO_SECTION
                                    END --NEW SECTION

--SET RO LINK TO PO SECTION
--PRINT ' UPDATING SECTION LINK'
--PRINT ' LINK:'
--PRINT ' ORDERID ' + CONVERT(VARCHAR(15),@RO_REFORDERID)
--PRINT ' SECTION ' + CONVERT(VARCHAR(15),@PO_SECTION)
                                UPDATE  [dbo].[ORDERSEC]
                                SET     [REFORDERID] = @RO_REFORDERID ,
                                        [REFSECTION] = @PO_SECTION ,
                                        [MODIFIED] = @MODIFIED ,
                                        [MODIFIEDBY] = @MODIFIEDBY
                                WHERE   [ORDERID] = @RO_ORDERID
                                        AND [SECTION] = @ROSEC_SECTION
--SET PO SECTION LINK TO SOURCE SECTION
                                UPDATE  [dbo].[ORDERSEC]
                                SET     [REFORDERID] = @RO_ORDERID ,
                                        [REFSECTION] = @ROSEC_SECTION ,
                                        [MODIFIED] = @MODIFIED ,
                                        [MODIFIEDBY] = @MODIFIEDBY
                                WHERE   [ORDERID] = @RO_REFORDERID
                                        AND [SECTION] = @PO_SECTION
                            END --MAIN VENDOR

--DIFFERENT VENDOR, SO PUT ON DIFFERENT PO
--THIS WORKS BUT THE FEATURE IS NOT SUPPORTED IN THE CLIENT
                        ELSE 
                            BEGIN
--PRINT ' DIFFERENT VENDOR'
-- SEE IF THERE ALREADY EXISTS ANOTHER SECTION FROM THIS ORDER WITH A DEFINED PO
                                SELECT  @RO_REFORDERID = [REFORDERID] ,
                                        @ROSEC_REFSECTION = [REFSECTION]
                                FROM    [dbo].[ORDERSEC]
                                WHERE   [ORDERID] = @RO_ORDERID
                                        AND [VENDORID] = @ROSEC_VENDORID
                                        AND [SECTIONNUM] = 1
                                        AND [REFORDERID] IS NOT NULL





                                IF @@ROWCOUNT > 0 
                                    BEGIN
--IF ONE EXISTS, THEN LINK TO IT
--PRINT ' FOUND AN EXISTING SECTION WHICH IS LINKED'
                                        SET @PO_SECTION = @ROSEC_REFSECTION
                                    END --COPY TO EXISTING
--CREATE NEW PO AND SECTION
                                ELSE 
                                    BEGIN
--PRINT ' CREATE NEW PO AND SECTION '
--PRINT ' NEW VENDOR IS ' + @ROSEC_VENDORID
--CREATE NEW PO AND SECTION FOR THE VENDOR
--THE PO NUMBER CAN BE USER-SPECIFIED AND IS FROM THE SECTION PO_NUMBER
                                        EXEC @RETURN = [dbo].[SP_ORDERS_VENDOR_PURCHASE_ORDERS_CREATE] @RO_ORDERID,
                                            @ROSEC_VENDORID, NULL,
                                            @NEWPO_ORDERID OUTPUT
--CREATE NEW PO SECTION
-- PRINT 'CALL SP_ORDERSEC_COPY CREATE NEW SECTION'
                                        EXEC @RETURN = [dbo].[USP_ORDERSEC_COPY] @RO_ORDERID,
                                            @ROSEC_SECTION, @ORDERSTATUS,
                                            @NEWPO_ORDERID, NULL,
                                            @NEWPO_SECTION OUTPUT, @ERRSTR,
                                            @MODIFIED, @MODIFIEDBY
--UPDATE SECTIONNUM
                                        UPDATE  [dbo].[ORDERSEC]
                                        SET     [SECTIONNUM] = 1
                                        WHERE   [ORDERID] = @NEWPO_ORDERID
                                                AND [SECTION] = @NEWPO_SECTION

                                        SET @RO_REFORDERID = @NEWPO_ORDERID
                                        SET @PO_SECTION = @NEWPO_SECTION
                                    END --NEW PO AND SECTION
--SET LINK TO NEW SECTION
--PRINT ' UPDATING LINKS'
                                UPDATE  [dbo].[ORDERSEC]
                                SET     [REFORDERID] = @RO_REFORDERID ,
                                        [REFSECTION] = @PO_SECTION ,
                                        [MODIFIED] = @MODIFIED ,
                                        [MODIFIEDBY] = @MODIFIEDBY
                                WHERE   [ORDERID] = @RO_ORDERID
                                        AND [SECTION] = @ROSEC_SECTION
--SET PO SECTION LINK TO SOURCE SECTION
                                UPDATE  [dbo].[ORDERSEC]
                                SET     [REFORDERID] = @RO_ORDERID ,
                                        [REFSECTION] = @ROSEC_SECTION ,
                                        [MODIFIED] = @MODIFIED ,
                                        [MODIFIEDBY] = @MODIFIEDBY
                                WHERE   [ORDERID] = @RO_REFORDERID
                                        AND [SECTION] = @PO_SECTION

                                SET @ERRCODE = @@ERROR
                                IF @ERRCODE <> 0 
                                    GOTO THEEXIT
                            END -- DIFFERENT VENDOR
                    END --NEW RO SECTION

                FETCH NEXT FROM ROSEC_CURSOR INTO @ROSEC_VENDORID,
                    @ROSEC_SECTION, @ROSEC_REFORDERID, @ROSEC_REFSECTION,
                    @ROSEC_SECTIONNUM
                SET @ERRCODE = @@ERROR
--PRINT 'ERROR ' + CONVERT(CHAR,@ERRCODE)
                IF @ERRCODE <> 0 
                    GOTO THEEXIT
            END --ROCURSOR

        THEEXIT:
--PRINT '>>SECTION SYNC EXIT'

        DEALLOCATE ROSEC_CURSOR
        IF @ERRCODE = 0 
            RETURN 0
        ELSE 
            BEGIN
--NULL PARAMETER
                IF @ERRCODE = 56001 
                    BEGIN
                        IF @ERRSTR = '' 
                            SET @ERRSTR = 'Parameter must not be blank: '
                                + @ERRPARAM
                                + ' (USP_ORDERS_VENDOR_PURCHASE_SECTION_SYNC)'
                        RAISERROR(@ERRSTR,16,1)
                    END
                IF @ERRCODE = 56002 
                    BEGIN
                        IF @ERRSTR <> '' 
                            RAISERROR(@ERRSTR,16,1)
                        ELSE 
                            RAISERROR(@ERRCODE,16,1)
                    END
--UNKNOWN
                ELSE 
                    BEGIN
--PRINT 'BOTTOM ERROR ' + CONVERT(CHAR,@ERRCODE)
                        IF @ERRCODE > 13000 
                            RAISERROR(@ERRCODE,16,1)
                        ELSE 
                            BEGIN
                                SET @ERRSTR = 'System Error '
                                    + CONVERT(VARCHAR(10), @ERRCODE)
                                    + ' has Occurred. (USP_ORDERS_VENDOR_SECTION_SYNC)'
                                RAISERROR(@ERRSTR,16,1) WITH SETERROR
                            END --ELSE
                    END --UNKNOWN
            END --ELSE
    END --PROC
GO
