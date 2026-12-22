----------------------------------
--- Transman/SQL
--- Version 12.30 SQL Script
--- TMT1230_GP_User_Procs.sql
--- CHANGED 3/29/2012  MB Version Change
--- created 07/01/2011
----------------------------------
CREATE PROCEDURE [dbo].[SP_INTERF_GP_AP_GET_PAYTERMS]
(
@PAYMETHOD VARCHAR(20) ,
@PAYTERMS VARCHAR(20) ,
@NEW_PAYTERMS VARCHAR(20) OUTPUT
)
AS
BEGIN
--convert paymethod to payterms for GP
SET @PAYMETHOD = RTRIM(LTRIM(@PAYMETHOD))
SET @PAYTERMS = RTRIM(LTRIM(@PAYTERMS))
SET @NEW_PAYTERMS = NULL
--SET @NEW_PAYTERMS = @PAYTERMS
--we do not send real terms to GP
--IF (ISNULL(@PAYTERMS,'') = '')
--  SET @NEW_PAYTERMS = @PAYMETHOD
--only set the payment method if the order was paid
IF EXISTS ( SELECT  CODEKEY
FROM    [dbo].[TMTCODES] (NOLOCK)
WHERE   [CODEKEY] = 'PAYMETHOD'
AND [CODE] = @PAYMETHOD
AND CODE1 IN ( 'CASH', 'CHECK', 'CREDIT CARD' ) )
SET @NEW_PAYTERMS = @PAYMETHOD
ELSE
SET @NEW_PAYTERMS = NULL
END
GO
