<?php
// The Amrize Contract Check moved to Customer Rates (/rates/amrize-contract/); this keeps old bookmarks working.
require __DIR__ . '/../../includes/functions.php';
require_page_access('fuel-amrize-contract');   // the same permission as the page it forwards to
$qs = (string)($_SERVER['QUERY_STRING'] ?? '');
header('Location: ' . BASE_URL . '/rates/amrize-contract/' . ($qs !== '' ? '?' . $qs : ''), true, 301);
exit;
