/*******************************
*** Transman for Windows    ***
*** Version 3.20 SQL script ***
***     TMT310B_Patch.sql   ***
***  Changed 01.08.01 MB    ***
*******************************/
CREATE TRIGGER TI_PLANDTL_ORDERID ON PLANDTL FOR Insert AS
BEGIN
if @@rowcount = 0
return
if Update(ORDERID) AND ((SELECT ORDERID FROM INSERTED) IS NOT NULL)
IF (NOT EXISTS
(
SELECT ORDERID FROM ORDERS (NOLOCK)
WHERE ORDERID IN
(SELECT ORDERID FROM INSERTED)
)
)
BEGIN
Declare @IDValue VarChar(30)
Declare @KEYID VarChar(30)
Declare @TABLEValue VarChar(50)
Declare @TRIGGERValue VarChar(50)
Set @IDValue = 'PLANDTL'
Set @KEYID = 'OrderID'
Set @TABLEValue = 'Orders'
Set @TRIGGERValue = 'TI_PLANDTL_ORDERID '
RAISERROR(53123,16,1,@IDValue,@KEYID,@KEYID,@TABLEValue,@TRIGGERValue)
RETURN

END
END
GO
