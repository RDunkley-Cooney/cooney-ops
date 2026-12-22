----------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 03/27/2017 SK WE-204834 - Added nocheck for updating bay table
--- CHANGED 10/28/2016 SK WE-202587 - Set taxfields to default values if null
--- CHANGED 11/14/2013 MB PCR:9228
--- CHANGED 11/13/2013 MB PCR:9326 Does not renumber the shop contained in USERSTYPE
--- CHANGED 11/8/2013  MB PCR:9326 Does not renumber the shop contained in USERSTYPE
--- CHANGED 11/6/2013  MB PCR:9321
--- CREATED 02/13/2013 BGP MI
--- CHANGED 03/19/2013 BGP SHOPID/SHOP_ID CHECK FIX
--- CHANGED 03/21/2013 BGP BUG FIX FOR ERROR RETURN AND OBJID POPULATION
--- CHANGED 03/29/2013 BGP ADDED COUNTY FUNCTIONALITY
--- CHANGED 04/22/2013 BGP CORRECTED UPDATE BUG
--- CHANGED 08/08/2013 BGP PCR 8932
----------------------------
CREATE  PROCEDURE [dbo].[USP_SHOP_CREATE]
(
@ERRORID INT OUTPUT
, @SHOP_ID INT OUTPUT
, @SHOPID CHAR(12)
, @SHOPTYPE CHAR(12) = NULL
, @BURDENED CHAR(1) = NULL
, @BURDENRATE NUMERIC(15, 6) = NULL
, @NAME VARCHAR(60) = NULL
, @ADDRESS1 VARCHAR(35) = NULL
, @ADDRESS2 VARCHAR(35) = NULL
, @CITY CHAR(20) = NULL
, @STATE CHAR(12) = NULL
, @ZIPCODE CHAR(16) = NULL
, @MAINPHONE CHAR(20) = NULL
, @PHONEEXT CHAR(6) = NULL
, @FAXNUMBER CHAR(20) = NULL
, @EMAIL VARCHAR(254) = NULL
, @COSTCTCODE CHAR(12) = NULL
, @DEPTCODE CHAR(12) = NULL
, @DIVCODE CHAR(12) = NULL
, @REGIONCODE CHAR(12) = NULL
, @TRACKINVTY CHAR(1) = NULL
, @CURRENCUOM CHAR(12) = NULL
, @COMPANYID CHAR(12) = NULL
, @ACTIVECODE CHAR(1) = NULL
, @MODIFIED SMALLDATETIME = NULL
, @MODIFIEDBY VARCHAR(40) = NULL
, @TAXINVPT CHAR(1) = NULL
, @TAXINVLB CHAR(1) = NULL
, @TAXINVSRV CHAR(1) = NULL
, @TAXINVFEE CHAR(1) = NULL
, @TAXMETHOD CHAR(1) = NULL
, @URLADDRESS VARCHAR(254) = NULL
, @PRICETBLID INT = NULL
, @COUNTRY CHAR(12) = NULL
, @LONG NUMERIC(21, 12) = NULL
, @LAT NUMERIC(21, 12) = NULL
, @COUNTY CHAR(24) = NULL
, @LANDMARKNAME VARCHAR(60) = NULL
, @LANDMARKTYPE VARCHAR(60) = NULL

)
AS
BEGIN
SET @ERRORID = 0
SET @MODIFIED = COALESCE(@MODIFIED, GETDATE())
SET @MODIFIEDBY = COALESCE(@MODIFIEDBY, SYSTEM_USER)
DECLARE @BLANK [CHAR](1)
DECLARE @YES [CHAR](1)
DECLARE @NO [CHAR](1)
DECLARE @S [CHAR](1)
DECLARE @T [CHAR](1)

SET @BLANK = CHAR(32)
SET @YES = CHAR(89)
SET @NO = CHAR(78)
SET @S = CHAR(83)
SET @T = CHAR(84)

SET @TAXINVPT = ISNULL(@TAXINVPT, @YES)
SET @TAXINVLB = ISNULL(@TAXINVLB, @NO)
SET @TAXINVSRV = ISNULL(@TAXINVSRV, @NO)
SET @TAXINVFEE = ISNULL(@TAXINVFEE, @NO)

