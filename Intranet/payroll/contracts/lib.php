<?php
// Union Contracts: shared by index.php, doc.php and doc-save.php. Tables: dbo.UnionContract* (sql/285, 286).
require_once __DIR__ . '/../../includes/functions.php';   // a direct request for this file needs a login too
function uc_who(): string { $u = current_user(); if (!$u) return ''; $d = trim((string)($u['DisplayName'] ?? '')); return $d !== '' ? $d : trim((string)$u['Username']); }
function uc_date(?string $v): string { $t = $v ? strtotime($v) : false; return $t ? date('D, M j, Y', $t) : ''; }
/** One line in the document log; it can only be added to. */
function uc_doc_log(PDO $pdo, ?int $doc, string $act, string $detail): void {
    $l = $pdo->prepare("INSERT INTO dbo.UnionContractDocumentLog (DocID, Action, Who, Detail, IP) VALUES (:d, :a, :w, :t, :ip)");
    $l->execute([':d' => $doc, ':a' => $act, ':w' => mb_substr(uc_who(), 0, 100), ':t' => mb_substr($detail, 0, 300), ':ip' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
}
/** An amount with its unit: $31.08 / hour, $0.555 / mile, 4%, 60 hours a week. Money has 2 decimals, more only when needed. */
function uc_amount($v, string $unit): string {
    $n = (float)$v; $trim = function (int $min) use ($n) { $s = number_format($n, 4); while (substr($s, -1) === '0' && strlen($s) - strpos($s, '.') - 1 > $min) $s = substr($s, 0, -1); return rtrim($s, '.'); };
    if ($unit === '%') return $trim(0) . '%';
    if (in_array($unit, ['hour', 'mile', 'tonne', 'litre', 'month', 'pay period'], true)) return '$' . $trim(2) . ' / ' . $unit;
    if ($unit === 'each') return '$' . $trim(2);
    if (strncmp($unit, 'x ', 2) === 0) return $trim(0) . ' x the hourly rate';
    return $trim(0) . ' ' . $unit;
}
