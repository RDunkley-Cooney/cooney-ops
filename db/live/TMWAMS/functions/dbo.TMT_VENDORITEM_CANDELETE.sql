---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------
----------------------------------
--- TRANSMAN/SQL
--- CHNAGED 04/15/2014  CP PCR 9590 Was not properly retuning @OPENORDER and @PARTUSED, was not properly setting the No Delete.
--- CHANGED 03/29/2007  MB
--- CREATED 03/09/2007  MB
----------------------------------
CREATE FUNCTION [dbo].[TMT_VENDORITEM_CANDELETE]
(
@VENDORITEMID [INTEGER]
)
RETURNS [SMALLINT]
AS
BEGIN
DECLARE @CANDELETE [SMALLINT]
DECLARE @PARTUSED [INTEGER]
DECLARE @OPENORDER [INTEGER]

SELECT  @OPENORDER = ISNULL(COUNT(1), 0)
FROM    ORDERLN L ( NOLOCK )
WHERE   L.LINETYPE = 'PART'
AND L.VENDORLINE = 'Y'
AND L.ORDERID IN (
SELECT  ORDERID
FROM    ORDERS
WHERE   STATUS NOT IN ( 'CLOSED', 'PENDING' ) )
AND L.VENDORITEMID = @VENDORITEMID


SELECT  @PARTUSED = ISNULL(COUNT(1), 0)
FROM    ORDERLN L ( NOLOCK )
WHERE   L.LINETYPE = 'PART'
AND L.VENDORLINE = 'Y'
AND L.ORDERID IN ( SELECT   ORDERID
FROM     ORDERS
WHERE    STATUS IN ( 'CLOSED' ) )
AND L.VENDORITEMID = @VENDORITEMID


IF ( @PARTUSED > 0
AND @OPENORDER = 0
)
BEGIN
SET @CANDELETE = 1 -- SOFT DELETE if the part has been used but is not on any open orders.
END
ELSE
IF ( @OPENORDER = 0 )
AND ( @PARTUSED = 0 )
BEGIN
SET @CANDELETE = 0 -- FULL DELETE if the part is not used or on open orders.
END
ELSE
IF ( @OPENORDER > 0 )
BEGIN
SET @CANDELETE = 2 --  NO DELETE if the part is on any open orders.
END


RETURN @CANDELETE
END
GO
