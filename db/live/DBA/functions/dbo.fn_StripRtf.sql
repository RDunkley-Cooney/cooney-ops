CREATE FUNCTION dbo.fn_StripRtf (@s varchar(max))
RETURNS varchar(max)
AS
BEGIN
    IF @s IS NULL RETURN NULL;
    IF LEFT(LTRIM(@s), 5) <> '{\rtf' RETURN LTRIM(RTRIM(@s));

    DECLARE @out varchar(max) = '';
    DECLARE @i int = 1, @j int, @n int = LEN(@s);
    DECLARE @c char(1), @next char(1), @word varchar(32), @hex varchar(2);
    DECLARE @depth int = 0, @skipDepth int = 0;     -- skipDepth <> 0: inside a group to drop (font table etc.)

    WHILE @i <= @n
    BEGIN
        SET @c = SUBSTRING(@s, @i, 1);

        IF @c = '{'
        BEGIN
            SET @depth += 1;
            SET @i += 1;
            -- groups that are not text: font/colour tables, stylesheet, info, anything starting {\*
            IF @skipDepth = 0 AND (   SUBSTRING(@s, @i, 2)  = '\*'
                                   OR SUBSTRING(@s, @i, 8)  = '\fonttbl'
                                   OR SUBSTRING(@s, @i, 9)  = '\colortbl'
                                   OR SUBSTRING(@s, @i, 11) = '\stylesheet'
                                   OR SUBSTRING(@s, @i, 5)  = '\info')
                SET @skipDepth = @depth;
            CONTINUE;
        END

        IF @c = '}'
        BEGIN
            IF @skipDepth <> 0 AND @depth = @skipDepth SET @skipDepth = 0;
            SET @depth -= 1;
            SET @i += 1;
            CONTINUE;
        END

        IF @c = '\'
        BEGIN
            SET @next = SUBSTRING(@s, @i + 1, 1);

            IF @next IN ('\', '{', '}')                     -- escaped literal
            BEGIN
                IF @skipDepth = 0 SET @out += @next;
                SET @i += 2;
                CONTINUE;
            END

            IF @next = ''''                                  -- \'hh  hex-coded character
            BEGIN
                SET @hex = SUBSTRING(@s, @i + 2, 2);
                IF @skipDepth = 0 AND LEN(@hex) = 2 AND @hex NOT LIKE '%[^0-9A-Fa-f]%'
                    SET @out += CHAR(CONVERT(int, CONVERT(varbinary(1), @hex, 2)));
                SET @i += 4;
                CONTINUE;
            END

            IF @next = '~'                                   -- non-breaking space
            BEGIN
                IF @skipDepth = 0 SET @out += ' ';
                SET @i += 2;
                CONTINUE;
            END

            IF @next COLLATE Latin1_General_BIN LIKE '[a-zA-Z]'   -- control word
            BEGIN
                SET @j = @i + 1;
                WHILE SUBSTRING(@s, @j, 1) COLLATE Latin1_General_BIN LIKE '[a-zA-Z]' SET @j += 1;
                SET @word = SUBSTRING(@s, @i + 1, @j - @i - 1);
                IF SUBSTRING(@s, @j, 1) = '-' SET @j += 1;
                WHILE SUBSTRING(@s, @j, 1) LIKE '[0-9]' SET @j += 1;
                IF SUBSTRING(@s, @j, 1) = ' ' SET @j += 1;  -- one space ends the control word
                IF @word = 'u' SET @j += 1;                 -- skip the fallback character after \uN
                IF @skipDepth = 0 AND @word IN ('par', 'line', 'tab') SET @out += ' ';
                SET @i = @j;
                CONTINUE;
            END

            SET @i += 2;                                     -- any other escape: drop it
            CONTINUE;
        END

        IF @skipDepth = 0 AND @depth > 0 AND @c NOT IN (CHAR(13), CHAR(10))
            SET @out += @c;
        SET @i += 1;
    END

    WHILE CHARINDEX('  ', @out) > 0 SET @out = REPLACE(@out, '  ', ' ');
    RETURN LTRIM(RTRIM(@out));
END
GO
