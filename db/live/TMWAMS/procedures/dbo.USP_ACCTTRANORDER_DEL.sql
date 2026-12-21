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
CREATE PROCEDURE [dbo].[USP_ACCTTRANORDER_DEL]
(
@ORDERID [INT]
)
AS
BEGIN
DELETE FROM [dbo].[ACCTTRANORDER] WITH (ROWLOCK)
WHERE
[ORDERID] = @ORDERID
END --USP_ACCTTRANORDER_DEL
GO
