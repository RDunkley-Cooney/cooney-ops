----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 11.30.00 SQL SCRIPT
--- TMT1130_Script3.sql
---  CHANGED 03312003-1 BD
----------------------------------
CREATE PROCEDURE [dbo].[SP_ORDERLNTME_UPD]
(
@ORDERID            [INTEGER],
@SECTION            [INTEGER],
@LINEID             [INTEGER],
@STARTTIME          [DATETIME],
@ENDTIME            [DATETIME]  = NULL,
@STATUS             [VARCHAR](12),
@EMPTIMEID          [INTEGER],
@MODIFIEDBY         [VARCHAR](40) = NULL
)
AS
BEGIN


EXEC [dbo].[USP_ORDERLNTME_UPD] @ORDERID,
@SECTION,
@LINEID,
@STARTTIME,
@ENDTIME,
@STATUS,
@EMPTIMEID


END
GO
