/*******************************************************************************************************************
Object Description: Get tire info

Revision History:
Date         Name             Label/PTS   Description
-----------  ---------------  ----------  ----------------------------------------
09/14/2016   Skip Kelley      WE-201222   Added CODES 1-4 to view

********************************************************************************************************************/

CREATE VIEW [dbo].[VIEW_TIRECONFIG]
AS
SELECT  TC.TIRECONFIGID
, TC.TMTCODEID
, TT.CODE AS TIRECONFIG_CODE
, TT.DESCRIP AS TIRECONFIG_DESCRIP
, TC.AXLENUMBER
, TC.AXLETYPE_TMTCODEID
, TAT.CODE AS AXLETYPE_CODE
, TAT.DESCRIP AS AXLETYPE_DESCRIP
, TC.SEQ
, TC.POSITION
, PC.POSITIONID
, PC.DESCRIP AS POSITION_DESCRIP
, TC.ACTIVECODE
, TC.MODIFIEDBY
, TC.MODIFIED
, TT.CODE1
, TT.CODE2
, TT.CODE3
, TT.CODE4
FROM    dbo.TIRECONFIG TC
INNER JOIN dbo.TMTCODES TT
ON TC.TMTCODEID = TT.TMTCODEID
INNER JOIN dbo.POSITNCODE PC
ON TC.POSITION = PC.POSITION
LEFT OUTER JOIN dbo.TMTCODES TAT
ON TC.AXLETYPE_TMTCODEID = TAT.TMTCODEID
GO
