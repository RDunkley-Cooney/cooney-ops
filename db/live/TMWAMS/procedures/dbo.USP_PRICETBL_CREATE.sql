----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 02/03/2015 RA PTS 86736 - Added ActiveCode to PRICETBL
--- CHANGED 10/21/2014 RA PTS 83531 - Added support for National Accounts
--- CREATED 08/13/2014 SK PCR 9714 (added INSERTS to PTLINETYPE to match Delphi)
--- CREATED 06/23/2014 BP PCR 9714
--- CREATED 09/17/2014 JMB PCR 9714 (missing VENDOR linetype default)
----------------------------------
CREATE PROCEDURE [dbo].[USP_PRICETBL_CREATE]
    @ERRORID INTEGER OUTPUT ,
    @PRICETBLID INTEGER OUTPUT ,
    @DESCRIP VARCHAR(60) = NULL ,
    @MINHOURS NUMERIC(15, 6) = NULL ,
    @TBLTYPE CHAR(1) = NULL ,
    @FEETYPE CHAR(1) = NULL ,
    @FEEAMOUNT NUMERIC(15, 6) = NULL ,
    @MAXAMOUNT NUMERIC(15, 6) = NULL ,
    @CALCONPART CHAR(1) = NULL ,
    @CALCONLABOR CHAR(1) = NULL ,
    @CALCONSRV CHAR(1) = NULL ,
    @FEEDESC VARCHAR(120) = NULL ,
    @CHGCATEG VARCHAR(12) = NULL ,
    @TAXABLE CHAR(1) = NULL ,
    @MINAMOUNT DECIMAL(18, 0) = NULL ,
    @LABORTIMETYPE CHAR(1) = NULL,
    @ACTIVECODE CHAR(1) = NULL
