/*******************************************************************************************************************
-- PROVIDES TD_DEAL_OBJIMAGE
-- REQUIRES none
-- MINVERSION 18.2.3


Revision History:
Date         Name             Jira        Description
-----------  ---------------  ----------  ----------------------------------------
10/19/2018   Skip Kelley      AM-304026   Updated Join in delete from OBJIMAGE
06/12/2018   Skip Kelley      WE-216159   Updated to delete EFLDVALS entries also
05/21/2018   Josh Peck        WE-216159   Created

********************************************************************************************************************/
CREATE TRIGGER [dbo].[TD_DEAL_OBJIMAGE]
ON [dbo].[DEAL]
FOR DELETE
AS
BEGIN
IF @@ROWCOUNT = 0
RETURN

PRINT 'TD_DEAL_OBJIMAGE'

-- delete the EFLDVALS for this INSPRPT
DELETE EF
FROM   dbo.ETABLES    E
JOIN   dbo.DEAL       U
ON U.OBJTYPE     = E.FLDSETID
JOIN   DELETED        D
ON D.DEALID      = U.DEALID
JOIN   dbo.[EFLDVALS] EF
ON U.OBJID       = EF.OBJID
AND U.OBJTYPE = EF.OBJTYPE
WHERE  E.TBLNAME = 'DEAL'

-- DELETE THE IMAGES FROM THE DELETED CUSTOMER
DELETE FROM OBJIMAGE
WHERE OBJIMAGEID IN
(
SELECT O.OBJIMAGEID
FROM   OBJIMAGE O
JOIN   ETABLES  E
ON O.OBTYPE = E.FLDSETID
JOIN   DEAL     I
ON I.OBJID  = O.OBJID
JOIN   DELETED  D
ON D.DEALID = I.DEALID
WHERE  E.TBLNAME = 'DEAL'
)

-- CLEANUP THE DEAL IMAGES
DELETE FROM OBJIMAGE
WHERE OBJIMAGEID IN
(
SELECT          O.OBJIMAGEID --, I.DEALID, I.PARTNUMBER, O.*
FROM            OBJIMAGE O
JOIN            ETABLES  E
ON O.OBTYPE = E.FLDSETID
LEFT OUTER JOIN DEAL     I
ON I.OBJID  = O.OBJID
WHERE           E.TBLNAME = 'DEAL'
AND I.DEALID IS NULL
)
END
GO