SET @SHOPTYPE = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@SHOPTYPE))
SET @BURDENED = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@BURDENED))
SET @NAME = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@NAME))
SET @ADDRESS1 = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@ADDRESS1))
SET @ADDRESS2 = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@ADDRESS2))
SET @CITY = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@CITY))
SET @STATE = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@STATE))
SET @ZIPCODE = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@ZIPCODE))
SET @MAINPHONE = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@MAINPHONE))
SET @PHONEEXT = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@PHONEEXT))
SET @FAXNUMBER = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@FAXNUMBER))
SET @EMAIL = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@EMAIL))
SET @COSTCTCODE = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@COSTCTCODE))
SET @DEPTCODE = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@DEPTCODE))
SET @DIVCODE = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@DIVCODE))
SET @REGIONCODE = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@REGIONCODE))
SET @CURRENCUOM = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@CURRENCUOM))
SET @COMPANYID = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@COMPANYID))
SET @ACTIVECODE = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@ACTIVECODE))
SET @MODIFIEDBY = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@MODIFIEDBY))
SET @URLADDRESS = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@URLADDRESS))
SET @COUNTRY = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@COUNTRY))
SET @COUNTY = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@COUNTY))
SET @LANDMARKNAME = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@LANDMARKNAME))
SET @LANDMARKTYPE = [dbo].[TMT_TRIM]([dbo].[TMT_RIPOUTQUOTES](@LANDMARKTYPE))

IF ( @BURDENED <> 'Y' )
SET @BURDENED = 'N'
SET @BURDENRATE = ISNULL(@BURDENRATE, 0.0)
IF ( @TRACKINVTY <> 'Y' )
SET @TRACKINVTY = 'N'
SET @COMPANYID = ISNULL(@COMPANYID, 'TMT')
IF ( @ACTIVECODE <> 'N' )
SET @ACTIVECODE = 'Y'
IF ( @TAXINVPT <> 'Y' )
SET @TAXINVPT = 'N'
IF ( @TAXINVLB <> 'Y' )
SET @TAXINVLB = 'N'
IF ( @TAXINVSRV <> 'Y' )
SET @TAXINVSRV = 'N'
IF ( @TAXINVFEE <> 'Y' )
SET @TAXINVFEE = 'N'
IF ( @TAXMETHOD <> 'T' )
SET @TAXMETHOD = 'S'

IF ( ( @SHOP_ID IS NOT NULL )
AND ( NOT EXISTS ( SELECT  1
FROM    SHOP
WHERE   SHOP_ID = @SHOP_ID ) ) )
BEGIN
SET @ERRORID = 813  --invalid SHOP_ID
RETURN
END
--ELSE
--BEGIN
--SET @SHOP_ID=(SELECT SHOP_ID FROM SHOP WHERE SHOPID=@SHOPID)
--	SET @SHOPID=(SELECT SHOPID FROM SHOP WHERE SHOP_ID=@SHOP_ID)
--END

IF ( @SHOP_ID IS NOT NULL
AND @SHOPID IS NULL )
BEGIN
SET @SHOPID = ( SELECT  SHOPID
FROM    SHOP
WHERE   SHOP_ID = @SHOP_ID
)
END

IF ( dbo.TMT_CDKEYTYP_ISVALID('SHOPTYPE', @SHOPTYPE) = 0 )
BEGIN
SET @ERRORID = 815   --Invalid shoptype
RETURN
END

IF ISNULL(@COSTCTCODE, '') <> ''
BEGIN
IF ( dbo.TMT_CDKEYTYP_ISVALID('COSTCENTER', @COSTCTCODE) = 0 )
BEGIN
SET @ERRORID = 816 -- Invalid CostCenter
RETURN
END
END

IF ( @DEPTCODE IS NOT NULL )
BEGIN
IF ( dbo.TMT_CDKEYTYP_ISVALID('DEPT', @DEPTCODE) = 0 )
BEGIN
SET @ERRORID = 569 -- Invalid Department
RETURN
END
END

IF ( dbo.TMT_CDKEYTYP_ISVALID('DIVISION', @DIVCODE) = 0 )
BEGIN
SET @ERRORID = 570 -- Invalid Division
RETURN
END

IF ( @REGIONCODE IS NOT NULL )
BEGIN
IF ( dbo.TMT_CDKEYTYP_ISVALID('REGION', @REGIONCODE) = 0 )
BEGIN
SET @ERRORID = 817 -- Make new errorid in LANGFLD for Invalid Region
RETURN
END
END

