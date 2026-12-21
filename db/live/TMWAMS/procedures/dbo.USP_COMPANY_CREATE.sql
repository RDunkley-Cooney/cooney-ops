----------This is working okay  needs Marc's final touches for validation etc------------------------
---  CHANGED 02/25/2015 SK PTS 86775 - was not saving OBJTYPE/OBJID
CREATE PROCEDURE [dbo].[USP_COMPANY_CREATE]
    (
      @ERRORID [INTEGER] OUTPUT ,
      @COMPANYID [VARCHAR](12) OUTPUT ,
      @OBJTYPE [INT] ,
      @OBJID [INT] ,
      @NAME [VARCHAR](30) ,
      @ADDRESS1 [VARCHAR](35) = NULL ,
      @ADDRESS2 [VARCHAR](35) = NULL ,
      @CITY [VARCHAR](20) = NULL ,
      @STATE [VARCHAR](12) ,
      @ZIPCODE [VARCHAR](16) = NULL ,
      @MAINPHONE [VARCHAR](20) = NULL ,
      @PHONEEXT [VARCHAR](6) = NULL ,
      @FAXNUMBER [VARCHAR](20) = NULL ,
      @EMAIL [VARCHAR](40) = NULL ,
      @CURRENCUOM [VARCHAR](12) = NULL ,
      @URLADDRESS [VARCHAR](254) = NULL
    )
AS 
    BEGIN
        DECLARE @MODIFIED [SMALLDATETIME]
        DECLARE @YES [CHAR](1)
        DECLARE @NO [CHAR](1)
        DECLARE @BLANK [CHAR](1)

        SET @BLANK = CHAR(32)
        SET @NO = CHAR(78)
        SET @YES = CHAR(89)
        SET @MODIFIED = GETDATE()
        SET @ERRORID = 0

        IF ( SELECT COUNT(*)
             FROM   COMPANY
             WHERE  COMPANYID = @COMPANYID
           ) = 1 
            BEGIN
                UPDATE  COMPANY
                SET     NAME = @NAME ,
                        ADDRESS1 = @ADDRESS1 ,
                        ADDRESS2 = @ADDRESS2 ,
                        CITY = @CITY ,
                        STATE = @STATE ,
                        ZIPCODE = @ZIPCODE ,
                        MAINPHONE = @MAINPHONE ,
                        PHONEEXT = @PHONEEXT ,
                        FAXNUMBER = @FAXNUMBER ,
                        EMAIL = @EMAIL ,
                        CURRENCUOM = @CURRENCUOM ,
                        URLADDRESS = @URLADDRESS ,
                        [OBJTYPE] = @OBJTYPE ,
                        [OBJID] = @OBJID
                WHERE   COMPANYID = @COMPANYID
            END
        ELSE 
            BEGIN
                INSERT  INTO COMPANY
                        ( COMPANYID ,
                          NAME ,
                          ADDRESS1 ,
                          ADDRESS2 ,
                          CITY ,
                          STATE ,
                          ZIPCODE ,
                          MAINPHONE ,
                          PHONEEXT ,
                          FAXNUMBER ,
                          EMAIL ,
                          CURRENCUOM ,
                          URLADDRESS ,
                          [OBJTYPE] ,
                          [OBJID] 
                        )
                VALUES  ( @COMPANYID ,
                          @NAME ,
                          @ADDRESS1 ,
                          @ADDRESS2 ,
                          @CITY ,
                          @STATE ,
                          @ZIPCODE ,
                          @MAINPHONE ,
                          @PHONEEXT ,
                          @FAXNUMBER ,
                          @EMAIL ,
                          @CURRENCUOM ,
                          @URLADDRESS ,
                          @OBJTYPE ,
                          @OBJID 
                        )
            END
    END
GO
