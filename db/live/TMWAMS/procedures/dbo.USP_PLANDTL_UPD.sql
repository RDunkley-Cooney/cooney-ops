----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.30 SQL SCRIPT
--- TMT1230_Script5.sql
--- CHANGED  9/29/2014  RA PTS 82268
--- CHANGED  9/08/2014  RA PCR 9840
--- CHANGED 2/23/2012 MB (PCR: 7953)
--- CHANGED 05/11/2010 MB (PCR 6896)
----------------------------------
CREATE PROCEDURE [dbo].[USP_PLANDTL_UPD]
    (
      @PLANNERID [INTEGER] ,
      @PLANDTLID [INTEGER] ,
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
      @INSPRPTATTID [INTEGER] = NULL,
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
            AND @PLANDTLID > 0 
            BEGIN
                UPDATE  [dbo].[PLANDTL]
                SET     PLANNERID = @PLANNERID ,
                        PLANDTLID = @PLANDTLID ,
                        PRIORITY = @PRIORITY ,
                        SHOPID = @SHOPID ,
                        VENDORID = @VENDORID ,
                        DESCRIP = @DESCRIP ,
                        PLANSTATUS = @PLANSTATUS ,
                        ORDERTYPE = @ORDERTYPE ,
                        ORDERID = @ORDERID ,
                        DATEOPENED = @DATEOPENED ,
                        DATECLOSED = @DATECLOSED ,
                        ESTDATEIN = @ESTDATEIN ,
                        ESTDATEOUT = @ESTDATEOUT ,
                        ESTTIME = @ESTTIME ,
                        COMPCDKEY = @COMPCDKEY ,
                        COMPCODE = @COMPCODE ,
                        INSPRPTATTID = @INSPRPTATTID ,
                        MODIFIED = @MODIFIED ,
                        MODIFIEDBY = @MODIFIEDBY,
                        ESTORDERID = @ESTORDERID
                WHERE   PLANNERID = @PLANNERID
                        AND PLANDTLID = @PLANDTLID

            END

    END
GO
