----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- CHANGED 11/18/2013  MB PCR:9231
---  CREATED 10/29/2013 MB (PCR: 9231)
----------------------------------
--843 -- The Given Substitution already exists for the part
--846– duplicate part based on the MFGCODE/PARTNUMBER which is already active and not the same partid
--627 --Invalid Part Id
CREATE PROCEDURE [dbo].[USP_PARTS_REACTIVATE]
      @ERRORID [INTEGER] OUTPUT
     ,@PARTID [INTEGER]
AS 
      BEGIN
            SET @ERRORID = 0
            DECLARE @MFGCODE [VARCHAR](12)
            DECLARE @PARTNUMBER [VARCHAR](24)


            SELECT  @PARTNUMBER = [PARTNUMBER]
                   ,@MFGCODE = [MFGCODE]
            FROM    [dbo].[PARTS] AS P WITH ( NOLOCK )
            WHERE   [PARTID] = @PARTID
             
             
            IF ( SELECT COUNT(1)
                 FROM   [dbo].[PARTS]
                 WHERE  [PARTNUMBER] = @PARTNUMBER
                        AND [MFGCODE] = @MFGCODE
                        AND [PARTID] <> @PARTID
               ) = 0 
               BEGIN 
                     IF ( SELECT  COUNT(1)
                          FROM    [dbo].[PARTXREF]
                          WHERE   [PARTXREFNUMBER] = @PARTNUMBER
                                  AND [MFGCODE] = @MFGCODE
                                  AND [PARTID] <> @PARTID
                        ) = 0 
                        BEGIN                
            
                
                              IF ( SELECT COUNT(1)
                                   FROM   dbo.TMT_PARTS_AUTOCROSS(@PARTNUMBER, NULL, NULL, @MFGCODE)
                                 ) > 0 
                                 BEGIN
                                       SET @ERRORID = 843 -- The Given Substitution already exists for the part
                                 END
                              ELSE 
                                 BEGIN
                                       IF ( SELECT  COUNT(1)
                                            FROM    [dbo].[PARTS] WITH ( NOLOCK )
                                            WHERE   [PARTID] = @PARTID
                                          ) = 0 
                                          BEGIN
                                                SET @ERRORID = 627 --Invalid Part Id
                                          END                
                                       ELSE 
                                          BEGIN
                                                UPDATE  [dbo].[PARTS]
                                                SET     [ACTIVECODE] = 'Y'
                                                WHERE   [PARTID] = @PARTID
                                          END
                                 END
                
                        END 
                     ELSE 
                        BEGIN
                              SET @ERRORID = 846 --– duplicate part based on the MFGCODE/PARTNUMBER which is already active and not the same partid
                        END
                
               END   
            ELSE 
               BEGIN
                     SET @ERRORID = 846 --– Parts exists as a substitute or cross-reference and must be deleted before it can be reactivated.
               END
        

      END
GO
