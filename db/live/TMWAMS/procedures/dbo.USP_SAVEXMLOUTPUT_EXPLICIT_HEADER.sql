----------------------------------  
--- Transman/SQL    
---  
--- 
--- Created 02/02/2015  Mario A PTS - 85980 - XML Output with compressed Header    
----------------------------------
CREATE PROCEDURE [dbo].[USP_SAVEXMLOUTPUT_EXPLICIT_HEADER]
    (
      @SQL [NVARCHAR](4000) ,
      @PATH [VARCHAR](255) ,
      @FILENAME [VARCHAR](100) ,
      @HEADER [NVARCHAR](100) = NULL
    )
AS 
    BEGIN
        DECLARE @OBJFILESYSTEM [INT]
        DECLARE @OBJTEXTSTREAM [INT]
        DECLARE @OBJERROROBJECT [INT]
        DECLARE @STRERRORMESSAGE [VARCHAR](1000)
        DECLARE @COMMAND [VARCHAR](1000)
        DECLARE @HR [INT]
        DECLARE @FILEANDPATH [VARCHAR](80)
        DECLARE @STRING [XML]
        DECLARE @STARTHEADER [NVARCHAR](100)
        DECLARE @ENDHEADER [NVARCHAR](100)
        DECLARE @SOURCE [VARCHAR](255)
        DECLARE @DESCRIPTION [VARCHAR](255)
        DECLARE @HELPFILE [VARCHAR](255)
        DECLARE @HELPID [INT]
  
        SET NOCOUNT ON
  
        IF @HEADER IS NULL 
            BEGIN
                SET @STARTHEADER = ''
                SET @ENDHEADER = ''
            END
        ELSE 
            BEGIN
                SET @STARTHEADER = '<' + ISNULL([dbo].[TMT_TRIM](@HEADER),
                                                'UNKNOWN') + '>'
                SET @ENDHEADER = '</' + ISNULL([dbo].[TMT_TRIM](@HEADER),
                                               'UNKNOWN') + '>'
            END
  
        IF PATINDEX('%FOR XML AUTO, ELEMENTS%', @SQL) = 0 
            BEGIN              
                SET @SQL = @SQL + ' FOR XML AUTO, ELEMENTS' 
            END
  
        SET @SQL = N'SET @DOCOUT =  (' + @SQL + ')'
        EXEC SP_EXECUTESQL @SQL, N'@DOCOUT XML OUTPUT',
            @DOCOUT = @STRING OUTPUT  
        SELECT  @STRING = ( @STARTHEADER + CAST(@STRING AS VARCHAR(MAX))
                            + @ENDHEADER )
        SELECT  @STRERRORMESSAGE = 'OPENING THE FILE SYSTEM OBJECT'
        EXECUTE @HR = SP_OACREATE 'SCRIPTING.FILESYSTEMOBJECT',
            @OBJFILESYSTEM OUT
  
        IF RIGHT(@PATH, 1) <> '\' 
            BEGIN 
                SET @PATH = @PATH + '\'  
            END
   
        IF PATINDEX('%:\%', @FILENAME) = 0 
            BEGIN   
                SELECT  @FILEANDPATH = @PATH + @FILENAME
            END
        ELSE 
            BEGIN
                SELECT  @FILEANDPATH = @FILENAME
            END
  
        IF @HR = 0 
            SELECT  @OBJERROROBJECT = @OBJFILESYSTEM ,
                    @STRERRORMESSAGE = 'CREATING FILE "' + @FILEANDPATH + '"'
        IF @HR = 0 
            EXECUTE @HR = SP_OAMETHOD @OBJFILESYSTEM, 'CREATETEXTFILE',
                @OBJTEXTSTREAM OUT, @FILEANDPATH, 2, TRUE
  
        IF @HR = 0 
            SELECT  @OBJERROROBJECT = @OBJTEXTSTREAM ,
                    @STRERRORMESSAGE = 'WRITING TO THE FILE "' + @FILEANDPATH
                    + '"'
        IF @HR = 0 
            EXECUTE @HR = SP_OAMETHOD @OBJTEXTSTREAM, 'WRITE', NULL, @STRING
       
        IF @HR = 0 
            SELECT  @OBJERROROBJECT = @OBJTEXTSTREAM ,
                    @STRERRORMESSAGE = 'CLOSING THE FILE "' + @FILEANDPATH
                    + '"'
        IF @HR = 0 
            EXECUTE @HR = SP_OAMETHOD @OBJTEXTSTREAM, 'CLOSE'
  
        IF @HR <> 0 
            BEGIN
                EXECUTE SP_OAGETERRORINFO @OBJERROROBJECT, @SOURCE OUTPUT,
                    @DESCRIPTION OUTPUT, @HELPFILE OUTPUT, @HELPID OUTPUT
                SELECT  @STRERRORMESSAGE = 'ERROR WHILST '
                        + COALESCE(@STRERRORMESSAGE, 'DOING SOMETHING') + ', '
                        + COALESCE(@DESCRIPTION, '')
                RAISERROR (@STRERRORMESSAGE,16,1)
            END

        EXECUTE SP_OADESTROY @OBJTEXTSTREAM
        EXECUTE SP_OADESTROY @OBJTEXTSTREAM
    END
GO
