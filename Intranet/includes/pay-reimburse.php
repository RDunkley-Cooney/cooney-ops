<?php
// The workbook's Petty Cash column on Driver Pay. It holds two things: receipts a driver is paid back for (scale tickets, taxis, medicals), and the
// yearly safety allowance (SafeAllow), which is a payment, not a reimbursement. No cash is handed out: Paymate pays both on the driver's pay,
// as a minus deduction (Rob, 2026-12-24).
// This finds the Paymate line that paid it. Read only: dbo.PayrollJournalLine.
const DP_REIMB = ['SAFEALLOW', 'CASHRECAN', 'MEDICAL', 'TRAVALLOW'];   // Paymate deduction codes that pay a driver
/** [EMP|yyyy-mm-dd => [[code, amount paid], ...]] for one employee, or everyone; Payroll Ad (an earning) is under 'E|' . key. Null if it can't be read. */
function dp_reimb_lines(PDO $pdo, ?string $emp = null): ?array {
    try {
        $sql = "SELECT LTRIM(RTRIM(EmpCode)) AS E, CONVERT(varchar(10), PeriodEnd, 23) AS PE, Side, LTRIM(RTRIM(Code)) AS C, Amount FROM dbo.PayrollJournalLine
                WHERE ((Side = 'Deduction' AND Amount < 0 AND LTRIM(RTRIM(Code)) IN ('" . implode("','", DP_REIMB) . "')) OR (Side = 'Earning' AND LTRIM(RTRIM(Code)) = 'Payroll Ad'))" . ($emp !== null ? " AND EmpCode = :e" : "") . " ORDER BY LineID";
        $st = $pdo->prepare($sql); $st->execute($emp !== null ? [':e' => $emp] : []);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[($r['Side'] === 'Earning' ? 'E|' : '') . strtoupper($r['E']) . '|' . $r['PE']][] = [$r['C'], abs((float)$r['Amount'])];
        return $out;
    } catch (Throwable $e) { error_log('pay-reimburse: ' . $e->getMessage()); return null; }
}
/** What one Paymate line paid the driver for ('' for a real deduction). */
function dp_reimb_what(string $code): string {
    return ['SAFEALLOW' => 'yearly safety allowance', 'CASHRECAN' => 'receipts paid back', 'MEDICAL' => 'medical paid back', 'TRAVALLOW' => 'travel paid back'][strtoupper(trim($code))] ?? '';
}
/** The workbook's description ("2 x Sick Days", "Grease"), or '' when it only lists sick / personal days that are already among the pay lines. */
function dp_note_extra(string $note, array $payCodes): string {
    if ($note === '') return '';
    $have = array_map(fn($c) => strtoupper(trim((string)$c)), $payCodes); $missing = false;
    $rest = preg_replace_callback('/(?:\d+\s*x?\s*|\b)(sick|per(?:s|sonal)?)\b(?:\s*days?\b)?/i', function ($x) use ($have, &$missing) {
        if (!in_array(strtolower($x[1]) === 'sick' ? 'SICKDAYS' : 'PERDAY', $have, true)) $missing = true;
        return '';
    }, $note);
    return !$missing && trim((string)$rest, " \t+&/,.;-") === '' ? '' : $note;
}
/** What to call the amount, from the Paymate codes that paid it. */
function dp_reimb_label(string $codes): string {
    if ($codes === '') return 'Allowance or reimbursement';
    if (stripos($codes, 'SafeAllow') === false) return $codes === 'Payroll Ad' ? 'Petty Cash column' : 'Reimbursement';
    return strcasecmp($codes, 'SafeAllow') === 0 ? 'Safety allowance' : 'Safety allowance and reimbursement';
}
/** How Paymate paid the workbook's Petty Cash amount: ['ok' => true | false | null (can't tell), 'codes' => 'SafeAllow + CASHRECAN', 'text' => one sentence]. */
function dp_reimb_check(float $amt, string $emp, string $pe, bool $inJournal, ?array $lines): array {
    $m = fn($v) => '$' . number_format($v, 2); $same = fn($a, $b) => abs($a - $b) < 0.005;
    $codes = fn($ls) => implode(' + ', array_values(array_unique(array_column($ls, 0))));
    if ($lines === null) return ['ok' => null, 'codes' => '', 'text' => 'The Paymate lines could not be read.'];
    if (!$inJournal) return ['ok' => null, 'codes' => '', 'text' => 'There is no Paymate record for this pay period to check it against.'];
    $k = strtoupper(trim($emp)) . '|'; $now = $lines[$k . $pe] ?? []; $sum = array_sum(array_column($now, 1));
    if ($now && $same($sum, $amt)) return ['ok' => true, 'codes' => $codes($now), 'text' => 'Paid through Paymate as ' . $codes($now) . '.'];
    foreach (array_merge($now, $lines['E|' . $k . $pe] ?? []) as $l) if ($same($l[1], $amt)) return ['ok' => true, 'codes' => $l[0], 'text' => 'Paid through Paymate as ' . $l[0] . '.'];
    if ($sum > $amt) return ['ok' => false, 'codes' => $codes($now), 'text' => 'Paymate paid ' . $m($sum) . ' (' . $codes($now) . '), more than the workbook.'];
    $np = date('Y-m-d', strtotime($pe . ' +14 days')); $rest = $amt - $sum; $late = null;
    foreach ($lines[$k . $np] ?? [] as $l) if ($same($l[1], $rest)) { $late = $l; break; }
    $on = date('M j, Y', strtotime($np));
    if ($sum > 0) return ['ok' => false, 'codes' => $codes($now), 'text' => 'Paymate paid ' . $m($sum) . ' (' . $codes($now) . '). ' . ($late ? 'The other ' . $m($rest) . ' looks like it was paid the next period, ' . $on . ' (' . $late[0] . ').' : 'No matching Paymate line for the other ' . $m($rest) . '.')];
    return ['ok' => false, 'codes' => '', 'text' => 'No matching Paymate line this period.' . ($late ? ' The next period, ' . $on . ', has the same amount (' . $late[0] . '), which may be it.' : '')];
}
