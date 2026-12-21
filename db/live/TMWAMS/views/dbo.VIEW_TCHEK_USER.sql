CREATE VIEW [dbo].[VIEW_TCHEK_USER]
AS
    ----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CHANGED 4/16/2015 RA PTS 85668 - Was not returning correct value for User for T-Chek
---  CREATED 5/22/2013 MB (PCR: 8122)
----------------------------------
SELECT  V1.[INTEGRATIONID] ,
        V1.[DISPLAYNAME] ,
        V1.[INTCONFID] ,
        V1.[INTMAPTYPE] ,
        V1.[INTMAPPING] ,
        V1.[INTSECTION] ,
        V1.[INTKEY] ,
        V1.[INTVALUE] ,
        ISU.[INTEGRATION_SHOP_USERSID] ,
        ISU.[SHOP_ID] ,
        S.[SHOPID] ,
        [dbo].[TMT_USERS_FULLUSERNAME](U.USERSID) AS USERNAME ,
        U.[USERSID]
FROM    ( SELECT    [I].[INTEGRATIONID] ,
                    I.[DISPLAYNAME] ,
                    IC.[INTCONFID] ,
                    IC.[INTMAPTYPE] ,
                    CAST(IC.[INTMAPPING] AS [INTEGER]) AS [INTMAPPING] ,
                    IC.[INTSECTION] ,
                    IC.[INTKEY] ,
                    IC.[INTVALUE]
          FROM      [dbo].[INTEGRATION] AS I
                    INNER JOIN [dbo].[INTEGRATION_CONF] AS IC ON [I].[INTEGRATIONID] = [IC].[INTEGRATIONID]
                                                              AND I.[INTNAME] = 'TCHEK'
                                                              AND IC.[INTMAPTYPE] = 'U'
                                                              AND I.[ACTIVECODE] = 'Y'
        ) AS V1
        LEFT OUTER JOIN [dbo].[INTEGRATION_SHOP_USERS] AS ISU WITH ( NOLOCK ) ON V1.[INTEGRATIONID] = [V1].[INTEGRATIONID]
                                                              AND ISU.[USERSID] = V1.[INTMAPPING]
        LEFT OUTER JOIN [dbo].[SHOP] S WITH ( NOLOCK ) ON S.[ACTIVECODE] = 'Y'
                                                     AND ISU.[SHOP_ID] = S.[SHOP_ID]
        LEFT OUTER JOIN [dbo].[USERS] U WITH ( NOLOCK ) ON U.[ACTIVECODE] = 'Y'
                                                      AND ISU.[USERSID] = U.[USERSID];
GO
