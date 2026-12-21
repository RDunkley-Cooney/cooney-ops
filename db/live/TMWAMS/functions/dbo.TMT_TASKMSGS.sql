----------------------------------
--- TRANSMAN/SQL
--- VERSION 9.00.00 SQL SCRIPT
--- TMT900_Script15.sql
--- CREATED 08/21/2007  NNP
--- Updated 02/16/2016  RLM PTS#98967 - Added STANDMESSAGE to result
----------------------------------
-- SAMPLE USAGE
--  select * from [dbo].[TMT_TASKMSGS]()
--
CREATE  FUNCTION [dbo].[TMT_TASKMSGS] ()
RETURNS @TASKMSGSQUERY TABLE
  (
   [TASKMSGID] [INTEGER] IDENTITY(1, 1)
 , [JOBCODEID] [INTEGER] NULL
 , [JOBCODENUM] [VARCHAR](26) NULL
 , [JOBCDDESC] [VARCHAR](255) NULL
 , [JOBCODEMSGID] [INTEGER] NULL
 , [STANDMSGID] [INTEGER] NULL
 , [STDMSGNAME] [VARCHAR](60) NULL
 , [STANDMESSAGE] [VARCHAR](MAX) NULL
  )
AS
    BEGIN
      INSERT  INTO @TASKMSGSQUERY
              ([JOBCODEID]
             , [JOBCODENUM]
             , [JOBCDDESC]
             , [JOBCODEMSGID]
             , [STANDMSGID]
             , [STDMSGNAME]
             , [STANDMESSAGE])
      SELECT  J.[JOBCODEID]
            , J.[JOBCODENUM]
            , J.[DESCRIP] AS JOBCDDESC
            , M.[JOBCODEMSGID]
            , S.[STANDMSGID]
            , S.[STDMSGNAME]
            , S.[STANDMESSAGE]
      FROM    [dbo].[JOBCODES] J (NOLOCK)
      LEFT OUTER JOIN [dbo].[JOBCODEMSG] M (NOLOCK)
              ON (M.[JOBCODEID] = J.[JOBCODEID]
                  AND M.[ACTIVECODE] = 'Y')
      LEFT OUTER JOIN [dbo].[STANDMSG] S (NOLOCK)
              ON (S.[STANDMSGID] = M.[STANDARDMSGID]
                  AND S.[ACTIVECODE] = 'Y')
      GROUP BY J.[JOBCODEID]
            , J.[JOBCODENUM]
            , J.[DESCRIP]
            , M.[JOBCODEMSGID]
            , S.[STANDMSGID]
            , S.[STDMSGNAME]
            , S.[STANDMESSAGE]
      RETURN
    END
GO
