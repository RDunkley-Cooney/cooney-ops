----------------------------------
--- TMT AMS from TMWSYSTEMS
--- CREATED 07/16/2015 SL PTS:90249 - Lynden invoice create/update for update Amount Paid
----------------------------------
CREATE PROCEDURE [dbo].[TMWAMSEXT_INVOICE_PAID_CREATE] (
	@ERRORID        [INTEGER] OUTPUT,
	@ERRORDESC		[VARCHAR](255) OUTPUT,
	@PONO           [VARCHAR](24),
	@SHOPID         [VARCHAR](12),
	@INVOICENO      [VARCHAR](24),
	@PAYMETHOD      [VARCHAR](12),
	@PAYDATE        [SMALLDATETIME],
	@PAYCHECKNO     [VARCHAR](12),
	@PAYAMT         [NUMERIC](15,6),
	@LCID			[INT]= NULL 
	)
AS
BEGIN
	SET @LCID = ISNULL(@LCID, 1033)
	
	EXEC [dbo].[USP_INVOICE_PAID_CREATE] 
		@ERRORID OUTPUT,
		@PONO,
		@SHOPID,
		@INVOICENO,
		@PAYMETHOD,
		@PAYDATE,
		@PAYCHECKNO,
		@PAYAMT
		
	-- Convert error code to description
	IF @ERRORID > 0 
        BEGIN                              
            SELECT @ERRORDESC = [dbo].[TMT_STRING_TRANS_BY_LCID](@ERRORID, @LCID)
        END 
	
END
GO
