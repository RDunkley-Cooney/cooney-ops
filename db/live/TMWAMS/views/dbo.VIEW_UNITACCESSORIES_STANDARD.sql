CREATE  VIEW [dbo].[VIEW_UNITACCESSORIES_STANDARD]
AS
----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
--- TMT1230_Script03.sql
--- CREATED 02/15/2012  NNP
----------------------------------
SELECT  UA.[UNITACCESSORIESID] ,
        UA.[PARTTYPE] ,
        UA.[DESCRIP] ,
        UA.[SERIALNUMBER] ,
        UA.[INSERVICE] ,
        UA.[QUANTITY] ,
        UA.[EXPIRED] ,
        UA.[ACTIVECODE] ,
        UA.[UNITID] ,
        UA.[ORDERID] ,
        UA.[PARTID] ,
        UA.[LINEID] ,
        P.[PARTNUMBER] ,
        P.[COMPCODE] ,
        O.[ORDERNUM] ,
        O.[ORDERTYPE]
FROM    [dbo].[UNITACCESSORIES] UA WITH ( NOLOCK )
        JOIN [dbo].[PARTS] P WITH ( NOLOCK ) ON P.[PARTID] = UA.[PARTID]
        LEFT OUTER JOIN [dbo].[ORDERS] O WITH ( NOLOCK ) ON O.[ORDERID] = UA.[ORDERID]
WHERE   UA.[PARTTYPE] <> 'TIRE'
GO
