-------------------------------------------------------------------------------------------------------------------------------------
-- PROVIDES USP_DIAGCODE_UPD
-- REQUIRES none
-- MINVERSION 18.2

---  TMT AMS from TMWSYSTEMS
--- Changed 07/19/2018 TG WE-213659  - Added the Parameter @HTML
--- Changed 04/26/2017 AS WE-206671  - Renamed the Parameter from @HTML TO @DIAGNOSTIC
--- CREATED 05/21/2015 RR PTS:88673  - Added HTML field Port to .NET for Diag Definitions
------------------------------------------------------------------------------------------------------------------------------------
CREATE PROCEDURE [dbo].[USP_DIAGCODE_UPD]
(
@DIAGID [INTEGER]
, @DESCRIP [CHAR](60)
, @DIAGNOSTIC [VARCHAR](MAX) = NULL
, @HTML [VARCHAR](MAX) = NULL
)
AS
BEGIN
UPDATE  [dbo].[DIAGCODE] WITH ( ROWLOCK )
SET     [DESCRIP] = @DESCRIP
, [DIAGNOSTIC] = @DIAGNOSTIC
, [HTML] = @HTML
WHERE   [DIAGID] = @DIAGID
END
GO
