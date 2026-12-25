<?php
/**
 * Fuel Summary Report AJAX data endpoint.
 *
 * dbo.FuelTaxData is one row per Unit / Fuel Type / calendar Month (the
 * "Unit Tax Grid" import) -- already a period summary, same shape as
 * dbo.PNetTruckData/PNetDriverData elsewhere in this app. dbo.FuelDetail is
 * one row per individual fuel PURCHASE (the "Fuel Detail Report" import),
 * with no shared transaction ID or foreign key back to FuelTaxData -- the
 * two are only ever joined by matching (VehicleNumber, PurchaseDate falling
 * inside the tax row's PeriodStartDate..PeriodEndDate window).
 *
 * Per the request ("uses the tax table as a starting point that then uses
 * the details as the second layer"): FuelTaxData is the top-level, flat,
 * sortable/paginated grain (mode=summary, the default) and FuelDetail is a
 * drill-down under one expanded tax row (mode=detail), same
 * expand-a-row-inline pattern Truck/Driver Reports use for their group
 * rows -- just keyed by FuelTaxData.id instead of a GROUP BY key, since
 * every tax row is already its own single group here.
 *
 * Modes:
 *   - lookups: Unit/Fuel Type dropdown options, scoped to the selected
 *     period range and cross-filtered by whichever other selection is active
 *   - summary (default): stats + a flat, sortable, paginated page of
 *     FuelTaxData rows
 *   - detail: the FuelDetail purchases inside one FuelTaxData row's
 *     Unit + period window
 */

// JSON endpoint -- a 401 has to come back as JSON, not an HTML login-page redirect.
define('API_ENDPOINT', true);
require __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/contract-fuel.php';   // broker_fuel_price_cols()
$okKey = false; foreach (['fuel-summary', 'fuel-compare', 'fuel-broker-chargeback', 'executive-operations'] as $k) { if (user_can_access_page($k)) { $okKey = true; break; } }   // the pages that read this endpoint
if (!$okKey) { http_response_code(403); header('Content-Type: application/json'); echo json_encode(['success' => false, 'error' => 'Not permitted']); exit; }   // a user without this page cannot read or save through its endpoint

// dbo.VehicleAssetInfo is the manually-maintained per-truck asset table
// (Make/Model/Year/Type[cab]/EngineMake/EngineModel/Owned) shared with
// Truck/Driver/Combined Reports, keyed by VehicleNumber (its own column is
// called "Number"). Always a LEFT JOIN -- not every unit has an asset row.
//
// Ownership ("Type" in the Asset Selection box: Company/Broker) used to be
// pulled from dbo.PNetTruckData.VehicleType (a trip-level telematics column,
// deduped to one most-recently-seen value per unit via OUTER APPLY). That
// was replaced by VehicleAssetInfo's own manually-maintained Owned column --
// PNetTruckData.VehicleType reflects the most recent trip's classification,
// which could go stale or drift, and conflated a telematics concept with
// what is really a static asset attribute (same table Make/Model/Cab/Year
// already live on). Owned is filtered here exactly like Make/Model/Cab/etc,
// no extra join required.
const FUEL_ASSET_JOIN = 'LEFT JOIN dbo.VehicleAssetInfo va ON va.Number = FuelTaxData.VehicleNumber';

// This report shows FOUR cost calculations side by side for every row, all computed
// together rather than behind a filter the person has to pick one of:
//   - Internal: dbo.FuelPrice.YardPrice for every purchase (this report's original, only
//     rate before FCAPrice existed).
//   - External: dbo.FuelPrice.FCAPrice for every purchase.
//   - Combined: decided PER PURCHASE by the raw location's own
//     dbo.FuelLocationXref.SupplierType -- an External-flagged location prices off
//     FCAPrice, everything else (Internal, or not yet classified) off YardPrice.
//   - Broker: what this unit's fuel would cost at the Broker rate table instead of the
//     Company one -- same per-purchase SupplierType split as Combined (External location
//     -> BrokerCardlock, everything else -> BrokerYard), just reading the Broker* columns
//     off dbo.FuelPrice instead of YardPrice/FCAPrice. This is the rate used to charge
//     fuel back to Broker-owned trucks (dbo.VehicleAssetInfo.Owned = 'Broker'); it's
//     computed for every unit the same way Internal/External already are for every unit
//     regardless of ownership (a "what would this cost at rate X" column, not a filtered
//     one) -- filter to Owned = Broker (the existing Asset Selection filter) to see only
//     the units it's actually meant to be charged against.
// fuel_price_mode_expr() is the one place that maps a mode name to its SQL rate
// expression; fuel_cost_apply_sql() below uses it four times over so the modes can never
// drift out of sync with each other.
// dbo.FuelPrice is one narrow row per price change (StartDate | Location | Price) -- see
// sql/52. A purchase's rate for a given location is the row for that location with the
// latest StartDate on or before the purchase date, so one record can stay in effect for
// months. This OUTER APPLY exposes the five rates as columns of alias $alias so every cost
// expression below can keep reading $alias.BellevilleYard / BrantfordYard (the "Branford
// Yard" location) / FCAPrice / BrokerYard / BrokerCardlock.
const FUEL_PRICE_LOCATIONS = [
    'BellevilleYard' => 'Belleville Yard',
    'BrantfordYard'  => 'Branford Yard',
    'FCAPrice'       => 'FCA Weekly',    // the FCA week the purchase falls in (rows start on a Monday); the column keeps its old name FCAPrice so the expressions below did not change
    'BrokerYard'     => 'Broker Yard',
    'BrokerCardlock' => 'Broker Cardlock',
];
function fuel_price_lookup_sql($fdAlias = 'fd', $alias = 'pr') {
    $cols = [];
    foreach (FUEL_PRICE_LOCATIONS as $col => $loc) {
        if ($col === 'BrokerYard' || $col === 'BrokerCardlock') continue;   // below: a unit with a union contract has its own
        $cols[] = "(SELECT TOP (1) fp.Price FROM dbo.FuelPrice fp WHERE fp.Location = '$loc' AND fp.StartDate <= $fdAlias.PurchaseDate ORDER BY fp.StartDate DESC) AS $col";
    }
    $cols[] = broker_fuel_price_cols(get_pdo(), "$fdAlias.VehicleNumber", "$fdAlias.PurchaseDate");
    return "OUTER APPLY (SELECT " . implode(",\n            ", $cols) . ") $alias";
}
// dbo.FuelPrice has one yard rate per yard (Belleville Yard / Branford Yard locations). The
// yard a purchase is priced at comes from its location name (the Location Cross-Reference's
// standard name when mapped, else the raw FuelDetail location): "Belleville" -> BellevilleYard,
// "Brantford"/"Branford" -> BrantfordYard. Any other location (e.g. a cardlock site priced at
// the Internal rate) uses BellevilleYard, falling back to BrantfordYard when that's blank.
function fuel_yard_price_expr($priceAlias = 'pr', $xrefAlias = 'flx', $fdAlias = 'fd') {
    $loc = "COALESCE(NULLIF(LTRIM(RTRIM($xrefAlias.StandardName)), ''), $fdAlias.Location)";
    return "(CASE WHEN $loc LIKE '%Belleville%' THEN $priceAlias.BellevilleYard"
        . " WHEN $loc LIKE '%Bran%ford%' THEN $priceAlias.BrantfordYard"
        . " ELSE COALESCE($priceAlias.BellevilleYard, $priceAlias.BrantfordYard) END)";
}
const FUEL_PRICE_MODES = ['Internal', 'External', 'Combined', 'Broker'];
function fuel_price_mode_expr($mode, $priceAlias = 'pr', $xrefAlias = 'flx', $fdAlias = 'fd') {
    $yardExpr = fuel_yard_price_expr($priceAlias, $xrefAlias, $fdAlias);
    switch ($mode) {
        case 'External':
            return "$priceAlias.FCAPrice";
        case 'Combined':
            return "CASE WHEN $xrefAlias.SupplierType = 'External' THEN $priceAlias.FCAPrice ELSE $yardExpr END";
        case 'Broker':
            return "CASE WHEN $xrefAlias.SupplierType = 'External' THEN $priceAlias.BrokerCardlock ELSE $priceAlias.BrokerYard END";
        case 'Internal':
        default:
            return $yardExpr;
    }
}

