----------------------------------
--- TRANSMAN FOR WINDOWS
--- VERSION 7.10 SQL SCRIPT
---     TMT710_Script4.sql
--- Created 05/19/2005 BD
----------------------------------
CREATE PROCEDURE [dbo].[SP_PURGE_TA_TEMP_DATA] AS
BEGIN
-- Deletes TravelCenters temporary data based on the number of days since
-- it was successfully imported.  This setting is in the TravelCenters
-- import setup screen.

DECLARE @MASTID AS INT
DECLARE @SCHID AS INT
DECLARE @IMPORTED AS DATETIME
DECLARE @EXPIRES AS INT
DECLARE @DIFF AS INT
DECLARE MASTER_CURSOR CURSOR FOR
SELECT TA_INV_MASTERID, DBSCHID, IMPORTED FROM [dbo].[TA_INV_MASTER]
WHERE IMPORTED IS NOT NULL

-- Get all the TA_INV_MASTER records that are marked exported
OPEN MASTER_CURSOR

FETCH NEXT FROM MASTER_CURSOR INTO @MASTID, @SCHID, @IMPORTED
WHILE @@FETCH_STATUS = 0
BEGIN
-- Get the number of days to retain the imported records

SET @EXPIRES = ABS((SELECT ISNULL(DBPRPVALUE, '-1') FROM [dbo].[DBIMPROP] WHERE DBPRP = 'EXPIRES' AND DBSCHID = @SCHID))

-- Check that there are no remaining TA_INV_DETAIL for this master
-- that have not been imported.

IF (@EXPIRES > -1)
AND NOT EXISTS(SELECT * FROM [dbo].[TA_INV_DETAIL] WHERE TA_INV_MASTERID = @MASTID AND IMPORTED IS NULL)
BEGIN
SELECT @DIFF = ABS(DATEDIFF(day, GETDATE(), @IMPORTED))

-- If the current date exceeds the expiration cutoff then delete the records.
IF @DIFF > @EXPIRES
BEGIN
DELETE FROM [dbo].[TA_INV_DETAIL] WHERE TA_INV_MASTERID = @MASTID
DELETE FROM [dbo].[TA_INV_MASTER] WHERE TA_INV_MASTERID = @MASTID
END
END

FETCH NEXT FROM MASTER_CURSOR INTO @MASTID, @SCHID, @IMPORTED
END

CLOSE MASTER_CURSOR
DEALLOCATE MASTER_CURSOR
END
GO
