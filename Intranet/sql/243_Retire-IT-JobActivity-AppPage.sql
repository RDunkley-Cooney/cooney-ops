-- Retires the old IT > Job Activity Report (it-jobs, /it/jobs/). It is now the Job activity page inside Data Check (it-deliveries, /it/deliveries/jobs.php).
-- Anyone who was allowed on it-jobs is first given it-deliveries (if they do not already have it), so nobody loses the page. Safe to run more than once.
DECLARE @OldID int = (SELECT PageID FROM dbo.AppPages WHERE PageKey = 'it-jobs');
DECLARE @NewID int = (SELECT PageID FROM dbo.AppPages WHERE PageKey = 'it-deliveries');
IF @OldID IS NOT NULL AND @NewID IS NOT NULL
BEGIN
    INSERT INTO dbo.UserPagePermission (UserID, PageID)
    SELECT DISTINCT p.UserID, @NewID
    FROM dbo.UserPagePermission p
    WHERE p.PageID = @OldID
      AND NOT EXISTS (SELECT 1 FROM dbo.UserPagePermission x WHERE x.UserID = p.UserID AND x.PageID = @NewID);
    DELETE FROM dbo.UserPagePermission WHERE PageID = @OldID;
    DELETE FROM dbo.AppPages WHERE PageID = @OldID;
END
GO