AS 
    BEGIN
        DECLARE @MODE VARCHAR(10)
        SET @ERRORID = 0
        IF ( @PRICETBLID IS NULL ) 
            BEGIN
                SET @MODE = 'INSERT'
            END
        ELSE 
            BEGIN
                SET @MODE = 'UPDATE'
            END

        IF COALESCE(@CALCONPART, '') NOT IN ( 'Y', 'N' ) 
            BEGIN
                SELECT  @ERRORID = 859 -- MUST BE Y/N
                GOTO THEEXIT
            END

        IF COALESCE(@CALCONLABOR, '') NOT IN ( 'Y', 'N' ) 
            BEGIN
                SELECT  @ERRORID = 860 -- MUST BE Y/N
                GOTO THEEXIT
            END

        IF COALESCE(@CALCONSRV, '') NOT IN ( 'Y', 'N' ) 
            BEGIN
                SELECT  @ERRORID = 861 -- MUST BE Y/N
                GOTO THEEXIT
            END

        IF COALESCE(@TAXABLE, '') NOT IN ( 'Y', 'N' ) 
            BEGIN
                SELECT  @ERRORID = 869 -- MUST BE Y/N
                GOTO THEEXIT
            END

        IF COALESCE(@LABORTIMETYPE, '') NOT IN ( 'A', 'E', 'F', 'S' ) 
            BEGIN
                SELECT  @ERRORID = 862 -- INVALID LABORTIMETYPE
                GOTO THEEXIT
            END

        IF COALESCE(@TBLTYPE, '') NOT IN ( 'I', 'C', 'N' ) 
            BEGIN
                SELECT  @ERRORID = 863 -- INVALID TBLTYPE
                GOTO THEEXIT
            END

        IF @MODE = 'INSERT' 
            BEGIN
                EXEC DBO.SP_NEXT_GEN_PRICETBL_PRICETBLID @STEP = 1,
                    @NEXTID = @PRICETBLID OUTPUT

                INSERT  INTO DBO.PRICETBL
                        ( PRICETBLID ,
                          DESCRIP ,
                          MINHOURS ,
                          TBLTYPE ,
                          FEETYPE ,
                          FEEAMOUNT ,
                          MAXAMOUNT ,
                          CALCONPART ,
                          CALCONLABOR ,
                          CALCONSRV ,
                          FEEDESC ,
                          CHGCATEG ,
                          TAXABLE ,
                          MINAMOUNT ,
                          LABORTIMETYPE,
                          ACTIVECODE
                        )
                        SELECT  @PRICETBLID ,
                                @DESCRIP ,
                                @MINHOURS ,
                                @TBLTYPE ,
                                @FEETYPE ,
                                @FEEAMOUNT ,
                                @MAXAMOUNT ,
                                @CALCONPART ,
                                @CALCONLABOR ,
                                @CALCONSRV ,
                                @FEEDESC ,
                                @CHGCATEG ,
                                @TAXABLE ,
                                @MINAMOUNT ,
                                @LABORTIMETYPE,
                                @ACTIVECODE

                INSERT  INTO [dbo].[PTLINETYPE]
                        ( [PRICETBLID] ,
                          [LINETYPE] ,
                          [COSTBASIS] ,
                          [USEFLAT] ,
                          [FLATMARKUP]
                        )
                VALUES  ( @PRICETBLID ,
                          'PART' ,
                          'ACTUAL COST' ,
                          'Y' ,
                          0.0
                        )
                INSERT  INTO [dbo].[PTLINETYPE]
                        ( [PRICETBLID] ,
                          [LINETYPE] ,
                          [COSTBASIS] ,
                          [USEFLAT] ,
                          [FLATMARKUP]
                        )
                VALUES  ( @PRICETBLID ,
                          'LABOR' ,
                          'ACTUAL COST' ,
                          'Y' ,
                          0.0
                        )
                INSERT  INTO [dbo].[PTLINETYPE]
                        ( [PRICETBLID] ,
                          [LINETYPE] ,
                          [COSTBASIS] ,
                          [USEFLAT] ,
                          [FLATMARKUP]
                        )
                VALUES  ( @PRICETBLID ,
                          'SERVICES' ,
                          'ACTUAL COST' ,
                          'Y' ,
                          0.0
                        )
                INSERT  INTO [dbo].[PTLINETYPE]
                        ( [PRICETBLID] ,
                          [LINETYPE] ,
                          [COSTBASIS] ,
                          [USEFLAT] ,
                          [FLATMARKUP]
                        )
                VALUES  ( @PRICETBLID ,
                          'VENDOR' ,
                          'ACTUAL COST' ,
                          'Y' ,
                          0.0
                        )
                INSERT  INTO [dbo].[PTLINETYPE]
                        ( [PRICETBLID] ,
                          [LINETYPE] ,
                          [COSTBASIS] ,
                          [USEFLAT] ,
                          [FLATMARKUP]
                        )
                VALUES  ( @PRICETBLID ,
                          'FUEL' ,
                          'ACTUAL COST' ,
                          'Y' ,
                          0.0
                        )
                INSERT  INTO [dbo].[PTLINETYPE]
                        ( [PRICETBLID] ,
                          [LINETYPE] ,
                          [COSTBASIS] ,
                          [USEFLAT] ,
                          [FLATMARKUP]
                        )
                VALUES  ( @PRICETBLID ,
                          'FEE' ,
                          'ACTUAL COST' ,
                          'Y' ,
                          0.0
                        )
            END

        IF @MODE = 'UPDATE' 
            BEGIN
                IF ( SELECT COUNT(1)
                     FROM   DBO.PRICETBL
                     WHERE  PRICETBLID = @PRICETBLID
                   ) = 0 
                    BEGIN
                        SELECT  @ERRORID = 533 -- INVALID PRICETBLID
                        GOTO THEEXIT
                    END

                UPDATE  DBO.PRICETBL
                SET     DESCRIP = @DESCRIP ,
                        MINHOURS = @MINHOURS ,
                        TBLTYPE = @TBLTYPE ,
                        FEETYPE = @FEETYPE ,
                        FEEAMOUNT = @FEEAMOUNT ,
                        MAXAMOUNT = @MAXAMOUNT ,
                        CALCONPART = @CALCONPART ,
                        CALCONLABOR = @CALCONLABOR ,
                        CALCONSRV = @CALCONSRV ,
                        FEEDESC = @FEEDESC ,
                        CHGCATEG = @CHGCATEG ,
                        TAXABLE = @TAXABLE ,
                        MINAMOUNT = @MINAMOUNT ,
                        LABORTIMETYPE = @LABORTIMETYPE,
                        ACTIVECODE = @ACTIVECODE
                WHERE   PRICETBLID = @PRICETBLID

            END

        THEEXIT:

    END
GO
