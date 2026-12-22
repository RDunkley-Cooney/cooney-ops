-------------------------------
---       TRANSMAN/SQL
---       VERSION 12.30.00 SQL SCRIPT
----    TMT1230_Script4.sql
---    
---   CHANGED 1/24/2012  JL PCR: 7962
---   CREATED 01/11/2012 JL ---
-------------------------------
CREATE  PROCEDURE [USP_IES_COMPANY_INTEGRATION_XREF_DEL]
    (
      @CODE VARCHAR(12) ,
      @ACCOUNTINGCODE [VARCHAR](12)
    )
AS 
    BEGIN

        DELETE  FROM [dbo].[INTEGRATION_XREF] 
        WHERE   [TMTVALUE] = @CODE
        
        
        IF (SELECT COUNT(1)
            FROM [dbo].[INTEGRATION_XREF] 
            WHERE [EXTVALUE] = @ACCOUNTINGCODE) = 0
        BEGIN        
          DELETE  FROM [dbo].[INTEGRATION_XREF] 
          WHERE   [TMTVALUE] = @ACCOUNTINGCODE        
        END
        
        
        
    END
GO
