----------------------------------
---  TMT AMS from TMWSYSTEMS
--- CHANGED 02/11/2015  SK: DISABLE INTERCOMPANY 300 on 900 (SUNRISE)
--- CHANGED 6/25/2012  JL PCR: 8161
--- ARA Sunrise Changes 3/15/2012
--- CREATED 09/08/2011 JA
----------------------------------
CREATE PROCEDURE [dbo].[USP_ACCTTRANGL_COMPANY_CREATE]
    (
      @ERROR_CODE [INT] OUTPUT ,
      @ACCTTRANORDER_COMPANYID [INT] ,
      @DOCID [INT] ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS 
    BEGIN
        DECLARE @ACCTTRANGL_COMPANYID [INT]
        DECLARE @CODEKEY [VARCHAR](12)
        DECLARE @SHOPDIVISION [VARCHAR](12)
        DECLARE @SHOPACCTCOMPANY [VARCHAR](12)
        DECLARE @UNITDIVISION [VARCHAR](12)
        DECLARE @UNITACCTCOMPANY [VARCHAR](12)
        DECLARE @TRANCOMPANY [VARCHAR](12)
        DECLARE @ORDERTYPE [VARCHAR](12)

        DECLARE @ACCTTRANGLID [INT]
        DECLARE @ACCOUNTID [VARCHAR](24)
        DECLARE @ACCOUNTSTRUCT [VARCHAR](75)
        DECLARE @TRAN_TYPE [CHAR](1)
        DECLARE @AMOUNT [DECIMAL](15, 6)
        DECLARE @CURRID [INT]
        DECLARE @LASTID [INT]

        DECLARE @GLBVALUE CHAR(1)
        DECLARE @ICFLAG [SMALLINT]
        DECLARE @USEICACCT [SMALLINT]
        DECLARE @SHOP_ICACCT [VARCHAR](24)
        DECLARE @UNIT_ICACCT [VARCHAR](24)
        DECLARE @POSTACCOUNT [VARCHAR](24)

        DECLARE @GL_SOURCE_TBL TABLE
            (
              [TEMPID] [INT] IDENTITY(1, 1)
                             NOT NULL ,
              [ACCTTRANGLID] [INT] NULL ,
              [ACCOUNTID] [VARCHAR](24) NULL ,
              [ACCOUNTSTRUCT] [VARCHAR](75) NULL ,
              [TRAN_TYPE] [CHAR](1) NULL ,
              [AMOUNT] [DECIMAL](15, 6) NULL
            )

        DECLARE @GL_MULTI_TBL TABLE
            (
              [TEMPID] [INT] IDENTITY(1, 1)
                             NOT NULL ,
              [ACCTCOMPANY] [VARCHAR](12) NULL ,
              [ACCTTRANGLID] [INT] NULL ,
              [ACCOUNTID] [VARCHAR](24) NULL ,
              [ACCOUNTSTRUCT] [VARCHAR](75) NULL ,
              [TRAN_TYPE] [CHAR](1) NULL ,
              [AMOUNT] [DECIMAL](15, 6) NULL
            )

--PRINT '>> USP_ACCTTRANGL_COMPANY_CREATE '

        SET @ERROR_CODE = 0
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)
        SET @ICFLAG = 0
        SET @USEICACCT = 0

--check for inter-company billing
        SELECT  @GLBVALUE = [dbo].[TMT_GLOBALS_GLBVALUE]('C', 'TMT',
                                                         'ICBILLING')
        IF @GLBVALUE = 'Y' 
            SET @ICFLAG = 1

        SELECT  @ORDERTYPE = [ORDERTYPE]
        FROM    [dbo].[ACCTTRANORDER]
        WHERE   [DOCID] = @DOCID


        SELECT  @CODEKEY = [CODEKEY] ,
                @SHOPDIVISION = [SHOPDIVISION] ,
                @SHOPACCTCOMPANY = [SHOPACCTCOMPANY] ,
                @UNITDIVISION = [UNITDIVISION] ,
                @UNITACCTCOMPANY = [UNITACCTCOMPANY]
        FROM    [dbo].[ACCTTRANORDER_COMPANY]
        WHERE   [ACCTTRANORDER_COMPANYID] = @ACCTTRANORDER_COMPANYID


        SET @TRANCOMPANY = @SHOPACCTCOMPANY

        IF @ICFLAG = 1 
            BEGIN
