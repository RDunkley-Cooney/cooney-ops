----------------------------------
--- TMT AMS from TMWSYSTEMS
---  CHANGED 05/15/2015 SK  PTS 90635 Added DW_TIMESTAMP to return
---  CHANGED 03/21/2014 CTR PCR 9500
---  CREATED 04/22/2013  
---------------------------------
CREATE PROCEDURE [dbo].[USP_UNITS_NEXT_UNIT_GET]
       (
        @ERRORID [INTEGER] OUTPUT
       ,@ROWNUM [INTEGER] OUTPUT
       ,@UNITID [INTEGER] OUTPUT
       ,@UNITCOUNT [INTEGER] OUTPUT
       ,@UNITNUMBER [VARCHAR](24) = NULL
       ,@GOFORWARD [CHAR](1) = NULL
       ,@ALLOWREPORTSONLY [CHAR](1) = NULL
       ,@ALLOWINACTIVE [CHAR](1) = NULL       
       )
AS 
       BEGIN

             DECLARE @NO [CHAR](1)
             DECLARE @YES [CHAR](1)
             DECLARE @BLANK [CHAR](1)    

             DECLARE @UNITTABLE TABLE
                     (
                      [ROWNUM] [INTEGER] IDENTITY(1, 1)
                     ,[UNITID] [INT] NOT NULL
                     ,PRIMARY KEY ( [ROWNUM] )
                     )

             SET @ERRORID = 0
             SET @BLANK = CHAR(32)
             SET @YES = CHAR(89)
             SET @NO = CHAR(78)
             SET @ROWNUM = ISNULL(@ROWNUM, -1)
             SET @UNITCOUNT = 0
             SET @UNITID = ISNULL(@UNITID, -1)
             SET @UNITNUMBER = ISNULL(@UNITNUMBER, @BLANK)
             SET @GOFORWARD = UPPER(ISNULL(@GOFORWARD, @YES))
             SET @ALLOWREPORTSONLY = UPPER(ISNULL(@ALLOWREPORTSONLY, @YES))
             SET @ALLOWINACTIVE = UPPER(ISNULL(@ALLOWINACTIVE, @NO))

        -- STORE UNITS WITH ROWNUM
             INSERT INTO @UNITTABLE
                    ( 
                     [UNITID]
                    )
                    SELECT  [UNITID]
                    FROM    [dbo].[UNITS] WITH ( NOLOCK )
                    WHERE   ( @ALLOWINACTIVE = @YES
                              OR [STATUS] <> 'INACTIVE'
                            )
                            AND ( @ALLOWREPORTSONLY = @YES
                                  OR [STATUS] <> 'REPORTS ONLY'
                                )
                            AND ACTIVECODE = 'Y'
                    ORDER BY [UNITNUMBER]

        -- SET TOTAL UNIT COUNT FOR OUTPUT
             SELECT @UNITCOUNT = COUNT([ROWNUM])
             FROM   @UNITTABLE

		-- LOOKUP UNITID FROM UNITNUMBER (IF PASSED) - NOTE: OK THAT IT GRABS THE FIRST UNITNUMBER, AS THIS IS ONLY FOR NAVIGATION SEARCH (NEXT BUTTON FOR SECOND UNITNUMBER, ETC.)
             IF ( @UNITID <= 0
                  AND @UNITNUMBER <> @BLANK
                ) 
                BEGIN
                      SELECT  @UNITID = [UNITID]
                      FROM    [dbo].[UNITS] WITH ( NOLOCK )
                      WHERE   [UNITNUMBER] = @UNITNUMBER
                              AND ( @ALLOWINACTIVE = @YES
                                    OR [STATUS] <> 'INACTIVE'
                                  )
                              AND ( @ALLOWREPORTSONLY = @YES
                                    OR [STATUS] <> 'REPORTS ONLY'
                                  )
							  AND ACTIVECODE = 'Y'
                      ORDER BY [UNITNUMBER]
                END

        -- ENSURE BOTH UNITID AND ROWNUM ARE POPULATED (SINCE EITHER MAY BE PASSED INTERCHANGEABLY)
             IF ( @UNITID <= 0 ) 
                BEGIN
				-- GET NEXT ROW NUMBER
                      IF ( @GOFORWARD = @YES ) 
                         BEGIN   
                               SET @ROWNUM = @ROWNUM + 1
                               IF ( @ROWNUM > @UNITCOUNT
                                    OR @ROWNUM < 1
                                  ) -- IF AT END
                                  BEGIN
                                        SET @ROWNUM = 1 -- GO TO FIRST UNIT
                                  END
                         END
                      ELSE 
                         BEGIN
                               SET @ROWNUM = @ROWNUM - 1 
                               IF ( @ROWNUM < 1 ) -- IF AT BEGINNING
                                  BEGIN
                                        SET @ROWNUM = @UNITCOUNT -- GO TO LAST UNIT
                                  END
                         END

				-- GET UNITID ASSOCIATED WITH REQUESTED ROWNUM
                      SELECT  @UNITID = [UNITID]
                      FROM    @UNITTABLE
                      WHERE   [ROWNUM] = @ROWNUM
                END
             ELSE 
                BEGIN
                      SELECT  @ROWNUM = [ROWNUM]
                      FROM    @UNITTABLE
                      WHERE   [UNITID] = @UNITID
                END

        -- SELECT SINGLE ROW FOR RESULT SET
             SELECT @ROWNUM AS [ROWNUM]
                   ,[UNITID]
                   ,[UNITNUMBER]
                   ,@UNITCOUNT AS [ITEMCOUNT]
                   ,[DESCRIP]
                   ,[FLEETID]
                   ,[DOMICILE]
                   ,[COSTCTCODE]
                   ,[DEPTCODE]
                   ,[ACTIVCODE]
                   ,[DIVISIONCD]
                   ,[GROUPSID]
                   ,[ISTIRE]
                   ,[STATUS]
                   ,[TYPE]
                   ,[MAKE]
                   ,[MODEL]
                   ,[MODELYEAR]
                   ,[LICENSE]
                   ,[MFGPARTID]
                   ,[SERIALNO]
                   ,[TITLE]
                   ,[ENGINE]
                   ,[CAPACITY]
                   ,[WHEELBASE]
                   ,[PRESSURE]
                   ,[INSERVICE]
                   ,[WARRLIFE1]
                   ,[WARRLIFE2]
                   ,[WARRLIFE3]
                   ,[METERDEF1]
                   ,[METERDEF2]
                   ,[METERDEF3]
                   ,[PARENTMTR]
                   ,[PURCHFROM]
                   ,[PURCHPRICE]
                   ,[PURCHUOM]
                   ,[DEPRBASE]
                   ,[MONTHDEPR]
                   ,[YEARDEPR]
                   ,[TOTALDEPR]
                   ,[ACTIVECODE]
                   ,[OBJTYPE]
                   ,[OBJID]
                   ,[MODIFIED]
                   ,[MODIFIEDBY]
                   ,[DEPPERIOD]
                   ,[VENDOR]
                   ,[COMPANYUNIT]
                   ,[PHYLOCATION]
                   ,[PHYSHOPLOCATION]
                   ,[LOANERUNIT]
                   ,[UNITUSERFLD1]
                   ,[UNITUSERFLD2]
                   ,[UNITUSERFLD3]
                   ,[UNITUSERFLD4]
                   ,[ASSETNUM]
                   ,[UNITWEIGHT]
                   ,[PARKFACILITY]
                   ,[PARKFACILITYNAME]
                   ,[PARKSLOT]
                   ,[COLOR]
                   ,[SALVAGEVALUE]
                   ,[EMPDRVID]
                   ,[UNITUSERFLD5]
                   ,[UNITUSERFLD6]
                   ,[UNITUSERFLD7]
                   ,[UNITUSERFLD8]
                   ,[PRICETBLID]
                   ,[COMPANYID]
                   ,[CUSTID]
                   ,[PARTID]
                   ,[STATE]
                   ,[CREATEDON]
                   ,[CREATEDBY]
                   ,[UNITPREFIX]
                   ,[DED_UNITNUMBER]
                   ,[REPAIRLIMIT]
                   ,[WARRANTYINSERVICE]
                   ,[TIRECONFIG_TMTCODEID]
                   ,[TERMINATED]
                   ,[DW_TIMESTAMP]
             FROM   [dbo].[UNITS] WITH ( NOLOCK )
             WHERE  [UNITID] = @UNITID
                    AND ( @ALLOWINACTIVE = @YES
                          OR [STATUS] <> 'INACTIVE'
                        )
                    AND ( @ALLOWREPORTSONLY = @YES
                          OR [STATUS] <> 'REPORTS ONLY'
                        )
                    AND ACTIVECODE = 'Y'
             ORDER BY [UNITID]
       END
GO
