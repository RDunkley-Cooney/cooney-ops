/*
    01_PhoneCall.sql   (2026-12-12)   Run on CnySQL1 in DBA as an admin. SQL Server 2008-compatible. Safe to re-run.

    Daily phone call records (CDR) from the E-MetroTel UCX, loaded by Import-PhoneCdr.ps1 (Task 33, SYSTEMS-PC):

      dbo.PhoneCallDay      one row per day loaded (also days with no calls), so the import knows which days it has
      dbo.PhoneCall         one row per CDR line ("leg"). A ring group call rings several extensions: one leg each,
                            all with the same Src. Channel (CallKey)
      dbo.PhoneExtension    extension -> name / department / kind (seeded from the UCX extension list, 2026-12-12)
      dbo.vPhoneCallLeg     the legs with extension names
      dbo.vPhoneCall        one row per call: direction, caller, ring group, who answered, outcome, talk seconds
      dbo.vPhoneCallDaily   calls per day, direction and outcome

    Each file holds one whole day, and a re-pulled day overwrites its file, so a load REPLACES that day's rows
    (by CdrDate, the day in the file name). The CSV has no unique call ID, so nothing is matched line by line.

    Then: 02_TaskHeader_Row_PhoneCdr.sql, then the feed row at the end of this script is already in.
*/
USE [DBA];
GO

/* ===== Tables ===================================================================================================== */
IF OBJECT_ID('dbo.PhoneCallDay', 'U') IS NULL
CREATE TABLE dbo.PhoneCallDay (
    CdrDate      date          NOT NULL CONSTRAINT PK_PhoneCallDay PRIMARY KEY,
    Calls        int           NOT NULL,       -- CDR lines (legs) loaded for the day
    SourceFile   nvarchar(260) NULL,
    LoadedAt     datetime      NOT NULL CONSTRAINT DF_PhoneCallDay_LoadedAt DEFAULT GETDATE(),
    Loads        int           NOT NULL CONSTRAINT DF_PhoneCallDay_Loads DEFAULT 1   -- times the day was (re)loaded
);
GO

IF OBJECT_ID('dbo.PhoneCall', 'U') IS NULL
CREATE TABLE dbo.PhoneCall (
    PhoneCallID    int IDENTITY(1,1) NOT NULL CONSTRAINT PK_PhoneCall PRIMARY KEY,
    CdrDate        date          NOT NULL,     -- the day of the file (CDR_yyyy-MM-dd.csv)
    CallTime       datetime      NOT NULL,     -- "Date" column
    Source         nvarchar(40)  NULL,
    CallingNumber  nvarchar(40)  NULL,
    CallingName    nvarchar(100) NULL,
    DID            nvarchar(20)  NULL,         -- number dialled in (6666 = main line)
    RingGroup      nvarchar(60)  NULL,
    Destination    nvarchar(40)  NULL,         -- extension, ring group (601), number dialled, 's' (menu), *97 ...
    SrcChannel     nvarchar(100) NULL,
    AccountCode    nvarchar(40)  NULL,
    DstChannel     nvarchar(100) NULL,
    Status         varchar(20)   NOT NULL,     -- ANSWERED / NO ANSWER / BUSY / FAILED
    DurationSec    int           NULL,
    -- worked out by the import
    CallKey        nvarchar(100) NOT NULL,     -- SrcChannel: the legs of one call share it
    Direction      varchar(10)   NOT NULL,     -- Inbound / Outbound / Internal / Feature / Other
    SrcExtension   varchar(10)   NULL,         -- UCX/242@... -> 242
    DstExtension   varchar(10)   NULL,
    ExternalNumber varchar(20)   NULL,         -- the outside number, 10 digits (trunk prefix 9 and country 1 removed)
    SourceFile     nvarchar(260) NULL,
    SourceRow      int           NULL,
    LoadedAt       datetime      NOT NULL CONSTRAINT DF_PhoneCall_LoadedAt DEFAULT GETDATE()
);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.PhoneCall') AND name = 'IX_PhoneCall_CdrDate')
    CREATE INDEX IX_PhoneCall_CdrDate ON dbo.PhoneCall (CdrDate) INCLUDE (CallKey);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.PhoneCall') AND name = 'IX_PhoneCall_Key')
    CREATE INDEX IX_PhoneCall_Key ON dbo.PhoneCall (CdrDate, CallKey, CallTime);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.PhoneCall') AND name = 'IX_PhoneCall_DstExt')
    CREATE INDEX IX_PhoneCall_DstExt ON dbo.PhoneCall (DstExtension, CallTime);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE object_id = OBJECT_ID('dbo.PhoneCall') AND name = 'IX_PhoneCall_External')
    CREATE INDEX IX_PhoneCall_External ON dbo.PhoneCall (ExternalNumber, CallTime);