--only certain order types require i/c transactions
                IF ( @ORDERTYPE IN ( 'REPAIR', 'FUEL TICKET' ) ) 
                    BEGIN
                        IF ( ISNULL(@SHOPACCTCOMPANY, '') <> '' )
                            AND ( ISNULL(@UNITACCTCOMPANY, '') <> '' ) 
                            BEGIN
                                IF @SHOPACCTCOMPANY <> @UNITACCTCOMPANY 
                                BEGIN
                                    SET @USEICACCT = 1
										
                                    IF EXISTS (SELECT *
										FROM [dbo].[INTEGRATION_XREF] 
										WHERE 
										[TYPE]='INTERCMPEXCL' 
										AND [dbo].[TMT_TRIM]([TMTVALUE])=@SHOPDIVISION
										AND [dbo].[TMT_TRIM]([EXTVALUE])=@UNITDIVISION)
										BEGIN
											RETURN 0
										END
								END
                                ELSE 
                                    RETURN 0
--divs are diff, use ic accts
                                IF @USEICACCT = 1 
                                    BEGIN
                                        SELECT  @SHOP_ICACCT = ACT.[ACCOUNTID]
                                        FROM    [dbo].[GRPCODES] GRP
                                                JOIN [dbo].[ACCOUNTS] ACT ON ACT.[ACCTTYPE] = GRP.[CODE1]
                                        WHERE   [CODEKEY] = 'DIVISION'
                                                AND GRP.[CODE] = @SHOPDIVISION

                                        SELECT  @UNIT_ICACCT = ACT.[ACCOUNTID]
                                        FROM    [dbo].[GRPCODES] GRP
                                                JOIN [dbo].[ACCOUNTS] ACT ON ACT.[ACCTTYPE] = GRP.[CODE1]
                                        WHERE   [CODEKEY] = 'DIVISION'
                                                AND GRP.[CODE] = @UNITDIVISION

--must have accts. for both
                                        IF ( ISNULL(@SHOP_ICACCT, '') = '' )
                                            OR ( ISNULL(@UNIT_ICACCT, '') = '' ) 
                                            RETURN 0
--   SET @USEICACCT = 0
                                    END --useicacct
                            END --different companies
                    END --ordertypes
                ELSE 
                    RETURN 0
            END --icflag

--get source trans.
        INSERT  INTO @GL_SOURCE_TBL
                ( [ACCTTRANGLID] ,
                  [ACCOUNTID] ,
                  [ACCOUNTSTRUCT] ,
                  [TRAN_TYPE] ,
                  [AMOUNT]
                )
                SELECT  [ACCTTRANGLID] ,
                        [ACCOUNTID] ,
                        [ACCOUNTSTRUCT] ,
                        [TRAN_TYPE] ,
                        [AMOUNT]
                FROM    [dbo].[ACCTTRANGL]
                WHERE   [DOCID] = @DOCID
                ORDER BY [ACCTTRANGLID]

        SET @CURRID = 1
        SELECT  @LASTID = ISNULL(MAX([TEMPID]), 0) + 1
        FROM    @GL_SOURCE_TBL

--get data for processing
        WHILE @CURRID < @LASTID 
            BEGIN
                SELECT  @ACCTTRANGLID = [ACCTTRANGLID] ,
                        @ACCOUNTID = [ACCOUNTID] ,
                        @POSTACCOUNT = [ACCOUNTID] ,
                        @ACCOUNTSTRUCT = [ACCOUNTSTRUCT] ,
                        @TRAN_TYPE = [TRAN_TYPE] ,
                        @AMOUNT = [AMOUNT]
                FROM    @GL_SOURCE_TBL
                WHERE   [TEMPID] = @CURRID

