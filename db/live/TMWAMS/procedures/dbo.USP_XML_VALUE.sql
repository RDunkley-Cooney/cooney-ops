----------------------------------
---  TMT AMS from TMWSYSTEMS
--- CHANGED 04/09/2009 MB
--- CHANGED 04/05/2009 JP
--- CREATED 04/03/2009 MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_XML_VALUE]
(
@XML             [NVARCHAR] (1000),
@VALUE           [VARCHAR]  (1000),
@ROWPATTERN      [NVARCHAR] (40)
)
AS
BEGIN
DECLARE @SQL   NVARCHAR(4000)
DECLARE @IDOC  [INT]
-- Execute a SELECT statement that uses the OPENXML rowset provider.
SET @SQL = N' DECLARE @idoc int EXEC sp_xml_preparedocument @idoc OUTPUT, @LOCALXML   SELECT    * FROM OPENXML (@idoc ,'''+@ROWPATTERN +''',1)
WITH ('+@VALUE+') ; EXEC SP_XML_REMOVEDOCUMENT @IDOC'

EXEC SP_EXECUTESQL @SQL,N'@LOCALXML  VARCHAR(1000)',@XML


END
GO
