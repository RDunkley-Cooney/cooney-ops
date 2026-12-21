----------------------------------
--- TMT AMS from TMWSYSTEMS
---  VERSION 11.30.00 SQL SCRIPT
---  TMT1120_Script2.sql
--- CHANGED 11/07/2008 MB
--- CHANGED 12/07/2006 MB
--- CHANGED 05/13/2002-1 MB
----------------------------------
CREATE PROCEDURE [dbo].[SP_RMVITEMINV]
@ITEMID         [INTEGER],
@BINID          [VARCHAR](12) = NULL,
@RMVQTY         [NUMERIC](15, 6)
AS
BEGIN
EXEC [dbo].[USP_RMVITEMINV] @ITEMID,
@BINID,
@RMVQTY
END
GO
