----------------------------------
---  TMT AMS from TMWSYSTEMS
---  Created 08/12/2015 RR PTS:88674 New Function for Pick List Definitions.
---------------------------------
CREATE FUNCTION [dbo].[TMT_ITEMDESC] ( @ITEMID [INTEGER] )
RETURNS [VARCHAR](120)
AS
BEGIN
DECLARE @ITEMDESC [VARCHAR](120);
SELECT  @ITEMDESC = [DESCRIP]
FROM    [dbo].[ITEM]
WHERE   [ITEMID] = @ITEMID
AND [ITEMID] IS NOT NULL;
RETURN @ITEMDESC;
END;
----------------------------------------------------------------------------------------------------------------------------------
GO
