----------------------------------  
--- Transman/SQL    
--- VERSION 8.10 SQL SCRIPT 
--- TMT810_Script2.sql 
--- Created 02/15/2006  JA   
----------------------------------
CREATE PROCEDURE [dbo].[SP_ACCTTRANGL_INS]
(
  @DOCID int, 
  @TRANSDATE smalldatetime,
  @TRANSID int,
  @ACCOUNTID char(24),
  @TRAN_TYPE char(1),
  @LINETYPE char(12),
  @SECTION_ID int,
  @LINEID int,
  @CHGCATEG char(12),
  @AMOUNT decimal(15,6),
  @DESCRIP varchar(40)
)
AS
BEGIN
INSERT INTO [dbo].[ACCTTRANGL] WITH (ROWLOCK)
(
  DOCID, 
  TRANSDATE,
  TRANSID,
  ACCOUNTID,
  TRAN_TYPE,
  LINETYPE,
  SECTION_ID,
  LINEID,
  CHGCATEG,
  AMOUNT,
  DESCRIP
) VALUES (
  @DOCID, 
  @TRANSDATE,
  @TRANSID,
  @ACCOUNTID,
  @TRAN_TYPE,
  @LINETYPE,
  @SECTION_ID,
  @LINEID,
  @CHGCATEG,
  @AMOUNT,
  @DESCRIP
)
END --SP_ACCTTRANGL_INS
GO
