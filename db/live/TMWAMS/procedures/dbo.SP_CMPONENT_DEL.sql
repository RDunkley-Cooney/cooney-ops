----------------------------------
--- TRANSMAN / SQL
--- VERSION 8.10.00 SQL SCRIPT
--- TMT810_Script1.sql
--- CREATED  01/23/2006  MB
----------------------------------
CREATE PROCEDURE [dbo].[SP_CMPONENT_DEL]
(
@CODEKEY VARCHAR(12), 
@CODE VARCHAR(12)
)
AS

BEGIN
DECLARE @NUMROWS INT
DECLARE @CHILD VARCHAR(24)
SET @CODE = UPPER(@CODE)

        SELECT @NUMROWS = COUNT(1)
        FROM  [dbo].[ORDERSEC] O (NOLOCK)
        WHERE   O.[COMPCODE] LIKE @CODE+'%'
        SET @CHILD = 'ORDERSEC'
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[ORDERLN] O(NOLOCK)
            WHERE   O.[COMPCODE] LIKE @CODE+'%'                  
            SET @CHILD = 'ORDERLN'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[CAUSECDMAP] C(NOLOCK)
            WHERE C.[CODE] LIKE @CODE+'%'                  
            SET @CHILD = 'CAUSECDMAP'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[POSITNMAP] P(NOLOCK)
            WHERE P.[CODE] LIKE @CODE+'%'
            SET @CHILD = 'POSITNMAP'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[COMPLTMAP] C(NOLOCK)
            WHERE C.[CODE] LIKE @CODE+'%'                  
            SET @CHILD = 'COMPLTMAP'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[CORRECTMAP] C(NOLOCK)
            WHERE C.[CODE] LIKE @CODE+'%'                  
            SET @CHILD = 'CORRECTMAP'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[DIAGFTER] DI(NOLOCK)
            WHERE DI.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'DIAGFTER'
        END
        
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[FLUIDSDEF] F(NOLOCK)
            WHERE F.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'FLUIDSDEF'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[METERDEF] M(NOLOCK)
            WHERE M.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'METERDEF'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[STDPMDEF] S(NOLOCK)
            WHERE S.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'STDPMDEF'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[CUSTSPEC] C(NOLOCK)
            WHERE C.[CODE] LIKE @CODE+'%'                  
            SET @CHILD = 'CUSTSPEC'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[ITEM] I(NOLOCK)
            WHERE I.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'ITEM'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[PARTS] P(NOLOCK)
            WHERE P.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'PARTS'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[PMFACTOR] P(NOLOCK)
            WHERE P.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'PMFACTOR'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[PMSCHED] P(NOLOCK)
            WHERE P.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'PMSCHED'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[PTCOMPMU] P(NOLOCK)
            WHERE P.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'PTCOMPMU'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[ROPKFTER] R(NOLOCK)
            WHERE R.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'ROPKFTER'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[UASSEM] U(NOLOCK)
            WHERE U.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'UASSEM'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[UEXTWARR] U(NOLOCK)
            WHERE U.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'UEXTWARR'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[VMRSPARTX] V(NOLOCK)
            WHERE V.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'VMRSPARTX'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[INSPFIELDS] I(NOLOCK)
            WHERE I.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'INSPFIELDS'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[PLANDTL] P(NOLOCK)
            WHERE P.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'PLANDTL'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[PSEXPIRE] P(NOLOCK)
            WHERE P.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'PSEXPIRE'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[JOBCODES] J(NOLOCK)
            WHERE J.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'JOBCODES'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[VENDORITEM] V(NOLOCK)
            WHERE V.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'VENDORITEM'
        END
                
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[ITEMREQ] I(NOLOCK)
            WHERE I.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'ITEMREQ'
        END
        
        IF (@NUMROWS = 0)
        BEGIN
            SELECT @NUMROWS = COUNT(1)
            FROM [dbo].[ITEMPURREQ] I(NOLOCK)
            WHERE I.[COMPCODE] LIKE @CODE+'%'
            SET @CHILD = 'ITEMPURREQ'
        END


        IF (@NUMROWS = 0)
        BEGIN
          BEGIN TRANSACTION

          IF @CODEKEY = '0031'
            BEGIN
              DELETE FROM [dbo].[CMPONENT] WHERE [CODE] LIKE @CODE+'%'
            END

          IF @CODEKEY = '0032'
            BEGIN
              DELETE FROM [dbo].[CMPONENT] WHERE [CODE] LIKE @CODE+'%' AND (@CODEKEY = '0032' OR @CODEKEY = '0033')
            END

          IF @CODEKEY = '0033'
            BEGIN
              DELETE FROM [DBO].[CMPONENT] WHERE [CODE] LIKE @CODE+'%' AND @CODEKEY = '0033'
            END

          COMMIT TRANSACTION
        END
        ELSE
        IF (@NUMROWS > 0)
        BEGIN
            /* CAN NOT DELETE CODE IF CODE IS IN USE */
            DECLARE @VALUE VARCHAR(30)
            DECLARE @PARENT VARCHAR(50)
            DECLARE @TRIGGER VARCHAR(50)
            SET @PARENT = 'CMPONENT'
            SET @TRIGGER = 'SP_CMPONENT_DEL'
            SET @VALUE = ('CODE')
            RAISERROR(53124,16,1,@PARENT,@VALUE,@CHILD,@TRIGGER)
                IF @@TRANCOUNT <= 1
                    BEGIN
                        ROLLBACK TRANSACTION
                    END
            RETURN
        END
END
GO
