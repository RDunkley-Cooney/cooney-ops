----------------------------
---  CREATED 08/28/2015 NP - SP that returns the entire family (parants\kids\siblings\uncles\nephews etc.)
--	of a given custID.
--- exec USP_CUSTOMERS_FAMILY_GET 47672
----------------------------
CREATE PROCEDURE [dbo].[USP_CUSTOMERS_FAMILY_GET]
@CUSTID [INTEGER] = NULL
AS
BEGIN
SET NOCOUNT ON;

IF ISNULL(@CUSTID, 0) <= 0
RETURN;

DECLARE @parent TABLE ( parent [INTEGER] );

DECLARE @family TABLE ( CUSTID [INTEGER] );

DECLARE @PARENTID [INT];
--check if the given csutomer is a parent or child of someone
SET @PARENTID = ( SELECT    PARENTID
FROM      CUSTOMERS
WHERE     CUSTID = @CUSTID
);

IF ISNULL(@PARENTID, 0) > 0
BEGIN
--find the most 'upper' parent
WITH    cteParent
AS ( SELECT   CUSTID ,
PARENTID
FROM     [dbo].[CUSTOMERS] WITH ( NOLOCK )
WHERE    CUSTID = @CUSTID
UNION ALL
SELECT   c.[CUSTID] ,
c.[PARENTID]
FROM     [dbo].[CUSTOMERS] c WITH ( NOLOCK )
INNER JOIN cteParent cp ON cp.[PARENTID] = c.[CUSTID]  --gets only parents
)
INSERT  INTO @parent
SELECT TOP 1
[CUSTID]
FROM    cteParent
ORDER BY PARENTID;
END;
ELSE
BEGIN
-- if the given customer does not have a parent, it is itself the parent
INSERT  INTO @parent
VALUES  ( @CUSTID );
END;

--get all the children
WITH    cte
AS ( SELECT   CUSTID ,
PARENTID
FROM     [dbo].[CUSTOMERS] WITH ( NOLOCK )
WHERE    CUSTID = ( SELECT TOP 1
*
FROM     @parent
)
UNION ALL
SELECT   cust.[CUSTID] ,
cust.[PARENTID]
FROM     [dbo].[CUSTOMERS] cust WITH ( NOLOCK )
INNER JOIN cte c ON c.[CUSTID] = cust.[PARENTID]
)
INSERT  INTO @family
SELECT  [CUSTID]
FROM    cte;

--after having all the relevant customer IDs, we can get all thier
--details from customers table and return it
SELECT  [NAME] ,
[CUSTTYPE] ,
[ADDRESS1] ,
[ADDRESS2] ,
[CITY] ,
[STATE] ,
[ZIPCODE] ,
[MAINPHONE] ,
[PHONEEXT] ,
[FAXNUMBER] ,
[EMAIL] ,
[ACTIVECODE] ,
[FEDTAXID] ,
[TAXEXEMPT] ,
[PRICETBLID] ,
[OBJTYPE] ,
[OBJID] ,
[MODIFIED] ,
[MODIFIEDBY] ,
[PAYTERMS] ,
[STOPSERVICE] ,
[REQPONO] ,
[BILLATCLOSE] ,
[BILLNAME] ,
[BILLADDRESS1] ,
[BILLADDRESS2] ,
[BILLCITY] ,
[BILLSTATE] ,
[BILLZIP] ,
[COUNTY] ,
[ACCTTYPE] ,
[COUNTRY] ,
[ENFORCECREDIT] ,
[CREDITLIMIT] ,
[INVOICELIMIT] ,
[TAXMETHOD] ,
[LOGINPASSWORD] ,
[ALLOWRPTACCESS] ,
[EMAILINVOICE] ,
[PAYMETHOD] ,
[CUSTOMERNAME] ,
CUSTOMERS.[CUSTID] ,
[COMPANYID] ,
[CREATEDON] ,
[CREATEDBY] ,
[CURRENCUOM] ,
[DW_TIMESTAMP] ,
[HOMEOFFICE] ,
[BILLTO] ,
[LONG] ,
[LAT] ,
[EXTCUSTID] ,
[DOTNUMBER] ,
[DEFAULTSHOP] ,
[PARENTID] ,
[CHILDRENUSEBILLTO] ,
[CHILDRENUSECUSTOMERACCOUNTS]
FROM    CUSTOMERS
INNER JOIN @family f ON CUSTOMERS.CUSTID = f.CUSTID;


END;
GO
