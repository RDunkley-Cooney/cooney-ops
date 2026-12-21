CREATE PROCEDURE dbo.usp_CaptureTMWBlocking
AS
BEGIN
    SET NOCOUNT ON;
    INSERT INTO dbo.TMWBlockingSnapshot (CapturedAt, [Role], SessionID, BlockedBy, WaitType, WaitSec, WaitResource,
                                         LoginName, HostName, ProgramName, DatabaseName, Command, OpenTran, SqlText)
    SELECT CapturedAt, [Role], session_id, blocking_session_id, wait_type, wait_time / 1000.0, wait_resource,
           login_name, host_name, program_name, db_name, command, open_tran, LEFT(sql_text, 1000)
    FROM OPENQUERY(SRVSQL_Reporting, '
        SELECT GETDATE() AS CapturedAt, ''Blocked'' AS [Role], r.session_id, r.blocking_session_id,
               r.wait_type, r.wait_time, r.wait_resource, s.login_name, s.host_name, s.program_name,
               DB_NAME(r.database_id) AS db_name, r.command, r.open_transaction_count AS open_tran,
               CAST(SUBSTRING(t.text, 1, 1000) AS nvarchar(1000)) AS sql_text
        FROM sys.dm_exec_requests AS r
        JOIN sys.dm_exec_sessions AS s ON s.session_id = r.session_id
        OUTER APPLY sys.dm_exec_sql_text(r.sql_handle) AS t
        WHERE r.blocking_session_id <> 0 AND r.wait_time >= 5000
        UNION ALL
        SELECT GETDATE(), ''Blocker'', s.session_id, ISNULL(r.blocking_session_id, 0),
               r.wait_type, r.wait_time, r.wait_resource, s.login_name, s.host_name, s.program_name,
               DB_NAME(r.database_id), ISNULL(r.command, s.status), r.open_transaction_count,
               CAST(SUBSTRING(t.text, 1, 1000) AS nvarchar(1000))
        FROM sys.dm_exec_sessions AS s
        LEFT JOIN sys.dm_exec_requests AS r ON r.session_id = s.session_id
        LEFT JOIN sys.dm_exec_connections AS c ON c.session_id = s.session_id
        OUTER APPLY sys.dm_exec_sql_text(COALESCE(r.sql_handle, c.most_recent_sql_handle)) AS t
        WHERE s.session_id IN (SELECT blocking_session_id FROM sys.dm_exec_requests
                               WHERE blocking_session_id <> 0 AND wait_time >= 5000)
    ');

    -- keep 30 days
    DELETE FROM dbo.TMWBlockingSnapshot WHERE CapturedAt < DATEADD(day, -30, GETDATE());
END
GO
