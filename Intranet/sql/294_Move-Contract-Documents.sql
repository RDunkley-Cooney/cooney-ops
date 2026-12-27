-- Union Contracts > Documents: puts the 2018 to 2023 PDFs under the right contracts. They were added to the current Local 91 contract (2024 to 2028) by mistake.
-- Local 91 (2018 to 2023) should hold four, Local 938 (2018 to 2023) three: the May 2023 letter is for Local 91 only.
-- For each one that is missing there: a copy on a 2024 contract is moved; if there is none, the copy on the other local's 2018 contract is copied. Any of these files still on a 2024 contract after that is retired (kept).
-- Only these four files are touched, found by their content or file name. Nothing is deleted. Safe to run again: the second run changes nothing. SQL Server 2008 compatible.
USE [DBA];
GO
SET NOCOUNT ON;
SET XACT_ABORT ON;
DECLARE @W TABLE (N int IDENTITY(1,1) PRIMARY KEY, LocalNo varchar(10), FileKey varchar(20), Sha char(64), Title nvarchar(200), ContractID int NULL);
INSERT INTO @W (LocalNo, FileKey, Sha, Title) VALUES ('91', '1365_001', 'b87c4f6562d5e37f5ef23e9d8e15bd8af1616353a370ef089ded4058dba8e367', N'Agreement 2018 to 2023, signed');
INSERT INTO @W (LocalNo, FileKey, Sha, Title) VALUES ('91', '4671_001', 'b622532b9de61b603e5ba51c94ff630a0063f67da5ec6d21320d27e157ca3476', N'Letters of Understanding 2 to 4');
INSERT INTO @W (LocalNo, FileKey, Sha, Title) VALUES ('91', '0621_001', '20e84ce748da7ba7374d3e2630067e950a8bfbe6556f2584714365882327ad48', N'5% increase memo, April 25, 2022');
INSERT INTO @W (LocalNo, FileKey, Sha, Title) VALUES ('91', '2828_001', '5d957609433998a3671cdebfb3201d2fb7bfd509cdd57e86bf67c10d5d6fa32c', N'Local 91 increase letter, May 2023');
INSERT INTO @W (LocalNo, FileKey, Sha, Title) VALUES ('938', '1365_001', 'b87c4f6562d5e37f5ef23e9d8e15bd8af1616353a370ef089ded4058dba8e367', N'Agreement 2018 to 2023, signed');
INSERT INTO @W (LocalNo, FileKey, Sha, Title) VALUES ('938', '4671_001', 'b622532b9de61b603e5ba51c94ff630a0063f67da5ec6d21320d27e157ca3476', N'Letters of Understanding 2 to 4');
INSERT INTO @W (LocalNo, FileKey, Sha, Title) VALUES ('938', '0621_001', '20e84ce748da7ba7374d3e2630067e950a8bfbe6556f2584714365882327ad48', N'5% increase memo, April 25, 2022');
UPDATE w SET ContractID = c.ContractID FROM @W w JOIN dbo.UnionContract c ON c.LocalNo = w.LocalNo AND c.EffectiveDate = '2018-01-29';
DECLARE @Wrong TABLE (ContractID int PRIMARY KEY);
INSERT INTO @Wrong SELECT ContractID FROM dbo.UnionContract WHERE LocalNo IN ('91', '938') AND EffectiveDate = '2024-01-01';
DECLARE @i int, @c int, @k varchar(20), @s char(64), @t nvarchar(200), @d int, @who nvarchar(100);
SET @who = LEFT(SUSER_SNAME(), 100);
IF EXISTS (SELECT 1 FROM @W WHERE ContractID IS NULL)
    RAISERROR('The 2018 contracts are not there. Run sql/293 first. Nothing was changed.', 16, 1);