GO

IF OBJECT_ID('dbo.PhoneExtension', 'U') IS NULL
CREATE TABLE dbo.PhoneExtension (
    Extension   varchar(10)   NOT NULL CONSTRAINT PK_PhoneExtension PRIMARY KEY,
    Name        nvarchar(100) NOT NULL,
    Department  nvarchar(60)  NULL,
    Kind        varchar(12)   NOT NULL CONSTRAINT DF_PhoneExtension_Kind DEFAULT 'Person',   -- Person / Shared / Device / RingGroup
    Active      bit           NOT NULL CONSTRAINT DF_PhoneExtension_Active DEFAULT 1,
    UpdatedAt   datetime      NOT NULL CONSTRAINT DF_PhoneExtension_UpdatedAt DEFAULT GETDATE(),
    UpdatedBy   nvarchar(60)  NULL
);
GO

-- Seed: the UCX extension and ring group lists (screenshots 2026-12-12). Rows already there are kept, so edits stay.
DECLARE @E TABLE (Extension varchar(10), Name nvarchar(100), Kind varchar(12));
INSERT INTO @E VALUES
('203', N'Rob Reed', 'Person'), ('204', N'Adam Cooney', 'Person'), ('207', N'Mandy Newton', 'Person'),
('208', N'Drivers Hallway', 'Shared'), ('210', N'Brenda MacBon', 'Person'), ('212', N'Training Room', 'Shared'),
('213', N'Dispatch Spare', 'Shared'), ('214', N'Jessica Wallbridge', 'Person'), ('224', N'Gary Cooney', 'Person'),
('225', N'Wendy Meraw', 'Person'), ('236', N'Mike Cota', 'Person'), ('238', N'Shop Floor', 'Shared'),
('242', N'Rob Dunkley', 'Person'), ('243', N'John Davy', 'Person'), ('250', N'Board Room', 'Shared'),
('263', N'Rob Elmy', 'Person'), ('268', N'Adam Vivian', 'Person'),
('270', N'HT802-P1', 'Device'), ('271', N'HT802-P2', 'Device'), ('275', N'Algo Ringer', 'Device'), ('276', N'Algo Page', 'Device'),
('322', N'Kylee Taylor', 'Person'),
-- ring groups (UCX ring group list, 2026-12-12)
('601', N'Dispatch', 'RingGroup'), ('604', N'Admin', 'RingGroup'), ('607', N'0Admin', 'RingGroup'),
('608', N'TAdmin', 'RingGroup'), ('609', N'5Admin', 'RingGroup'), ('610', N'Safety', 'RingGroup'),
('615', N'Payroll', 'RingGroup'), ('616', N'Maintenance', 'RingGroup');
INSERT INTO dbo.PhoneExtension (Extension, Name, Kind, UpdatedBy)
SELECT E.Extension, E.Name, E.Kind, 'seed' FROM @E E
WHERE NOT EXISTS (SELECT 1 FROM dbo.PhoneExtension X WHERE X.Extension = E.Extension);
GO

/* ===== Views ====================================================================================================== */
IF OBJECT_ID('dbo.vPhoneCallLeg', 'V') IS NOT NULL DROP VIEW dbo.vPhoneCallLeg;
GO
CREATE VIEW dbo.vPhoneCallLeg
AS
SELECT P.PhoneCallID, P.CdrDate, P.CallTime, P.CallKey, P.Direction, P.Status, P.DurationSec,
       P.Source, P.CallingNumber, P.CallingName, P.ExternalNumber, P.DID, P.RingGroup, P.Destination,
       P.SrcExtension, SE.Name AS SrcName, P.DstExtension, DE.Name AS DstName,
       P.SrcChannel, P.DstChannel, P.AccountCode, P.SourceFile, P.LoadedAt
