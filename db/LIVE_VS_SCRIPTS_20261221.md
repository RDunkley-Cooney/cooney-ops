# db/live vs the numbered scripts (2026-12-21)

Compared the 230 DBA objects exported to `db/live/DBA` with every `CREATE` / `ALTER` of a view, procedure,
function or trigger in the repo's `.sql` files (the last script that defines an object counts). Comments, case,
brackets and spacing are ignored. TMWAMS (2,951 objects) is TMT's own code: no script in the repo targets it, so it
is not compared. `db/live` is the truth where they disagree (CLAUDE.md).

| Result | Objects |
|---|---|
| Script matches the server | 93 |
| Script differs from the server | 30 |
| On the server, no script in the repo | 107 |
| Script in the repo, not on the server | 2 |

## Script differs from the server

In the five read line by line (the ones with a note), the server has the newer version: a fix made after the script,
probably a `b` / `c` follow-up from the old chats that never reached the repo. The other 25 were not read line by line;
expect the same, but check the `db/live` file before relying on the script.

| Object | Script | Note |
|---|---|---|
| `dbo.usp_CompareOrder` | `exports/orders-reporting/18_CompareOrder_Proc_Create.sql` | server adds WITH (NOLOCK) |
| `dbo.usp_FuelTransactionRefresh` | `imports/fuel-yard/07_FuelTransaction.sql` |  |
| `dbo.usp_FuelYardMatch` | `Intranet/sql/250_Yard-Manual-Match.sql` |  |
| `dbo.usp_LinkPayrollDriverAssets` | `imports/driver-pay/01b_DriverPay_DriverAssetLink_v2.sql` |  |
| `dbo.usp_PSPurgeRaw` | `imports/platform-science/sql/16_PS_VehiclePosition_Create.sql` |  |
| `dbo.usp_RefreshOpenWorkOrders` | `exports/annual-safety/20_OpenWorkOrders_RefreshProc_Create.sql` |  |
| `dbo.usp_RefreshOrderLegs` | `exports/orders-reporting/07_OrderLegs_RefreshProc_Create.sql` |  |
| `dbo.usp_RefreshOrdersReporting` | `exports/orders-reporting/05_RefreshProc_Create.sql` |  |
| `dbo.usp_RefreshTrailerAssetInfo` | `exports/annual-safety/14_TrailerAssetInfo_RefreshProc_Create.sql` |  |
| `dbo.usp_WashInvoice_SetCost` | `imports/asset-washes/sql/01_AssetWash_Tables_Create.sql` | server adds @RateConfirmed |
| `dbo.usp_WashVendor_Save` | `imports/asset-washes/sql/01_AssetWash_Tables_Create.sql` |  |
| `dbo.vBrokerPayLineCheck` | `imports/broker-pay/03_BrokerPayLineCheck_View.sql` |  |
| `dbo.vDriverPayCheck` | `imports/driver-pay/02_DriverPay_Check_Views.sql` | server also takes employees whose Xref Dept is TKEAST/TKWEST |
| `dbo.vDriverPayItemCheck` | `imports/driver-pay/02_DriverPay_Check_Views.sql` |  |
| `dbo.vFuelReconTank` | `imports/fuel-yard/08_FuelReconciliation.sql` |  |
| `dbo.vFuelReconTankDEF` | `imports/fuel-yard/10_FuelRecon_DEF.sql` |  |
| `dbo.vFuelReconTruck` | `imports/fuel-yard/08_FuelReconciliation.sql` |  |
| `dbo.vFuelSupplierBillMonth` | `imports/fuel-yard/19_FuelSupplierBill.sql` | server maps Ultramar / Petro-Canada tags |
| `dbo.vFuelTransactionFraudMatch` | `imports/fuel-yard/17_FuelFraud.sql` |  |
| `dbo.vGPSPosition` | `imports/platform-science/sql/16_PS_VehiclePosition_Create.sql` |  |
| `dbo.vPhoneCall` | `imports/phones/sql/01_PhoneCall.sql` |  |
| `dbo.vPhoneCallLeg` | `imports/phones/sql/01_PhoneCall.sql` |  |
| `dbo.vPNetFuelFill` | `imports/pnet-oi/sql/08_PNetFuelFill_EventLookups.sql` |  |
| `dbo.vPSDriverLog` | `imports/platform-science/sql/12_PS_DutyStatus_Login_Create.sql` |  |
| `dbo.vPSInspectionDefectStatus` | `imports/platform-science/sql/05_PSInspectionRepairEvent_Create.sql` |  |
| `dbo.vServiceDriverShiftCheck` | `imports/service-drivers/03_ServiceDriverShiftCheck_View.sql` |  |
| `dbo.vServiceDriverShiftGPS` | `imports/service-drivers/04_ServiceDriverShiftGPS_View.sql` |  |
| `dbo.vSpeedGaugeFeedStatus` | `imports/speedgauge/sql/02_SpeedGauge_Views_Procs.sql` | server never flags score_history as late |
| `dbo.vWashInvoiceCheck` | `imports/asset-washes/sql/01_AssetWash_Tables_Create.sql` |  |
| `dbo.vWashLineCost` | `imports/asset-washes/sql/01_AssetWash_Tables_Create.sql` |  |

