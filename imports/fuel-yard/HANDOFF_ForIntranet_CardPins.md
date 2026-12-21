# Handoff for the Intranet chat: fuel card register and PINs (Data, 2026-12-12)

Run after Rob runs scripts 20 and 21 on CnySQL1 / DBA.

## The register (read)
- `dbo.vFuelCardRegister`: one row per fuel card.
  - **Columns:** FuelCardRegisterID, Supplier (PetroPass / Ultramar / Shell / Stinson / Esso), CardNumber, CardLast6, CardLast, HolderName, DriverName ("First Last"), DriverType (Comp / OO / DS), VehicleNumber, Issued, Status, Notes, Source (Workbook / Intranet), UpdatedBy, UpdatedAt.
  - **Card numbers:** show CardLast6 only.
  - **Source:** loaded from the office's card workbook for now.
- `dbo.vFuelCardRegisterCheck`: the register against the purchases.
  - **Columns:** Issue, Supplier, CardLast6, HolderName, Status, RegisterTruck, UsedInTruck, Purchases, Purchases90d, LastUsed.
  - **Issues:** `Used, not in register`, `Inactive card used`, `Esso truck differs`, `Active, not used`.

## Editing (later, to replace the workbook)
- **Grants:** `dbo.FuelCardRegister` has INSERT and UPDATE for reporting_svc and fuel_editor.
- **On every edit:** set `Source = 'Intranet'`, `UpdatedBy` and `UpdatedAt`. From then on the workbook load leaves that card alone.

## PINs: a new permission, "View fuel card PINs"
- **Storage:** PINs are encrypted in `dbo.FuelCardPin`, and no login can SELECT that table. Only two procedures reach the PINs, both granted to reporting_svc.
- **Viewing:** `EXEC dbo.usp_FuelCardPinGet @FuelCardRegisterID = ?, @ViewedBy = '<intranet username>'`
  - **Returns:** Supplier, CardLast6, HolderName, Pin, OldPin, PinUpdatedBy, PinUpdatedAt.
  - **Logging:** every call is logged.
- **Changing:** `EXEC dbo.usp_FuelCardPinSet @Supplier = ?, @CardNumber = ?, @Pin = ?, @OldPin = ?, @By = '<intranet username>', @Source = 'Intranet'`
  - **Returns:** Changed / Same / No card.
  - **Logging:** every change is logged.
  - **Workbook:** a PIN set from the Intranet is never overwritten by the workbook load.
- **Log:** `dbo.FuelCardPinLog` holds LoggedAt, Action (View / Changed), Supplier, CardLast6, ByUser and Note. It never holds the PIN.

The Intranet uses one SQL login for everyone, so the permission check has to be on the Intranet side:
1. **Add the permission** "View fuel card PINs", off by default, in the user and role security settings. Only users with it see the "Show PIN" button or can call either procedure.
2. **Show on click only.** A "Show PIN" button fetches the PINs for one card and displays them for about 30 seconds. They should never be in the list, the page source, an export, a print view or a cache.
3. **Always pass `@ViewedBy` / `@By`** as the signed-in user, never a shared name.
4. **Optional:** a page listing `FuelCardPinLog` for the people with the permission.
