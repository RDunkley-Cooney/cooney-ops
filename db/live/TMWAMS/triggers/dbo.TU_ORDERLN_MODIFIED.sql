----------------------------------
--- TMT AMS from TMWSYSTEMS
---  Changed 01/14/2016 SKK Change so if a Modified date is passed in, it is used
---  Changed PTS 88782 3/28/2015 V15.20 - RA Allow ModifiedBy to be passed in
---  CHANGED 9/30/2011  MB PCR: 7473
---  CHANGED 09/21/2010 MB
---  CHANGED 02/20/2009 MB
---  CHANGED 05/16/2007 MB
---  CHANGED 12/12/2006 MB
---  CHANGED 09/29/2006 MB
---  CHANGED 06/28/2001 MB
----------------------------------
CREATE   TRIGGER [dbo].[TU_ORDERLN_MODIFIED] ON [dbo].[ORDERLN]
  FOR UPDATE
AS
  BEGIN
    DECLARE @BLANK [CHAR](1);
    SET @BLANK = CHAR(32);
        

    UPDATE  [dbo].[ORDERLN]
    SET     [MODIFIED] = CASE NULLIF(I.[MODIFIED], @BLANK)
                           WHEN NULL THEN CAST (GETDATE() AS [SMALLDATETIME])
                           ELSE I.[MODIFIED]
                         END, [MODIFIEDBY] = CASE NULLIF(I.[MODIFIEDBY], @BLANK)
                                               WHEN NULL THEN SUSER_SNAME()
                                               ELSE I.[MODIFIEDBY]
                                             END
    FROM    [dbo].[ORDERLN] A
    INNER JOIN INSERTED I
            ON (A.[ORDERID] = I.[ORDERID]
                AND A.[SECTION] = I.[SECTION]
                AND A.[LINEID] = I.[LINEID]);
        
  END;
GO
