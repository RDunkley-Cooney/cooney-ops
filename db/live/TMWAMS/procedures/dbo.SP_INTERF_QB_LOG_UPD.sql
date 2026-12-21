----------------------------------
--- Transman/SQL
--- CHANGED 4/1/2012  MB Build
--- created 07/01/2011  JA
----------------------------------

CREATE PROCEDURE [dbo].[SP_INTERF_QB_LOG_UPD]
(
@LOG_ID INT,
@DATE_SEQ INT,
@DOCIDS INT,
@EXPORT_DATE DATETIME
)
AS
BEGIN
UPDATE [dbo].[INTERF_QB_LOG] WITH (ROWLOCK)
SET DATE_SEQ    = @DATE_SEQ,
DOCIDS      = @DOCIDS,
EXPORT_DATE = @EXPORT_DATE
WHERE LOG_ID = @LOG_ID
END --
GO