IF ( dbo.TMT_CDKEYTYP_ISVALID('CURRENCY', @CURRENCUOM) = 0 )
BEGIN
SET @ERRORID = 535 -- Invalid Currency
RETURN
END

IF ( @COUNTRY IS NOT NULL )
BEGIN
IF ( dbo.TMT_CDKEYTYP_ISVALID('COUNTRY', @COUNTRY) = 0 )
BEGIN
SET @ERRORID = 528 -- Invalid Country
RETURN
END
END

--IF NOT EXISTS (SELECT 1 FROM SHOP WHERE SHOPID=@SHOPID)
IF NOT EXISTS ( SELECT  1
FROM    SHOP
WHERE   SHOP_ID = @SHOP_ID )
BEGIN
--INSERT
INSERT  INTO SHOP
( SHOPID
, SHOPTYPE
, BURDENED
, BURDENRATE
, NAME
, ADDRESS1
, ADDRESS2
, CITY
, [STATE]
, ZIPCODE
, MAINPHONE
, PHONEEXT
, FAXNUMBER
, EMAIL
, COSTCTCODE
, DEPTCODE
, DIVCODE
, REGIONCODE
, TRACKINVTY
, CURRENCUOM
, COMPANYID
, ACTIVECODE
, MODIFIED
, MODIFIEDBY
, TAXINVPT
, TAXINVLB
, TAXINVSRV
, TAXINVFEE
, TAXMETHOD
, URLADDRESS
, PRICETBLID
, COUNTRY
, LONG
, LAT
, COUNTY
, LANDMARKNAME
, LANDMARKTYPE )
VALUES  ( @SHOPID
, @SHOPTYPE
, @BURDENED
, @BURDENRATE
, @NAME
, @ADDRESS1
, @ADDRESS2
, @CITY
, @STATE
, @ZIPCODE
, @MAINPHONE
, @PHONEEXT
, @FAXNUMBER
, @EMAIL
, @COSTCTCODE
, @DEPTCODE
, @DIVCODE
, @REGIONCODE
, @TRACKINVTY
, @CURRENCUOM
, @COMPANYID
, @ACTIVECODE
, @MODIFIED
, @MODIFIEDBY
, @TAXINVPT
, @TAXINVLB
, @TAXINVSRV
, @TAXINVFEE
, @TAXMETHOD
, @URLADDRESS
, @PRICETBLID
, @COUNTRY
, @LONG
, @LAT
, @COUNTY
, @LANDMARKNAME
, @LANDMARKTYPE )

SELECT  @SHOP_ID = SCOPE_IDENTITY()

--OBJTYPE/OBJID
--UPDATE SHOP
DECLARE @ID INT
DECLARE @SID INT
SET @ID = ( SELECT  FLDSETID
FROM    ETABLES
WHERE   TBLNAME = 'SHOP'
)
UPDATE  SHOP
SET     OBJTYPE = @ID
WHERE   OBJTYPE IS NULL

SET @SID = ( SELECT TOP 1
SHOP_ID
FROM   SHOP
WHERE  [OBJID] IS NULL
OR [OBJID] = 0
)

WHILE ( @SID IS NOT NULL )
BEGIN

EXEC [dbo].[SP_NEXT_GEN_OBJID] 1, @ID OUTPUT

UPDATE  SHOP
SET     [OBJID] = @ID
WHERE   SHOP_ID = @SID

SET @SID = ( SELECT TOP 1
SHOP_ID
FROM   SHOP
WHERE  [OBJID] IS NULL
OR [OBJID] = 0
)
END
END
ELSE --UPDATE
BEGIN
DECLARE @OLDSHOPID [VARCHAR](12)

SELECT  @OLDSHOPID = SHOPID
FROM    [dbo].[SHOP] AS S
WHERE   S.[SHOP_ID] = @SHOP_ID

IF @OLDSHOPID <> @SHOPID
BEGIN
UPDATE  [dbo].[USERSTYPE]
SET     [USERVALUE] = @SHOPID
, [TYPEVALUE] = @SHOPID
WHERE   [TABLENAME] = 'SHOP'
AND [USERVALUE] = @OLDSHOPID



