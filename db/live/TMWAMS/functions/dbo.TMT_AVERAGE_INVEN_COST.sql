----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  Changed 06/13/2016 SK PTS: 102283 Fixed Divide by 0 errors
---  CREATED 9/16/2013 BD (PCR: XXXXX)
----------------------------------
CREATE FUNCTION [dbo].[TMT_AVERAGE_INVEN_COST](@ITEMID INT, @STARTDATE DATETIME, @ENDDATE DATETIME) RETURNS NUMERIC(15, 6) AS
BEGIN
-- Support routine for [USP_ITEM_REPLENISHMENT].
-- Determine the average daily cost of an item from startdate to enddate.
-- 9/13/13 BEN Fixed StartDate issue

DECLARE @AVG_INV_COST NUMERIC(15, 6)
SET @AVG_INV_COST = 0

-- Make sure an item inventory cost record exists.

IF EXISTS(SELECT * FROM [ITEMCOSTHISTORY] WITH (NOLOCK) WHERE [ITEMID] = @ITEMID)
BEGIN
DECLARE @DAYS_IN_RANGE INT

-- This determines the average daily cost, so need to know how many days are in the range.
SET @DAYS_IN_RANGE = ABS(DATEDIFF(day, @STARTDATE, @ENDDATE))

-- It's unlikely that the start date will have a cost history record on exactly that date. It might happen occasionally, but
-- if there is no record for that day then it needs to look back to the next-most-recent cost history record to pick
-- up the costs for inventory that has been purchased earlier than the date range can recognize.

SELECT
@STARTDATE = MIN(TRANSTAMP)
FROM
[ITEMCOSTHISTORY] WITH (NOLOCK)
WHERE
CONVERT(DATETIME, [TRANSTAMP]) >= CONVERT(DATETIME, @STARTDATE)
AND [ITEMID] = @ITEMID

if @DAYS_IN_RANGE = 0
SELECT @AVG_INV_COST = 0
else
begin
SELECT
@AVG_INV_COST = SUM([ACTUALCOST] * [QTYAFTER]) / @DAYS_IN_RANGE
FROM
[ITEMCOSTHISTORY] WITH (NOLOCK)
WHERE
[ITEMID] = @ITEMID
AND [TRANSTAMP] >= @STARTDATE
AND [TRANSTAMP] < @ENDDATE
end
END

RETURN (@AVG_INV_COST)
END;
GO
