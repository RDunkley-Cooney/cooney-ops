/*
    dbo.TrailerAssetInfo -- trailer counterpart to dbo.VehicleAssetInfo.
    Run on CnySQL1.

    Same layout as VehicleAssetInfo without the engine columns (trailers have
    no engine) and with [Axles] in place of [Model] (filled in by hand, not
    from TMT), plus two columns TMT fills in for trailers: serial number
    (VIN) and in-service date. [Number] is
    varchar(10) rather than varchar(6) so a longer trailer number is not
    rejected -- change it back if all your trailer numbers fit.

    Populated and kept in step with TMT (TMWAMS.dbo.VIEW_UNITS) by usp_RefreshTrailerAssetInfo
    (script 14). TRAILER and TANKER units only; all statuses are loaded and
    [Active] = 1 only for TMT status ACTIVE (the raw TMT status is not stored).

    Which database: DBA is assumed (same as the reporting tables). If
    VehicleAssetInfo lives somewhere else, change the USE line to match.
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.TrailerAssetInfo', 'U') IS NOT NULL
    DROP TABLE dbo.TrailerAssetInfo;
GO

CREATE TABLE dbo.TrailerAssetInfo (
    [Number]          varchar(10)  NOT NULL,
    [Make]            varchar(20)  NULL,
    [Axles]           tinyint      NULL,
    [Type]            varchar(20)  NULL,
    [Year]            smallint     NULL,
    [Owned]           varchar(20)  NULL,
    [Active]          bit          NOT NULL,
    [Serial Number]   varchar(30)  NULL,
    [In Service]      date         NULL,
    [Refreshed At]    datetime2    NOT NULL DEFAULT SYSDATETIME(),
    CONSTRAINT [PK_TrailerAssetInfo] PRIMARY KEY CLUSTERED ([Number] ASC)
);
GO

GRANT SELECT ON dbo.TrailerAssetInfo TO [reporting_svc];
GO
