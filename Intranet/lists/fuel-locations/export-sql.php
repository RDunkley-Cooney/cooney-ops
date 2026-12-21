<?php
/**
 * Generates a downloadable .sql script that applies the current RawName -> StandardName
 * mappings from dbo.FuelLocationXref onto the real data in dbo.FuelDetail.Location.
 *
 * FuelLocationXref itself never drives reporting directly -- it's a lookup table the
 * report author is expected to JOIN against. This endpoint is for the separate, explicit
 * decision to rewrite the historical Location values in place once a batch of mappings
 * looks right, rather than joining against the lookup table forever. Reviewing and
 * running the generated script against dbo.FuelDetail is a deliberate, separate step for
 * whoever downloads it -- this file never touches FuelDetail itself.
 *
 * It DOES touch FuelLocationXref, though: every row written into the script has its
 * AppliedDate stamped with the current time via the fuel_editor connection (the same
 * write path save.php uses), so the editor page can show which mappings
 * have already been exported instead of silently re-listing them forever. This never
 * deletes or blanks a row -- it only ever sets AppliedDate on rows this export is about
 * to hand out. Stamping happens up front, before any output is written, so a failed
 * write aborts the whole export rather than handing out a script whose "applied" state
 * wasn't actually recorded.
 */
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-location-xref');
$pdo = get_pdo(); // report_ro -- reading the mappings to export.

// Only rows that are mapped, would actually change something, AND still have at least
// one row in FuelDetail showing the raw spelling right now:
//   - skip unmapped rows (nothing to apply yet)
//   - skip rows where the standard name is already identical to the raw name
//     (case-insensitively, since FuelDetail.Location almost certainly uses a case-insensitive
//     collation like every other default SQL Server text column -- an
//     UPDATE ... WHERE Location = 'X' SET Location = 'X' would be harmless but pure noise)
//   - skip rows whose raw spelling no longer appears in FuelDetail at all -- most often
//     because a previous export already got applied and committed. FuelLocationXref itself
//     is deliberately never purged after an export (see the file header), since it also
//     serves as the standing lookup for whatever raw spelling shows up in the *next*
//     import -- this EXISTS check just keeps the generated script limited to mappings that
//     would actually touch a row today, instead of re-listing every mapping ever made.
$rows = $pdo->query("
    SELECT x.RawName, x.StandardName
    FROM dbo.FuelLocationXref x
    WHERE x.StandardName IS NOT NULL
      AND LTRIM(RTRIM(x.StandardName)) <> ''
      AND LTRIM(RTRIM(x.StandardName)) <> LTRIM(RTRIM(x.RawName))
      AND EXISTS (
          SELECT 1 FROM dbo.FuelDetail g WHERE g.Location = x.RawName
      )
    ORDER BY x.RawName
")->fetchAll();

// Stamp AppliedDate on every row this export is about to hand out, via the fuel_editor
// (write) connection -- report_ro above is read-only. Done before any output so a
// failed stamp aborts the download instead of handing out an export that silently
// wasn't recorded as applied.
if (count($rows) > 0) {
    $editPdo = get_pdo_fuel();
    $stampStmt = $editPdo->prepare(
        "UPDATE dbo.FuelLocationXref SET AppliedDate = GETDATE() WHERE RawName = :raw"
    );
    foreach ($rows as $r) {
        $stampStmt->execute([':raw' => $r['RawName']]);
    }
}

function sql_escape(string $value): string {
    // Standard T-SQL string literal escaping: double up single quotes.
    return str_replace("'", "''", $value);
}

$filename = 'fuel-location-update-' . date('Y-m-d') . '.sql';

header('Content-Type: application/sql; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');

echo "-- Fuel Data: apply Location Cross-Reference standard names to dbo.FuelDetail\n";
echo "-- Generated " . date('Y-m-d H:i:s') . " from dbo.FuelLocationXref by " . ($_SERVER['REMOTE_USER'] ?? 'the Intranet Location Cross-Reference page') . "\n";
echo "-- " . count($rows) . " mapping(s) below. Safe to re-run: each UPDATE only touches rows still\n";
echo "-- showing the raw name, so already-applied mappings are simply no-ops on a second run.\n";
echo "-- Each mapping's AppliedDate in FuelLocationXref has already been stamped as of\n";
echo "-- generating this file -- the editor page will show it as Applied whether or not\n";
echo "-- this script actually gets run.\n";
echo "--\n";
echo "-- Review before committing. Run inside a transaction so you can verify row counts first:\n";
echo "\nBEGIN TRAN;\n\n";

if (count($rows) === 0) {
    echo "-- Nothing to do: every mapped raw name either has no different standard name set,\n";
    echo "-- or no longer appears anywhere in FuelDetail (most likely because it was already\n";
    echo "-- applied and committed in an earlier export).\n";
} else {
    foreach ($rows as $r) {
        $raw = sql_escape($r['RawName']);
        $standard = sql_escape($r['StandardName']);
        echo "UPDATE dbo.FuelDetail SET Location = N'{$standard}' WHERE Location = N'{$raw}';\n";
    }
}

echo "\n-- Review the row counts printed above (SET NOCOUNT is OFF by default, so each\n";
echo "-- UPDATE reports its own count), then either:\n";
echo "-- COMMIT;\n";
echo "-- or, if anything looks wrong:\n";
echo "-- ROLLBACK;\n";
