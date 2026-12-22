----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
--- PCR7953.sql
--- CHANGED  9/29/2014  RA PTS 82268
--- CHANGED  9/08/2014  RA PCR 9840
--- CHANGED 2/23/2012 MB (PCR: 7953)
--- CHANGED 05/11/2010 MB (PCR 6896)
----------------------------------
CREATE PROCEDURE [dbo].[USP_PLANDTL_INS]
    (
      @PLANNERID [INTEGER] ,
      @PLANDTLID [INTEGER] OUTPUT ,
      @PRIORITY [SMALLINT] = 5 ,
      @SHOPID [VARCHAR](12) ,
      @VENDORID [VARCHAR](12) = NULL ,
      @DESCRIP [VARCHAR](512) ,
      @PLANSTATUS [VARCHAR](12) = NULL ,
      @ORDERTYPE [VARCHAR](12) = NULL ,
      @ORDERID [INTEGER] ,
      @DATEOPENED [SMALLDATETIME] = NULL ,
      @DATECLOSED [SMALLDATETIME] = NULL ,
      @ESTDATEIN [SMALLDATETIME] = NULL ,
      @ESTDATEOUT [SMALLDATETIME] = NULL ,
      @ESTTIME [NUMERIC](9, 6) = NULL ,
      @COMPCDKEY [VARCHAR](12) = NULL ,
      @COMPCODE [VARCHAR](12) = NULL ,
      @MODIFIEDBY [VARCHAR](40) = NULL ,
      @INSPRPTATTID [INTEGER] = NULL ,
      @ESTORDERID [INTEGER] = NULL
    )
AS 
    BEGIN
        DECLARE @MODIFIED [SMALLDATETIME]
        SET @MODIFIED = GETDATE()
        SET @MODIFIEDBY = ISNULL(@MODIFIEDBY, SYSTEM_USER)
        SET @DATEOPENED = ISNULL(@DATEOPENED, @MODIFIED)
        SET @PRIORITY = ISNULL(@PRIORITY, 5)
        SET @PLANSTATUS = ISNULL(UPPER(@PLANSTATUS), 'OPEN')
        SET @COMPCDKEY = UPPER(@COMPCDKEY)
        SET @COMPCODE = UPPER(@COMPCODE)
        SET @ORDERTYPE = UPPER(@ORDERTYPE)
        SET @SHOPID = UPPER(@SHOPID)
        SET @VENDORID = UPPER(@VENDORID)

        IF @PLANSTATUS = 'CLOSED'
            AND ISNULL(@DATECLOSED, '01/02/1901 00:00:00') = '01/02/1901 00:00:00' 
            BEGIN
                SET @DATECLOSED = @MODIFIED
            END


        IF @PLANNERID > 0 
            BEGIN
                IF ISNULL(@PLANDTLID, -1) = -1 
                    BEGIN
                        EXEC [dbo].[SP_NEXT_GEN_PLANDTL_PLANDTLID] 1,
                            @PLANDTLID OUTPUT
                    END


                INSERT  INTO [dbo].[PLANDTL]
                        ( PLANNERID ,
                          PLANDTLID ,
                          PRIORITY ,
                          SHOPID ,
                          VENDORID ,
                          DESCRIP ,
                          PLANSTATUS ,
                          ORDERTYPE ,
                          ORDERID ,
                          DATEOPENED ,
                          DATECLOSED ,
                          ESTDATEIN ,
                          ESTDATEOUT ,
                          ESTTIME ,
                          COMPCDKEY ,
                          COMPCODE ,
                          INSPRPTATTID ,
                          MODIFIED ,
                          MODIFIEDBY ,
                          ESTORDERID
                        )
                VALUES  ( @PLANNERID ,
                          @PLANDTLID ,
                          @PRIORITY ,
                          @SHOPID ,
                          @VENDORID ,
                          @DESCRIP ,
                          @PLANSTATUS ,
                          @ORDERTYPE ,
                          @ORDERID ,
                          @DATEOPENED ,
                          @DATECLOSED ,
                          @ESTDATEIN ,
                          @ESTDATEOUT ,
                          @ESTTIME ,
                          @COMPCDKEY ,
                          @COMPCODE ,
                          @INSPRPTATTID ,
                          @MODIFIED ,
                          @MODIFIEDBY ,
                          @ESTORDERID
                        )
            END

    END
GO
