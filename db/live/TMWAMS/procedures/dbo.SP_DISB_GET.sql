----------------------------------  
--- TRANSMAN FOR WINDOWS    
--- VERSION 8.00 SQL SCRIPT 
--- TMT800_Build1.sql
--- Created 11/04/2005  MB  
----------------------------------
CREATE PROCEDURE [DBO].[SP_DISB_GET]
(
@ORDERTYPE        VARCHAR(12),
@ACCTDISBLINETYPE VARCHAR(12),
@DEPTCODE         VARCHAR(12),
@UNITTYPE         VARCHAR(12),
@COSTCTCODE       VARCHAR(12),
@DIVISIONCD       VARCHAR(12),
@DOMICILE         VARCHAR(12),
@ITEMACCTTYPE     VARCHAR(12),
@SUBTYPE          VARCHAR(12),
@LINETYPE         VARCHAR(12),
@CHGCATEG         VARCHAR(12),
@REASONGRPCODE    VARCHAR(12),
@PARTID           VARCHAR(24),
@SHOPID           VARCHAR(12),
@CUSTID           VARCHAR(12),
@VENDORCHG        CHAR (1),
@CACCOUNTID       VARCHAR(24) OUTPUT,
@CACCTTYPE        VARCHAR(12) OUTPUT,
@CUSEINVACCT      CHAR(1) OUTPUT,
@CUSECUSTACCT     CHAR(1) OUTPUT,
@CTRNSACTTYPE     CHAR(1) OUTPUT,
@CRULEID          INTEGER OUTPUT,
@DACCOUNTID       VARCHAR(24) OUTPUT,
@DACCTTYPE        VARCHAR(12) OUTPUT,
@DUSEINVACCT      CHAR(1) OUTPUT,
@DUSECUSTACCT     CHAR(1) OUTPUT,
@DTRNSACTTYPE     CHAR(1) OUTPUT,
@DRULEID          INTEGER OUTPUT,
@ERROR            INTEGER OUTPUT
)
AS
BEGIN

