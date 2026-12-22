----------------------------------
--- TRANSMAN FOR WINDOWS
---  CHANGED 04/15/2015 RA PTS 89432
----------------------------------
CREATE PROCEDURE [dbo].[USP_FIXEDCOST_DEL] ( @FIXEDCOSTID INTEGER )
AS
    BEGIN
        DELETE  FROM FIXEDCOST
        WHERE   FIXEDCOSTID = @FIXEDCOSTID;
    END;
GO
