----------------------------------
--- TRANSMAN/SQL
---
--- CHANGED 01/24/2015  RA PTS: 84595 - ADDED ACTIVECODE
--- CREATED 05/18/2007 MB
----------------------------------
CREATE FUNCTION [dbo].[TMT_JOBCODES_ISVALID]
    (
      @JOBCODEID [INTEGER] = NULL
    )
RETURNS BIT
AS 
    BEGIN
        DECLARE @RETURNCODE [BIT]
        IF ISNULL(@JOBCODEID, -1) <> -1 
            BEGIN
                SET @RETURNCODE = 1
                IF ( SELECT COUNT(1)
                     FROM   [dbo].[JOBCODES] (NOLOCK)
                     WHERE  [JOBCODEID] = @JOBCODEID
                     AND ISNULL(ACTIVECODE,'Y') = 'Y'
                   ) = 0 
                    BEGIN
                        SET @RETURNCODE = 0
                    END
            END
        ELSE 
            BEGIN
                SET @RETURNCODE = 1
            END

        RETURN @RETURNCODE
    END
GO
