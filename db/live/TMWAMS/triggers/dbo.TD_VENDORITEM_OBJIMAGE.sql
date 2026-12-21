/*******************************************************************************************************************
-- PROVIDES TD_VENDORITEM_OBJIMAGE
-- REQUIRES none
-- MINVERSION 18.2.3


Revision History:
Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
10/19/2018   Skip Kelley      AM-304026   Updated Join in delete from OBJIMAGE
06/12/2018   Skip Kelley      WE-216159   Updated to delete EFLDVALS entries also
05/21/2018   Josh Peck        WE-216159   Created

********************************************************************************************************************/
CREATE TRIGGER [dbo].[TD_VENDORITEM_OBJIMAGE]
ON [dbo].[VENDORITEM]
FOR DELETE
AS
BEGIN
IF @@ROWCOUNT = 0
RETURN

PRINT 'TD_VENDORITEM_OBJIMAGE'

-- delete the EFLDVALS for this VENDOR
DELETE EF
FROM   dbo.ETABLES    E
JOIN   dbo.VENDORITEM U
ON U.OBJTYPE      = E.FLDSETID
JOIN   DELETED        D
ON D.VENDORITEMID = U.VENDORITEMID
JOIN   dbo.[EFLDVALS] EF
ON U.OBJID        = EF.OBJID
AND U.OBJTYPE  = EF.OBJTYPE
WHERE  E.TBLNAME = 'VENDOR'

-- DELETE THE IMAGES FROM THE DELETED CUSTOMER
DELETE FROM OBJIMAGE
WHERE OBJIMAGEID IN
(
SELECT O.OBJIMAGEID
FROM   OBJIMAGE   O
JOIN   ETABLES    E
ON O.OBTYPE       = E.FLDSETID
JOIN   VENDORITEM V
ON V.OBJID        = O.OBJID
JOIN   DELETED    D
ON D.VENDORITEMID = V.VENDORITEMID
WHERE  E.TBLNAME = 'VENDOR'
)

-- CLEANUP THE VENDOR IMAGES
DELETE FROM OBJIMAGE
WHERE OBJIMAGEID IN
(
SELECT          O.OBJIMAGEID --, V.VENDORID, O.*
FROM            OBJIMAGE   O
JOIN            ETABLES    E
ON O.OBTYPE = E.FLDSETID
LEFT OUTER JOIN VENDORITEM V
ON V.OBJID  = O.OBJID
WHERE           E.TBLNAME = 'VENDOR'
AND V.VENDORID IS NULL
)
END
GO
