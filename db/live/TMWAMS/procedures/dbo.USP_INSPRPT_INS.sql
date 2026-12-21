----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CHANGED 04/07/2015 RA PTS 87532 Was not setting objid correctly
--- CHANGED 03/14/2015 RA PTS 87532 Was not setting objid and objtype on insert.  ID = 3000
--- CHANGED 11/7/2012  MB PCR:8179
--- CHANGED 1/17/2012  MB PCR:
--- CHANGED 02/04/2010 SR6712:MB
--- CREATED 01/11/2010 SR6712:MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_INSPRPT_INS]
    (
      @INSPRPTID INT OUTPUT ,
      @INSPRPTNUM CHAR(12) ,
      @INSPECTDATE DATETIME ,
      @DRIVERID CHAR(12) = NULL ,
      @EMPID CHAR(12) ,
      @ALLOK CHAR(1) = 'N' ,
      @REMARKS VARCHAR(255) = NULL ,
      @OBJTYPE SMALLINT = NULL ,
      @OBJID INT = NULL ,
      @DRIVERNUM VARCHAR(12) = NULL ,
      @INSPTUSRFLD1 [VARCHAR](12) = NULL ,
      @INSPTUSRFLD2 [VARCHAR](12) = NULL ,
      @INSPTUSRFLD3 [VARCHAR](12) = NULL ,
      @INSPTUSRFLD4 [VARCHAR](12) = NULL ,
      @INSPTUSRFLD5 [VARCHAR](12) = NULL ,
      @INSPTUSRFLD6 [VARCHAR](12) = NULL ,
      @INSPTUSRFLD7 [VARCHAR](12) = NULL ,
      @INSPTUSRFLD8 [VARCHAR](12) = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL
    )
AS 
    BEGIN
        DECLARE @MODIFIED SMALLDATETIME
        DECLARE @BLANK [CHAR](1)

        SET @ALLOK = UPPER(ISNULL(@ALLOK, 'N'))
        SET @MODIFIEDBY = UPPER(ISNULL(@MODIFIEDBY, SUSER_SNAME()))
        SET @MODIFIED = GETDATE()
        SET @OBJTYPE = ISNULL(@OBJTYPE, 3000)
        IF ( ISNULL(@OBJID, 0) = 0 ) 
            BEGIN
                SELECT @OBJID = ISNULL(MAX(OBJID),0) + 1 FROM dbo.INSPRPT
            END

        IF ISNULL(@INSPRPTID, -1) = -1 
            BEGIN
                EXEC [dbo].[SP_NEXT_GEN_INSPRPT_INSPRPTID] 1,
                    @INSPRPTID OUTPUT
            END

        IF ISNULL(@INSPRPTNUM, '') = '' 
            SET @INSPRPTNUM = CAST(@INSPRPTID AS [VARCHAR](12))


        INSERT  INTO [dbo].[INSPRPT]
                ( INSPRPTID ,
                  INSPRPTNUM ,
                  INSPECTDATE ,
                  DRIVERID ,
                  EMPID ,
                  ALLOK ,
                  REMARKS ,
                  OBJTYPE ,
                  [OBJID] ,
                  DRIVERNUM ,
                  INSPTUSRFLD1 ,
                  INSPTUSRFLD2 ,
                  INSPTUSRFLD3 ,
                  INSPTUSRFLD4 ,
                  INSPTUSRFLD5 ,
                  INSPTUSRFLD6 ,
                  INSPTUSRFLD7 ,
                  INSPTUSRFLD8 ,
                  [MODIFIED] ,
                  [MODIFIEDBY]
                )
        VALUES  ( @INSPRPTID ,
                  @INSPRPTNUM ,
                  @INSPECTDATE ,
                  @DRIVERID ,
                  @EMPID ,
                  @ALLOK ,
                  @REMARKS ,
                  @OBJTYPE ,
                  @OBJID ,
                  @DRIVERNUM ,
                  @INSPTUSRFLD1 ,
                  @INSPTUSRFLD2 ,
                  @INSPTUSRFLD3 ,
                  @INSPTUSRFLD4 ,
                  @INSPTUSRFLD5 ,
                  @INSPTUSRFLD6 ,
                  @INSPTUSRFLD7 ,
                  @INSPTUSRFLD8 ,
                  @MODIFIED ,
                  @MODIFIEDBY
                )
    END
GO
