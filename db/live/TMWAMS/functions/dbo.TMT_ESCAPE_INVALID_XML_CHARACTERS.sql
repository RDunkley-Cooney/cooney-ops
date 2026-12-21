-- =============================================
-- Author:		Bryan Hampton
-- Create date: 5/5/2015
-- Description:	Escape invalid XML characters
-- =============================================
CREATE FUNCTION [dbo].[TMT_ESCAPE_INVALID_XML_CHARACTERS]
    (
      @TEXT_TO_CLEAN VARCHAR(MAX)
    )
RETURNS VARCHAR(MAX)
AS
    BEGIN
	-- Declare the return variable here
        DECLARE @CLEANED_TEXT VARCHAR(MAX);

	-- Add the T-SQL statements to compute the return value here
        SET @CLEANED_TEXT = REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(@TEXT_TO_CLEAN,
                                                              '&', '&amp;'),
                                                              '<', '&lt;'), 
                                                              '>', '&gt;'), 
                                                              CHAR(34), '&quot;'),
                                                              CHAR(39), '&apos;');

	-- Return the result of the function
        RETURN @CLEANED_TEXT;

    END;
GO
