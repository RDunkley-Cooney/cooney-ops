CREATE TRIGGER dbo.TR_PSViolationRange_Dedupe ON dbo.PSViolationRange
INSTEAD OF INSERT
AS
BEGIN
    SET NOCOUNT ON;
    SELECT CAST(COALESCE(A.CanonicalID, I.ViolationID) AS varchar(50)) AS ViolationID, I.IsProbable, I.Seq,
           I.StartUTC, I.StartLocal, I.EndUTC, I.EndLocal, I.DurationSec
    INTO #R
    FROM inserted AS I
    LEFT JOIN dbo.PSViolationAlias AS A ON A.AliasID = I.ViolationID AND A.IsProbable = I.IsProbable;

    DELETE R FROM dbo.PSViolationRange AS R
    JOIN #R AS N ON N.ViolationID = R.ViolationID AND N.IsProbable = R.IsProbable AND N.Seq = R.Seq;

    INSERT INTO dbo.PSViolationRange (ViolationID, IsProbable, Seq, StartUTC, StartLocal, EndUTC, EndLocal, DurationSec)
    SELECT ViolationID, IsProbable, Seq, StartUTC, StartLocal, EndUTC, EndLocal, DurationSec FROM #R;
END
GO
