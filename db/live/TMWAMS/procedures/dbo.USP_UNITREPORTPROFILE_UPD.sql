----------------------------------
---  TMT AMS from TMWSYSTEMS
--- VERSION 11.30.03 SQL SCRIPT
--- TMT1130_Script2.sql
---  CREATED 07/23/2010  MB(PCR: 7031)
----------------------------------
CREATE PROCEDURE [dbo].[USP_UNITREPORTPROFILE_UPD]
(
@ERRORID             [INTEGER] OUTPUT,
@UNITREPORTPROFILEID [INTEGER],
@DESCRIP             [VARCHAR](120),
@COSTCTCODE          [CHAR](12)  = NULL,
@FLEETID             [INTEGER]   = NULL,
@MAKE                [CHAR](12)  = NULL,
@SHOPID              [CHAR](12)  = NULL,
@DIVISIONCD          [CHAR](12)  = NULL,
@STATUS              [CHAR](12)  = NULL,
@DEPTCODE            [CHAR](12)  = NULL,
@ACTIVCODE           [CHAR](12)  = NULL,
@TYPE                [CHAR](12)  = NULL,
@CUSTID              [INTEGER]   = NULL,
@MODEL               [CHAR](12)  = NULL,
@MODELYEAR           [INTEGER]   = NULL,
@UDF1                [CHAR](12)  = NULL,
@UDF2                [CHAR](12)  = NULL,
@UDF3                [CHAR](12)  = NULL,
@UDF4                [CHAR](12)  = NULL,
@UDF5                [CHAR](12)  = NULL,
@UDF6                [CHAR](12)  = NULL,
@UDF7                [CHAR](12)  = NULL,
@UDF8                [CHAR](12)  = NULL,
@ACTIVECODE          [CHAR](1)   = NULL,
@COMPANYID           [CHAR](12)  = NULL,
@MODIFIEDBY          [VARCHAR](40) = NULL
)
AS
BEGIN
DECLARE @YES                 [CHAR] (1)
DECLARE @MODIFIED            [SMALLDATETIME]
SET @YES            = CHAR(89)
SET @MODIFIEDBY     = ISNULL(@MODIFIEDBY,SUSER_SNAME())
SET @MODIFIED       = GETDATE()
SET @ACTIVECODE     = ISNULL(@ACTIVECODE,@YES)
-- SET @CHGCATEG       = ISNULL(@CHGCATEG,'STANDARD')
SET @COMPANYID      = ISNULL(@COMPANYID,'TMT')
SET @ERRORID        = 0

UPDATE [dbo].[UNITREPORTPROFILE]
SET [DESCRIP]    = @DESCRIP,
[COSTCTCODE] = @COSTCTCODE,
[FLEETID]    = @FLEETID,
[MAKE]       = @MAKE,
[SHOPID]     = @SHOPID,
[DIVISIONCD] = @DIVISIONCD,
[STATUS]     = @STATUS,
[DEPTCODE]   = @DEPTCODE,
[ACTIVCODE]  = @ACTIVCODE,
[TYPE]       = @TYPE,
[CUSTID]     = @CUSTID,
[MODEL]      = @MODEL,
[MODELYEAR]  = @MODELYEAR,
[UDF1]       = @UDF1,
[UDF2]       = @UDF2,
[UDF3]       = @UDF3,
[UDF4]       = @UDF4,
[UDF5]       = @UDF5,
[UDF6]       = @UDF6,
[UDF7]       = @UDF7,
[UDF8]       = @UDF8,
[ACTIVECODE] = @ACTIVECODE,
[COMPANYID]  = @COMPANYID,
[MODIFIEDBY] = @MODIFIEDBY,
[MODIFIED]   = @MODIFIED
WHERE UNITREPORTPROFILEID = @UNITREPORTPROFILEID

END
GO
