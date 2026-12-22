----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 01/26/2016  MA Fix problem where TAXGROUP row for input vendorid is created on each call. 
--- CHANGED 11/17/2015  MA Bypass tax group creation if vendor create returns error. Also set uninitialized variable to NULL
--- CHANGED 09/08/2015  MA Return errors for other than tax group
--- CREATED 09/04/2015  ME PTS 94479 - COPY OF TMTEXT_VENDORS_CREATE W/ADD'L TAXGROUP FUNCTIONALITY
----------------------------------
CREATE PROCEDURE [dbo].[TMWAMSEXT_VENDORS_CREATE]
  (
   @ERRORID [INTEGER] OUTPUT
 , @ERRORDESC [VARCHAR](60) OUTPUT
 , @COMPANYNAME [VARCHAR](100) = NULL
 , @VENDORID [VARCHAR](12) = NULL
 , @ACTIVECODE [CHAR](1) = NULL
 , @NAME [VARCHAR](60) = NULL
 , @VENDORTYPE [VARCHAR](12) = NULL
 , @ADDRESS1 [VARCHAR](50) = NULL
 , @ADDRESS2 [VARCHAR](50) = NULL
 , @CITY [VARCHAR](50) = NULL
 , @STATE [VARCHAR](12) = NULL
 , @ZIPCODE [VARCHAR](16) = NULL
 , @COUNTY [VARCHAR](24) = NULL
 , @COUNTRY [VARCHAR](12) = NULL
 , @MAINPHONE [VARCHAR](20) = NULL
 , @PHONEEXT [CHAR](6) = NULL
 , @FAXNUMBER [VARCHAR](20) = NULL
 , @EMAIL [VARCHAR](254) = NULL
 , @ONSITESVC [CHAR](1) = NULL
 , @CURRENCUOM [VARCHAR](12) = NULL
 , @SHIPVIA [VARCHAR](12) = NULL
 , @PAYTERMS [VARCHAR](12) = NULL
 , @FEDTAXID [VARCHAR](50) = NULL
 , @RISINTERFC [CHAR](1) = NULL
 , @TAXMETHOD [CHAR](1) = NULL
 , @PRICETBLID [INTEGER] = NULL
 , @REMITADDR1 [VARCHAR](35) = NULL
 , @REMITADDR2 [VARCHAR](35) = NULL
 , @REMITCITY [VARCHAR](20) = NULL
 , @REMITSTATE [VARCHAR](12) = NULL
 , @REMITZIPCODE [VARCHAR](16) = NULL
 , @REMITCOUNTY [VARCHAR](20) = NULL
 , @REMITPHONE [VARCHAR](20) = NULL
 , @REMITEMAIL [VARCHAR](254) = NULL
 , @REMITEXT [CHAR](6) = NULL
 , @VENDORRATING [SMALLINT] = NULL
 , @REMITFAX [VARCHAR](20) = NULL
 , @NATIONALACCT [VARCHAR](24) = NULL
 , @PAYMETHOD [VARCHAR](12) = NULL
 , @REMITAPID [VARCHAR](24) = NULL
 , @COMPANYID [VARCHAR](12) = NULL
 , @LOGINPASSWORD [VARCHAR](20) = NULL
 , @ALLOWRPTACCESS [CHAR](1) = NULL
 , @REMITVENDORNUMBER [VARCHAR](12) = NULL
 , @SHOPID [VARCHAR](12) = NULL
 , @PAYGRADEID [VARCHAR](12) = NULL
 , @LONG [NUMERIC](21, 12) = NULL
 , @LAT [NUMERIC](21, 12) = NULL
 , @TAXCODE [VARCHAR](12) = NULL
 , @LCID INT = NULL
   /* Additional Parameters for TAXGROUP Functionality*/
 , @CUSTNAME [VARCHAR](100) = NULL -- USER WILL NEED TO PASS THEIR TMW NAME !!!!!!!!!!!!!!!!!!
 , @TAXSEQ [SMALLINT] = 0
 , @TAXINVPT [CHAR](1) = NULL
 , @TAXINVLB [CHAR](1) = NULL
 , @TAXINVSRV [CHAR](1) = NULL
 , @TAXINVFEE [CHAR](1) = NULL
 , @TAXSUPPLIES [CHAR](1) = NULL
 , @TAXFLUIDS [CHAR](1) = NULL
 , @TAXFORREMOTE [CHAR](1) = NULL
 , @MODIFIEDBY [VARCHAR](40) = NULL
  )
