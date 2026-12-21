/*
    dbo.OrderAccessorials -- one row per charge line (TMW invoicedetail, type LI)
    on the orders in dbo.OrdersReporting. Run on CnySQL1 in DBA.

    Fully reloaded by usp_RefreshOrdersReporting (05) in the same transaction
    as OrdersReporting, so the two always match. Join on [Order Number].

    Which lines:
      * ivd_type LI only (charge lines). Line haul subtotal lines (SUB) and
        billable stop lines (DRP, always 0.00) are left out.
      * Lines with a 0.00 amount are left out.
      * Invoiced lines when the order has an invoice; if the order is not
        invoiced yet, the lines entered on the order (no invoice number).
      * Credit memos / rebills are included as they are in TMW (credits are
        negative), so SUM([Amount]) nets out. [Invoice Type] shows which.

    [Category] (set in 05 from the charge code):
      Tax          GST, HST, PST, QST, TAX*
      Fuel         FUEL* (FUEL %, FUEL$$, FUELML, FUELSM, FUELSH)
      Minimum      MIN
      Line Haul    LH, LHF, LHC, LHD, LHW, METTON, HOUR, FRT-HR, FRT-TR
      Accessorial  everything else (WAIT, UNLOAD, WKEND, LOAD, SCALE, ...)

    S invoices (added 2026-10-12): MISC invoices with no order, invoice number
    S + ivh_hdrnumber (e.g. S847880), carrying extra accessorials for an
    earlier order. Their lines are loaded under the PARENT order's
    [Order Number], found from:
      PRO#      the number after the last # in the invoice remark
                ("... ORIG PRO# 790917"), if that order has the same bill-to
      BL#       else an order invoice with the same BL# (ivh_ref_number) and bill-to
      Unlinked  neither: kept under the S number itself, so it joins to nothing
    [Source Invoice] holds the S number. Ordinary order lines have
    [Link Method] = 'Order'. Sept 2026: 175 of 196 S invoices linked; the rest
    were mostly cancelled loads.

    Safe to re-run: drops and recreates the table (data comes back on the
    next refresh).
*/

USE [DBA];
GO

IF OBJECT_ID('dbo.OrderAccessorials', 'U') IS NOT NULL DROP TABLE dbo.OrderAccessorials;
GO

CREATE TABLE dbo.OrderAccessorials (
    [Line ID]               int             NOT NULL,   -- invoicedetail.ivd_number
    [Order Number]          varchar(20)     NOT NULL,
    [Invoice Number]        varchar(20)     NULL,       -- NULL = not invoiced yet
    [Invoice Type]          varchar(10)     NULL,       -- ivh_definition (e.g. LH, CRD, RBIL)
    [Invoice Status]        varchar(10)     NULL,
    [Bill Date]             date            NULL,
    [Line Seq]              int             NULL,
    [Charge Code]           varchar(10)     NULL,
    [Charge Description]    varchar(60)     NULL,
    [Category]              varchar(15)     NOT NULL,
    [Quantity]              decimal(18, 4)  NULL,
    [Rate]                  decimal(18, 4)  NULL,
    [Amount]                decimal(18, 2)  NULL,
    [Currency]              varchar(5)      NULL,
    [Source Invoice]        varchar(20)     NULL,       -- S invoice number for S-invoice lines, else NULL
    [Link Method]           varchar(10)     NOT NULL,   -- Order / PRO# / BL# / Unlinked
    [Bill To ID]            varchar(20)     NULL,       -- invoice bill-to, BillToMap applied (added 2026-10-12, see 04d)
    [Bill To]               varchar(100)    NULL,
    [Refreshed At]          datetime2       NOT NULL CONSTRAINT DF_OrderAccessorials_Refreshed DEFAULT SYSDATETIME(),
    CONSTRAINT PK_OrderAccessorials PRIMARY KEY ([Line ID])
);
GO

CREATE INDEX IX_OrderAccessorials_Order    ON dbo.OrderAccessorials ([Order Number]);
CREATE INDEX IX_OrderAccessorials_Category ON dbo.OrderAccessorials ([Category], [Charge Code]);
CREATE INDEX IX_OrderAccessorials_Source   ON dbo.OrderAccessorials ([Source Invoice]);
CREATE INDEX IX_OrderAccessorials_BillTo   ON dbo.OrderAccessorials ([Bill To ID]);
GO

GRANT SELECT ON dbo.OrderAccessorials TO [reporting_svc];
GO
