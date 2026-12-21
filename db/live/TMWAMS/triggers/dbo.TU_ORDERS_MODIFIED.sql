----------------------------------
--- TMT AMS from TMWSYSTEMS
---  CHANGED 10/19/2017 WE-211323 CJB Change reverted changes because the date field was not getting updated
---  Changed 01/14/2016 SKK Change so if a Modified date is passed in, it is used
---  Changed PTS 88782 3/28/2015 V15.20 - RA Allow ModifiedBy to be passed in
---  CHANGED 9/30/2011  MB PCR: 7473
---  CHANGED 09/21/2010 MB
---  CHANGED 05/16/2007 MB
---  CHANGED 05/13/2006 MB
---  CHANGED 06/28/2001 MB
----------------------------------
CREATE TRIGGER [dbo].[TU_ORDERS_MODIFIED]
ON [dbo].[ORDERS]
FOR UPDATE
AS
BEGIN
DECLARE @BLANK [CHAR](1);
SET @BLANK = CHAR(32);

UPDATE [dbo].[ORDERS]
SET [MODIFIED] = CAST(GETDATE() AS [SMALLDATETIME]),
[MODIFIEDBY] = CASE NULLIF(I.[MODIFIEDBY], @BLANK)
WHEN NULL THEN
SUSER_SNAME()
ELSE
I.[MODIFIEDBY]
END
FROM [dbo].[ORDERS] A
INNER JOIN INSERTED I
ON (A.[ORDERID] = I.[ORDERID]);

END;
GO
