----------------------------------
--- TRANSMAN FOR WINDOWS
--- VERSION 8.00 SQL SCRIPT
---   TMT800_Script1.sql
---  CHANGED 11/09/2005  BD
----------------------------------
CREATE PROCEDURE [dbo].[SP_DBEXCEPTION_TA_DEL](
@DBEXPID INT
)
AS
BEGIN
DECLARE @TA_INV_MASTERID INT

DECLARE EXP_CSR CURSOR FAST_FORWARD FOR
SELECT
[TA_INV_MASTERID]
FROM
[dbo].[TA_INV_MASTER]
WHERE
[DBEXPID] = @DBEXPID

OPEN EXP_CSR

-- Mark as imported all of the detail records that do not link
-- to the exception, but that are linked to a master record that does
FETCH NEXT FROM EXP_CSR INTO @TA_INV_MASTERID
WHILE @@FETCH_STATUS = 0
BEGIN
UPDATE
[dbo].[TA_INV_DETAIL]
SET
[DBEXPID] = NULL,
[IMPORTED] = GETDATE()
WHERE
[TA_INV_MASTERID] = @TA_INV_MASTERID

-- Mark as imported the master record
UPDATE
[dbo].[TA_INV_MASTER]
SET
[DBEXPID] = NULL,
[IMPORTED] = GETDATE()
WHERE
[TA_INV_MASTERID] = @TA_INV_MASTERID

FETCH NEXT FROM EXP_CSR INTO @TA_INV_MASTERID
END

CLOSE EXP_CSR
DEALLOCATE EXP_CSR

-- Mark as imported all the detail records that
-- are directly linked to an exception, but that
-- did Not link to a master record that had an
-- exception.
UPDATE
[dbo].[TA_INV_DETAIL]
SET
[DBEXPID] = NULL,
[IMPORTED] = GETDATE()
WHERE
[DBEXPID] = @DBEXPID

-- Finally, delete the exception itself.
DELETE FROM
[dbo].[DBEXCEPTION]
WHERE
[DBEXPID] = @DBEXPID
END
GO
