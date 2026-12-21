----------------------------------
-- PROVIDES TMWAMSEXT_UNIT_REPAIRSTATUS_GET
-- REQUIRES none
-- MINVERSION 18.1

--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 01/04/2018  SK WE-212654 Changes to get Road Calls not yet attached to an order
--- CREATED 07/29/2012  MB (SR: 8308)
----------------------------------
/*************************************************************
Added 2 new parameters. If not Passed, stored proc will act as before the change

@SKIPSECCOMMENTS CHAR(1) = 'N'   -- Setting this to yes, will removed any section comment lines from the output and will only return ROAD CALL records with an OrderID

@OPENROADCALLSONLY CHAR(1) = 'N' -- Setting this to yes, will return all Road Call records that have not yet had a Repair Order attached to the Road Call. Will not
return any records associated with an order

*************************************************************/

CREATE PROCEDURE [dbo].[TMWAMSEXT_UNIT_REPAIRSTATUS_GET]
@SKIPSECCOMMENTS CHAR(1) = 'N', @OPENROADCALLSONLY CHAR(1) = 'N'
AS
BEGIN
EXECUTE [dbo].[USP_UNIT_REPAIRSTATUS_GET] @SKIPSECCOMMENTS, @OPENROADCALLSONLY
END
GO
