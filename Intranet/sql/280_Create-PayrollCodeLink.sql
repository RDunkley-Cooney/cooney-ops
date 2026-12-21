-- Lists > Payroll > Codes: link a pay code (Treat as). Run once in the DBA database; safe to run twice.
--   Kind 'NotPaid' : a code Paymate adds to the earnings that is not paid out (a taxable benefit such as TaxBenefit / TXBenefit): left out of the Driver Pay Pay lines total and checks.
--   Kind 'SameAs'  : the workbook and Paymate name the same pay differently: the code's amounts are added to LinkedCode's line.
IF OBJECT_ID('dbo.PayrollCodeLink', 'U') IS NULL
CREATE TABLE dbo.PayrollCodeLink (
    Code       varchar(30) NOT NULL CONSTRAINT PK_PayrollCodeLink PRIMARY KEY,
    Kind       varchar(10) NOT NULL CONSTRAINT CK_PayrollCodeLink_Kind CHECK (Kind IN ('NotPaid', 'SameAs')),
    LinkedCode varchar(30) NULL,
    UpdatedBy  varchar(100) NOT NULL,
    UpdatedAt  datetime NOT NULL CONSTRAINT DF_PayrollCodeLink_At DEFAULT (GETDATE())
);
GO
GRANT SELECT ON dbo.PayrollCodeLink TO [report_ro];
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.PayrollCodeLink TO [fuel_editor];
GO
SELECT Code, Kind, LinkedCode FROM dbo.PayrollCodeLink ORDER BY Code;
