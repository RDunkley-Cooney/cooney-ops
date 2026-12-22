-- seconds -> 'h:mm' (e.g. 53411 -> '14:50'; negative -> '-0:05'); NULL stays NULL
CREATE FUNCTION dbo.fn_PSHoursMinutes (@Sec int)
RETURNS varchar(12)
AS
BEGIN
    IF @Sec IS NULL RETURN NULL;
    DECLARE @a int = ABS(@Sec) / 60;
    RETURN CASE WHEN @Sec < 0 THEN '-' ELSE '' END
         + CAST(@a / 60 AS varchar(8)) + ':' + RIGHT('0' + CAST(@a % 60 AS varchar(2)), 2);
END
GO
