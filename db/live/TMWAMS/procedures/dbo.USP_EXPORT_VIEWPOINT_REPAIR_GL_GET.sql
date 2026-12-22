/*
----------------------------------
---  TMT AMS from TMWSYSTEMS
---  CHANGED 3/31/2015 RA PTS 87961 SR for Summit Repair Order GL Export for View Point

BEGIN TRAN

  execute dbo.[USP_EXPORT_VIEWPOINT_REPAIR_GL_GET] 1,'SQAUSER',''
  SELECT * FROM dbo.EXPORTXREF WHERE EXPORTTYPE = 'VIEWPOINT REPAIR ORDER'
  select * from ACCTTRAN ORDER BY POSTED DESC

ROLLBACK

----------------------------------*/

CREATE PROCEDURE [dbo].[USP_EXPORT_VIEWPOINT_REPAIR_GL_GET]
    (
      @REEXPORT [TINYINT] = NULL ,
      @MODIFIEDBY [VARCHAR](120) = NULL ,
      @INPUTPARM [VARCHAR](256) = NULL
    )
AS 
    BEGIN
        DECLARE @EXPORTTYPE [VARCHAR](24)
        DECLARE @EXPORTID [INTEGER]
        DECLARE @ORDERID [INTEGER]
        DECLARE @CHARORDERID [VARCHAR](24)
        DECLARE @SECTION INTEGER
        DECLARE @LINEID [INTEGER] 

        DECLARE @STATUS VARCHAR(12)
        DECLARE @EXPORTDATE DATETIME
        DECLARE @BATCHID [INTEGER]
        DECLARE @NEWROWID INTEGER
        DECLARE @MINROWID [INTEGER]
        DECLARE @MAXROWID [INTEGER]
        DECLARE @NEXTID [INTEGER]
        
        DECLARE @COUNTER INTEGER
        DECLARE @ORDERTYPE [varchar](12) 
  
        DECLARE @ACCOUNTID VARCHAR(60)        
        DECLARE @TRNSACTTYPE VARCHAR(1) 
        DECLARE @ORDERNUM [VARCHAR](12)        
        DECLARE @LINETOTAL NUMERIC(15, 2)        
        DECLARE @UNITNUMBER [varchar](24) 
        DECLARE @DIVISIONCD VARCHAR(12)
        DECLARE @DESCRIPTION VARCHAR(120)
        DECLARE @ASSETNUM VARCHAR(60)
        DECLARE @CLOSED DATETIME 
        

        DECLARE @DATARECORD TABLE
            (
              [ROWID] [INTEGER] IDENTITY(1, 1) ,
              [TRANSID] [INTEGER] NULL ,
              [ORDERID] [INTEGER] NULL ,
              [SECTION] [INTEGER] NULL ,
              [LINEID] [INTEGER] NULL ,
              [ORDERTYPE] [varchar](24) NULL ,
              [ACCOUNTID] [varchar](24) NULL ,
              [TRNSACTTYPE] [varchar](1) NULL ,
              [ORDERNUM] [varchar](12) NULL ,
              [LINETOTAL] NUMERIC(15, 2) NULL ,
              [UNITNUMBER] [varchar](24) NULL ,
              [DIVISIONCD] [varchar](12) NULL ,
              [DESCRIPTION] [VARCHAR](120) NULL ,
              [ASSETNUM] [varchar](75) NULL ,
              [CLOSED] DATETIME NULL
            )
    
  
    
        DECLARE @OUTPUTRECORD TABLE
            (
              [ROWID] [INTEGER] IDENTITY(1, 1) ,
              [OUTPUTREC] [VARCHAR](MAX) NULL
            )
    
        DECLARE @DELIMITER [VARCHAR](5)
        SET @DELIMITER = '|' --CHAR(9) --TAB=CHAR(9) CHAR(32) --Blank=CHAR(32)
        SET @REEXPORT = ISNULL(@REEXPORT, 0)
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)  
        SET @EXPORTTYPE = 'VIEWPOINT REPAIR ORDER'
        SET @STATUS = ISNULL(@STATUS, 'EXPORTED')
        SET @EXPORTDATE = ISNULL(@EXPORTDATE, GETDATE())
        SET @INPUTPARM = ',' + ISNULL(@INPUTPARM, '') + ','
   

        INSERT  INTO @DATARECORD
                ( [TRANSID] ,
                  [ORDERID] ,
                  [SECTION] ,
                  [LINEID] ,
                  [ORDERTYPE] ,
                  [ACCOUNTID] ,
                  [TRNSACTTYPE] ,
                  [ORDERNUM] ,
                  LINETOTAL ,
                  [UNITNUMBER] ,
                  [DIVISIONCD] ,
                  [DESCRIPTION] ,
                  [ASSETNUM] ,
                  [CLOSED]
                )
                SELECT  A.TRANSID ,
                        A.ORDERID ,
                        A.SECTION ,
                        A.LINEID ,
                        A.ORDERTYPE ,
                        CASE AT.TRNSACTTYPE
                          WHEN 'C' THEN SUBSTRING(AT.ACCOUNTID, 2, 24)
                          ELSE AT.ACCOUNTID
                        END AS ACCOUNTID ,						--FIELD 2
                        AT.TRNSACTTYPE ,						--FIELD 3
                        O.ORDERNUM ,							--FIELD 16
                        CASE AT.TRNSACTTYPE
                          WHEN 'C' THEN LN.LINETOTAL * -1
                          ELSE LN.LINETOTAL 
                        END AS LINETOTAL ,						--FIELD 72
                        U.UNITNUMBER ,							--FIELD 73
                        U.DIVISIONCD ,							--FIELD 85
                        LN.DESCRIP ,							--FIELD 28
                        CASE AT.TRNSACTTYPE
                          WHEN 'C' THEN AT.ACCOUNTSTRUCT		--FIELD 183
                          ELSE U.ASSETNUM
                        END AS ASSETNUM ,						--FIELD 159
                        O.CLOSED								--FIELD 175
                FROM    ACCTTRAN A ( NOLOCK )
                        JOIN dbo.ATRANDET at ( NOLOCK ) ON ( A.TRANSID = at.TRANSID )
                        JOIN ORDERS O ( NOLOCK ) ON ( O.ORDERID = A.ORDERID
                                                      AND A.ORDERTYPE = 'REPAIR'
                                                    )
                        JOIN orderln ln ( NOLOCK ) ON ( a.LINEID = ln.lineid )
                        LEFT OUTER JOIN UNITS U ( NOLOCK ) ON ( O.UNITID = U.UNITID
                                                              AND A.ORDERTYPE = 'REPAIR'
                                                              )
                WHERE   ( POSTED IS NULL )
                                        AND ( @INPUTPARM = ',,'
                              OR CHARINDEX(',' + RTRIM(O.SHOPID) + ',',
                                           @INPUTPARM) > 0)
                ORDER BY A.TRANSID ,
                        A.ORDERID ,
                        A.SECTION ,
                        A.LINEID

    
        SET NOCOUNT ON

        SELECT  @MINROWID = ISNULL(MIN([ROWID]), 1)
        FROM    @DATARECORD
        SELECT  @MAXROWID = [dbo].[TMT_INCREMENT](ISNULL(MAX([ROWID]), 0))
        FROM    @DATARECORD

        IF ( SELECT COUNT(*)
             FROM   @DATARECORD
           ) = 0 
            BEGIN
                INSERT  INTO @OUTPUTRECORD
                        ( [OUTPUTREC] )
                VALUES  ( 'No Repair Orders to Export' )
                GOTO THEEXIT
            END
      
      
        SET NOCOUNT ON

        SELECT  @MINROWID = ISNULL(MIN([ROWID]), 1)
        FROM    @DATARECORD
        SELECT  @MAXROWID = [dbo].[TMT_INCREMENT](ISNULL(MAX([ROWID]), 0))
        FROM    @DATARECORD
      
        WHILE @MINROWID < @MAXROWID 
            BEGIN 
        
                SELECT  @ACCOUNTID = [ACCOUNTID] ,
                        @TRNSACTTYPE = [TRNSACTTYPE] ,
                        @ORDERNUM = ORDERNUM ,
                        @LINETOTAL = LINETOTAL ,
                        @UNITNUMBER = UNITNUMBER ,
                        @DIVISIONCD = DIVISIONCD ,
                        @DESCRIPTION = [DESCRIPTION] ,
                        @ASSETNUM = ASSETNUM ,
                        @CLOSED = [CLOSED]
                FROM    @DATARECORD
                WHERE   [ROWID] = @MINROWID
                
                              
                INSERT  INTO @OUTPUTRECORD
                        ( [OUTPUTREC]
                                
                        )
                VALUES  ( [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@ACCOUNTID AS CHAR(24)),
                                                              24, ''))
                          + @DELIMITER
                          + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@TRNSACTTYPE AS CHAR(1)),
                                                              1, ''))
                          + @DELIMITER
                          + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@ORDERNUM AS CHAR(12)),
                                                              12, ''))
                          + @DELIMITER
                          + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@LINETOTAL AS CHAR(24)),
                                                              24, ''))
                          + @DELIMITER
                          + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@UNITNUMBER AS CHAR(12)),
                                                              12, ''))
                          + @DELIMITER
                          + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@DIVISIONCD AS CHAR(12)),
                                                              12, ''))
                          + @DELIMITER
                          + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@DESCRIPTION AS CHAR(120)),
                                                              120, ''))
                          + @DELIMITER
                          + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@ASSETNUM AS CHAR(75)),
                                                              75, ''))
                          + @DELIMITER + CONVERT(VARCHAR(10), @CLOSED, 101)
                        )                                                                           

              
                SET @MINROWID = [dbo].[TMT_INCREMENT](@MINROWID)

            END -- WHILE 
            
    
        SET NOCOUNT OFF
        
  -- IF @REEXPORT 1 THEN INSERT RECORDS
        IF ( @REEXPORT = 1 ) 
            BEGIN
                SET NOCOUNT ON

                SELECT  @MINROWID = ISNULL(MIN([ROWID]), 1)
                FROM    @DATARECORD
                SELECT  @MAXROWID = [dbo].[TMT_INCREMENT](ISNULL(MAX([ROWID]),
                                                              0))
                FROM    @DATARECORD
      
                WHILE @MINROWID < @MAXROWID 
                    BEGIN  
                        SELECT  @ORDERID = [ORDERID]
                        FROM    @DATARECORD
                        WHERE   [ROWID] = @MINROWID
         
          --MARK RECORDS AS REEXPORT
                        UPDATE  ACCTTRAN
                        SET     POSTED = GETDATE()
                        WHERE   ORDERID = @ORDERID

                        SET @CHARORDERID = CAST(@ORDERID AS VARCHAR(24))
                        EXEC [dbo].[SP_NEXT_GEN_EXPORTXREF_EXPORTID] 1,
                            @EXPORTID OUTPUT

                        IF ( @CHARORDERID IS NOT NULL )
                            AND ( @REEXPORT = 1 ) 
                            BEGIN
                                IF NOT EXISTS ( SELECT  EXPORTTYPE
                                                FROM    dbo.EXPORTXREF
                                                WHERE   EXPORTTYPE = @EXPORTTYPE
                                                        AND EXPORTVALUE = @CHARORDERID ) 
                                    EXEC [dbo].[USP_EXPORTXREF_INS] @EXPORTID,
                                        @CHARORDERID, @EXPORTTYPE, @BATCHID,
                                        @EXPORTDATE, @STATUS
                            END

                        SET @ORDERID = NULL
                        SET @CHARORDERID = NULL
                        SET @EXPORTID = NULL
                        SET @MINROWID = [dbo].[TMT_INCREMENT](@MINROWID)
                    END 
        
                SET NOCOUNT OFF
            END -- IS REEXPORT  = 1

/*================================================================================*/
        THEEXIT:
        SELECT  [OUTPUTREC]
        FROM    @OUTPUTRECORD
        ORDER BY ROWID


    END
GO
