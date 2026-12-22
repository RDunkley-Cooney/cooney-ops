----------------------------------
--- TMT AMS from TMWSYSTEMS
---
---  CREATED 1/15/2013 MB (PCR: 8095)
----------------------------------
CREATE FUNCTION [dbo].[TMT_UNITS_WARRANTYLIFE] ( @UNITID [INTEGER] )
RETURNS @UNITS_WARRANTYLIFE TABLE
       (
        [UNITID] [INTEGER] NOT NULL
       ,[METERDEFID1] [INTEGER] NOT NULL
       ,[METERTYPE1] [VARCHAR](12) NULL
       ,[METERDESCRIP1] [VARCHAR](120) NULL
       ,[METERPHYSICAL1] [CHAR](1) NULL
       ,[METERCOMPCDKEY1] [VARCHAR](12) NULL
       ,[METERCOMPCODE1] [VARCHAR](12) NULL
       ,[METERUOM1] [VARCHAR](12) NULL
       ,[METERUOMCATEGORY1] [VARCHAR](12) NULL
       ,[METERUOMDESCRIP1] [VARCHAR](120) NULL
       ,[METERUOMTOFACTOR1] [NUMERIC](15, 6) NULL
       ,[METERUOMTOCONST1] [NUMERIC](15, 6) NULL
       ,[WARRLIFE1] [NUMERIC](15, 6) NOT NULL
       ,[METERDEFID2] [INTEGER] NOT NULL
       ,[METERTYPE2] [VARCHAR](12) NULL
       ,[METERDESCRIP2] [VARCHAR](120) NULL
       ,[METERPHYSICAL2] [CHAR](1) NULL
       ,[METERCOMPCDKEY2] [VARCHAR](12) NULL
       ,[METERCOMPCODE2] [VARCHAR](12) NULL
       ,[METERUOM2] [VARCHAR](12) NULL
       ,[METERUOMCATEGORY2] [VARCHAR](12) NULL
       ,[METERUOMDESCRIP2] [VARCHAR](120) NULL
       ,[METERUOMTOFACTOR2] [NUMERIC](15, 6) NULL
       ,[METERUOMTOCONST2] [NUMERIC](15, 6) NULL
       ,[WARRLIFE2] [NUMERIC](15, 6) NOT NULL
       ,[METERDEFID3] [INTEGER] NOT NULL
       ,[METERTYPE3] [VARCHAR](12) NULL
       ,[METERDESCRIP3] [VARCHAR](120) NULL
       ,[METERPHYSICAL3] [CHAR](1) NULL
       ,[METERCOMPCDKEY3] [VARCHAR](12) NULL
       ,[METERCOMPCODE3] [VARCHAR](12) NULL
       ,[METERUOM3] [VARCHAR](12) NULL
       ,[METERUOMCATEGORY3] [VARCHAR](12) NULL
       ,[METERUOMDESCRIP3] [VARCHAR](120) NULL
       ,[METERUOMTOFACTOR3] [NUMERIC](15, 6) NULL
       ,[METERUOMTOCONST3] [NUMERIC](15, 6) NULL
       ,[WARRLIFE3] [NUMERIC](15, 6) NOT NULL
       ,[EXPENDABLE] [CHAR](1) NULL
       )
