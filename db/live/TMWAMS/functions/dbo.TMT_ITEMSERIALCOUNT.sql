----------------------------------
---  TMT AMS from TMWSYSTEMS
---  Created 10/05/2015 RR PTS:80534 New Function to get item serial count.
---------------------------------
CREATE FUNCTION [dbo].[TMT_ITEMSERIALCOUNT] ( @ITEMID [INTEGER] )
RETURNS [INTEGER]
AS
BEGIN
DECLARE @ITEMSERIALCOUNT [VARCHAR](24);
SELECT  @ITEMSERIALCOUNT = COUNT(*)
FROM    [dbo].[ITEMSERIAL]
WHERE   [ITEMID] = @ITEMID AND SERIALSTATUS='INVENTORY'
RETURN @ITEMSERIALCOUNT;
END;
----------------------------------------------------------------------------------------------------------------------------------
GO