// dbo.FuelDetail carries the purchase's own recorded TotalCost and CostPerLitre (a 0 in
// either means "not recorded" -- yard fuel is imported with 0 -- hence NULLIF(..., 0)).
//   - Internal: ALWAYS litres x the Fuel Pricing YardPrice lookup, for every purchase and
//     every unit, whatever FuelDetail says.
//   - External: the purchase's recorded (true) price when it has one -- TotalCost, else
//     litres x CostPerLitre -- otherwise litres x the Fuel Pricing FCAPrice lookup.
//   - Combined: per purchase by FuelLocationXref.SupplierType -- an External location takes
//     the External figure, anything else (yard fuel) the Internal figure.
//   - Broker: always a pure Broker rate-table figure, never a recorded one.
// ($vaAlias is accepted but unused -- an earlier version keyed this off
// dbo.VehicleAssetInfo.Owned; the rule is now the same for every unit.)
function fuel_cost_expr($mode, $fdAlias = 'fd', $priceAlias = 'pr', $xrefAlias = 'flx', $vaAlias = null) {
    $L = "$fdAlias.Litres";
    $yardRate = fuel_yard_price_expr($priceAlias, $xrefAlias, $fdAlias);
    $yard = "$L * $yardRate";
    $ext = "COALESCE(NULLIF($fdAlias.TotalCost, 0), $L * COALESCE(NULLIF($fdAlias.CostPerLitre, 0), $priceAlias.FCAPrice))";
    switch ($mode) {
        case 'Broker':
            return "$L * (" . fuel_price_mode_expr('Broker', $priceAlias, $xrefAlias) . ")";
        case 'External':
            return $ext;
        case 'Combined':
            return "CASE WHEN $xrefAlias.SupplierType = 'External' THEN $ext ELSE $yard END";
        case 'Internal':
        default:
            return $yard;
    }
}
// Per-litre price for the same mode (same branches as fuel_cost_expr()).
function fuel_unit_price_expr($mode, $fdAlias = 'fd', $priceAlias = 'pr', $xrefAlias = 'flx', $vaAlias = null) {
    $yardRate = fuel_yard_price_expr($priceAlias, $xrefAlias, $fdAlias);
    $ext = "COALESCE(NULLIF($fdAlias.CostPerLitre, 0), NULLIF($fdAlias.TotalCost, 0) / NULLIF($fdAlias.Litres, 0), $priceAlias.FCAPrice)";
    switch ($mode) {
        case 'Broker':
            return "(" . fuel_price_mode_expr('Broker', $priceAlias, $xrefAlias) . ")";
        case 'External':
            return $ext;
        case 'Combined':
            return "CASE WHEN $xrefAlias.SupplierType = 'External' THEN $ext ELSE $yardRate END";
        case 'Internal':
        default:
            return $yardRate;
    }
}
// 1 when the figure fuel_cost_expr() picks for this mode came from the purchase's own
// recorded FuelDetail price rather than the Fuel Pricing table (drives the "already
// populated" highlight in the purchase drill-downs).
function fuel_is_actual_expr($mode, $fdAlias = 'fd', $xrefAlias = 'flx', $vaAlias = null) {
    $has = "(NULLIF($fdAlias.TotalCost, 0) IS NOT NULL OR NULLIF($fdAlias.CostPerLitre, 0) IS NOT NULL)";
    switch ($mode) {
        case 'External':
            return "CASE WHEN $has THEN 1 ELSE 0 END";
        case 'Combined':
            return "CASE WHEN $has AND $xrefAlias.SupplierType = 'External' THEN 1 ELSE 0 END";
        default: // Internal, Broker: always rate-table figures
            return "0";
    }
}

// ---- True dollar cost, from dbo.FuelPrice (the Fuel Pricing page's per-litre rate
// table: a YardPrice and an FCAPrice, each effective over a StartDate..EndDate range)
// applied to each actual dbo.FuelDetail purchase -- not an estimate off a single blended
// rate, the real price that was in effect on that purchase's own date. A purchase whose
// date happens to fall inside more than one price range (nothing in the schema stops
// overlapping ranges, even though the Fuel Pricing page doesn't intend that) takes the
// range with the latest StartDate -- the same "most specific/most recent applicable
// rate" tie-break a rate table like this normally wants.
//
// Fuel Pricing typically only has data going back to when that page was set up, and
// FCAPrice is newer still and may be blank even where YardPrice is set, so a lot of
// purchases won't have a matching rate for one mode or another -- those contribute 0 to
// that mode's cost sum, not a guess. Each mode's own UnpricedLitres tracks how many
// litres fell into that gap so the frontend can show "$X (partial -- Y L unpriced)"
// instead of a cost figure that looks complete but silently excludes real fuel.
//
// This is an OUTER APPLY (belongs in a query's FROM clause, joined once per correlated
// FuelTaxData row) rather than three separate pairs of scalar subqueries -- it computes
// all three modes' TotalCost/UnpricedLitres together in ONE pass over that row's matching
// FuelDetail purchases. Every query below that wants these joins this once (as alias
// "fc") and reads fc.TotalCost{Internal,External,Combined}/
// fc.UnpricedLitres{Internal,External,Combined} like any other column -- SUM() them for
// an aggregate, or select them directly for a single row (see fuel_cost_select_cols()
// and fuel_cost_map_fields() below, which keep every query and its PHP mapping in sync
// on the same six column names). Needs IX_FuelDetail_Vehicle_PurchaseDate (sql/37) to
// seek straight to a unit's purchases for the period instead of scanning all of
// FuelDetail once per FuelTaxData row -- without it this join is what made the report
// painfully slow the moment cost was added.
function fuel_cost_apply_sql($vehicleCol, $startCol, $endCol, $alias = 'fc') {
    $selectParts = [];
    foreach (FUEL_PRICE_MODES as $mode) {
        $costExpr = fuel_cost_expr($mode);
        $selectParts[] = "SUM($costExpr) AS TotalCost$mode";
        $selectParts[] = "SUM(CASE WHEN $costExpr IS NULL THEN fd.Litres END) AS UnpricedLitres$mode";
    }
    $selectSql = implode(",\n            ", $selectParts);
    $inner = "SELECT
            $selectSql
        FROM " . fuel_detail_src() . " fd
        LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location
        " . fuel_price_lookup_sql('fd', 'pr') . "
        WHERE fd.VehicleNumber = $vehicleCol
          AND fd.PurchaseDate >= $startCol AND fd.PurchaseDate <= $endCol";
    if (!fuel_rebate_ok()) {
        return "OUTER APPLY ($inner) AS $alias";
    }
    // PTO rebate (dbo.PTORebateMonthly, Fuel Reporting > PTO Fuel Rebate): the rebate for this
    // unit's months inside the row's period is netted off the Internal / External / Combined
    // cost. Broker-owned units (VehicleAssetInfo.Owned = 'Broker') get no rebate, and the Broker
    // column (a rate-table charge) is never reduced. Exposed as PtoRebate so it can be shown.
    $net = [];
    foreach (FUEL_PRICE_MODES as $mode) {
        $net[] = $mode === 'Broker'
            ? "x.TotalCostBroker AS TotalCostBroker"
            : "CASE WHEN x.TotalCost$mode IS NULL THEN NULL ELSE x.TotalCost$mode - ISNULL(rb.Rebate, 0) END AS TotalCost$mode";
        $net[] = "x.UnpricedLitres$mode AS UnpricedLitres$mode";
    }
    $net[] = "rb.Rebate AS PtoRebate";
    return "OUTER APPLY (
        SELECT " . implode(",\n            ", $net) . "
        FROM ($inner) x
        OUTER APPLY (
            SELECT SUM(m." . fuel_rebate_col() . ") AS Rebate
            FROM " . fuel_rebate_src() . " m
            WHERE LTRIM(RTRIM(m.Unit)) = CAST($vehicleCol AS varchar(20))
              AND m.RebateMonth >= DATEADD(month, DATEDIFF(month, 0, $startCol), 0)
              AND m.RebateMonth <= $endCol
              AND NOT EXISTS (SELECT 1 FROM dbo.VehicleAssetInfo vb WHERE vb.Number = $vehicleCol AND vb.Owned = 'Broker')
        ) rb
    ) AS $alias";
}
// Pre-bound to FuelTaxData's own columns -- what every query below except the
// leaf-purchase (mode=detail) one actually uses.
function fuel_taxrow_cost_apply_sql($alias = 'fc') {
    return fuel_cost_apply_sql('FuelTaxData.VehicleNumber', 'FuelTaxData.PeriodStartDate', 'FuelTaxData.PeriodEndDate', $alias)
        . fuel_order_apply_sql();
}
// Order Fuel Surcharge: the Fuel Surcharge billed on customer orders (dbo.OrdersReporting)
// whose Delivery Tractor is this unit and whose Delivery Date falls inside this row's period --
// the same match the Broker Chargeback report uses for its Order Fuel Surcharge column.
// OrdersReporting stores tractors with a trailing "T" (2404T) while FuelTaxData uses the bare
// number, so both spellings are accepted. $GLOBALS['FUEL_ORDER_OK'] is set once the endpoint
// has confirmed report_ro can read that view; until then (or if it can't) the column is simply
// empty and every query is unchanged.
function fuel_rebate_ok() {
    return !empty($GLOBALS['FUEL_REBATE_OK']);
}
// The rebate netted off the cost is what Cooney keeps: the claim less the processor's share (sql/252, dbo.vPTORebateMonthlyNet.NetRebate).
// Without that view the gross figure is used, exactly as before.
function fuel_rebate_src() { return !empty($GLOBALS['FUEL_REBATE_NET']) ? 'dbo.vPTORebateMonthlyNet' : 'dbo.PTORebateMonthly'; }
function fuel_rebate_col() { return !empty($GLOBALS['FUEL_REBATE_NET']) ? 'NetRebate' : 'Rebate'; }
function fuel_order_ok() {
    return !empty($GLOBALS['FUEL_ORDER_OK']);
}
function fuel_order_apply_sql($alias = 'oc') {
    if (!fuel_order_ok()) return '';
    return "
        OUTER APPLY (
            SELECT SUM(o.[Fuel Surcharge]) AS OrderFuel
            FROM [DBA].[dbo].[OrdersReporting] o
            WHERE o.[Order Status] = 'CMP' AND LTRIM(RTRIM(o.[Delivery Tractor])) IN (CAST(FuelTaxData.VehicleNumber AS varchar(20)), CAST(FuelTaxData.VehicleNumber AS varchar(20)) + 'T')
              AND o.[Delivery Date Only] >= FuelTaxData.PeriodStartDate
              AND o.[Delivery Date Only] < DATEADD(day, 1, FuelTaxData.PeriodEndDate)
        ) AS $alias";
}
// SELECT-list fragment for the six fc.* cost columns -- $agg=true SUMs them (for a
// GROUP BY query), $agg=false selects them as-is (for a flat per-row query). Keeping this
// in one place means every query reads/writes the exact same six column names that
// fuel_cost_map_fields() below expects back.
function fuel_cost_select_cols($agg, $fcAlias = 'fc') {
    $parts = [];
    foreach (FUEL_PRICE_MODES as $mode) {
        foreach (['TotalCost', 'UnpricedLitres'] as $base) {
            $col = "$base$mode";
            $expr = $agg ? "SUM($fcAlias.$col)" : "$fcAlias.$col";
            $parts[] = "$expr AS $col";
        }
    }
    if (fuel_order_ok()) {
        $parts[] = $agg ? "SUM(oc.OrderFuel) AS OrderFuel" : "oc.OrderFuel AS OrderFuel";
    }
    if (fuel_rebate_ok()) {
        $parts[] = $agg ? "SUM($fcAlias.PtoRebate) AS PtoRebate" : "$fcAlias.PtoRebate AS PtoRebate";
    }
    return implode(",\n                    ", $parts);
}
// Maps one result row/group's six raw TotalCost{Mode}/UnpricedLitres{Mode} columns into
// the camelCase totalCost{Mode}/unpricedLitres{Mode} fields the frontend reads for all
// three pricing columns at once -- merge this into every row/group/month the frontend
// renders a cost for.
function fuel_cost_map_fields(array $r) {
    $out = [];
    foreach (FUEL_PRICE_MODES as $mode) {
        $tc = $r["TotalCost$mode"] ?? null;
        $ul = $r["UnpricedLitres$mode"] ?? null;
        $out["totalCost$mode"] = $tc !== null ? round((float) $tc, 2) : null;
        $out["unpricedLitres$mode"] = $ul !== null ? round((float) $ul, 1) : 0.0;
    }
    $of = $r['OrderFuel'] ?? null;
    $out['orderFuel'] = $of !== null ? round((float) $of, 2) : null;
    $pr = $r['PtoRebate'] ?? null;
    $out['ptoRebate'] = $pr !== null ? round((float) $pr, 2) : null;
    return $out;
}

