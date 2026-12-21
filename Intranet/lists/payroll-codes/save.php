<?php
// JSON POST endpoint for Lists > Payroll > Codes: save one code's plain-English description (dbo.PayrollCodeDescription, sql/171).
// POST: code, side (Earning | Deduction), description (100; blank removes the description). Written through get_pdo_fuel() (fuel_editor).
define('API_ENDPOINT', true);
require __DIR__ . '/../../includes/functions.php';
require_page_access_json('payroll-codes');
header('Content-Type: application/json');
function respond(bool $ok, string $err = '') { echo json_encode($ok ? ['success' => true] : ['success' => false, 'error' => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
$code = trim((string)($_POST['code'] ?? '')); $side = (string)($_POST['side'] ?? 'Earning'); $desc = trim((string)($_POST['description'] ?? ''));
if ($code === '' || mb_strlen($code) > 30) bad('The code is required (30 characters or fewer)');
if (!in_array($side, ['Earning', 'Deduction'], true)) bad('side must be Earning or Deduction');
if (mb_strlen($desc) > 100) bad('The description must be 100 characters or fewer');
$user = current_user(); if (!$user) bad('Sign in again', 401);
$who = trim((string)($user['DisplayName'] ?? '')) !== '' ? trim((string)$user['DisplayName']) : trim((string)$user['Username']);
try {
    $pdo = get_pdo_fuel();
    if ($desc === '') {
        $st = $pdo->prepare("DELETE FROM dbo.PayrollCodeDescription WHERE Code = :c"); $st->bindValue(':c', $code); $st->execute();
    } else {
        $st = $pdo->prepare("UPDATE dbo.PayrollCodeDescription SET Side = :s1, Description = :d1, UpdatedBy = :w1, UpdatedAt = GETDATE() WHERE Code = :c1;
                             IF @@ROWCOUNT = 0 INSERT INTO dbo.PayrollCodeDescription (Code, Side, Description, UpdatedBy) VALUES (:c2, :s2, :d2, :w2)");
        foreach ([':s1', ':s2'] as $p) $st->bindValue($p, $side);
        foreach ([':d1', ':d2'] as $p) $st->bindValue($p, $desc);
        foreach ([':w1', ':w2'] as $p) $st->bindValue($p, $who);
        foreach ([':c1', ':c2'] as $p) $st->bindValue($p, $code);
        $st->execute();
    }
    respond(true);
} catch (Throwable $e) {
    error_log('lists/payroll-codes/save.php: ' . $e->getMessage());
    bad('Could not save (has sql/171 been run?)', 500);
}
