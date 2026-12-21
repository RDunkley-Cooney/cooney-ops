<?php
/**
 * Lists > Overview numbers. lists_stats($pdo) returns, per list page key, up to six [label, value, needsAttention] tiles (value is a number, or text such as a date).
 * Read only (report_ro). Each number is fetched on its own and skipped if its table or column is not there yet, so a missing
 * table never takes the Overview down; that list's card just shows no numbers.
 */
function lists_stats($pdo): array {   // a PDO connection (report_ro)
    $out = [];
    $one = function (string $sql) use ($pdo) { try { $r = $pdo->query($sql)->fetch(PDO::FETCH_NUM); return $r === false ? null : $r; } catch (Throwable $e) { return null; } };
    $n = function ($v): int { return (int)$v; };
    $day = function ($v): string { $t = $v === null || $v === '' ? false : strtotime((string)$v); return $t ? date('D, M j', $t) : ''; };   // a date as "Fri, Dec 11"

    if ($r = $one("SELECT COUNT(*), SUM(CASE WHEN PlaceType = 'Yard' THEN 1 ELSE 0 END), SUM(CASE WHEN PlaceType = 'Terminal' THEN 1 ELSE 0 END) FROM dbo.Places"))
        $out['telematics-locations'] = [['Places', $n($r[0])], ['Yards', $n($r[1])], ['Terminals', $n($r[2])]];

    if ($r = $one("SELECT COUNT(*), SUM(CASE WHEN ISNULL(LTRIM(RTRIM(x.StandardName)), '') = '' THEN 1 ELSE 0 END)
                   FROM (SELECT DISTINCT Location AS RawName FROM dbo.FuelDetail WHERE Location IS NOT NULL AND Location <> '') f
                   LEFT JOIN dbo.FuelLocationXref x ON x.RawName = f.RawName"))
        {
        $out['fuel-location-xref'] = [['Names in fuel files', $n($r[0])], ['Not mapped', $n($r[1]), $n($r[1]) > 0], ['Mapped', $n($r[0]) - $n($r[1])]];
        if (($l = $one("SELECT CONVERT(varchar(10), MAX(PurchaseDate), 23) FROM dbo.FuelDetail")) && $day($l[0]) !== '') $out['fuel-location-xref'][] = ['Last fuel purchase', $day($l[0])];
    }

    if ($r = $one("SELECT COUNT(*), SUM(CASE WHEN ISNULL(LTRIM(RTRIM(x.StandardName)), '') = '' THEN 1 ELSE 0 END)
                   FROM (SELECT DISTINCT Company AS RawName FROM dbo.GateData WHERE Company IS NOT NULL AND Company <> '') g
                   LEFT JOIN dbo.GateCompanyXref x ON x.RawName = g.RawName"))
        $out['gate-xref'] = [['Companies', $n($r[0])], ['Not mapped', $n($r[1]), $n($r[1]) > 0], ['Mapped', $n($r[0]) - $n($r[1])]];

    if ($r = $one("SELECT COUNT(*), SUM(CASE WHEN [Employment Status] = 'Active' THEN 1 ELSE 0 END) FROM dbo.vDriverAssetInfo")) {
        $d = [['Drivers', $n($r[0])], ['Active', $n($r[1])]];
        $notAct = $n($r[0]) - $n($r[1]);
        if ($p = $one("SELECT SUM(CASE WHEN [Employment Status] = 'Active' AND ISNULL(LTRIM(RTRIM(PNetDriverID)), '') = '' THEN 1 ELSE 0 END) FROM dbo.vDriverAssetInfo")) $d[] = ['Active, no PeopleNet ID', $n($p[0]), $n($p[0]) > 0];
        $d[] = ['Not active', $notAct];
        $out['it-drivers'] = $d;
    }

    if ($r = $one("SELECT COUNT(*), SUM(CASE WHEN ISNULL(LTRIM(RTRIM(TMWDriverID)), '') = '' THEN 1 ELSE 0 END) FROM dbo.ServiceDriverMap"))
        $out['utilization-service-map'] = [['Service drivers', $n($r[0])], ['No TMW ID', $n($r[1]), $n($r[1]) > 0], ['Linked to TMW', $n($r[0]) - $n($r[1])]];

    if ($r = $one("SELECT COUNT(*), SUM(CASE WHEN ISNULL(LTRIM(RTRIM(Description)), '') = '' THEN 1 ELSE 0 END) FROM dbo.PayrollCodeDescription"))
        $out['payroll-codes'] = [['Codes listed', $n($r[0])], ['No description yet', $n($r[1]), $n($r[1]) > 0]];

    if ($r = $one("SELECT COUNT(*), SUM(CASE WHEN Active = 1 THEN 1 ELSE 0 END) FROM dbo.DayOffReason"))
        $out['days-off-reasons'] = [['Reasons', $n($r[0])], ['On', $n($r[1])], ['Off', $n($r[0]) - $n($r[1])]];

    if ($r = $one("SELECT COUNT(*), SUM(CASE WHEN Active = 1 THEN 1 ELSE 0 END) FROM dbo.VehicleAssetInfo")) {
        $d = [['Vehicles', $n($r[0])], ['Active', $n($r[1])]];
        if ($t = $one("SELECT SUM(CASE WHEN Active = 1 AND FuelTankL IS NULL THEN 1 ELSE 0 END) FROM dbo.VehicleAssetInfo")) $d[] = ['Active, no tank size', $n($t[0]), $n($t[0]) > 0];
        $d[] = ['Not active', $n($r[0]) - $n($r[1])];
        $out['fuel-vehicles'] = $d;
    }

    if ($r = $one("SELECT COUNT(*), SUM(CASE WHEN Status = 'Active' THEN 1 ELSE 0 END) FROM dbo.vFuelCardRegister")) {
        $d = [['Cards', $n($r[0])], ['Active', $n($r[1])]];
        if ($c = $one("SELECT COUNT(*) FROM dbo.vFuelCardRegisterCheck")) $d[] = ['To check', $n($c[0]), $n($c[0]) > 0];
        $d[] = ['Not active', $n($r[0]) - $n($r[1])];
        if (($l = $one("SELECT CONVERT(varchar(10), MAX(LastUsed), 23) FROM dbo.vFuelCardUsage")) && $day($l[0]) !== '') $d[] = ['Last card use', $day($l[0])];
        $out['fuel-card-register'] = $d;
    }

    if ($r = $one("SELECT COUNT(*), SUM(CASE WHEN Active = 1 THEN 1 ELSE 0 END) FROM dbo.TrailerAssetInfo"))
        $out['maintenance-trailers'] = [['Trailers', $n($r[0])], ['Active', $n($r[1])], ['Disabled', $n($r[0]) - $n($r[1])]];

    // Missing assets: the units the safety data has that no asset table has, less the ones already decided
    try {
        require_once __DIR__ . '/../maintenance/_asset.php';
        $units = []; foreach ($pdo->query(asset_missing_sql())->fetchAll() as $m) { $u = trim((string)$m['Unit']); if ($u !== '') $units[$u] = true; }
        $dec = []; foreach ($pdo->query("SELECT Unit, Decision FROM dbo.AssetExceptions")->fetchAll() as $e) $dec[trim((string)$e['Unit'])] = (string)$e['Decision'];
        $pend = 0; $inc = 0; $exc = 0; foreach ($units as $u => $_) { $d = $dec[$u] ?? ''; if ($d === '') $pend++; elseif ($d === 'Include') $inc++; elseif ($d === 'Exclude') $exc++; }
        $out['maintenance-missing-assets'] = [['Missing units', count($units)], ['Pending', $pend, $pend > 0], ['Included', $inc], ['Excluded', $exc]];
    } catch (Throwable $e) { /* leave this card without numbers */ }

    return $out;
}
