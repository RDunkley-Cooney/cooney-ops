---------------------------------------------------------------
-- PROVIDES USP_INTERFACE_COPY_FILE
-- REQUIRES none
-- MINVERSION 18.2
--- Revision History:
--- Date         Name             Jira        Description
--- -----------  ---------------  ----------  ----------------------------------------
--- 07/10/2018   Skip Kelley      WE-216921   Copy a file from one directory to another
---------------------------------------------------------------

CREATE PROCEDURE [dbo].[USP_INTERFACE_COPY_FILE] ( @SOURCE_PATH [VARCHAR](255), @DESTINATION_PATH [VARCHAR](255))
AS
BEGIN
DECLARE @hr INT
DECLARE @obj INT
DECLARE @src VARCHAR(256)
DECLARE @desc VARCHAR(256)
DECLARE @res INT

EXEC @hr = sp_OACreate 'Scripting.FileSystemObject'
, @obj OUT

IF @hr <> 0
BEGIN
EXEC sp_OAGetErrorInfo @obj
, @src OUT
, @desc OUT

SELECT CONVERT( VARBINARY(4), @hr ) AS hr
, @src                         AS Source
, @desc                        AS Description

EXEC sp_OADestroy @obj

RETURN
END

EXEC @hr = sp_OAMethod @obj
, 'CopyFile'
, NULL
, @SOURCE_PATH
, @DESTINATION_PATH

IF @hr <> 0
BEGIN
SELECT 'ERROR COPYING FILE'

EXEC sp_OAGetErrorInfo @obj
, @src OUT
, @desc OUT

SELECT CONVERT( VARBINARY(4), @hr ) AS hr
, @src                         AS Source
, @desc                        AS Description

EXEC sp_OADestroy @obj

RETURN
END

EXEC sp_OADestroy @obj
END
GO
