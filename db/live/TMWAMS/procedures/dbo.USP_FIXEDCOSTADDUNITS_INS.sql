----------------------------------
---       TRANSMAN/SQL
---  CREATED 04/27/2015 RR PTS 88671 - Creates Fixed Cost Records
---------------------------------
CREATE PROCEDURE [dbo].[USP_FIXEDCOSTADDUNITS_INS]
    @FIXEDCOSTID [INTEGER] OUTPUT ,
    @FIXEDCOSTMSTID [INTEGER] ,
    @UNITID [INTEGER] ,
    @FIXEDCOST [CHAR](12) = NULL ,
    @CHGDATE [DATETIME] = NULL ,
    @CHGAMT [NUMERIC](19, 4) = NULL ,
    @CHGAMTUOM [CHAR](12) = NULL ,
    @CURRENCYUOM_ID [INTEGER] = NULL
AS -- DECLARE @FIXEDCOSTID [INTEGER] exec [dbo].[USP_FIXEDCOSTADDUNITS_INS] @FIXEDCOSTID OUTPUT, 2, 83
    BEGIN
        DECLARE @BLANK [CHAR](1);
        DECLARE @BYDATEINSRV [CHAR](1);
        DECLARE @CHGAMTBASE [CHAR](1);
        DECLARE @NUMOFPERIODS [INTEGER];
        DECLARE @ENDDATE [DATETIME];
        DECLARE @POSTEDYR [INTEGER];
        DECLARE @POSTEDPER [INTEGER];
        DECLARE @i [INTEGER];
        SET @BLANK = CHAR(32);
        SET @FIXEDCOST = ( SELECT   FIXEDCOST
                           FROM     [dbo].[FIXEDCOSTMST]
                           WHERE    FIXEDCSTMSTID = @FIXEDCOSTMSTID
                         );
        SET @CHGAMTUOM = ( SELECT   CHGAMTUOM
                           FROM     [dbo].[FIXEDCOSTMST]
                           WHERE    FIXEDCSTMSTID = @FIXEDCOSTMSTID
                         );
        SET @BYDATEINSRV = ( SELECT BYDATEINSRV
                             FROM   [dbo].[FIXEDCOSTMST]
                             WHERE  FIXEDCSTMSTID = @FIXEDCOSTMSTID
                           );
        SET @CHGAMTBASE = ( SELECT  CHGAMTBASE
                            FROM    [dbo].[FIXEDCOSTMST]
                            WHERE   FIXEDCSTMSTID = @FIXEDCOSTMSTID
                          );
        SET @CHGAMT = ( SELECT  CHGAMT
                        FROM    [dbo].[FIXEDCOSTMST]
                        WHERE   FIXEDCSTMSTID = @FIXEDCOSTMSTID
                      );
        SET @NUMOFPERIODS = ( SELECT    NUMOFPERIODS
                              FROM      [dbo].[FIXEDCOSTMST]
                              WHERE     FIXEDCSTMSTID = @FIXEDCOSTMSTID
                            );
        SET @CURRENCYUOM_ID = ( SELECT  CURRENCYUOM_ID
                                FROM    [dbo].[FIXEDCOSTMST]
                                WHERE   FIXEDCSTMSTID = @FIXEDCOSTMSTID
                              );
        IF ( @BYDATEINSRV = 'Y' )
            BEGIN
                SET @CHGDATE = ( SELECT INSERVICE
                                 FROM   [dbo].[UNITS]
                                 WHERE  UNITID = @UNITID
                               );
            END;
        ELSE
            BEGIN
                SET @CHGDATE = ( SELECT STARTDATE
                                 FROM   [dbo].[FIXEDCOSTMST]
                                 WHERE  FIXEDCSTMSTID = @FIXEDCOSTMSTID
                               );
            END;
        IF ( @CHGAMTBASE = 'T' )
            BEGIN
                SET @CHGAMT = @CHGAMT / @NUMOFPERIODS;
            END;
        SET @ENDDATE = ( SELECT CONVERT(VARCHAR(25), DATEADD(dd,
                                                             -( DAY(DATEADD(mm,
                                                              1, @CHGDATE)) ),
                                                             DATEADD(mm, 1,
                                                              @CHGDATE)), 101)
                       );
        SET @POSTEDYR = NULL;
        SET @POSTEDPER = NULL;
		
        SET @i = 1;
        WHILE ( @i <= @NUMOFPERIODS )
            BEGIN 
                EXEC [dbo].[USP_FIXEDCOST_INS] @FIXEDCOSTID OUTPUT,
                    @FIXEDCOSTMSTID, @UNITID, @FIXEDCOST, @CHGDATE, @CHGAMT,
                    @CHGAMTUOM, @POSTEDYR, @POSTEDPER, @CURRENCYUOM_ID;
                SET @CHGDATE = ( SELECT CONVERT(VARCHAR(25), DATEADD(dd,
                                                              -( DAY(DATEADD(mm,
                                                              1, @CHGDATE))
                                                              - 1 ),
                                                              DATEADD(mm, 1,
                                                              @CHGDATE)), 101)
                               );
                SET @ENDDATE = ( SELECT CONVERT(VARCHAR(25), DATEADD(dd,
                                                              -( DAY(DATEADD(mm,
                                                              1, @CHGDATE)) ),
                                                              DATEADD(mm, 1,
                                                              @CHGDATE)), 101)
                               );
                SET @i = @i + 1;
            END;       
        
    END;
GO
