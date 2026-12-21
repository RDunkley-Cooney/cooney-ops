----------------------------------
---  TMT AMS from TMWSYSTEMS
--- Changed 05/19/2015 RA PTS 90815 : Was not returning accounting Structures if they where being used.
---                                   Used by WS : GETGLExpenseByKey 
--- created 10/07/2010 JA
----------------------------------
CREATE FUNCTION [dbo].[TMT_DOC_GL_VRO_EXPENSES] ( @DOCID [INT] )
RETURNS @RESULT_TBL TABLE
    (
      [DOCID] [INT] NULL ,
      [ACCOUNTID] [VARCHAR](75) NULL ,
      [AMOUNT] [DECIMAL](15, 6) NULL ,
      [TRAN_TYPE] [CHAR](1) NULL ,
      [AMOUNT_UOM] [VARCHAR](12) NULL ,
      [LINETYPE] [VARCHAR](12) NULL ,
      [CHGCATEG] [VARCHAR](12) NULL ,
      [DESCRIP] [VARCHAR](40) NULL
    )
AS
    BEGIN
        DECLARE @ORDERID [INT];
        DECLARE @SUBTYPE [VARCHAR](12);
        DECLARE @GLBVALUE [CHAR](1);
        DECLARE @VROFLAG [INT];
        IF ISNULL(@DOCID, -1) <> -1
            BEGIN
                SET @VROFLAG = 0;
                SELECT  @ORDERID = [ORDERID]
                FROM    [dbo].[ACCTTRANORDER]
                WHERE   [DOCID] = @DOCID;
                SELECT  @SUBTYPE = [dbo].[TMT_ORDER_SUBTYPE](@ORDERID);
                IF @SUBTYPE = 'VENDOR RO'
                    BEGIN
                        SELECT  @GLBVALUE = [GLBVALUE]
                        FROM    [dbo].[GLOBALS]
                        WHERE   [GLBMAPTYPE] = 'C'
                                AND [GLBMAPPING] = 'TMT'
                                AND [GLBSECTION] = 'GLOBALS'
                                AND [GLBKEY] = 'APVROMIX';
                        SET @GLBVALUE = ISNULL(@GLBVALUE, 'N');
                        IF @GLBVALUE = 'Y'
                            SET @VROFLAG = 1;
                        ELSE
                            SET @VROFLAG = 0;
                    END;

--normal
                IF @VROFLAG = 0
                    BEGIN
                        INSERT  INTO @RESULT_TBL
                                ( [DOCID] ,
                                  [ACCOUNTID] ,
                                  [AMOUNT] ,
                                  [TRAN_TYPE] ,
                                  [AMOUNT_UOM] ,
                                  [LINETYPE] ,
                                  [CHGCATEG] ,
                                  [DESCRIP]
                                )
                                SELECT  GL.[DOCID] ,
                                        CASE ISNULL(GL.ACCOUNTSTRUCT, '')
                                          WHEN ''
                                          THEN LTRIM(RTRIM(GL.[ACCOUNTID]))
                                          ELSE LTRIM(RTRIM(GL.[ACCOUNTSTRUCT]))
                                        END AS ACCOUNTID ,
                                        GL.[AMOUNT] ,
                                        GL.[TRAN_TYPE] ,
                                        ATO.[AMOUNT_UOM] ,
                                        GL.[LINETYPE] ,
                                        GL.[CHGCATEG] ,
                                        GL.[DESCRIP]
                                FROM    [dbo].[ACCTTRANGL] GL
                                        JOIN [dbo].[ACCTTRANORDER] ATO ON GL.[DOCID] = @DOCID
                                                              AND ATO.[DOCID] = @DOCID
                                WHERE   GL.[DOCID] = @DOCID;
                    END; --normal

--vroflag
                ELSE
                    IF @VROFLAG = 1
                        BEGIN
                            INSERT  INTO @RESULT_TBL
                                    ( [DOCID] ,
                                      [ACCOUNTID] ,
                                      [AMOUNT] ,
                                      [TRAN_TYPE] ,
                                      [AMOUNT_UOM] ,
                                      [LINETYPE] ,
                                      [CHGCATEG] ,
                                      [DESCRIP]
                                    )
                                    SELECT  GL.[DOCID] ,
                                            CASE ISNULL(GL.ACCOUNTSTRUCT, '')
                                              WHEN ''
                                              THEN LTRIM(RTRIM(GL.[ACCOUNTID]))
                                              ELSE LTRIM(RTRIM(GL.[ACCOUNTSTRUCT]))
                                            END AS ACCOUNTID ,
                                            GL.[AMOUNT] ,
                                            GL.[TRAN_TYPE] ,
                                            ATO.[AMOUNT_UOM] ,
                                            GL.[LINETYPE] ,
                                            GL.[CHGCATEG] ,
                                            GL.[DESCRIP]
                                    FROM    [dbo].[ACCTTRANGL] GL
                                            JOIN [dbo].[ACCTTRANORDER] ATO ON ATO.[DOCID] = @DOCID
                                            JOIN [dbo].[ORDERLN] OL ON OL.[ORDERID] = ATO.[ORDERID]
                                                              AND OL.[LINEID] = GL.[LINEID]
                                    WHERE   GL.[DOCID] = @DOCID
                                            AND OL.[VENDORLINE] = 'N';
                        END; --vroflag
            END;

        RETURN;
    END;
GO
