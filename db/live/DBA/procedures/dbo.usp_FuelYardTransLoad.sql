CREATE PROCEDURE dbo.usp_FuelYardTransLoad
AS
BEGIN
    SET NOCOUNT ON;
    DECLARE @Staged int, @NoDate int, @DupInFile int, @Inserted int, @Updated int;

    SELECT @Staged = COUNT(*) FROM dbo.FuelYardTransStage;

    DELETE FROM dbo.FuelYardTransStage WHERE TransDateTime IS NULL;
    SET @NoDate = @@ROWCOUNT;

    UPDATE dbo.FuelYardTransStage
    SET PCUID = ISNULL(PCUID, 0), TransNo = ISNULL(TransNo, 0), PumpID = ISNULL(PumpID, 0)
    WHERE PCUID IS NULL OR TransNo IS NULL OR PumpID IS NULL;

    ;WITH S AS (
        SELECT ROW_NUMBER() OVER (PARTITION BY PCUID, TransNo, TransDateTime, PumpID ORDER BY AccessID DESC) AS rn
        FROM dbo.FuelYardTransStage
    )
    DELETE FROM S WHERE rn > 1;
    SET @DupInFile = @@ROWCOUNT;

    BEGIN TRAN;

    UPDATE T
    SET AccessID = S.AccessID, TankID = S.TankID, ProductID = S.ProductID, VehicleNo = S.VehicleNo, OperatorNo = S.OperatorNo,
        FacilityCode_Veh = S.FacilityCode_Veh, FacilityCode_Op = S.FacilityCode_Op,
        LongCardNumber_Veh = S.LongCardNumber_Veh, LongCardNumber_Op = S.LongCardNumber_Op,
        AccountID_Veh = S.AccountID_Veh, AccountID_Op = S.AccountID_Op, UnitDesc = S.UnitDesc, UserUnit = S.UserUnit, Term = S.Term,
        Odometer = S.Odometer, OdometerPrev = S.OdometerPrev, [Hours] = S.[Hours], HoursPrev = S.HoursPrev,
        Misc1 = S.Misc1, Misc2 = S.Misc2, Misc3 = S.Misc3,
        FuelIssued = S.FuelIssued, FuelReceived = S.FuelReceived, TankVolume = S.TankVolume,
        FuelPrice = S.FuelPrice, FuelCost = S.FuelCost, FuelDiscount = S.FuelDiscount,
        Total = S.Total, TotalBeforeGSTPST = S.TotalBeforeGSTPST, TotalCost = S.TotalCost,
        Tax1 = S.Tax1, Tax2 = S.Tax2, Tax3 = S.Tax3, TaxGroupName = S.TaxGroupName, Licence = S.Licence, Remarks = S.Remarks,
        Processed = S.Processed, Posted = S.Posted, DatePosted = S.DatePosted, InvoiceNo = S.InvoiceNo,
        IsC600Transaction = S.IsC600Transaction, UpdatedAt = GETDATE()
    FROM dbo.FuelYardTrans AS T
    JOIN dbo.FuelYardTransStage AS S
      ON S.PCUID = T.PCUID AND S.TransNo = T.TransNo AND S.TransDateTime = T.TransDateTime AND S.PumpID = T.PumpID
    WHERE EXISTS (
        SELECT S.AccessID, S.TankID, S.ProductID, S.VehicleNo, S.OperatorNo, S.UnitDesc, S.UserUnit, S.Odometer, S.[Hours],
               S.Misc1, S.Misc2, S.Misc3, S.FuelIssued, S.FuelPrice, S.Total, S.TotalCost, S.Licence,
               CAST(S.Remarks AS nvarchar(4000)), S.Processed, S.Posted, S.DatePosted, S.InvoiceNo
        EXCEPT
        SELECT T.AccessID, T.TankID, T.ProductID, T.VehicleNo, T.OperatorNo, T.UnitDesc, T.UserUnit, T.Odometer, T.[Hours],
               T.Misc1, T.Misc2, T.Misc3, T.FuelIssued, T.FuelPrice, T.Total, T.TotalCost, T.Licence,
               CAST(T.Remarks AS nvarchar(4000)), T.Processed, T.Posted, T.DatePosted, T.InvoiceNo
    );
    SET @Updated = @@ROWCOUNT;

    INSERT INTO dbo.FuelYardTrans (
        PCUID, TransNo, TransDateTime, PumpID, AccessID, TankID, ProductID, VehicleNo, OperatorNo,
        FacilityCode_Veh, FacilityCode_Op, LongCardNumber_Veh, LongCardNumber_Op, AccountID_Veh, AccountID_Op,
        UnitDesc, UserUnit, Term, Odometer, OdometerPrev, [Hours], HoursPrev, Misc1, Misc2, Misc3,
        FuelIssued, FuelReceived, TankVolume, FuelPrice, FuelCost, FuelDiscount, Total, TotalBeforeGSTPST, TotalCost,
        Tax1, Tax2, Tax3, TaxGroupName, Licence, Remarks, Processed, Posted, DatePosted, InvoiceNo, IsC600Transaction)
    SELECT S.PCUID, S.TransNo, S.TransDateTime, S.PumpID, S.AccessID, S.TankID, S.ProductID, S.VehicleNo, S.OperatorNo,
        S.FacilityCode_Veh, S.FacilityCode_Op, S.LongCardNumber_Veh, S.LongCardNumber_Op, S.AccountID_Veh, S.AccountID_Op,
        S.UnitDesc, S.UserUnit, S.Term, S.Odometer, S.OdometerPrev, S.[Hours], S.HoursPrev, S.Misc1, S.Misc2, S.Misc3,
        S.FuelIssued, S.FuelReceived, S.TankVolume, S.FuelPrice, S.FuelCost, S.FuelDiscount, S.Total, S.TotalBeforeGSTPST, S.TotalCost,
        S.Tax1, S.Tax2, S.Tax3, S.TaxGroupName, S.Licence, S.Remarks, S.Processed, S.Posted, S.DatePosted, S.InvoiceNo, S.IsC600Transaction
    FROM dbo.FuelYardTransStage AS S
    WHERE NOT EXISTS (SELECT 1 FROM dbo.FuelYardTrans AS T
                      WHERE T.PCUID = S.PCUID AND T.TransNo = S.TransNo AND T.TransDateTime = S.TransDateTime AND T.PumpID = S.PumpID);
    SET @Inserted = @@ROWCOUNT;

    DELETE FROM dbo.FuelYardTransStage;
    COMMIT;

    SELECT @Staged AS Staged, @Inserted AS Inserted, @Updated AS Updated,
           @Staged - @NoDate - @DupInFile - @Inserted - @Updated AS Unchanged, @NoDate AS NoDate, @DupInFile AS DupInFile;
END
GO