// Every Asset Selection filter (Unit/Owned/Make/Model/Year/Cab/Engine
// Make/Engine Model) is multi-select on both the main report and the Compare
// page: the frontend sends each as a comma-separated list of raw values
// (never re-encoded -- Make/Model/etc. values themselves aren't expected to
// contain commas). fuelrpt_multi() turns that back into a PHP array,
// treating '', 'ALL', and an all-'ALL' list the same way the old
// single-select 'ALL' sentinel worked: no filter on that dimension.
function fuelrpt_multi($raw) {
    $raw = fuelrpt_str($raw);
    if ($raw === '' || $raw === 'ALL') {
        return [];
    }
    $vals = array_map('trim', explode(',', $raw));
    $vals = array_filter($vals, function ($v) { return $v !== '' && $v !== 'ALL'; });
    return array_values(array_unique($vals));
}

// Appends "AND $columnExpr IN (...)" with one uniquely-named placeholder per
// value -- a no-op when $values is empty (no filter on that dimension).
// $paramPrefix must be unique per call within a single query's param set.
function fuelrpt_in_clause(&$whereSql, array &$paramsArr, $columnExpr, $paramPrefix, array $values) {
    if (empty($values)) {
        return;
    }
    $placeholders = [];
    foreach (array_values($values) as $i => $v) {
        $ph = ":{$paramPrefix}{$i}";
        $placeholders[] = $ph;
        $paramsArr[$ph] = $v;
    }
    $whereSql .= " AND $columnExpr IN (" . implode(',', $placeholders) . ')';
}

// Same dimensions Truck Report's truck_apply_asset_filters() covers, just
// each one now an array (possibly empty = no filter) instead of a scalar.
function fuelrpt_apply_asset_filters(&$whereSql, array &$paramsArr, array $assetMake, array $assetModel, array $assetYear, array $engineMake, array $engineModel, array $cabType, array $vehicleType = []) {
    // Unit Status (Active / Inactive / Both), from VehicleAssetInfo.Active. Read straight from the request so every
    // query that applies the asset filters honours it. A unit with no asset row counts as active.
    $unitStatus = $_GET['active'] ?? 'both';
    if ($unitStatus === 'active') { $whereSql .= ' AND ISNULL(va.Active, 1) = 1'; }
    elseif ($unitStatus === 'inactive') { $whereSql .= ' AND va.Active = 0'; }
    fuelrpt_in_clause($whereSql, $paramsArr, 'va.Owned', 'vehicleType', $vehicleType);
    fuelrpt_in_clause($whereSql, $paramsArr, 'va.Make', 'assetMake', $assetMake);
    fuelrpt_in_clause($whereSql, $paramsArr, 'va.Model', 'assetModel', $assetModel);
    fuelrpt_in_clause($whereSql, $paramsArr, 'va.[Year]', 'assetYear', $assetYear);
    fuelrpt_in_clause($whereSql, $paramsArr, 'va.EngineMake', 'engineMake', $engineMake);
    fuelrpt_in_clause($whereSql, $paramsArr, 'va.EngineModel', 'engineModel', $engineModel);
    fuelrpt_in_clause($whereSql, $paramsArr, 'va.Type', 'cabType', $cabType);
}

// Purchase Location filters the top-level FuelTaxData/Unit-Month grid down to only the
// rows whose period had at least one purchase at one of the selected (standardized)
// locations. Location itself lives on dbo.FuelDetail, a separate table with no shared
// key besides (VehicleNumber, PurchaseDate falling inside the tax period) -- same match
// fuelrpt's own mode=detail uses -- so this is an EXISTS subquery rather than a plain
// column IN() like the Asset Selection filters above. Matches on the SAME live-mapped
// standard name the report already displays (see this file's mode=detail query and
// fuel/location-xref.php), so filtering by a standardized name works immediately after
// mapping it in Location Cross-Reference, without ever needing its Export SQL run.
function fuelrpt_apply_location_filter(&$whereSql, array &$paramsArr, array $locations) {
    if (empty($locations)) {
        return;
    }
    $placeholders = [];
    foreach (array_values($locations) as $i => $v) {
        $ph = ":loc{$i}";
        $placeholders[] = $ph;
        $paramsArr[$ph] = $v;
    }
    $whereSql .= " AND EXISTS (
        SELECT 1 FROM " . fuel_detail_src() . " fd
        LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location
        WHERE fd.VehicleNumber = FuelTaxData.VehicleNumber
          AND fd.PurchaseDate >= FuelTaxData.PeriodStartDate AND fd.PurchaseDate <= FuelTaxData.PeriodEndDate
          AND COALESCE(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) IN (" . implode(',', $placeholders) . ")
    )";
}

// ---- Breakdown grouping (Truck Report's "By Make/By Unit/..." pattern) ----
// Same multi-level drill chains as Truck Report's TRUCK_DRILL_CHAINS: some
// top-level groupings drill through intermediate levels before reaching
// individual FuelTaxData rows, per the site's requested chains:
//   Make -> Unit, Model -> Unit, Cab Type -> Unit,
//   Year -> Model -> Cab Type -> Unit, Engine -> Model -> Cab Type -> Unit.
// Unit and Month have no chain -- expanding either goes straight to leaf
// FuelTaxData rows. Every leaf list is always sorted by month (period).
const FUEL_DRILL_CHAINS = [
    'make'    => ['unit'],
    'model'   => ['unit'],
    'cabtype' => ['unit'],
    'year'    => ['model', 'cabtype', 'unit'],
    'engine'  => ['model', 'cabtype', 'unit'],
];

const FUEL_ENGINE_LABEL_EXPR = "LTRIM(RTRIM(ISNULL(va.EngineMake,'') + ' ' + ISNULL(va.EngineModel,'')))";

