----------------------------------
---  TMT AMS from TMWSYSTEMS
--- VERSION 11.30.03 SQL SCRIPT
--- TMT1130_Script2.sql
---  CHANGED 09/21/2010 MB
---  CHANGED 09/07/2010 MB PCR: 7133
---  CHANGED 07/20/2010  MB
---  CHANGED 05/16/2007 MB
---  CHANGED 08/30/2006 MB
---  CHANGED 05/15/2003 MB
----------------------------------
CREATE TRIGGER [dbo].[TI_UNIT_UGROUP] ON [dbo].[UNITS]
    FOR INSERT
AS
    IF @@rowcount = 0 
        RETURN
    PRINT 'TI_UNIT_UGROUP'
    DECLARE @UGROUPID [VARCHAR](12)
    DECLARE @UNITID [INTEGER]
    DECLARE @DEPTCODE [VARCHAR](12)
    DECLARE @DIVISIONCD [VARCHAR](12)
    DECLARE @COSTCTCODE [VARCHAR](12)
    DECLARE @ACTIVCODE [VARCHAR](12)
    DECLARE @DOMICILE [VARCHAR](12)
    DECLARE @STATUS [VARCHAR](12)
    DECLARE @CUSTID [INTEGER]
    DECLARE @PHYLOCATION [VARCHAR](12)
    DECLARE @UNITUSERFLD1 [VARCHAR](12)
    DECLARE @UNITUSERFLD2 [VARCHAR](12)
    DECLARE @UNITUSERFLD3 [VARCHAR](12)    
    DECLARE @UNITUSERFLD4 [VARCHAR](12)        
    DECLARE @UNITUSERFLD5 [VARCHAR](12)        
    DECLARE @UNITUSERFLD6 [VARCHAR](12)        
    DECLARE @UNITUSERFLD7 [VARCHAR](12)        
    DECLARE @UNITUSERFLD8 [VARCHAR](12)      
    DECLARE @MINTEMPUNITSID [INTEGER]
    DECLARE @MAXTEMPUNITSID [INTEGER]
    DECLARE @INSERTUNITS TABLE
        (
          [TEMPUNITSID] [INTEGER] IDENTITY(1, 1)
                                  NOT NULL ,
          [UNITID] [INTEGER] NULL ,
          [DEPTCODE] [VARCHAR](12) NULL ,
          [DIVISIONCD] [VARCHAR](12) NULL ,
          [COSTCTCODE] [VARCHAR](12) NULL ,
          [CUSTID] [INTEGER] NULL ,
          [ACTIVCODE] [VARCHAR](12) NULL ,
          [DOMICILE] [VARCHAR](12) NULL ,
          [STATUS] [VARCHAR](12) NULL,
          [PHYLOCATION] [VARCHAR](12) NULL,
	        [UNITUSERFLD1] [VARCHAR](12) NULL,
	        [UNITUSERFLD2] [VARCHAR](12) NULL,
	        [UNITUSERFLD3] [VARCHAR](12) NULL,
	        [UNITUSERFLD4] [VARCHAR](12) NULL,
	        [UNITUSERFLD5] [VARCHAR](12) NULL,
	        [UNITUSERFLD6] [VARCHAR](12) NULL,
	        [UNITUSERFLD7] [VARCHAR](12) NULL,
	        [UNITUSERFLD8] [VARCHAR](12) NULL       
        )

    INSERT  INTO @INSERTUNITS ( [UNITID] ,
                                [DEPTCODE],
                                [DIVISIONCD],
                                [COSTCTCODE],
                                [CUSTID] ,
                                [ACTIVCODE]  ,
                                [DOMICILE] ,
                                [STATUS]  ,
                                [PHYLOCATION] ,
                                [UNITUSERFLD1],
	                              [UNITUSERFLD2],
	                              [UNITUSERFLD3],
	                              [UNITUSERFLD4],
	                              [UNITUSERFLD5],
	                              [UNITUSERFLD6],
	                              [UNITUSERFLD7],
	                              [UNITUSERFLD8]  )
            SELECT  [UNITID] ,
                    [DEPTCODE],
                    [DIVISIONCD],
                    [COSTCTCODE],
                    [CUSTID] ,
                    [ACTIVCODE]  ,
                    [DOMICILE] ,
                    [STATUS]  ,
                    [PHYLOCATION] ,
                    [UNITUSERFLD1],
	                  [UNITUSERFLD2],
	                  [UNITUSERFLD3],
	                  [UNITUSERFLD4],
	                  [UNITUSERFLD5],
	                  [UNITUSERFLD6],
	                  [UNITUSERFLD7],
	                  [UNITUSERFLD8]     
            FROM    [INSERTED]


    SELECT  @MINTEMPUNITSID = ISNULL(MIN(TEMPUNITSID), 1)
    FROM    @INSERTUNITS

    SELECT  @MAXTEMPUNITSID = [dbo].[TMT_INCREMENT](ISNULL(MAX(TEMPUNITSID), 1))
    FROM    @INSERTUNITS

    WHILE @MINTEMPUNITSID < @MAXTEMPUNITSID 
        BEGIN
            SELECT  @UNITID = [UNITID] ,
                    @DEPTCODE = [DEPTCODE] ,
                    @DIVISIONCD = [DIVISIONCD] ,
                    @COSTCTCODE = [COSTCTCODE] ,
                    @CUSTID = [CUSTID] ,
                    @ACTIVCODE = [ACTIVCODE] ,
                    @DOMICILE = [DOMICILE] ,
                    @STATUS = [STATUS],
                    @PHYLOCATION = [PHYLOCATION] ,
                    @UNITUSERFLD1 = [UNITUSERFLD1],
	                  @UNITUSERFLD2 = [UNITUSERFLD2],
	                  @UNITUSERFLD3 = [UNITUSERFLD3],
	                  @UNITUSERFLD4 = [UNITUSERFLD4],
	                  @UNITUSERFLD5 = [UNITUSERFLD5],
	                  @UNITUSERFLD6 = [UNITUSERFLD6],
	                  @UNITUSERFLD7 = [UNITUSERFLD7],
	                  @UNITUSERFLD8 = [UNITUSERFLD8]                     
            FROM    @INSERTUNITS
            WHERE   [TEMPUNITSID] = @MINTEMPUNITSID

            IF UPDATE(DEPTCODE) 
                BEGIN
                    IF ( ISNULL(@DEPTCODE, '') <> '' ) 
                        BEGIN
                         --   EXEC SP_NEXT_GEN_UGROUP_UGROUPID 1,
                          --      @UGROUPID OUTPUT
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'DEPT' ,
                                      @DEPTCODE ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- DEPTCODE IS NOT NULL
                END

            IF UPDATE(DIVISIONCD) 
                BEGIN
                    IF ( ISNULL(@DIVISIONCD, '') <> '' ) 
                        BEGIN
                            
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'DIVISION' ,
                                      @DIVISIONCD ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )

                        END -- DIVISIONCD IS NOT NULL
                END -- UPDATE DIVSIONCD

            IF UPDATE(COSTCTCODE) 
                BEGIN
                    IF ( ISNULL(@COSTCTCODE, '') <> '' ) 
                        BEGIN
                            
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'COSTCENTER' ,
                                      @COSTCTCODE ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )

                        END -- COSTCTCODE IS NOT NULL
                END -- UPDATE COSTCTCODE

            IF UPDATE(ACTIVCODE) 
                BEGIN
                    IF ( ISNULL(@ACTIVCODE, '') <> '' ) 
                        BEGIN
                            
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'ACTIVITY' ,
                                      @ACTIVCODE ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )

                        END -- COSTCTCODE IS NOT NULL
                END -- UPDATE COSTCTCODE

            IF UPDATE(DOMICILE) 
                BEGIN
                    IF ( ISNULL(@DOMICILE, '') <> '' ) 
                        BEGIN
                            
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'DOMICILE' ,
                                      @DOMICILE ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- DOMICILE IS NOT NULL
                END -- UPDATE @DOMICILE

            IF UPDATE(STATUS) 
                BEGIN
                    IF ( ISNULL(@STATUS, '') <> '' ) 
                        BEGIN
                            
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'STATUS' ,
                                      @STATUS ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- STATUS IS NOT NULL
                END -- UPDATE @DOMICILE


            IF UPDATE(CUSTID) 
                BEGIN
                    IF ( ISNULL(@CUSTID, -1) <> -1 ) 
                        BEGIN
                            --EXEC [dbo].[SP_NEXT_GEN_UGROUP_UGROUPID] 1,
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'CUSTOMER' ,
                                      CAST(@CUSTID AS VARCHAR) ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- STATUS IS NOT NULL
                END -- UPDATE CUSTOMERID



            IF UPDATE(PHYLOCATION) 
                BEGIN
                    IF ( ISNULL(@PHYLOCATION, '') <> '' ) 
                        BEGIN
                            --EXEC [dbo].[SP_NEXT_GEN_UGROUP_UGROUPID] 1,
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'PHYLOCATION' ,
                                      CAST(@PHYLOCATION AS VARCHAR(12)) ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- STATUS IS NOT NULL
                END -- UPDATE PHYLOCATION

            IF UPDATE(UNITUSERFLD1) 
                BEGIN
                    IF ( ISNULL(@UNITUSERFLD1, '') <> '' ) 
                        BEGIN
                            --EXEC [dbo].[SP_NEXT_GEN_UGROUP_UGROUPID] 1,
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'UNITUSERFLD1' ,
                                      CAST(@UNITUSERFLD1 AS VARCHAR(12)) ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- STATUS IS NOT NULL
                END -- UPDATE UNITUSERFLD1
                
                
            IF UPDATE(UNITUSERFLD2) 
                BEGIN
                    IF ( ISNULL(@UNITUSERFLD2, '') <> '' ) 
                        BEGIN
                            --EXEC [dbo].[SP_NEXT_GEN_UGROUP_UGROUPID] 1,
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'UNITUSERFLD2' ,
                                      CAST(@UNITUSERFLD2 AS VARCHAR(12)) ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- STATUS IS NOT NULL
                END -- UPDATE UNITUSERFLD2

  
  
              IF UPDATE(UNITUSERFLD3) 
                BEGIN
                    IF ( ISNULL(@UNITUSERFLD3, '') <> '' ) 
                        BEGIN
                            --EXEC [dbo].[SP_NEXT_GEN_UGROUP_UGROUPID] 1,
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'UNITUSERFLD3' ,
                                      CAST(@UNITUSERFLD3 AS VARCHAR(12)) ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- STATUS IS NOT NULL
                END -- UPDATE UNITUSERFLD3

  
  
              IF UPDATE(UNITUSERFLD4) 
                BEGIN
                    IF ( ISNULL(@UNITUSERFLD4, '') <> '' ) 
                        BEGIN
                            --EXEC [dbo].[SP_NEXT_GEN_UGROUP_UGROUPID] 1,
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'UNITUSERFLD4' ,
                                      CAST(@UNITUSERFLD4 AS VARCHAR(12)) ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- STATUS IS NOT NULL
                END -- UPDATE UNITUSERFLD4


            IF UPDATE(UNITUSERFLD5) 
                BEGIN
                    IF ( ISNULL(@UNITUSERFLD5, '') <> '' ) 
                        BEGIN
                            --EXEC [dbo].[SP_NEXT_GEN_UGROUP_UGROUPID] 1,
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'UNITUSERFLD5' ,
                                      CAST(@UNITUSERFLD5 AS VARCHAR(12)) ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- STATUS IS NOT NULL
                END -- UPDATE UNITUSERFLD5

  
              IF UPDATE(UNITUSERFLD6) 
                BEGIN
                    IF ( ISNULL(@UNITUSERFLD6, '') <> '' ) 
                        BEGIN
                            --EXEC [dbo].[SP_NEXT_GEN_UGROUP_UGROUPID] 1,
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'UNITUSERFLD6' ,
                                      CAST(@UNITUSERFLD6 AS VARCHAR(12)) ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- STATUS IS NOT NULL
                END -- UPDATE UNITUSERFLD6

  
              IF UPDATE(UNITUSERFLD7) 
                BEGIN
                    IF ( ISNULL(@UNITUSERFLD7, '') <> '' ) 
                        BEGIN
                            --EXEC [dbo].[SP_NEXT_GEN_UGROUP_UGROUPID] 1,
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'UNITUSERFLD7' ,
                                      CAST(@UNITUSERFLD7 AS VARCHAR(12)) ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- STATUS IS NOT NULL
                END -- UPDATE UNITUSERFLD7


            IF UPDATE(UNITUSERFLD8) 
                BEGIN
                    IF ( ISNULL(@UNITUSERFLD8, '') <> '' ) 
                        BEGIN
                            --EXEC [dbo].[SP_NEXT_GEN_UGROUP_UGROUPID] 1,
                            
                            INSERT  INTO [dbo].[UGROUP]
                                    ( 
                                      [UNITID] ,
                                      [GROUPKEY] ,
                                      [GROUPCODE] ,
                                      [EFFECTIVE] ,
                                      [MODIFIEDBY]
                                    )
                            VALUES  (
                                      @UNITID ,
                                      'UNITUSERFLD8' ,
                                      CAST(@UNITUSERFLD8 AS VARCHAR(12)) ,
                                      GETDATE() ,
                                      'SYSTEM'
                                    )
                        END -- STATUS IS NOT NULL
                END -- UPDATE UNITUSERFLD8

  
                  

            SELECT  @MINTEMPUNITSID = [dbo].[TMT_INCREMENT](@MINTEMPUNITSID)
        END  -- WHILE LOOP
GO
