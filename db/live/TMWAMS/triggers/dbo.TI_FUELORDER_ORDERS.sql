/*******************************
*** Transman for Windows    ***
*** Version 3.00 SQL script ***
***    TMT310A_Patch.sql    ***
***  Changed 12.07.00-1 MB  ***
*******************************/
CREATE TRIGGER TI_FUELORDER_ORDERS on FUELORDER for INSERT AS
if @@rowcount = 0
return

if Update(orderid)
IF (NOT EXISTS
(
SELECT ORDERID FROM ORDERS
WHERE ORDERID IN
(SELECT ORDERID FROM INSERTED)
)
)
BEGIN
RAISERROR(51001,16,1)
RETURN
END
GO
