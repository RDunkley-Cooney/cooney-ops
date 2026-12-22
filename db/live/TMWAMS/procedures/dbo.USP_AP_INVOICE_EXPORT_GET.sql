----------------------------------
---  TMT AMS from TMWSYSTEMS
---  CREATED 09/30/2014 RA (PCR: 8884 - Used by Generic Accounting Export.exe)
---  Removed Date field
    --SET NOCOUNT OFF

---  execute dbo.USP_AP_INVOICE_EXPORT_GET 0,'RA'
----------------------------------
CREATE PROCEDURE [dbo].[USP_AP_INVOICE_EXPORT_GET]
    (
      @PROCESSED [TINYINT] = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL ,
      @PROCESSDATE [DATETIME] = NULL
    )
AS 
    BEGIN
        DECLARE @ORDERID [INTEGER]
        DECLARE @SECTION INTEGER
        DECLARE @OLDORDERID INTEGER
        DECLARE @OLDPOINVNUM VARCHAR(30)
        DECLARE @HEADER VARCHAR(5)
        DECLARE @LINENUM [INTEGER]
        DECLARE @VARAMTBILLED VARCHAR(15)
        DECLARE @VARLINETOTAL VARCHAR(15)
        DECLARE @ORDERNUM VARCHAR(16)
        DECLARE @ACCOUNTNUMBER VARCHAR(60) 
        DECLARE @COSTCENTER VARCHAR(10)
        DECLARE @POINVNUM VARCHAR(30)
        DECLARE @VENDOR VARCHAR(10)
        DECLARE @PAYTERMS VARCHAR(12)
        DECLARE @INVDATE DATETIME
        DECLARE @AMTBILLED NUMERIC(15, 2)
        DECLARE @LINEID [INTEGER] 
        DECLARE @LINETYPE VARCHAR(12) 
        DECLARE @LINETOTAL NUMERIC(15, 2)
		DECLARE @FRIGHTTOTAL NUMERIC(15,2)
		DECLARE @ORDERTOTAL NUMERIC(15,2)
        DECLARE @DESCRIPTION VARCHAR(30)
        DECLARE @DEBITTOTAL NUMERIC(15, 2)
        DECLARE @CREDITTOTAL NUMERIC(15, 2)
        DECLARE @RECCOUNT INTEGER
        DECLARE @NEWROWID INTEGER
        DECLARE @MINROWID [INTEGER]
        DECLARE @MAXROWID [INTEGER]
        DECLARE @NEXTID [INTEGER]
        DECLARE @DATARECORD TABLE
            (
              [ROWID] [INTEGER] IDENTITY(1, 1) ,
              [ORDERID] [INTEGER] NULL ,
              [SECTION] [INTEGER] NULL,
              [ORDERNUM] VARCHAR(16) NULL ,
              [ACCOUNTNUMBER] VARCHAR(60) NULL ,
              [COSTCENTER] VARCHAR(12) NULL ,
              [POINVNUM] VARCHAR(30) NULL ,
              [VENDOR] VARCHAR(12) NULL ,
              [PAYTERMS] VARCHAR(12) NULL,
              [INVDATE] DATETIME NULL ,
              [AMTBILLED] NUMERIC(15, 2) NULL ,
              [LINEID] [INTEGER] NULL ,
              [LINETYPE] VARCHAR(10) NULL ,
              [LINETOTAL] NUMERIC(15, 2) NULL ,
              [SUBTOTAL] NUMERIC(15, 2) NULL ,
              [FREIGHT] NUMERIC(15, 2) NULL ,              
              [ORDERTOTAL] NUMERIC(15, 2) NULL ,
              [DESCRIPTION] VARCHAR(30) NULL
            )
    
        DECLARE @OUTPUTRECORD TABLE
            (
              [ROWID] [INTEGER] IDENTITY(1, 1) ,
              [OUTPUTREC] [VARCHAR](MAX) NULL
            )
    
        SET @PROCESSED = ISNULL(@PROCESSED, 0)
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)  

        INSERT  INTO @DATARECORD
                ( [ORDERID] ,
                [SECTION],
                  ORDERNUM ,
                  ACCOUNTNUMBER ,
                  COSTCENTER ,
                  POINVNUM ,
                  VENDOR ,
                  PAYTERMS,
                  INVDATE ,
                  AMTBILLED ,
                  LINEID ,
                  LINETYPE ,
                  LINETOTAL ,
                  [DESCRIPTION] 
                )
                SELECT DISTINCT
                        O.[ORDERID] ,
                        S.SECTION,
                        O.[ORDERNUM] AS ORDERNUM ,
						CASE WHEN (ISNULL(AD.ACCOUNTSTRUCT,'') = '')
							THEN AD.ACCOUNTID
                        ELSE AD.ACCOUNTSTRUCT 
                        END AS ACCOUNTNUMBER,
                        CASE WHEN ( PO.POTYPE = 'VENDORRO' ) THEN U.COSTCTCODE
                             ELSE SH.COSTCTCODE
                        END AS COSTCENTER ,
                        P.[INVOICENO] AS POINVNUM ,
                        CASE WHEN (ISNULL(V.[REMITAPID],'') = '')
							THEN V.VENDORID
							ELSE V.REMITAPID 
                        END AS VENDOR ,
                        V.[PAYTERMS] AS TERMS,
                        P.[INVDATE] AS INVDATE ,
                        P.[AMTBILLED] AS AMTBILLED ,
                        OL.LINEID AS LINEID ,
                        OL.LINETYPE AS LINETYPE ,
                        OL.[LINETOTAL] AS LINETOTAL ,
                        SUBSTRING(OL.[DESCRIP],1,30) AS OLDESCRIPTION
                FROM    ORDERS O
                        LEFT OUTER JOIN PURORDER PO ( NOLOCK ) ON ( O.ORDERID = PO.ORDERID )
                        LEFT OUTER JOIN VENDORS V ( NOLOCK ) ON ( O.VENDOR = V.VENDORID )
                        JOIN ORDERSEC S ( NOLOCK ) ON ( O.ORDERID = S.ORDERID )
                        JOIN POINVOIC P ( NOLOCK ) ON ( O.ORDERID = P.ORDERID
                                                        AND S.INVOICENO = P.INVOICENO
                                                      )
                        JOIN ORDERLN OL ( NOLOCK ) ON ( OL.ORDERID = O.ORDERID
                                                        AND S.SECTION = OL.SECTION
                                                      )
                        JOIN ACCTTRAN AT ( NOLOCK ) ON ( OL.ORDERID = AT.ORDERID
                                                         AND OL.SECTION = AT.SECTION
                                                         AND OL.LINEID = AT.LINEID
                                                         AND AT.POSTED IS NULL
                                                       )
                        JOIN ATRANDET AD ( NOLOCK ) ON ( AT.TRANSID = AD.TRANSID AND AD.TRNSACTTYPE = 'C')
                        LEFT OUTER JOIN UNITS U ( NOLOCK ) ON ( O.UNITID = U.UNITID )
                        LEFT OUTER JOIN SHOP SH ( NOLOCK ) ON ( O.SHOPID = SH.SHOPID )
                        LEFT OUTER JOIN REASONCD RC ( NOLOCK ) ON ( S.REPREASON = RC.CODE )
                        LEFT OUTER JOIN EMPLOYEE E ( NOLOCK ) ON ( OL.MECHANIC = E.EMPID )
                        LEFT OUTER JOIN SHOP ES ( NOLOCK ) ON ( E.SHOPID = ES.SHOPID )
                WHERE   O.ORDERTYPE IN ( 'PURCHASE' )
                        AND O.STATUS = 'CLOSED'
                        AND ( ISNULL(P.INVOICENO, '') <> '' )
                     
                ORDER BY O.ORDERID ,
                        P.INVOICENO ,
                        OL.LINEID
       
    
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
                VALUES  ( 'E' )
            END
      
        WHILE @MINROWID < @MAXROWID 
            BEGIN 
        
                SELECT  @ORDERID = [ORDERID] ,
                @SECTION = [SECTION],
                        @ORDERNUM = [ORDERNUM] ,
                        @ACCOUNTNUMBER = [ACCOUNTNUMBER] ,
                        @COSTCENTER = ISNULL([COSTCENTER],'') ,
                        @POINVNUM = [POINVNUM] ,
                        @VENDOR = [VENDOR] ,
                        @PAYTERMS = ISNULL([PAYTERMS],''),
                        @INVDATE = [INVDATE] ,
                        @AMTBILLED = [AMTBILLED] ,
                        @LINEID = [LINEID] ,
                        @LINETYPE = [LINETYPE] ,
                        @LINETOTAL = [LINETOTAL] ,
                        @DESCRIPTION = [DESCRIPTION]
                FROM    @DATARECORD
                WHERE   [ROWID] = @MINROWID
              
                IF ( ISNULL(@OLDPOINVNUM, '')  <> @POINVNUM) OR
                 ( ISNULL(@OLDORDERID, -1) <> @ORDERID ) 
                    BEGIN
                        SET @OLDORDERID = ( @ORDERID )
                        SET @OLDPOINVNUM = (@POINVNUM)
                        SET @HEADER = 'H'
                
                        SET @LINENUM = 1
                
                        --SET @VARAMTBILLED = CONVERT(VARCHAR(15), @AMTBILLED)
                
                        --SET @VARLINETOTAL = CONVERT(VARCHAR(15), @LINETOTAL)
                        
                        SET @FRIGHTTOTAL = (SELECT SUM(LINETOTAL) FROM @DATARECORD WHERE SECTION = @SECTION AND LINETYPE = 'FREIGHT')
                        SET @FRIGHTTOTAL = ISNULL(@FRIGHTTOTAL,0)
                        SET @ORDERTOTAL = (SELECT SUM(LINETOTAL) FROM @DATARECORD WHERE SECTION = @SECTION AND LINETYPE <> 'FREIGHT')
                
              
               
                        INSERT  INTO @OUTPUTRECORD
                                ( [OUTPUTREC]
                                )
                        VALUES  ( 'H' 
								  + '|'  
                                  + ( [dbo].[TMT_TRIM](@VENDOR) )
								  + '|'  
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@POINVNUM AS CHAR(10)), 10,'') )
								  + '|'  
                                  + CONVERT(VARCHAR(10), @INVDATE, 101) 
								  + '|'  
                                  + [dbo].[TMT_TRIM](@COSTCENTER)
								  + '|'  
                                  + [dbo].[TMT_TRIM](@PAYTERMS)
								  + '|'  
                                  + [dbo].[TMT_TRIM](@ORDERTOTAL)
								  + '|'  
                                  + [dbo].[TMT_TRIM](@FRIGHTTOTAL)
								  + '|'  
                                  + [dbo].[TMT_TRIM](@ORDERTOTAL+@FRIGHTTOTAL)
                                )
                                
                             
                
                        INSERT  INTO @OUTPUTRECORD
                                ( [OUTPUTREC]
                                )
                        VALUES  ( 'G' 
								  + '|'  
								  + ([dbo].[TMT_TRIM](@VENDOR) )
								  + '|'
                                  + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](CAST(@POINVNUM AS CHAR(10)), 10,'') )
								  + '|'
                                  + [dbo].[TMT_TRIM](@COSTCENTER)
								  + '|'
                                  + [dbo].[TMT_TRIM](@ACCOUNTNUMBER) --@ACCNTSTRUCT
								  + '|'
                                  + [dbo].[TMT_TRIM](@ORDERTOTAL+@FRIGHTTOTAL)
                                 )
                          
                    END -- INSERT
          --      ELSE 
          --      -- NEED TO ADD ONE ROW TO THE G RECORD IF THIS IS USED.
          --        BEGIN
          --              SET @LINENUM = [dbo].[TMT_INCREMENT](@LINENUM)
          --      ----        SET @VARLINETOTAL = CONVERT(VARCHAR(15), @LINETOTAL)
                

                
          --              INSERT  INTO @OUTPUTRECORD
          --                      ( [OUTPUTREC]
          --                      )
          --              VALUES  ( '|T' 
								  --+ '|'  
								  --+ ([dbo].[TMT_TRIM](@VENDOR) )
								  --+ '|'
          --                        + [dbo].[TMT_TRIM]([dbo].[TMT_STR_PAD_RIGHT](@POINVNUM, 10,'') )
								  --+ '|'
          --                        + [dbo].[TMT_TRIM](@COSTCENTER)
								  --+ '|'
          --                        + [dbo].[TMT_TRIM](@ACCOUNTNUMBER) --@ACCNTSTRUCT
								  --+ '|'
          --                        + [dbo].[TMT_TRIM](@ORDERTOTAL+@FRIGHTTOTAL)
								  --+ '|'
          --                       )
          --          END
              
                SET @MINROWID = [dbo].[TMT_INCREMENT](@MINROWID)
 
            END -- WHILE 
            
    
        SET NOCOUNT OFF
        
  -- IF PROCESSED 1 THEN INSERT RECORDS
        IF ( @PROCESSED = 1 ) 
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
          
          --MARK RECORDS AS PROCESSED

                        UPDATE  ACCTTRAN
                        SET     POSTED = GETDATE()
                        WHERE   ORDERID = @ORDERID
    
                        SET @MINROWID = [dbo].[TMT_INCREMENT](@MINROWID)
                    END 
        
                SET NOCOUNT OFF
            END -- IS PROCESSED  = 1


        SELECT  [OUTPUTREC]
        FROM    @OUTPUTRECORD
        ORDER BY ROWID


    END
GO
