/*******************************************************************************************************************
-- PROVIDES TD_PARTS_OBJIMAGE
-- REQUIRES none
-- MINVERSION 18.2.3


Revision History:
Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
10/22/2018   Skip Kelley      AM-304118   change CUSTID to PARTID
10/19/2018   Skip Kelley      AM-304026   Updated Join in delete from OBJIMAGE
06/28/2018   Skip Kelley		WE-217112   Changed dbo.part to dbo.parts
06/12/2018   Skip Kelley      WE-216159   Updated to delete EFLDVALS entries also
05/21/2018   Josh Peck        WE-216159   Created

********************************************************************************************************************/
CREATE TRIGGER [dbo].[TD_PARTS_OBJIMAGE]
ON [dbo].[PARTS]
FOR DELETE
AS
BEGIN
IF @@ROWCOUNT = 0
RETURN

PRINT 'TD_PARTS_OBJIMAGE'

-- delete the EFLDVALS for this INSPRPT
DELETE EF
FROM   dbo.ETABLES    E
JOIN   dbo.PARTS      U
ON U.OBJTYPE     = E.FLDSETID
JOIN   DELETED        D
ON D.PARTID      = U.PARTID
JOIN   dbo.[EFLDVALS] EF
ON U.OBJID       = EF.OBJID
AND U.OBJTYPE = EF.OBJTYPE
WHERE  E.TBLNAME = 'PARTS'

-- DELETE THE IMAGES FROM THE DELETED CUSTOMER
DELETE FROM OBJIMAGE
WHERE OBJIMAGEID IN
(
SELECT O.OBJIMAGEID
FROM   OBJIMAGE O
JOIN   ETABLES  E
ON O.OBTYPE    = E.FLDSETID
JOIN   PARTS    I
ON I.OBJID     = O.OBJID
JOIN   DELETED  D
ON D.PARTID = I.PARTID
WHERE  E.TBLNAME = 'PARTS'
)

-- CLEANUP THE PARTS IMAGES
DELETE FROM OBJIMAGE
WHERE OBJIMAGEID IN
(
SELECT          O.OBJIMAGEID --, I.PARTID, I.PARTNUMBER, O.*
FROM            OBJIMAGE O
JOIN            ETABLES  E
ON O.OBTYPE = E.FLDSETID
LEFT OUTER JOIN PARTS    I
ON I.OBJID  = O.OBJID
WHERE           E.TBLNAME = 'PARTS'
AND I.PARTID IS NULL
)
END
GO
