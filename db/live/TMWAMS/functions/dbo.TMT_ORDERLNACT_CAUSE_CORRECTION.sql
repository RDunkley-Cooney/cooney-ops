----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
---   TMT1230_Script5.sql
---
---  CREATED 3/19/2012 RS (PCR: 8085)
----------------------------------
CREATE FUNCTION [dbo].TMT_ORDERLNACT_CAUSE_CORRECTION
    (
      @codetype VARCHAR(20) ,
      @orderID INT ,
      @section INT ,
      @lineid INT
    )
RETURNS VARCHAR(1000)
AS 
    BEGIN 
        DECLARE @OUT VARCHAR(1000) 
        SELECT  @OUT = COALESCE(@OUT + ', ', '') + RTRIM(CODE)
        FROM    dbo.ORDERLNACT WITH (NOLOCK)
        WHERE   LINEID = @LINEID
                AND CODETYPE = @CODETYPE
                AND SECTION = @SECTION
                AND ORDERID = @ORDERID
        ORDER BY CODE ASC 
        RETURN @OUT  
    END
GO
