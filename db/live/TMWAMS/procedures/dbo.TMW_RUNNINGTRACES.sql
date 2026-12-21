CREATE PROCEDURE [dbo].[TMW_RUNNINGTRACES]
AS
/**
*
* NAME:
* tmw_Runnningtraces
*
* TYPE:
* StoredProcedure
*
* DESCRIPTION:
* This procedure will return the current scripts running on the server with the exception traceid > 1
*
* RETURNS:
* traceid ,property,[value]
*
* RESULT SETS:
* traceid ,property,[value]
*
* PARAMETERS:
* none
*
*
* REFERENCES:
*
* REVISION HISTORY:
* 08/15/2012 MB Created
*
**/


SELECT  FN_TRACE_GETINFO.TRACEID ,
FN_TRACE_GETINFO.PROPERTY ,
FN_TRACE_GETINFO.[VALUE]
FROM    ::
FN_TRACE_GETINFO(DEFAULT)
WHERE TRACEID > 1
GO
