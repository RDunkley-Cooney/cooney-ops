----------------------------------
---  TMT AMS from TMWSYSTEMS
--- VERSION 9.50.01 SQL SCRIPT
--- TMT1030_script3.sql
---  CHANGED 12/22/2008 MB
---  CHANGED 03/31/2003-1 BD
----------------------------------
CREATE PROCEDURE [dbo].[SP_ORDERLNTME_INS]
(
@ORDERID            [INTEGER],
@SECTION            [INTEGER],
@LINEID             [INTEGER],
@STARTTIME          [DATETIME],
@ENDTIME            [DATETIME] = NULL,
@STATUS             [VARCHAR](12),
@EMPTIMEID          [INTEGER],
@MODIFIEDBY         [VARCHAR](40) = NULL
)
AS
BEGIN

EXEC [dbo].[USP_ORDERLNTME_INS] @ORDERID,
@SECTION,
@LINEID,
@STARTTIME,
@ENDTIME,
@STATUS,
@EMPTIMEID

END
GO