FROM dbo.PhoneCall P
LEFT JOIN dbo.PhoneExtension SE ON SE.Extension = P.SrcExtension
LEFT JOIN dbo.PhoneExtension DE ON DE.Extension = P.DstExtension;
GO

IF OBJECT_ID('dbo.vPhoneCall', 'V') IS NOT NULL DROP VIEW dbo.vPhoneCall;
GO
CREATE VIEW dbo.vPhoneCall
AS
/* One row per call (CdrDate + CallKey).
   Outcome:
     Inbound   Answered (an extension picked up) / Voicemail or menu (only the menu, a voicemail box or a ring
               group's overflow answered) / Missed (nothing answered)
     Outbound  Answered / No answer (BUSY / FAILED / NO ANSWER)
     Internal  Answered / No answer
     Feature   Feature code (*97 voicemail, *720 ...)
   TalkSec: the answered extension leg's duration (inbound / internal) or the call's (outbound). Ring legs that
   weren't answered are not talk time.                                                                            */
SELECT G.CdrDate, G.CallKey, G.StartTime, G.EndTime, G.Direction,
       G.CallingNumber, G.CallingName, G.ExternalNumber, G.DID,
       CASE G.DID WHEN '6666' THEN 'Main line' WHEN '' THEN NULL ELSE 'Direct ' + G.DID END AS Line,
       G.RingGroup, G.FirstDestination,
       G.SrcExtension, SE.Name AS SrcName,
       A.DstExtension AS AnsweredBy, AE.Name AS AnsweredByName,
       CASE WHEN G.Direction = 'Feature' THEN 'Feature code'
            WHEN A.DstExtension IS NOT NULL THEN 'Answered'
            WHEN G.Direction = 'Outbound' AND G.AnyAnswered = 1 THEN 'Answered'
            WHEN G.Direction = 'Inbound'  AND G.AnyAnswered = 1 THEN 'Voicemail or menu'
            WHEN G.Direction = 'Inbound' THEN 'Missed'
            ELSE 'No answer' END AS Outcome,
       CASE WHEN A.DstExtension IS NOT NULL THEN A.DurationSec
            WHEN G.Direction = 'Outbound' AND G.AnyAnswered = 1 THEN G.MaxAnsweredSec END AS TalkSec,
       G.Legs, G.ExtensionsRung
FROM (
    SELECT P.CdrDate, P.CallKey, MIN(P.CallTime) AS StartTime,
           MAX(DATEADD(second, ISNULL(P.DurationSec, 0), P.CallTime)) AS EndTime,
           MAX(P.Direction) AS Direction,                          -- one direction per call (from the source channel)
           MAX(P.CallingNumber) AS CallingNumber, MAX(P.CallingName) AS CallingName, MAX(P.ExternalNumber) AS ExternalNumber,
           MAX(ISNULL(P.DID, '')) AS DID, MAX(NULLIF(P.RingGroup, '')) AS RingGroup,
           MAX(P.SrcExtension) AS SrcExtension,
           (SELECT TOP 1 F.Destination FROM dbo.PhoneCall F WHERE F.CdrDate = P.CdrDate AND F.CallKey = P.CallKey
            ORDER BY F.CallTime, F.PhoneCallID) AS FirstDestination,
           MAX(CASE WHEN P.Status = 'ANSWERED' THEN 1 ELSE 0 END) AS AnyAnswered,
           MAX(CASE WHEN P.Status = 'ANSWERED' THEN P.DurationSec END) AS MaxAnsweredSec,
           COUNT(*) AS Legs,
           COUNT(DISTINCT P.DstExtension) AS ExtensionsRung
    FROM dbo.PhoneCall P
    GROUP BY P.CdrDate, P.CallKey
) G
OUTER APPLY (SELECT TOP 1 L.DstExtension, L.DurationSec FROM dbo.PhoneCall L
             WHERE L.CdrDate = G.CdrDate AND L.CallKey = G.CallKey AND L.Status = 'ANSWERED' AND L.DstExtension IS NOT NULL
             ORDER BY L.DurationSec DESC, L.CallTime) A
