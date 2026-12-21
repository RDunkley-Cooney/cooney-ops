/*
    dbo.PSRawMessage -- every message received from Platform Science, as
    received. Run on CnySQL1 in DBA. Safe to re-run: skipped if the table
    already exists (never drops data).

    Written by ps_consumer.py (Task 19) on the Debian server. One row per
    message; the same message delivered twice is stored once (MessageKey is
    unique: event ID + event type, or a SHA-256 of the body when there is
    no ID). The type is part of the key because Platform Science's own
    samples reuse one event id for a Create and an Update.

    Payload is the raw JSON. SQL Server 2012 cannot read JSON, so typed
    tables (e.g. positions, HOS, faults) are filled later by Python from
    these rows; [Processed] is for that step (0 waiting, 1 parsed,
    2 parse error, 3 already loaded; see 04_PSInspection_Tables_Create.sql).
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.PSRawMessage', 'U') IS NULL
BEGIN
    CREATE TABLE dbo.PSRawMessage (
        PSRawMessageID  bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_PSRawMessage PRIMARY KEY,
        MessageKey      varchar(200)    NOT NULL,   -- '<event id>|<event type>', or 'sha256:<hash>' of the body
        MessageID       varchar(100)    NULL,       -- AMQP message_id or the payload's id field
        EventType       varchar(100)    NULL,       -- AMQP type or the payload's type field
        RoutingKey      varchar(255)    NULL,
        Exchange        varchar(255)    NULL,
        Redelivered     bit             NOT NULL CONSTRAINT DF_PSRawMessage_Redelivered DEFAULT 0,
        ReceivedAt      datetime2(3)    NOT NULL CONSTRAINT DF_PSRawMessage_ReceivedAt DEFAULT SYSDATETIME(),
        PayloadBytes    int             NOT NULL,
        Payload         nvarchar(max)   NOT NULL,
        Processed       bit             NOT NULL CONSTRAINT DF_PSRawMessage_Processed DEFAULT 0
    );

    CREATE UNIQUE INDEX UX_PSRawMessage_MessageKey ON dbo.PSRawMessage (MessageKey);
    CREATE INDEX IX_PSRawMessage_Type_Received ON dbo.PSRawMessage (EventType, ReceivedAt);
    CREATE INDEX IX_PSRawMessage_Processed ON dbo.PSRawMessage (Processed, PSRawMessageID);
END
GO

SELECT COUNT(*) AS RowsNow FROM dbo.PSRawMessage;
GO