/* ERRORS
0-- EXIT WITHOUT A ERROR
701-- CANNOT CREATE UNIQUE ACCTDISB FROM INFORMATION GIVEN
702-- NEED CUSTID FOR USECUSTACCT
703-- NEED PARTID FOR USEINVACCT 
704-- NEED SHOPID FOR USEINVACCT 
705-- more than 2 details
*/

	CREATE TABLE #TEMP_ACCTDISB (
			[TEMPID] [INT] IDENTITY(1,1) NOT NULL,
			[RULEID] [int] NOT NULL ,
			[ORDERTYPE] [char] (12) NULL ,
			[SUBTYPE] [char] (12) NULL ,
			[LINETYPE] [char] (12) NULL ,
			[CHGCATEG] [char] (12) NULL ,
			[REASONGRPCODE] [char] (12) NULL ,
			[VENDORCHG] [char] (1) NULL ,
			[REQUNITTYPE] [char] (1) NULL ,
			[REQACTIVITY] [char] (1) NULL ,
			[REQSHOPID] [char] (1) NULL ,
			[REQDIVISION] [char] (1) NULL ,
			[REQDEPT] [char] (1) NULL ,
			[REQCCENTER] [char] (1) NULL,
            [ACTIVECODE] [char] (1) NULL)
			--{- Find the required rule -}

	CREATE TABLE #TEMP_ACCTDISBSUB_SUBRULEID(
        	[SUBRULEID]  INT,
            [DOMICILE] VARCHAR(12)) 



	CREATE TABLE #TEMP_ACCTDISBDL(
        	[ACCTDISBDLID]  INT IDENTITY(1,1) NOT NULL,
            [ACCTTYPE] VARCHAR(12),
            [USEINVACCT] CHAR(1),
            [USECUSTACCT] CHAR(1),
            [TRNSACTTYPE] CHAR(1)
             )   	
   	
  	
	DECLARE @SQL VARCHAR(5000)
	DECLARE @ACCTDISBSQL VARCHAR(5000)
	DECLARE @ACCTDISBSUB_SUBRULEID INT
	DECLARE @I INT
	DECLARE @MIN_ACCTDISBDL INT
	DECLARE @MAX_ACCTDISBDL INT
	SET @ACCTDISBSUB_SUBRULEID = 0
    SET @MIN_ACCTDISBDL = 1
	SET @ERROR = 0  
    -- SET @ACCOUNTID = @ITEMACCTTYPE


    DECLARE @ACCTDISB_RULEID      INTEGER
    DECLARE @ACCTDISBWHERESQL     VARCHAR(100)
    DECLARE @ACCTDISBANDSQL       VARCHAR(6)
    DECLARE @ACCTDISBNULLSQL      VARCHAR(9) 
    DECLARE @ACCTDISBACTIVESQL    VARCHAR(24)
	SET @ACCTDISBSQL = 'INSERT INTO #TEMP_ACCTDISB SELECT '+
	'RULEID, ORDERTYPE, SUBTYPE, LINETYPE, CHGCATEG, '+
	'REASONGRPCODE, VENDORCHG, REQUNITTYPE, REQACTIVITY, '+
	'REQSHOPID, REQDIVISION, REQDEPT, REQCCENTER, ACTIVECODE '
    SET @ACCTDISBWHERESQL = ' FROM ACCTDISB WHERE '
    SET @ACCTDISBANDSQL = ' AND '
    SET @ACCTDISBNULLSQL = ' IS NULL '
    SET @ACCTDISBACTIVESQL  = 'ACTIVECODE =  ''Y'' '


	SET @SQL = @ACCTDISBSQL+@ACCTDISBWHERESQL
	
	IF ISNULL(@ORDERTYPE, '')<>''
	BEGIN
		SET @SQL = @SQL + ' ORDERTYPE = '''+rtrim(@ORDERTYPE)+''' '
	END
	IF ISNULL(@SUBTYPE, '')<>''
	BEGIN
		SET @SQL = @SQL + @ACCTDISBANDSQL
		SET @SQL = @SQL + ' SUBTYPE = '''+rtrim(@SUBTYPE)+''' '
	END
	IF ISNULL(@LINETYPE, '')<>''
	BEGIN
		SET @SQL = @SQL + @ACCTDISBANDSQL
		SET @SQL = @SQL + ' LINETYPE = '''+rtrim(@LINETYPE)+''''
	END
	IF ISNULL(@VENDORCHG, '')<>''
	BEGIN
		SET @SQL = @SQL + @ACCTDISBANDSQL
		SET @SQL = @SQL + ' VENDORCHG = '''+rtrim(@VENDORCHG)+''''
	END
	IF ISNULL(@CHGCATEG, '')<>''
	BEGIN
		SET @SQL = @SQL + @ACCTDISBANDSQL
		SET @SQL = @SQL + ' CHGCATEG = '''+rtrim(@CHGCATEG)+''''
	END
	IF ISNULL(@REASONGRPCODE, '')<>''
	BEGIN
		SET @SQL = @SQL + @ACCTDISBANDSQL
		SET @SQL = @SQL + ' REASONGRPCODE = '''+rtrim(@REASONGRPCODE)+''''
	END
		
	SET @SQL = @SQL --+@ACCTDISBANDSQL --+@ACCTDISBACTIVESQL
	EXEC (@SQL)

  IF (SELECT COUNT(1) FROM #TEMP_ACCTDISB)  > 1 
   BEGIN
     SET @ERROR = 701
     GOTO THEEXIT
   END


        SELECT @ACCTDISB_RULEID = RULEID FROM #TEMP_ACCTDISB WHERE TEMPID = 1

				
		DELETE FROM #Temp_ACCTDISBSUB_SUBRULEID
		SET @SQL = 'INSERT INTO #Temp_ACCTDISBSUB_SUBRULEID SELECT '+
		'SUBRULEID AS SUBRULEID, '+  
        'DOMICILE AS DOMICILE '+
        ' FROM ACCTDISBSUB (NOLOCK) WHERE '+
		'RULEID = '+CAST(@ACCTDISB_RULEID AS VARCHAR)
		
		IF(ISNULL(@UNITTYPE,'') <> '')
        BEGIN
			SET @SQL = @SQL + ' AND '
			SET @SQL = @SQL + ' UNITTYPE = '''+RTRIM(+@UNITTYPE)+''''
		END
		IF  (ISNULL(@DEPTCODE,'') <> '')
		BEGIN
			SET @SQL = @SQL + ' AND '
			SET @SQL = @SQL + '  DEPTCODE = '''+RTRIM(+@DEPTCODE)+''''
		END
		IF  (ISNULL(@COSTCTCODE,'') <> '')
		BEGIN
			SET @SQL = @SQL + ' AND '
			SET @SQL = @SQL + '  COSTCTCODE = '''+RTRIM(+@COSTCTCODE)+''''
		END
		IF  (ISNULL(@DIVISIONCD,'') <> '')
		BEGIN
			SET @SQL = @SQL + ' AND '
			SET @SQL = @SQL + '  DIVISIONCD = '''+RTRIM(+@DIVISIONCD)+''''
		END
		IF (ISNULL(@DOMICILE,'') <> '')
		BEGIN
			SET @SQL = @SQL + ' AND '
			SET @SQL = @SQL + ' DOMICILE = '''+RTRIM(+@DOMICILE)+''''
		END
		
        
		SELECT @ACCTDISBSUB_SUBRULEID = SUBRULEID FROM #TEMP_ACCTDISBSUB_SUBRULEID		


          IF @ACCTDISBSUB_SUBRULEID  > 2
           BEGIN
             SET @ERROR = 705
             GOTO THEEXIT
           END

		IF ((ISNULL(@ACCTDISBSUB_SUBRULEID,-10)= -10 ) OR
		    (@ACCTDISBSUB_SUBRULEID >0 ))
			BEGIN
            	SET @SQL = 'INSERT INTO #TEMP_ACCTDISBDL SELECT '+
            		'ACCTTYPE AS ACCTTYPE, '+  
                    'USEINVACCT AS USEINVACCT, '+
                    'USECUSTACCT AS USECUSTACCT, '+
                    'TRNSACTTYPE AS TRNSACTTYPE'+
                    ' FROM ACCTDISBDL (NOLOCK) WHERE '+
            		'RULEID = '+CAST(@ACCTDISB_RULEID AS VARCHAR) +' AND '+
                    'SUBRULEID = '+CAST(@ACCTDISBSUB_SUBRULEID AS VARCHAR)
			END
			ELSE
			BEGIN
            	SET @SQL = 'INSERT INTO #TEMP_ACCTDISBDL SELECT '+
            		'ACCTTYPE AS ACCTTYPE, '+  
                    'USEINVACCT AS USEINVACCT, '+
                    'USECUSTACCT AS USECUSTACCT, '+
                    'TRNSACTTYPE AS TRNSACTTYPE'+
                    ' FROM ACCTDISBDL (NOLOCK) WHERE '+
            		'RULEID = '+CAST(@ACCTDISB_RULEID AS VARCHAR) +'AND '+
                    'SUBRULEID = 0'
			END
		EXEC (@SQL)

        SELECT @MAX_ACCTDISBDL = ISNULL(MAX(ACCTDISBDLID),0) FROM #TEMP_ACCTDISBDL
		
		IF @MAX_ACCTDISBDL = 0  -- USE BASE RULE
		BEGIN
            	SET @SQL = 'INSERT INTO #TEMP_ACCTDISBDL SELECT '+
            		'ACCTTYPE AS ACCTTYPE, '+  
                    'USEINVACCT AS USEINVACCT, '+
                    'USECUSTACCT AS USECUSTACCT, '+
                    'TRNSACTTYPE AS TRNSACTTYPE'+
                    ' FROM ACCTDISBDL (NOLOCK) WHERE '+
            		'RULEID = 0 AND '+
                    'SUBRULEID = 0'

		EXEC (@SQL) 			
		END


        SELECT @MAX_ACCTDISBDL = MAX(ACCTDISBDLID) FROM #TEMP_ACCTDISBDL      		
		WHILE @MIN_ACCTDISBDL <= @MAX_ACCTDISBDL 
		BEGIN
            IF @MIN_ACCTDISBDL  = 1
               BEGIN

                    SELECT 
                       @cACCTTYPE = ACCTTYPE,
                       @cUSEINVACCT = USEINVACCT,
                       @cUSECUSTACCT = USECUSTACCT,
                       @cTRNSACTTYPE = TRNSACTTYPE
                       FROM  #TEMP_ACCTDISBDL WHERE ACCTDISBDLID = @MIN_ACCTDISBDL


            			SELECT @CACCOUNTID = ACCOUNTID
            			FROM ACCOUNTS (NOLOCK)
            			WHERE ACCTTYPE = @CACCTTYPE


                       SELECT @CRULEID = ISNULL(@ACCTDISB_RULEID,0) 


                    IF @cUSECUSTACCT = 'Y'
      				  BEGIN

                        IF ISNULL(@CUSTID,'') = ''
                            BEGIN
                                SET @ERROR = 702
                                GOTO THEEXIT
                            END
    					SELECT @dACCTTYPE = ACCTTYPE
    					FROM CUSTOMERS (NOLOCK) WHERE
    					    CUSTID = @CUSTID 
                           SET @dACCOUNTID = @dACCTTYPE
        				END
    
            			IF (@ACCTDISBLINETYPE = 'PART')
            			OR
            			(@ACCTDISBLINETYPE = 'FUEL')
            			BEGIN
            				IF (@cUSEINVACCT = 'Y')
            				BEGIN
    
                                IF ISNULL(@PARTID,'') = ''
                                    BEGIN
                                        SET @ERROR = 703
                                        GOTO THEEXIT
                                    END
    
    
                                IF ISNULL(@SHOPID,'') = ''
                                    BEGIN
                                        SET @ERROR = 704
                                        GOTO THEEXIT
                                    END

            					SELECT @cACCTTYPE = ACCTTYPE
            					FROM ITEM (NOLOCK) WHERE
            					    PARTID = @PARTID AND
                                    SHOPID = @SHOPID
                               SET @cACCOUNTID = @cACCTTYPE
            				END
            			END   --{ if LINETYPE = ltPART or ltFUEL }

               END


            IF @MIN_ACCTDISBDL  = 2
               BEGIN

                    SELECT 
                       @dACCTTYPE = ACCTTYPE,
                       @dUSEINVACCT = USEINVACCT,
                       @dUSECUSTACCT = USECUSTACCT,
                       @dTRNSACTTYPE = TRNSACTTYPE
                       FROM  #TEMP_ACCTDISBDL WHERE ACCTDISBDLID = @MIN_ACCTDISBDL

            			SELECT @dACCOUNTID = ACCOUNTID
            			FROM ACCOUNTS (NOLOCK)
            			WHERE ACCTTYPE = @dACCTTYPE

                       SELECT @dRULEID = ISNULL(@ACCTDISB_RULEID,0) 

        					
                   IF @cUSECUSTACCT = 'Y'
      				  BEGIN

                        IF ISNULL(@CUSTID,'') = ''
                            BEGIN
                                SET @ERROR = 702
                                GOTO THEEXIT
                            END

    					SELECT @dACCTTYPE = ACCTTYPE
    					FROM CUSTOMERS (NOLOCK) WHERE
    					     CUSTID = @CUSTID 
                           SET @dACCOUNTID = @dACCTTYPE
        				END
                      
        			IF (@ACCTDISBLINETYPE = 'PART')
        			OR
        			(@ACCTDISBLINETYPE = 'FUEL')
        			BEGIN
        				IF (@dUSEINVACCT = 'Y')
        				BEGIN

                            IF ISNULL(@PARTID,'') = ''
                                BEGIN
                                    SET @ERROR = 703
                                    GOTO THEEXIT
                                END


                            IF ISNULL(@SHOPID,'') = ''
                                BEGIN
                                    SET @ERROR = 704
                                    GOTO THEEXIT
                                END

        					SELECT @dACCTTYPE = ACCTTYPE
        					FROM ITEM (NOLOCK) WHERE
        					    PARTID = @PARTID AND
                                SHOPID = @SHOPID
                               SET @dACCOUNTID = @dACCTTYPE
        				END
        			END   --{ if LINETYPE = ltPART or ltFUEL }
               END
			
            SET @MIN_ACCTDISBDL = @MIN_ACCTDISBDL +1
		END 

GOTO THEEXIT


THEEXIT:

	DROP TABLE #TEMP_ACCTDISBDL
	DROP TABLE #Temp_ACCTDISBSUB_SUBRULEID
    DROP TABLE #TEMP_ACCTDISB



END
GO
