----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 11.50.00 SQL SCRIPT
---    TMT1150_Script2.sql
--- Created 02/03/2011  JA
--- AccountStruct_Procedures.sql
--- VERSION 6.00 SQL SCRIPT
--- TMT600_Build7.sql
--- CHANGED 09/17/2003  JA
----------------------------------
CREATE PROCEDURE [dbo].[USP_ACCTTRANGL_DEL]
(
@DOCID [INT],
@TRANSID [INT],
@ACCOUNTID [CHAR](24)
)
AS
BEGIN

DELETE FROM [dbo].[ACCTTRANGL] WITH (ROWLOCK)
WHERE
[DOCID]     = @DOCID and
[TRANSID]   = @TRANSID and
[ACCOUNTID] = @ACCOUNTID
END --USP_ACCTTRANGL_DEL
GO