--                                      /*  MODIFY PARENT CODE OF "ACCTDISBSUB" FOR ALL CHILDREN IN "DOMICILE"  */
--                              UPDATE  [dbo].[ACCTDISBSUB]
--                              SET     [DOMICILE] = @SHOPID
--                              WHERE   [DOMICILE] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "ACCTDISBSUB" FOR ALL CHILDREN IN "DOMICILE"  */
--                              UPDATE  [dbo].[ACCTDISBSUB]
--                              SET     [DOMICILE] = @SHOPID
--                                     ,[DESCRIP] = CAST(REPLACE([DESCRIP], @SHOPID, @OLDSHOPID) AS [VARCHAR](120))
--                              WHERE   [DOMICILE] = @OLDSHOPID

--                                    /*  MODIFY PARENT CODE OF "ACCTTRANORDER" FOR ALL CHILDREN IN "SHOPID"  */
--                              UPDATE  [dbo].[ACCTTRANORDER]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                    /*  MODIFY PARENT CODE OF "CALLMST" FOR ALL CHILDREN IN "SHOPID"  */
--                              UPDATE  [dbo].[CALLMST]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID


--/* MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "PLANNER"  */
--                                     --UPDATE [dbo].[COMMODITYSHOP]
--                                     --SET    [SHOPID] = @SHOPID
--                                     --WHERE  [SHOPID] = @OLDSHOPID



--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "ORDERS"  */
--                              UPDATE  [dbo].[ORDERS]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "UNITS"  */
--                              UPDATE  [dbo].[UNITS]
--                              SET     [DOMICILE] = @SHOPID
--                              WHERE   [DOMICILE] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "PHYSHOPLOCATION" FOR ALL CHILDREN IN "UNITS"  */
--                              UPDATE  [dbo].[UNITS]
--                              SET     [PHYSHOPLOCATION] = @SHOPID
--                              WHERE   [PHYSHOPLOCATION] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOPID" FOR ALL CHILDREN IN "IMPORTEX"  */
--                              UPDATE  [dbo].[IMPORTEX]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "ITEM"  */
--                              UPDATE  [dbo].[ITEM]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "VENDORS"  */
--                              UPDATE  [dbo].[VENDORS]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID



--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "VENDORITEM"  */
--                              UPDATE  [dbo].[VENDORITEM]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "ITEMLOCS"  */
--                              UPDATE  [dbo].[ITEMLOCS]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "ORDERLN"  */
--                              UPDATE  [dbo].[ORDERLN]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "TRANSORDER"  */
--                              UPDATE  [dbo].[TRANSORDER]
--                              SET     [DESTSHOP] = @SHOPID
--                              WHERE   [DESTSHOP] = @OLDSHOPID

--                              UPDATE  [dbo].[TRANSORDER]
--                              SET     [SRCSHOP] = @SHOPID
--                              WHERE   [SRCSHOP] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "STANDMSG"  */
--                              UPDATE  [dbo].[STANDMSG]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                        /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "PHYSINV"  */
--                              UPDATE  [dbo].[PHYSINV]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                       /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "PERBALANCE"  */
--                              UPDATE  [dbo].[PERBALANCE]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                       /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "JOBSFLTER"  */
--                              UPDATE  [dbo].[JOBSFLTER]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "INVALORDNUM"  */
--                              UPDATE  [dbo].[INVALORDNUM]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /* MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "PLANNER"  */
--                              UPDATE  [dbo].[PLANNER]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID


--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "PLANDTL"  */
--                              UPDATE  [dbo].[PLANDTL]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "EMPLOYEE"  */
--                              UPDATE  [dbo].[EMPLOYEE]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "ITEMREQ"  */
--                              UPDATE  [dbo].[ITEMREQ]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "VENDACCT"  */
--                              UPDATE  [dbo].[VENDACCT]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                       /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "ORDERBTH"  */
--                              UPDATE  [dbo].[ORDERBTH]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "VENDORITEM"  */
--                              UPDATE  [dbo].[VENDORITEM]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                    /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "TRANSORDER"  */
--                              UPDATE  [dbo].[TRANSORDER]
--                              SET     [SRCSHOP] = @SHOPID
--                              WHERE   [SRCSHOP] = @OLDSHOPID

--                              UPDATE  [dbo].[TRANSORDER]
--                              SET     [DESTSHOP] = @SHOPID
--                              WHERE   [DESTSHOP] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "IMPSPEC"  */
--                              UPDATE  [dbo].[IMPSPEC]
--                              SET     [HARDSITE] = @SHOPID
--                              WHERE   [HARDSITE] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "PAYGRADEDTL"  */
--                              UPDATE  [dbo].[PAYGRADEDTL]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "LSCREENDISPLAY"  */
--                              UPDATE  [dbo].[LSCREENDISPLAY]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID



