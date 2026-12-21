----------------------------------
-- PROVIDES TMT_IES_UNIT_EQUIP_TYPE
-- REQUIRES NONE
-- MINVERSION 18.2

--- TMT AMS from TMWSYSTEMS
--- Version 12.20 SQL Script
--- TMT1220_Script7.sql
--- CREATED 09/08/2011 JA
--- CHANGED 06/25/2018 by Jeff Hartley: WE-216647 - Changed hard coded Type parameter from 'EQUIPMENTTYPE' to 'Equipment';
----------------------------------
CREATE FUNCTION [dbo].[Tmt_ies_unit_equip_type](@UNITTYPE [VARCHAR](12))
returns [VARCHAR](12)
AS
BEGIN
DECLARE @ETYPE [VARCHAR](12)
DECLARE @TRACTOR [VARCHAR](12)
DECLARE @TRAILER [VARCHAR](12)
DECLARE @MISC [VARCHAR](12)
DECLARE @XREF [VARCHAR](12)
DECLARE @INTID [INT]

SET @TRACTOR = 'TRACTOR'
SET @TRAILER = 'TRAILER'
SET @MISC = 'MISC'

SELECT @INTID = [integrationid]
FROM   [dbo].[integration]
WHERE  [intname] = 'IESWEB'

IF @UNITTYPE = @TRACTOR
SET @ETYPE = @TRACTOR
ELSE IF @UNITTYPE = @TRAILER
SET @ETYPE = @TRAILER
ELSE
BEGIN
SELECT @XREF = [dbo].[Tmt_integration_xref](@UNITTYPE, '', @INTID, 'Equipment')

IF ( @XREF <> @UNITTYPE )
SET @ETYPE = @XREF
END

IF Isnull(@ETYPE, '') = ''
SET @ETYPE = @MISC

RETURN @ETYPE
END
GO