LEFT JOIN dbo.PhoneExtension SE ON SE.Extension = G.SrcExtension
LEFT JOIN dbo.PhoneExtension AE ON AE.Extension = A.DstExtension;
GO

IF OBJECT_ID('dbo.vPhoneCallDaily', 'V') IS NOT NULL DROP VIEW dbo.vPhoneCallDaily;
GO
CREATE VIEW dbo.vPhoneCallDaily
AS
SELECT C.CdrDate, C.Direction, C.Outcome, COUNT(*) AS Calls, SUM(ISNULL(C.TalkSec, 0)) AS TalkSec
FROM dbo.vPhoneCall C
GROUP BY C.CdrDate, C.Direction, C.Outcome;
GO

/* ===== Permissions ================================================================================================ */
IF DATABASE_PRINCIPAL_ID('import_svc') IS NOT NULL
BEGIN
    GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.PhoneCall TO import_svc;
    GRANT SELECT, INSERT, UPDATE ON dbo.PhoneCallDay TO import_svc;
    GRANT SELECT ON dbo.PhoneExtension TO import_svc;
END
IF DATABASE_PRINCIPAL_ID('report_ro') IS NOT NULL
    GRANT SELECT ON dbo.vPhoneCall TO report_ro;
IF DATABASE_PRINCIPAL_ID('reporting_svc') IS NOT NULL
BEGIN
    GRANT SELECT ON dbo.vPhoneCall TO reporting_svc;
    GRANT SELECT ON dbo.vPhoneCallLeg TO reporting_svc;
    GRANT SELECT ON dbo.vPhoneCallDaily TO reporting_svc;
    GRANT SELECT ON dbo.PhoneCallDay TO reporting_svc;
    GRANT SELECT, INSERT, UPDATE ON dbo.PhoneExtension TO reporting_svc;   -- an Intranet page can keep the names
END
IF DATABASE_PRINCIPAL_ID('report_ro') IS NOT NULL
BEGIN
    GRANT SELECT ON dbo.vPhoneCallLeg TO report_ro;
    GRANT SELECT ON dbo.vPhoneCallDaily TO report_ro;
    GRANT SELECT ON dbo.PhoneExtension TO report_ro;
END
GO

/* ===== Feed status: the daily file (Task 33) ======================================================================
   File dated by arrival (about 05:00 for the day before). Due 09:00. A header-only file (no calls) counts.        */
IF OBJECT_ID('dbo.FeedExpectation', 'U') IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM dbo.FeedExpectation WHERE ExpectID = 'PHONE_CDR')
    INSERT INTO dbo.FeedExpectation (ExpectID, FeedName, Category, TaskNumber, Kind, Match, Frequency, WeekDay, IntervalDays,
                                     DueDays, DueTime, MinCount, AllowEmpty, Active, StartDate, Note)
    VALUES ('PHONE_CDR', N'Phone call records (UCX CDR_<date>.csv)', 'Import', 33, 'File', N'CDR[_]%.CSV', 'Daily', NULL, NULL,
            0, '09:00', 1, 1, 1, '20261213',
            N'Downloaded from the UCX by Import-PhoneCdr.ps1 at 05:00 for the day before (2026-12-12). A day with no calls is a header-only file.');
GO

/* ===== Check ====================================================================================================== */
SELECT TOP 20 CdrDate, Calls, SourceFile, LoadedAt, Loads FROM dbo.PhoneCallDay ORDER BY CdrDate DESC;
SELECT CdrDate, Direction, Outcome, Calls, TalkSec FROM dbo.vPhoneCallDaily
WHERE CdrDate >= DATEADD(day, -7, CAST(GETDATE() AS date)) ORDER BY CdrDate DESC, Direction, Outcome;
GO
