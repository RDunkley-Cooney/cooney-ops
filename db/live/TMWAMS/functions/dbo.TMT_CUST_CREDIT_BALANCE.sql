----------------------------------
---       TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
---    TMT900_Script8.sql
---  MODIFIED 03/26/2015 NNP PTS: 88781 - DB PTS: 88661 for .NET Code
---  CREATED  01/26/2007 MB
----------------------------------
CREATE  FUNCTION [dbo].[TMT_CUST_CREDIT_BALANCE] ( @CUSTID [INTEGER] )
RETURNS @CREDIT_BALANCE TABLE
    (
      CUSTID [INTEGER],
      CUSTTOTAL [DECIMAL](15, 2),
      CUSTPAID [DECIMAL](15, 2),
      CUSTBALANCE [DECIMAL](15, 2)
    )
AS 
    BEGIN
        DECLARE @CUSTTOTAL [DECIMAL](15, 2)
        DECLARE @CUSTPAID [DECIMAL](15, 2)
        DECLARE @CUSTBALANCE [DECIMAL](15, 2)
        DECLARE @CREDITBALANCE TABLE
            (
              CUSTTOTAL [DECIMAL](15, 2),
              CUSTPAID [DECIMAL](15, 2),
              CUSTBALANCE [DECIMAL](15, 2)
            )

        SELECT  @CUSTTOTAL = ISNULL(SUM(OL.[LINETOTAL]), 0)
        FROM    [INVORDER] [IO] ( NOLOCK )
                JOIN [ORDERS] O ( NOLOCK ) ON O.[ORDERID] = [IO].[ORDERID]
                JOIN [ORDERLN] OL ( NOLOCK ) ON OL.[ORDERID] = [IO].[ORDERID]
        WHERE   [IO].[INVTYPE] IN ( 'REPAIR', 'DIRECTSALE', 'FUEL TICKET',
                                    'CREDIT' )
                AND O.[ORDERTYPE] = 'INVOICE'
                AND O.[CUSTID] = @CUSTID

        SELECT  @CUSTPAID = ISNULL(SUM(O.AMTPAID), 0)
        FROM    [INVORDER] [IO] ( NOLOCK )
                JOIN [ORDERS] O ( NOLOCK ) ON O.[ORDERID] = [IO].[ORDERID]
        WHERE   [IO].[INVTYPE] IN ( 'REPAIR', 'DIRECTSALE', 'FUEL TICKET',
                                    'CREDIT' )
                AND O.[ORDERTYPE] = 'INVOICE'
                AND O.[CUSTID] = @CUSTID

        SET @CUSTBALANCE = ROUND(@CUSTTOTAL, 2) - ROUND(@CUSTPAID, 2)

        INSERT  INTO @CREDITBALANCE
                ( [CUSTTOTAL],
                  [CUSTPAID],
                  [CUSTBALANCE]
                )
        VALUES  ( @CUSTTOTAL,
                  @CUSTPAID,
                  @CUSTBALANCE 
                )


        INSERT  INTO @CREDIT_BALANCE
                ( [CUSTID],
                  [CUSTTOTAL],
                  [CUSTPAID],
                  [CUSTBALANCE]
                )
                SELECT  @CUSTID AS CUSTID,
                        [CUSTTOTAL],
                        [CUSTPAID],
                        [CUSTBALANCE]
                FROM    @CREDITBALANCE
        RETURN


    END
GO
