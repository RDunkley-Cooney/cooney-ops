CREATE PROCEDURE dbo.usp_WashVendorRate_Save
    @RateID         int = NULL,                 -- NULL = add
    @VendorID       int,
    @RateClass      varchar(10),
    @Rate           decimal(10,2),
    @EffectiveFrom  date = NULL,
    @EffectiveTo    date = NULL,
    @Comment        varchar(200) = NULL,
    @Source         varchar(30) = 'Keyed',
    @EnteredBy      varchar(100) = NULL
AS
BEGIN
    SET NOCOUNT ON;
    IF NOT EXISTS (SELECT 1 FROM dbo.WashVendor WHERE VendorID = @VendorID) BEGIN RAISERROR('No wash vendor with that VendorID.', 16, 1); RETURN; END
    IF @RateClass NOT IN ('Truck', 'Bunk', 'Trailer') BEGIN RAISERROR('The rate type must be Truck, Bunk or Trailer.', 16, 1); RETURN; END
    IF @Rate IS NULL OR @Rate < 0 BEGIN RAISERROR('Enter the rate.', 16, 1); RETURN; END
    IF @EffectiveTo IS NOT NULL AND @EffectiveFrom IS NOT NULL AND @EffectiveTo < @EffectiveFrom BEGIN RAISERROR('The end date cannot be before the start date.', 16, 1); RETURN; END
    IF EXISTS (SELECT 1 FROM dbo.WashVendorRate WHERE VendorID = @VendorID AND RateClass = @RateClass
                 AND ISNULL(EffectiveFrom, '19000101') = ISNULL(@EffectiveFrom, '19000101') AND (@RateID IS NULL OR RateID <> @RateID))
    BEGIN RAISERROR('That vendor already has a rate of that type starting on that date. Change that one instead.', 16, 1); RETURN; END
    IF @RateID IS NULL
    BEGIN
        INSERT INTO dbo.WashVendorRate (VendorID, RateClass, Rate, EffectiveFrom, EffectiveTo, Comment, Source, CreatedBy)
        VALUES (@VendorID, @RateClass, @Rate, @EffectiveFrom, @EffectiveTo, @Comment, @Source, ISNULL(@EnteredBy, SUSER_SNAME()));
        SET @RateID = SCOPE_IDENTITY();
    END
    ELSE
    BEGIN
        UPDATE dbo.WashVendorRate
        SET VendorID = @VendorID, RateClass = @RateClass, Rate = @Rate, EffectiveFrom = @EffectiveFrom, EffectiveTo = @EffectiveTo, Comment = @Comment,
            UpdatedBy = ISNULL(@EnteredBy, SUSER_SNAME()), UpdatedOn = GETDATE()
        WHERE RateID = @RateID;
        IF @@ROWCOUNT = 0 BEGIN RAISERROR('That rate no longer exists.', 16, 1); RETURN; END
    END
    EXEC dbo.usp_WashVendorRate_Sync @VendorID;
    SELECT @RateID AS RateID;
END
GO