ELSE
BEGIN
    BEGIN TRANSACTION;
    SET @i = 1;
    WHILE @i <= (SELECT MAX(N) FROM @W)
    BEGIN
        SELECT @c = ContractID, @k = FileKey, @s = Sha, @t = Title FROM @W WHERE N = @i;
        IF NOT EXISTS (SELECT 1 FROM dbo.UnionContractDocument WHERE ContractID = @c AND IsComplete = 1 AND IsCurrent = 1 AND (Sha256 = @s OR CHARINDEX(@k, FileName) > 0))
        BEGIN
            -- move a copy from a 2024 contract (one already retired there counts too)
            SET @d = NULL;
            SELECT TOP (1) @d = DocID FROM dbo.UnionContractDocument WHERE ContractID IN (SELECT ContractID FROM @Wrong) AND IsComplete = 1 AND (Sha256 = @s OR CHARINDEX(@k, FileName) > 0) ORDER BY IsCurrent DESC, DocID;
            IF @d IS NOT NULL
            BEGIN
                UPDATE dbo.UnionContractDocument SET ContractID = @c, Title = @t, IsCurrent = 1, RetiredBy = NULL, RetiredAt = NULL WHERE DocID = @d;
                INSERT INTO dbo.UnionContractDocumentLog (DocID, Action, Who, Detail) VALUES (@d, 'move', @who, N'Moved to the 2018 to 2023 contract (sql/294)');
            END
            ELSE
            BEGIN
                -- none to move: copy the one another 2018 contract holds
                SELECT TOP (1) @d = DocID FROM dbo.UnionContractDocument WHERE ContractID IN (SELECT ContractID FROM @W) AND IsComplete = 1 AND (Sha256 = @s OR CHARINDEX(@k, FileName) > 0) ORDER BY IsCurrent DESC, DocID;
                IF @d IS NOT NULL
                BEGIN
                    INSERT INTO dbo.UnionContractDocument (ContractID, Title, FileName, SizeBytes, Sha256, Data, IsComplete, IsCurrent, UploadedBy)
                    SELECT @c, @t, FileName, SizeBytes, Sha256, Data, 1, 1, UploadedBy FROM dbo.UnionContractDocument WHERE DocID = @d;
                    SET @d = CAST(SCOPE_IDENTITY() AS int);
                    INSERT INTO dbo.UnionContractDocumentLog (DocID, Action, Who, Detail) VALUES (@d, 'copy', @who, N'Copied from the other local (sql/294)');
                END
            END
        END
        SET @i = @i + 1;
    END
    -- extra copies left on a 2024 contract
    INSERT INTO dbo.UnionContractDocumentLog (DocID, Action, Who, Detail)
    SELECT d.DocID, 'retire', @who, N'Extra copy on the wrong contract (sql/294)' FROM dbo.UnionContractDocument d
    WHERE d.ContractID IN (SELECT ContractID FROM @Wrong) AND d.IsCurrent = 1 AND EXISTS (SELECT 1 FROM @W w WHERE d.Sha256 = w.Sha OR CHARINDEX(w.FileKey, d.FileName) > 0);
    UPDATE d SET IsCurrent = 0, RetiredBy = @who, RetiredAt = GETDATE() FROM dbo.UnionContractDocument d
    WHERE d.ContractID IN (SELECT ContractID FROM @Wrong) AND d.IsCurrent = 1 AND EXISTS (SELECT 1 FROM @W w WHERE d.Sha256 = w.Sha OR CHARINDEX(w.FileKey, d.FileName) > 0);
    COMMIT TRANSACTION;
END
GO
-- Check: Local 91 from 2018 has four current documents and Local 938 from 2018 has three. A 2024 contract shows none, or only retired ones.
SELECT c.LocalNo, c.EffectiveDate, d.DocID, d.Title, d.FileName, d.SizeBytes, CASE WHEN d.DocID IS NULL THEN '' WHEN d.IsCurrent = 1 THEN 'Current' ELSE 'Retired' END AS State
FROM dbo.UnionContract c LEFT JOIN dbo.UnionContractDocument d ON d.ContractID = c.ContractID AND d.IsComplete = 1
WHERE c.LocalNo IN ('91', '938') ORDER BY c.LocalNo, c.EffectiveDate, d.IsCurrent DESC, d.DocID;
