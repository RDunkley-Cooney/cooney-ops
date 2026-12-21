Fuel import - sample workbooks (original uploads, unmodified)

active\     The three files Import-FuelTaxData.ps1 imports
  TAX_CDN_8069_2026Jun.xlsx                           -> dbo.FuelTaxData
  Fuel_Details_August2026.xlsx                        -> dbo.FuelDetail
  FCA_Historical_Data_Jan_1_2025_to_Sep_28_2026.xlsx  -> dbo.FuelPrice (Location='FCA' monthly rows)

not-used\   Files reviewed and rejected - NOT imported (kept for reference only)
  FUEL_CDN_8069_2026Jan.xlsx   fuel grid, removed by request
  DIST_CDN_8069_2026Jan.xlsx   "wrong file", removed by request

template\   truckdata-import-fresh.zip - the Truck import package the Fuel routine was modelled on
