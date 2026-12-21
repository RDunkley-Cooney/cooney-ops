---------------------------------------------------------------

-- PROVIDES USP_SAVE_QUERY_TO_FILE
-- REQUIRES none
-- MINVERSION 18.2.2

--- Object Description:
--- Saves the input query to a file as specified by the input parameters
--- This requires XP_CMDSHELL to be turned on:
--- EXEC sp_configure'xp_cmdshell', 1
--- GO
--- EXEC sp_configure 'show advanced options', 1
--- GO
--- RECONFIGURE WITH OVERRIDE
--- GO
--- Revision History:
--- Date         Name             Label/PTS    Description
--- -----------  ---------------  ----------  ----------------------------------------
--- 10/03/2018   Josh Peck        AM-302630   Changed to restore input parameter order to be Output file, file path (data path), query
--- 07/11/2018   Skip Kelley      WE-216921   Changed to replace DTS package
--- 06/22/2017   Josh Peck        P027963     Created SP to save items to file
---------------------------------------------------------------

CREATE PROCEDURE [dbo].[USP_SAVE_QUERY_TO_FILE] ( @OutputFile NVARCHAR(1000), @DATA_PATH NVARCHAR(1000), @Query NVARCHAR(128))
AS
BEGIN
DECLARE @bcpCommand NVARCHAR(1000)

IF PATINDEX( '%:\%', @DATA_PATH ) = 0
BEGIN
SELECT @DATA_PATH = @DATA_PATH + '\'
END

SET @bcpCommand = N'bcp "' + @Query + N' " queryout "'
SET @bcpCommand = @bcpCommand + @DATA_PATH + @OutputFile + N'" -c -S ' + ( SELECT CONVERT( sysname, SERVERPROPERTY( 'servername' ))) + N' -T -t","'

--PRINT @bcpCommand
EXEC master..xp_cmdshell @bcpCommand
END;
GO
