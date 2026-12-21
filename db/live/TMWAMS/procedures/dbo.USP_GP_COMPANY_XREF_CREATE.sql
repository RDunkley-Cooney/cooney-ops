----------------------------------
---       TRANSMAN/SQL
--- VERSION 12.30.00 SQL SCRIPT
--- TMT1230_Script4.sql
---
---  CREATED 02/16/2012 JL
----------------------------------
----------------------------------
CREATE PROCEDURE [dbo].[USP_GP_COMPANY_XREF_CREATE]
    (
      @CODE [VARCHAR](12) ,
      @COMPANYXREF [VARCHAR](24),
      @ACCOUNT VARCHAR(24) = NULL,
      @INTEGRATIONTYPENAME [VARCHAR](24) = NULL
    )
AS 
    BEGIN
    DECLARE @INTEGRATIONACCOUNTINGID INTEGER
     
     SET @INTEGRATIONTYPENAME = ISNULL(@INTEGRATIONTYPENAME,'DIV:GPCOMP')
     IF @ACCOUNT IS NOT NULL
     BEGIN
        UPDATE GRPCODES SET CODE1 = @ACCOUNT WHERE   CODEKEY = 'DIVISION' AND CODE = @CODE
		END
    SELECT  @INTEGRATIONACCOUNTINGID = INTEGRATIONID
    FROM    INTEGRATION
    WHERE   INTNAME = 'ACCOUNTING'

        IF NOT EXISTS ( SELECT  TMTVALUE
                        FROM    INTEGRATION_XREF
                        WHERE   TMTVALUE = @CODE
                                AND TYPE = @INTEGRATIONTYPENAME
                                AND [INTEGRATIONID] = @INTEGRATIONACCOUNTINGID ) 
            BEGIN
                INSERT  INTO [dbo].[INTEGRATION_XREF]
                        ( [TMTVALUE] ,
                          [EXTVALUE] ,
                          [TYPE] ,
                          [INTEGRATIONID]
                        )
                VALUES  ( @CODE ,
                          UPPER(@COMPANYXREF) ,
                          @INTEGRATIONTYPENAME ,
                          @INTEGRATIONACCOUNTINGID
                        )
            END
        ELSE 
            BEGIN
                UPDATE  [dbo].[INTEGRATION_XREF]
                SET     [EXTVALUE] = UPPER(@COMPANYXREF) ,
                        [INTEGRATIONID] = @INTEGRATIONACCOUNTINGID
                WHERE   TMTVALUE = @CODE
                        AND TYPE = @INTEGRATIONTYPENAME
                        AND [INTEGRATIONID] = @INTEGRATIONACCOUNTINGID
            END

    END
GO