--use inter-company accounts
                IF @USEICACCT = 1 
                    BEGIN
                        SET @TRANCOMPANY = @SHOPACCTCOMPANY
                        IF @TRAN_TYPE = 'D' 
                            BEGIN
                                SET @POSTACCOUNT = @SHOP_ICACCT
                            END
                    END --icacct

--insert into multi table
                INSERT  INTO @GL_MULTI_TBL
                        ( [ACCTTRANGLID] ,
                          [ACCTCOMPANY] ,
                          [ACCOUNTID] ,
                          [ACCOUNTSTRUCT] ,
                          [TRAN_TYPE] ,
                          [AMOUNT]
                        )
                VALUES  ( @ACCTTRANGLID ,
                          @TRANCOMPANY ,
                          @POSTACCOUNT ,
                          @ACCOUNTSTRUCT ,
                          @TRAN_TYPE ,
                          @AMOUNT
                        )

--use inter-company accounts
--insert second set of transactions
                SET @POSTACCOUNT = @ACCOUNTID


                IF @USEICACCT = 1 
                    BEGIN
--select @UNITACCTCOMPANY, @TRANCOMPANY
                        SET @TRANCOMPANY = @UNITACCTCOMPANY
                        IF @TRAN_TYPE = 'C' 
                            BEGIN
                                SET @POSTACCOUNT = @UNIT_ICACCT
                            END

--insert into multi table
                        INSERT  INTO @GL_MULTI_TBL
                                ( [ACCTTRANGLID] ,
                                  [ACCTCOMPANY] ,
                                  [ACCOUNTID] ,
                                  [ACCOUNTSTRUCT] ,
                                  [TRAN_TYPE] ,
                                  [AMOUNT]
                                )
                        VALUES  ( @ACCTTRANGLID ,
                                  @TRANCOMPANY ,
                                  @POSTACCOUNT ,
                                  @ACCOUNTSTRUCT ,
                                  @TRAN_TYPE ,
                                  @AMOUNT
                                )
                    END --use ic acct

                SET @CURRID = @CURRID + 1
            END --while

--delete all existing lines for the order
        EXEC [dbo].[USP_ACCTTRANGL_COMPANY_DEL] @ERROR_CODE OUTPUT,
            @ACCTTRANORDER_COMPANYID, NULL



        SET @CURRID = 1
        SELECT  @LASTID = ISNULL(MAX([TEMPID]), 0) + 1
        FROM    @GL_MULTI_TBL

--write lines to table
        WHILE @CURRID < @LASTID 
            BEGIN
                SELECT  @ACCTTRANGLID = [ACCTTRANGLID] ,
                        @TRANCOMPANY = [ACCTCOMPANY] ,
                        @ACCOUNTID = [ACCOUNTID] ,
                        @ACCOUNTSTRUCT = [ACCOUNTSTRUCT] ,
                        @TRAN_TYPE = [TRAN_TYPE] ,
                        @AMOUNT = [AMOUNT]
                FROM    @GL_MULTI_TBL
                WHERE   [TEMPID] = @CURRID

--IF (SELECT COUNT(1) FROM ACCTTRANGL_COMPANY WHERE ACCTTRANGLID = @ACCTTRANGLID)= -> 3/15/12
--BEGIN
                EXEC [dbo].[USP_ACCTTRANGL_COMPANY_INS] @ERROR_CODE OUTPUT,
                    @ACCTTRANGL_COMPANYID OUTPUT, @ACCTTRANORDER_COMPANYID,
                    @DOCID, @CODEKEY, @TRANCOMPANY, --@CODE,
                    @ACCTTRANGLID, @ACCOUNTID, @ACCOUNTSTRUCT, @TRAN_TYPE,
                    @AMOUNT, @MODIFIEDBY

--END


                SET @CURRID = @CURRID + 1
            END --while write lines

        IF @USEICACCT = 1 
            UPDATE  [dbo].[ACCTTRANORDER_COMPANY]
            SET     [MULTICOMPORDER] = 'Y'
            WHERE   [ACCTTRANORDER_COMPANYID] = @ACCTTRANORDER_COMPANYID

    END
GO
