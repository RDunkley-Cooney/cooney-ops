/*
    Adds the hours-reconciliation and notes columns to an EXISTING
    dbo.ServiceDriverInvoice. Run on CnySQL1 in DBA BEFORE the updated
    Import-ServiceDriverInvoice.ps1 (2026-10-16 evening). Idempotent; keeps data.
    Skip if the table was created from the current 01.

    Real invoices (AR067-AR107) showed:
      - hours on the invoice that are not on a shift line (missing hours from
        an earlier invoice, carried-over hours, notes) -> AdjustmentHours
      - expenses / training / orientation charged in Total Amount -> OtherCharges
      - a bonus added after HST instead of inside Total Amount -> BonusInAmount = 0
      - notes explaining the above -> Notes

      ShiftHours        sum of the shift lines
      AdjustmentHours   TotalHours - ShiftHours (positive = billed hours not on
                        a shift line; negative = shift lines exceed Total Hours)
      OtherCharges      $ amounts on note lines (hotel, meals, training ...)
      BonusInAmount     1 = bonus included in Total Amount, 0 = added after HST
      Notes             note lines, joined with " | "
    HourlyRate is now (Amount - OtherCharges - bonus if in Amount) / TotalHours.
*/

USE [DBA];
GO

IF COL_LENGTH('dbo.ServiceDriverInvoice', 'ShiftHours')      IS NULL ALTER TABLE dbo.ServiceDriverInvoice ADD ShiftHours      decimal(8, 2)   NULL;
IF COL_LENGTH('dbo.ServiceDriverInvoice', 'AdjustmentHours') IS NULL ALTER TABLE dbo.ServiceDriverInvoice ADD AdjustmentHours decimal(8, 2)   NULL;
IF COL_LENGTH('dbo.ServiceDriverInvoice', 'OtherCharges')    IS NULL ALTER TABLE dbo.ServiceDriverInvoice ADD OtherCharges    decimal(12, 2)  NULL;
IF COL_LENGTH('dbo.ServiceDriverInvoice', 'BonusInAmount')   IS NULL ALTER TABLE dbo.ServiceDriverInvoice ADD BonusInAmount   bit             NULL;
IF COL_LENGTH('dbo.ServiceDriverInvoice', 'Notes')           IS NULL ALTER TABLE dbo.ServiceDriverInvoice ADD Notes           varchar(1000)   NULL;
GO

-- Invoices loaded before this change: fill ShiftHours / AdjustmentHours from their shifts.
UPDATE I
SET ShiftHours      = S.Hrs,
    AdjustmentHours = I.TotalHours - S.Hrs,
    OtherCharges    = ISNULL(I.OtherCharges, 0),
    BonusInAmount   = ISNULL(I.BonusInAmount, 1)
FROM dbo.ServiceDriverInvoice AS I
JOIN (SELECT InvoiceID, SUM(Hours) AS Hrs FROM dbo.ServiceDriverShift GROUP BY InvoiceID) AS S
    ON S.InvoiceID = I.InvoiceID
WHERE I.ShiftHours IS NULL;
GO

SELECT COLUMN_NAME, DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'ServiceDriverInvoice'
  AND COLUMN_NAME IN ('ShiftHours', 'AdjustmentHours', 'OtherCharges', 'BonusInAmount', 'Notes');
GO