function fueltax_group_exprs($type) {
    switch ($type) {
        case 'unit':
            return ['VehicleNumber', 'VehicleNumber', 'VehicleNumber'];
        case 'month':
            $e = "CONVERT(varchar(7), PeriodStartDate, 120)";
            return ['PeriodStartDate', $e, $e];
        case 'make':
            return ['va.Make', 'va.Make', "ISNULL(va.Make, '(No Asset Info)')"];
        case 'model':
            return ['va.Model', 'va.Model', "ISNULL(va.Model, '(No Asset Info)')"];
        case 'year':
            return ['va.[Year]', 'va.[Year]', "ISNULL(CONVERT(varchar(4), va.[Year]), '(No Asset Info)')"];
        case 'engine':
            $e = FUEL_ENGINE_LABEL_EXPR;
            return [$e, $e, "CASE WHEN $e = '' THEN '(No Asset Info)' ELSE $e END"];
        case 'cabtype':
            return ['va.Type', 'va.Type', "ISNULL(va.Type, '(No Asset Info)')"];
        default:
            return ['VehicleNumber', 'VehicleNumber', 'VehicleNumber'];
    }
}

header('Content-Type: application/json');

function fuelrpt_str($v) {
    return is_string($v) ? trim($v) : '';
}

function fuelrpt_valid_date($s) {
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

function fuelrpt_run(PDO $pdo, string $sql, array $params) {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

// Same FreeTDS/ODBC DATE-vs-DATETIME stringification quirk documented at
// length in telematics/driver/api/data.php's driverrpt_normalize_date() --
// PeriodStartDate/PeriodEndDate/PurchaseDate are plain DATE columns here
// (not DATETIME), which this driver config tends to hand back cleanly, but
// normalizing defensively is cheap insurance against ever shipping a raw,
// unparsed date string to the frontend.
function fuelrpt_normalize_date($raw) {
    if ($raw === null || $raw === '') {
        return null;
    }
    $raw = trim((string) $raw);
    try {
        $d = new DateTime($raw);
        return $d->format('Y-m-d');
    } catch (Exception $e) {
        // Fall through to the quirk fix below.
    }
    $fixed = preg_replace('/\s+/', ' ', $raw);
    $fixed = preg_replace('/:(AM|PM)$/i', ' $1', $fixed);
    try {
        $d = new DateTime($fixed);
        return $d->format('Y-m-d');
    } catch (Exception $e) {
        return $raw;
    }
}

// VehicleNumber is varchar(10) -- sort numerically where possible, same
// pattern as Truck/Combined Reports (SQL Server 2008 has no TRY_CAST,
// hence the ISNUMERIC guard).
function fuelrpt_numeric_sort_expr($colExpr) {
    return "CASE WHEN ISNUMERIC($colExpr) = 1 THEN CAST($colExpr AS INT) ELSE 999999999 END";
}

function fuelrpt_map_row($r) {
    return array_merge([
        'id'                => (int) $r['id'],
        'unit'              => $r['VehicleNumber'],
        'periodStart'       => fuelrpt_normalize_date($r['PeriodStartDate']),
        'periodEnd'         => fuelrpt_normalize_date($r['PeriodEndDate']),
        'totalMiles'        => $r['TotalMiles'] !== null ? (float) $r['TotalMiles'] : null,
        'totalKm'           => $r['TotalKm'] !== null ? (float) $r['TotalKm'] : null,
        'totalGallons'      => $r['TotalGallons'] !== null ? (float) $r['TotalGallons'] : null,
        'totalLitres'       => $r['TotalLitres'] !== null ? (float) $r['TotalLitres'] : null,
        'kmPerLitre'        => $r['KmPerLitre'] !== null ? (float) $r['KmPerLitre'] : null,
        'fuelEconomyMpg'    => $r['FuelEconomyMPG'] !== null ? (float) $r['FuelEconomyMPG'] : null,
        'fuelEconomyImpMpg' => $r['FuelEconomyImpMPG'] !== null ? (float) $r['FuelEconomyImpMPG'] : null,
        'fuelEconomyL100km' => $r['FuelEconomyL100km'] !== null ? (float) $r['FuelEconomyL100km'] : null,
    ], fuel_cost_map_fields($r));
}

try {
    $start    = fuelrpt_str($_GET['start'] ?? '');
    $end      = fuelrpt_str($_GET['end'] ?? '');
    // Every one of these is a comma-separated multi-select list now (see
    // fuelrpt_multi()); [] means "no filter on that dimension", same meaning
    // 'ALL' used to carry for the old single-select params.
    $unit        = fuelrpt_multi($_GET['unit'] ?? 'ALL');
    $vehicleType = fuelrpt_multi($_GET['vehicleType'] ?? 'ALL');
    $assetMake   = fuelrpt_multi($_GET['assetMake'] ?? 'ALL');
    $assetModel  = fuelrpt_multi($_GET['assetModel'] ?? 'ALL');
    $assetYear   = fuelrpt_multi($_GET['assetYear'] ?? 'ALL');
    $engineMake  = fuelrpt_multi($_GET['engineMake'] ?? 'ALL');
    $engineModel = fuelrpt_multi($_GET['engineModel'] ?? 'ALL');
    $cabType     = fuelrpt_multi($_GET['cabType'] ?? 'ALL');
    $purchaseLocation = fuelrpt_multi($_GET['purchaseLocation'] ?? 'ALL');
    $mode     = fuelrpt_str($_GET['mode'] ?? 'summary');

    if (!fuelrpt_valid_date($start) || !fuelrpt_valid_date($end)) {
        $end = (new DateTime('today'))->format('Y-m-d');
        $start = (new DateTime('first day of this year'))->format('Y-m-d');
    }
    if ($start > $end) {
        [$start, $end] = [$end, $start];
    }

    $pdo = get_pdo();
    // Order Fuel Surcharge needs SELECT on dbo.OrdersReporting (sql/75 grants it to report_ro).
    // If the probe fails the page works exactly as before, just without that column's figures.
    try {
        $pdo->query("SELECT TOP (0) [Fuel Surcharge], [Delivery Tractor], [Delivery Date Only] FROM [DBA].[dbo].[OrdersReporting]")->fetchAll();
        $GLOBALS['FUEL_ORDER_OK'] = true;
    } catch (Throwable $e) {
        $GLOBALS['FUEL_ORDER_OK'] = false;
    }

    // PTO rebate needs SELECT on dbo.PTORebateMonthly (granted to report_ro by sql/pto-rebate/01).
    // If the probe fails, costing is exactly as before.
    try {
        $pdo->query("SELECT TOP (0) Unit, RebateMonth, Rebate FROM dbo.PTORebateMonthly")->fetchAll();
        $GLOBALS['FUEL_REBATE_OK'] = true;
        try { $pdo->query("SELECT TOP (0) Unit, RebateMonth, NetRebate FROM dbo.vPTORebateMonthlyNet")->fetchAll(); $GLOBALS['FUEL_REBATE_NET'] = true; } catch (Throwable $e2) { $GLOBALS['FUEL_REBATE_NET'] = false; }
    } catch (Throwable $e) {
        $GLOBALS['FUEL_REBATE_OK'] = false;
    }

    // Overlap, not containment -- a tax period (a whole month) only needs to
    // touch the selected range at all, same reasoning date-range filters use
    // elsewhere in this app for anything that isn't a single-instant event.
    $dateWhere = 'WHERE PeriodStartDate <= :endDt AND PeriodEndDate >= :startDt';
    $dateParams = [':startDt' => $start, ':endDt' => $end];

    // =====================================================================
    // MODE: lookups — Unit dropdown plus the VehicleAssetInfo-driven Asset
    // Details dropdowns (Make/Model/Year/Cab/Engine Make/Engine Model),
    // cross-filtered the same way Truck/Combined Reports do: each asset
    // dimension's own options are computed with every OTHER currently
    // selected filter applied but never itself, so picking a Make narrows
    // Model/Year/Engine/Cab without also hiding other Makes.
    // Fuel Type isn't offered as a filter -- every row is Diesel right now,
    // so a dropdown for it would have nothing to do. Revisit if/when other
    // fuel types start showing up in FuelTaxData.
    // =====================================================================
    // =====================================================================
    // Order Fuel Surcharge NOT matched to a unit: orders delivered inside the selected date range
    // (Delivery Date Only, inclusive) whose Delivery Tractor has no FuelTaxData row covering that
    // delivery date -- so their Fuel Surcharge is in the Customer Summary but not in any unit's
    // Order Fuel Surcharge on this report. Independent of the Asset Selection filters.
    // mode=unmatched lists them; the summary stat uses the same FROM/WHERE.
    // =====================================================================
    $unmatchedFrom = "FROM [DBA].[dbo].[OrdersReporting] o
        WHERE o.[Order Status] = 'CMP' AND o.[Delivery Date Only] >= :uStart AND o.[Delivery Date Only] < DATEADD(day, 1, CAST(:uEnd AS date))
          AND NOT EXISTS (
              SELECT 1 FROM " . fuel_tax_src() . " f
              WHERE LTRIM(RTRIM(o.[Delivery Tractor])) IN (CAST(f.VehicleNumber AS varchar(20)), CAST(f.VehicleNumber AS varchar(20)) + 'T')
                AND o.[Delivery Date Only] >= f.PeriodStartDate
                AND o.[Delivery Date Only] < DATEADD(day, 1, f.PeriodEndDate))";
    $unmatchedParams = [':uStart' => $start, ':uEnd' => $end];
    if ($mode === 'unmatched') {
        if (!fuel_order_ok()) {
            echo json_encode(['ok' => false, 'error' => 'The orders table is not readable by this login.']);
            exit;
        }
        $tot = fuelrpt_run($pdo, "SELECT COUNT(*) AS n, SUM(o.[Fuel Surcharge]) AS fsc $unmatchedFrom", $unmatchedParams)->fetch(PDO::FETCH_ASSOC);
        $um = fuelrpt_run($pdo, "
            SELECT TOP (500)
                CONVERT(varchar(10), o.[Delivery Date Only], 120) AS DeliveryDate,
                LTRIM(RTRIM(o.[Order Number])) AS OrderNumber,
                LTRIM(RTRIM(o.[Delivery Tractor])) AS DeliveryUnit,
                LTRIM(RTRIM(o.[Pickup Tractor])) AS PickupUnit,
                o.[Bill To] AS BillTo, o.[Currency] AS Currency, o.[Fuel Surcharge] AS Fuel
            $unmatchedFrom
            ORDER BY o.[Fuel Surcharge] DESC, o.[Delivery Date Only], o.[Order Number]
        ", $unmatchedParams)->fetchAll(PDO::FETCH_ASSOC);
        $rows = array_map(function ($r) {
            $unit = (string) $r['DeliveryUnit'];
            return [
                'date' => $r['DeliveryDate'], 'order' => $r['OrderNumber'], 'unit' => $unit,
                'pickupUnit' => $r['PickupUnit'], 'billTo' => $r['BillTo'], 'currency' => $r['Currency'],
                'fuel' => $r['Fuel'] !== null ? round((float) $r['Fuel'], 2) : null,
                'reason' => $unit === '' ? 'No delivery tractor on the order' : 'Tractor has no fuel tax row for that month',
            ];
        }, $um);
        echo json_encode([
            'ok' => true, 'rows' => $rows, 'total' => (int) $tot['n'],
            'fuelTotal' => round((float) ($tot['fsc'] ?? 0), 2),
            'truncated' => (int) $tot['n'] > count($rows),
            'start' => $start, 'end' => $end,
        ]);
        exit;
    }

    if ($mode === 'lookups') {
        // SQL Server rejects SELECT DISTINCT ... ORDER BY <expr not in select list>
        // (error 20018), so the numeric-aware sort has to happen in an outer query
        // over the distinct list rather than directly on the DISTINCT itself.
        $unitsWhere = $dateWhere;
        $unitsParams = $dateParams;
        fuelrpt_apply_asset_filters($unitsWhere, $unitsParams, $assetMake, $assetModel, $assetYear, $engineMake, $engineModel, $cabType, $vehicleType);
        fuelrpt_apply_location_filter($unitsWhere, $unitsParams, $purchaseLocation);
        $unitSortExpr = fuelrpt_numeric_sort_expr('VehicleNumber');
        $units = fuelrpt_run($pdo, "
            SELECT VehicleNumber FROM (
                SELECT DISTINCT FuelTaxData.VehicleNumber
                FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . "
                $unitsWhere AND FuelTaxData.VehicleNumber IS NOT NULL AND FuelTaxData.VehicleNumber <> ''
            ) AS distinct_units
            ORDER BY $unitSortExpr
        ", $unitsParams)->fetchAll(PDO::FETCH_COLUMN);

        // Cross-filtered asset-dimension dropdowns: date range + unit + every
        // OTHER currently-selected asset dimension (never itself).
        $assetLookup = function ($column, $skip) use ($pdo, $dateWhere, $dateParams, $unit, $assetMake, $assetModel, $assetYear, $engineMake, $engineModel, $cabType, $vehicleType, $purchaseLocation) {
            $w = $dateWhere;
            $p = $dateParams;
            fuelrpt_in_clause($w, $p, 'FuelTaxData.VehicleNumber', 'unit', $unit);
            fuelrpt_apply_asset_filters(
                $w, $p,
                $skip === 'assetMake' ? [] : $assetMake,
                $skip === 'assetModel' ? [] : $assetModel,
                $skip === 'assetYear' ? [] : $assetYear,
                $skip === 'engineMake' ? [] : $engineMake,
                $skip === 'engineModel' ? [] : $engineModel,
                $skip === 'cabType' ? [] : $cabType,
                $skip === 'vehicleType' ? [] : $vehicleType
            );
            fuelrpt_apply_location_filter($w, $p, $purchaseLocation);
            return fuelrpt_run($pdo, "
                SELECT DISTINCT $column
                FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . "
                $w AND $column IS NOT NULL AND $column <> ''
                ORDER BY $column
            ", $p)->fetchAll(PDO::FETCH_COLUMN);
        };
        $assetMakes   = $assetLookup('va.Make', 'assetMake');
        $assetModels  = $assetLookup('va.Model', 'assetModel');
        $assetYears   = $assetLookup('va.[Year]', 'assetYear');
        $engineMakes  = $assetLookup('va.EngineMake', 'engineMake');
        $engineModels = $assetLookup('va.EngineModel', 'engineModel');
        $cabTypes     = $assetLookup('va.Type', 'cabType');
        $vehicleTypes = $assetLookup('va.Owned', 'vehicleType');

        // Purchase Location options come from dbo.FuelDetail (not FuelTaxData), shown
        // through the same live StandardName mapping the report itself displays --
        // cross-filtered by date range + Unit + every Asset Selection filter (never by
        // itself), same convention as every dropdown above.
        $locWhere = "WHERE fd.PurchaseDate >= :startDt AND fd.PurchaseDate <= :endDt
            AND fd.Location IS NOT NULL AND fd.Location <> ''";
        $locParams = [':startDt' => $start, ':endDt' => $end];
        fuelrpt_in_clause($locWhere, $locParams, 'fd.VehicleNumber', 'locUnit', $unit);
        fuelrpt_apply_asset_filters($locWhere, $locParams, $assetMake, $assetModel, $assetYear, $engineMake, $engineModel, $cabType, $vehicleType);
        $purchaseLocations = fuelrpt_run($pdo, "
            SELECT DISTINCT COALESCE(NULLIF(LTRIM(RTRIM(flx.StandardName)), ''), fd.Location) AS Location
            FROM " . fuel_detail_src() . " fd
            LEFT JOIN dbo.FuelLocationXref flx ON flx.RawName = fd.Location
            $locWhere
            ORDER BY Location
        ", $locParams)->fetchAll(PDO::FETCH_COLUMN);

        echo json_encode([
            'ok' => true,
            'units' => $units,
            'vehicleTypes' => $vehicleTypes,
            'assetMakes' => $assetMakes,
            'assetModels' => $assetModels,
            'assetYears' => $assetYears,
            'engineMakes' => $engineMakes,
            'engineModels' => $engineModels,
            'cabTypes' => $cabTypes,
            'purchaseLocations' => $purchaseLocations,
        ]);
        exit;
    }

    // ---- Shared WHERE clause + bound params (period range + selections) ----
    $where = $dateWhere;
    $params = $dateParams;
    fuelrpt_in_clause($where, $params, 'VehicleNumber', 'unit', $unit);
    fuelrpt_apply_asset_filters($where, $params, $assetMake, $assetModel, $assetYear, $engineMake, $engineModel, $cabType, $vehicleType);
    fuelrpt_apply_location_filter($where, $params, $purchaseLocation);

    // =====================================================================
    // MODE: group_detail — one more level under an expanded breakdown-
    // grouping row. Some top-level groupings drill through intermediate
    // levels (FUEL_DRILL_CHAINS) before reaching individual FuelTaxData
    // rows -- e.g. By Year expands to Model groups, which expand to Cab
    // Type groups, which expand to Unit groups, which finally expand to
    // leaf rows (always sorted by month/period). Unit and Month have no
    // chain, so expanding either goes straight to leaf rows.
    //
    // $groupPath is the full ancestor chain down to (and including) the
    // row that was just expanded, e.g. [{type:'year',value:2025},
    // {type:'model',value:'Freightliner'}] -- each entry's own key
    // expression is applied as an extra filter on top of the page's
    // existing filters/date range to scope the query to that branch.
    // =====================================================================
    if ($mode === 'group_detail') {
        $topGroup = fuelrpt_str($_GET['group'] ?? '');
        $groupPath = json_decode((string) ($_GET['groupPath'] ?? '[]'), true);
        if (!is_array($groupPath)) {
            $groupPath = [];
        }

        $gWhere = $where;
        $gParams = $params;
        foreach ($groupPath as $i => $entry) {
            $entryType = is_array($entry) && isset($entry['type']) ? (string) $entry['type'] : '';
            $entryVal  = is_array($entry) && array_key_exists('value', $entry) ? $entry['value'] : null;
            [, $entryKeyExpr] = fueltax_group_exprs($entryType);
            if ($entryVal === null) {
                $gWhere .= " AND $entryKeyExpr IS NULL";
            } else {
                $pKey = ":gpv$i";
                $gWhere .= " AND $entryKeyExpr = $pKey";
                $gParams[$pKey] = $entryVal;
            }
        }

        // $groupPath includes the row that was just expanded as its LAST
        // entry (e.g. expanding a top-level Make row sends a 1-long path:
        // [{type:'make',value:'Mack'}]), so the chain index to look up next
        // is depth-1, not depth -- chain[0] is what comes right after the
        // top-level grouping itself.
        $chain = FUEL_DRILL_CHAINS[$topGroup] ?? [];
        $chainIndex = count($groupPath) - 1;
        $nextType = ($chainIndex >= 0 && $chainIndex < count($chain)) ? $chain[$chainIndex] : null;
        $CAP = 500;

        if ($nextType !== null) {
            // One more level of sub-groups, not leaf rows yet.
            [$groupByExpr, $groupKeyExpr, $groupLabelExpr] = fueltax_group_exprs($nextType);
            $orderExpr = $nextType === 'unit' ? fuelrpt_numeric_sort_expr($groupByExpr) : $groupByExpr;

            $totalInLevel = (int) fuelrpt_run($pdo, "
                SELECT COUNT(*) FROM (
                    SELECT $groupByExpr AS gk
                    FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . "
                    $gWhere
                    GROUP BY $groupByExpr
                ) g
            ", $gParams)->fetchColumn();

            $subRows = fuelrpt_run($pdo, "
                SELECT TOP ($CAP)
                    $groupKeyExpr AS GroupKey,
                    $groupLabelExpr AS GroupLabel,
                    COUNT(*) AS RowsInGroup,
                    COUNT(DISTINCT VehicleNumber) AS UnitCount,
                    SUM(TotalMiles) AS TotalMiles,
                    SUM(TotalKm) AS TotalKm,
                    SUM(TotalGallons) AS TotalGallons,
                    SUM(TotalLitres) AS TotalLitres,
                    " . fuel_cost_select_cols(true) . ",
                    MIN(PeriodStartDate) AS FirstPeriod,
                    MAX(PeriodEndDate) AS LastPeriod
                FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . "
                " . fuel_taxrow_cost_apply_sql() . "
                $gWhere
                GROUP BY $groupByExpr
                ORDER BY $orderExpr
            ", $gParams)->fetchAll(PDO::FETCH_ASSOC);

            $subGroups = array_map(function ($g) {
                $tm = (float) $g['TotalMiles'];
                $tk = (float) $g['TotalKm'];
                $tg = (float) $g['TotalGallons'];
                $tl = (float) $g['TotalLitres'];
                return array_merge([
                    'key'          => $g['GroupKey'],
                    'label'        => $g['GroupLabel'],
                    'rowCount'     => (int) $g['RowsInGroup'],
                    'unitCount'    => (int) $g['UnitCount'],
                    'totalMiles'   => round($tm, 1),
                    'totalKm'      => round($tk, 1),
                    'totalGallons' => round($tg, 1),
                    'totalLitres'  => round($tl, 1),
                    // Same SUM(distance)/SUM(fuel) convention as the top-level
                    // grouped query -- never AVG(per-row economy).
                    'avgMpg'       => $tg > 0 ? round($tm / $tg, 2) : 0,
                    'avgL100km'    => $tk > 0 ? round($tl / $tk * 100, 2) : 0,
                    'firstPeriod'  => fuelrpt_normalize_date($g['FirstPeriod']),
                    'lastPeriod'   => fuelrpt_normalize_date($g['LastPeriod']),
                ], fuel_cost_map_fields($g));
            }, $subRows);

            echo json_encode([
                'ok' => true,
                'kind' => 'groups',
                'nextType' => $nextType,
                'groups' => $subGroups,
                'truncated' => $totalInLevel > $CAP,
            ]);
            exit;
        }

        // Leaf level: the individual FuelTaxData rows, always sorted by month.
        $totalInGroup = (int) fuelrpt_run($pdo, "
            SELECT COUNT(*) FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . "
            $gWhere
        ", $gParams)->fetchColumn();

        $rows = fuelrpt_run($pdo, "
            SELECT TOP ($CAP)
                id, VehicleNumber, PeriodStartDate, PeriodEndDate,
                TotalKm, TotalMiles, TotalLitres, TotalGallons, KmPerLitre,
                FuelEconomyMPG, FuelEconomyImpMPG, FuelEconomyL100km,
                " . fuel_cost_select_cols(false) . "
            FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . "
            " . fuel_taxrow_cost_apply_sql() . "
            $gWhere
            ORDER BY PeriodStartDate ASC, VehicleNumber ASC
        ", $gParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'kind' => 'trips',
            'rows' => array_map('fuelrpt_map_row', $rows),
            'totalInGroup' => $totalInGroup,
            'truncated' => $totalInGroup > $CAP,
        ]);
        exit;
    }

    // =====================================================================
    // MODE: trend — one row per calendar month for the Trend Chart pop-out
    // (same format as Truck Report's Trend by Day chart, just monthly since
    // dbo.FuelTaxData is already a per-Unit/Fuel Type/Month grain -- there's
    // no finer-grained date to trend by here). Respects the current date
    // range and every Asset Selection filter, same $where/$params already
    // built above.
    // =====================================================================
    if ($mode === 'trend') {
        $CAP = 400; // ~33 years of months -- generous for any realistic date range
        $rows = fuelrpt_run($pdo, "
            SELECT TOP ($CAP)
                CONVERT(varchar(7), PeriodStartDate, 120) AS PeriodMonth,
                COUNT(*) AS RowsInMonth,
                COUNT(DISTINCT VehicleNumber) AS UnitCount,
                SUM(TotalMiles) AS TotalMiles,
                SUM(TotalKm) AS TotalKm,
                SUM(TotalGallons) AS TotalGallons,
                SUM(TotalLitres) AS TotalLitres,
                " . fuel_cost_select_cols(true) . "
            FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . "
            " . fuel_taxrow_cost_apply_sql() . "
            $where
            GROUP BY CONVERT(varchar(7), PeriodStartDate, 120)
            ORDER BY PeriodMonth ASC
        ", $params)->fetchAll(PDO::FETCH_ASSOC);

        $months = array_map(function ($r) {
            $miles = (float) $r['TotalMiles'];
            $km = (float) $r['TotalKm'];
            $gallons = (float) $r['TotalGallons'];
            $litres = (float) $r['TotalLitres'];
            return array_merge([
                'month'        => $r['PeriodMonth'],
                'rowCount'     => (int) $r['RowsInMonth'],
                'unitCount'    => (int) $r['UnitCount'],
                'totalMiles'   => round($miles, 1),
                'totalKm'      => round($km, 1),
                'totalGallons' => round($gallons, 1),
                'totalLitres'  => round($litres, 1),
                // Same SUM(distance)/SUM(fuel) convention as every other
                // economy figure in this report -- never AVG(per-row economy).
                'avgMpg'       => $gallons > 0 ? round($miles / $gallons, 2) : 0,
                'avgL100km'    => $km > 0 ? round($litres / $km * 100, 2) : 0,
            ], fuel_cost_map_fields($r));
        }, $rows);

        echo json_encode(['ok' => true, 'months' => $months, 'truncated' => count($rows) >= $CAP]);
        exit;
    }

    // =====================================================================
    // MODE: detail — the individual FuelDetail purchases inside one
    // expanded FuelTaxData row's Unit + period window. Not joined by a
    // shared key (there isn't one) -- looks up that one tax row by id first
    // to get its VehicleNumber/PeriodStartDate/PeriodEndDate, then queries
    // FuelDetail by (VehicleNumber, PurchaseDate BETWEEN ...). Deliberately
    // NOT also filtered by FuelType: FuelDetail's FuelType text isn't
    // guaranteed to match FuelTaxData's byte-for-byte, and a unit's every
    // purchase in that window is what "the details" means here regardless.
    // Fuel Type itself isn't returned/displayed here, same as the main
    // table -- every row is Diesel right now.
    // =====================================================================
    if ($mode === 'detail') {
        $taxId = (int) ($_GET['id'] ?? 0);
        if ($taxId <= 0) {
            echo json_encode(['ok' => false, 'error' => 'A tax row id is required.']);
            exit;
        }
        $taxRow = fuelrpt_run($pdo, "
            SELECT id, VehicleNumber, FuelType, PeriodStartDate, PeriodEndDate
            FROM " . fuel_tax_src() . "
            WHERE id = :id
        ", [':id' => $taxId])->fetch(PDO::FETCH_ASSOC);
        if (!$taxRow) {
            echo json_encode(['ok' => false, 'error' => 'Tax row not found.']);
            exit;
        }

        $CAP = 500;
        $detailParams = [
            ':veh'   => $taxRow['VehicleNumber'],
            ':start' => fuelrpt_normalize_date($taxRow['PeriodStartDate']),
            ':end'   => fuelrpt_normalize_date($taxRow['PeriodEndDate']),
        ];
        $totalInPeriod = (int) fuelrpt_run($pdo, "
            SELECT COUNT(*) FROM " . fuel_detail_src() . "
            WHERE VehicleNumber = :veh AND PurchaseDate >= :start AND PurchaseDate <= :end
        ", $detailParams)->fetchColumn();

        // Location is shown through dbo.FuelLocationXref's mapping live, via COALESCE --
        // never touches the underlying FuelDetail.Location value, and shows the standard
        // name the moment it's mapped (no need to run Location Cross-Reference's Export
        // SQL first, and it stays correct for brand-new purchases at an already-mapped
        // location too, unlike the one-time rewrite that export produces). Falls back to
        // the raw Location whenever there's no mapping yet, or the mapping is blank.
        // This leaf-purchase drill-down now shows all four cost modes (Internal/
        // External/Combined/Broker), same as the Unit/Month table above -- pr.YardPrice/
        // pr.FCAPrice/pr.BrokerYard/pr.BrokerCardlock are the real Fuel Pricing rates in
        // effect on THIS purchase's own date (dbo.FuelPrice, see
        // fuel_cost_apply_sql()'s header comment for the same overlapping-range
        // tie-break), and x.SupplierType (the same FuelLocationXref row already joined
        // for the Location rewrite) decides Combined/Broker per purchase -- reusing
        // fuel_price_mode_expr() so this can never drift from the main table's
        // definition of each mode. Each mode's price/cost is NULL when that mode's rate
        // isn't on file for this purchase's date, which the frontend shows as
        // "no pricing data" rather than $0.
        $detailPriceParts = [];
        foreach (FUEL_PRICE_MODES as $mode) {
            $costExpr = fuel_cost_expr($mode, 'fd', 'pr', 'x');
            $detailPriceParts[] = fuel_unit_price_expr($mode, 'fd', 'pr', 'x') . " AS UnitPrice$mode";
            $detailPriceParts[] = fuel_is_actual_expr($mode, 'fd', 'x') . " AS IsActual$mode";
            $detailPriceParts[] = "$costExpr AS Cost$mode";
        }
        $detailPriceSql = implode(",\n                ", $detailPriceParts);
        $rows = fuelrpt_run($pdo, "
            SELECT TOP ($CAP)
                fd.PurchaseDate, fd.Litres,
                COALESCE(NULLIF(LTRIM(RTRIM(x.StandardName)), ''), fd.Location) AS Location,
                fd.StateProvince, fd.Invoice,
                $detailPriceSql
            FROM " . fuel_detail_src() . " fd
            LEFT JOIN dbo.FuelLocationXref x ON x.RawName = fd.Location
            " . fuel_price_lookup_sql('fd', 'pr') . "
            WHERE fd.VehicleNumber = :veh AND fd.PurchaseDate >= :start AND fd.PurchaseDate <= :end
            ORDER BY fd.PurchaseDate ASC
        ", $detailParams)->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'unit' => $taxRow['VehicleNumber'],
            'periodStart' => fuelrpt_normalize_date($taxRow['PeriodStartDate']),
            'periodEnd' => fuelrpt_normalize_date($taxRow['PeriodEndDate']),
            'rows' => array_map(function ($r) {
                $out = [
                    'purchaseDate'  => fuelrpt_normalize_date($r['PurchaseDate']),
                    'litres'        => $r['Litres'] !== null ? (float) $r['Litres'] : null,
                    'location'      => $r['Location'],
                    'stateProvince' => $r['StateProvince'],
                    'invoice'       => $r['Invoice'],
                    // true when the rate/cost came from the purchase's own FuelDetail
                    // TotalCost/CostPerLitre rather than being calculated off Fuel Pricing
                    // (never applies to the Broker mode, which is always a rate-table figure).
                ];
                foreach (FUEL_PRICE_MODES as $mode) {
                    $out['unitPrice' . $mode] = $r['UnitPrice' . $mode] !== null ? (float) $r['UnitPrice' . $mode] : null;
                    $out['cost' . $mode] = $r['Cost' . $mode] !== null ? round((float) $r['Cost' . $mode], 2) : null;
                    // true when this mode's price came from the purchase's own recorded
                    // FuelDetail price rather than the Fuel Pricing table
                    $out['isActual' . $mode] = !empty($r['IsActual' . $mode]);
                }
                return $out;
            }, $rows),
            'total' => $totalInPeriod,
            'truncated' => $totalInPeriod > $CAP,
        ]);
        exit;
    }

    // Every recognized mode above exits before this point. Anything else
    // (an unrecognized mode string, or -- the actual bug this guards
    // against -- a request for a mode this deployed copy of the script
    // doesn't have yet, e.g. an older data.php missing 'trend' after a
    // partial deploy) used to silently fall through and get answered as
    // if it were 'summary', which looks like "0 results" to whatever
    // frontend code was expecting that mode's real shape. Fail loudly
    // instead so a stale deploy is obvious rather than looking like a
    // data/filter problem.
    if ($mode !== 'summary') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => "Unknown mode '$mode' -- if this is a mode you expect this endpoint to support, the deployed api/data.php is likely out of date."]);
        exit;
    }

    // =====================================================================
    // MODE: summary — stats + a flat, sortable, paginated page of
    // FuelTaxData rows (one per Unit + Fuel Type + Month, already the
    // right grain -- no separate flat/grouped toggle needed here).
    // =====================================================================

    // Distance/fuel totals here are true sums (not per-row ratios backed
    // out of an average), so the fleet-wide average economy is just
    // total distance / total fuel -- no distance-weighting workaround
    // needed like Driver/Truck Reports' MPG columns require.
    $statsRow = fuelrpt_run($pdo, "
        SELECT
            COUNT(*) AS MatchingRows,
            COUNT(DISTINCT VehicleNumber) AS UnitCount,
            COUNT(DISTINCT CONVERT(varchar(7), PeriodStartDate, 120)) AS PeriodCount,
            SUM(TotalMiles) AS TotalMiles,
            SUM(TotalKm) AS TotalKm,
            SUM(TotalGallons) AS TotalGallons,
            SUM(TotalLitres) AS TotalLitres,
            " . fuel_cost_select_cols(true) . "
        FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . "
        " . fuel_taxrow_cost_apply_sql() . "
        $where
    ", $params)->fetch(PDO::FETCH_ASSOC);

    $totalMiles = (float) ($statsRow['TotalMiles'] ?? 0);
    $totalKm = (float) ($statsRow['TotalKm'] ?? 0);
    $totalGallons = (float) ($statsRow['TotalGallons'] ?? 0);
    $totalLitres = (float) ($statsRow['TotalLitres'] ?? 0);
    $avgMpg = $totalGallons > 0 ? round($totalMiles / $totalGallons, 2) : 0;
    $avgL100km = $totalKm > 0 ? round($totalLitres / $totalKm * 100, 2) : 0;

    // Same three cost modes as every row/group below (see fuel_cost_apply_sql()'s header
    // comment) -- each gets its own total, unpriced-litres count, and effective $/L
    // (across whatever WAS priced for that mode, not "total cost / total litres", which
    // would understate the real rate whenever part of the range predates Fuel Pricing).
    $costStats = [];
    foreach (FUEL_PRICE_MODES as $modeName) {
        $tc = (float) ($statsRow["TotalCost$modeName"] ?? 0);
        $ul = (float) ($statsRow["UnpricedLitres$modeName"] ?? 0);
        $priced = $totalLitres - $ul;
        $costStats["totalCost$modeName"] = round($tc, 2);
        $costStats["unpricedLitres$modeName"] = round($ul, 1);
        $costStats["avgPricePerLitre$modeName"] = $priced > 0 ? round($tc / $priced, 4) : null;
    }

    $orderFuelUnmatched = null; $orderFuelUnmatchedCount = null;
    if (fuel_order_ok()) {
        try {
            $ur = fuelrpt_run($pdo, "SELECT COUNT(*) AS n, SUM(o.[Fuel Surcharge]) AS fsc $unmatchedFrom", $unmatchedParams)->fetch(PDO::FETCH_ASSOC);
            $orderFuelUnmatched = round((float) ($ur['fsc'] ?? 0), 2);
            $orderFuelUnmatchedCount = (int) $ur['n'];
        } catch (Throwable $e) { /* leave the tile as a dash */ }
    }

    $out = [
        'ok' => true,
        'stats' => array_merge([
            'rowCount'     => (int) ($statsRow['MatchingRows'] ?? 0),
            'unitCount'    => (int) ($statsRow['UnitCount'] ?? 0),
            'periodCount'  => (int) ($statsRow['PeriodCount'] ?? 0),
            'totalMiles'   => round($totalMiles, 1),
            'totalKm'      => round($totalKm, 1),
            'totalGallons' => round($totalGallons, 1),
            'totalLitres'  => round($totalLitres, 1),
            'avgMpg'       => $avgMpg,
            'avgL100km'    => $avgL100km,
            'orderFuel'    => fuel_order_ok() ? round((float) ($statsRow['OrderFuel'] ?? 0), 2) : null,
            'ptoRebate'    => fuel_rebate_ok() ? round((float) ($statsRow['PtoRebate'] ?? 0), 2) : null,
            'orderFuelUnmatched' => $orderFuelUnmatched,
            'orderFuelUnmatchedCount' => $orderFuelUnmatchedCount,
        ], $costStats),
    ];

    $pageSize = 50;
    $page = max(1, (int) ($_GET['page'] ?? 1));

    $validGroups = ['none', 'unit', 'month', 'make', 'model', 'year', 'engine', 'cabtype'];
    $group = fuelrpt_str($_GET['group'] ?? 'none');
    if (!in_array($group, $validGroups, true)) {
        $group = 'none';
    }
    $out['group'] = $group;

    if ($group === 'none') {
        // 'costInternal'/'costExternal'/'costCombined' each sort by their own joined
        // fc.TotalCost{Mode} column (fc is the OUTER APPLY alias added to this query's
        // FROM clause below) -- unlike a same-level SELECT alias, a joined table's column
        // is valid inside a window function's OVER(ORDER BY ...).
        $sortMap = [
            'unit' => fuelrpt_numeric_sort_expr('VehicleNumber'),
            'period' => 'PeriodStartDate', 'distance' => 'TotalMiles', 'fuel' => 'TotalGallons',
            'economy' => 'FuelEconomyMPG', 'orderFuel' => fuel_order_ok() ? 'oc.OrderFuel' : 'PeriodStartDate',
            'ptoRebate' => fuel_rebate_ok() ? 'fc.PtoRebate' : 'PeriodStartDate',
            'costInternal' => 'fc.TotalCostInternal', 'costExternal' => 'fc.TotalCostExternal', 'costCombined' => 'fc.TotalCostCombined', 'costBroker' => 'fc.TotalCostBroker',
            'costPerDistInternal' => 'fc.TotalCostInternal / NULLIF(TotalMiles, 0)',
            'costPerDistExternal' => 'fc.TotalCostExternal / NULLIF(TotalMiles, 0)',
            'costPerDistCombined' => 'fc.TotalCostCombined / NULLIF(TotalMiles, 0)',
            'diffExtInt' => '(fc.TotalCostExternal - fc.TotalCostInternal)',
            'diffCombInt' => '(fc.TotalCostCombined - fc.TotalCostInternal)',
            'diffCombExt' => '(fc.TotalCostCombined - fc.TotalCostExternal)',
        ];
        $sortKey = fuelrpt_str($_GET['sort'] ?? 'period');
        $sortCol = $sortMap[$sortKey] ?? 'PeriodStartDate';
        $sortDir = (strtoupper(fuelrpt_str($_GET['dir'] ?? 'DESC')) === 'ASC') ? 'ASC' : 'DESC';

        $totalRows = (int) fuelrpt_run($pdo, "SELECT COUNT(*) FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . " $where", $params)->fetchColumn();
        $totalPages = max(1, (int) ceil($totalRows / $pageSize));
        $page = min($page, $totalPages);
        $startRow = ($page - 1) * $pageSize + 1;
        $endRow   = $startRow + $pageSize - 1;

        $rowParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
        $rows = fuelrpt_run($pdo, "
            ;WITH ordered AS (
                SELECT
                    id, VehicleNumber, FuelType, PeriodStartDate, PeriodEndDate,
                    TotalKm, TotalMiles, TotalLitres, TotalGallons, KmPerLitre,
                    FuelEconomyMPG, FuelEconomyImpMPG, FuelEconomyL100km,
                    " . fuel_cost_select_cols(false) . ",
                    ROW_NUMBER() OVER (ORDER BY $sortCol $sortDir, id $sortDir) AS RowNum
                FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . "
                " . fuel_taxrow_cost_apply_sql() . "
                $where
            )
            SELECT * FROM ordered
            WHERE RowNum BETWEEN :startRow AND :endRow
            ORDER BY RowNum
        ", $rowParams)->fetchAll(PDO::FETCH_ASSOC);

        $out['rows'] = array_map('fuelrpt_map_row', $rows);
        $out['page'] = $page;
        $out['pageSize'] = $pageSize;
        $out['totalRows'] = $totalRows;
        $out['totalPages'] = $totalPages;
    } else {
        // ---- Grouped (breakdown) query: one shared agg/economy/paginated
        // CTE template, parameterized by the 3 expressions the chosen
        // grouping mode picks. Economy is always SUM(distance)/SUM(fuel)
        // computed AFTER the aggregate, never AVG(per-row economy) -- that
        // would overweight short/partial periods relative to full months.
        [$groupByExpr, $groupKeyExpr, $groupLabelExpr] = fueltax_group_exprs($group);

        $groupSortMap = [
            'label' => 'GroupLabel', 'rows' => 'RowsInGroup', 'units' => 'UnitCount',
            'distance' => 'TotalMiles', 'fuel' => 'TotalGallons', 'economy' => 'AvgMpgGroup',
            'orderFuel' => fuel_order_ok() ? 'OrderFuel' : 'GroupLabel',
            'ptoRebate' => fuel_rebate_ok() ? 'PtoRebate' : 'GroupLabel',
            'costInternal' => 'TotalCostInternal', 'costExternal' => 'TotalCostExternal', 'costCombined' => 'TotalCostCombined', 'costBroker' => 'TotalCostBroker',
            'costPerDistInternal' => 'TotalCostInternal / NULLIF(TotalMiles, 0)',
            'costPerDistExternal' => 'TotalCostExternal / NULLIF(TotalMiles, 0)',
            'costPerDistCombined' => 'TotalCostCombined / NULLIF(TotalMiles, 0)',
            'diffExtInt' => '(TotalCostExternal - TotalCostInternal)',
            'diffCombInt' => '(TotalCostCombined - TotalCostInternal)',
            'diffCombExt' => '(TotalCostCombined - TotalCostExternal)',
            'first' => 'FirstPeriod', 'last' => 'LastPeriod',
        ];
        $groupSortKey = fuelrpt_str($_GET['sort'] ?? 'label');
        $groupSortCol = $groupSortMap[$groupSortKey] ?? 'GroupLabel';
        if ($group === 'unit' && $groupSortKey === 'label') {
            // Numeric-aware sort for Unit labels, same reasoning as the flat
            // mode's Unit sort -- VehicleNumber is varchar but usually numeric.
            $groupSortCol = fuelrpt_numeric_sort_expr('GroupLabel');
        }
        $groupSortDir = (strtoupper(fuelrpt_str($_GET['dir'] ?? 'ASC')) === 'DESC') ? 'DESC' : 'ASC';

        $totalGroups = (int) fuelrpt_run($pdo, "
            SELECT COUNT(*) FROM (
                SELECT $groupByExpr AS gk
                FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . "
                $where
                GROUP BY $groupByExpr
            ) g
        ", $params)->fetchColumn();
        $totalPages = max(1, (int) ceil($totalGroups / $pageSize));
        $page = min($page, $totalPages);
        $startRow = ($page - 1) * $pageSize + 1;
        $endRow   = $startRow + $pageSize - 1;

        $groupParams = $params + [':startRow' => $startRow, ':endRow' => $endRow];
        $groups = fuelrpt_run($pdo, "
            ;WITH agg AS (
                SELECT
                    $groupKeyExpr AS GroupKey,
                    $groupLabelExpr AS GroupLabel,
                    COUNT(*) AS RowsInGroup,
                    COUNT(DISTINCT VehicleNumber) AS UnitCount,
                    SUM(TotalMiles) AS TotalMiles,
                    SUM(TotalKm) AS TotalKm,
                    SUM(TotalGallons) AS TotalGallons,
                    SUM(TotalLitres) AS TotalLitres,
                    " . fuel_cost_select_cols(true) . ",
                    MIN(PeriodStartDate) AS FirstPeriod,
                    MAX(PeriodEndDate) AS LastPeriod
                FROM " . fuel_tax_src() . " AS FuelTaxData " . FUEL_ASSET_JOIN . "
                " . fuel_taxrow_cost_apply_sql() . "
                $where
                GROUP BY $groupByExpr
            ),
            withEconomy AS (
                SELECT *,
                    CASE WHEN TotalGallons > 0 THEN TotalMiles / TotalGallons ELSE 0 END AS AvgMpgGroup,
                    CASE WHEN TotalKm > 0 THEN (TotalLitres / TotalKm) * 100 ELSE 0 END AS AvgL100kmGroup
                FROM agg
            ),
            combined AS (
                SELECT *, ROW_NUMBER() OVER (ORDER BY $groupSortCol $groupSortDir) AS RowNum
                FROM withEconomy
            )
            SELECT * FROM combined WHERE RowNum BETWEEN :startRow AND :endRow ORDER BY RowNum
        ", $groupParams)->fetchAll(PDO::FETCH_ASSOC);

        $out['groups'] = array_map(function ($g) {
            return array_merge([
                'key'          => $g['GroupKey'],
                'label'        => $g['GroupLabel'],
                'rowCount'     => (int) $g['RowsInGroup'],
                'unitCount'    => (int) $g['UnitCount'],
                'totalMiles'   => round((float) $g['TotalMiles'], 1),
                'totalKm'      => round((float) $g['TotalKm'], 1),
                'totalGallons' => round((float) $g['TotalGallons'], 1),
                'totalLitres'  => round((float) $g['TotalLitres'], 1),
                'avgMpg'       => round((float) $g['AvgMpgGroup'], 2),
                'avgL100km'    => round((float) $g['AvgL100kmGroup'], 2),
                'firstPeriod'  => fuelrpt_normalize_date($g['FirstPeriod']),
                'lastPeriod'   => fuelrpt_normalize_date($g['LastPeriod']),
            ], fuel_cost_map_fields($g));
        }, $groups);
        $out['page'] = $page;
        $out['pageSize'] = $pageSize;
        $out['totalGroups'] = $totalGroups;
        $out['totalPages'] = $totalPages;
    }

    echo json_encode($out);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => safe_err($e)]);
}