## Script in the repo, not on the server

- `dbo.vpmduebyunit` (`exports/annual-safety/23_PMDueByUnit_View_Create.sql`): never run, or dropped later.
- `dbo.vw_importdailysummary` (`imports/gps/03_Create-ImportLog-Table.sql`): never run, or dropped later.

## On the server, no script in the repo

Mostly the Data Health / Data Coverage / feed objects, the fuel-yard views and the wash and payroll procs, whose
scripts stayed in the old chats. `db/live` now holds their definitions, so nothing is lost.

**Views (53):** `vBrokerPaySettlementRepeat`, `vDataCoverageDriverDay`, `vDataCoverageDriverSummary`, `vDataCoverageFleetCheck`, `vDataCoverageIdCheck`, `vDataCoveragePayPeriod`, `vDataCoverageReport`, `vDataCoverageReportStatus`, `vDataCoverageSourceDay`, `vDataCoverageTrailerDay`, `vDataCoverageTrailerSummary`, `vDataCoverageUnitDay`, `vDataCoverageUnitSummary`, `vDataHealthCheckStatus`, `vDataHealthWorkList`, `vDriverAssetInfo`, `vFeedDataDay`, `vFeedDay`, `vFeedLastSeen`, `vFeedRowException`, `vFeedRun`, `vFuelPriceFcaMonth`, `vFuelReconPool`, `vFuelReconProof`, `vFuelSupplierInvoiceCheck`, `vFuelSupplierInvoiceLogCheck`, `vFuelYard`, `vFuelYardCardMonth`, `vFuelYardCardUnit`, `vFuelYardDelivery`, `vFuelYardDeliveryInvoice`, `vFuelYardDeliveryInvoiceRaw`, `vFuelYardDeliveryMonth`, `vFuelYardDeliveryTankCheck`, `vFuelYardDipDaily`, `vFuelYardInvoice`, `vFuelYardInvoiceCost`, `vFuelYardMatchDetail`, `vFuelYardMonthCheck`, `vFuelYardMonthCheckAccount`, `vFuelYardReceived`, `vFuelYardReceivedDelivery`, `vFuelYardReceivedDeliveryCalc`, `vGateCardActivity`, `vGPSDriverList`, `vGPSUnitList`, `vPhoneContact`, `vPNetPerformXTruckDay`, `vPSInspectionTMW`, `vTaskRun`, `vTMWBlocking`, `vTrailerTMWLocation`, `vTruckData`

**Procedures (49):** `InsertTaskDetailRecord`, `InsertTaskExecutionLog`, `InsertTaskFileLog`, `RefreshOrderGpsStops`, `RefreshServiceDriverShiftCheck`, `RefreshTelematicsDriverDayVehicles`, `RefreshTelematicsTruckTripDrivers`, `usp_ArchiveBrokerPaySettlement`, `usp_ArchiveDriverPaySettlement`, `usp_ArchivePayrollJournal`, `usp_CaptureTMWBlocking`, `usp_DataCoverageDriverStatusRefresh`, `usp_DataCoverageRefresh`, `usp_DataHealthRun`, `usp_DataHealthRunNow`, `usp_DeleteBrokerPaySettlement`, `usp_FeedExpectationSave`, `usp_FeedLastSeenRefresh`, `usp_FeedRowExceptionResolve`, `usp_FeedRowExceptionWrite`, `usp_FeedRunWrite`, `usp_FeedStatusRunNow`, `usp_FuelSupplierInvoiceLoad`, `usp_FuelTransactionUnitSet`, `usp_FuelYardCardUnitLearn`, `usp_FuelYardPriceSync`, `usp_FuelYardReceivedRefresh`, `usp_FuelYardTransLoad`, `usp_GateCardLoad`, `usp_MaintenanceSnapshot_Capture`, `usp_PhoneContactRefresh`, `usp_PNetTruckFuelCalRefresh`, `usp_ProcessOrderGpsStopsQueue`, `usp_PSFillPositionLocation`, `usp_PSFillPositionPlace`, `usp_PSMatchUnits`, `usp_QueueOrderGpsStops`, `usp_RefreshGPSPlace`, `usp_RefreshOrdersQuick`, `usp_RefreshOrderTrailerEvents`, `usp_TractorInServiceRefresh`, `usp_VerifyBrokerPay`, `usp_WashInvoice_AddLines`, `usp_WashInvoice_Delete`, `usp_WashLine_Delete`, `usp_WashLine_SetAmounts`, `usp_WashVendorRate_Delete`, `usp_WashVendorRate_Save`, `usp_WashVendorRate_Sync`

**Functions (1):** `fnWashRateAt`

**Triggers (4):** `TR_PSViolation_Dedupe`, `TR_PSViolationEvent_Dedupe`, `TR_PSViolationRange_Dedupe`, `trg_PayrollEmployeeXref_TmwFromPNet`

## Suggested way forward

- Don't recreate old scripts. Treat `db/live` as the starting point: a change to an existing object starts from its
  `db/live` file, goes into a new numbered script, and `tools/Export-DbObjects.ps1` is re-run after each deploy.
- Decide whether `vPMDueByUnit` should exist (script 23 in annual-safety) and whether `vw_ImportDailySummary`
  is still wanted (gps/03).
