<?php
// Driver Pay: why a pay that does not match Paymate is (or is not yet) explained. Used by Payroll > Pay Explanations and the "Mark reviewed" reason.
// Read only: dbo.vDriverPayCheck / vDriverPayItemCheck rows are passed in.
require_once __DIR__ . '/paycode-links.php';
const DP_VAC_INS = 'Vacation used for insurance';
/** What does not agree on one pay, from its lines [PayCode, WorkbookAmount, JournalAmount, Status], codes marked Not paid out left aside.
 *  ['wb' => codes only on the workbook, 'pm' => only in Paymate, 'df' => different, 'net' => workbook less Paymate over those lines, 'n' => lines] */
function dp_line_gap(array $lines, array $notPaid): array {
    $o = ['wb' => [], 'pm' => [], 'df' => [], 'net' => 0.0, 'n' => 0];
    foreach ($lines as $l) {
        if ($l['Status'] === 'OK' || isset($notPaid[dp_code_key($l['PayCode'])])) continue;
        $o[$l['Status'] === 'Only on workbook' ? 'wb' : ($l['Status'] === 'Only in journal' ? 'pm' : 'df')][] = trim((string)$l['PayCode']);
        $o['net'] += (float)$l['WorkbookAmount'] - (float)$l['JournalAmount']; $o['n']++;
    }
    return $o;
}
/** Does this pay need a reason when it is marked reviewed? No when it agrees, is reconciled, has nothing to pay, or explains itself. */
function dp_needs_reason(string $status, array $gap): bool {
    if (in_array($status, ['OK', 'Nothing to pay', DP_VAC_INS], true)) return false;
    return !($status === 'Total OK, lines differ' && abs($gap['net']) < 0.02);
}
/** One line: what does not agree. */
function dp_gap_text(string $status, array $gap): string {
    if ($status === 'Not in journal') return 'On the workbook, but not paid by Paymate';
    if ($status === 'Not on workbook') return 'Paid by Paymate, but not on a workbook';
    if ($status === 'No employee match') return 'The workbook name is not linked to a Paymate employee';
    $p = []; foreach (['pm' => 'Only in Paymate', 'wb' => 'Only on the workbook', 'df' => 'Does not match'] as $k => $t) if ($gap[$k]) $p[] = $t . ': ' . implode(', ', array_unique($gap[$k]));
    return $p ? implode('. ', $p) : 'The totals differ';
}
