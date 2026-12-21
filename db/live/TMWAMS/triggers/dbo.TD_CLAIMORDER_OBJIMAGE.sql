/*******************************************************************************************************************
-- PROVIDES TD_CLAIMORDER_OBJIMAGE
-- REQUIRES none
-- MINVERSION 18.2.3


Revision History:
Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
10/19/2018   Skip Kelley      AM-304026   Updated Join in delete from OBJIMAGE
06/12/2018   Skip Kelley      WE-216159   Updated to delete EFLDVALS entries also
05/21/2018   Josh Peck        WE-216159   Created

********************************************************************************************************************/
CREATE TRIGGER [dbo].[TD_CLAIMORDER_OBJIMAGE]
ON [dbo].[CLAIMORDER]
FOR DELETE
AS
BEGIN
IF @@ROWCOUNT = 0
RETURN

PRINT 'TD_CLAIMORDER_OBJIMAGE'

-- delete the EFLDVALS for this CLAIMORDER
DELETE EF
FROM   dbo.ETABLES    E
JOIN   dbo.CLAIMORDER U
ON U.OBJTYPE     = E.FLDSETID
JOIN   DELETED        D
ON D.ORDERID     = U.ORDERID
JOIN   dbo.[EFLDVALS] EF
ON U.OBJID       = EF.OBJID
AND U.OBJTYPE = EF.OBJTYPE
WHERE  E.TBLNAME = 'CLAIMORDER'

-- DELETE THE IMAGES FROM THE DELETED CLAIMORDER
DELETE FROM OBJIMAGE
WHERE OBJIMAGEID IN
(
SELECT O.OBJIMAGEID
FROM   OBJIMAGE   O
JOIN   ETABLES    E
ON O.OBTYPE  = E.FLDSETID
JOIN   CLAIMORDER P
ON P.OBJID   = O.OBJID
JOIN   DELETED    D
ON D.ORDERID = P.ORDERID
WHERE  E.TBLNAME = 'CLAIMORDER'
)

-- CLEANUP THE CLAIMORDER IMAGES
DELETE FROM OBJIMAGE
WHERE OBJIMAGEID IN
(
SELECT          O.OBJIMAGEID --, P.ORDERID, O.*
FROM            OBJIMAGE   O
JOIN            ETABLES    E
ON O.OBTYPE = E.FLDSETID
LEFT OUTER JOIN CLAIMORDER P
ON P.OBJID  = O.OBJID
WHERE           E.TBLNAME = 'CLAIMORDER'
AND P.ORDERID IS NULL
)
END
GO
