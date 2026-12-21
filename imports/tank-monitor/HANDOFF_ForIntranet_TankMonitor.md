# Handoff to the Intranet chat: yard bulk tank monitor (2026-11-23)

The Brantford yard's bulk diesel tank has a Franklin Electric tank monitor, and its daily reports (4:00 AM) are now
imported (Task 32) into CnySQL1 / DBA. Other yards can be added later; every view has a `Site` column. SELECT is
granted to `report_ro` and `reporting_svc`.

**Units:** litres, cm and °C.
- Gross is the volume as measured.
- Net is the volume corrected to 15 °C. Use **net** for usage and delivered amounts.

## Views

**`dbo.vFuelTankInventory`**: one row per tank reading (one a day for now).

| Column | |
|---|---|
| `Site`, `TankName`, `Product` | BRANTFORD / Diesel / Diesel |
| `ReadingTime`, `ReadingDate` | |
| `CapacityL`, `GrossL`, `NetL`, `UllageL` | ullage = room left in the tank |
| `PctFull` | gross ÷ capacity |
| `LevelCm`, `TempC`, `WaterL`, `WaterCm` | water above 0 is worth flagging |

**`dbo.vFuelTankDelivery`**: one row per bulk delivery into a tank.

| Column | |
|---|---|
| `Site`, `TankName`, `Product`, `DeliveryDate`, `StartTime`, `EndTime`, `Minutes` | |
| `DeliveredGrossL`, `DeliveredNetL` | litres added |
| `StartGrossL`, `EndGrossL`, `StartPctFull`, `EndPctFull` | the tank before and after |
| `StartTempC`, `EndTempC`, `EndWaterL`, `EndUllageL`, `CapacityL` | |

**`dbo.vFuelTankUsage`**: litres used between one reading and the next.

| Column | |
|---|---|
| `Site`, `TankName`, `Product`, `FromTime`, `ToTime`, `Hours` | |
| `FromNetL`, `ToNetL` | |
| `DeliveredNetL`, `Deliveries` | deliveries that ended between the two readings |
| `UsedNetL` | from + delivered − to |

## Suggested page: Yard Tanks (Fuel menu)

- **Tank cards:** for each site and tank, from the latest `vFuelTankInventory` row:
  - litres and `PctFull` as a gauge;
  - reading time, and an "old reading" flag if it's more than 2 days old;
  - water, if above 0.
- **Days left:** `NetL` ÷ the average daily `UsedNetL` over the last 14 days, from `vFuelTankUsage`.
- **Usage chart:** daily `UsedNetL` by `ToTime` date, with deliveries marked.
- **Deliveries table:** `vFuelTankDelivery`, newest first: date, start / end time, litres delivered (net), % full
  before → after.

## Notes

- The first data is one delivery (Nov 11, 51,751 L net) and one reading (Nov 23). Usage starts after the second
  daily reading.
- The yard pump transactions (`vFuelYard`, see `HANDOFF_ForIntranet_FuelYard.md`) are the fuel pumped *out*. If
  the pump system covers this tank, the pumps' litres and `UsedNetL` should be close. A later check page could show
  them side by side.
