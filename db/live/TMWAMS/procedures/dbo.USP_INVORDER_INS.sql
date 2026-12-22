----------------------------------
--- TMT AMS from TMWSYSTEMS
---  CHANGED 12/7/2015 MB DT:   -- Create for Loves
---  CHANGED 05/21/2003 MB
-------------------------------
CREATE PROCEDURE [dbo].[USP_INVORDER_INS]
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
  ,@MODIFIEDBY [VARCHAR](40) = NULL
  )
AS
  BEGIN
    DECLARE @MODIFIED DATETIME
    SET @MODIFIED = GETDATE()

    SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())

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
        INSERT INTO [dbo].[INVORDER]
            ( [ORDERID]
            ,[INVTYPE]
            ,[PONUM]
            ,[NAME]
            ,[PAYMETHOD]
            ,[OBJID]
            ,[OBJTYPE]
            ,[MODIFIED]
            ,[MODIFIEDBY]
            ,[BILLNAME]
            ,[BILLADDRESS1]
            ,[BILLADDRESS2]
            ,[BILLCITY]
            ,[BILLSTATE]
            ,[BILLZIP]
            ,[PRICETBLID]
		    )
          VALUES
            ( @ORDERID
            ,@INVTYPE
            ,@PONUM
            ,@NAME
            ,@PAYMETHOD
            ,@OBJID
            ,1500  -- OBJTYPE - smallint
            ,@MODIFIED
            ,@MODIFIEDBY
            ,@BILLNAME
            ,@BILLADDRESS1
            ,@BILLADDRESS2
            ,@BILLCITY
            ,@BILLSTATE
            ,@BILLZIP
            ,@PRICETBLID 
		    )
      END

  END
GO
