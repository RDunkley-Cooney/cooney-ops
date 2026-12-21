----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
---   TMT1230_Script5.sql

-- Description:	Employee Work Card
--- CREATED 01/20/2012  RS PCR:7993
----------------------------------
CREATE FUNCTION [dbo].[TMT_TIME_IN_100_TO_60]
    (
      @INHUNDREDS NUMERIC(15, 2)
    )
RETURNS NUMERIC(15, 2)
AS 
    BEGIN
        RETURN  (((@INHUNDREDS - CAST(@INHUNDREDS AS INT))*100)*.60)/100 + CAST(@INHUNDREDS AS INT)
    END
GO
