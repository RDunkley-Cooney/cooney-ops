CREATE VIEW dbo.vPhoneContact          -- one name per number: Manual, then Driver list, then Caller ID
AS
SELECT X.PhoneNumber, X.Name, X.Source, X.Kind, X.SourceKey
FROM (SELECT C.PhoneNumber, C.Name, C.Source, C.Kind, C.SourceKey,
             ROW_NUMBER() OVER (PARTITION BY C.PhoneNumber
                                ORDER BY CASE C.Source WHEN 'Manual' THEN 1 WHEN 'Driver list' THEN 2 ELSE 3 END) AS rn
      FROM dbo.PhoneContact C) X
WHERE X.rn = 1;
GO
