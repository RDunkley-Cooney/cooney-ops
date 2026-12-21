----------------------------------
--- TMT AMS from TMWSYSTEMS
---  CHANGED 12/7/2015 MB DT:   -- Create for Loves
---  CHANGED 05/21/2003 MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_INVORDER_UPD]
  (
   @ERRORID [INTEGER] OUTPUT
  ,@ORDERID INT
  ,@INVTYPE CHAR(12)
  ,@PONUM CHAR(12) = NULL
  ,@NAME CHAR(30) = NULL
  ,@PAYMETHOD CHAR(12) = NULL
  ,@OBJID INT = NULL
  ,@BILLNAME [VARCHAR](35) = NULL
  ,@BILLADDRESS1 [VARCHAR](35) = NULL
  ,@BILLADDRESS2 [VARCHAR](35) = NULL
  ,@BILLCITY [VARCHAR](20) = NULL
  ,@BILLSTATE [VARCHAR](12) = NULL
  ,@BILLZIP [VARCHAR](16) = NULL
  ,@PRICETBLID [INTEGER] = NULL
  ,@OLD_MODIFIED SMALLDATETIME = NULL
  )
AS
  BEGIN
    DECLARE @BLANK [CHAR](1)
    SET NOCOUNT ON
    SET @BLANK = CHAR(32)



    IF ISNULL(@ORDERID, -1) > 0
      OR ISNULL(@ORDERID, -1) = -1
      BEGIN
        IF ( SELECT COUNT(1)
              FROM [dbo].[ORDERS] WITH ( NOLOCK )
              WHERE [ORDERID] = @ORDERID
           ) = 0
          BEGIN
            SELECT @ERRORID = 539  --'Invalid ORDERID '
          END
      END
    ELSE
      BEGIN

        IF ISNULL(@OBJID, -1) <= 0
          BEGIN
            EXECUTE [dbo].[SP_NEXT_GEN_OBJID] 1, @OBJID OUTPUT
          END

        SET NOCOUNT OFF

        IF ( ISNULL(@OLD_MODIFIED, @BLANK) <> @BLANK )
          BEGIN
            UPDATE [dbo].[INVORDER] WITH ( ROWLOCK )
              SET ORDERID = @ORDERID
              ,   INVTYPE = @INVTYPE
              ,   PONUM = @PONUM
              ,   [NAME] = @NAME
              ,   PAYMETHOD = @PAYMETHOD
              ,   OBJID = @OBJID
              WHERE INVORDER.ORDERID = @ORDERID
                AND INVORDER.MODIFIED = @OLD_MODIFIED
          END
        ELSE
          BEGIN
            UPDATE [dbo].[INVORDER] WITH ( ROWLOCK )
              SET ORDERID = @ORDERID
              ,   INVTYPE = @INVTYPE
              ,   PONUM = @PONUM
              ,   [NAME] = @NAME
              ,   PAYMETHOD = @PAYMETHOD
              ,   OBJID = @OBJID
              WHERE INVORDER.ORDERID = @ORDERID
          END
	    
      END
  END
GO
