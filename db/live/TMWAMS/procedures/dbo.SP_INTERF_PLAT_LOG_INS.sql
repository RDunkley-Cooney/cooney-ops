----------------------------------
--- Transman/SQL
--- created 07/01/2011 JA
----------------------------------

CREATE PROCEDURE [dbo].[SP_INTERF_PLAT_LOG_INS]
(
@EXPORT_DATE DATETIME,
@PARAMS VARCHAR(40),
@NEW_LOGID INT OUTPUT
)
AS
BEGIN
INSERT INTO [dbo].[INTERF_PLAT_LOG] WITH (ROWLOCK)
(
EXPORT_DATE, PARAMS) VALUES (
@EXPORT_DATE, @PARAMS)
--return the id
SET @NEW_LOGID = @@IDENTITY

END --
GO
