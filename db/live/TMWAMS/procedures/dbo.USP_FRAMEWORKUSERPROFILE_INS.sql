----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
--- TMT1230_Script4.sql
---
---  CREATED 3/26/2012 MB (PCR: 7964)
----------------------------------
CREATE PROCEDURE [dbo].[USP_FRAMEWORKUSERPROFILE_INS]
    (
      @ERRORID [INTEGER] OUTPUT ,
      @FRAMEWORKUSERPROFILEID [INTEGER] OUTPUT ,
      @FRAMEWORKUSERNAME [VARCHAR](256) ,
      @FRAMEWORKAPPNAME [CHAR](12) ,
      @TABLEXREFNAME [VARCHAR](256) ,
      @TABLEXREFID [INTEGER] ,
      @MODIFIEDBY [VARCHAR](40) = NULL ,
      @MODIFIED [DATETIME] = NULL
    )
AS 
    BEGIN
	  SET @ERRORID = 0  
	  SET @MODIFIEDBY     = ISNULL(@MODIFIEDBY,SUSER_SNAME())   
	  SET @MODIFIED       = ISNULL(@MODIFIED,GETDATE())
	  
	IF (@FRAMEWORKAPPNAME = 'EIS' OR @FRAMEWORKAPPNAME = 'VIS' OR @FRAMEWORKAPPNAME = 'CIS' OR @FRAMEWORKAPPNAME = 'IWS')
	 BEGIN
        INSERT  INTO [dbo].[FRAMEWORKUSERPROFILE]
                ( FRAMEWORKUSERNAME ,
                  FRAMEWORKAPPNAME ,
                  TABLEXREFNAME ,
                  TABLEXREFID ,
                  MODIFIEDBY ,
                  MODIFIED
                )
        VALUES  ( @FRAMEWORKUSERNAME ,
                  @FRAMEWORKAPPNAME ,
                  @TABLEXREFNAME ,
                  @TABLEXREFID ,
                  @MODIFIEDBY ,
                  @MODIFIED
                )	 	
	 END
	ELSE
	 BEGIN
	 	 SET @ERRORID = 999999999  -- need new error ID
	 END

	
	
	
        SET @FRAMEWORKUSERPROFILEID = @@IDENTITY
    END
GO
