/*
    35_PetroPassDeclinedEmpty.sql   (2026-12-24)   Run on CnySQL1 / DBA, after 30.  Safe to re-run.

    A day without declined swipes gives an empty Petro-Canada report ("NO TRANSACTIONS FOUND"). That is a delivered report, not a problem.
*/
USE [DBA];
GO
UPDATE dbo.FeedExpectation SET AllowEmpty = 1 WHERE ExpectID = 'PETROPASS_DECLINED';
GO

/* ===== A look: AllowEmpty = 1 =============================================== */
SELECT ExpectID, FeedName, AllowEmpty FROM dbo.FeedExpectation WHERE ExpectID = 'PETROPASS_DECLINED';
GO
