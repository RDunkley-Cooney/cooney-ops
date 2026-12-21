CREATE PROCEDURE dbo.usp_PNetOIPurge
    @RawKeepDays int = 180
AS
BEGIN
    SET NOCOUNT ON;
    -- parsed packets only; anything not parsed yet is kept
    DELETE FROM dbo.PNetOIRawPacket WHERE Processed = 1 AND ReceivedAt < DATEADD(day, -@RawKeepDays, SYSDATETIME());
    SELECT @@ROWCOUNT AS PacketsPurged;
END
GO