--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN  "PAYROLLTIMECODE"  */
--                              UPDATE  [dbo].[PAYROLLTIMECODE]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID


--                                      /*  Modify parent code of "SHOP" for all children in "INTEGRATION_XREF"  */
--                              UPDATE  [dbo].[INTEGRATION_XREF]
--                              SET     [TMTVALUE] = @SHOPID
--                              WHERE   [TMTVALUE] = @OLDSHOPID
--                                      AND ( [TYPE] = 'SHOPID'
--                                            OR [TYPE] = 'USEEXTSHOPID'
--                                          )

--                                      /*  Modify parent code of "SHOP" for all children in "IMPXREF"  */
--                              UPDATE  [dbo].[IMPXREF]
--                              SET     [TMTVALUE] = @SHOPID
--                              WHERE   [TMTVALUE] = @OLDSHOPID
--                                      AND [XREF] = 'SITE'

--                                      /*  Modify parent code of "SHOP" for all children in "GLOBALS"  */

--                              UPDATE  [dbo].[GLOBALS]
--                              SET     [GLBMAPPING] = @SHOPID
--                              WHERE   [GLBMAPTYPE] = 'S'
--                                      AND [GLBMAPPING] = @OLDSHOPID

--                                        /*  Modify parent code of "SHOP" for all children in "STICKYNOTES"  */

--                              UPDATE  [dbo].[STICKYNOTES]
--                              SET     [ROWID] = @SHOPID
--                              WHERE   [ROWID] = @OLDSHOPID
--                                      AND [TABLENAME] = 'SHOP'




--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "SHOPORDNUM"  */
--                              UPDATE  [dbo].[SHOPORDNUM]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                        /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "SGROUP"  */
--                              UPDATE  [dbo].[SGROUP]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID              /* CHANGE @SHOPID TO @OLDSHOPID */


--                                        /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "SHOPTOOL"  */
--                              UPDATE  [dbo].[SHOPTOOL]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                        /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "TAXMETHOD"  */
--                              UPDATE  [dbo].[TAXMETHOD]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID

--                                      /*  MODIFY PARENT CODE OF "SHOP" FOR ALL CHILDREN IN "TAXGROUP"  */
--                              UPDATE  [dbo].[TAXGROUP]
--                              SET     [SHOPID] = @SHOPID
--                              WHERE   [SHOPID] = @OLDSHOPID



END

ALTER TABLE BAY
NOCHECK CONSTRAINT FK_BAY_SHOP

UPDATE  SHOP
SET     SHOPID = @SHOPID
, SHOPTYPE = @SHOPTYPE
, BURDENED = @BURDENED
, BURDENRATE = @BURDENRATE
, NAME = @NAME
, ADDRESS1 = @ADDRESS1
, ADDRESS2 = @ADDRESS2
, CITY = @CITY
, [STATE] = @STATE
, ZIPCODE = @ZIPCODE
, MAINPHONE = @MAINPHONE
, PHONEEXT = @PHONEEXT
, FAXNUMBER = @FAXNUMBER
, EMAIL = @EMAIL
, COSTCTCODE = @COSTCTCODE
, DEPTCODE = @DEPTCODE
, DIVCODE = @DIVCODE
, REGIONCODE = @REGIONCODE
, TRACKINVTY = @TRACKINVTY
, CURRENCUOM = @CURRENCUOM
, COMPANYID = @COMPANYID
, ACTIVECODE = @ACTIVECODE
, MODIFIED = @MODIFIED
, MODIFIEDBY = @MODIFIEDBY
, TAXINVPT = @TAXINVPT
, TAXINVLB = @TAXINVLB
, TAXINVSRV = @TAXINVSRV
, TAXINVFEE = @TAXINVFEE
, TAXMETHOD = @TAXMETHOD
, URLADDRESS = @URLADDRESS
, PRICETBLID = @PRICETBLID
, COUNTRY = @COUNTRY
, LONG = @LONG
, LAT = @LAT
, COUNTY = @COUNTY
, LANDMARKNAME = @LANDMARKNAME
, LANDMARKTYPE = @LANDMARKTYPE
WHERE   SHOP_ID = @SHOP_ID

ALTER TABLE BAY
WITH CHECK CHECK  CONSTRAINT FK_BAY_SHOP
END
END
GO
