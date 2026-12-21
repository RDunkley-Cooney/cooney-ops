-- Customer Rates: share one contact between accounts (Heidelberg CDN$ and US$ share people, say).
-- A contact still belongs to one account (RateContact.CustomerID, the owner); this table lists the OTHER accounts it also appears on.
-- Editing the contact changes it everywhere. "Primary" is kept per account (IsPrimary here is the primary flag on the linked account).
-- Run in the DBA database. Safe to run more than once.
IF OBJECT_ID('dbo.RateContactLink') IS NULL
BEGIN
    CREATE TABLE dbo.RateContactLink (
        ContactID  int NOT NULL,
        CustomerID int NOT NULL,                       -- the account the contact is shared WITH (not the owner)
        IsPrimary  bit NOT NULL CONSTRAINT DF_RateContactLink_Pri DEFAULT (0),
        CONSTRAINT PK_RateContactLink PRIMARY KEY (ContactID, CustomerID),
        CONSTRAINT FK_RateContactLink_Contact  FOREIGN KEY (ContactID)  REFERENCES dbo.RateContact (ContactID) ON DELETE CASCADE,
        CONSTRAINT FK_RateContactLink_Customer FOREIGN KEY (CustomerID) REFERENCES dbo.RateCustomer (CustomerID)   -- no cascade (it would be a second cascade path); the page removes the links before it deletes an account
    );
    CREATE INDEX IX_RateContactLink_Customer ON dbo.RateContactLink (CustomerID);
END
GO
GRANT SELECT ON dbo.RateContactLink TO [report_ro];
GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.RateContactLink TO [fuel_editor];
GO
SELECT 'RateContactLink' AS [Table], COUNT(*) AS Rows FROM dbo.RateContactLink;
