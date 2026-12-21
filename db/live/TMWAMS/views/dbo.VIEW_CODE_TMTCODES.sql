CREATE VIEW DBO.VIEW_CODE_TMTCODES
AS
--------------------------------
-- TRANSMAN FOR WINDOWS
--  CHANGED 06/06/2001 MB
--------------------------------
SELECT  CODE
FROM    dbo.TMTCODES
WHERE   ( CODEKEY = 'LICTYPE' )
GO
