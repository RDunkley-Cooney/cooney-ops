-------------------------------
---  TRANSMAN FOR WINDOWS   ---
---  VERSION 3.21 SQL SCRIPT---
---  TMT400_STOREDPROCS.SQL ---
---   CHANGED 06/15/2001 MB ---
-------------------------------
CREATE PROCEDURE [dbo].[SP_ACCTDISB_DEL]
(
@RULEID int
)
AS

DELETE FROM [dbo].[ACCTDISB] WITH (ROWLOCK)
WHERE ACCTDISB.RULEID = @RULEID
GO
