----------------------------------
---  TMT AMS from TMWSYSTEMS
--- CHANGED 04/10/2015 RA PTS 89265 Was not setting objid and objtype on insert.  ID = 3100
--- CHANGED 08/08/2013 BP PCR 8932
--- CHANGED 1/17/2012  MB PCR:
--- CHANGED 02/04/2010 SR6712:MB
--- CREATED 01/11/2010 SR6712:MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_INSPRPTDTL_INS]
    (
      @INSPRPTID INT ,
      @UNITID INT ,
      @UNITOK CHAR(1) = NULL ,
      @REMARKS VARCHAR(255) = NULL ,
      @OBJTYPE SMALLINT = NULL ,
      @OBJID INT = NULL ,
      @INSPECTTYPE VARCHAR(12) = NULL ,
      @ACTIVECODE CHAR(1) = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL ,
      @MODIFIED [DATETIME] = NULL ,
      @CALLID INT = NULL
    )
AS 
    BEGIN
        SET @UNITOK = ISNULL(@UNITOK, 'Y')
        SET @INSPECTTYPE = ISNULL(@INSPECTTYPE, 'STANDARD')

        SET @ACTIVECODE = ISNULL(@ACTIVECODE, 'Y')
        SET @MODIFIED = ISNULL(@MODIFIED, GETDATE())
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SUSER_SNAME())
        
        SET @OBJTYPE = ISNULL(@OBJTYPE, 3100)
        IF ( ISNULL(@OBJID, 0) = 0 ) 
            BEGIN
                SELECT @OBJID = ISNULL(MAX(OBJID),0) + 1 FROM dbo.INSPRPTDTL
            END


        INSERT  INTO [dbo].[INSPRPTDTL]
                ( INSPRPTID ,
                  UNITOK ,
                  REMARKS ,
                  OBJTYPE ,
                  OBJID ,
                  UNITID ,
                  INSPECTTYPE ,
                  ACTIVECODE ,
                  MODIFIEDBY ,
                  MODIFIED ,
                  CALLID
                )
        VALUES  ( @INSPRPTID ,
                  @UNITOK ,
                  @REMARKS ,
                  @OBJTYPE ,
                  @OBJID ,
                  @UNITID ,
                  @INSPECTTYPE ,
                  @ACTIVECODE ,
                  @MODIFIEDBY ,
                  @MODIFIED ,
                  @CALLID
                )
    END
GO
