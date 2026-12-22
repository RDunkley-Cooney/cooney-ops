----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.20 SQL SCRIPT
--- TMT1230_Script03.sql
--- CHANGED 2/24/2012  MB PCR:7975
---  CHANGED 08/22/2008  MB
---  CHANGED 05/25/2007  MB
---  CREATED 03/09/2007  MB
----------------------------------
CREATE PROCEDURE [dbo].[USP_PARTS_DEL] ( @PARTID [INTEGER] )
AS 
    BEGIN
        DECLARE @CANDELETE [SMALLINT]
        DECLARE @ITEMID [INTEGER]
        DECLARE @PARTTIREID [INTEGER]        
        DECLARE @MINITEMID [INTEGER]
        DECLARE @MAXITEMID [INTEGER]
        DECLARE @ITEM TABLE
            (
              [TEMPID] [INTEGER] IDENTITY(1, 1)
                                 NOT NULL ,
              [ITEMID] [INTEGER] NOT NULL
            )

        DECLARE @PARTTIRE TABLE
            (
              [TEMPID] [INTEGER] IDENTITY(1, 1)
                                 NOT NULL ,
              [PARTTIREID] [INTEGER] NOT NULL
            )


        SELECT  @CANDELETE = [dbo].[TMT_PARTS_CANDELETE](@PARTID) -- THIS


        IF @CANDELETE = 2 --NO DELETE
            BEGIN
                DECLARE @PARTNUMBER [VARCHAR](24)
                SET @PARTNUMBER = [dbo].[TMT_PARTNUMBER](@PARTID, NULL, 'N')
                RAISERROR ('Part %s is in use and cannot be deleted.',16, 1,@PARTNUMBER)
            END
        ELSE 
            IF @CANDELETE = 1 --SOFT DELETE
                BEGIN
                    UPDATE  [dbo].[ITEM]
                    SET     [ACTIVECODE] = 'N'
                    WHERE   [PARTID] = @PARTID

                    UPDATE  [dbo].[PARTS]
                    SET     [ACTIVECODE] = 'N'
                    WHERE   [PARTID] = @PARTID
                END
            ELSE 
                IF @CANDELETE = 0 -- FULL DELETE
                    BEGIN
                        INSERT  INTO @ITEM
                                ( [ITEMID]
                                )
                                SELECT  [ITEMID]
                                FROM    [dbo].[ITEM] (NOLOCK)
                                WHERE   [PARTID] = @PARTID

                        SELECT  @MINITEMID = ISNULL(MIN(TEMPID), 0)
                        FROM    @ITEM

                        SELECT  @MAXITEMID = [dbo].[TMT_INCREMENT](ISNULL(MAX(TEMPID),
                                                              0))
                        FROM    @ITEM

                        WHILE @MINITEMID < @MAXITEMID 
                            BEGIN
                                SELECT  @ITEMID = [ITEMID]
                                FROM    @ITEM
                                WHERE   [TEMPID] = @MINITEMID

                                EXEC [dbo].[USP_ITEM_DEL] @ITEMID, @CANDELETE


                                SELECT  @MINITEMID = [dbo].[TMT_INCREMENT](@MINITEMID)
                            END
                            
                            
                            
                        INSERT  INTO @PARTTIRE
                                ( [PARTTIREID]
                                )
                                SELECT  [PARTTIREID]
                                FROM    [dbo].[PARTTIRE] (NOLOCK)
                                WHERE   [PARTID] = @PARTID

                        SELECT  @MINITEMID = ISNULL(MIN(TEMPID), 0)
                        FROM    @PARTTIRE

                        SELECT  @MAXITEMID = [dbo].[TMT_INCREMENT](ISNULL(MAX(TEMPID),
                                                              0))
                        FROM    @PARTTIRE


                        -- DELETE PART TIRE
                        WHILE @MINITEMID < @MAXITEMID 
                            BEGIN                            
                                SELECT @PARTTIREID = [PARTTIREID]
                                FROM @PARTTIRE
                                WHERE TEMPID = @MINITEMID
                            
                                EXEC  [dbo].[USP_PARTTIRE_DEL] @PARTTIREID
                                SELECT  @MINITEMID = [dbo].[TMT_INCREMENT](@MINITEMID)                            
                            END

/*  DELETE ALL CHILDREN IN "PARTCFG"  */
                        DELETE  PARTCFG
                        WHERE   PARTID = @PARTID

/*  DELETE ALL CHILDREN IN "PALIAS"  */
                        DELETE  PALIAS
                        WHERE   PARTID = @PARTID

/*  DELETE ALL CHILDREN IN "VPARTSUB"  */
                        DELETE  VPARTSUB
                        WHERE   PARTID = @PARTID

/*  DELETE ALL CHILDREN IN "UNITACCESSORIES"  */
                        DELETE  UNITACCESSORIES
                        WHERE   PARTID = @PARTID

/*  DELETE ALL CHILDREN IN "ITEMSUPL"  */
                        DELETE  PARTSUPL
                        WHERE   PARTID = @PARTID

/*  DELETE ALL CHILDREN IN "PARTUNITXREF"  */
                        DELETE  PARTUNITXREF
                        WHERE   PARTID = @PARTID

/*  DELETE ALL CHILDREN IN "PARTSNOTES"  */
                        DELETE  PARTSNOTES
                        WHERE   PARTID = @PARTID

/*  DELETE ALL CHILDREN IN "PARTS"  */
                        DELETE  PARTS
                        WHERE   PARTID = @PARTID

                    END
    END
GO
