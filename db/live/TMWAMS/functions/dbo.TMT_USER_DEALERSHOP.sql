--select DEALERID,SHOPID,SHOP_ID FROM dbo.TMT_USER_DEALERSHOP(4,NULL)
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 04/18/2014 BGP MI (PCR 9500) removed a redundant join
--- CREATED 11/27/2013 BGP
----------------------------------
CREATE FUNCTION [dbo].[TMT_USER_DEALERSHOP]
    (
      @USERSID INT ,
      @EFFECTIVEDATE DATETIME = NULL
    )
RETURNS @FILTEREDSHOPS TABLE
    (
      DEALERID INT ,
      SHOPID VARCHAR(12) ,
      SHOP_ID INT
    )
AS 
    BEGIN

--DETERMINE WHICH MODE DATABASE IS IN
        DECLARE @MODE VARCHAR(25)

        SET @MODE = COALESCE(( SELECT   dbo.TMT_GBL_ED(GLBVALUE)
                               FROM     GLOBALS
                               WHERE    dbo.TMT_GBL_ED(GLBKEY) = 'OPMODE'
                             ), 'FLEET SERVICES')
                             
--IF MODE ISN'T DEALER, DO NOT DO ANYTHING
        IF @MODE = 'DEALER' 
            BEGIN

--USE CURRENTDATE IF NONE SUPPLIED
                SET @EFFECTIVEDATE = COALESCE(@EFFECTIVEDATE, GETDATE())

--GET DEALERS AND SHOPS FOR THIS USER
                INSERT  INTO @FILTEREDSHOPS
                        ( DEALERID ,
                          SHOPID ,
                          SHOP_ID
                        )
                        SELECT  D.DEALERID ,
                                S.SHOPID ,
                                S.SHOP_ID
                        FROM (SELECT CAST([TYPEVALUE] AS INT) 'DEALERID' 
							      FROM    [USERSTYPE] (NOLOCK)
									WHERE   [USERSID] = @USERSID
									AND [TABLENAME] = 'DEALER') D
                                INNER JOIN DBO.DEALERSHOP DS ( NOLOCK ) ON DS.DEALERID = D.DEALERID
                                INNER JOIN DBO.SHOP S ( NOLOCK ) ON S.SHOP_ID = DS.SHOP_ID
                        WHERE   DS.STARTDATE <= @EFFECTIVEDATE
                                AND COALESCE(DS.ENDDATE, @EFFECTIVEDATE) >= @EFFECTIVEDATE
            END
        RETURN
    END
GO
