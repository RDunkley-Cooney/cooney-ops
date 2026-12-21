----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
---   TMT1230_Script5.sql

-- Description:	Employee Work Card
--- CHANGED 3/28/2012  RS PCR:7993
--- CREATED 03/28/2012  RS PCR:7993
----------------------------------
CREATE FUNCTION [dbo].[TMT_TIME_MINS] ( @MINS INT )
RETURNS VARCHAR(50)
AS 
    BEGIN
        RETURN (CONVERT(VARCHAR,((@MINS)/60)) +':'+RIGHT('0'+CONVERT(VARCHAR,((@MINS))%60),2))

    END
GO
