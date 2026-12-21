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

// Alias-save: POST action (add|remove), emp, workbook (DRI|WEST), name. Other spellings live in dbo.PayrollEmployeeName (sql/172).
$act = (string)($_POST["action"] ?? ""); $emp = trim((string)($_POST["emp"] ?? "")); $wb = trim((string)($_POST["workbook"] ?? "")); $name = trim((string)($_POST["name"] ?? ""));
if (!in_array($act, ["add", "remove"], true)) bad("bad action");
if ($emp === "" || $name === "") bad("employee and name are required");
if (!in_array($wb, ["DRI", "WEST"], true)) bad("workbook must be DRI or WEST");
if (mb_strlen($name) > 100) bad("The name is too long");
try {
    $pf = get_pdo_fuel(); $pf->exec($SET);
    if ($act === "add") {
        $c = $pf->prepare("SELECT LTRIM(RTRIM(EmpCode)) FROM (SELECT EmpCode, Workbook, WorkbookName FROM dbo.PayrollEmployeeName UNION ALL SELECT EmpCode, Workbook, WorkbookName FROM dbo.PayrollEmployeeXref WHERE Workbook IS NOT NULL) v WHERE v.Workbook = :w AND v.WorkbookName = :n");
        $c->execute([":w" => $wb, ":n" => $name]); $o = $c->fetchColumn();
        if ($o !== false) bad($o === $emp ? "That spelling is already on this driver" : "That name is already linked to employee # " . $o);
        $x = $pf->prepare("SELECT COUNT(*) FROM dbo.PayrollEmployeeXref WHERE LTRIM(RTRIM(EmpCode)) = :e"); $x->execute([":e" => $emp]);
        if ((int)$x->fetchColumn() < 1) bad("No Paymate employee found for # " . $emp, 404);
        $i = $pf->prepare("INSERT INTO dbo.PayrollEmployeeName (Workbook, WorkbookName, EmpCode, MatchMethod) VALUES (:w, :n, :e, 'Manual')");
        $i->execute([":w" => $wb, ":n" => $name, ":e" => $emp]);
    } else {
        $d = $pf->prepare("DELETE FROM dbo.PayrollEmployeeName WHERE Workbook = :w AND WorkbookName = :n AND LTRIM(RTRIM(EmpCode)) = :e AND MatchMethod = 'Manual'");
        $d->execute([":w" => $wb, ":n" => $name, ":e" => $emp]);
        if ($d->rowCount() < 1) bad("Nothing to remove (only manually added spellings can be removed)", 404);
    }
    respond(true);
} catch (Throwable $e) {
    error_log("alias-save.php: " . $e->getMessage());
    bad("Could not save: " . substr(trim(preg_replace("/\\s+/", " ", safe_err($e))), 0, 300), 500);
}