AS
  BEGIN

    DECLARE @EXTLVENDORID [VARCHAR](12);
    DECLARE @EXTLVENDORMAINT [CHAR](1);
    DECLARE @BLANK [CHAR](1);
    DECLARE @VENDORSID [INTEGER];
    DECLARE @TAXGROUPID [INTEGER];
    DECLARE @CUSTID [INTEGER];

    SET @BLANK = CHAR(32);
    SET @EXTLVENDORMAINT = NULL;

    IF @TAXINVPT IS NULL
      SET @TAXINVPT = 'Y';
    IF @TAXINVLB IS NULL
      SET @TAXINVLB = 'Y';
    IF @TAXINVSRV IS NULL
      SET @TAXINVSRV = 'Y';
    IF @TAXINVFEE IS NULL
      SET @TAXINVFEE = 'Y';
    IF @TAXSUPPLIES IS NULL
      SET @TAXSUPPLIES = 'Y';
    IF @TAXFLUIDS IS NULL
      SET @TAXFLUIDS = 'Y';
    IF @TAXFORREMOTE IS NULL
      SET @TAXFORREMOTE = 'Y';

    SELECT  @CUSTID = CUSTID
    FROM    [dbo].[CUSTOMERS]
    WHERE   NAME = @NAME;

    IF @MODIFIEDBY IS NULL
      SET @MODIFIEDBY = 'TMWAMSEXT_VENDORS_CREATE';

    EXECUTE [dbo].[USP_VENDORS_CREATE] @ERRORID OUTPUT, @VENDORSID OUTPUT, @VENDORID, @NAME, @VENDORTYPE, @ADDRESS1, @ADDRESS2, @CITY, @STATE, @ZIPCODE, @COUNTY,
      @MAINPHONE, @PHONEEXT, @FAXNUMBER, @EMAIL, @ONSITESVC, @CURRENCUOM, @SHIPVIA, @PAYTERMS, @FEDTAXID, @ACTIVECODE, @RISINTERFC, @TAXMETHOD, @PRICETBLID,
      @REMITADDR1, @REMITADDR2, @REMITCITY, @REMITSTATE, @REMITZIPCODE, @REMITCOUNTY, @REMITPHONE, @REMITEMAIL, @REMITEXT, @VENDORRATING, @REMITFAX,
      @NATIONALACCT, @EXTLVENDORID, @PAYMETHOD, @EXTLVENDORMAINT, @COUNTRY, @REMITAPID, @COMPANYID, @LOGINPASSWORD, @ALLOWRPTACCESS, @REMITVENDORNUMBER, @SHOPID,
      @PAYGRADEID, @MODIFIEDBY, @LONG, @LAT  


/**************************************************************************/
/* New functionality for Taxcode                                          */
/**************************************************************************/
	--Only do this if no error in vendor create.
    IF @ERRORID = 0
    BEGIN		
			/* If the Tax Code is Valid, then call routine to insert it into TAXGROUP table */
      IF @TAXCODE IS NOT NULL
        AND @TAXCODE <> @BLANK
        AND @TAXCODE IN (SELECT TAXCODE
                         FROM   [dbo].[TAXRATES]
                         WHERE  [TAXCODE] = @TAXCODE)
      BEGIN
					--See if this taxcode/vendorid combo exists, and if so, get the TaxGroupID
					--to pass into the SP below. Passing NULL (if not found) to the SP will create a new row, 
					--while passing the ID will update the row.
        SELECT  @TAXGROUPID = TAXGROUPID
        FROM    [dbo].[TAXGROUP]
        WHERE   [VENDORID] = @VENDORID
                AND [TAXCODE] = @TAXCODE

					/* Insert the Tax Code into TAXGROUPS */
        EXECUTE [dbo].[USP_TAXGROUP_CREATE] @ERRORID OUTPUT, @TAXGROUPID OUTPUT, @SHOPID, @VENDORID, @CUSTID, @TAXCODE, @TAXSEQ, @TAXINVPT, @TAXINVLB,
          @TAXINVSRV, @TAXINVFEE, @TAXSUPPLIES, @TAXFLUIDS, @TAXFORREMOTE, @MODIFIEDBY;
	      
      END;

      ELSE
        IF @TAXCODE IS NOT NULL
          AND @TAXCODE <> @BLANK
          AND @TAXCODE NOT IN (SELECT TAXCODE
                               FROM   [dbo].[TAXRATES]
                               WHERE  [TAXCODE] = @TAXCODE) 
	   
				/* Handle the invalid Tax Code input parameter */
        BEGIN
          SET @ERRORID = 879;
          SET @LCID = ISNULL(@LCID, 1033);
          SELECT  @ERRORDESC = [dbo].[TMT_STRING_TRANS_BY_LCID](@ERRORID, @LCID);
        END;
            
    END;            
   
        --Set error description for all, since other SP calls could have returned error.
    IF @ERRORID > 0
    BEGIN
      SELECT  @ERRORDESC = [dbo].[TMT_STRING_TRANS_BY_LCID](@ERRORID, @LCID);
    END; 
    ELSE
    BEGIN
      SELECT  @ERRORDESC = 'No Error';
    END            
   
    
  END; /* End Procedure */
GO
