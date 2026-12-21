----------------------------------  
---  TMT AMS from TMWSYSTEMS
--- VERSION 9.30 SQL SCRIPT
--- TMT930_Script2.sql
--- CHANGED 06/27/2008 MB
--- CHANGED 01/26/2007 MB
--- CHANGED 02.14.01-2 MB
----------------------------------
CREATE  PROCEDURE [dbo].[SP_SUM_UTIL_UMETERID]
@UNITID [INTEGER],
@UMETERID [INTEGER],
@READDAY [DATETIME], /*(02.14.2001-2)*/
@ENDDAY [DATETIME], /*(02.14.2001-2)*/
@UNITUTIL [NUMERIC](15, 6) OUTPUT /*(02.14.2001-1)*/

AS
BEGIN
SELECT @UNITUTIL = ISNULL([dbo].[TMT_UNIT_UTILIZATION](  @UNITID,
                                                          NULL,
                                                          @UMETERID,
                                                          @READDAY,
                                                          @ENDDAY),0)

END
GO
