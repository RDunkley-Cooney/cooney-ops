----------------------------------
---  TMT AMS from TMWSYSTEMS
---  Created 05/21/2015 RR PTS:88673 New Function for Diag Definitions.
---------------------------------
CREATE FUNCTION [dbo].[TMT_FLEETDESC] ( @FLEETID [INTEGER] )
RETURNS [VARCHAR](24)
AS
    BEGIN
        DECLARE @FLEETDESC [VARCHAR](24);
        SELECT  @FLEETDESC = [DESCRIP]
        FROM    [dbo].[FLEETCDID]
        WHERE   [FLEETID] = @FLEETID
                AND [FLEETID] IS NOT NULL;
        RETURN @FLEETDESC;
    END;
----------------------------------------------------------------------------------------------------------------------------------
--USE [TFW]
GO
