<?php
define("API_ENDPOINT", true);
require __DIR__ . "/../../includes/functions.php";
require_page_access_json("it-drivers");
header("Content-Type: application/json");
function respond(bool $ok, string $err = "") { echo json_encode($ok ? ["success" => true] : ["success" => false, "error" => $err]); exit; }
function bad(string $m, int $code = 400) { http_response_code($code); respond(false, $m); }
if (($_SERVER["REQUEST_METHOD"] ?? "") !== "POST") bad("POST required", 405);
if (!current_user()) bad("Sign in again", 401);
$SET = "SET ANSI_NULLS ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET CONCAT_NULL_YIELDS_NULL ON; SET QUOTED_IDENTIFIER ON; SET ARITHABORT ON";

// Dept-save: POST emp (Paymate employee #), dept (TKEAST | TKWEST | BROKERS). Needs sql/175 (UPDATE on Dept).
$emp = trim((string)($_POST["emp"] ?? "")); $dept = trim((string)($_POST["dept"] ?? ""));
if ($emp === "") bad("employee is required");
if (!in_array($dept, ["TKEAST", "TKWEST", "BROKERS"], true)) bad("Dept must be TKEAST, TKWEST or BROKERS");
try {
    $pf = get_pdo_fuel(); $pf->exec($SET);
    $st = $pf->prepare("UPDATE dbo.PayrollEmployeeXref SET Dept = :d, MatchMethod = 'Manual', UpdatedAt = GETDATE() WHERE LTRIM(RTRIM(EmpCode)) = :e");
    $st->bindValue(":d", $dept); $st->bindValue(":e", $emp); $st->execute();
    if ($st->rowCount() < 1) bad("No Paymate employee found for # " . $emp, 404);
    respond(true);
} catch (Throwable $e) {
    error_log("dept-save.php: " . $e->getMessage());
    bad("Could not save: " . (strpos($e->getMessage(), "UPDATE permission") !== false ? "the page login has no UPDATE on Dept (run sql/175)" : "database error"), 500);
}
