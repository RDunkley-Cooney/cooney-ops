<?php
// JSON POST endpoint for Customer Rates: every change to an account, its contacts, rate schedules and agreement terms. Written through get_pdo_rates() (fuel_editor, sql/255);
// each write stamps the account's LastUpdated / LastUpdatedBy. POST: action = customer_save | contact_save | contact_delete | term_save | term_delete | schedule_save | schedule_delete |
// item_save | item_delete | price_save | period_add | period_delete | rule_match_save | lane_tmw_save | rule_save | rule_delete | fuel_share_save | term_move | rule_move | order_save | item_unit, plus that action's fields (see below).
define('API_ENDPOINT', true);
require __DIR__ . '/../includes/functions.php';
require_page_access_json('customer-rates');
require __DIR__ . '/lib.php';
header('Content-Type: application/json');
function bad(string $m, int $code = 400) { http_response_code($code); echo json_encode(['success' => false, 'error' => $m]); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') bad('POST required', 405);
if (!current_user()) bad('Sign in again', 401);
$who = rates_who(); $a = (string)($_POST['action'] ?? '');
$s = function (string $k, int $max = 300): ?string { $v = trim((string)($_POST[$k] ?? '')); if (mb_strlen($v) > $max) bad("$k is too long (max $max characters)"); return $v === '' ? null : $v; };
$i = function (string $k): ?int { $v = trim((string)($_POST[$k] ?? '')); if ($v === '') return null; if (!preg_match('/^-?\d+$/', $v)) bad("$k must be a whole number"); return (int)$v; };
$d = function (string $k): ?string { $v = trim((string)($_POST[$k] ?? '')); if ($v === '') return null; if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !strtotime($v) || (int)substr($v, 0, 4) < 1990 || (int)substr($v, 0, 4) > 2100) bad("$k must be a date (YYYY-MM-DD)"); return $v; };
$n = function (string $k): ?string { $v = str_replace([',', '$', ' '], '', trim((string)($_POST[$k] ?? ''))); if ($v === '') return null; if (!is_numeric($v)) bad("$k must be a number"); return (string)(0 + $v); };
try {
    $pdo = get_pdo_rates();
    $touch = function (int $cid) use ($pdo, $who) { $q = $pdo->prepare("UPDATE dbo.RateCustomer SET LastUpdated = GETDATE(), LastUpdatedBy = :w WHERE CustomerID = :c"); $q->execute([':w' => $who, ':c' => $cid]); };
    $one = function (string $sql, array $p) use ($pdo) { $q = $pdo->prepare($sql); $q->execute($p); $v = $q->fetchColumn(); $q->closeCursor(); return $v; };
    $cidOf = function (string $kind, int $id) use ($one) {   // the account an item / schedule / contact / term belongs to
        $sql = ['contact' => "SELECT CustomerID FROM dbo.RateContact WHERE ContactID = :i", 'term' => "SELECT CustomerID FROM dbo.RateTerm WHERE TermID = :i",
                'schedule' => "SELECT CustomerID FROM dbo.RateSchedule WHERE ScheduleID = :i", 'item' => "SELECT s.CustomerID FROM dbo.RateItem t JOIN dbo.RateSchedule s ON s.ScheduleID = t.ScheduleID WHERE t.ItemID = :i"][$kind];
        $v = $one($sql, [':i' => $id]); if ($v === false || $v === null) bad('That record was not found', 404); return (int)$v; };
    $out = ['success' => true];
    switch ($a) {
        case 'customer_save':
            $id = $i('customer_id'); $name = $s('name', 200); if ($name === null) bad('The name is required');
            $type = (string)($_POST['rate_type'] ?? 'A'); if (!isset(rates_types()[$type])) bad('Pick a rate type');
            $active = (($_POST['is_active'] ?? '1') === '0') ? 0 : 1;
            $f = [':n' => $name, ':t' => $s('tmw', 30), ':y' => $type, ':e' => $d('effective'), ':x' => $d('expiry'), ':xt' => $d('extended'), ':a' => $active, ':id' => $active ? null : $d('inactive_date'), ':ir' => $active ? null : $s('inactive_reason'),
                  ':no' => $s('notes', 4000), ':w' => $who];
            if ($f[':e'] !== null && $f[':x'] !== null && $f[':x'] < $f[':e']) bad('The expiry date is before the effective date');
            if ($f[':xt'] !== null && $f[':x'] !== null && $f[':xt'] < $f[':x']) bad('The extended-to date is before the expiry date');
            if ($id) {
                $q = $pdo->prepare("UPDATE dbo.RateCustomer SET Name = :n, TMWCode = :t, RateType = :y, EffectiveDate = :e, ExpiryDate = :x, ExtendedTo = :xt, IsActive = :a, InactiveDate = :id, InactiveReason = :ir, Notes = :no, LastUpdated = GETDATE(), LastUpdatedBy = :w WHERE CustomerID = :c");
                $q->execute($f + [':c' => $id]); $out['customer_id'] = $id;
            } else {
                $q = $pdo->prepare("INSERT INTO dbo.RateCustomer (Name, TMWCode, RateType, EffectiveDate, ExpiryDate, ExtendedTo, IsActive, InactiveDate, InactiveReason, Notes, CreatedBy, LastUpdatedBy) VALUES (:n, :t, :y, :e, :x, :xt, :a, :id, :ir, :no, :w, :w2)");
                $q->execute($f + [':w2' => $who]); unset($f); $out['customer_id'] = (int)$pdo->query("SELECT CAST(@@IDENTITY AS int)")->fetchColumn();
            }
            break;
        case 'contact_save':
            $id = $i('contact_id'); $owner = $id ? $cidOf('contact', $id) : (int)$i('customer_id'); if (!$owner) bad('customer_id is required');
            $view = $id ? ((int)$i('customer_id') ?: $owner) : $owner;   // the account the person is looking at (a contact can be shared between accounts)
            $p = [':n' => $s('name', 150), ':t' => $s('title', 150), ':e' => $s('email', 200), ':ph' => $s('phone', 80), ':mo' => $s('mobile', 80), ':no' => $s('notes')]; $pri = (($_POST['is_primary'] ?? '') === '1') ? 1 : 0;
            if ($p[':n'] === null && $p[':e'] === null && $p[':ph'] === null) bad('Enter a name, email or phone');
            if ($p[':e'] !== null && !preg_match('/^[^@\s]+@[^@\s]+$/', $p[':e'])) bad('That email address does not look right');
            $sharedIn = $id && $view !== $owner;
            if ($sharedIn && !$one("SELECT 1 FROM dbo.RateContactLink WHERE ContactID = :i AND CustomerID = :v", [':i' => $id, ':v' => $view])) bad('That contact is not shared with this account', 404);
            if ($id) {
                $q = $pdo->prepare("UPDATE dbo.RateContact SET Name = :n, Title = :t, Email = :e, Phone = :ph, Mobile = :mo, Notes = :no WHERE ContactID = :i"); $q->execute($p + [':i' => $id]);
                if ($sharedIn) { $q = $pdo->prepare("UPDATE dbo.RateContactLink SET IsPrimary = :pr WHERE ContactID = :i AND CustomerID = :v"); $q->execute([':pr' => $pri, ':i' => $id, ':v' => $view]); }
                else { $q = $pdo->prepare("UPDATE dbo.RateContact SET IsPrimary = :pr WHERE ContactID = :i"); $q->execute([':pr' => $pri, ':i' => $id]); }
            } else { $q = $pdo->prepare("INSERT INTO dbo.RateContact (CustomerID, Name, Title, Email, Phone, Mobile, IsPrimary, Notes, SortOrder) VALUES (:c, :n, :t, :e, :ph, :mo, :pr, :no, ISNULL((SELECT MAX(SortOrder) FROM dbo.RateContact WHERE CustomerID = :c2), 0) + 1)"); $q->execute($p + [':pr' => $pri, ':c' => $owner, ':c2' => $owner]); $id = (int)$pdo->query("SELECT CAST(@@IDENTITY AS int)")->fetchColumn(); }
            if ($pri) {   // one primary per account: clear the others the account shows (its own contacts and the ones shared in)
                $q = $pdo->prepare("UPDATE dbo.RateContact SET IsPrimary = 0 WHERE CustomerID = :c AND ContactID <> :i"); $q->execute([':c' => $view, ':i' => $id]);
                try { $q = $pdo->prepare("UPDATE dbo.RateContactLink SET IsPrimary = 0 WHERE CustomerID = :c AND ContactID <> :i"); $q->execute([':c' => $view, ':i' => $id]); } catch (Throwable $e) { }   // sql/272 not run: nothing is shared
            }
            $out['contact_id'] = $id; $touch($owner); if ($view !== $owner) $touch($view);
            try { $q = $pdo->prepare("UPDATE dbo.RateCustomer SET LastUpdated = GETDATE(), LastUpdatedBy = :w WHERE CustomerID IN (SELECT CustomerID FROM dbo.RateContactLink WHERE ContactID = :i)"); $q->execute([':w' => $who, ':i' => $id]); } catch (Throwable $e) { }
            break;
        case 'contact_delete': $id = (int)$i('contact_id'); $owner = $cidOf('contact', $id); $view = (int)$i('customer_id') ?: $owner;
            if ($view !== $owner) { $q = $pdo->prepare("DELETE FROM dbo.RateContactLink WHERE ContactID = :i AND CustomerID = :v"); $q->execute([':i' => $id, ':v' => $view]); $touch($view); }   // from an account it is only shared with: just take it off that account
            else { $q = $pdo->prepare("DELETE FROM dbo.RateContact WHERE ContactID = :i"); $q->execute([':i' => $id]); $touch($owner); }   // from its own account: gone everywhere (its links go with it)
            break;
        case 'contact_share': $id = (int)$i('contact_id'); $owner = $cidOf('contact', $id); $to = (int)$i('customer_id');
            if (!$to) bad('Choose an account'); if ($to === $owner) bad('That is the account the contact belongs to');
            if (!$one("SELECT 1 FROM dbo.RateCustomer WHERE CustomerID = :c", [':c' => $to])) bad('That account was not found', 404);
            try { $q = $pdo->prepare("IF NOT EXISTS (SELECT 1 FROM dbo.RateContactLink WHERE ContactID = :i AND CustomerID = :c) INSERT INTO dbo.RateContactLink (ContactID, CustomerID, IsPrimary) VALUES (:i2, :c2, 0)"); $q->execute([':i' => $id, ':c' => $to, ':i2' => $id, ':c2' => $to]); }
            catch (Throwable $e) { bad('Run sql/272_Create-RateContactLink.sql first (it creates the table that holds the sharing)'); }
            $touch($to); $touch($owner); break;
        case 'contact_unshare': $id = (int)$i('contact_id'); $owner = $cidOf('contact', $id); $from = (int)$i('customer_id'); if (!$from) bad('Choose an account');
            $q = $pdo->prepare("DELETE FROM dbo.RateContactLink WHERE ContactID = :i AND CustomerID = :c"); $q->execute([':i' => $id, ':c' => $from]); $touch($from); $touch($owner); break;
        case 'term_save':
            $id = $i('term_id'); $cid = $id ? $cidOf('term', $id) : (int)$i('customer_id'); if (!$cid) bad('customer_id is required');
            $t = $s('text', 4000); if ($t === null) bad('Enter the clause text');
            if ($id) { $q = $pdo->prepare("UPDATE dbo.RateTerm SET TermText = :t WHERE TermID = :i"); $q->execute([':t' => $t, ':i' => $id]); }
            else { $q = $pdo->prepare("INSERT INTO dbo.RateTerm (CustomerID, SortOrder, TermText) VALUES (:c, ISNULL((SELECT MAX(SortOrder) FROM dbo.RateTerm WHERE CustomerID = :c2), 0) + 1, :t)"); $q->execute([':c' => $cid, ':c2' => $cid, ':t' => $t]); $id = (int)$pdo->query("SELECT CAST(@@IDENTITY AS int)")->fetchColumn(); }
            $out['term_id'] = $id; $touch($cid); break;
        case 'term_delete': $id = (int)$i('term_id'); $cid = $cidOf('term', $id); $q = $pdo->prepare("DELETE FROM dbo.RateTerm WHERE TermID = :i"); $q->execute([':i' => $id]); $touch($cid); break;
        case 'schedule_save':
            $id = $i('schedule_id'); $cid = $id ? $cidOf('schedule', $id) : (int)$i('customer_id'); if (!$cid) bad('customer_id is required');
            $title = $s('title', 200); if ($title === null) bad('Enter a title'); $kind = (string)($_POST['kind'] ?? 'LANE'); if (!in_array($kind, ['LANE', 'MILEAGE'], true)) bad('Kind must be LANE or MILEAGE');
            if ($id) { $q = $pdo->prepare("UPDATE dbo.RateSchedule SET Title = :t, RateUnit = :u WHERE ScheduleID = :i"); $q->execute([':t' => $title, ':u' => $s('rate_unit', 40), ':i' => $id]); }
            else { $q = $pdo->prepare("INSERT INTO dbo.RateSchedule (CustomerID, Kind, Title, RateUnit, SortOrder) VALUES (:c, :k, :t, :u, ISNULL((SELECT MAX(SortOrder) FROM dbo.RateSchedule WHERE CustomerID = :c2), 0) + 1)"); $q->execute([':c' => $cid, ':k' => $kind, ':t' => $title, ':u' => $s('rate_unit', 40), ':c2' => $cid]); $id = (int)$pdo->query("SELECT CAST(@@IDENTITY AS int)")->fetchColumn(); }
            $out['schedule_id'] = $id; $touch($cid); break;
        case 'customer_delete': $id = (int)$i('customer_id'); if (!$id) bad('No account given');   // contacts, rate tables, rates and terms go with it (cascade)
            try { $q = $pdo->prepare("DELETE FROM dbo.RateContactLink WHERE CustomerID = :c"); $q->execute([':c' => $id]); } catch (Throwable $e) { }   // contacts shared with this account (sql/272)
            $q = $pdo->prepare("DELETE FROM dbo.RateCustomer WHERE CustomerID = :c"); $q->execute([':c' => $id]); if ($q->rowCount() < 1) bad('That account was not found', 404); break;
        case 'schedule_delete': $id = (int)$i('schedule_id'); $cid = $cidOf('schedule', $id); $q = $pdo->prepare("DELETE FROM dbo.RateSchedule WHERE ScheduleID = :i"); $q->execute([':i' => $id]); $touch($cid); break;
        case 'item_save':
            $id = $i('item_id'); $p = [':o' => $s('origin', 120), ':d' => $s('destination', 120), ':mf' => $i('mile_from'), ':mt' => $i('mile_to'), ':no' => $s('notes'), ':ef' => $d('effective'), ':ex' => $d('expires')];
            if ($p[':ef'] !== null && $p[':ex'] !== null && $p[':ex'] < $p[':ef']) bad('The expiry date is before the effective date');
            if ($p[':o'] === null && $p[':d'] === null && $p[':mf'] === null) bad('Enter the origin / destination, or the mileage band');
            if ($id) { $cid = $cidOf('item', $id); $hasNo = array_key_exists('notes', $_POST); if (!$hasNo) unset($p[':no']);   // a lane table without a Notes column leaves the notes as they are
                $q = $pdo->prepare("UPDATE dbo.RateItem SET Origin = :o, Destination = :d, MileFrom = :mf, MileTo = :mt, " . ($hasNo ? "Notes = :no, " : "") . "EffectiveDate = :ef, ExpiryDate = :ex WHERE ItemID = :i"); $q->execute($p + [':i' => $id]); }
            else { $sid = (int)$i('schedule_id'); $cid = $cidOf('schedule', $sid); $q = $pdo->prepare("INSERT INTO dbo.RateItem (ScheduleID, Origin, Destination, MileFrom, MileTo, Notes, EffectiveDate, ExpiryDate, SortOrder) VALUES (:s, :o, :d, :mf, :mt, :no, :ef, :ex, ISNULL((SELECT MAX(SortOrder) FROM dbo.RateItem WHERE ScheduleID = :s2), 0) + 1)"); $q->execute($p + [':s' => $sid, ':s2' => $sid]); $id = (int)$pdo->query("SELECT CAST(@@IDENTITY AS int)")->fetchColumn(); }
            if (isset($_POST['alloc_tons']) || isset($_POST['backup_origin']) || isset($_POST['backup_rate'])) {   // the lane extras (sql/266 / 268): tons awarded, backup plant and its rate
                $q = $pdo->prepare("UPDATE dbo.RateItem SET AllocTons = :a, BackupOrigin = :bo, BackupRate = :br WHERE ItemID = :i"); $q->execute([':a' => $n('alloc_tons'), ':bo' => $s('backup_origin', 120), ':br' => $n('backup_rate'), ':i' => $id]); }
            if (array_key_exists('tmw_id', $_POST)) { $q = $pdo->prepare("UPDATE dbo.RateItem SET TMWConsigneeID = :t WHERE ItemID = :i"); $q->execute([':t' => $s('tmw_id', 30), ':i' => $id]); }   // the TMW account of the lane (sql/269)
            $out['item_id'] = $id; $touch($cid); break;
        case 'item_unit':   // the rate unit of one lane (per hour), kept on the lane itself; empty = the rate table's unit applies (sql/291)
            $id = (int)$i('item_id'); $cidI = $cidOf('item', $id); $u = $s('rate_unit', 40);
            try { $q = $pdo->prepare("UPDATE dbo.RateItem SET RateUnit = :u WHERE ItemID = :i"); $q->execute([':u' => $u, ':i' => $id]); } catch (Throwable $e) { bad('The lane unit could not be saved -- has sql/291 been run? ' . safe_err($e), 500); }
            $touch($cidI); break;
        case 'letterhead_save':
            $v = str_replace("\r", '', trim((string)($_POST['letterhead'] ?? ''))); if (mb_strlen($v) > 900) bad('The letterhead is too long (max 900 characters)');
            $q = $pdo->prepare("UPDATE dbo.RateSetting SET SettingValue = :v, LastUpdated = GETDATE(), LastUpdatedBy = :w WHERE SettingKey = 'letterhead'"); $q->execute([':v' => $v, ':w' => $who]);
            if (!$q->rowCount()) { $q = $pdo->prepare("INSERT INTO dbo.RateSetting (SettingKey, SettingValue, LastUpdated, LastUpdatedBy) VALUES ('letterhead', :v, GETDATE(), :w)"); $q->execute([':v' => $v, ':w' => $who]); }
            break;
        case 'rule_match_save':   // the TMW charge words that identify a contract charge on the TMW accessorial lines (Contract rules)
            $id = (int)$i('rule_id'); $w = $s('match_words', 300); $cidR = $one("SELECT CustomerID FROM dbo.RateRuleItem WHERE RuleID = :i AND Kind = 'ACCESSORIAL'", [':i' => $id]); if ($cidR === false || $cidR === null) bad('That charge was not found', 404);
            $q = $pdo->prepare("UPDATE dbo.RateRuleItem SET MatchWords = :m, LastUpdated = GETDATE(), LastUpdatedBy = :w WHERE RuleID = :i"); $q->execute([':m' => $w, ':w' => $who, ':i' => $id]); $touch((int)$cidR); break;
        case 'lane_tmw_save':   // the TMW consignee ID a lane belongs to (Match to TMW); blank clears it
            $id = (int)$i('item_id'); $cidL = $cidOf('item', $id); $tid = $s('tmw_id', 30);
            $q = $pdo->prepare("UPDATE dbo.RateItem SET TMWConsigneeID = :t WHERE ItemID = :i"); $q->execute([':t' => $tid, ':i' => $id]); $touch($cidL); break;
        case 'item_delete': $id = (int)$i('item_id'); $cid = $cidOf('item', $id); $q = $pdo->prepare("DELETE FROM dbo.RateItem WHERE ItemID = :i"); $q->execute([':i' => $id]); $touch($cid); break;
        case 'price_save':   // one rate; a blank rate keeps the cell but empties it
            $id = (int)$i('item_id'); $cid = $cidOf('item', $id); $per = $s('period', 20); if ($per === null) bad('period is required'); $rate = $n('rate');
            $q = $pdo->prepare("UPDATE dbo.RatePrice SET Rate = :r WHERE ItemID = :i AND Period = :p"); $q->execute([':r' => $rate, ':i' => $id, ':p' => $per]);
            if (!$q->rowCount()) { $q = $pdo->prepare("INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) VALUES (:i, :p, :e, :r)"); $q->execute([':i' => $id, ':p' => $per, ':e' => $d('effective'), ':r' => $rate]); }
            $touch($cid); break;
        case 'period_add':   // a new column of a schedule (a year, or an effective date): an empty price for every row
            $sid = (int)$i('schedule_id'); $cid = $cidOf('schedule', $sid); $per = $s('period', 20); if ($per === null) bad('Enter the year or date for the new column');
            $q = $pdo->prepare("INSERT INTO dbo.RatePrice (ItemID, Period, EffectiveDate, Rate) SELECT t.ItemID, :p, :e, NULL FROM dbo.RateItem t WHERE t.ScheduleID = :s AND NOT EXISTS (SELECT 1 FROM dbo.RatePrice x WHERE x.ItemID = t.ItemID AND x.Period = :p2)");
            $q->execute([':p' => $per, ':e' => $d('effective'), ':s' => $sid, ':p2' => $per]); $touch($cid); break;
        case 'period_delete':
            $sid = (int)$i('schedule_id'); $cid = $cidOf('schedule', $sid); $per = $s('period', 20); if ($per === null) bad('period is required');
            $q = $pdo->prepare("DELETE FROM dbo.RatePrice WHERE Period = :p AND ItemID IN (SELECT ItemID FROM dbo.RateItem WHERE ScheduleID = :s)"); $q->execute([':p' => $per, ':s' => $sid]); $touch($cid); break;
        case 'rule_save':   // add or change a rule taken from the agreement terms (Contract Rules): a detention or other accessorial charge, or a business rule shown for reference
            $id = $i('rule_id'); $cidR = (int)$i('customer_id'); $kindIn = (string)($_POST['rule_type'] ?? '');
            if ($id) { $cur = $pdo->prepare("SELECT CustomerID, Kind, RuleCode, SourceRef FROM dbo.RateRuleItem WHERE RuleID = :i"); $cur->execute([':i' => $id]); $cr = $cur->fetch(PDO::FETCH_ASSOC); $cur->closeCursor();
                if (!$cr) bad('That rule was not found', 404); if (stripos((string)$cr['SourceRef'], 'Agreement terms') !== 0) bad('Only rules entered from the agreement terms can be changed here; the rules loaded from a contract are not.'); $cidR = (int)$cr['CustomerID']; }
            if (!$one("SELECT CustomerID FROM dbo.RateCustomer WHERE CustomerID = :c", [':c' => $cidR])) bad('That account was not found', 404);
            if (!in_array($kindIn, ['LOAD_DET', 'UNLOAD_DET', 'HOLSUN', 'SATURDAY', 'MIN_HOURS', 'OTHER', 'BUSINESS'], true)) bad('Pick the kind of rule');
            $title = $s('title', 200); if ($title === null) bad('The rule needs a title'); $body = $s('body', 2000); $src = $s('source', 200) ?? 'Agreement terms';
            if (stripos($src, 'Agreement terms') !== 0) $src = 'Agreement terms: ' . $src;
            $mh = $kindIn === 'MIN_HOURS'; $isAcc = $kindIn !== 'BUSINESS' && !$mh; $kind = $isAcc ? 'ACCESSORIAL' : 'BUSINESS';   // MIN_HOURS: the minimum hours (Charge) and the block size in minutes (step) of an hourly lane; a reference-style rule the audit reads by code
            $charge = $isAcc ? $n('charge') : null; $prem = in_array($kindIn, ['HOLSUN', 'SATURDAY'], true); $unit = $isAcc ? ($prem ? 'PCT_RATE' : (in_array($kindIn, ['LOAD_DET', 'UNLOAD_DET'], true) ? 'HOUR' : (in_array((string)($_POST['charge_unit'] ?? ''), ['HOUR', 'EACH', 'MILE'], true) ? (string)$_POST['charge_unit'] : 'EACH'))) : 'EACH';
            $fh = $isAcc ? $n('free_hours') : null; $free = $fh === null ? null : (int)round((float)$fh * 60); $inc = $isAcc ? $i('increment_minutes') : null; $incc = $isAcc ? $n('increment_charge') : null; $maxh = $isAcc ? $n('max_hours') : null; $words = $isAcc && $kindIn !== 'SATURDAY' ? $s('match_words', 300) : null;   // the Saturday premium rule only gives the percent: billed weekend lines are matched by the Sunday / holiday rule's words
            if ($prem) { $free = $inc = $maxh = null; $incc = null; if ($charge === null || (float)$charge <= 0 || (float)$charge > 100) bad('Enter the premium as a percent of the line haul (between 0 and 100)'); }
            if ($mh) { $charge = $n('charge'); $unit = 'HOUR'; $free = $incc = $maxh = null; $words = null; $inc = $i('increment_minutes'); if ($inc === null) $inc = 15;
                if ($charge === null || (float)$charge <= 0 || (float)$charge > 24) bad('Enter the minimum hours billed (more than 0, up to 24)'); if ($inc < 1 || $inc > 120) bad('The billing block must be between 1 and 120 minutes'); }
            if ($isAcc && $charge === null && $incc === null) bad('Enter the charge');
            if ($charge !== null && (float)$charge < 0 || $incc !== null && (float)$incc < 0 || $free !== null && $free < 0 || $maxh !== null && (float)$maxh < 0) bad('Charges and times cannot be negative');
            if ($inc !== null && ($inc < 1 || $inc > 1440)) bad('The step must be between 1 and 1440 minutes');
            if (in_array($kindIn, ['LOAD_DET', 'UNLOAD_DET', 'HOLSUN', 'SATURDAY', 'MIN_HOURS'], true)) {   // the audit reads these by code, so an account has at most one of each
                $dup = $one("SELECT RuleID FROM dbo.RateRuleItem WHERE CustomerID = :c AND RuleCode = :k AND RuleID <> :i", [':c' => $cidR, ':k' => $kindIn, ':i' => (int)$id]);
                if ($dup) bad('This account already has a ' . ['LOAD_DET' => 'loading detention', 'UNLOAD_DET' => 'unloading detention', 'HOLSUN' => 'Sunday / holiday premium', 'SATURDAY' => 'Saturday premium', 'MIN_HOURS' => 'minimum hours (hourly lanes)'][$kindIn] . ' rule: change that one.');
            }
            $ref = (string)$one("SELECT TOP (1) AuditMode FROM dbo.RateRuleItem WHERE AuditMode <> 'AUTO' ORDER BY RuleID", []); if ($ref === '') $ref = 'REFERENCE';
            $mode = $isAcc ? 'AUTO' : $ref;
            if ($id) {
                $q = $pdo->prepare("UPDATE dbo.RateRuleItem SET Title = :t, Charge = :c, ChargeUnit = :u, FreeMinutes = :f, IncrementMinutes = :im, IncrementCharge = :ic, MaxHours = :mh, Body = :b, MatchWords = :w, SourceRef = :s, LastUpdated = GETDATE(), LastUpdatedBy = :who WHERE RuleID = :i");
                $q->execute([':t' => $title, ':c' => $charge, ':u' => $unit, ':f' => $free, ':im' => $inc, ':ic' => $incc, ':mh' => $maxh, ':b' => $body, ':w' => $words, ':s' => $src, ':who' => $who, ':i' => $id]);
            } else {
                $code = $kindIn; if ($kindIn === 'OTHER' || $kindIn === 'BUSINESS') { $pre = $kindIn === 'OTHER' ? 'AGR' : 'AGB'; for ($k = 1; $k < 200; $k++) { $code = $pre . $k; if (!$one("SELECT RuleID FROM dbo.RateRuleItem WHERE CustomerID = :c AND RuleCode = :k", [':c' => $cidR, ':k' => $code])) break; } }
                $so = (int)$one("SELECT ISNULL(MAX(SortOrder), 0) + 1 FROM dbo.RateRuleItem WHERE CustomerID = :c", [':c' => $cidR]);
                $q = $pdo->prepare("INSERT INTO dbo.RateRuleItem (CustomerID, Kind, RuleCode, Title, Charge, ChargeUnit, FreeMinutes, IncrementMinutes, IncrementCharge, MaxHours, Body, MatchWords, AuditMode, SourceRef, SortOrder, LastUpdated, LastUpdatedBy) VALUES (:c, :k, :rc, :t, :ch, :u, :f, :im, :ic, :mh, :b, :w, :m, :s, :so, GETDATE(), :who)");
                $q->execute([':c' => $cidR, ':k' => $kind, ':rc' => $code, ':t' => $title, ':ch' => $charge, ':u' => $unit, ':f' => $free, ':im' => $inc, ':ic' => $incc, ':mh' => $maxh, ':b' => $body, ':w' => $words, ':m' => $mode, ':s' => $src, ':so' => $so, ':who' => $who]);
            }
            $touch($cidR); break;
        case 'rule_delete':   // only a rule that was entered from the agreement terms
            $id = (int)$i('rule_id'); $cr = $pdo->prepare("SELECT CustomerID, SourceRef FROM dbo.RateRuleItem WHERE RuleID = :i"); $cr->execute([':i' => $id]); $r0 = $cr->fetch(PDO::FETCH_ASSOC); $cr->closeCursor();
            if (!$r0) bad('That rule was not found', 404); if (stripos((string)$r0['SourceRef'], 'Agreement terms') !== 0) bad('Only rules entered from the agreement terms can be deleted here.');
            $q = $pdo->prepare("DELETE FROM dbo.RateRuleItem WHERE RuleID = :i"); $q->execute([':i' => $id]); $touch((int)$r0['CustomerID']); break;
        case 'fuel_share_save':   // the fuel surcharge as a share of the previous month's average FCA surcharge % (price source FCATL / FCAHEAVY / FCALTL)
            $cidF = (int)$i('customer_id'); $cu = $pdo->prepare("SELECT CONVERT(varchar(10), EffectiveDate, 23) AS E, CONVERT(varchar(10), ExpiryDate, 23) AS X FROM dbo.RateCustomer WHERE CustomerID = :c"); $cu->execute([':c' => $cidF]); $cr = $cu->fetch(PDO::FETCH_ASSOC); $cu->closeCursor();
            if (!$cr) bad('That account was not found', 404);
            $share = $n('share'); if ($share === null || (float)$share <= 0 || (float)$share > 100) bad('Enter the share as a percent between 0 and 100'); $ser = (string)($_POST['series'] ?? 'FCATL'); if (!in_array($ser, ['FCATL', 'FCAHEAVY', 'FCALTL'], true)) bad('Pick the FCA series');
            $tol = $n('tolerance'); if ($tol === null) $tol = '0.15'; if ((float)$tol < 0 || (float)$tol > 5) bad('The match tolerance must be between 0 and 5 points');
            $lbl = ['FCATL' => 'TL', 'FCAHEAVY' => 'Heavy TL', 'FCALTL' => 'LTL'][$ser]; $shTxt = rtrim(rtrim(number_format((float)$share, 3, '.', ''), '0'), '.');
            $ttl = $shTxt . "% of the previous month's average FCA " . $lbl . ' surcharge'; $bdy = 'Fuel surcharge is calculated by using ' . $shTxt . "% of the previous month's average of the FCA program (Freight Carriers Association of Canada), applied to the line haul.";
            $ex = $pdo->prepare("SELECT TOP (1) ProgramID, PriceSource FROM dbo.RateFuelProgram WHERE CustomerID = :c ORDER BY ProgramID"); $ex->execute([':c' => $cidF]); $pr = $ex->fetch(PDO::FETCH_ASSOC); $ex->closeCursor();
            if ($pr) {
                if (!in_array((string)$pr['PriceSource'], ['FCATL', 'FCAHEAVY', 'FCALTL'], true)) bad('This account has a price-schedule fuel program from its contract; it is not changed here.');
                $q = $pdo->prepare("UPDATE dbo.RateFuelProgram SET Title = :t, FuelPortion = :p, PriceSource = :s, Tolerance = :tol, Body = :b WHERE ProgramID = :i"); $q->execute([':t' => $ttl, ':p' => $share, ':s' => $ser, ':tol' => $tol, ':b' => $bdy, ':i' => (int)$pr['ProgramID']]);
            } else {   // base price, timing and "charged on" are not used by this kind of program: copied from an existing percent-share program (else any program) so the table's own settings are respected
                $tp = $pdo->query("SELECT TOP (1) BasePrice, Timing, AppliesTo FROM dbo.RateFuelProgram ORDER BY CASE WHEN PriceSource LIKE 'FCA%' THEN 0 ELSE 1 END, ProgramID")->fetch(PDO::FETCH_ASSOC);
                $tp = $tp ?: ['BasePrice' => 0, 'Timing' => 'PRIOR', 'AppliesTo' => 'Line haul'];
                $q = $pdo->prepare("INSERT INTO dbo.RateFuelProgram (CustomerID, Title, BasePrice, FuelPortion, PriceSource, Timing, AppliesTo, Tolerance, EffectiveDate, ExpiryDate, Body, SourceRef) VALUES (:c, :t, :bp, :p, :s, :tm, :ap, :tol, :e, :x, :b, 'Agreement terms, fuel surcharge clause')");
                $q->execute([':c' => $cidF, ':t' => $ttl, ':bp' => $tp['BasePrice'], ':p' => $share, ':s' => $ser, ':tm' => $tp['Timing'], ':ap' => $tp['AppliesTo'], ':tol' => $tol, ':e' => $cr['E'], ':x' => $cr['X'], ':b' => $bdy]);
            }
            $touch($cidF); break;
        case 'term_move': case 'rule_move':   // one place up or down: the list is numbered afresh in its current order, then the item swaps with its neighbour (Contract Compare)
            $down = (string)($_POST['dir'] ?? '') === 'down';
            if ($a === 'term_move') { $id = (int)$i('term_id'); $cidM = $cidOf('term', $id); $st = $pdo->prepare("SELECT TermID AS Id, '' AS K FROM dbo.RateTerm WHERE CustomerID = :c ORDER BY SortOrder, TermID"); $tbl = 'RateTerm'; $idc = 'TermID'; $step = 1; }
            else { $id = (int)$i('rule_id'); $cidM = (int)$one("SELECT CustomerID FROM dbo.RateRuleItem WHERE RuleID = :i", [':i' => $id]); if (!$cidM) bad('That rule was not found', 404); $st = $pdo->prepare("SELECT RuleID AS Id, Kind AS K FROM dbo.RateRuleItem WHERE CustomerID = :c ORDER BY Kind, SortOrder, RuleID"); $tbl = 'RateRuleItem'; $idc = 'RuleID'; $step = 10; }
            $st->execute([':c' => $cidM]); $list = $st->fetchAll(PDO::FETCH_ASSOC); $pos = null; foreach ($list as $n0 => $r0) if ((int)$r0['Id'] === $id) $pos = $n0;
            if ($pos === null) bad('That item was not found', 404);
            $to = $pos + ($down ? 1 : -1); if ($to < 0 || $to >= count($list) || $list[$to]['K'] !== $list[$pos]['K']) break;   // already at the end of its list
            $tmp = $list[$pos]; $list[$pos] = $list[$to]; $list[$to] = $tmp; $uq = $pdo->prepare("UPDATE dbo.$tbl SET SortOrder = :s WHERE $idc = :i");
            foreach ($list as $n0 => $r0) $uq->execute([':s' => ($n0 + 1) * $step, ':i' => (int)$r0['Id']]);
            $touch($cidM); break;
        case 'order_save':   // Contract Compare: the same order of terms or rules for every chosen customer
            $kindO = (string)($_POST['kind'] ?? ''); if (!in_array($kindO, ['terms', 'acc', 'biz'], true)) bad('Unknown list');
            $ord = json_decode((string)($_POST['orders'] ?? ''), true); if (!is_array($ord) || !$ord) bad('Nothing to save');
            foreach ($ord as $cidO => $ids) {
                $cidO = (int)$cidO; $ids = array_values(array_unique(array_map('intval', (array)$ids))); if (!$cidO || !$ids) continue;
                if ($kindO === 'terms') {
                    $st = $pdo->prepare("SELECT TermID FROM dbo.RateTerm WHERE CustomerID = :c ORDER BY SortOrder, TermID"); $st->execute([':c' => $cidO]); $all = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                    $first = array_values(array_filter($ids, function ($v) use ($all) { return in_array($v, $all, true); })); $new = array_merge($first, array_values(array_diff($all, $first)));
                    $uq = $pdo->prepare("UPDATE dbo.RateTerm SET SortOrder = :s WHERE TermID = :i AND CustomerID = :c"); foreach ($new as $n0 => $tid) $uq->execute([':s' => $n0 + 1, ':i' => $tid, ':c' => $cidO]);
                } else {
                    $want = $kindO === 'acc' ? 'ACCESSORIAL' : 'BUSINESS';
                    $st = $pdo->prepare("SELECT RuleID, Kind FROM dbo.RateRuleItem WHERE CustomerID = :c ORDER BY Kind, SortOrder, RuleID"); $st->execute([':c' => $cidO]); $all = $st->fetchAll(PDO::FETCH_ASSOC);
                    $mine = []; foreach ($all as $r0) if ($r0['Kind'] === $want || ($want === 'BUSINESS' && $r0['Kind'] !== 'ACCESSORIAL')) $mine[] = (int)$r0['RuleID'];
                    $first = array_values(array_filter($ids, function ($v) use ($mine) { return in_array($v, $mine, true); })); $queue = array_merge($first, array_values(array_diff($mine, $first)));
                    $uq = $pdo->prepare("UPDATE dbo.RateRuleItem SET SortOrder = :s WHERE RuleID = :i AND CustomerID = :c"); $n1 = 0;
                    foreach ($all as $n0 => $r0) { $isMine = $r0['Kind'] === $want || ($want === 'BUSINESS' && $r0['Kind'] !== 'ACCESSORIAL'); $rid = $isMine ? array_shift($queue) : (int)$r0['RuleID']; $n1 += 10; $uq->execute([':s' => $n1, ':i' => $rid, ':c' => $cidO]); }
                }
                $touch($cidO);
            }
            break;
        default: bad('Unknown action');
    }
    echo json_encode($out);
} catch (Throwable $e) {
    bad('The change could not be saved: ' . safe_err($e), 500);
}
