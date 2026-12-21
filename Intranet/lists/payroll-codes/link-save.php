<?php
// JSON POST endpoint for Lists > Payroll > Codes: how one pay code (earning) is treated (dbo.PayrollCodeLink, sql/280).
// POST: code, treat = '' (normal pay: removes the link) | NOTPAID (a taxable benefit that is not paid out) | SAME:<code> (the same pay as another code). Written through get_pdo_fuel() (fuel_editor).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payroll-codes');
header('Content-Type: application/json');
function bad(string $m, int $code = 400) { http_response_code($code); echo json_encode(['success' => false, 'error' => $m]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$code = trim((string)($_POST['code'] ?? '')); $treat = trim((string)($_POST['treat'] ?? ''));
if ($code === '' || mb_strlen($code) > 30) bad('The code is required (30 characters or fewer)');
$kind = null; $linked = null;
if ($treat === 'NOTPAID') $kind = 'NotPaid';
elseif (strncmp($treat, 'SAME:', 5) === 0) { $kind = 'SameAs'; $linked = trim(substr($treat, 5)); if ($linked === '' || mb_strlen($linked) > 30) bad('Pick the code to combine it with'); if (strcasecmp($linked, $code) === 0) bad('A code cannot be combined with itself'); }
elseif ($treat !== '') bad('Unknown choice');
$user = current_user(); if (!$user) bad('Sign in again', 401);
$who = trim((string)($user['DisplayName'] ?? '')) !== '' ? trim((string)$user['DisplayName']) : trim((string)$user['Username']);
try {
    if ($kind === 'SameAs') {   // no chains: the code it points to must not itself point somewhere, and nothing may point at this code
        $ro = get_pdo();
        $c = $ro->prepare("SELECT TOP (1) LTRIM(RTRIM(Code)) AS C, LTRIM(RTRIM(LinkedCode)) AS L FROM dbo.PayrollCodeLink WHERE Kind = 'SameAs' AND (UPPER(LTRIM(RTRIM(Code))) = UPPER(:t) OR UPPER(LTRIM(RTRIM(LinkedCode))) = UPPER(:c))");
        $c->execute([':t' => $linked, ':c' => $code]);
        if ($x = $c->fetch(PDO::FETCH_ASSOC)) bad(strcasecmp($x['C'], $linked) === 0 ? $linked . ' is already combined with ' . $x['L'] . '. Change ' . $linked . ' to Normal pay first, or combine this code with ' . $x['L'] . ' instead' : $x['C'] . ' is already combined with ' . $code . '. Change ' . $x['C'] . ' first');
    }
    $pdo = get_pdo_fuel();
    if ($kind === null) { $d = $pdo->prepare("DELETE FROM dbo.PayrollCodeLink WHERE Code = :c"); $d->bindValue(':c', $code); $d->execute(); }
    else {
        $u = $pdo->prepare("UPDATE dbo.PayrollCodeLink SET Kind = :k1, LinkedCode = :l1, UpdatedBy = :w1, UpdatedAt = GETDATE() WHERE Code = :c1;
                            IF @@ROWCOUNT = 0 INSERT INTO dbo.PayrollCodeLink (Code, Kind, LinkedCode, UpdatedBy) VALUES (:c2, :k2, :l2, :w2)");
        foreach ([':k1', ':k2'] as $p) $u->bindValue($p, $kind);
        foreach ([':l1', ':l2'] as $p) $u->bindValue($p, $linked, $linked === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        foreach ([':w1', ':w2'] as $p) $u->bindValue($p, $who);
        foreach ([':c1', ':c2'] as $p) $u->bindValue($p, $code);
        $u->execute();
    }
    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log('lists/payroll-codes/link-save.php: ' . $e->getMessage());
    bad('Could not save (has sql/280 been run?)', 500);
}
