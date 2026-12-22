----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  MODIFIED 07/13/2015 BD Fixed hard-coded integration id.
---  CREATED 5/14/2015 BH (PTS 89297) Generate customer exception report data
----------------------------------
CREATE PROCEDURE [dbo].[USP_CUSTOMER_EXCEPTION_DATA]
AS
    BEGIN
	-- SET NOCOUNT ON added to prevent extra result sets from
	-- interfering with SELECT statements.
        SET ARITHABORT ON;
        SET NOCOUNT ON;

        DECLARE @INTID INT;
        SET @INTID = ( SELECT   [INTEGRATIONID]
                       FROM     [dbo].[INTEGRATION] WITH ( NOLOCK )
                       WHERE    [INTNAME] = 'MICH_CUST'
                     )

        SELECT  IM.MESSAGEXML.value('(/CUSTOMERXML/action)[1]', 'varchar(1)') [Action] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/name)[1]', 'varchar(60)') [Name] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/custtype)[1]',
                                    'varchar(12)') [Customer Type] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/address1)[1]',
                                    'varchar(35)') Address1 ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/address2)[1]',
                                    'varchar(35)') Address2 ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/city)[1]', 'varchar(20)') City ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/state)[1]', 'varchar(12)') [State] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/zipcode)[1]', 'varchar(16)') [Zip Code] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/mainphone)[1]',
                                    'varchar(20)') [Main Phone] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/email)[1]', 'varchar(254)') Email ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/reqpono)[1]', 'varchar(1)') [Requires PO Num] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/customername)[1]',
                                    'varchar(12)') [Customer Name] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/custid)[1]', 'varchar(15)') [Customer ID] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/currencuom)[1]',
                                    'varchar(12)') [Currency UoM] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/homeoffice)[1]',
                                    'varchar(24)') [Home Office] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/billto)[1]', 'varchar(24)') [Bill To] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/extcustid)[1]',
                                    'varchar(24)') [Ext Cust ID] ,
                IM.MESSAGEXML.value('(/CUSTOMERXML/processinfo)[1]',
                                    'varchar(MAX)') [Process Info]
        FROM    dbo.INTEGRATION_MESSAGE IM
        WHERE   UPPER(IM.MESSAGEXML.value('(/CUSTOMERXML/success)[1]',
                                          'varchar(1)')) = 'N'
                AND IM.INTEGRATIONID = @INTID;
    END;
GO