AS 
    BEGIN

  /*  @CATEGORY	char	12	12
@DESCRIP	char	60	60
@TOFACTOR	numeric	9	15
@TOCONST	numeric	9	15

    ,[METERUOMCATEGORY1] [VARCHAR](12) NULL
    ,[METERUOMDESCRIP1] [VARCHAR](120) NULL
    ,[METERUOMTOFACTOR1] [NUMERIC](15, 6)  NULL
    ,[METERUOMTOCONST1] [NUMERIC](15, 6) NULL
    
    
    ,[METERUOMCATEGORY1] 
    ,[METERUOMDESCRIP1] 
    ,[METERUOMTOFACTOR1]
    ,[METERUOMTOCONST1]

    */
    
      INSERT  INTO @UNITS_WARRANTYLIFE
              ( 
               [UNITID]
              ,[METERDEFID1]
              ,[METERTYPE1]
              ,[METERDESCRIP1]
              ,[METERPHYSICAL1]
              ,[METERCOMPCDKEY1]
              ,[METERCOMPCODE1]
              ,[METERUOM1]
              ,[METERUOMCATEGORY1]
              ,[METERUOMDESCRIP1]
              ,[METERUOMTOFACTOR1]
              ,[METERUOMTOCONST1]
              ,[WARRLIFE1]
              ,[METERDEFID2]
              ,[METERTYPE2]
              ,[METERDESCRIP2]
              ,[METERPHYSICAL2]
              ,[METERCOMPCDKEY2]
              ,[METERCOMPCODE2]
              ,[METERUOM2]
              ,[METERUOMCATEGORY2]
              ,[METERUOMDESCRIP2]
              ,[METERUOMTOFACTOR2]
              ,[METERUOMTOCONST2]
              ,[WARRLIFE2]
              ,[METERDEFID3]
              ,[METERTYPE3]
              ,[METERDESCRIP3]
              ,[METERPHYSICAL3]
              ,[METERCOMPCDKEY3]
              ,[METERCOMPCODE3]
              ,[METERUOM3]
              ,[METERUOMCATEGORY3]
              ,[METERUOMDESCRIP3]
              ,[METERUOMTOFACTOR3]
              ,[METERUOMTOCONST3]
              ,[WARRLIFE3]
              ,[EXPENDABLE]  
              )
              SELECT  [UNITID]
                     ,ISNULL([METERDEF1],0) AS [METERDEFID1]
                     ,M1.METERTYPE AS [METERTYPE1]
                     ,M1.[DESCRIP] AS [METERDESCRIP1]
                     ,M1.[PHYSICAL] AS [METERPHYSICAL1]
                     ,M1.[COMPCDKEY] AS [METERCOMPCDKEY1]
                     ,M1.[COMPCODE] AS [METERCOMPCODE1]
                     ,M1.[METERUOM] AS [METERUOM1]
                     ,UM1.[CATEGORY] AS [METERUOMCATEGORY1]
                     ,UM1.[DESCRIP] AS [METERUOMDESCRIP1]
                     ,UM1.[TOFACTOR] AS [METERUOMTOFACTOR1]
                     ,UM1.[TOCONST] AS [METERUOMTOCONST1]
                     ,ISNULL([WARRLIFE1],0)
                     ,ISNULL([METERDEF2],0) AS [METERDEFID2]
                     ,M2.METERTYPE AS [METERTYPE2]
                     ,M2.[DESCRIP] AS [METERDESCRIP2]
                     ,M2.[PHYSICAL] AS [METERPHYSICAL2]
                     ,M2.[COMPCDKEY] AS [METERCOMPCDKEY2]
                     ,M2.[COMPCODE] AS [METERCOMPCODE2]
                     ,M2.[METERUOM] AS [METERUOM2]
                     ,UM2.[CATEGORY] AS [METERUOMCATEGORY2]
                     ,UM2.[DESCRIP] AS [METERUOMDESCRIP2]
                     ,UM2.[TOFACTOR] AS [METERUOMTOFACTOR2]
                     ,UM2.[TOCONST] AS [METERUOMTOCONST2]
                     ,ISNULL([WARRLIFE2],0)
                     ,ISNULL([METERDEF3],0) AS [METERDEFID3]
                     ,M3.METERTYPE AS [METERTYPE3]
                     ,M3.[DESCRIP] AS [METERDESCRIP3]
                     ,M3.[PHYSICAL] AS [METERPHYSICAL3]
                     ,M3.[COMPCDKEY] AS [METERCOMPCDKEY3]
                     ,M3.[COMPCODE] AS [METERCOMPCODE3]
                     ,M3.[METERUOM] AS [METERUOM3]
                     ,UM3.[CATEGORY] AS [METERUOMCATEGORY3]
                     ,UM3.[DESCRIP] AS [METERUOMDESCRIP3]
                     ,UM3.[TOFACTOR] AS [METERUOMTOFACTOR3]
                     ,UM3.[TOCONST] AS [METERUOMTOCONST3]
                     ,ISNULL([WARRLIFE3],0)
                     ,'N' AS [EXPENDABLE]
              FROM    [dbo].[UNITS] U WITH ( NOLOCK )
              LEFT OUTER JOIN [dbo].[METERDEF] M1 WITH ( NOLOCK )
              ON      U.[METERDEF1] = M1.[METERDEFID]
              LEFT OUTER  JOIN [dbo].[UOM] AS UM1 WITH ( NOLOCK )
              ON      M1.[METERUOM] = [UM1].[UOMID]
              LEFT OUTER JOIN [dbo].[METERDEF] M2 WITH ( NOLOCK )
              ON      U.[METERDEF2] = M2.[METERDEFID]
              LEFT OUTER  JOIN [dbo].[UOM] AS UM2 WITH ( NOLOCK )
              ON      M2.[METERUOM] = [UM2].[UOMID]
              LEFT OUTER JOIN [dbo].[METERDEF] M3 WITH ( NOLOCK )
              ON      U.[METERDEF3] = M3.[METERDEFID]
              LEFT OUTER  JOIN [dbo].[UOM] AS UM3 WITH ( NOLOCK )
              ON      M3.[METERUOM] = [UM3].[UOMID]
              WHERE   U.UNITID = @UNITID
              
             
             
             
             
             
      RETURN       
    END
GO
