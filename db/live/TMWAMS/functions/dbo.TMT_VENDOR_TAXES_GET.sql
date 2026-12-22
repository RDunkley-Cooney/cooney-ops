/*******************************************************************************************************************
-- PROVIDES TMT_VENDOR_TAXES_GET
-- REQUIRES none
-- MINVERSION 18.2

----------------------------------
--- TMT AMS from TMWSYSTEMS
--- <summary>
--- Returns the set of taxes that are applied to part lines.
--- </summary>
--- <param name="@SHOPID">Filters to the shop.</param>
--- <param name="@VENDORID">Filters to the Vendor.</param>
--- <returns>All the tax information needed to calculate taxes for an order line.</returns>
--- <remarks>This is broken out into it's own routine for processes that need to create tax lines.
--- Although it would probably be better to simply have a database routine that could create tax lines
--- from a source line automatically.
--- </remarks>
---
---  CREATED 11/29/2012 BD (PCR: 8494)
----------------------------------
Revision History:
Date         Name             Label/PTS   Description
-----------  ---------------  ----------  ----------------------------------------
08/20/2018   Shrenivas C N	  WE-217988   1.Added a new column [TAXSEQ] to get sequences of Taxes.
2.Fixed the Global "USESHOPTAX" to use maptype as S

********************************************************************************************************************/
CREATE FUNCTION [dbo].[TMT_VENDOR_TAXES_GET]
(
@SHOPID [CHAR](12)
,@VENDORID [CHAR](12)
)
RETURNS @TAX_TABLE TABLE
(
[TAXCODE] CHAR(12)
,[TAXINVPT] CHAR(1)
,[TAXINVLB] CHAR(1)
,[TAXINVSRV] CHAR(1)
,[TAXINVFEE] CHAR(1)
,[TAXSUPPLIES] CHAR(1)
,[TAXFLUIDS] CHAR(1)
,[TAXFORREMOTE] CHAR(1)
,[DESCRIP] VARCHAR(60)
,[TAXPCT] NUMERIC(15, 6)
,[FLATTAX] NUMERIC(15, 6)
,[TAXMETHOD] CHAR(1) -- Tax on tax or side by side
,[TAXSEQ] SMALLINT --WE-217988  Changes
)
AS
BEGIN
DECLARE @TAXTYPE VARCHAR(1)
DECLARE @USESHOPTAX CHAR(1)
SET @TAXTYPE = 'V'
SET @USESHOPTAX = 'N'

-- Use (V)endor, (S)hop, or (N)o taxes (Default: VENDOR) How about (C)? Is that "Company"?
SELECT  @TAXTYPE = ISNULL([TM].[TAXTYPE], 'V')
FROM    [TAXMETHOD] [TM] WITH ( NOLOCK )
WHERE   [TM].[SHOPID] = @SHOPID
AND [TM].[VENDORID] = @VENDORID

SELECT  @USESHOPTAX = [dbo].[TMT_GLOBALS_SEC_GLBVALUE]('S',@SHOPID, 'PO', 'USESHOPTAX')

IF (@USESHOPTAX = 'Y' OR (@USESHOPTAX = 'N' AND @TAXTYPE = 'S'))
BEGIN
INSERT INTO @TAX_TABLE
(
[TAXCODE]
,[TAXINVPT]
,[TAXINVLB]
,[TAXINVSRV]
,[TAXINVFEE]
,[TAXSUPPLIES]
,[TAXFLUIDS]
,[TAXFORREMOTE]
,[DESCRIP]
,[TAXPCT]
,[FLATTAX]
,[TAXMETHOD]
,[TAXSEQ]
)
SELECT
[TG].[TAXCODE]
,[TG].[TAXINVPT]
,[TG].[TAXINVLB]
,[TG].[TAXINVSRV]
,[TG].[TAXINVFEE]
,[TG].[TAXSUPPLIES]
,[TG].[TAXFLUIDS]
,[TG].[TAXFORREMOTE]
,[TR].[DESCRIP]
,[TR].[TAXPCT]
,[TR].[FLATTAX]
,[T].[TAXMETHOD]
,[TG].[TAXSEQ]
FROM    [TAXGROUP] [TG] WITH ( NOLOCK )
INNER JOIN [TAXRATES] [TR] WITH ( NOLOCK )
ON      TG.[TAXCODE] = TR.[TAXCODE]
AND [TR].[TAXCODE] = [TG].[TAXCODE]
INNER JOIN [SHOP] [T] WITH ( NOLOCK )
ON      [TG].[SHOPID] = [T].[SHOPID]
AND [TR].[CHGCATEG] = 'SALES TAX'
AND [T].[SHOPID] = @SHOPID
ORDER BY [TG].[TAXSEQ]
,[TG].[TAXCODE]
END
ELSE IF @TAXTYPE = 'V'
BEGIN
INSERT  INTO @TAX_TABLE
(
[TAXCODE]
,[TAXINVPT]
,[TAXINVLB]
,[TAXINVSRV]
,[TAXINVFEE]
,[TAXSUPPLIES]
,[TAXFLUIDS]
,[TAXFORREMOTE]
,[DESCRIP]
,[TAXPCT]
,[FLATTAX]
,[TAXMETHOD]
,[TAXSEQ]
)
SELECT
[TG].[TAXCODE]
,[TG].[TAXINVPT]
,[TG].[TAXINVLB]
,[TG].[TAXINVSRV]
,[TG].[TAXINVFEE]
,[TG].[TAXSUPPLIES]
,[TG].[TAXFLUIDS]
,[TG].[TAXFORREMOTE]
,[TR].[DESCRIP]
,[TR].[TAXPCT]
,[TR].[FLATTAX]
,[T].[TAXMETHOD]
,[TG].[TAXSEQ]
FROM    [TAXGROUP] [TG] WITH ( NOLOCK )
INNER JOIN [TAXRATES] [TR] WITH ( NOLOCK )
ON      TG.[TAXCODE] = TR.[TAXCODE]
AND [TR].[TAXCODE] = [TG].[TAXCODE]
INNER JOIN [VENDORS] [T] WITH ( NOLOCK )
ON      [TG].[VENDORID] = T.[VENDORID]
AND [T].[VENDORID] = @VENDORID
AND [TR].[CHGCATEG] = 'SALES TAX'
ORDER BY [TG].[TAXSEQ]
,[TG].[TAXCODE]
END

RETURN
END
GO
