/*******************************************************************************************************************
-- PROVIDES TMT_SERIALPART
-- REQUIRES none
-- MINVERSION 18.2

***** IMPORTANT : PLEASE CHECK/MODIFY THE BELOW FUNCTIONS WHILE CHANGING THIS FUNCTION ******
TMT_CREATE_AUTO_REQUISITION_ADV_PARTTYPES
TMT_CREATE_MANUAL_REQUISITION_PARTTYPES
Revision History:

Date         Name             Jira        Description

-----------  ---------------  ----------  ----------------------------------------------
08/27/2018   Radhika R        WE-218174   Created a new function for AMSWEB application and passed ItemID and Active Code
as new parameters to determine if the item is serial part based on the active code
********************************************************************************************************************/

CREATE FUNCTION [dbo].[TMT_SERIALPART] (@ITEMID [INTEGER])
RETURNS [CHAR](1)
AS
BEGIN
DECLARE @ISSERIALPART [CHAR] (1)
SET @ISSERIALPART = 'N'
IF EXISTS (select * FROM ITEM I JOIN CMPONENT C ON C.CODE= I.COMPCODE where ITEMID = @ITEMID and I.ACTIVECODE = 'Y' and SERIALPART ='Y')
SET @ISSERIALPART = 'Y'
RETURN @ISSERIALPART
END
GO
