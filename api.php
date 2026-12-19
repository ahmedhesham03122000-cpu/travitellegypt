<?php
/**
 * Travitell Egypt — limousine operations JSON API (single file, PHP 8, PDO/MySQL).
 *
 * Contract notes / assumptions (schema.sql + install.php are written separately):
 *  - config.php next to this file returns
 *    ['db_host'=>..., 'db_name'=>..., 'db_user'=>..., 'db_pass'=>..., 'app_secret'=>...].
 *  - Column names follow the agreed schema exactly; surrogate `id` primary keys are
 *    assumed on shift_expenses, commission_adjustments, custody_handovers,
 *    safe_withdrawals, receivables, receivable_payments, driver_settlements,
 *    maintenance_records and audit_log, and safe_withdrawals is assumed to carry a
 *    `created_at` timestamp (the bootstrap shape needs a withdrawal date).
 *  - role_permissions(role_id, permission_id); user_permissions(user_id, permission_id,
 *    granted); user_branches(user_id, branch_id).
 *  - Audit scoping choice: the owner sees every audit row; a supervisor sees rows for
 *    their own actions PLUS custody handovers addressed to them. Handovers are found
 *    through a `receiver_id:<id>;` marker written into audit_log.details at shift close
 *    (details also carries the branch name). Maintenance sees no audit rows.
 *  - Safe withdrawals require an OPEN shift (custody is still physically held by that
 *    shift's supervisor); withdrawing from a closed shift is rejected.
 *  - Non-cash movements are always settled in EGP: a non-EGP currency sent with
 *    visa/hotel/casino is coerced to EGP server-side (room-charge branches force
 *    pay_method='room' + EGP outright).
 *  - reports.data returns non-cancelled movements in range; totals/count are computed
 *    over CLOSED movements only (revenue actually earned), revenue in EGP.
 *  - reports.profitability (Feature 9) aggregates closed movements, shift
 *    expenses, commission adjustments and maintenance per car/branch/driver
 *    server-side; attribution rules are documented at actionReportsProfitability.
 *  - reports.demand (Feature 11) forecasts demand from closed-movement
 *    history (heatmap, peak slots, same-weekday next-7-days average,
 *    peak-hour car recommendation) with a minimum-data threshold;
 *    method documented at actionReportsDemand. No schema change.
 *  - receivables.statement (Feature 10) reconciles one hotel/casino branch
 *    per month server-side; generation is snapshotted in
 *    receivable_statements so reprints stay consistent. Attribution and
 *    alert rules are documented at computeReceivablesStatement.
 *  - reports.morning (Feature 12) is the manager morning report: revenue,
 *    trips and attendance for a chosen day (default yesterday) plus a
 *    current snapshot of custody/safe, receivables aging, open alert
 *    counts, today's bookings and cars out now. Section permissions are
 *    respected and the safe is owner-only; semantics documented at
 *    actionReportsMorning. No schema change.
 *  - Predictive maintenance (Feature 13): oil stays on
 *    cars.service_every/last_service_km, custom items live in
 *    maintenance_schedules (interval_km and/or interval_days + last-done
 *    baseline), license/insurance expiry on cars.license_exp /
 *    insurance_exp. Due status is computed server-side from
 *    cars.odometer (advanced by movement km_in on close) and today,
 *    against the owner-set warning window (maintenance_warn_km /
 *    maintenance_warn_days). Semantics at maintenanceDueStatus.
 *  - Full car file (Feature 14): qr.history for a car also returns
 *    carFile (photos/documents under uploads/cars/, violations log,
 *    manual fuel log + consumption vs fleet median). View = cars.view
 *    + car scope; manage = cars.manage OR maintenance.manage.
 *    Semantics at carFileData / carFuelConsumption.
 *  - Client tracking link (Feature 15): staff generate a public token
 *    link for a booking or an open movement (only the SHA-256 hash is
 *    stored, the raw token is returned once, regeneration revokes the
 *    previous active link). The public track.html page calls the
 *    unauthenticated GET track.view with the token only and receives a
 *    strict whitelist (status, car model+plate, driver first name,
 *    branch, pickup, from/to, last shared ping) — never price, phone,
 *    room, other clients, or internal notes. Token guessing is
 *    rate-limited per IP via tracking_attempts. Semantics at
 *    actionTrackingGenerate / actionTrackView.
 *  - Post-trip rating (Feature 16): after a trip completes, staff
 *    generate a public rating link (separate rating_links token table
 *    on purpose — a tracking token can never rate) and send it to the
 *    client on WhatsApp (wa.me prefilled; WhatsApp Business API is the
 *    upgrade path for automatic sending). The public rate.html page
 *    shows only driver first name, trip date and branch; the client
 *    submits 1-5 stars + optional comment with no login, one rating
 *    per trip, link expires in 7 days, token guessing rate-limited
 *    via rating_attempts. Ratings feed the driver profile/history,
 *    driver list average, a branch-scoped ratings list with comment
 *    moderation, and an owner alert for low ratings (<= 2 stars).
 *    Semantics at actionRatingsGenerate / actionRateSubmit.
 *  - Voice-notes batch (migration 18): chained orders (end_state
 *    'outside' + parent_movement_id), shift close carries open
 *    movements to the next open shift of the branch, split payments
 *    (movement_payments lines; movements.pay_method/currency are the
 *    majority/single-currency summary), collection edits with history
 *    (movement_collection_edits), free orders (beneficiary required)
 *    and tourism daily orders (daily_value, price 0). ensureV18Schema()
 *    adds the columns/tables at runtime (once per request, central
 *    dispatch) so deploy-before-migration is safe.
 *  - Backend strengthening (migration 19): generic owner-only alerts
 *    table (collection edits persist an alert; carried open movements
 *    are computed into the same bootstrap feed with hoursOut and a
 *    >12h high-severity flag), chain root/sequence on movements and
 *    cars, bootstrap paymentEdits / freeSummary / tourismSummary /
 *    carriedMovements, morning-report carried list, and explicit
 *    paid-only guards on custody/revenue/commission/profitability
 *    aggregations so free/tourism orders never leak into money.
 */

date_default_timezone_set('Africa/Cairo');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

$GLOBALS['pdo'] = null;
$GLOBALS['cfg'] = null;

/* ------------------------------------------------------------------ output */

function out($data, $code = 200)
{
    http_response_code($code);
    echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function fail($code, $error, $message, $extra = null)
{
    if (!empty($GLOBALS['pdo']) && $GLOBALS['pdo']->inTransaction()) {
        try { $GLOBALS['pdo']->rollBack(); } catch (Throwable $e) { /* already gone */ }
    }
    http_response_code($code);
    $payload = ['ok' => false, 'error' => $error, 'message' => $message];
    if ($extra !== null) { $payload['data'] = $extra; }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function failValidation($message) { fail(422, 'validation_error', $message); }
function failForbidden($message = 'ليس لديك صلاحية لتنفيذ هذا الإجراء') { fail(403, 'forbidden', $message); }
function failNotFound($message = 'العنصر المطلوب غير موجود') { fail(404, 'not_found', $message); }
function failConflict($message) { fail(409, 'conflict', $message); }

/* ------------------------------------------------------------------ config + DB */

$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    fail(503, 'not_installed', 'النظام غير مثبّت بعد');
}
$cfg = require $configFile;
if (!is_array($cfg) || empty($cfg['db_host']) || empty($cfg['db_name']) || !isset($cfg['db_user']) || !isset($cfg['db_pass'])) {
    fail(503, 'not_installed', 'النظام غير مثبّت بعد');
}
$GLOBALS['cfg'] = $cfg;

try {
    $dsn = 'mysql:host=' . $cfg['db_host'] . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $cfg['db_user'], $cfg['db_pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $GLOBALS['pdo'] = $pdo;
} catch (Throwable $e) {
    error_log('travitell api db connect failed: ' . $e->getMessage());
    fail(503, 'db_unavailable', 'تعذّر الاتصال بقاعدة البيانات');
}

function db() { return $GLOBALS['pdo']; }

function q($sql, $params = [])
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}
function qAll($sql, $params = []) { return q($sql, $params)->fetchAll(); }
function qOne($sql, $params = [])
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}
function qVal($sql, $params = [])
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

function txBegin()  { if (!db()->inTransaction()) { db()->beginTransaction(); } }
function txCommit() { if (db()->inTransaction()) { db()->commit(); } }

/* ------------------------------------------------------------------ session */

$isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('TRAVITELLSESSID');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

define('IDLE_TIMEOUT', 8 * 3600);

if (!empty($_SESSION['user_id']) && !empty($_SESSION['last_activity'])
    && (time() - (int)$_SESSION['last_activity']) > IDLE_TIMEOUT) {
    $_SESSION = [];
    session_destroy();
    session_start();
    session_regenerate_id(true);
}
if (!empty($_SESSION['user_id'])) {
    $_SESSION['last_activity'] = time();
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function clientIp()
{
    return isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';
}

function audit($userId, $action, $entityType = null, $entityId = null, $details = null)
{
    $action = mb_substr((string)$action, 0, 255);
    q('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details, ip_address, created_at)
       VALUES (?, ?, ?, ?, ?, ?, NOW())',
      [$userId, $action, $entityType, $entityId, $details, clientIp()]);
}

/* ------------------------------------------------------------------ input helpers */

function body()
{
    static $parsed = null;
    if ($parsed !== null) { return $parsed; }
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        $parsed = !empty($_POST) ? $_POST : [];
        return $parsed;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        fail(400, 'invalid_json', 'بيانات الطلب غير صالحة');
    }
    $parsed = $decoded;
    return $parsed;
}

/** First present (non-null) value among alias keys, or $default. */
function inp($b, $keys, $default = null)
{
    foreach ((array)$keys as $k) {
        if (is_array($b) && array_key_exists($k, $b) && $b[$k] !== null) {
            return $b[$k];
        }
    }
    return $default;
}

function hasInp($b, $keys)
{
    foreach ((array)$keys as $k) {
        if (is_array($b) && array_key_exists($k, $b) && $b[$k] !== null) { return true; }
    }
    return false;
}

/** Key present even when explicitly null (clearing a nullable field). */
function hasKey($b, $keys)
{
    foreach ((array)$keys as $k) {
        if (is_array($b) && array_key_exists($k, $b)) { return true; }
    }
    return false;
}

/** Arabic-Indic (٠١٢٣) + Eastern (۰۱۲۳) digits -> Latin; ٫ decimal, ٬ thousands. */
function normDigitsStr($v)
{
    if (!is_string($v)) { return $v; }
    return strtr($v, ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4',
                      '٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
                      '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4',
                      '۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
                      '٫'=>'.', '٬'=>'']);
}

/** Phone/receipt/plate matching key: digits normalised, spaces/dashes dropped. */
function normMatchKey($v)
{
    return preg_replace('/[\s\-()]+/u', '', normDigitsStr(trim((string)$v)));
}

function vStr($b, $keys, $label, $required = false, $maxLen = 255, $default = '')
{
    $v = inp($b, $keys, null);
    if ($v === null) {
        if ($required) { failValidation('حقل «' . $label . '» مطلوب'); }
        return $default;
    }
    if (is_array($v) || is_object($v) || is_bool($v)) {
        failValidation('حقل «' . $label . '» غير صالح');
    }
    $v = trim((string)$v);
    if ($required && $v === '') { failValidation('حقل «' . $label . '» مطلوب'); }
    if (mb_strlen($v) > $maxLen) { failValidation('حقل «' . $label . '» طويل جدًا'); }
    return $v;
}

function vInt($b, $keys, $label, $required = false, $min = null, $max = null, $default = null)
{
    $v = normDigitsStr(inp($b, $keys, null));
    if (is_string($v)) { $v = trim($v); }
    if ($v === null || $v === '') {
        if ($required) { failValidation('حقل «' . $label . '» مطلوب'); }
        return $default;
    }
    if (is_bool($v) || !is_numeric($v) || (float)$v != (int)(float)$v) {
        failValidation('حقل «' . $label . '» يجب أن يكون رقمًا صحيحًا');
    }
    $v = (int)$v;
    if ($min !== null && $v < $min) { failValidation('حقل «' . $label . '» أقل من الحد المسموح'); }
    if ($max !== null && $v > $max) { failValidation('حقل «' . $label . '» أكبر من الحد المسموح'); }
    return $v;
}

function vNum($b, $keys, $label, $required = false, $min = null, $max = null, $default = null)
{
    $v = normDigitsStr(inp($b, $keys, null));
    if (is_string($v)) { $v = trim($v); }
    if ($v === null || $v === '') {
        if ($required) { failValidation('حقل «' . $label . '» مطلوب'); }
        return $default;
    }
    if (is_bool($v) || !is_numeric($v)) {
        failValidation('حقل «' . $label . '» يجب أن يكون رقمًا');
    }
    $v = (float)$v;
    if (!is_finite($v)) { failValidation('حقل «' . $label . '» غير صالح'); }
    if ($min !== null && $v < $min) { failValidation('حقل «' . $label . '» أقل من الحد المسموح'); }
    if ($max !== null && $v > $max) { failValidation('حقل «' . $label . '» أكبر من الحد المسموح'); }
    return round($v, 2);
}

/** Coordinate: like vNum but keeps 7 decimals (vNum rounds to 2). */
function vCoord($b, $keys, $label, $min, $max)
{
    $v = normDigitsStr(inp($b, $keys, null));
    if ($v === null || $v === '' || is_bool($v) || !is_numeric($v)) {
        failValidation('حقل «' . $label . '» مطلوب ويجب أن يكون رقمًا');
    }
    $v = (float)$v;
    if (!is_finite($v) || $v < $min || $v > $max) {
        failValidation('حقل «' . $label . '» خارج النطاق المسموح');
    }
    return round($v, 7);
}

function vBool($b, $keys, $default = null)
{
    $v = inp($b, $keys, null);
    if ($v === null) { return $default; }
    if (is_bool($v)) { return $v; }
    if ($v === 1 || $v === '1' || $v === 'true' || $v === 'نشط') { return true; }
    if ($v === 0 || $v === '0' || $v === 'false' || $v === 'موقوف') { return false; }
    failValidation('قيمة منطقية غير صالحة');
    return $default;
}

function vEnum($b, $keys, $label, $allowed, $required = false, $default = null)
{
    $v = inp($b, $keys, null);
    if ($v === null || $v === '') {
        if ($required) { failValidation('حقل «' . $label . '» مطلوب'); }
        return $default;
    }
    $v = trim((string)$v);
    if (!in_array($v, $allowed, true)) {
        failValidation('قيمة «' . $label . '» غير صالحة');
    }
    return $v;
}

function vDate($b, $keys, $label, $required = false, $default = null)
{
    $v = inp($b, $keys, null);
    if ($v === null || $v === '') {
        if ($required) { failValidation('حقل «' . $label . '» مطلوب'); }
        return $default;
    }
    $v = trim(normDigitsStr((string)$v));
    $dt = DateTime::createFromFormat('Y-m-d', $v);
    if ($dt === false || $dt->format('Y-m-d') !== $v) {
        failValidation('تاريخ «' . $label . '» غير صالح');
    }
    return $v;
}

/** Reject a future operational date (today is Africa/Cairo; the timezone
 *  is set at bootstrap). Shifts and movements must not be dated ahead;
 *  bookings are future-allowed by design and never call this. Existing
 *  future-dated rows are untouched — only new writes are refused. */
function vNotFutureDate($date, $label)
{
    if ($date !== null && $date !== '' && $date > date('Y-m-d')) {
        failValidation('«' . $label . '» لا يمكن أن يكون بعد اليوم ('
            . date('Y-m-d') . ') — راجع التاريخ');
    }
    return $date;
}

function vTime($b, $keys, $label, $required = false, $default = null)
{
    $v = inp($b, $keys, null);
    if ($v === null || $v === '') {
        if ($required) { failValidation('حقل «' . $label . '» مطلوب'); }
        return $default;
    }
    $v = trim((string)$v);
    // Accept what real browsers/locales send: Arabic-Indic digits
    // (١٠:٢٤ م from ar-EG toLocaleTimeString), ص/م or AM/PM markers,
    // single-digit hours, and full datetime values (Y-m-dTH:i[:s] or
    // 'Y-m-d H:i[:s]') — extract and normalise to 24h HH:MM.
    $v = strtr($v, ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4',
                    '٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
                    '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4',
                    '۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9']);
    $ampm = null;
    if (preg_match('/(ص|AM|A\.M\.)\s*$/iu', $v)) { $ampm = 'AM'; }
    if (preg_match('/(م|PM|P\.M\.)\s*$/iu', $v)) { $ampm = 'PM'; }
    $v = trim(preg_replace('/(ص|م|AM|PM|A\.M\.|P\.M\.)\s*$/iu', '', $v));
    if (preg_match('/(T|\s)(\d{1,2}:\d{2}(:\d{2})?)$/', $v, $dm)) {
        $v = $dm[2];
    }
    if (!preg_match('/^(\d{1,2}):([0-5]\d)(:[0-5]\d)?$/', $v, $tm)) {
        failValidation('وقت «' . $label . '» غير صالح');
    }
    $hour = (int)$tm[1];
    if ($ampm === 'PM' && $hour < 12) { $hour += 12; }
    if ($ampm === 'AM' && $hour === 12) { $hour = 0; }
    if ($hour > 23) {
        failValidation('وقت «' . $label . '» غير صالح');
    }
    return sprintf('%02d:%s', $hour, $tm[2]);
}

/** Array of positive int ids from branch_ids / branchIds style fields. */
function vIdList($b, $keys, $label)
{
    $v = inp($b, $keys, null);
    if ($v === null) { return null; }
    if (!is_array($v)) { failValidation('حقل «' . $label . '» غير صالح'); }
    $ids = [];
    foreach ($v as $item) {
        if (is_bool($item) || !is_numeric($item) || (int)$item <= 0) {
            failValidation('حقل «' . $label . '» يحتوي قيمة غير صالحة');
        }
        $ids[(int)$item] = (int)$item;
    }
    return array_values($ids);
}

/* ------------------------------------------------------------------ value shaping */

/** JSON number: int when integral, float otherwise; null stays null. */
function num($v)
{
    if ($v === null || $v === '') { return null; }
    $f = (float)$v;
    return ($f == (int)$f) ? (int)$f : round($f, 2);
}
function num0($v) { $n = num($v); return $n === null ? 0 : $n; }
function sid($v)  { return $v === null ? null : (string)(int)$v; }
function sstr($v) { return $v === null ? '' : (string)$v; }
function dstr($v) { return ($v === null || $v === '') ? null : substr((string)$v, 0, 10); }
function tstr($v) { return ($v === null || $v === '') ? null : substr((string)$v, 0, 5); }

function roleLabel($code, $nameAr = null)
{
    if ($nameAr !== null && trim((string)$nameAr) !== '') { return (string)$nameAr; }
    $map = ['owner' => 'المالك', 'supervisor' => 'مشرف', 'maintenance' => 'صيانة'];
    return isset($map[$code]) ? $map[$code] : (string)$code;
}

function shiftTypeAr($type) { return $type === 'evening' ? 'مسائية' : 'صباحية'; }

/* ------------------------------------------------------------------ auth / RBAC */

function canonicalPermissions()
{
    return [
        'users.manage', 'devices.view', 'devices.manage',
        'branches.view', 'branches.manage', 'cars.view', 'cars.manage',
        'drivers.view', 'drivers.manage', 'shifts.view', 'shifts.open', 'shifts.close',
        'movements.manage', 'bookings.view', 'bookings.manage',
        'fleet.view', 'fleet.ping', 'ratings.view', 'ratings.manage',
        'alerts.view', 'alerts.manage',
        'trip_flags.view', 'trip_flags.manage',
        'custody.view', 'safe.view', 'safe.withdraw',
        'receivables.view', 'receivables.manage', 'settlements.view', 'settlements.manage',
        'maintenance.view', 'maintenance.manage', 'reports.view', 'audit.view',
        'attendance.checkin', 'attendance.view', 'attendance.manage',
        'settings.manage',
    ];
}

/** Permissions that stay bound to the owner role itself: the manager cannot
 *  open them for a non-owner account (they guard user administration, branch
 *  master data, the safe, and global settings). Everything else — including
 *  cars.manage / drivers.manage — can be opened/closed per person. */
function ownerOnlyPermissions()
{
    return ['users.manage', 'branches.manage', 'safe.view', 'safe.withdraw', 'settings.manage'];
}

function permissionGroup($code)
{
    $map = [
        'users.manage' => 'المستخدمون',
        'devices.view' => 'المستخدمون', 'devices.manage' => 'المستخدمون',
        'branches.view' => 'الفروع', 'branches.manage' => 'الفروع',
        'cars.view' => 'السيارات', 'cars.manage' => 'السيارات',
        'drivers.view' => 'السائقون', 'drivers.manage' => 'السائقون',
        'shifts.view' => 'الورديات والحركات', 'shifts.open' => 'الورديات والحركات',
        'shifts.close' => 'الورديات والحركات', 'movements.manage' => 'الورديات والحركات',
        'bookings.view' => 'الحجوزات', 'bookings.manage' => 'الحجوزات',
        'fleet.view' => 'الأسطول', 'fleet.ping' => 'الأسطول',
        'ratings.view' => 'تقييمات العملاء', 'ratings.manage' => 'تقييمات العملاء',
        'alerts.view' => 'الورديات والحركات', 'alerts.manage' => 'الورديات والحركات',
        'trip_flags.view' => 'الورديات والحركات', 'trip_flags.manage' => 'الورديات والحركات',
        'custody.view' => 'العهدة والخزنة', 'safe.view' => 'العهدة والخزنة',
        'safe.withdraw' => 'العهدة والخزنة',
        'receivables.view' => 'المستحقات والتسويات', 'receivables.manage' => 'المستحقات والتسويات',
        'settlements.view' => 'المستحقات والتسويات', 'settlements.manage' => 'المستحقات والتسويات',
        'maintenance.view' => 'الصيانة', 'maintenance.manage' => 'الصيانة',
        'reports.view' => 'التقارير والتدقيق', 'audit.view' => 'التقارير والتدقيق',
        'attendance.checkin' => 'الحضور والانصراف', 'attendance.view' => 'الحضور والانصراف',
        'attendance.manage' => 'الحضور والانصراف',
        'settings.manage' => 'الإعدادات',
    ];
    return isset($map[$code]) ? $map[$code] : 'أخرى';
}

/** All permissions with Arabic labels, in canonical order (owner UI catalog). */
function permissionCatalog()
{
    $labels = [];
    foreach (qAll('SELECT code, name_ar FROM permissions') as $r) {
        $labels[$r['code']] = (string)$r['name_ar'];
    }
    $ownerOnly = ownerOnlyPermissions();
    $catalog = [];
    foreach (canonicalPermissions() as $code) {
        $catalog[] = [
            'code'      => $code,
            'label'     => isset($labels[$code]) ? $labels[$code] : $code,
            'group'     => permissionGroup($code),
            'ownerOnly' => in_array($code, $ownerOnly, true),
        ];
        unset($labels[$code]);
    }
    foreach ($labels as $code => $label) {
        $catalog[] = ['code' => $code, 'label' => $label,
                      'group' => permissionGroup($code),
                      'ownerOnly' => in_array($code, $ownerOnly, true)];
    }
    return $catalog;
}

/** Default permission set per role code: ['owner'=>[...], 'supervisor'=>[...], ...] */
function rolePermissionsMap()
{
    $map = [];
    foreach (qAll('SELECT r.code AS role_code, p.code AS perm_code
                   FROM roles r
                   LEFT JOIN role_permissions rp ON rp.role_id = r.id
                   LEFT JOIN permissions p ON p.id = rp.permission_id
                   ORDER BY r.id') as $r) {
        if (!isset($map[$r['role_code']])) { $map[$r['role_code']] = []; }
        if ($r['perm_code'] !== null) { $map[$r['role_code']][] = $r['perm_code']; }
    }
    if (isset($map['supervisor'])) {
        $map['supervisor'] = array_values(array_diff(
            $map['supervisor'], supervisorRestrictedPermissions()));
    }
    $order = array_flip(canonicalPermissions());
    foreach ($map as $role => $codes) {
        usort($codes, function ($a, $b) use ($order) {
            $ia = isset($order[$a]) ? $order[$a] : 999;
            $ib = isset($order[$b]) ? $order[$b] : 999;
            return $ia <=> $ib;
        });
        $map[$role] = $codes;
    }
    return $map;
}

/** Effective permissions: role_permissions overridden by user_permissions. */
function supervisorRestrictedPermissions()
{
    // Financial/reporting control is owner-level by default for a shift
    // manager: he views branch receivables/settlements/ratings, but does
    // not collect hotel receivables, pay driver settlements, moderate
    // ratings, or open profitability/reports unless the owner grants
    // that exact permission to him personally.
    return ['receivables.manage', 'settlements.manage', 'ratings.manage', 'reports.view'];
}

function effectivePermissions($userId, $roleId, $roleCode = null)
{
    $set = [];
    foreach (qAll('SELECT p.code FROM role_permissions rp
                   JOIN permissions p ON p.id = rp.permission_id
                   WHERE rp.role_id = ?', [$roleId]) as $r) {
        $set[$r['code']] = true;
    }
    $explicitGrants = [];
    foreach (qAll('SELECT p.code, up.granted FROM user_permissions up
                   JOIN permissions p ON p.id = up.permission_id
                   WHERE up.user_id = ?', [$userId]) as $r) {
        if ((int)$r['granted'] === 1) { $set[$r['code']] = true; $explicitGrants[$r['code']] = true; }
        else { unset($set[$r['code']]); }
    }
    if ($roleCode === 'supervisor') {
        foreach (supervisorRestrictedPermissions() as $code) {
            if (empty($explicitGrants[$code])) { unset($set[$code]); }
        }
    }
    $ordered = [];
    foreach (canonicalPermissions() as $code) {
        if (!empty($set[$code])) { $ordered[] = $code; unset($set[$code]); }
    }
    foreach (array_keys($set) as $code) { $ordered[] = $code; }
    return $ordered;
}

function loadUserById($id)
{
    $row = qOne('SELECT u.*, r.code AS role_code, r.name_ar AS role_name_ar
                 FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [$id]);
    if ($row === null) { return null; }
    $branchIds = [];
    foreach (qAll('SELECT branch_id FROM user_branches WHERE user_id = ? ORDER BY branch_id', [$id]) as $r) {
        $branchIds[] = (int)$r['branch_id'];
    }
    $row['branch_ids']  = $branchIds;
    $row['permissions'] = effectivePermissions((int)$row['id'], (int)$row['role_id'], $row['role_code']);
    return $row;
}

function currentUser()
{
    static $cached = false;
    if ($cached !== false) { return $cached; }
    if (empty($_SESSION['user_id'])) { $cached = null; return null; }
    $user = loadUserById((int)$_SESSION['user_id']);
    if ($user === null || (int)$user['is_active'] !== 1) {
        $_SESSION = [];
        $cached = null;
        return null;
    }
    $cached = $user;
    return $user;
}

function requireAuth()
{
    $user = currentUser();
    if ($user === null) { fail(401, 'unauthorized', 'يجب تسجيل الدخول أولًا'); }
    return $user;
}

function hasPerm($user, $code) { return in_array($code, $user['permissions'], true); }

function requirePerm($user, $code)
{
    if (!hasPerm($user, $code)) { failForbidden(); }
}

function isOwner($user)       { return $user['role_code'] === 'owner'; }
function isSupervisor($user)  { return $user['role_code'] === 'supervisor'; }
function isMaintenance($user) { return $user['role_code'] === 'maintenance'; }

function requireOwner($user)
{
    if (!isOwner($user)) { failForbidden('هذا الإجراء متاح للمالك فقط'); }
}

/** Branch scoping for financial/operational data (maintenance has none). */
function canAccessBranch($user, $branchId)
{
    if (isOwner($user)) { return true; }
    return in_array((int)$branchId, $user['branch_ids'], true);
}

function requireBranchAccess($user, $branchId)
{
    if (!canAccessBranch($user, $branchId)) {
        failForbidden('هذا الفرع خارج نطاق صلاحياتك');
    }
}

/** Cars are registered for ALL branches (Ahmed 2026-12-14): the home
 *  branch is information only, never a restriction. Any supervisor
 *  linked to at least one branch may use/see every car. */
function canAccessCar($user, $car)
{
    if (isOwner($user) || isMaintenance($user)) { return true; }
    return !empty($user['branch_ids']);
}

function userPayload($user)
{
    $branchIds = [];
    foreach ($user['branch_ids'] as $bid) { $branchIds[] = (string)$bid; }
    return [
        'id'                 => (string)(int)$user['id'],
        'name'               => (string)$user['name'],
        'username'           => (string)$user['username'],
        'role'               => (string)$user['role_code'],
        'roleLbl'            => roleLabel($user['role_code'], $user['role_name_ar']),
        'branchIds'          => $branchIds,
        'permissions'        => $user['permissions'],
        'mustChangePassword' => (int)$user['must_change_password'] === 1,
    ];
}

function settingsValues()
{
    $vals = ['commission_normal' => 5.0, 'commission_casino' => 10.0,
             'attendance_late_after' => '07:15', 'attendance_early_leave_before' => '19:00',
             'attendance_selfie_required' => '1',
             'shift_close_photos_required' => '1',
             'trip_flag_min_price_egp' => 0.0, 'trip_flag_max_speed_kmh' => 140.0,
             'receivables_aging_alert_days' => 0.0,
             'maintenance_warn_km' => 500.0, 'maintenance_warn_days' => 30.0];
    foreach (qAll("SELECT setting_key, setting_value FROM settings
                   WHERE setting_key IN ('commission_normal', 'commission_casino',
                                         'attendance_late_after', 'attendance_early_leave_before',
                                         'attendance_selfie_required',
                                         'shift_close_photos_required',
                                         'trip_flag_min_price_egp',
                                         'trip_flag_max_speed_kmh',
                                         'receivables_aging_alert_days',
                                         'maintenance_warn_km',
                                         'maintenance_warn_days')") as $r) {
        if ($r['setting_key'] === 'attendance_selfie_required'
            || $r['setting_key'] === 'shift_close_photos_required') {
            $vals[$r['setting_key']] =
                in_array((string)$r['setting_value'], ['1', 'true'], true) ? '1' : '0';
        } elseif (strpos($r['setting_key'], 'attendance_') === 0) {
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$r['setting_value'])) {
                $vals[$r['setting_key']] = (string)$r['setting_value'];
            }
        } elseif (is_numeric($r['setting_value'])) {
            $vals[$r['setting_key']] = (float)$r['setting_value'];
        }
    }
    // 7-7 shifts: legacy 09:00/17:00 defaults become shift-based.
    if ($vals['attendance_late_after'] === '09:00') { $vals['attendance_late_after'] = '07:15'; }
    if ($vals['attendance_early_leave_before'] === '17:00') { $vals['attendance_early_leave_before'] = '19:00'; }
    return $vals;
}

/* ------------------------------------------------------------------ migration 18 (voice notes) */

/** Runtime ensure-schema for migration 18, called once per request
 *  from the central dispatch (authenticated actions only, before any
 *  transaction starts — DDL would implicitly commit). Every statement
 *  is idempotent and individually guarded: a failure is logged and
 *  the request continues (migration-18-voice-notes.sql is the manual
 *  path). Adds the chained-order / free / tourism columns, the split
 *  payment + collection-edit tables, receivables.casino_code (per-line
 *  casino attribution) and drops the one-receivable-per-movement
 *  unique key (split payments create one receivable per line). */
function ensureV18Schema()
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $columns = [
        'trip_type' => "VARCHAR(20) NOT NULL DEFAULT 'paid'",
        'end_state' => 'VARCHAR(20) NULL DEFAULT NULL',
        'parent_movement_id' => 'INT UNSIGNED NULL DEFAULT NULL',
        'carried_from_shift_id' => 'INT UNSIGNED NULL DEFAULT NULL',
        'beneficiary' => 'VARCHAR(255) NULL DEFAULT NULL',
        'daily_value' => 'DECIMAL(12,2) NULL DEFAULT NULL',
        'collection_edited' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ];
    try {
        $existing = [];
        foreach (qAll('SHOW COLUMNS FROM movements') as $r) {
            $existing[(string)$r['Field']] = true;
        }
        foreach ($columns as $name => $definition) {
            if (!isset($existing[$name])) {
                try {
                    q('ALTER TABLE movements ADD COLUMN ' . $name . ' ' . $definition);
                } catch (Throwable $e) {
                    error_log('travitell ensureV18 movements.' . $name . ': ' . $e->getMessage());
                }
            }
        }
    } catch (Throwable $e) {
        error_log('travitell ensureV18 movements columns: ' . $e->getMessage());
    }
    $statements = [
        "CREATE TABLE IF NOT EXISTS movement_payments (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            movement_id INT UNSIGNED NOT NULL,
            method VARCHAR(20) NOT NULL,
            currency VARCHAR(3) NOT NULL DEFAULT 'EGP',
            amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            casino_code VARCHAR(10) NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_movement_payments_movement (movement_id),
            CONSTRAINT fk_movement_payments_movement
                FOREIGN KEY (movement_id) REFERENCES movements (id)
                ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS movement_collection_edits (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            movement_id INT UNSIGNED NOT NULL,
            edited_by INT UNSIGNED NULL DEFAULT NULL,
            reason VARCHAR(500) NOT NULL,
            old_json TEXT NULL,
            new_json TEXT NULL,
            custody_note VARCHAR(500) NULL DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_movement_collection_edits_movement (movement_id),
            CONSTRAINT fk_movement_collection_edits_movement
                FOREIGN KEY (movement_id) REFERENCES movements (id)
                ON UPDATE CASCADE ON DELETE CASCADE,
            CONSTRAINT fk_movement_collection_edits_user
                FOREIGN KEY (edited_by) REFERENCES users (id)
                ON UPDATE CASCADE ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'ALTER TABLE receivables ADD COLUMN IF NOT EXISTS casino_code VARCHAR(10) NULL DEFAULT NULL',
        'ALTER TABLE receivables ADD INDEX IF NOT EXISTS idx_receivables_movement (movement_id)',
        // Migration 19: generic owner-only alerts (collection edits
        // persist here; carried-movement alerts are computed live
        // into the same bootstrap feed, never stored stale).
        "CREATE TABLE IF NOT EXISTS alerts (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            type VARCHAR(50) NOT NULL,
            severity VARCHAR(20) NOT NULL DEFAULT 'normal',
            title VARCHAR(255) NOT NULL DEFAULT '',
            message TEXT NULL,
            movement_id INT UNSIGNED NULL DEFAULT NULL,
            branch_id INT UNSIGNED NULL DEFAULT NULL,
            shift_id INT UNSIGNED NULL DEFAULT NULL,
            created_by INT UNSIGNED NULL DEFAULT NULL,
            details_json TEXT NULL,
            status ENUM('open', 'acknowledged', 'resolved')
                NOT NULL DEFAULT 'open',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_alerts_type_status_created (type, status, created_at),
            KEY idx_alerts_movement (movement_id),
            KEY idx_alerts_branch (branch_id),
            CONSTRAINT fk_alerts_movement
                FOREIGN KEY (movement_id) REFERENCES movements (id)
                ON UPDATE CASCADE ON DELETE SET NULL,
            CONSTRAINT fk_alerts_branch
                FOREIGN KEY (branch_id) REFERENCES branches (id)
                ON UPDATE CASCADE ON DELETE SET NULL,
            CONSTRAINT fk_alerts_shift
                FOREIGN KEY (shift_id) REFERENCES shifts (id)
                ON UPDATE CASCADE ON DELETE SET NULL,
            CONSTRAINT fk_alerts_created_by
                FOREIGN KEY (created_by) REFERENCES users (id)
                ON UPDATE CASCADE ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'ALTER TABLE movements ADD INDEX IF NOT EXISTS idx_movements_car_status (car_id, status)',
        'ALTER TABLE movements ADD INDEX IF NOT EXISTS idx_movements_trip_type_date (trip_type, move_date)',
        'ALTER TABLE movements ADD INDEX IF NOT EXISTS idx_movements_carried (carried_from_shift_id, status)',
    ];
    foreach ($statements as $sql) {
        try { q($sql); } catch (Throwable $e) {
            error_log('travitell ensureV18: ' . $e->getMessage());
        }
    }
    try {
        $unique = qOne("SHOW INDEX FROM receivables WHERE Key_name = 'uq_receivables_movement'");
        if ($unique !== null) {
            q('ALTER TABLE receivables DROP INDEX uq_receivables_movement');
        }
    } catch (Throwable $e) {
        error_log('travitell ensureV18 drop uq_receivables_movement: ' . $e->getMessage());
    }
}

function v18TableExists($table)
{
    static $cache = [];
    if (!isset($cache[$table])) {
        try {
            // SHOW ... LIKE cannot take a placeholder in native
            // prepares; $table is an internal literal, validated here.
            if (!preg_match('/^[a-z_]+$/', $table)) { throw new Exception('bad table'); }
            $cache[$table] = qOne("SHOW TABLES LIKE '" . $table . "'") !== null;
        } catch (Throwable $e) {
            $cache[$table] = false;
        }
    }
    return $cache[$table];
}

function movementColumnExists($column)
{
    static $cache = [];
    if (!isset($cache[$column])) {
        try {
            if (!preg_match('/^[a-z_]+$/', $column)) { throw new Exception('bad column'); }
            $cache[$column] = qOne("SHOW COLUMNS FROM movements LIKE '"
                                   . $column . "'") !== null;
        } catch (Throwable $e) {
            $cache[$column] = false;
        }
    }
    return $cache[$column];
}

/** SQL fragment excluding free/tourism orders from revenue
 *  aggregations (empty before migration 18 columns exist). */
function paidTripClause($alias)
{
    return movementColumnExists('trip_type')
        ? ' AND (' . $alias . ".trip_type IS NULL OR " . $alias . ".trip_type = 'paid')"
        : '';
}

function receivablesCasinoColumnExists()
{
    static $exists = null;
    if ($exists === null) {
        try {
            $exists = qOne("SHOW COLUMNS FROM receivables LIKE 'casino_code'") !== null;
        } catch (Throwable $e) {
            $exists = false;
        }
    }
    return $exists;
}

/** Casino code expression for receivable attribution joins: the
 *  per-line code recorded on the receivable wins over the movement
 *  summary code (split payments may carry several casino lines). */
function recvCasinoExpr()
{
    return receivablesCasinoColumnExists()
        ? 'COALESCE(r.casino_code, m.casino_code)' : 'm.casino_code';
}

function movementTripType($r)
{
    $type = isset($r['trip_type']) ? sstr($r['trip_type']) : '';
    return in_array($type, ['paid', 'free', 'tourism'], true) ? $type : 'paid';
}

/** Hours an OPEN movement has been out (null when closed/cancelled
 *  or the out timestamp is unusable). > 12h is the overdue flag. */
function movementHoursOut($r, $now = null)
{
    if (sstr(isset($r['status']) ? $r['status'] : '') !== 'open') {
        return null;
    }
    $ts = null;
    if (!empty($r['out_at'])) { $ts = strtotime((string)$r['out_at']); }
    if (($ts === null || $ts === false)
        && !empty($r['move_date']) && !empty($r['out_time'])) {
        $ts = strtotime($r['move_date'] . ' ' . $r['out_time']);
    }
    if ($ts === null || $ts === false) { return null; }
    if ($now === null) { $now = time(); }
    return round(max(0, $now - $ts) / 3600, 2);
}

/** Chain position of a movement: root id, 1-based sequence inside its
 *  chain, whether it belongs to a chain at all (has a parent or a
 *  non-cancelled child), and the full chain length. The parent map is
 *  loaded once per request; cycles in legacy data are cut off. */
function chainInfoForMovement($r)
{
    static $parents = null;
    static $children = null;
    $id = isset($r['id']) ? (int)$r['id'] : 0;
    $parentId = isset($r['parent_movement_id'])
        && $r['parent_movement_id'] !== null
        ? (int)$r['parent_movement_id'] : null;
    if ($parents === null) {
        $parents = [];
        $children = [];
        if (movementColumnExists('parent_movement_id')) {
            try {
                foreach (qAll("SELECT id, parent_movement_id FROM movements
                               WHERE status <> 'cancelled'") as $row) {
                    $pid = $row['parent_movement_id'] === null
                        ? null : (int)$row['parent_movement_id'];
                    $parents[(int)$row['id']] = $pid;
                    if ($pid !== null) { $children[$pid][] = (int)$row['id']; }
                }
            } catch (Throwable $e) {
                error_log('travitell chainInfo: ' . $e->getMessage());
                $parents = [];
                $children = [];
            }
        }
    }
    if ($id > 0 && !array_key_exists($id, $parents)) {
        // Just-inserted movement in this request: trust the row given.
        $parents[$id] = $parentId;
        if ($parentId !== null) { $children[$parentId][] = $id; }
    }
    $root = $id;
    $seq = 1;
    $seen = [$id => true];
    $cursor = $id;
    while (isset($parents[$cursor]) && $parents[$cursor] !== null) {
        $next = (int)$parents[$cursor];
        if (isset($seen[$next])) { break; }
        $seen[$next] = true;
        $root = $next;
        $seq++;
        $cursor = $next;
        if ($seq > 1000) { break; }
    }
    // Full chain length: every non-cancelled descendant of the root.
    $length = 0;
    $stack = [$root];
    $counted = [];
    while (!empty($stack)) {
        $cur = array_pop($stack);
        if (isset($counted[$cur])) { continue; }
        $counted[$cur] = true;
        $length++;
        if (isset($children[$cur])) {
            foreach ($children[$cur] as $childId) { $stack[] = $childId; }
        }
        if ($length > 1000) { break; }
    }
    $hasChild = isset($children[$id]) && !empty($children[$id]);
    $effectiveParent = $parentId !== null ? $parentId
        : (isset($parents[$id]) ? $parents[$id] : null);
    return [
        'chainRootId' => $id > 0 ? (string)$root : null,
        'chainSeq'    => $seq,
        'isChained'   => $effectiveParent !== null || $hasChild,
        'chainLength' => max($length, $seq),
    ];
}

/** The pending chain parent for a car: its latest non-cancelled
 *  movement when that movement ended at the customer ('outside') and
 *  no chained child exists yet. A new movement for such a car chains
 *  from it even when the client forgot parent_movement_id, so the
 *  chain (and its km continuity) can never silently break. */
function pendingChainParent($carId)
{
    if (!movementColumnExists('parent_movement_id')
        || !movementColumnExists('end_state')) {
        return null;
    }
    $latest = qOne("SELECT * FROM movements
                    WHERE car_id = ? AND status <> 'cancelled'
                    ORDER BY id DESC LIMIT 1", [(int)$carId]);
    if ($latest === null || $latest['status'] !== 'closed'
        || !isset($latest['end_state']) || $latest['end_state'] !== 'outside') {
        return null;
    }
    $child = qOne("SELECT id FROM movements
                   WHERE parent_movement_id = ? AND status <> 'cancelled'
                   LIMIT 1", [(int)$latest['id']]);
    return $child === null ? $latest : null;
}

/** Collection-edit count per movement, loaded once per request. */
function collectionEditCountForMovement($movementId)
{
    static $counts = null;
    if ($counts === null) {
        $counts = [];
        if (v18TableExists('movement_collection_edits')) {
            try {
                foreach (qAll('SELECT movement_id, COUNT(*) AS edit_count
                               FROM movement_collection_edits
                               GROUP BY movement_id') as $row) {
                    $counts[(int)$row['movement_id']] = (int)$row['edit_count'];
                }
            } catch (Throwable $e) {
                error_log('travitell editCounts: ' . $e->getMessage());
                $counts = [];
            }
        }
    }
    return isset($counts[(int)$movementId]) ? $counts[(int)$movementId] : 0;
}

/** Persist an owner-only alert (alerts table, migration 19). Caller
 *  holds the transaction. Returns the alert id, or null when the
 *  table is unavailable (the audit log still records the event, so a
 *  missing table never blocks the underlying operation). */
function createOwnerAlert($type, $severity, $title, $message, $movementId,
                          $branchId, $shiftId, $createdBy, $details = null)
{
    if (!v18TableExists('alerts')) { return null; }
    try {
        q('INSERT INTO alerts
             (type, severity, title, message, movement_id, branch_id,
              shift_id, created_by, details_json)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
          [$type, $severity, mb_substr($title, 0, 255), $message,
           $movementId === null ? null : (int)$movementId,
           $branchId === null ? null : (int)$branchId,
           $shiftId === null ? null : (int)$shiftId,
           $createdBy === null ? null : (int)$createdBy,
           $details === null ? null
               : json_encode($details, JSON_UNESCAPED_UNICODE)]);
        return (int)db()->lastInsertId();
    } catch (Throwable $e) {
        error_log('travitell createOwnerAlert: ' . $e->getMessage());
        return null;
    }
}

/** Carried open movements: still open after their origin shift closed
 *  (carried_from_shift_id set, or still sitting in a closed shift
 *  waiting for the next one). $scopeIds null = all branches.
 *  Shaped for bootstrap alerts, bootstrap carriedMovements and the
 *  morning report; overdue = out more than 12 hours. */
function carriedOpenMovements($scopeIds = null)
{
    if (!movementColumnExists('carried_from_shift_id')) { return []; }
    $params = [];
    $scope = '';
    if ($scopeIds !== null) {
        if (empty($scopeIds)) { return []; }
        $scope = ' AND s.branch_id IN (' . inPlaceholders($scopeIds) . ')';
        $params = $scopeIds;
    }
    $rows = qAll(
        "SELECT m.*, s.branch_id AS branch_id, s.serial AS shift_serial,
                s.status AS shift_status, s.supervisor_id AS supervisor_id,
                sup.name AS supervisor_name, b.name AS branch_name,
                c.plate AS plate, c.model AS model, d.name AS driver_name
         FROM movements m
         JOIN shifts s ON s.id = m.shift_id
         JOIN branches b ON b.id = s.branch_id
         JOIN cars c ON c.id = m.car_id
         JOIN drivers d ON d.id = m.driver_id
         LEFT JOIN users sup ON sup.id = s.supervisor_id
         WHERE m.status = 'open'
           AND (m.carried_from_shift_id IS NOT NULL OR s.status = 'closed')"
        . $scope . ' ORDER BY m.out_at, m.id', $params);
    $now = time();
    $out = [];
    foreach ($rows as $r) {
        $hoursOut = movementHoursOut($r, $now);
        $overdue = $hoursOut !== null && $hoursOut > 12;
        $chain = chainInfoForMovement($r);
        $out[] = [
            'movementId' => sid($r['id']),
            'shiftId'    => sid($r['shift_id']),
            'shiftSerial' => (int)$r['shift_serial'],
            'shiftStatus' => sstr($r['shift_status']),
            'carriedFromShiftId' => isset($r['carried_from_shift_id'])
                ? sid($r['carried_from_shift_id']) : null,
            'branchId'   => sid($r['branch_id']),
            'branchName' => sstr($r['branch_name']),
            'carId'      => sid($r['car_id']),
            'plate'      => sstr($r['plate']),
            'model'      => sstr($r['model']),
            'driverId'   => sid($r['driver_id']),
            'driverName' => sstr($r['driver_name']),
            'supervisorId' => sid($r['supervisor_id']),
            'supervisorName' => sstr($r['supervisor_name']),
            'date'       => dstr($r['move_date']),
            'outTime'    => tstr($r['out_time']),
            'outAt'      => empty($r['out_at']) ? null : (string)$r['out_at'],
            'from'       => sstr($r['from_place']),
            'to'         => sstr($r['to_place']),
            'lastLocation' => sstr($r['to_place']) !== ''
                ? sstr($r['to_place']) : null,
            'tripType'   => movementTripType($r),
            'chainRootId' => $chain['chainRootId'],
            'chainSeq'   => $chain['chainSeq'],
            'isChained'  => $chain['isChained'],
            'hoursOut'   => $hoursOut === null ? null : num0($hoursOut),
            'overdue'    => $overdue,
            'severity'   => $overdue ? 'high' : 'normal',
        ];
    }
    return $out;
}

/** Bootstrap owner-alert feed: OWNER ONLY (supervisors and maintenance
 *  always receive an empty list, whatever permissions they hold).
 *  Persisted alerts (collection edits, newest first, unresolved) plus
 *  live-computed carried-movement alerts, overdue (>12h) first. */
function ownerAlertsForBootstrap($user)
{
    if (!isOwner($user)) { return []; }
    $alerts = [];
    foreach (carriedOpenMovements(null) as $cm) {
        $alerts[] = [
            'id'         => 'carried-' . $cm['movementId'],
            'type'       => 'carried_movement',
            'severity'   => $cm['severity'],
            'title'      => 'حركة مرحّلة ما تزال مفتوحة — سيارة ' . $cm['plate'],
            'message'    => 'السيارة ' . $cm['plate'] . ' (' . $cm['branchName']
                . ') خارج الفرع منذ ' . num0($cm['hoursOut']) . ' ساعة'
                . ($cm['to'] !== '' ? ' — إلى ' . $cm['to'] : '')
                . ' — السائق ' . $cm['driverName'],
            'movementId' => $cm['movementId'],
            'branchId'   => $cm['branchId'],
            'branchName' => $cm['branchName'],
            'shiftId'    => $cm['shiftId'],
            'carriedFromShiftId' => $cm['carriedFromShiftId'],
            'carId'      => $cm['carId'],
            'plate'      => $cm['plate'],
            'driverId'   => $cm['driverId'],
            'driverName' => $cm['driverName'],
            'hoursOut'   => $cm['hoursOut'],
            'overdue'    => $cm['overdue'],
            'status'     => 'open',
            'createdBy'  => null,
            'createdByName' => '',
            'reason'     => null,
            'old'        => null,
            'new'        => null,
            'createdAt'  => $cm['outAt'],
        ];
    }
    if (v18TableExists('alerts')) {
        try {
            foreach (qAll("SELECT a.*, b.name AS branch_name,
                                  u.name AS created_by_name,
                                  c.plate AS plate, m.car_id AS car_id,
                                  m.driver_id AS driver_id,
                                  d.name AS driver_name
                           FROM alerts a
                           LEFT JOIN branches b ON b.id = a.branch_id
                           LEFT JOIN users u ON u.id = a.created_by
                           LEFT JOIN movements m ON m.id = a.movement_id
                           LEFT JOIN cars c ON c.id = m.car_id
                           LEFT JOIN drivers d ON d.id = m.driver_id
                           WHERE a.status <> 'resolved'
                           ORDER BY a.id DESC LIMIT 100") as $r) {
                $details = isset($r['details_json'])
                    && $r['details_json'] !== null
                    ? json_decode((string)$r['details_json'], true) : null;
                if (!is_array($details)) { $details = []; }
                $alerts[] = [
                    'id'         => sid($r['id']),
                    'type'       => sstr($r['type']),
                    'severity'   => sstr($r['severity']) !== ''
                        ? sstr($r['severity']) : 'normal',
                    'title'      => sstr($r['title']),
                    'message'    => isset($r['message'])
                        && $r['message'] !== null ? sstr($r['message']) : '',
                    'movementId' => isset($r['movement_id'])
                        ? sid($r['movement_id']) : null,
                    'branchId'   => isset($r['branch_id'])
                        ? sid($r['branch_id']) : null,
                    'branchName' => sstr(isset($r['branch_name'])
                        ? $r['branch_name'] : ''),
                    'shiftId'    => isset($r['shift_id'])
                        ? sid($r['shift_id']) : null,
                    'carriedFromShiftId' => null,
                    'carId'      => isset($r['car_id'])
                        ? sid($r['car_id']) : null,
                    'plate'      => sstr(isset($r['plate']) ? $r['plate'] : ''),
                    'driverId'   => isset($r['driver_id'])
                        ? sid($r['driver_id']) : null,
                    'driverName' => sstr(isset($r['driver_name'])
                        ? $r['driver_name'] : ''),
                    'hoursOut'   => null,
                    'overdue'    => false,
                    'status'     => sstr($r['status']),
                    'createdBy'  => isset($r['created_by'])
                        ? sid($r['created_by']) : null,
                    'createdByName' => sstr(isset($r['created_by_name'])
                        ? $r['created_by_name'] : ''),
                    'reason'     => isset($details['reason'])
                        ? sstr($details['reason']) : null,
                    'old'        => isset($details['old'])
                        && is_array($details['old']) ? $details['old'] : null,
                    'new'        => isset($details['new'])
                        && is_array($details['new']) ? $details['new'] : null,
                    'createdAt'  => isset($r['created_at'])
                        ? (string)$r['created_at'] : null,
                ];
            }
        } catch (Throwable $e) {
            error_log('travitell ownerAlerts: ' . $e->getMessage());
        }
    }
    // High severity first, then newest.
    usort($alerts, function ($a, $b) {
        $rank = ['high' => 0, 'normal' => 1, 'low' => 2];
        $ra = isset($rank[$a['severity']]) ? $rank[$a['severity']] : 1;
        $rb = isset($rank[$b['severity']]) ? $rank[$b['severity']] : 1;
        if ($ra !== $rb) { return $ra <=> $rb; }
        return strcmp((string)$b['createdAt'], (string)$a['createdAt']);
    });
    return $alerts;
}

/** Bootstrap collection-edit feed: owner sees all recent edits, a
 *  supervisor only edits he made himself, maintenance none. */
function paymentEditsForBootstrap($user)
{
    if (isMaintenance($user) || !v18TableExists('movement_collection_edits')) {
        return [];
    }
    if (!isOwner($user) && !hasPerm($user, 'shifts.view')
        && !hasPerm($user, 'movements.manage')) {
        return [];
    }
    $where = '';
    $params = [];
    if (!isOwner($user)) {
        $where = ' WHERE e.edited_by = ?';
        $params[] = (int)$user['id'];
    }
    $out = [];
    try {
        foreach (qAll('SELECT e.*, u.name AS edited_by_name,
                              m.shift_id AS shift_id, m.car_id AS car_id,
                              m.driver_id AS driver_id,
                              s.branch_id AS branch_id,
                              b.name AS branch_name, c.plate AS plate,
                              d.name AS driver_name
                       FROM movement_collection_edits e
                       JOIN movements m ON m.id = e.movement_id
                       JOIN shifts s ON s.id = m.shift_id
                       JOIN branches b ON b.id = s.branch_id
                       JOIN cars c ON c.id = m.car_id
                       JOIN drivers d ON d.id = m.driver_id
                       LEFT JOIN users u ON u.id = e.edited_by'
                      . $where . ' ORDER BY e.id DESC LIMIT 100',
                      $params) as $r) {
            $old = isset($r['old_json']) && $r['old_json'] !== null
                ? json_decode((string)$r['old_json'], true) : null;
            $new = isset($r['new_json']) && $r['new_json'] !== null
                ? json_decode((string)$r['new_json'], true) : null;
            $out[] = [
                'id'           => sid($r['id']),
                'movementId'   => sid($r['movement_id']),
                'shiftId'      => sid($r['shift_id']),
                'branchId'     => sid($r['branch_id']),
                'branchName'   => sstr($r['branch_name']),
                'carId'        => sid($r['car_id']),
                'plate'        => sstr($r['plate']),
                'driverId'     => sid($r['driver_id']),
                'driverName'   => sstr($r['driver_name']),
                'editedBy'     => isset($r['edited_by'])
                    ? sid($r['edited_by']) : null,
                'editedByName' => sstr(isset($r['edited_by_name'])
                    ? $r['edited_by_name'] : ''),
                'reason'       => sstr($r['reason']),
                'old'          => is_array($old) ? $old : null,
                'new'          => is_array($new) ? $new : null,
                'custodyNote'  => isset($r['custody_note'])
                    && $r['custody_note'] !== null
                    ? sstr($r['custody_note']) : null,
                'createdAt'    => isset($r['created_at'])
                    ? (string)$r['created_at'] : null,
            ];
        }
    } catch (Throwable $e) {
        error_log('travitell paymentEdits: ' . $e->getMessage());
        return [];
    }
    return $out;
}

/** Branch scope for the monthly free/tourism summaries: owner all,
 *  supervisor linked branches, maintenance none (empty list). */
function summaryScopeIds($user)
{
    if (isOwner($user)) { return null; }
    if (isMaintenance($user)) { return []; }
    // Summaries follow movements: no shifts.view / movements.manage,
    // no free/tourism summary numbers.
    if (!hasPerm($user, 'shifts.view')
        && !hasPerm($user, 'movements.manage')) { return []; }
    return $user['branch_ids'];
}

/** Current-month free orders by beneficiary (count + km). Count is
 *  every non-cancelled free order of the month; km sums closed ones
 *  with a valid odometer pair. Never revenue: price/commission are
 *  forced to 0 at create/close and every money aggregation is
 *  paid-only (paidTripClause / tripType checks). */
function freeSummaryForUser($user)
{
    $month = date('Y-m');
    $summary = ['month' => $month, 'totalCount' => 0, 'openCount' => 0,
                'closedCount' => 0, 'totalKm' => 0, 'byBeneficiary' => []];
    $scopeIds = summaryScopeIds($user);
    if (($scopeIds !== null && empty($scopeIds))
        || !movementColumnExists('trip_type')
        || !movementColumnExists('beneficiary')) {
        return $summary;
    }
    $params = [$month . '-01', date('Y-m-t')];
    $scope = '';
    if ($scopeIds !== null) {
        $scope = ' AND s.branch_id IN (' . inPlaceholders($scopeIds) . ')';
        $params = array_merge($params, $scopeIds);
    }
    $byBeneficiary = [];
    foreach (qAll("SELECT COALESCE(NULLIF(TRIM(m.beneficiary), ''), '—')
                          AS beneficiary,
                          COUNT(*) AS order_count,
                          SUM(m.status = 'open') AS open_count,
                          SUM(m.status = 'closed') AS closed_count,
                          COALESCE(SUM(CASE WHEN m.status = 'closed'
                                            AND m.km_in IS NOT NULL
                                            AND m.km_in >= m.km_out
                                       THEN m.km_in - m.km_out ELSE 0 END), 0)
                              AS km
                   FROM movements m JOIN shifts s ON s.id = m.shift_id
                   WHERE m.trip_type = 'free' AND m.status <> 'cancelled'
                     AND m.move_date BETWEEN ? AND ?" . $scope . "
                   GROUP BY beneficiary
                   ORDER BY order_count DESC, beneficiary", $params) as $r) {
        $entry = [
            'beneficiary' => sstr($r['beneficiary']),
            'count'       => (int)$r['order_count'],
            'openCount'   => (int)$r['open_count'],
            'closedCount' => (int)$r['closed_count'],
            'km'          => num0(round((float)$r['km'], 1)),
        ];
        $byBeneficiary[] = $entry;
        $summary['totalCount'] += $entry['count'];
        $summary['openCount'] += $entry['openCount'];
        $summary['closedCount'] += $entry['closedCount'];
        $summary['totalKm'] = round($summary['totalKm'] + (float)$r['km'], 1);
    }
    $summary['totalKm'] = num0($summary['totalKm']);
    $summary['byBeneficiary'] = $byBeneficiary;
    return $summary;
}

/** Current-month tourism daily orders: total daily value, count, and
 *  per-car / per-driver breakdowns (non-cancelled). daily_value is a
 *  memo value only — tourism price/commission stay 0 and no money
 *  aggregation includes it. */
function tourismSummaryForUser($user)
{
    $month = date('Y-m');
    $summary = ['month' => $month, 'totalValue' => 0, 'count' => 0,
                'openCount' => 0, 'closedCount' => 0,
                'perCar' => [], 'perDriver' => []];
    $scopeIds = summaryScopeIds($user);
    if (($scopeIds !== null && empty($scopeIds))
        || !movementColumnExists('trip_type')
        || !movementColumnExists('daily_value')) {
        return $summary;
    }
    $params = [$month . '-01', date('Y-m-t')];
    $scope = '';
    if ($scopeIds !== null) {
        $scope = ' AND s.branch_id IN (' . inPlaceholders($scopeIds) . ')';
        $params = array_merge($params, $scopeIds);
    }
    $where = " WHERE m.trip_type = 'tourism' AND m.status <> 'cancelled'
                AND m.move_date BETWEEN ? AND ?" . $scope;
    $base = ' FROM movements m JOIN shifts s ON s.id = m.shift_id' . $where;
    $total = qOne('SELECT COUNT(*) AS order_count,'
                  . " SUM(m.status = 'open') AS open_count,"
                  . " SUM(m.status = 'closed') AS closed_count,"
                  . ' COALESCE(SUM(m.daily_value), 0) AS total_value'
                  . $base, $params);
    if ($total !== null) {
        $summary['count'] = (int)$total['order_count'];
        $summary['openCount'] = (int)$total['open_count'];
        $summary['closedCount'] = (int)$total['closed_count'];
        $summary['totalValue'] = num0(round((float)$total['total_value'], 2));
    }
    foreach (qAll('SELECT m.car_id, c.plate, c.model, COUNT(*) AS order_count,'
                  . ' COALESCE(SUM(m.daily_value), 0) AS total_value'
                  . ' FROM movements m JOIN shifts s ON s.id = m.shift_id'
                  . ' JOIN cars c ON c.id = m.car_id' . $where
                  . ' GROUP BY m.car_id, c.plate, c.model'
                  . ' ORDER BY total_value DESC, order_count DESC', $params) as $r) {
        $summary['perCar'][] = [
            'carId'      => sid($r['car_id']),
            'plate'      => sstr($r['plate']),
            'model'      => sstr($r['model']),
            'count'      => (int)$r['order_count'],
            'totalValue' => num0(round((float)$r['total_value'], 2)),
        ];
    }
    foreach (qAll('SELECT m.driver_id, d.name AS driver_name,'
                  . ' COUNT(*) AS order_count,'
                  . ' COALESCE(SUM(m.daily_value), 0) AS total_value'
                  . ' FROM movements m JOIN shifts s ON s.id = m.shift_id'
                  . ' JOIN drivers d ON d.id = m.driver_id' . $where
                  . ' GROUP BY m.driver_id, d.name'
                  . ' ORDER BY total_value DESC, order_count DESC', $params) as $r) {
        $summary['perDriver'][] = [
            'driverId'   => sid($r['driver_id']),
            'driverName' => sstr($r['driver_name']),
            'count'      => (int)$r['order_count'],
            'totalValue' => num0(round((float)$r['total_value'], 2)),
        ];
    }
    return $summary;
}

/** Other non-cancelled tourism orders for the same car + date
 *  (duplicate daily entry warning; allowed, never silently merged). */
function tourismDuplicateIds($carId, $date, $excludeMovementId = null)
{
    if (!movementColumnExists('trip_type')) { return []; }
    $sql = "SELECT id FROM movements
            WHERE car_id = ? AND move_date = ? AND trip_type = 'tourism'
              AND status <> 'cancelled'";
    $params = [(int)$carId, $date];
    if ($excludeMovementId !== null) {
        $sql .= ' AND id <> ?';
        $params[] = (int)$excludeMovementId;
    }
    $ids = [];
    foreach (qAll($sql . ' ORDER BY id', $params) as $r) {
        $ids[] = (string)(int)$r['id'];
    }
    return $ids;
}

function casinoCodesAllowed()
{
    $allowed = ['RHC', 'LCC', 'RCC', 'KQC'];
    foreach (qAll("SELECT code FROM branches WHERE type = 'casino' AND code IS NOT NULL AND code <> ''") as $r) {
        $allowed[] = strtoupper((string)$r['code']);
    }
    return $allowed;
}

/** Validate + normalise split payment lines for a paid movement.
 *  $b may carry payments: [{method, currency, amount, casino_code}];
 *  absent payments fall back to the single legacy pay/currency/casino
 *  triple. Rules: line amounts > 0 and sum to $price (±0.01); only
 *  cash may be USD/EUR (non-cash is EGP only); casino lines need a
 *  valid casino code; a room-rule branch forces EVERY line to
 *  room/EGP (split amounts are kept, methods/currencies/casino codes
 *  are discarded) and the sum must still equal the price. */
/** Legacy hotel-credit (hotel / hotel_credit) is the same as room
 *  charge — normalize it everywhere so old clients/data keep working
 *  and display as «إضافة على الغرفة». */
function normalizePayMethod($m)
{
    $m = sstr($m);
    return ($m === 'hotel' || $m === 'hotel_credit') ? 'room' : $m;
}

function parseMovementPayments($b, $price, $branch, $fallbackPay, $fallbackCurrency, $fallbackCasino)
{
    $price = round((float)$price, 2);
    $roomOnly = isset($branch['pay_rule']) && $branch['pay_rule'] === 'room';
    $raw = inp($b, ['payments', 'paymentLines', 'payment_lines'], null);
    if ($raw === null) {
        if ($roomOnly) {
            return [['method' => 'room', 'currency' => 'EGP',
                     'amount' => $price, 'casino_code' => null]];
        }
        $pay = sstr($fallbackPay) !== '' ? normalizePayMethod($fallbackPay) : 'cash';
        $currency = sstr($fallbackCurrency) !== '' ? sstr($fallbackCurrency) : 'EGP';
        if ($pay !== 'cash') { $currency = 'EGP'; }
        $casino = $fallbackCasino === null || $fallbackCasino === ''
            ? null : strtoupper((string)$fallbackCasino);
        if ($pay === 'casino') {
            if ($casino === null) { failValidation('كود الكازينو مطلوب للدفع عبر الكازينو'); }
            if (!in_array($casino, casinoCodesAllowed(), true)) {
                failValidation('كود الكازينو غير صالح');
            }
        } else {
            $casino = null;
        }
        return [['method' => $pay, 'currency' => $currency,
                 'amount' => $price, 'casino_code' => $casino]];
    }
    if (!is_array($raw) || empty($raw)) {
        failValidation('بنود الدفع غير صالحة — أرسل بند دفع واحداً على الأقل أو احذف الحقل');
    }
    $lines = [];
    $sum = 0.0;
    foreach ($raw as $item) {
        if (!is_array($item)) { failValidation('بند دفع غير صالح'); }
        $method = normalizePayMethod(vEnum($item, ['method', 'pay_method', 'pay'], 'طريقة الدفع',
                        ['cash', 'visa', 'hotel', 'hotel_credit', 'casino', 'room'],
                        !$roomOnly, $roomOnly ? 'room' : null));
        $amount = vNum($item, ['amount', 'value'], 'مبلغ بند الدفع', true, 0, 100000000);
        if ($amount <= 0) { failValidation('مبلغ كل بند دفع يجب أن يكون أكبر من صفر'); }
        $currency = vEnum($item, ['currency'], 'عملة بند الدفع',
                          ['EGP', 'USD', 'EUR'], false, 'EGP');
        $casino = vStr($item, ['casino_code', 'casinoCode', 'casino'],
                       'كود الكازينو', false, 20, '');
        $casino = $casino === '' ? null : strtoupper($casino);
        if ($roomOnly) {
            // Room-charge branch: every split line becomes room/EGP,
            // whatever method/currency/casino code was sent.
            $method = 'room';
            $currency = 'EGP';
            $casino = null;
        } elseif ($method !== 'cash' && $currency !== 'EGP') {
            failValidation('الدفع غير النقدي بالجنيه فقط — العملات الأجنبية نقدي فقط');
        }
        if (!$roomOnly && $method === 'casino') {
            if ($casino === null) { failValidation('كود الكازينو مطلوب لبند دفع الكازينو'); }
            if (!in_array($casino, casinoCodesAllowed(), true)) {
                failValidation('كود الكازينو غير صالح: ' . $casino);
            }
        } elseif (!$roomOnly) {
            $casino = null;
        }
        $lines[] = ['method' => $method, 'currency' => $currency,
                    'amount' => round($amount, 2), 'casino_code' => $casino];
        $sum += $amount;
    }
    if (abs(round($sum, 2) - $price) > 0.01) {
        failValidation('مجموع بنود الدفع (' . num0(round($sum, 2))
            . ') لا يساوي سعر الحركة (' . num0($price) . ')');
    }
    return $lines;
}

/** Summary columns for movements from payment lines: pay_method is
 *  the majority method by amount (the ENUM cannot hold "mixed"),
 *  currency is the single line currency or EGP when mixed, casino_code
 *  the first casino line. Commission: casino portion at the casino
 *  rate, the rest at the normal rate; commission_rate stores the
 *  weighted effective rate so price * rate = commission_amount. */
function movementPaymentsSummary($lines, $price, $settings)
{
    $byMethod = [];
    $currencies = [];
    $casinoCode = null;
    $casinoAmount = 0.0;
    foreach ($lines as $line) {
        $byMethod[$line['method']] = (isset($byMethod[$line['method']])
            ? $byMethod[$line['method']] : 0.0) + (float)$line['amount'];
        $currencies[$line['currency']] = true;
        if ($line['method'] === 'casino') {
            $casinoAmount += (float)$line['amount'];
            if ($casinoCode === null) { $casinoCode = $line['casino_code']; }
        }
    }
    $pay = 'cash';
    $best = -1.0;
    foreach ($lines as $line) {
        if ($byMethod[$line['method']] > $best) {
            $best = $byMethod[$line['method']];
            $pay = $line['method'];
        }
    }
    $currency = count($currencies) === 1 ? array_keys($currencies)[0] : 'EGP';
    $price = round((float)$price, 2);
    $normalAmount = round($price - $casinoAmount, 2);
    $commission = round($normalAmount * (float)$settings['commission_normal'] / 100
        + $casinoAmount * (float)$settings['commission_casino'] / 100, 2);
    $rate = $price > 0 ? round($commission / $price * 100, 2) : 0.0;
    return ['pay' => $pay, 'currency' => $currency, 'casino' => $casinoCode,
            'rate' => $rate, 'commission' => $commission,
            'casinoAmount' => round($casinoAmount, 2)];
}

function shapePaymentLine($line)
{
    return [
        'id'         => isset($line['id']) && $line['id'] !== null ? sid($line['id']) : null,
        'method'     => normalizePayMethod($line['method']),
        'currency'   => sstr($line['currency']) !== '' ? sstr($line['currency']) : 'EGP',
        'amount'     => num0($line['amount']),
        'casinoCode' => isset($line['casino_code']) && $line['casino_code'] !== null
            ? sstr($line['casino_code']) : null,
    ];
}

/** Legacy fallback: a closed paid movement with no payment lines is
 *  one line from its pay_method/price/currency/casino_code. */
function synthesizeLegacyPayments($r)
{
    if (sstr($r['status']) !== 'closed' || movementTripType($r) !== 'paid') {
        return [];
    }
    $pay = normalizePayMethod($r['pay_method']);
    $price = isset($r['price']) && $r['price'] !== null ? (float)$r['price'] : 0.0;
    if ($pay === '' || $price <= 0) { return []; }
    return [shapePaymentLine([
        'id' => null, 'method' => $pay,
        'currency' => sstr($r['currency']) !== '' ? sstr($r['currency']) : 'EGP',
        'amount' => $price,
        'casino_code' => isset($r['casino_code']) ? $r['casino_code'] : null,
    ])];
}

/** Bulk payment lines keyed by movement id (shaped). Empty map when
 *  the table is unavailable — callers fall back to legacy synthesis. */
function paymentsByMovementIds($ids)
{
    $map = [];
    if (empty($ids) || !v18TableExists('movement_payments')) { return $map; }
    try {
        foreach (qAll('SELECT * FROM movement_payments WHERE movement_id IN ('
                      . inPlaceholders($ids) . ') ORDER BY id', $ids) as $r) {
            $map[(int)$r['movement_id']][] = shapePaymentLine($r);
        }
    } catch (Throwable $e) {
        error_log('travitell paymentsByMovementIds: ' . $e->getMessage());
        return [];
    }
    return $map;
}

/** Bulk collection-edit history keyed by movement id (shaped, with
 *  decoded old/new snapshots). Visibility is decided by the caller. */
function collectionEditsByMovementIds($ids)
{
    $map = [];
    if (empty($ids) || !v18TableExists('movement_collection_edits')) { return $map; }
    try {
        foreach (qAll('SELECT e.*, u.name AS edited_by_name
                       FROM movement_collection_edits e
                       LEFT JOIN users u ON u.id = e.edited_by
                       WHERE e.movement_id IN (' . inPlaceholders($ids) . ')
                       ORDER BY e.id', $ids) as $r) {
            $old = isset($r['old_json']) && $r['old_json'] !== null
                ? json_decode((string)$r['old_json'], true) : null;
            $new = isset($r['new_json']) && $r['new_json'] !== null
                ? json_decode((string)$r['new_json'], true) : null;
            $map[(int)$r['movement_id']][] = [
                'id'           => sid($r['id']),
                'editedBy'     => isset($r['edited_by']) ? sid($r['edited_by']) : null,
                'editedByName' => sstr(isset($r['edited_by_name']) ? $r['edited_by_name'] : ''),
                'reason'       => sstr($r['reason']),
                'old'          => is_array($old) ? $old : null,
                'new'          => is_array($new) ? $new : null,
                'custodyNote'  => isset($r['custody_note']) && $r['custody_note'] !== null
                    ? sstr($r['custody_note']) : null,
                'createdAt'    => isset($r['created_at']) ? (string)$r['created_at'] : null,
            ];
        }
    } catch (Throwable $e) {
        error_log('travitell collectionEditsByMovementIds: ' . $e->getMessage());
        return [];
    }
    return $map;
}

/** Replace a movement's payment lines. Caller holds the transaction. */
function storeMovementPaymentLines($movementId, $lines)
{
    q('DELETE FROM movement_payments WHERE movement_id = ?', [(int)$movementId]);
    foreach ($lines as $line) {
        q('INSERT INTO movement_payments (movement_id, method, currency, amount, casino_code)
           VALUES (?, ?, ?, ?, ?)',
          [(int)$movementId, $line['method'], $line['currency'],
           round((float)$line['amount'], 2), $line['casino_code']]);
    }
}

/** One receivable per casino/room payment line, at the line
 *  amount. Caller holds the transaction. Returns receivable ids. */
function createReceivablesForPaymentLines($movementId, $branch, $branchId, $lines, $receipt, $to, $moveDate)
{
    $ids = [];
    $hasCasinoCol = receivablesCasinoColumnExists();
    foreach ($lines as $line) {
        if (!in_array($line['method'], ['casino', 'room'], true)) { continue; }
        if ($line['method'] === 'casino') { $party = 'كازينو ' . $line['casino_code']; }
        else { $party = (string)$branch['name']; }
        $party = mb_substr($party, 0, 150);
        $label = mb_substr('حركة ' . ($receipt !== '' ? $receipt : '#' . (int)$movementId)
            . ' — ' . $to, 0, 255);
        if ($hasCasinoCol) {
            q("INSERT INTO receivables (movement_id, branch_id, party, party_type, amount, receivable_date, label, status, casino_code)
               VALUES (?, ?, ?, ?, ?, ?, ?, 'open', ?)",
              [(int)$movementId, (int)$branchId, $party, $line['method'],
               round((float)$line['amount'], 2), $moveDate, $label,
               $line['method'] === 'casino' ? $line['casino_code'] : null]);
        } else {
            q("INSERT INTO receivables (movement_id, branch_id, party, party_type, amount, receivable_date, label, status)
               VALUES (?, ?, ?, ?, ?, ?, ?, 'open')",
              [(int)$movementId, (int)$branchId, $party, $line['method'],
               round((float)$line['amount'], 2), $moveDate, $label]);
        }
        $ids[] = (int)db()->lastInsertId();
    }
    return $ids;
}

/** Cash totals per currency from shaped or raw payment lines. */
function cashByCurrencyFromLines($lines)
{
    $cash = ['EGP' => 0.0, 'USD' => 0.0, 'EUR' => 0.0];
    foreach ($lines as $line) {
        $method = isset($line['method']) ? $line['method'] : '';
        $currency = isset($line['currency']) ? $line['currency'] : 'EGP';
        if ($method === 'cash' && isset($cash[$currency])) {
            $cash[$currency] += (float)$line['amount'];
        }
    }
    foreach ($cash as $k => $v) { $cash[$k] = round($v, 2); }
    return $cash;
}

function getBranch($id)
{
    $row = qOne('SELECT * FROM branches WHERE id = ?', [(int)$id]);
    if ($row === null) { failNotFound('الفرع غير موجود'); }
    return $row;
}
function getCar($id)
{
    $row = qOne('SELECT * FROM cars WHERE id = ?', [(int)$id]);
    if ($row === null) { failNotFound('السيارة غير موجودة'); }
    return $row;
}
function getDriver($id)
{
    $row = qOne('SELECT * FROM drivers WHERE id = ?', [(int)$id]);
    if ($row === null) { failNotFound('السائق غير موجود'); }
    return $row;
}
function getShift($id, $forUpdate = false)
{
    $row = qOne('SELECT * FROM shifts WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [(int)$id]);
    if ($row === null) { failNotFound('الوردية غير موجودة'); }
    return $row;
}

/** Caller may operate on a shift: owner, or the shift's own supervisor. */
function requireShiftOperator($user, $shift)
{
    if (isOwner($user)) { return; }
    if (isSupervisor($user) && (int)$shift['supervisor_id'] === (int)$user['id']) { return; }
    failForbidden('هذه الوردية ليست ورديتك');
}

function inPlaceholders($ids)
{
    return implode(',', array_fill(0, count($ids), '?'));
}

/* ------------------------------------------------------------------ row shaping */

function shapeMovement($r, $withBranch = false, $includeTripFlags = false,
                       $user = null, $paymentsMap = null, $editsMap = null)
{
    $outTs = null;
    if (!empty($r['out_at'])) {
        $ts = strtotime((string)$r['out_at']);
        if ($ts !== false) { $outTs = $ts * 1000; }
    } elseif (!empty($r['move_date']) && !empty($r['out_time'])) {
        $ts = strtotime($r['move_date'] . ' ' . $r['out_time']);
        if ($ts !== false) { $outTs = $ts * 1000; }
    }
    $expectedTs = null;
    if (!empty($r['expected_return_at'])) {
        $ets = strtotime((string)$r['expected_return_at']);
        if ($ets !== false) { $expectedTs = $ets * 1000; }
    }
    $m = [
        'id'           => sid($r['id']),
        'shiftId'      => sid($r['shift_id']),
        'bookingId'    => isset($r['booking_id']) ? sid($r['booking_id']) : null,
        'carId'        => sid($r['car_id']),
        'driverId'     => sid($r['driver_id']),
        'date'         => dstr($r['move_date']),
        'outTime'      => tstr($r['out_time']),
        'inTime'       => tstr($r['in_time']),
        'outTs'        => $outTs,
        'expectedReturnAt' => empty($r['expected_return_at']) ? null : (string)$r['expected_return_at'],
        'expectedReturnTs' => $expectedTs,
        'kmOut'        => num0($r['km_out']),
        'kmIn'         => num($r['km_in']),
        'from'         => sstr($r['from_place']),
        'to'           => sstr($r['to_place']),
        'price'        => num0($r['price']),
        'estimatedKm'  => isset($r['estimated_km']) ? num($r['estimated_km']) : null,
        'estimatedDurationMinutes' => isset($r['estimated_duration_minutes'])
            && $r['estimated_duration_minutes'] !== null
            ? (int)$r['estimated_duration_minutes'] : null,
        'currency'     => sstr($r['currency']) !== '' ? sstr($r['currency']) : 'EGP',
        'pay'          => normalizePayMethod($r['pay_method']),
        'casino'       => sstr($r['casino_code']),
        'client'       => sstr($r['client_ref']),
        'receipt'      => sstr($r['receipt_no']),
        'notes'        => sstr($r['notes']),
        'status'       => sstr($r['status']),
        'cancelReason' => sstr($r['cancel_reason']),
        'tripType'     => movementTripType($r),
        'endState'     => isset($r['end_state']) && $r['end_state'] !== null
            ? sstr($r['end_state']) : null,
        'parentMovementId' => isset($r['parent_movement_id'])
            ? sid($r['parent_movement_id']) : null,
        'carriedFromShiftId' => isset($r['carried_from_shift_id'])
            ? sid($r['carried_from_shift_id']) : null,
        'beneficiary'  => isset($r['beneficiary']) && $r['beneficiary'] !== null
            ? sstr($r['beneficiary']) : null,
        'dailyValue'   => isset($r['daily_value']) ? num($r['daily_value']) : null,
        'collectionEdited' => isset($r['collection_edited'])
            && (int)$r['collection_edited'] === 1,
        'commissionRate' => isset($r['commission_rate']) ? num($r['commission_rate']) : null,
        'commissionAmount' => isset($r['commission_amount']) ? num($r['commission_amount']) : null,
    ];
    // Chain + carry-over + collection-edit summary (migration 19).
    $chain = chainInfoForMovement($r);
    $endedOutside = isset($r['end_state']) && $r['end_state'] === 'outside';
    $hoursOut = movementHoursOut($r);
    $editCount = $editsMap !== null
        ? (isset($editsMap[(int)$r['id']]) ? count($editsMap[(int)$r['id']]) : 0)
        : collectionEditCountForMovement((int)$r['id']);
    $m['chainRootId'] = $chain['chainRootId'];
    $m['chainSeq'] = $chain['chainSeq'];
    $m['chainLength'] = $chain['chainLength'];
    $m['isChained'] = $chain['isChained'];
    $m['endedOutside'] = $endedOutside;
    $m['lastLocation'] = ($endedOutside || $m['status'] === 'open')
        && sstr($r['to_place']) !== '' ? sstr($r['to_place']) : null;
    $m['isCarried'] = $m['carriedFromShiftId'] !== null;
    $m['hoursOut'] = $hoursOut === null ? null : num0($hoursOut);
    $m['overdue'] = $hoursOut !== null && $hoursOut > 12;
    $m['editCount'] = $editCount;
    $m['collectionEdited'] = $m['collectionEdited'] || $editCount > 0;
    // Split payment lines (bulk map when the caller preloaded them;
    // legacy closed movements synthesize one line from pay/price).
    if ($paymentsMap !== null) {
        $m['payments'] = isset($paymentsMap[(int)$r['id']])
            ? $paymentsMap[(int)$r['id']] : synthesizeLegacyPayments($r);
    } else {
        $single = paymentsByMovementIds([(int)$r['id']]);
        $m['payments'] = isset($single[(int)$r['id']])
            ? $single[(int)$r['id']] : synthesizeLegacyPayments($r);
    }
    // Collection-edit history: owner, or the supervisor of the
    // movement's shift (shift_supervisor_id joined by the caller).
    $canSeeEdits = $user !== null && (isOwner($user)
        || (isset($r['shift_supervisor_id'])
            && (int)$r['shift_supervisor_id'] === (int)$user['id']));
    if (!$canSeeEdits) {
        $m['collectionEdits'] = [];
    } elseif ($editsMap !== null) {
        $m['collectionEdits'] = isset($editsMap[(int)$r['id']])
            ? $editsMap[(int)$r['id']] : [];
    } else {
        $singleEdits = collectionEditsByMovementIds([(int)$r['id']]);
        $m['collectionEdits'] = isset($singleEdits[(int)$r['id']])
            ? $singleEdits[(int)$r['id']] : [];
    }
    $m['kmGap'] = null;
    if (isset($r['gap_diff_km']) && $r['gap_diff_km'] !== null) {
        $m['kmGap'] = [
            'alertId'    => sid($r['gap_alert_id']),
            'expectedKm' => num0($r['gap_expected_km']),
            'actualKm'   => num0($r['gap_actual_km']),
            'diffKm'     => num0($r['gap_diff_km']),
            'reason'     => sstr($r['gap_reason']),
            'status'     => sstr($r['gap_status']),
        ];
    }
    // Suspicious-trip badge summary: only for callers holding
    // trip_flags.view, so the flag never tips off the movement's creator.
    $m['tripFlags'] = null;
    if ($includeTripFlags && isset($r['trip_flag_count'])
        && $r['trip_flag_count'] !== null && (int)$r['trip_flag_count'] > 0) {
        $m['tripFlags'] = [
            'count'     => (int)$r['trip_flag_count'],
            'openCount' => (int)$r['trip_flag_open_count'],
        ];
    }
    if ($withBranch) {
        $m['branchId'] = isset($r['branch_id']) ? sid($r['branch_id']) : null;
    }
    // Feature 15: active client tracking link metadata (never the token;
    // only its hash is stored). Present when the caller joined it.
    $m['trackingLink'] = shapeTrackingLinkMeta($r);
    // Feature 16: active rating link metadata + submitted rating summary
    // (never the token; only its hash is stored).
    $m['ratingLink'] = shapeRatingLinkMeta($r);
    $m['tripRating'] = shapeTripRatingSummary($r);
    if ($m['trackingLink'] !== null && $m['status'] === 'closed'
        && !empty($r['updated_at'])
        && strtotime((string)$r['updated_at']) + 2 * 3600 < time()) {
        // Public view stops 2 hours after the trip closed.
        $m['trackingLink'] = null;
    }
    return $m;
}

function shapeAuditRows($user, $limit = 300)
{
    if (isMaintenance($user)) { return []; }
    if (!isOwner($user) && !hasPerm($user, 'audit.view')) { return []; }
    $sql = 'SELECT a.created_at, a.action, u.name AS user_name, r.code AS role_code, r.name_ar AS role_name_ar
            FROM audit_log a
            LEFT JOIN users u ON u.id = a.user_id
            LEFT JOIN roles r ON r.id = u.role_id';
    $params = [];
    if (!isOwner($user)) {
        // Supervisor: own actions + custody handovers addressed to them
        // (marker written into details at shift close; see header note).
        $sql .= ' WHERE a.user_id = ? OR a.details LIKE ?';
        $params[] = (int)$user['id'];
        $params[] = '%receiver_id:' . (int)$user['id'] . ';%';
    }
    $sql .= ' ORDER BY a.id DESC LIMIT ' . (int)$limit;
    $rows = [];
    foreach (qAll($sql, $params) as $r) {
        $rows[] = [
            'ts'     => sstr($r['created_at']),
            'user'   => sstr($r['user_name']),
            'role'   => $r['role_code'] === null ? '' : roleLabel($r['role_code'], $r['role_name_ar']),
            'action' => sstr($r['action']),
        ];
    }
    return $rows;
}


/* ------------------------------------------------------------------ predictive maintenance (feature 13) */

/** Predictive maintenance by km (Feature 13).
 *  Oil / periodic service stays on the existing cars.service_every
 *  (every X km) + cars.last_service_km fields. Custom items (brakes,
 *  tires, battery, ...) live in maintenance_schedules with interval_km
 *  and/or interval_days plus the last_done_km / last_done_date baseline
 *  they were actually done at. License + insurance expiry dates live on
 *  cars.license_exp / cars.insurance_exp (NULL until staff enter the
 *  real dates — never invented).
 *  Due status is computed HERE, server-side, from the car odometer
 *  (cars.odometer, advanced by the last movement km_in when a movement
 *  closes) and today's date:
 *    overdue   remaining km <= 0, or remaining days <= 0 (due today
 *              counts as due for a maintenance item) -> red alert
 *    due_soon  0 < remaining <= warning window (settings
 *              maintenance_warn_km default 500 / maintenance_warn_days
 *              default 30; 0 = no early warning for that dimension)
 *              -> amber alert
 *    ok        beyond the warning window
 *    unknown   an interval is set but its last-done baseline is missing
 *              (or no interval at all): shown honestly, never alerted
 *              and never guessed.
 *  When both km and days apply, the worse dimension wins. Recording
 *  maintenance linked to a schedule resets its baseline to the record's
 *  km/date; a periodic/oil record resets cars.last_service_km.
 *  RBAC: maintenance.view reads (supervisor branch-scoped, owner and
 *  maintenance role all cars), maintenance.manage writes (owner +
 *  maintenance role by default; supervisor default is view-only, the
 *  owner may still open manage per person). Default items are seeded
 *  only when the OWNER explicitly adds them for a car
 *  (maintenance.schedule_seed_defaults), with no fake last-done dates. */
function maintenanceDueStatus($intervalKm, $intervalDays, $lastDoneKm,
                              $lastDoneDate, $odometer, $settings,
                              $today = null)
{
    if ($today === null) { $today = date('Y-m-d'); }
    $warnKm = (float)$settings['maintenance_warn_km'];
    $warnDays = (float)$settings['maintenance_warn_days'];
    $dueKm = null;
    $remainingKm = null;
    $kmStatus = null;
    if ($intervalKm !== null && (float)$intervalKm > 0) {
        if ($lastDoneKm === null) {
            $kmStatus = 'unknown';
        } else {
            $dueKm = round((float)$lastDoneKm + (float)$intervalKm, 1);
            $remainingKm = round($dueKm - (float)$odometer, 1);
            if ($remainingKm <= 0) { $kmStatus = 'overdue'; }
            elseif ($warnKm > 0 && $remainingKm <= $warnKm) {
                $kmStatus = 'due_soon';
            } else { $kmStatus = 'ok'; }
        }
    }
    $dueDate = null;
    $remainingDays = null;
    $dayStatus = null;
    if ($intervalDays !== null && (int)$intervalDays > 0) {
        if ($lastDoneDate === null || $lastDoneDate === '') {
            $dayStatus = 'unknown';
        } else {
            $dueTs = strtotime($lastDoneDate . ' +' . (int)$intervalDays . ' days');
            $dueDate = date('Y-m-d', $dueTs);
            $remainingDays = (int)round(
                (strtotime($dueDate) - strtotime($today)) / 86400);
            if ($remainingDays <= 0) { $dayStatus = 'overdue'; }
            elseif ($warnDays > 0 && $remainingDays <= $warnDays) {
                $dayStatus = 'due_soon';
            } else { $dayStatus = 'ok'; }
        }
    }
    $rank = ['unknown' => 0, 'ok' => 1, 'due_soon' => 2, 'overdue' => 3];
    $status = 'unknown';
    foreach ([$kmStatus, $dayStatus] as $dim) {
        if ($dim !== null && $rank[$dim] > $rank[$status]) { $status = $dim; }
    }
    // A known-ok dimension beats an unknown other dimension only when
    // nothing is due; unknown alone stays unknown (no fake reassurance
    // is claimed beyond the dimension that has a baseline).
    return [
        'status'        => $status,
        'dueKm'         => $dueKm === null ? null : num0($dueKm),
        'remainingKm'   => $remainingKm === null ? null : num0($remainingKm),
        'dueDate'       => $dueDate,
        'remainingDays' => $remainingDays,
    ];
}

/** License/insurance expiry status: expiring today is still valid today
 *  (due_soon), yesterday or earlier is overdue. NULL date = unknown. */
function maintenanceExpiryStatus($expDate, $settings, $today = null)
{
    if ($today === null) { $today = date('Y-m-d'); }
    if ($expDate === null || $expDate === '') {
        return ['status' => 'unknown', 'expDate' => null,
                'remainingDays' => null];
    }
    $remainingDays = (int)round(
        (strtotime($expDate) - strtotime($today)) / 86400);
    $warnDays = (float)$settings['maintenance_warn_days'];
    if ($remainingDays < 0) { $status = 'overdue'; }
    elseif ($warnDays > 0 && $remainingDays <= $warnDays) {
        $status = 'due_soon';
    } else { $status = 'ok'; }
    return ['status' => $status, 'expDate' => dstr($expDate),
            'remainingDays' => $remainingDays];
}

/** Oil/periodic-service due status from the existing car fields. */
function maintenanceOilStatus($car, $settings)
{
    $every = (float)$car['service_every'];
    if ($every <= 0) {
        return ['status' => 'unknown', 'dueKm' => null,
                'remainingKm' => null, 'dueDate' => null,
                'remainingDays' => null];
    }
    return maintenanceDueStatus($every, null,
        (float)$car['last_service_km'], null,
        (float)$car['odometer'], $settings);
}

function shapeMaintenanceSchedule($r, $settings)
{
    $due = maintenanceDueStatus(
        $r['interval_km'] === null ? null : (float)$r['interval_km'],
        $r['interval_days'] === null ? null : (int)$r['interval_days'],
        $r['last_done_km'] === null ? null : (float)$r['last_done_km'],
        dstr($r['last_done_date']),
        (float)$r['car_odometer'], $settings);
    return [
        'id'            => sid($r['id']),
        'carId'         => sid($r['car_id']),
        'plate'         => sstr($r['car_plate']),
        'model'         => sstr($r['car_model']),
        'branchId'      => sid($r['car_branch_id']),
        'branchName'    => sstr($r['branch_name']),
        'odometer'      => num0($r['car_odometer']),
        'itemName'      => sstr($r['item_name']),
        'intervalKm'    => $r['interval_km'] === null
            ? null : num0($r['interval_km']),
        'intervalDays'  => $r['interval_days'] === null
            ? null : (int)$r['interval_days'],
        'lastDoneKm'    => $r['last_done_km'] === null
            ? null : num0($r['last_done_km']),
        'lastDoneDate'  => dstr($r['last_done_date']),
        'notes'         => sstr($r['notes']),
        'status'        => $due['status'],
        'dueKm'         => $due['dueKm'],
        'remainingKm'   => $due['remainingKm'],
        'dueDate'       => $due['dueDate'],
        'remainingDays' => $due['remainingDays'],
    ];
}

/** Active schedules the caller may see: maintenance.view required;
 *  supervisor branch-scoped, owner/maintenance all cars. Inactive cars
 *  are excluded (their schedules stop alerting). */
function maintenanceSchedulesForUser($user, $settings)
{
    if (!hasPerm($user, 'maintenance.view')) { return []; }
    $sql = 'SELECT ms.*, c.plate AS car_plate, c.model AS car_model,
                   c.branch_id AS car_branch_id, c.odometer AS car_odometer,
                   b.name AS branch_name
            FROM maintenance_schedules ms
            JOIN cars c ON c.id = ms.car_id
            JOIN branches b ON b.id = c.branch_id
            WHERE ms.is_active = 1 AND c.is_active = 1';
    $params = [];
    if (!isOwner($user) && !isMaintenance($user)) {
        if (empty($user['branch_ids'])) { return []; }
        $sql .= ' AND c.branch_id IN ('
            . inPlaceholders($user['branch_ids']) . ')';
        $params = $user['branch_ids'];
    }
    $sql .= ' ORDER BY c.branch_id, c.plate, ms.item_name, ms.id';
    $rows = [];
    foreach (qAll($sql, $params) as $r) {
        $rows[] = shapeMaintenanceSchedule($r, $settings);
    }
    return $rows;
}

/** Every predictive-maintenance alert item for the caller (oil +
 *  schedules + license/insurance expiry), overdue/due_soon only, for
 *  the morning report count. Caller must already hold maintenance.view
 *  and pass the branch scope (null = all branches). */
function maintenanceAlertItems($scopeIds, $settings)
{
    $params = [];
    $scope = '';
    if ($scopeIds !== null) {
        if (empty($scopeIds)) { return []; }
        $scope = ' AND c.branch_id IN (' . inPlaceholders($scopeIds) . ')';
        $params = $scopeIds;
    }
    $items = [];
    foreach (qAll('SELECT c.*, b.name AS branch_name FROM cars c
                   JOIN branches b ON b.id = c.branch_id
                   WHERE c.is_active = 1' . $scope
                  . ' ORDER BY c.branch_id, c.plate', $params) as $car) {
        $oil = maintenanceOilStatus($car, $settings);
        if ($oil['status'] === 'overdue' || $oil['status'] === 'due_soon') {
            $items[] = ['kind' => 'oil', 'carId' => sid($car['id']),
                        'plate' => sstr($car['plate']),
                        'branchName' => sstr($car['branch_name']),
                        'itemName' => 'تغيير زيت / صيانة دورية',
                        'status' => $oil['status'],
                        'remainingKm' => $oil['remainingKm'],
                        'remainingDays' => null];
        }
        foreach ([['license', 'انتهاء الترخيص', $car['license_exp']],
                  ['insurance', 'انتهاء التأمين',
                   isset($car['insurance_exp']) ? $car['insurance_exp'] : null]]
                 as $exp) {
            $st = maintenanceExpiryStatus($exp[2], $settings);
            if ($st['status'] === 'overdue' || $st['status'] === 'due_soon') {
                $items[] = ['kind' => $exp[0], 'carId' => sid($car['id']),
                            'plate' => sstr($car['plate']),
                            'branchName' => sstr($car['branch_name']),
                            'itemName' => $exp[1],
                            'status' => $st['status'],
                            'remainingKm' => null,
                            'remainingDays' => $st['remainingDays']];
            }
        }
    }
    foreach (qAll('SELECT ms.*, c.plate AS car_plate, c.model AS car_model,
                          c.branch_id AS car_branch_id,
                          c.odometer AS car_odometer,
                          b.name AS branch_name
                   FROM maintenance_schedules ms
                   JOIN cars c ON c.id = ms.car_id
                   JOIN branches b ON b.id = c.branch_id
                   WHERE ms.is_active = 1 AND c.is_active = 1' . $scope
                  . ' ORDER BY c.branch_id, c.plate, ms.item_name',
                  $params) as $r) {
        $shaped = shapeMaintenanceSchedule($r, $settings);
        if ($shaped['status'] === 'overdue'
            || $shaped['status'] === 'due_soon') {
            $items[] = ['kind' => 'schedule', 'carId' => $shaped['carId'],
                        'plate' => $shaped['plate'],
                        'branchName' => $shaped['branchName'],
                        'itemName' => $shaped['itemName'],
                        'status' => $shaped['status'],
                        'remainingKm' => $shaped['remainingKm'],
                        'remainingDays' => $shaped['remainingDays']];
        }
    }
    return $items;
}

/* ------------------------------------------------------------------ bootstrap */

function actionBootstrap($user)
{
    $owner = isOwner($user);
    $maint = isMaintenance($user);
    $myBranches = $user['branch_ids']; // supervisor scope; owner/maintenance see all branches+cars
    $settings = settingsValues();
    // Section gating by view permission (owner unaffected; supervisor
    // defaults carry shifts/cars/drivers/audit/settlements view, so the
    // normal supervisor UI is unchanged). Branches stay for every
    // logged-in user; maintenance stripping below still applies on top.
    // There is no movements.view permission: movements/expenses follow
    // shifts.view, and movements.manage holders keep their work surface.
    $canShifts = $owner || hasPerm($user, 'shifts.view')
        || hasPerm($user, 'movements.manage');
    $canCars = $owner || hasPerm($user, 'cars.view');
    $canDrivers = $owner || hasPerm($user, 'drivers.view');

    /* branches */
    $branches = [];
    $branchRows = ($owner || $maint)
        ? qAll('SELECT * FROM branches ORDER BY id')
        : (empty($myBranches) ? [] : qAll(
            'SELECT * FROM branches WHERE id IN (' . inPlaceholders($myBranches) . ') ORDER BY id',
            $myBranches));
    $branchName = [];
    foreach ($branchRows as $r) {
        $branchName[(int)$r['id']] = (string)$r['name'];
        $branches[] = [
            'id'         => sid($r['id']),
            'name'       => (string)$r['name'],
            'type'       => sstr($r['type']),
            'code'       => sstr($r['code']),
            'supervisor' => '—',
            'target'     => num0($r['daily_target']),
            'payRule'    => sstr($r['pay_rule']) !== '' ? sstr($r['pay_rule']) : 'all',
            'receivablesAlertThreshold' => isset($r['receivables_alert_threshold_egp'])
                ? num0($r['receivables_alert_threshold_egp']) : 0,
            'latitude'   => isset($r['latitude']) && $r['latitude'] !== null ? (float)$r['latitude'] : null,
            'longitude'  => isset($r['longitude']) && $r['longitude'] !== null ? (float)$r['longitude'] : null,
            'geofenceRadiusM' => isset($r['geofence_radius_m']) && $r['geofence_radius_m'] !== null
                ? (int)$r['geofence_radius_m'] : null,
        ];
    }
    if (!$owner && !$maint) {
        // Names of every branch are still needed to label e.g. room receivables
        // is not required (scoped), so nothing extra is exposed here.
    }

    /* cars (no revenue/financial fields, safe for maintenance) */
    $cars = [];
    // Cars belong to every branch: every viewer with cars.view sees all.
    $carRows = !$canCars ? [] : qAll('SELECT * FROM cars ORDER BY id');
    // Live car state (migration 19): one open movement per car is
    // enforced at create/convert; a car whose latest movement ended
    // at the customer is still out until the chained order returns.
    $carState = [];
    $bootstrapCarIds = [];
    foreach ($carRows as $r) { $bootstrapCarIds[] = (int)$r['id']; }
    if (!empty($bootstrapCarIds)) {
        try {
            $latestByCar = [];
            $openByCar = [];
            foreach (qAll("SELECT id, car_id, status, end_state, to_place,
                                  parent_movement_id
                           FROM movements
                           WHERE car_id IN (" . inPlaceholders($bootstrapCarIds) . ")
                             AND status <> 'cancelled'
                           ORDER BY id DESC", $bootstrapCarIds) as $mr) {
                $cid = (int)$mr['car_id'];
                if (!isset($latestByCar[$cid])) { $latestByCar[$cid] = $mr; }
                if ($mr['status'] === 'open' && !isset($openByCar[$cid])) {
                    $openByCar[$cid] = $mr;
                }
            }
            foreach ($bootstrapCarIds as $cid) {
                $open = isset($openByCar[$cid]) ? $openByCar[$cid] : null;
                $latest = isset($latestByCar[$cid]) ? $latestByCar[$cid] : null;
                $endedOutside = $open === null && $latest !== null
                    && $latest['status'] === 'closed'
                    && isset($latest['end_state'])
                    && $latest['end_state'] === 'outside';
                $current = $open !== null ? $open
                    : ($endedOutside ? $latest : null);
                $chain = $current !== null
                    ? chainInfoForMovement($current) : null;
                $carState[$cid] = [
                    'isOut' => $current !== null,
                    'endedOutside' => $endedOutside,
                    'openMovementId' => $open === null
                        ? null : sid($open['id']),
                    'lastLocation' => $maint || $current === null
                        || sstr($current['to_place']) === ''
                        ? null : sstr($current['to_place']),
                    'chainRootId' => $chain === null
                        ? null : $chain['chainRootId'],
                    'chainCount' => $chain === null
                        ? 0 : $chain['chainLength'],
                    'chainSeq' => $chain === null ? 0 : $chain['chainSeq'],
                    'isChained' => $chain === null
                        ? false : $chain['isChained'],
                ];
            }
        } catch (Throwable $e) {
            error_log('travitell bootstrap carState: ' . $e->getMessage());
            $carState = [];
        }
    }
    foreach ($carRows as $r) {
        $state = isset($carState[(int)$r['id']]) ? $carState[(int)$r['id']] : [
            'isOut' => false, 'endedOutside' => false,
            'openMovementId' => null, 'lastLocation' => null,
            'chainRootId' => null, 'chainCount' => 0, 'chainSeq' => 0,
            'isChained' => false,
        ];
        $cars[] = [
            'id'            => sid($r['id']),
            'plate'         => sstr($r['plate']),
            'model'         => sstr($r['model']),
            'branchId'      => sid($r['branch_id']),
            'baseStatus'    => sstr($r['base_status']) !== '' ? sstr($r['base_status']) : 'available',
            'odometer'      => num0($r['odometer']),
            'lastServiceKm' => num0($r['last_service_km']),
            'serviceEvery'  => num0($r['service_every']),
            'licenseExp'    => dstr($r['license_exp']),
            'insuranceExp'  => isset($r['insurance_exp'])
                ? dstr($r['insurance_exp']) : null,
            // Feature 13: server-computed due status (oil + expiry).
            'oilDue'        => maintenanceOilStatus($r, $settings),
            'licenseDue'    => maintenanceExpiryStatus(
                $r['license_exp'], $settings),
            'insuranceDue'  => maintenanceExpiryStatus(
                isset($r['insurance_exp']) ? $r['insurance_exp'] : null,
                $settings),
            'isActive'      => (int)$r['is_active'] === 1,
            'isOut'         => $state['isOut'],
            'endedOutside'  => $state['endedOutside'],
            'openMovementId' => $state['openMovementId'],
            'lastLocation'  => $state['lastLocation'],
            'chainRootId'   => $state['chainRootId'],
            'chainCount'    => $state['chainCount'],
            'chainSeq'      => $state['chainSeq'],
            'isChained'     => $state['isChained'],
        ];
    }

    /* drivers + settlement sums (financial: hidden from maintenance) */
    $drivers = [];
    if (!$maint && $canDrivers) {
        $driverRows = $owner
            ? qAll('SELECT * FROM drivers ORDER BY id')
            : (empty($myBranches) ? [] : qAll(
                'SELECT * FROM drivers WHERE branch_id IN (' . inPlaceholders($myBranches) . ') ORDER BY id',
                $myBranches));
        $sums = [];
        foreach (qAll('SELECT driver_id, type, COALESCE(SUM(amount),0) AS total
                       FROM driver_settlements GROUP BY driver_id, type') as $r) {
            $sums[(int)$r['driver_id']][$r['type']] = (float)$r['total'];
        }
        // Feature 16: driver rating average + count (null average when
        // the driver has no ratings yet — never a fake zero).
        $ratingAgg = [];
        foreach (qAll('SELECT driver_id, COUNT(*) AS rating_count,
                              AVG(stars) AS rating_avg
                       FROM trip_ratings GROUP BY driver_id') as $r) {
            $ratingAgg[(int)$r['driver_id']] = $r;
        }
        foreach ($driverRows as $r) {
            $s = isset($sums[(int)$r['id']]) ? $sums[(int)$r['id']] : [];
            $drivers[] = [
                'id'         => sid($r['id']),
                'name'       => (string)$r['name'],
                'branchId'   => sid($r['branch_id']),
                'phone'      => sstr($r['phone']),
                'paid'       => num0(isset($s['paid']) ? $s['paid'] : 0),
                'advances'   => num0(isset($s['advance']) ? $s['advance'] : 0),
                'deductions' => num0(isset($s['deduction']) ? $s['deduction'] : 0),
                'ratingAvg'  => isset($ratingAgg[(int)$r['id']])
                    ? round((float)$ratingAgg[(int)$r['id']]['rating_avg'], 2) : null,
                'ratingCount' => isset($ratingAgg[(int)$r['id']])
                    ? (int)$ratingAgg[(int)$r['id']]['rating_count'] : 0,
            ];
        }
    }

    /* users */
    $users = [];
    if ($owner) {
        $userRows = qAll('SELECT u.*, r.code AS role_code, r.name_ar AS role_name_ar
                          FROM users u JOIN roles r ON r.id = u.role_id ORDER BY u.id');
    } elseif ($maint) {
        $userRows = qAll('SELECT u.*, r.code AS role_code, r.name_ar AS role_name_ar
                          FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [(int)$user['id']]);
    } else {
        // Self + supervisors linked to my branches (receiver lists), minimal exposure.
        if (empty($myBranches)) {
            $userRows = qAll('SELECT u.*, r.code AS role_code, r.name_ar AS role_name_ar
                              FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [(int)$user['id']]);
        } else {
            $userRows = qAll(
                'SELECT DISTINCT u.*, r.code AS role_code, r.name_ar AS role_name_ar
                 FROM users u JOIN roles r ON r.id = u.role_id
                 LEFT JOIN user_branches ub ON ub.user_id = u.id
                 WHERE u.id = ? OR (r.code = \'supervisor\' AND ub.branch_id IN (' . inPlaceholders($myBranches) . '))
                 ORDER BY u.id',
                array_merge([(int)$user['id']], $myBranches));
        }
    }
    // Branch links + names for the listed users (and all branches for owner scope labels).
    $allBranchName = [];
    foreach (qAll('SELECT id, name FROM branches') as $r) {
        $allBranchName[(int)$r['id']] = (string)$r['name'];
    }
    $links = [];
    foreach (qAll('SELECT user_id, branch_id FROM user_branches ORDER BY branch_id') as $r) {
        $links[(int)$r['user_id']][] = (int)$r['branch_id'];
    }
    // Per-user permission data for the owner's permission manager (owner only:
    // other roles never receive anyone else's permission set).
    $permCatalog = [];
    $rolePerms = [];
    $overridesByUser = [];
    if ($owner) {
        $permCatalog = permissionCatalog();
        $rolePerms = rolePermissionsMap();
        foreach (qAll('SELECT up.user_id, p.code, up.granted FROM user_permissions up
                       JOIN permissions p ON p.id = up.permission_id') as $r) {
            $overridesByUser[(int)$r['user_id']][$r['code']] = (int)$r['granted'] === 1;
        }
    }
    foreach ($userRows as $r) {
        $bids = isset($links[(int)$r['id']]) ? $links[(int)$r['id']] : [];
        $bidStr = [];
        $names = [];
        foreach ($bids as $bid) {
            $bidStr[] = (string)$bid;
            if (isset($allBranchName[$bid])) { $names[] = $allBranchName[$bid]; }
        }
        if ($r['role_code'] === 'owner') { $scope = 'كل الفروع'; }
        elseif ($r['role_code'] === 'maintenance') { $scope = 'الصيانة فقط'; }
        else { $scope = empty($names) ? 'بدون فروع' : implode('، ', $names); }
        $u = [
            'id'         => sid($r['id']),
            'name'       => (string)$r['name'],
            'username'   => (string)$r['username'],
            'role'       => (string)$r['role_code'],
            'roleLbl'    => roleLabel($r['role_code'], $r['role_name_ar']),
            'scope'      => $scope,
            'branchIds'  => $bidStr,
            'status'     => (int)$r['is_active'] === 1 ? 'نشط' : 'موقوف',
            'passStatus' => (int)$r['must_change_password'] === 1 ? 'يجب تغييرها' : 'مفعّلة',
        ];
        if ($owner) {
            $u['permissions'] = effectivePermissions((int)$r['id'], (int)$r['role_id']);
            $u['rolePermissions'] = isset($rolePerms[$r['role_code']]) ? $rolePerms[$r['role_code']] : [];
            $ov = isset($overridesByUser[(int)$r['id']]) ? $overridesByUser[(int)$r['id']] : [];
            $u['permissionOverrides'] = empty($ov) ? new stdClass() : $ov;
        }
        $users[] = $u;
    }

    /* shifts + movements + expenses + commission adjustments (financial) */
    $shifts = []; $movements = []; $tourismDaily = [];
    $expenses = new stdClass(); $commAdj = new stdClass();
    if (!$maint && $canShifts) {
        if ($owner) {
            $shiftRows = qAll('SELECT s.*, sup.name AS supervisor_name, rec.name AS receiver_name,
                                      ch.amount_egp AS handover_amount_egp,
                                      ch.amount_usd AS handover_amount_usd,
                                      ch.amount_eur AS handover_amount_eur
                               FROM shifts s
                               LEFT JOIN users sup ON sup.id = s.supervisor_id
                               LEFT JOIN users rec ON rec.id = s.receiver_id
                               LEFT JOIN custody_handovers ch ON ch.shift_id = s.id
                               ORDER BY s.id');
        } else {
            $shiftRows = qAll('SELECT s.*, sup.name AS supervisor_name, rec.name AS receiver_name,
                                      ch.amount_egp AS handover_amount_egp,
                                      ch.amount_usd AS handover_amount_usd,
                                      ch.amount_eur AS handover_amount_eur
                               FROM shifts s
                               LEFT JOIN users sup ON sup.id = s.supervisor_id
                               LEFT JOIN users rec ON rec.id = s.receiver_id
                               LEFT JOIN custody_handovers ch ON ch.shift_id = s.id
                               WHERE s.supervisor_id = ? OR (s.receiver_id = ? AND s.status = \'closed\')
                               ORDER BY s.id',
                              [(int)$user['id'], (int)$user['id']]);
        }
        $withdrawnByShift = [];
        foreach (qAll('SELECT shift_id, currency, COALESCE(SUM(amount),0) AS total
                       FROM safe_withdrawals GROUP BY shift_id, currency') as $r) {
            $withdrawnByShift[(int)$r['shift_id']][$r['currency']] = (float)$r['total'];
        }
        $visibleShiftIds = [];
        foreach ($shiftRows as $r) { $visibleShiftIds[] = (int)$r['id']; }
        $closePhotosByShift = [];
        if (!empty($visibleShiftIds)) {
            foreach (qAll('SELECT scp.*, u.name AS uploaded_by_name
                           FROM shift_close_photos scp
                           LEFT JOIN users u ON u.id = scp.uploaded_by
                           WHERE scp.shift_id IN (' . inPlaceholders($visibleShiftIds) . ')
                           ORDER BY scp.id', $visibleShiftIds) as $pr) {
                $closePhotosByShift[(int)$pr['shift_id']][] = $pr;
            }
        }
        foreach ($shiftRows as $r) {
            $w = isset($withdrawnByShift[(int)$r['id']]) ? $withdrawnByShift[(int)$r['id']] : [];
            $counted = null;
            if ($r['counted_egp'] !== null || $r['counted_usd'] !== null || $r['counted_eur'] !== null) {
                $counted = [
                    'EGP' => num0($r['counted_egp']),
                    'USD' => num0($r['counted_usd']),
                    'EUR' => num0($r['counted_eur']),
                ];
            }
            $custodyOut = null;
            if ($r['status'] === 'closed') {
                $custodyOut = custodyBalanceFromRow($r);
            }
            $shifts[] = [
                'id'                  => sid($r['id']),
                'serial'              => (int)$r['serial'],
                'branchId'            => sid($r['branch_id']),
                'date'                => dstr($r['shift_date']),
                'type'                => shiftTypeAr($r['shift_type']),
                'supervisor'          => sstr($r['supervisor_name']),
                'supervisorId'        => sid($r['supervisor_id']),
                'status'              => sstr($r['status']),
                'custodyIn'           => [
                    'EGP' => num0($r['custody_in_egp']),
                    'USD' => num0($r['custody_in_usd']),
                    'EUR' => num0($r['custody_in_eur']),
                ],
                'counted'             => $counted,
                'custodyOut'          => $custodyOut,
                'balance'             => $custodyOut,
                'receiver'            => sstr($r['receiver_name']),
                'receiverId'          => sid($r['receiver_id']),
                'handoverConfirmed'   => !empty($r['handover_confirmed_at']),
                'handoverConfirmedAt' => $r['handover_confirmed_at'] === null ? null : (string)$r['handover_confirmed_at'],
                'closePhotos'         => canViewShiftClosePhotos($user, $r)
                    ? shapeShiftClosePhotos((isset($closePhotosByShift[(int)$r['id']])
                        ? $closePhotosByShift[(int)$r['id']] : []))
                    : [],
                'withdrawn'           => [
                    'EGP' => num0(isset($w['EGP']) ? $w['EGP'] : 0),
                    'USD' => num0(isset($w['USD']) ? $w['USD'] : 0),
                    'EUR' => num0(isset($w['EUR']) ? $w['EUR'] : 0),
                ],
            ];
        }

        if (!empty($visibleShiftIds)) {
            $ph = inPlaceholders($visibleShiftIds);
            $movementRows = qAll("SELECT m.*, sh.branch_id AS shift_branch_id,
                                  sh.supervisor_id AS shift_supervisor_id,
                                  oa.id AS gap_alert_id, oa.expected_km AS gap_expected_km,
                                  oa.actual_km AS gap_actual_km, oa.diff_km AS gap_diff_km,
                                  oa.reason AS gap_reason, oa.status AS gap_status,
                                  tf.flag_count AS trip_flag_count,
                                  tf.open_count AS trip_flag_open_count,
                                  tl.id AS tracking_link_id,
                                  tl.expires_at AS tracking_expires_at,
                                  tl.created_at AS tracking_created_at,
                                  tl.view_count AS tracking_view_count,
                                  tl.last_viewed_at AS tracking_last_viewed_at,
                                  rl.id AS rating_link_id,
                                  rl.expires_at AS rating_expires_at,
                                  rl.created_at AS rating_created_at,
                                  rl.view_count AS rating_view_count,
                                  rl.last_viewed_at AS rating_last_viewed_at,
                                  tr.id AS trip_rating_id,
                                  tr.stars AS trip_rating_stars,
                                  tr.created_at AS trip_rating_created_at
                           FROM movements m
                           LEFT JOIN odometer_alerts oa ON oa.movement_id = m.id
                           LEFT JOIN (SELECT movement_id, COUNT(*) AS flag_count,
                                             SUM(status = 'open') AS open_count
                                      FROM trip_flags GROUP BY movement_id) tf
                                  ON tf.movement_id = m.id
                           LEFT JOIN tracking_links tl ON tl.id = (
                               SELECT MAX(tl2.id) FROM tracking_links tl2
                               WHERE tl2.movement_id = m.id
                                 AND tl2.revoked_at IS NULL
                                 AND tl2.expires_at > NOW())
                           LEFT JOIN rating_links rl ON rl.id = (
                               SELECT MAX(rl2.id) FROM rating_links rl2
                               WHERE rl2.movement_id = m.id
                                 AND rl2.revoked_at IS NULL
                                 AND rl2.used_at IS NULL
                                 AND rl2.expires_at > NOW())
                           LEFT JOIN trip_ratings tr ON tr.movement_id = m.id
                           JOIN shifts sh ON sh.id = m.shift_id
                           WHERE m.shift_id IN (" . $ph . ") ORDER BY m.id", $visibleShiftIds);
            $movementIds = [];
            foreach ($movementRows as $r) { $movementIds[] = (int)$r['id']; }
            $paymentsMap = paymentsByMovementIds($movementIds);
            $editsMap = collectionEditsByMovementIds($movementIds);
            $carPlateById = [];
            foreach ($cars as $c) { $carPlateById[(int)$c['id']] = $c['plate']; }
            $driverNameById = [];
            foreach ($drivers as $d) { $driverNameById[(int)$d['id']] = $d['name']; }
            foreach ($movementRows as $r) {
                $movements[] = shapeMovement($r, false,
                    hasPerm($user, 'trip_flags.view'), $user, $paymentsMap, $editsMap);
                if (movementTripType($r) === 'tourism'
                    && sstr($r['status']) !== 'cancelled') {
                    $tourismDaily[] = [
                        'id'          => sid($r['id']),
                        'movementId'  => sid($r['id']),
                        'shiftId'     => sid($r['shift_id']),
                        'carId'       => sid($r['car_id']),
                        'plate'       => isset($carPlateById[(int)$r['car_id']])
                            ? $carPlateById[(int)$r['car_id']] : '',
                        'driverId'    => sid($r['driver_id']),
                        'driverName'  => isset($driverNameById[(int)$r['driver_id']])
                            ? $driverNameById[(int)$r['driver_id']] : '',
                        'branchId'    => sid($r['shift_branch_id']),
                        'branchName'  => isset($allBranchName[(int)$r['shift_branch_id']])
                            ? $allBranchName[(int)$r['shift_branch_id']] : '',
                        'date'        => dstr($r['move_date']),
                        'dailyValue'  => isset($r['daily_value'])
                            ? num($r['daily_value']) : null,
                        'notes'       => sstr($r['notes']),
                        'status'      => sstr($r['status']),
                        'beneficiary' => isset($r['beneficiary'])
                            && $r['beneficiary'] !== null ? sstr($r['beneficiary']) : null,
                    ];
                }
            }
            $exp = [];
            foreach (qAll('SELECT * FROM shift_expenses WHERE shift_id IN (' . $ph . ')', $visibleShiftIds) as $r) {
                $key = (int)$r['shift_id'] . '|' . (int)$r['car_id'] . '|' . (int)$r['driver_id'];
                $exp[$key] = [
                    'tolls'   => num0($r['tolls']),
                    'parking' => num0($r['parking']),
                    'fuel'    => num0($r['fuel']),
                    'other'   => num0($r['other']),
                ];
            }
            $expenses = (object)$exp;
            $adj = [];
            foreach (qAll('SELECT ca.*, u.name AS by_name FROM commission_adjustments ca
                           LEFT JOIN users u ON u.id = ca.adjusted_by
                           WHERE ca.shift_id IN (' . $ph . ')', $visibleShiftIds) as $r) {
                $key = (int)$r['shift_id'] . '|' . (int)$r['car_id'] . '|' . (int)$r['driver_id'];
                $adj[$key] = [
                    'value'  => num0($r['amount']),
                    'reason' => sstr($r['reason']),
                    'by'     => sstr($r['by_name']),
                ];
            }
            $commAdj = (object)$adj;
        }
    }

    /* receivables + payments (financial: receivables.view holders only,
       never maintenance). Feature 10 attribution: a casino receivable
       belongs to the casino branch matching the movement casino_code
       (statement_branch_id), room/hotel receivables to their hotel
       branch. A supervisor sees a receivable when either its origin
       branch or its statement branch is linked to his account. */
    $receivables = []; $recvPayments = [];
    if (!$maint && hasPerm($user, 'receivables.view')) {
        $recvCasino = recvCasinoExpr();
        $recvSelect = 'SELECT r.*, ' . $recvCasino . ' AS casino_code,
                              COALESCE(cb.id, r.branch_id) AS statement_branch_id
                       FROM receivables r
                       JOIN movements m ON m.id = r.movement_id
                       LEFT JOIN branches cb
                              ON r.party_type = \'casino\'
                             AND cb.type = \'casino\'
                             AND cb.code = ' . $recvCasino;
        // Paid orders only: free/tourism never carry a receivable.
        $recvSelect .= ' WHERE 1 = 1' . paidTripClause('m');
        if ($owner) {
            $recvRows = qAll($recvSelect . ' ORDER BY r.id');
        } elseif (!empty($myBranches)) {
            $recvRows = qAll($recvSelect
                . ' AND (r.branch_id IN (' . inPlaceholders($myBranches) . ')'
                . ' OR COALESCE(cb.id, r.branch_id) IN (' . inPlaceholders($myBranches) . '))'
                . ' ORDER BY r.id',
                array_merge($myBranches, $myBranches));
        } else {
            $recvRows = [];
        }
        $paidByRecv = [];
        $recvIds = [];
        foreach ($recvRows as $r) { $recvIds[] = (int)$r['id']; }
        if (!empty($recvIds)) {
            $ph = inPlaceholders($recvIds);
            foreach (qAll('SELECT receivable_id, COALESCE(SUM(amount),0) AS total
                           FROM receivable_payments WHERE receivable_id IN (' . $ph . ')
                           GROUP BY receivable_id', $recvIds) as $r) {
                $paidByRecv[(int)$r['receivable_id']] = (float)$r['total'];
            }
            foreach (qAll('SELECT rp.*, u.name AS by_name FROM receivable_payments rp
                           LEFT JOIN users u ON u.id = rp.received_by
                           WHERE rp.receivable_id IN (' . $ph . ') ORDER BY rp.id', $recvIds) as $r) {
                $recvPayments[] = [
                    'id'           => sid($r['id']),
                    'receivableId' => sid($r['receivable_id']),
                    'amount'       => num0($r['amount']),
                    'date'         => dstr($r['payment_date']),
                    'by'           => sstr($r['by_name']),
                    'note'         => sstr($r['note']),
                ];
            }
        }
        foreach ($recvRows as $r) {
            $receivables[] = [
                'id'         => sid($r['id']),
                'movementId' => sid($r['movement_id']),
                'branchId'   => sid($r['branch_id']),
                'statementBranchId' => sid($r['statement_branch_id']),
                'casinoCode' => sstr($r['casino_code']),
                'party'      => sstr($r['party']),
                'partyType'  => normalizePayMethod($r['party_type']),
                'amount'     => num0($r['amount']),
                'paid'       => num0(isset($paidByRecv[(int)$r['id']]) ? $paidByRecv[(int)$r['id']] : 0),
                'date'       => dstr($r['receivable_date']),
                'label'      => sstr($r['label']),
            ];
        }
    }

    /* withdrawals: owner only */
    $withdrawals = [];
    if ($owner) {
        foreach (qAll('SELECT sw.*, u.name AS by_name FROM safe_withdrawals sw
                       LEFT JOIN users u ON u.id = sw.withdrawn_by ORDER BY sw.id') as $r) {
            $withdrawals[] = [
                'id'       => sid($r['id']),
                'date'     => isset($r['created_at']) ? dstr($r['created_at']) : null,
                'branchId' => sid($r['branch_id']),
                'currency' => sstr($r['currency']),
                'amount'   => num0($r['amount']),
                'by'       => sstr($r['by_name']),
                'note'     => sstr($r['note']),
            ];
        }
    }

    /* maintenance records (maintenance.view holders only; supervisor
       branch-scoped, owner/maintenance all cars) */
    $maintenance = [];
    $maintRows = [];
    if (!hasPerm($user, 'maintenance.view')) {
        $maintRows = [];
    } elseif ($owner || $maint) {
        $maintRows = qAll('SELECT * FROM maintenance_records ORDER BY id');
    } elseif (!empty($myBranches)) {
        $maintRows = qAll('SELECT mr.* FROM maintenance_records mr
                           JOIN cars c ON c.id = mr.car_id
                           WHERE c.branch_id IN (' . inPlaceholders($myBranches) . ') ORDER BY mr.id', $myBranches);
    } else {
        $maintRows = [];
    }
    foreach ($maintRows as $r) {
        $maintenance[] = [
            'id'    => sid($r['id']),
            'carId' => sid($r['car_id']),
            'scheduleId' => isset($r['schedule_id'])
                ? sid($r['schedule_id']) : null,
            'type'  => sstr($r['type']),
            'cost'  => num0($r['cost']),
            'date'  => dstr($r['record_date']),
            'km'    => num($r['km']),
            'notes' => sstr($r['notes']),
        ];
    }

    /* driver settlements (financial) */
    $driverTxns = [];
    if (!$maint && ($owner || hasPerm($user, 'settlements.view'))) {
        if ($owner) {
            $txnRows = qAll('SELECT ds.*, u.name AS by_name FROM driver_settlements ds
                             LEFT JOIN users u ON u.id = ds.created_by ORDER BY ds.id');
        } elseif (!empty($myBranches)) {
            $txnRows = qAll('SELECT ds.*, u.name AS by_name FROM driver_settlements ds
                             JOIN drivers d ON d.id = ds.driver_id
                             LEFT JOIN users u ON u.id = ds.created_by
                             WHERE d.branch_id IN (' . inPlaceholders($myBranches) . ') ORDER BY ds.id', $myBranches);
        } else {
            $txnRows = [];
        }
        foreach ($txnRows as $r) {
            $driverTxns[] = [
                'id'       => sid($r['id']),
                'driverId' => sid($r['driver_id']),
                'type'     => sstr($r['type']),
                'amount'   => num0($r['amount']),
                'date'     => dstr($r['settlement_date']),
                'note'     => sstr($r['note']),
                'by'       => sstr($r['by_name']),
            ];
        }
    }

    $myCheckins = [];
    foreach (qAll("SELECT a.branch_id, a.status, a.recorded_at FROM attendance_records a
                   WHERE a.user_id = ? AND a.type = 'check_in' AND a.status <> 'rejected'
                     AND a.recorded_at >= DATE_SUB(NOW(), INTERVAL 36 HOUR)
                     AND NOT EXISTS (SELECT 1 FROM attendance_records o
                                     WHERE o.user_id = a.user_id AND o.type = 'check_out'
                                       AND o.status <> 'rejected' AND o.id > a.id)
                   ORDER BY a.id DESC", [(int)$user['id']]) as $r) {
        $cairoTs = strtotime((string)$r['recorded_at'] . ' UTC');
        $myCheckins[] = ['branchId' => sid($r['branch_id']), 'status' => sstr($r['status']),
                         'date' => date('Y-m-d', $cairoTs), 'time' => date('H:i', $cairoTs)];
    }

    $nextSerial = (int)qVal('SELECT COALESCE(MAX(serial), 0) + 1 FROM shifts');

    out([
        'user'        => userPayload($user),
        'myCheckins'  => $myCheckins,
        'csrf'        => $_SESSION['csrf'],
        'settings'    => [
            'commNormal' => num0($settings['commission_normal']),
            'commCasino' => num0($settings['commission_casino']),
            'attLateAfter' => $settings['attendance_late_after'],
            'attEarlyBefore' => $settings['attendance_early_leave_before'],
            'attSelfieRequired' => $settings['attendance_selfie_required'] === '1',
            'shiftClosePhotosRequired' => $settings['shift_close_photos_required'] === '1',
            'tripFlagMinPrice' => num0($settings['trip_flag_min_price_egp']),
            'tripFlagMaxSpeed' => num0($settings['trip_flag_max_speed_kmh']),
            'recvAgingAlertDays' => num0($settings['receivables_aging_alert_days']),
            'maintWarnKm' => num0($settings['maintenance_warn_km']),
            'maintWarnDays' => num0($settings['maintenance_warn_days']),
        ],
        'branches'    => $branches,
        'cars'        => $cars,
        'drivers'     => $drivers,
        'users'       => $users,
        'permissionCatalog' => $permCatalog,
        'rolePermissions'   => empty($rolePerms) ? new stdClass() : $rolePerms,
        'shifts'      => $shifts,
        'movements'   => $movements,
        'tourismDaily' => $tourismDaily,
        // Migration 19: owner-only alert feed (collection edits +
        // carried movements); supervisors/maintenance get [].
        'alerts' => ownerAlertsForBootstrap($user),
        'carriedMovements' => ($maint || !$canShifts) ? []
            : carriedOpenMovements($owner ? null : $myBranches),
        'paymentEdits' => paymentEditsForBootstrap($user),
        'freeSummary' => freeSummaryForUser($user),
        'tourismSummary' => tourismSummaryForUser($user),
        'odometerAlerts' => odometerAlertsForUser($user),
        'tripFlags' => tripFlagsForUser($user),
        'userDevices' => userDevicesForUser($user),
        'bookings' => bookingsForUser($user),
        'fleet' => fleetLiveForUser($user),
        // Feature 16: branch-scoped ratings list (ratings.view) + owner
        // low-rating alerts (<= 2 stars, last 30 days).
        'tripRatings' => tripRatingsForUser($user),
        'tripRatingsTotal' => tripRatingsTotalForUser($user),
        'lowRatingAlerts' => lowRatingAlertsForUser($user),
        'expenses'    => $expenses,
        'commAdj'     => $commAdj,
        'receivables' => $receivables,
        'recvPayments' => $recvPayments,
        'withdrawals' => $withdrawals,
        'maintenance' => $maintenance,
        'maintenanceSchedules' => maintenanceSchedulesForUser($user, $settings),
        'driverTxns'  => $driverTxns,
        'audit'       => shapeAuditRows($user, 300),
        'seq'         => ['shift' => $nextSerial],
    ]);
}

/* ------------------------------------------------------------------ reports + audit list */

function actionReportsData($user)
{
    requirePerm($user, 'reports.view');
    $g = $_GET;
    $from = vDate($g, ['from'], 'من تاريخ', false, null);
    $to   = vDate($g, ['to'], 'إلى تاريخ', false, null);
    if ($from !== null && $to !== null && $from > $to) {
        failValidation('تاريخ البداية بعد تاريخ النهاية');
    }
    $branchId = vInt($g, ['branch_id', 'branchId'], 'الفرع', false, 1);
    $carId    = vInt($g, ['car_id', 'carId'], 'السيارة', false, 1);
    $driverId = vInt($g, ['driver_id', 'driverId'], 'السائق', false, 1);
    if ($branchId !== null) { requireBranchAccess($user, $branchId); }

    $where = ["m.status <> 'cancelled'"];
    $params = [];
    if (!isOwner($user)) {
        if (empty($user['branch_ids'])) {
            out(['movements' => [], 'totals' => [
                'count' => 0, 'revenueEGP' => 0,
                'byPay' => ['cash' => 0, 'visa' => 0, 'casino' => 0, 'room' => 0],
            ]]);
        }
        $where[] = 's.branch_id IN (' . inPlaceholders($user['branch_ids']) . ')';
        $params = array_merge($params, $user['branch_ids']);
    }
    if ($from !== null)     { $where[] = 'm.move_date >= ?'; $params[] = $from; }
    if ($to !== null)       { $where[] = 'm.move_date <= ?'; $params[] = $to; }
    if ($branchId !== null) { $where[] = 's.branch_id = ?';  $params[] = $branchId; }
    if ($carId !== null)    { $where[] = 'm.car_id = ?';     $params[] = $carId; }
    if ($driverId !== null) { $where[] = 'm.driver_id = ?';  $params[] = $driverId; }

    $rows = qAll("SELECT m.*, s.branch_id AS branch_id,
                         s.supervisor_id AS shift_supervisor_id,
                         oa.id AS gap_alert_id, oa.expected_km AS gap_expected_km,
                         oa.actual_km AS gap_actual_km, oa.diff_km AS gap_diff_km,
                         oa.reason AS gap_reason, oa.status AS gap_status,
                         tf.flag_count AS trip_flag_count,
                         tf.open_count AS trip_flag_open_count
                  FROM movements m JOIN shifts s ON s.id = m.shift_id
                  LEFT JOIN odometer_alerts oa ON oa.movement_id = m.id
                  LEFT JOIN (SELECT movement_id, COUNT(*) AS flag_count,
                                    SUM(status = 'open') AS open_count
                             FROM trip_flags GROUP BY movement_id) tf
                         ON tf.movement_id = m.id
                  WHERE " . implode(' AND ', $where) . "
                  ORDER BY m.move_date, m.id", $params);

    $movements = [];
    $count = 0; $revenue = 0.0;
    $byPay = ['cash' => 0.0, 'visa' => 0.0, 'casino' => 0.0, 'room' => 0.0];
    $rowIds = [];
    foreach ($rows as $r) { $rowIds[] = (int)$r['id']; }
    $paymentsMap = paymentsByMovementIds($rowIds);
    $editsMap = collectionEditsByMovementIds($rowIds);
    foreach ($rows as $r) {
        $shaped = shapeMovement($r, true, hasPerm($user, 'trip_flags.view'),
                                $user, $paymentsMap, $editsMap);
        $movements[] = $shaped;
        // Revenue from payment lines (EGP lines only); free/tourism
        // orders never count as revenue trips.
        if ($r['status'] === 'closed' && movementTripType($r) === 'paid') {
            $count++;
            foreach ($shaped['payments'] as $line) {
                if ($line['currency'] === 'EGP') {
                    $revenue += (float)$line['amount'];
                    if (isset($byPay[$line['method']])) {
                        $byPay[$line['method']] += (float)$line['amount'];
                    }
                }
            }
        }
    }
    foreach ($byPay as $k => $v) { $byPay[$k] = num0($v); }

    out([
        'movements' => $movements,
        'totals'    => ['count' => $count, 'revenueEGP' => num0($revenue), 'byPay' => $byPay],
    ]);
}

/* ------------------------------------------------------------------ profitability (Feature 9) */

/** Profitability per car / branch / driver (Feature 9), aggregated
 *  server-side from real records only — no schema change needed.
 *  Attribution (documented in the UI note + response 'attribution'):
 *   - Revenue, trips, km: CLOSED movements only, by move_date.
 *     Open/cancelled movements never count. Branch = the shift's
 *     branch (car and driver must belong to it at movement create).
 *   - EGP commission: the commission_amount stored at close. A manual
 *     commission_adjustments row for a (shift, car, driver) group
 *     REPLACES that group's automatic EGP commission — the same rule
 *     as the revenue sheet (groupCommission in index.html) — it is
 *     not added on top. Adjustments are dated by their shift_date; an
 *     adjustment whose group has no closed movement in the period
 *     still counts as a recorded commission cost of the period.
 *   - Fuel / tolls / parking / other: shift_expenses rows, recorded
 *     per (shift, car, driver), dated by shift_date, attributed to
 *     that car, that driver and the shift's branch (EGP).
 *   - Maintenance: maintenance_records by record_date, attributed to
 *     the car and the car's current branch. It is NOT allocated to
 *     drivers (a maintenance record has no driver), so driver net is
 *     explicitly "before maintenance" and driver maintenance = null.
 *   - USD/EUR revenue and commission are reported separately and
 *     never enter the EGP net — the system has no approved FX rate,
 *     so none is invented.
 *   - revenuePerKm = EGP revenue of trips with valid km
 *     (km_in >= km_out) divided by those trips' km; null when no
 *     valid km exists (shown as —, never guessed).
 *  RBAC: reports.view required; the maintenance role never sees
 *  financials (denied even if the permission were granted); a
 *  non-owner is scoped to their linked branches server-side. */

function profitBlankEntry($id, $name, $sub, $branchId, $branchName)
{
    return [
        'id' => (string)(int)$id,
        'name' => (string)$name,
        'sub' => (string)$sub,
        'branchId' => $branchId === null ? null : (string)(int)$branchId,
        'branchName' => (string)$branchName,
        'trips' => 0,
        'tripsWithKm' => 0,
        'km' => 0.0,
        'revenueEGP' => 0.0,
        'revenueUSD' => 0.0,
        'revenueEUR' => 0.0,
        'revenueEgpWithKm' => 0.0,
        'commissionEGP' => 0.0,
        'commissionUSD' => 0.0,
        'commissionEUR' => 0.0,
        'fuel' => 0.0,
        'tolls' => 0.0,
        'parking' => 0.0,
        'other' => 0.0,
        'maintenance' => 0.0,
        'maintenanceCount' => 0,
    ];
}

function profitEnsureEntry(&$map, $id, $name, $sub, $branchId, $branchName)
{
    $key = (int)$id;
    if (!isset($map[$key])) {
        $map[$key] = profitBlankEntry($id, $name, $sub, $branchId, $branchName);
    }
    return $key;
}

/** Add one (shift, car, driver) group's movement/commission metrics. */
function profitAddGroup(&$entry, $g)
{
    $entry['trips'] += (int)$g['trips'];
    $entry['tripsWithKm'] += (int)$g['tripsWithKm'];
    $entry['km'] += (float)$g['km'];
    $entry['revenueEGP'] += (float)$g['revenueEGP'];
    $entry['revenueUSD'] += (float)$g['revenueUSD'];
    $entry['revenueEUR'] += (float)$g['revenueEUR'];
    $entry['revenueEgpWithKm'] += (float)$g['revenueEgpWithKm'];
    $entry['commissionEGP'] += (float)$g['commissionEGP'];
    $entry['commissionUSD'] += (float)$g['commissionUSD'];
    $entry['commissionEUR'] += (float)$g['commissionEUR'];
}

/** Derived fields + rounding. $withMaintenance=false for drivers:
 *  maintenance is reported as null (not allocated), never as 0. */
function profitFinalizeEntry($entry, $withMaintenance)
{
    $expenses = (float)$entry['fuel'] + (float)$entry['tolls']
        + (float)$entry['parking'] + (float)$entry['other'];
    $maintenance = 0.0;
    if ($withMaintenance) { $maintenance = (float)$entry['maintenance']; }
    $net = (float)$entry['revenueEGP'] - (float)$entry['commissionEGP']
        - $expenses - $maintenance;
    $revenuePerKm = null;
    if ((float)$entry['km'] > 0) {
        $revenuePerKm = num0((float)$entry['revenueEgpWithKm'] / (float)$entry['km']);
    }
    $marginPct = null;
    if ((float)$entry['revenueEGP'] > 0) {
        $marginPct = num0($net / (float)$entry['revenueEGP'] * 100);
    }
    $maintenanceOut = null;
    if ($withMaintenance) { $maintenanceOut = num0($entry['maintenance']); }
    return [
        'id' => $entry['id'],
        'name' => $entry['name'],
        'sub' => $entry['sub'],
        'branchId' => $entry['branchId'],
        'branchName' => $entry['branchName'],
        'trips' => (int)$entry['trips'],
        'tripsWithKm' => (int)$entry['tripsWithKm'],
        'km' => num0($entry['km']),
        'revenueEGP' => num0($entry['revenueEGP']),
        'revenueUSD' => num0($entry['revenueUSD']),
        'revenueEUR' => num0($entry['revenueEUR']),
        'revenueEgpWithKm' => num0($entry['revenueEgpWithKm']),
        'commissionEGP' => num0($entry['commissionEGP']),
        'commissionUSD' => num0($entry['commissionUSD']),
        'commissionEUR' => num0($entry['commissionEUR']),
        'fuel' => num0($entry['fuel']),
        'tolls' => num0($entry['tolls']),
        'parking' => num0($entry['parking']),
        'other' => num0($entry['other']),
        'expensesTotal' => num0($expenses),
        'maintenance' => $maintenanceOut,
        'maintenanceCount' => (int)$entry['maintenanceCount'],
        'netEGP' => num0($net),
        'revenuePerKm' => $revenuePerKm,
        'marginPct' => $marginPct,
    ];
}

/** Ranking: net EGP desc, then EGP revenue desc; rank assigned 1..n. */
function profitRankEntries($map, $withMaintenance)
{
    $rows = [];
    foreach ($map as $entry) {
        $rows[] = profitFinalizeEntry($entry, $withMaintenance);
    }
    usort($rows, function ($a, $b) {
        if ((float)$a['netEGP'] !== (float)$b['netEGP']) {
            return (float)$b['netEGP'] <=> (float)$a['netEGP'];
        }
        return (float)$b['revenueEGP'] <=> (float)$a['revenueEGP'];
    });
    foreach ($rows as $i => $row) {
        $rows[$i]['rank'] = $i + 1;
    }
    return $rows;
}

/** '' when unrestricted (owner, no branch filter), else an IN clause. */
function profitScopeClause($column, $scopeIds, &$params)
{
    if ($scopeIds === null) { return ''; }
    foreach ($scopeIds as $bid) { $params[] = (int)$bid; }
    return ' AND ' . $column . ' IN (' . inPlaceholders($scopeIds) . ')';
}

function profitAttributionNotes()
{
    return [
        'الإيراد والرحلات والكيلومترات من الحركات المقفلة فقط بتاريخ الحركة — الحركات الجارية والملغاة لا تدخل في الربحية.',
        'العمولة بالجنيه هي المسجلة عند إقفال الحركة، وتعديل العمولة اليدوي لمجموعة (وردية + سيارة + سائق) بتاريخ ورديتها يحل محل عمولتها التلقائية بالجنيه — نفس قاعدة كشف الإيراد — ولا يُضاف فوقها.',
        'البنزين والكارتة والباركينج والمصروفات الأخرى من مصروفات الوردية المسجلة لكل (وردية + سيارة + سائق) بتاريخ الوردية، وتُنسب للسيارة والسائق وفرع الوردية.',
        'الصيانة بتاريخ تسجيلها على السيارة وفرعها الحالي، ولا تُوزَّع على السائقين لأن سجل الصيانة لا يحمل سائقاً — صافي السائق قبل خصم الصيانة.',
        'إيراد وعمولات الدولار واليورو تظهر منفصلة ولا تدخل في صافي الجنيه، لعدم وجود سعر صرف معتمد في النظام.',
        'إيراد/كم = إيراد الجنيه للرحلات ذات كيلومترات صالحة مقسوماً على كيلومتراتها — وبدون كيلومترات صالحة يظهر «—» بدل أي تخمين.',
    ];
}

function actionReportsProfitability($user)
{
    requirePerm($user, 'reports.view');
    if (isMaintenance($user)) {
        failForbidden('البيانات المالية والربحية لا تظهر لدور مسؤول الصيانة');
    }
    $g = $_GET;
    $month = vStr($g, ['month'], 'الشهر', false, 7, '');
    $from = null;
    $to = null;
    if ($month !== '') {
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            failValidation('الشهر غير صالح — الصيغة المطلوبة YYYY-MM');
        }
        $first = DateTime::createFromFormat('Y-m-d', $month . '-01');
        if ($first === false) {
            failValidation('الشهر غير صالح — الصيغة المطلوبة YYYY-MM');
        }
        $from = $first->format('Y-m-d');
        $to = $first->format('Y-m-t');
    } else {
        $from = vDate($g, ['from'], 'من تاريخ', false, null);
        $to = vDate($g, ['to'], 'إلى تاريخ', false, null);
        if ($from === null && $to === null) {
            $month = date('Y-m');
            $first = DateTime::createFromFormat('Y-m-d', $month . '-01');
            $from = $first->format('Y-m-d');
            $to = $first->format('Y-m-t');
        } elseif ($from === null || $to === null) {
            failValidation('للفترة المخصصة حدّد تاريخ البداية والنهاية معاً');
        }
    }
    if ($from > $to) {
        failValidation('تاريخ البداية بعد تاريخ النهاية');
    }
    $spanDays = (int)((strtotime($to) - strtotime($from)) / 86400);
    if ($spanDays > 1827) {
        failValidation('الفترة أطول من خمس سنوات — اختر فترة أقصر');
    }
    $branchId = vInt($g, ['branch_id', 'branchId'], 'الفرع', false, 1);
    if ($branchId !== null) { requireBranchAccess($user, $branchId); }

    /* Branch scope: owner unrestricted unless filtered; anyone else is
       limited to linked branches (supervisor rule), filter narrows it. */
    $scopeIds = null;
    if (!isOwner($user)) {
        $scopeIds = $user['branch_ids'];
        if ($branchId !== null) { $scopeIds = [$branchId]; }
    } elseif ($branchId !== null) {
        $scopeIds = [$branchId];
    }

    $cars = [];
    $drivers = [];
    $branches = [];
    $scopeEmpty = $scopeIds !== null && empty($scopeIds);

    if (!$scopeEmpty) {
        /* 1) Closed movements grouped per (shift, car, driver, currency)
              so a manual commission adjustment can replace the group's
              automatic EGP commission exactly like the revenue sheet. */
        $params = [$from, $to];
        $scope = profitScopeClause('s.branch_id', $scopeIds, $params);
        $hasPayLines = v18TableExists('movement_payments');
        $legacyOnly = $hasPayLines
            ? ' AND NOT EXISTS (SELECT 1 FROM movement_payments mp0'
              . ' WHERE mp0.movement_id = m.id)' : '';
        $moveRows = qAll(
            "SELECT s.branch_id AS branch_id, b.name AS branch_name,
                    m.shift_id, m.car_id, c.plate, c.model,
                    c.branch_id AS car_branch_id, cb.name AS car_branch_name,
                    m.driver_id, d.name AS driver_name,
                    d.branch_id AS driver_branch_id, db.name AS driver_branch_name,
                    m.currency,
                    COUNT(*) AS trips,
                    SUM(CASE WHEN m.km_in IS NOT NULL AND m.km_in >= m.km_out
                             THEN 1 ELSE 0 END) AS trips_with_km,
                    SUM(CASE WHEN m.km_in IS NOT NULL AND m.km_in >= m.km_out
                             THEN m.km_in - m.km_out ELSE 0 END) AS km,
                    SUM(COALESCE(m.price, 0)) AS revenue,
                    SUM(COALESCE(m.commission_amount,
                        COALESCE(m.price, 0) * COALESCE(m.commission_rate, 0) / 100))
                        AS commission,
                    SUM(CASE WHEN m.currency = 'EGP' AND m.km_in IS NOT NULL
                                  AND m.km_in >= m.km_out
                             THEN COALESCE(m.price, 0) ELSE 0 END)
                        AS revenue_egp_with_km
             FROM movements m
             JOIN shifts s ON s.id = m.shift_id
             JOIN branches b ON b.id = s.branch_id
             JOIN cars c ON c.id = m.car_id
             JOIN drivers d ON d.id = m.driver_id
             JOIN branches cb ON cb.id = c.branch_id
             JOIN branches db ON db.id = d.branch_id
             WHERE m.status = 'closed' AND m.move_date BETWEEN ? AND ?" . $scope
             . paidTripClause('m') . $legacyOnly . "
             GROUP BY s.branch_id, b.name, m.shift_id, m.car_id, c.plate,
                      c.model, c.branch_id, cb.name, m.driver_id, d.name,
                      d.branch_id, db.name, m.currency",
            $params);
        if ($hasPayLines) {
            // Split-payment movements: revenue/commission attributed
            // per payment-line currency (commission allocated by line
            // share); trips/km counted once, on the movement's own
            // summary-currency row.
            $params2 = [$from, $to];
            $scope2 = profitScopeClause('s.branch_id', $scopeIds, $params2);
            $lineRows = qAll(
                "SELECT s.branch_id AS branch_id, b.name AS branch_name,
                        m.shift_id, m.car_id, c.plate, c.model,
                        c.branch_id AS car_branch_id, cb.name AS car_branch_name,
                        m.driver_id, d.name AS driver_name,
                        d.branch_id AS driver_branch_id, db.name AS driver_branch_name,
                        mp.currency AS currency,
                        SUM(CASE WHEN mp.currency = m.currency THEN 1 ELSE 0 END) AS trips,
                        SUM(CASE WHEN mp.currency = m.currency
                                  AND m.km_in IS NOT NULL AND m.km_in >= m.km_out
                                 THEN 1 ELSE 0 END) AS trips_with_km,
                        SUM(CASE WHEN mp.currency = m.currency
                                  AND m.km_in IS NOT NULL AND m.km_in >= m.km_out
                                 THEN m.km_in - m.km_out ELSE 0 END) AS km,
                        SUM(mp.amt) AS revenue,
                        SUM(COALESCE(m.commission_amount,
                            COALESCE(m.price, 0) * COALESCE(m.commission_rate, 0) / 100)
                            * mp.amt / NULLIF(m.price, 0)) AS commission,
                        SUM(CASE WHEN mp.currency = 'EGP' AND m.km_in IS NOT NULL
                                      AND m.km_in >= m.km_out
                                 THEN mp.amt ELSE 0 END) AS revenue_egp_with_km
                 FROM movements m
                 JOIN (SELECT movement_id, currency, SUM(amount) AS amt
                       FROM movement_payments GROUP BY movement_id, currency) mp
                      ON mp.movement_id = m.id
                 JOIN shifts s ON s.id = m.shift_id
                 JOIN branches b ON b.id = s.branch_id
                 JOIN cars c ON c.id = m.car_id
                 JOIN drivers d ON d.id = m.driver_id
                 JOIN branches cb ON cb.id = c.branch_id
                 JOIN branches db ON db.id = d.branch_id
                 WHERE m.status = 'closed' AND m.move_date BETWEEN ? AND ?" . $scope2
                 . paidTripClause('m') . "
                 GROUP BY s.branch_id, b.name, m.shift_id, m.car_id, c.plate,
                          c.model, c.branch_id, cb.name, m.driver_id, d.name,
                          d.branch_id, db.name, mp.currency",
                $params2);
            $moveRows = array_merge($moveRows, $lineRows);
        }

        $groups = [];
        foreach ($moveRows as $r) {
            $key = (int)$r['shift_id'] . '|' . (int)$r['car_id'] . '|' . (int)$r['driver_id'];
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'branchId' => (int)$r['branch_id'],
                    'branchName' => (string)$r['branch_name'],
                    'carId' => (int)$r['car_id'],
                    'plate' => (string)$r['plate'],
                    'model' => (string)$r['model'],
                    'carBranchId' => (int)$r['car_branch_id'],
                    'carBranchName' => (string)$r['car_branch_name'],
                    'driverId' => (int)$r['driver_id'],
                    'driverName' => (string)$r['driver_name'],
                    'driverBranchId' => (int)$r['driver_branch_id'],
                    'driverBranchName' => (string)$r['driver_branch_name'],
                    'trips' => 0, 'tripsWithKm' => 0, 'km' => 0.0,
                    'revenueEGP' => 0.0, 'revenueUSD' => 0.0, 'revenueEUR' => 0.0,
                    'revenueEgpWithKm' => 0.0,
                    'commissionEGP' => 0.0, 'commissionUSD' => 0.0,
                    'commissionEUR' => 0.0,
                ];
            }
            $groups[$key]['trips'] += (int)$r['trips'];
            $groups[$key]['tripsWithKm'] += (int)$r['trips_with_km'];
            $groups[$key]['km'] += (float)$r['km'];
            $groups[$key]['revenueEgpWithKm'] += (float)$r['revenue_egp_with_km'];
            if ($r['currency'] === 'USD') {
                $groups[$key]['revenueUSD'] += (float)$r['revenue'];
                $groups[$key]['commissionUSD'] += (float)$r['commission'];
            } elseif ($r['currency'] === 'EUR') {
                $groups[$key]['revenueEUR'] += (float)$r['revenue'];
                $groups[$key]['commissionEUR'] += (float)$r['commission'];
            } else {
                $groups[$key]['revenueEGP'] += (float)$r['revenue'];
                $groups[$key]['commissionEGP'] += (float)$r['commission'];
            }
        }

        /* 2) Manual commission adjustments (dated by shift_date). One
              replaces its group's automatic EGP commission; a leftover
              adjustment is a standalone recorded commission cost. */
        $params = [$from, $to];
        $scope = profitScopeClause('s.branch_id', $scopeIds, $params);
        $adjRows = qAll(
            "SELECT s.branch_id AS branch_id, b.name AS branch_name,
                    ca.shift_id, ca.car_id, c.plate, c.model,
                    c.branch_id AS car_branch_id, cb.name AS car_branch_name,
                    ca.driver_id, d.name AS driver_name,
                    d.branch_id AS driver_branch_id, db.name AS driver_branch_name,
                    ca.amount
             FROM commission_adjustments ca
             JOIN shifts s ON s.id = ca.shift_id
             JOIN branches b ON b.id = s.branch_id
             JOIN cars c ON c.id = ca.car_id
             JOIN drivers d ON d.id = ca.driver_id
             JOIN branches cb ON cb.id = c.branch_id
             JOIN branches db ON db.id = d.branch_id
             WHERE s.shift_date BETWEEN ? AND ?" . $scope,
            $params);
        foreach ($adjRows as $r) {
            $key = (int)$r['shift_id'] . '|' . (int)$r['car_id'] . '|' . (int)$r['driver_id'];
            if (isset($groups[$key])) {
                $groups[$key]['commissionEGP'] = (float)$r['amount'];
            } elseif ((float)$r['amount'] != 0.0) {
                $groups[$key] = [
                    'branchId' => (int)$r['branch_id'],
                    'branchName' => (string)$r['branch_name'],
                    'carId' => (int)$r['car_id'],
                    'plate' => (string)$r['plate'],
                    'model' => (string)$r['model'],
                    'carBranchId' => (int)$r['car_branch_id'],
                    'carBranchName' => (string)$r['car_branch_name'],
                    'driverId' => (int)$r['driver_id'],
                    'driverName' => (string)$r['driver_name'],
                    'driverBranchId' => (int)$r['driver_branch_id'],
                    'driverBranchName' => (string)$r['driver_branch_name'],
                    'trips' => 0, 'tripsWithKm' => 0, 'km' => 0.0,
                    'revenueEGP' => 0.0, 'revenueUSD' => 0.0, 'revenueEUR' => 0.0,
                    'revenueEgpWithKm' => 0.0,
                    'commissionEGP' => (float)$r['amount'],
                    'commissionUSD' => 0.0, 'commissionEUR' => 0.0,
                ];
            }
        }

        foreach ($groups as $grp) {
            $ck = profitEnsureEntry($cars, $grp['carId'], $grp['plate'],
                $grp['model'], $grp['carBranchId'], $grp['carBranchName']);
            profitAddGroup($cars[$ck], $grp);
            $dk = profitEnsureEntry($drivers, $grp['driverId'], $grp['driverName'],
                '', $grp['driverBranchId'], $grp['driverBranchName']);
            profitAddGroup($drivers[$dk], $grp);
            $bk = profitEnsureEntry($branches, $grp['branchId'], $grp['branchName'],
                '', $grp['branchId'], $grp['branchName']);
            profitAddGroup($branches[$bk], $grp);
        }

        /* 3) Shift expenses per (shift, car, driver), by shift_date. */
        $params = [$from, $to];
        $scope = profitScopeClause('s.branch_id', $scopeIds, $params);
        $expRows = qAll(
            "SELECT s.branch_id AS branch_id, b.name AS branch_name,
                    se.car_id, c.plate, c.model, c.branch_id AS car_branch_id,
                    cb.name AS car_branch_name,
                    se.driver_id, d.name AS driver_name,
                    d.branch_id AS driver_branch_id, db.name AS driver_branch_name,
                    SUM(se.tolls) AS tolls, SUM(se.parking) AS parking,
                    SUM(se.fuel) AS fuel, SUM(se.other) AS other
             FROM shift_expenses se
             JOIN shifts s ON s.id = se.shift_id
             JOIN branches b ON b.id = s.branch_id
             JOIN cars c ON c.id = se.car_id
             JOIN drivers d ON d.id = se.driver_id
             JOIN branches cb ON cb.id = c.branch_id
             JOIN branches db ON db.id = d.branch_id
             WHERE s.shift_date BETWEEN ? AND ?" . $scope . "
             GROUP BY s.branch_id, b.name, se.car_id, c.plate, c.model,
                      c.branch_id, cb.name, se.driver_id, d.name, d.branch_id, db.name",
            $params);
        foreach ($expRows as $r) {
            if ((float)$r['fuel'] == 0.0 && (float)$r['tolls'] == 0.0
                && (float)$r['parking'] == 0.0 && (float)$r['other'] == 0.0) {
                continue;
            }
            $ck = profitEnsureEntry($cars, $r['car_id'], $r['plate'],
                $r['model'], $r['car_branch_id'], $r['car_branch_name']);
            $dk = profitEnsureEntry($drivers, $r['driver_id'], $r['driver_name'],
                '', $r['driver_branch_id'], $r['driver_branch_name']);
            $bk = profitEnsureEntry($branches, $r['branch_id'], $r['branch_name'],
                '', $r['branch_id'], $r['branch_name']);
            foreach (['fuel', 'tolls', 'parking', 'other'] as $field) {
                $cars[$ck][$field] += (float)$r[$field];
                $drivers[$dk][$field] += (float)$r[$field];
                $branches[$bk][$field] += (float)$r[$field];
            }
        }

        /* 4) Maintenance by record_date: car + car's current branch,
              never allocated to a driver. */
        $params = [$from, $to];
        $scope = profitScopeClause('c.branch_id', $scopeIds, $params);
        $maintRows = qAll(
            "SELECT mr.car_id, c.plate, c.model, c.branch_id AS car_branch_id,
                    b.name AS branch_name,
                    SUM(mr.cost) AS cost, COUNT(*) AS records
             FROM maintenance_records mr
             JOIN cars c ON c.id = mr.car_id
             JOIN branches b ON b.id = c.branch_id
             WHERE mr.record_date BETWEEN ? AND ?" . $scope . "
             GROUP BY mr.car_id, c.plate, c.model, c.branch_id, b.name",
            $params);
        foreach ($maintRows as $r) {
            $ck = profitEnsureEntry($cars, $r['car_id'], $r['plate'],
                $r['model'], $r['car_branch_id'], $r['branch_name']);
            $cars[$ck]['maintenance'] += (float)$r['cost'];
            $cars[$ck]['maintenanceCount'] += (int)$r['records'];
            $bk = profitEnsureEntry($branches, $r['car_branch_id'],
                $r['branch_name'], '', $r['car_branch_id'], $r['branch_name']);
            $branches[$bk]['maintenance'] += (float)$r['cost'];
            $branches[$bk]['maintenanceCount'] += (int)$r['records'];
        }
    }

    /* Company totals come from the branch dimension (it carries every
       revenue/expense/maintenance item exactly once). */
    $totalsEntry = profitBlankEntry(0, 'الإجمالي', '', null, '');
    foreach ($branches as $entry) {
        profitAddGroup($totalsEntry, $entry);
        foreach (['fuel', 'tolls', 'parking', 'other', 'maintenance'] as $field) {
            $totalsEntry[$field] += (float)$entry[$field];
        }
        $totalsEntry['maintenanceCount'] += (int)$entry['maintenanceCount'];
    }
    $totals = profitFinalizeEntry($totalsEntry, true);
    unset($totals['id'], $totals['name'], $totals['sub'],
          $totals['branchId'], $totals['branchName']);

    $hasData = !empty($cars) || !empty($drivers) || !empty($branches);
    $monthOut = null;
    if ($month !== '') { $monthOut = $month; }
    $branchOut = null;
    if ($branchId !== null) { $branchOut = (string)$branchId; }

    out([
        'from' => $from,
        'to' => $to,
        'month' => $monthOut,
        'branchId' => $branchOut,
        'scopeEmpty' => $scopeEmpty,
        'hasData' => $hasData,
        'totals' => $totals,
        'cars' => profitRankEntries($cars, true),
        'branches' => profitRankEntries($branches, true),
        'drivers' => profitRankEntries($drivers, false),
        'attribution' => profitAttributionNotes(),
    ]);
}

/* ------------------------------------------------------------------ demand forecast (Feature 11) */

/** Demand forecast (Feature 11), aggregated server-side from real
 *  movement history only — no schema change / no migration needed:
 *  closed movements already carry move_date + out_time + in_time and
 *  the shift carries the branch.
 *  Method (simple and honest, documented in the UI + 'method'):
 *   - History = CLOSED movements on complete days only: the last
 *     4/8/12 weeks ending yesterday. Today is a partial day and is
 *     excluded so it cannot drag a weekday average down; open and
 *     cancelled movements never count. Branch = the shift's branch,
 *     hour = the out_time hour.
 *   - A branch's observation period starts at its first closed trip
 *     inside the window and runs to yesterday; later days with zero
 *     trips stay in the averages as real zero-demand days.
 *   - Expected trips for each of the next 7 days (starting tomorrow)
 *     = total trips that started on that weekday during the
 *     observation period / how many times that weekday occurred in
 *     it (same-weekday average). No holidays, events, weather or
 *     trend are modelled — none of that data exists in the system.
 *   - Minimum-data threshold per branch (and for the overall scope):
 *     at least 30 closed movements AND at least 14 history days.
 *     Below it the forecast and the car recommendation are null
 *     (never invented numbers) with the exact shortfall reported,
 *     while the raw heatmap counts and peak slots still show.
 *   - Recommended cars for peak hours = ceil of the highest average
 *     concurrency over all weekday+hour slots, where a slot's average
 *     concurrency is the trips' overlap minutes inside that hour
 *     divided by (weekday occurrences x 60). Only trips with a
 *     usable duration count (in_time after out_time, at most 12h);
 *     the excluded count and the maximum concurrency actually
 *     observed in the basis slot are reported alongside.
 *  RBAC: reports.view required; the maintenance role is denied even
 *  if the permission were granted; a non-owner is scoped to their
 *  linked branches server-side (supervisor rule). */

function demandWeekdayLabels()
{
    return [0 => 'الأحد', 1 => 'الاثنين', 2 => 'الثلاثاء', 3 => 'الأربعاء',
            4 => 'الخميس', 5 => 'الجمعة', 6 => 'السبت'];
}

/** Display order Saturday..Friday (Egyptian week). */
function demandWeekdayOrder()
{
    return [6, 0, 1, 2, 3, 4, 5];
}

function demandBlankUnit($id, $name)
{
    $heat = [];
    for ($dow = 0; $dow < 7; $dow++) {
        $heat[$dow] = array_fill(0, 24, 0);
    }
    return [
        'id' => $id,
        'name' => (string)$name,
        'trips' => 0,
        'firstDate' => null,
        'lastDate' => null,
        'dates' => [],
        'heat' => $heat,
        'weekdayTrips' => array_fill(0, 7, 0),
        'hourTrips' => array_fill(0, 24, 0),
        'invalidHour' => 0,
        'validDuration' => 0,
        'invalidDuration' => 0,
        'intervals' => [],
    ];
}

/** Minutes since midnight for an HH:MM(:SS) string, null when unusable. */
function demandTimeMinutes($value)
{
    if ($value === null) { return null; }
    $value = trim((string)$value);
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/', $value, $m)) {
        return null;
    }
    return (int)$m[1] * 60 + (int)$m[2];
}

function demandAddMovement(&$unit, $row)
{
    $date = dstr($row['move_date']);
    if ($date === null) { return; }
    $ts = strtotime($date);
    if ($ts === false) { return; }
    $dow = (int)date('w', $ts);
    $unit['trips']++;
    $unit['dates'][$date] = true;
    if ($unit['firstDate'] === null || $date < $unit['firstDate']) {
        $unit['firstDate'] = $date;
    }
    if ($unit['lastDate'] === null || $date > $unit['lastDate']) {
        $unit['lastDate'] = $date;
    }
    $unit['weekdayTrips'][$dow]++;
    $outMin = demandTimeMinutes(isset($row['out_time']) ? $row['out_time'] : null);
    if ($outMin === null) {
        $unit['invalidHour']++;
        $unit['invalidDuration']++;
        return;
    }
    $hour = intdiv($outMin, 60);
    $unit['heat'][$dow][$hour]++;
    $unit['hourTrips'][$hour]++;
    $inMin = demandTimeMinutes(isset($row['in_time']) ? $row['in_time'] : null);
    $duration = null;
    if ($inMin !== null) { $duration = $inMin - $outMin; }
    if ($duration === null || $duration <= 0 || $duration > 720) {
        $unit['invalidDuration']++;
        return;
    }
    $unit['validDuration']++;
    $unit['intervals'][] = [
        'date' => $date, 'dow' => $dow,
        'start' => $outMin, 'end' => $inMin,
    ];
}

/** How many times each weekday occurs in [$from, $to] inclusive. */
function demandWeekdayOccurrences($from, $to)
{
    $occ = array_fill(0, 7, 0);
    if ($from === null || $to === null || $from > $to) { return $occ; }
    $cursor = strtotime($from);
    $end = strtotime($to);
    while ($cursor !== false && $cursor <= $end) {
        $occ[(int)date('w', $cursor)]++;
        $cursor = strtotime('+1 day', $cursor);
    }
    return $occ;
}

/** Average + maximum concurrency inside one weekday+hour slot.
 *  Average = overlap minutes / (occurrences x 60); maximum = the most
 *  trips overlapping at any minute of that slot on a single date. */
function demandSlotConcurrency($unit, $dow, $hour, $occurrences)
{
    $slotStart = $hour * 60;
    $slotEnd = $slotStart + 60;
    $overlapMinutes = 0;
    $byDate = [];
    foreach ($unit['intervals'] as $iv) {
        if ($iv['dow'] !== $dow) { continue; }
        $start = max($iv['start'], $slotStart);
        $end = min($iv['end'], $slotEnd);
        if ($end <= $start) { continue; }
        $overlapMinutes += $end - $start;
        $byDate[$iv['date']][] = [$start, $end];
    }
    $maxConcurrent = 0;
    foreach ($byDate as $clipped) {
        $events = [];
        foreach ($clipped as $pair) {
            $events[] = [$pair[0], 1];
            $events[] = [$pair[1], -1];
        }
        usort($events, function ($a, $b) {
            if ($a[0] !== $b[0]) { return $a[0] <=> $b[0]; }
            return $a[1] <=> $b[1];
        });
        $current = 0;
        foreach ($events as $event) {
            $current += $event[1];
            if ($current > $maxConcurrent) { $maxConcurrent = $current; }
        }
    }
    $avgConcurrent = null;
    if ($occurrences > 0 && $unit['validDuration'] > 0) {
        $avgConcurrent = round($overlapMinutes / ($occurrences * 60), 2);
    }
    return ['avgConcurrent' => $avgConcurrent, 'maxConcurrent' => $maxConcurrent];
}

function demandMethodNotes($weeks)
{
    return [
        'الحساب من الحركات المقفلة فقط في آخر ' . $weeks . ' أسابيع كاملة حتى أمس — اليوم الحالي غير مكتمل فلا يدخل، والحركات الجارية والملغاة لا تدخل أبداً. الفرع هو فرع الوردية، والساعة هي ساعة وقت الخروج.',
        'فترة ملاحظة كل فرع تبدأ من أول رحلة مقفلة مسجلة له داخل الفترة وتمتد حتى أمس، والأيام التالية بلا رحلات تدخل في المتوسط كأيام طلبها صفر كما سُجّلت فعلاً.',
        'المتوقع لكل يوم من الأيام السبعة القادمة = إجمالي الرحلات التي بدأت في نفس اليوم من الأسبوع خلال فترة الملاحظة ÷ عدد مرات تكرار هذا اليوم فيها (متوسط نفس اليوم من الأسبوع). لا تُنمذج الإجازات أو المناسبات أو الطقس أو أي اتجاه صاعد/هابط لعدم وجود بياناتها في النظام، فالفعلي قد يختلف.',
        'لا يظهر توقع ولا توصية سيارات إلا عند 30 حركة مقفلة على الأقل و14 يوم تاريخ على الأقل للفرع نفسه — قبلها تظهر الأعداد الخام الفعلية فقط مع الناقص بالضبط، ولا تُخترع أرقام.',
        'السيارات الموصى بها لساعات الذروة = تقريب لأعلى لمتوسط التزامن الأعلى بين خانات (يوم + ساعة)، ومتوسط تزامن الخانة = دقائق تداخل الرحلات داخل ساعتها ÷ (مرات تكرار اليوم × 60). تُحسب فقط الرحلات ذات مدة صالحة (دخول بعد الخروج وبحد أقصى 12 ساعة) ويظهر عدد المستبعدة وأعلى تزامن لوحظ فعلاً في خانة الأساس.',
    ];
}

function demandFinalizeUnit($unit, $historyEnd, $forecastStart, $minTrips, $minHistoryDays)
{
    $labels = demandWeekdayLabels();
    $order = demandWeekdayOrder();
    $historyDays = 0;
    if ($unit['firstDate'] !== null && $unit['firstDate'] <= $historyEnd) {
        $firstDt = DateTime::createFromFormat('Y-m-d', $unit['firstDate']);
        $endDt = DateTime::createFromFormat('Y-m-d', $historyEnd);
        if ($firstDt !== false && $endDt !== false) {
            $historyDays = (int)$firstDt->diff($endDt)->format('%a') + 1;
        }
    }
    $sufficient = $unit['trips'] >= $minTrips && $historyDays >= $minHistoryDays;
    $occurrences = demandWeekdayOccurrences($unit['firstDate'], $historyEnd);

    $heatmap = [];
    $maxCell = 0;
    foreach ($order as $dow) {
        $cells = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $count = (int)$unit['heat'][$dow][$hour];
            $cells[] = $count;
            if ($count > $maxCell) { $maxCell = $count; }
        }
        $heatmap[] = [
            'dow' => $dow,
            'label' => $labels[$dow],
            'cells' => $cells,
            'total' => (int)$unit['weekdayTrips'][$dow],
            'occurrences' => (int)$occurrences[$dow],
        ];
    }

    $orderIndex = array_flip($order);
    $slots = [];
    for ($dow = 0; $dow < 7; $dow++) {
        for ($hour = 0; $hour < 24; $hour++) {
            $count = (int)$unit['heat'][$dow][$hour];
            if ($count <= 0) { continue; }
            $conc = demandSlotConcurrency($unit, $dow, $hour, (int)$occurrences[$dow]);
            $avgPerOccurrence = null;
            if ($occurrences[$dow] > 0) {
                $avgPerOccurrence = round($count / $occurrences[$dow], 2);
            }
            $sharePct = null;
            if ($unit['trips'] > 0) {
                $sharePct = round($count / $unit['trips'] * 100, 1);
            }
            $slots[] = [
                'dow' => $dow,
                'label' => $labels[$dow],
                'hour' => $hour,
                'hourLabel' => sprintf('%02d:00', $hour),
                'count' => $count,
                'sharePct' => $sharePct,
                'avgPerOccurrence' => $avgPerOccurrence,
                'avgConcurrent' => $conc['avgConcurrent'],
                'maxConcurrent' => $conc['maxConcurrent'],
                'orderIndex' => $orderIndex[$dow],
            ];
        }
    }
    usort($slots, function ($a, $b) {
        if ($a['count'] !== $b['count']) { return $b['count'] <=> $a['count']; }
        if ($a['orderIndex'] !== $b['orderIndex']) {
            return $a['orderIndex'] <=> $b['orderIndex'];
        }
        return $a['hour'] <=> $b['hour'];
    });
    $peakSlots = [];
    foreach (array_slice($slots, 0, 10) as $i => $slot) {
        unset($slot['orderIndex']);
        $slot['rank'] = $i + 1;
        $peakSlots[] = $slot;
    }

    $hourRows = [];
    for ($hour = 0; $hour < 24; $hour++) {
        $count = (int)$unit['hourTrips'][$hour];
        if ($count <= 0) { continue; }
        $avgPerDay = null;
        if ($historyDays > 0) { $avgPerDay = round($count / $historyDays, 2); }
        $hourRows[] = [
            'hour' => $hour,
            'hourLabel' => sprintf('%02d:00', $hour),
            'count' => $count,
            'avgPerDay' => $avgPerDay,
        ];
    }
    usort($hourRows, function ($a, $b) {
        if ($a['count'] !== $b['count']) { return $b['count'] <=> $a['count']; }
        return $a['hour'] <=> $b['hour'];
    });
    $peakHours = array_slice($hourRows, 0, 3);

    $next7 = [];
    $expectedTotal = null;
    $expectedSum = 0.0;
    for ($i = 0; $i < 7; $i++) {
        $date = date('Y-m-d', strtotime($forecastStart . ' +' . $i . ' days'));
        $dow = (int)date('w', strtotime($date));
        $expected = null;
        if ($sufficient && $occurrences[$dow] > 0) {
            $raw = $unit['weekdayTrips'][$dow] / $occurrences[$dow];
            $expected = round($raw, 1);
            $expectedSum += $raw;
        }
        $next7[] = [
            'date' => $date,
            'dow' => $dow,
            'label' => $labels[$dow],
            'weekdayTrips' => (int)$unit['weekdayTrips'][$dow],
            'weekdayOccurrences' => (int)$occurrences[$dow],
            'expectedTrips' => $expected,
        ];
    }
    if ($sufficient) { $expectedTotal = round($expectedSum, 1); }

    $recommendation = [
        'cars' => null,
        'reason' => 'insufficient_data',
        'basisDow' => null,
        'basisLabel' => null,
        'basisHour' => null,
        'basisHourLabel' => null,
        'avgConcurrent' => null,
        'maxConcurrent' => null,
        'validDurationTrips' => (int)$unit['validDuration'],
        'excludedDurationTrips' => (int)$unit['invalidDuration'],
    ];
    if ($sufficient && $unit['validDuration'] <= 0) {
        $recommendation['reason'] = 'no_valid_duration';
    } elseif ($sufficient) {
        /* Basis slot = highest average concurrency over ALL weekday+hour
           slots, including slots with no trip starts (trips that began
           in an earlier hour can still fill this one). */
        $basis = null;
        for ($dow = 0; $dow < 7; $dow++) {
            for ($hour = 0; $hour < 24; $hour++) {
                $conc = demandSlotConcurrency(
                    $unit, $dow, $hour, (int)$occurrences[$dow]);
                if ($conc['avgConcurrent'] === null) { continue; }
                if ($basis === null
                        || $conc['avgConcurrent'] > $basis['avgConcurrent']) {
                    $basis = [
                        'dow' => $dow,
                        'label' => $labels[$dow],
                        'hour' => $hour,
                        'hourLabel' => sprintf('%02d:00', $hour),
                        'avgConcurrent' => $conc['avgConcurrent'],
                        'maxConcurrent' => $conc['maxConcurrent'],
                    ];
                }
            }
        }
        if ($basis === null || $basis['avgConcurrent'] <= 0) {
            $recommendation['reason'] = 'no_valid_duration';
        } else {
            $cars = (int)ceil($basis['avgConcurrent'] - 0.000000001);
            if ($cars < 1) { $cars = 1; }
            $recommendation['cars'] = $cars;
            $recommendation['reason'] = 'ok';
            $recommendation['basisDow'] = $basis['dow'];
            $recommendation['basisLabel'] = $basis['label'];
            $recommendation['basisHour'] = $basis['hour'];
            $recommendation['basisHourLabel'] = $basis['hourLabel'];
            $recommendation['avgConcurrent'] = $basis['avgConcurrent'];
            $recommendation['maxConcurrent'] = $basis['maxConcurrent'];
        }
    }

    $idOut = null;
    if ($unit['id'] !== null) { $idOut = (string)(int)$unit['id']; }
    return [
        'id' => $idOut,
        'name' => $unit['name'],
        'trips' => (int)$unit['trips'],
        'firstDate' => $unit['firstDate'],
        'lastDate' => $unit['lastDate'],
        'historyDays' => $historyDays,
        'activeDays' => count($unit['dates']),
        'sufficient' => $sufficient,
        'missingTrips' => max(0, $minTrips - (int)$unit['trips']),
        'missingHistoryDays' => max(0, $minHistoryDays - $historyDays),
        'invalidHourTrips' => (int)$unit['invalidHour'],
        'validDurationTrips' => (int)$unit['validDuration'],
        'excludedDurationTrips' => (int)$unit['invalidDuration'],
        'heatmap' => $heatmap,
        'maxCell' => $maxCell,
        'peakSlots' => $peakSlots,
        'peakHours' => $peakHours,
        'next7' => $next7,
        'expectedTotal' => $expectedTotal,
        'recommendation' => $recommendation,
    ];
}

function actionReportsDemand($user)
{
    requirePerm($user, 'reports.view');
    if (isMaintenance($user)) {
        failForbidden('توقع الطلب لا يظهر لدور مسؤول الصيانة');
    }
    $weeks = vInt($_GET, ['weeks'], 'عدد الأسابيع', false, 1, 52, 8);
    if (!in_array($weeks, [4, 8, 12], true)) {
        failValidation('عدد الأسابيع يجب أن يكون 4 أو 8 أو 12');
    }
    $branchId = vInt($_GET, ['branch_id', 'branchId'], 'الفرع', false, 1);
    if ($branchId !== null) {
        requireBranchAccess($user, $branchId);
        $branchRow = qOne('SELECT id, name, type FROM branches WHERE id = ?', [$branchId]);
        if ($branchRow === null) { failNotFound('الفرع غير موجود'); }
        if ($branchRow['type'] !== 'hotel') {
            failValidation('توقع الطلب لفروع الفنادق فقط — فرع الكازينو لا تُفتح عليه ورديات');
        }
    }

    $scopeIds = null;
    if (!isOwner($user)) {
        $scopeIds = $user['branch_ids'];
        if ($branchId !== null) { $scopeIds = [$branchId]; }
    } elseif ($branchId !== null) {
        $scopeIds = [$branchId];
    }
    $scopeEmpty = $scopeIds !== null && empty($scopeIds);

    $historyEnd = date('Y-m-d', strtotime('-1 day'));
    $windowStart = date('Y-m-d', strtotime($historyEnd . ' -' . ($weeks * 7 - 1) . ' days'));
    $forecastStart = date('Y-m-d', strtotime('+1 day'));
    $forecastEnd = date('Y-m-d', strtotime($forecastStart . ' +6 days'));
    $minTrips = 30;
    $minHistoryDays = 14;

    $overall = demandBlankUnit(null, 'الإجمالي');
    $branchUnits = [];
    if (!$scopeEmpty) {
        $branchParams = [];
        $branchScope = profitScopeClause('b.id', $scopeIds, $branchParams);
        $branchRows = qAll(
            "SELECT b.id, b.name FROM branches b WHERE b.type = 'hotel'"
                . $branchScope . ' ORDER BY b.id',
            $branchParams);
        foreach ($branchRows as $r) {
            $branchUnits[(int)$r['id']] = demandBlankUnit((int)$r['id'], (string)$r['name']);
        }

        $params = [$windowStart, $historyEnd];
        $scope = profitScopeClause('s.branch_id', $scopeIds, $params);
        $moveRows = qAll(
            "SELECT s.branch_id AS branch_id, b.name AS branch_name,
                    m.move_date, m.out_time, m.in_time
             FROM movements m
             JOIN shifts s ON s.id = m.shift_id
             JOIN branches b ON b.id = s.branch_id
             WHERE m.status = 'closed' AND m.move_date BETWEEN ? AND ?" . $scope
             . paidTripClause('m') . "
             ORDER BY m.move_date, m.id",
            $params);
        foreach ($moveRows as $r) {
            $bid = (int)$r['branch_id'];
            if (!isset($branchUnits[$bid])) {
                $branchUnits[$bid] = demandBlankUnit($bid, (string)$r['branch_name']);
            }
            demandAddMovement($branchUnits[$bid], $r);
            demandAddMovement($overall, $r);
        }
    }

    $branches = [];
    foreach ($branchUnits as $unit) {
        $branches[] = demandFinalizeUnit(
            $unit, $historyEnd, $forecastStart, $minTrips, $minHistoryDays);
    }
    $overallOut = demandFinalizeUnit(
        $overall, $historyEnd, $forecastStart, $minTrips, $minHistoryDays);

    $branchOut = null;
    if ($branchId !== null) { $branchOut = (string)$branchId; }
    out([
        'weeks' => $weeks,
        'windowStart' => $windowStart,
        'historyEnd' => $historyEnd,
        'forecastFrom' => $forecastStart,
        'forecastTo' => $forecastEnd,
        'branchId' => $branchOut,
        'scopeEmpty' => $scopeEmpty,
        'hasData' => $overallOut['trips'] > 0,
        'thresholds' => ['minTrips' => $minTrips, 'minHistoryDays' => $minHistoryDays],
        'overall' => $overallOut,
        'branches' => $branches,
        'method' => demandMethodNotes($weeks),
    ]);
}

/* ------------------------------------------------------------------ morning report (Feature 12) */

/** Morning report for the manager (Feature 12), aggregated server-side
 *  from existing tables only — no schema change / no migration.
 *  Semantics (also returned in 'notes' and shown in the UI):
 *   - Revenue / trips / attendance describe the chosen report date
 *     (default yesterday; a future date is refused, today is allowed
 *     and labelled incomplete).
 *   - Custody, safe, receivables, open alerts, today's bookings and
 *     cars out describe the moment the report is generated, and are
 *     labelled as such — they are a current snapshot, not history.
 *   - Revenue = CLOSED movements by move_date, branch = shift branch.
 *     EGP is split by payment method; USD/EUR stay separate (no FX).
 *   - Custody per branch = expected custody of its open shifts; with
 *     no open shift it is the carried custody BALANCE of the last
 *     closed shift (custodyBalanceFromRow — the balance that rolls
 *     into the next shift, possibly negative; NOT the physically
 *     counted cash), never a fake zero. The safe balance
 *     is owner-only: a supervisor gets safe=null, not a number.
 *   - Receivables = unpaid remainder now, casino amounts attributed
 *     to the casino branch matching the movement casino_code (the
 *     Feature 10 rule); aging buckets as of today.
 *   - Absent = an active roster employee with no check-in recorded
 *     that day (there is no leave/holiday schedule in the system, so
 *     the UI says «بدون تسجيل حضور», not a proven absence).
 *   - Maintenance due = active car, service_every > 0 and odometer
 *     at/past last_service_km + service_every (the existing rule).
 *  RBAC: reports.view required; maintenance is denied financials even
 *  if granted. A supervisor is scoped to linked branches server-side
 *  in every section, and each section additionally respects its own
 *  view permission (custody / receivables / attendance / alerts /
 *  trip_flags / devices / maintenance / bookings / fleet): a section
 *  the caller may not see returns available=false with no numbers,
 *  so the morning report never bypasses a closed permission. The
 *  WhatsApp share is a wa.me link with prefilled text only; automatic
 *  sending needs WhatsApp Business API credentials (upgrade path),
 *  and nothing here pretends a message was sent. */

function morningPayKeys()
{
    return ['cash', 'visa', 'casino', 'room'];
}

function morningBlankPay()
{
    $pay = [];
    foreach (morningPayKeys() as $key) {
        $pay[$key] = ['amount' => 0.0, 'count' => 0];
    }
    return $pay;
}

function morningFinalizePay($pay)
{
    $out = [];
    foreach (morningPayKeys() as $key) {
        $out[$key] = [
            'amount' => num0($pay[$key]['amount']),
            'count' => (int)$pay[$key]['count'],
        ];
    }
    return $out;
}

function morningScopeClause($column, $scopeIds, &$params)
{
    if ($scopeIds === null) { return ''; }
    foreach ($scopeIds as $bid) { $params[] = (int)$bid; }
    return ' AND ' . $column . ' IN (' . inPlaceholders($scopeIds) . ')';
}

function morningMoneyLine($balances)
{
    $parts = [num0($balances['EGP']) . ' ج.م'];
    if ((float)$balances['USD'] != 0.0) {
        $parts[] = num0($balances['USD']) . ' $';
    }
    if ((float)$balances['EUR'] != 0.0) {
        $parts[] = num0($balances['EUR']) . ' €';
    }
    return implode(' + ', $parts);
}

function morningShareText($d)
{
    $lines = [];
    $lines[] = 'تقرير الصباح — Travitell Egypt';
    $lines[] = 'يوم التقرير: ' . $d['reportDate']
        . ' (أُنشئ ' . $d['generatedAt'] . ')';
    $rev = $d['revenue'];
    $lines[] = 'الإيراد: ' . num0($rev['revenueEGP']) . ' ج.م من '
        . (int)$rev['tripsClosed'] . ' رحلة مقفلة';
    if ((float)$rev['revenueUSD'] != 0.0) {
        $lines[] = 'إيراد بالدولار (منفصل): ' . num0($rev['revenueUSD']) . ' $';
    }
    if ((float)$rev['revenueEUR'] != 0.0) {
        $lines[] = 'إيراد باليورو (منفصل): ' . num0($rev['revenueEUR']) . ' €';
    }
    $payParts = [];
    foreach (morningPayKeys() as $key) {
        $amount = $rev['byPay'][$key]['amount'];
        if ((float)$amount != 0.0) {
            $payParts[] = bookingPayAr($key) . ' ' . num0($amount);
        }
    }
    if (!empty($payParts)) {
        $lines[] = 'حسب طريقة الدفع (ج.م): ' . implode(' · ', $payParts);
    }
    foreach ($rev['byBranch'] as $branch) {
        if ((int)$branch['tripsClosed'] > 0) {
            $lines[] = '- ' . $branch['name'] . ': '
                . num0($branch['revenueEGP']) . ' ج.م ('
                . (int)$branch['tripsClosed'] . ' رحلة)';
        }
    }
    if (!empty($d['custody']['available'])) {
        foreach ($d['custody']['branches'] as $branch) {
            if ($branch['balances'] !== null) {
                $lines[] = 'عهدة ' . $branch['name'] . ' الآن: '
                    . morningMoneyLine($branch['balances']);
            }
        }
    }
    if (!empty($d['custody']['safeAvailable'])
        && $d['custody']['safe'] !== null) {
        $lines[] = 'رصيد الخزنة الآن: '
            . morningMoneyLine($d['custody']['safe']['balances']);
    }
    if (!empty($d['receivables']['available'])) {
        $recv = $d['receivables'];
        $lines[] = 'مستحقات غير محصلة الآن: '
            . num0($recv['totalUnpaid']) . ' ج.م ('
            . (int)$recv['count'] . ' مستحق، منها '
            . num0($recv['over30Amount']) . ' ج.م أقدم من 30 يوماً)';
    }
    if (!empty($d['attendance']['available'])) {
        $att = $d['attendance'];
        $lines[] = 'الحضور يوم التقرير: حاضر ' . (int)$att['presentCount']
            . ' · متأخر ' . (int)$att['lateCount']
            . ' · بدون تسجيل حضور ' . (int)$att['absentCount'];
        $lateNames = [];
        foreach (array_slice($att['late'], 0, 10) as $row) {
            $lateNames[] = $row['name'] . ' (' . $row['time'] . ')';
        }
        if (!empty($lateNames)) {
            $lines[] = 'المتأخرون: ' . implode('، ', $lateNames);
        }
        $absentNames = [];
        foreach (array_slice($att['absent'], 0, 10) as $row) {
            $absentNames[] = $row['name'];
        }
        if (!empty($absentNames)) {
            $lines[] = 'بدون تسجيل حضور: ' . implode('، ', $absentNames);
        }
    }
    $alertParts = [];
    $alerts = $d['alerts'];
    if (!empty($alerts['odometer']['available'])) {
        $alertParts[] = 'فرق عداد غير محلول '
            . (int)$alerts['odometer']['unresolved'];
    }
    if (!empty($alerts['tripFlags']['available'])) {
        $alertParts[] = 'رحلات مشبوهة مفتوحة '
            . (int)$alerts['tripFlags']['open'];
    }
    if (!empty($alerts['pendingDevices']['available'])) {
        $alertParts[] = 'أجهزة بانتظار الاعتماد '
            . (int)$alerts['pendingDevices']['count'];
    }
    if (!empty($alerts['pendingAttendance']['available'])) {
        $alertParts[] = 'حضور بانتظار الاعتماد '
            . (int)$alerts['pendingAttendance']['count'];
    }
    if (!empty($alerts['maintenanceDue']['available'])) {
        $alertParts[] = 'صيانة دورية مستحقة '
            . (int)$alerts['maintenanceDue']['count'] . ' سيارة';
    }
    if (!empty($alerts['carried']['available'])
        && (int)$alerts['carried']['count'] > 0) {
        $alertParts[] = 'حركات مرحّلة ما تزال مفتوحة '
            . (int)$alerts['carried']['count']
            . ' (منها ' . (int)$alerts['carried']['overdueCount']
            . ' بره أكتر من 12 ساعة)';
    }
    if (!empty($alertParts)) {
        $lines[] = 'تنبيهات مفتوحة الآن: ' . implode(' · ', $alertParts);
    }
    if (!empty($d['bookingsToday']['available'])) {
        $lines[] = 'حجوزات اليوم (' . $d['bookingsToday']['date'] . '): '
            . (int)$d['bookingsToday']['activeCount'] . ' حجز قائم';
    }
    if (!empty($d['carsOut']['available'])) {
        $lines[] = 'سيارات خارج الفرع الآن: '
            . (int)$d['carsOut']['summary']['out']
            . ' (منها ' . (int)$d['carsOut']['summary']['overdue']
            . ' متأخرة عن موعد الرجوع المتوقع)';
    }
    return implode("\n", $lines);
}

function actionReportsMorning($user)
{
    requirePerm($user, 'reports.view');
    if (isMaintenance($user)) {
        failForbidden('تقرير الصباح والبيانات المالية لا تظهر لدور مسؤول الصيانة');
    }
    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));
    $reportDate = vDate($_GET, ['date'], 'يوم التقرير', false, $yesterday);
    if ($reportDate > $today) {
        failValidation('يوم التقرير لا يمكن أن يكون في المستقبل');
    }
    $owner = isOwner($user);
    $scopeIds = null;
    if (!$owner) { $scopeIds = $user['branch_ids']; }
    $scopeEmpty = $scopeIds !== null && empty($scopeIds);

    $branches = [];
    $branchRows = [];
    if (!$scopeEmpty) {
        $params = [];
        $scope = morningScopeClause('b.id', $scopeIds, $params);
        $branchRows = qAll(
            'SELECT b.* FROM branches b WHERE 1 = 1' . $scope . ' ORDER BY b.id',
            $params);
        foreach ($branchRows as $r) {
            $branches[] = [
                'id' => sid($r['id']),
                'name' => (string)$r['name'],
                'type' => sstr($r['type']),
                'code' => sstr($r['code']),
            ];
        }
    }

    /* ---- revenue / trips for the report date ---- */
    $revenue = [
        'date' => $reportDate,
        'tripsClosed' => 0,
        'tripsOpen' => 0,
        'tripsCancelled' => 0,
        'revenueEGP' => 0,
        'revenueUSD' => 0,
        'revenueEUR' => 0,
        'byPay' => morningFinalizePay(morningBlankPay()),
        'byBranch' => [],
    ];
    if (!$scopeEmpty) {
        $byBranch = [];
        foreach ($branchRows as $r) {
            $byBranch[(int)$r['id']] = [
                'branchId' => sid($r['id']),
                'name' => (string)$r['name'],
                'type' => sstr($r['type']),
                'tripsClosed' => 0,
                'tripsOpen' => 0,
                'tripsCancelled' => 0,
                'revenueEGP' => 0.0,
                'revenueUSD' => 0.0,
                'revenueEUR' => 0.0,
                'pay' => morningBlankPay(),
            ];
        }
        $totals = [
            'tripsClosed' => 0, 'tripsOpen' => 0, 'tripsCancelled' => 0,
            'revenueEGP' => 0.0, 'revenueUSD' => 0.0, 'revenueEUR' => 0.0,
        ];
        $payTotals = morningBlankPay();
        // Trip counts: closed counts paid orders only (free/tourism
        // are not revenue trips); open/cancelled count everything.
        $tripTypeExpr = movementColumnExists('trip_type')
            ? "COALESCE(m.trip_type, 'paid')" : "'paid'";
        $params = [$reportDate];
        $scope = morningScopeClause('s.branch_id', $scopeIds, $params);
        $countRows = qAll(
            'SELECT s.branch_id AS branch_id, m.status, ' . $tripTypeExpr
            . ' AS trip_type, COUNT(*) AS trip_count'
            . ' FROM movements m JOIN shifts s ON s.id = m.shift_id'
            . ' WHERE m.move_date = ?' . $scope
            . ' GROUP BY s.branch_id, m.status, trip_type',
            $params);
        foreach ($countRows as $r) {
            $bid = (int)$r['branch_id'];
            if (!isset($byBranch[$bid])) { continue; }
            $count = (int)$r['trip_count'];
            if ($r['status'] === 'open') {
                $byBranch[$bid]['tripsOpen'] += $count;
                $totals['tripsOpen'] += $count;
            } elseif ($r['status'] === 'cancelled') {
                $byBranch[$bid]['tripsCancelled'] += $count;
                $totals['tripsCancelled'] += $count;
            } elseif ($r['status'] === 'closed' && $r['trip_type'] === 'paid') {
                $byBranch[$bid]['tripsClosed'] += $count;
                $totals['tripsClosed'] += $count;
            }
        }
        // Revenue from payment lines; legacy movements without lines
        // fall back to pay_method/price/currency.
        $hasPayLines = v18TableExists('movement_payments');
        $params = [$reportDate];
        $scope = morningScopeClause('s.branch_id', $scopeIds, $params);
        $rows = qAll(
            'SELECT s.branch_id AS branch_id, m.currency,'
            . ' m.pay_method, COUNT(*) AS trip_count,'
            . ' COALESCE(SUM(m.price), 0) AS amount'
            . ' FROM movements m JOIN shifts s ON s.id = m.shift_id'
            . " WHERE m.move_date = ? AND m.status = 'closed'" . $scope
            . paidTripClause('m')
            . ($hasPayLines
                ? ' AND NOT EXISTS (SELECT 1 FROM movement_payments mp0'
                  . ' WHERE mp0.movement_id = m.id)' : '')
            . ' GROUP BY s.branch_id, m.currency, m.pay_method',
            $params);
        if ($hasPayLines) {
            $params = [$reportDate];
            $scope = morningScopeClause('s.branch_id', $scopeIds, $params);
            $lineRows = qAll(
                'SELECT s.branch_id AS branch_id, mp.currency AS currency,'
                . ' mp.method AS pay_method, COUNT(DISTINCT m.id) AS trip_count,'
                . ' COALESCE(SUM(mp.amount), 0) AS amount'
                . ' FROM movements m JOIN shifts s ON s.id = m.shift_id'
                . ' JOIN movement_payments mp ON mp.movement_id = m.id'
                . " WHERE m.move_date = ? AND m.status = 'closed'" . $scope
                . paidTripClause('m')
                . ' GROUP BY s.branch_id, mp.currency, mp.method',
                $params);
            $rows = array_merge($rows, $lineRows);
        }
        foreach ($rows as $r) {
            $bid = (int)$r['branch_id'];
            if (!isset($byBranch[$bid])) { continue; }
            $count = (int)$r['trip_count'];
            $amount = (float)$r['amount'];
            if ($r['currency'] === 'USD') {
                $byBranch[$bid]['revenueUSD'] += $amount;
                $totals['revenueUSD'] += $amount;
            } elseif ($r['currency'] === 'EUR') {
                $byBranch[$bid]['revenueEUR'] += $amount;
                $totals['revenueEUR'] += $amount;
            } else {
                $byBranch[$bid]['revenueEGP'] += $amount;
                $totals['revenueEGP'] += $amount;
                $payKey = normalizePayMethod($r['pay_method']);
                if (isset($payTotals[$payKey])) {
                    $payTotals[$payKey]['amount'] += $amount;
                    $payTotals[$payKey]['count'] += $count;
                    $byBranch[$bid]['pay'][$payKey]['amount'] += $amount;
                    $byBranch[$bid]['pay'][$payKey]['count'] += $count;
                }
            }
        }
        $branchOut = [];
        foreach ($byBranch as $entry) {
            $pay = $entry['pay'];
            unset($entry['pay']);
            $entry['revenueEGP'] = num0($entry['revenueEGP']);
            $entry['revenueUSD'] = num0($entry['revenueUSD']);
            $entry['revenueEUR'] = num0($entry['revenueEUR']);
            $entry['byPay'] = morningFinalizePay($pay);
            $branchOut[] = $entry;
        }
        $revenue['tripsClosed'] = $totals['tripsClosed'];
        $revenue['tripsOpen'] = $totals['tripsOpen'];
        $revenue['tripsCancelled'] = $totals['tripsCancelled'];
        $revenue['revenueEGP'] = num0($totals['revenueEGP']);
        $revenue['revenueUSD'] = num0($totals['revenueUSD']);
        $revenue['revenueEUR'] = num0($totals['revenueEUR']);
        $revenue['byPay'] = morningFinalizePay($payTotals);
        $revenue['byBranch'] = $branchOut;
    }

    /* ---- custody per branch now + safe (owner only) ---- */
    $custody = ['available' => false, 'safeAvailable' => $owner,
                'safe' => null];
    if (!$scopeEmpty && hasPerm($user, 'custody.view')) {
        $openByBranch = [];
        $params = [];
        $scope = morningScopeClause('s.branch_id', $scopeIds, $params);
        $openRows = qAll(
            'SELECT s.*, sup.name AS supervisor_name FROM shifts s'
            . ' LEFT JOIN users sup ON sup.id = s.supervisor_id'
            . " WHERE s.status = 'open'" . $scope . ' ORDER BY s.branch_id, s.id',
            $params);
        foreach ($openRows as $r) {
            $openByBranch[(int)$r['branch_id']][] = $r;
        }
        $custodyBranches = [];
        $custodyTotals = ['EGP' => 0.0, 'USD' => 0.0, 'EUR' => 0.0];
        foreach ($branchRows as $branch) {
            $bid = (int)$branch['id'];
            $entry = [
                'branchId' => sid($branch['id']),
                'name' => (string)$branch['name'],
                'source' => 'none',
                'balances' => null,
                'openShiftCount' => 0,
                'shifts' => [],
                'lastClosed' => null,
            ];
            if (!empty($openByBranch[$bid])) {
                $balances = ['EGP' => 0.0, 'USD' => 0.0, 'EUR' => 0.0];
                foreach ($openByBranch[$bid] as $shift) {
                    $expected = expectedCustody($shift);
                    foreach (['EGP', 'USD', 'EUR'] as $cur) {
                        $balances[$cur] += (float)$expected[$cur];
                    }
                    $entry['shifts'][] = [
                        'serial' => (int)$shift['serial'],
                        'type' => shiftTypeAr($shift['shift_type']),
                        'date' => dstr($shift['shift_date']),
                        'supervisor' => sstr($shift['supervisor_name']),
                        'balances' => [
                            'EGP' => num0($expected['EGP']),
                            'USD' => num0($expected['USD']),
                            'EUR' => num0($expected['EUR']),
                        ],
                    ];
                }
                $entry['source'] = 'open_shifts';
                $entry['openShiftCount'] = count($openByBranch[$bid]);
                $entry['balances'] = [
                    'EGP' => num0($balances['EGP']),
                    'USD' => num0($balances['USD']),
                    'EUR' => num0($balances['EUR']),
                ];
                foreach (['EGP', 'USD', 'EUR'] as $cur) {
                    $custodyTotals[$cur] += $balances[$cur];
                }
            } else {
                $last = qOne(
                    'SELECT s.*, sup.name AS supervisor_name,'
                    . ' rec.name AS receiver_name FROM shifts s'
                    . ' LEFT JOIN users sup ON sup.id = s.supervisor_id'
                    . ' LEFT JOIN users rec ON rec.id = s.receiver_id'
                    . " WHERE s.branch_id = ? AND s.status = 'closed'"
                    . ' ORDER BY s.shift_date DESC, s.serial DESC, s.id DESC'
                    . ' LIMIT 1',
                    [$bid]);
                if ($last !== null) {
                    // Carried custody balance (may be negative: expenses
                    // stay with the custody and roll to the next shift).
                    $balances = custodyBalanceFromRow($last);
                    $entry['source'] = 'last_closed';
                    $entry['balances'] = [
                        'EGP' => num0($balances['EGP']),
                        'USD' => num0($balances['USD']),
                        'EUR' => num0($balances['EUR']),
                    ];
                    $entry['lastClosed'] = [
                        'serial' => (int)$last['serial'],
                        'type' => shiftTypeAr($last['shift_type']),
                        'date' => dstr($last['shift_date']),
                        'supervisor' => sstr($last['supervisor_name']),
                        'receiver' => sstr($last['receiver_name']),
                        'handoverConfirmed' => !empty($last['handover_confirmed_at']),
                    ];
                    foreach (['EGP', 'USD', 'EUR'] as $cur) {
                        $custodyTotals[$cur] += (float)$balances[$cur];
                    }
                }
            }
            $custodyBranches[] = $entry;
        }
        $custody = [
            'available' => true,
            'branches' => $custodyBranches,
            'totals' => [
                'EGP' => num0($custodyTotals['EGP']),
                'USD' => num0($custodyTotals['USD']),
                'EUR' => num0($custodyTotals['EUR']),
            ],
            'safeAvailable' => $owner,
            'safe' => null,
        ];
    }
    if ($owner && !$scopeEmpty) {
        $safeBalances = ['EGP' => 0.0, 'USD' => 0.0, 'EUR' => 0.0];
        $safeCount = 0;
        foreach (qAll('SELECT currency, COUNT(*) AS withdrawal_count,'
                      . ' COALESCE(SUM(amount), 0) AS total'
                      . ' FROM safe_withdrawals GROUP BY currency') as $r) {
            if (isset($safeBalances[$r['currency']])) {
                $safeBalances[$r['currency']] = (float)$r['total'];
            }
            $safeCount += (int)$r['withdrawal_count'];
        }
        $custody['safeAvailable'] = true;
        $custody['safe'] = [
            'balances' => [
                'EGP' => num0($safeBalances['EGP']),
                'USD' => num0($safeBalances['USD']),
                'EUR' => num0($safeBalances['EUR']),
            ],
            'withdrawalsCount' => $safeCount,
        ];
    }

    /* ---- receivables now + aging alerts ---- */
    $receivables = ['available' => false];
    if (!$scopeEmpty && hasPerm($user, 'receivables.view')) {
        $settings = settingsValues();
        $agingAlertDays = (int)$settings['receivables_aging_alert_days'];
        $sql = 'SELECT r.*, COALESCE(cb.id, r.branch_id) AS statement_branch_id,'
            . ' sb.name AS statement_branch_name,'
            . ' sb.receivables_alert_threshold_egp AS threshold_egp,'
            . ' COALESCE(paid.paid_total, 0) AS paid_total'
            . ' FROM receivables r'
            . ' JOIN movements m ON m.id = r.movement_id'
            . " LEFT JOIN branches cb ON r.party_type = 'casino'"
            . ' AND cb.type = \'casino\' AND cb.code = ' . recvCasinoExpr()
            . ' LEFT JOIN branches sb ON sb.id = COALESCE(cb.id, r.branch_id)'
            . ' LEFT JOIN (SELECT receivable_id, SUM(amount) AS paid_total'
            . ' FROM receivable_payments GROUP BY receivable_id) paid'
            . ' ON paid.receivable_id = r.id'
            . ' WHERE 1 = 1' . paidTripClause('m');
        $params = [];
        if ($scopeIds !== null) {
            $sql .= ' AND (r.branch_id IN (' . inPlaceholders($scopeIds) . ')'
                . ' OR COALESCE(cb.id, r.branch_id) IN ('
                . inPlaceholders($scopeIds) . '))';
            $params = array_merge($scopeIds, $scopeIds);
        }
        $sql .= ' ORDER BY r.receivable_date, r.id';
        $aging = [
            'current' => ['amount' => 0.0, 'count' => 0],
            'd1_30' => ['amount' => 0.0, 'count' => 0],
            'd31_60' => ['amount' => 0.0, 'count' => 0],
            'over60' => ['amount' => 0.0, 'count' => 0],
        ];
        $byPartyType = [
            'room' => ['amount' => 0.0, 'count' => 0],
            'casino' => ['amount' => 0.0, 'count' => 0],
        ];
        $recvBranches = [];
        $totalUnpaid = 0.0;
        $unpaidCount = 0;
        $over30Amount = 0.0;
        $over30Count = 0;
        $oldestDate = null;
        $todayTs = strtotime($today);
        foreach (qAll($sql, $params) as $r) {
            $remaining = round((float)$r['amount'] - (float)$r['paid_total'], 2);
            if ($remaining <= 0.005) { continue; }
            $ageDays = (int)floor(($todayTs - strtotime($r['receivable_date'])) / 86400);
            if ($ageDays <= 0) { $bucket = 'current'; }
            elseif ($ageDays <= 30) { $bucket = 'd1_30'; }
            elseif ($ageDays <= 60) { $bucket = 'd31_60'; }
            else { $bucket = 'over60'; }
            $aging[$bucket]['amount'] += $remaining;
            $aging[$bucket]['count']++;
            $partyType = normalizePayMethod($r['party_type']);
            if (isset($byPartyType[$partyType])) {
                $byPartyType[$partyType]['amount'] += $remaining;
                $byPartyType[$partyType]['count']++;
            }
            $totalUnpaid += $remaining;
            $unpaidCount++;
            if ($ageDays > 30) {
                $over30Amount += $remaining;
                $over30Count++;
            }
            if ($oldestDate === null) { $oldestDate = dstr($r['receivable_date']); }
            $bid = (int)$r['statement_branch_id'];
            if (!isset($recvBranches[$bid])) {
                $threshold = 0.0;
                if (isset($r['threshold_egp']) && $r['threshold_egp'] !== null) {
                    $threshold = (float)$r['threshold_egp'];
                }
                $recvBranches[$bid] = [
                    'branchId' => (string)$bid,
                    'name' => sstr($r['statement_branch_name']),
                    'balance' => 0.0,
                    'count' => 0,
                    'oldestDate' => dstr($r['receivable_date']),
                    'oldestAgeDays' => $ageDays,
                    'threshold' => $threshold,
                ];
            }
            $recvBranches[$bid]['balance'] += $remaining;
            $recvBranches[$bid]['count']++;
        }
        $recvBranchOut = [];
        $thresholdAlertCount = 0;
        $agingAlertCount = 0;
        foreach ($recvBranches as $entry) {
            $thresholdExceeded = $entry['threshold'] > 0
                && $entry['balance'] > $entry['threshold'];
            $agingExceeded = $agingAlertDays > 0
                && $entry['oldestAgeDays'] > $agingAlertDays;
            if ($thresholdExceeded) { $thresholdAlertCount++; }
            if ($agingExceeded) { $agingAlertCount++; }
            $entry['balance'] = num0($entry['balance']);
            $entry['threshold'] = num0($entry['threshold']);
            $entry['thresholdExceeded'] = $thresholdExceeded;
            $entry['agingExceeded'] = $agingExceeded;
            $recvBranchOut[] = $entry;
        }
        usort($recvBranchOut, function ($a, $b) {
            return (float)$b['balance'] <=> (float)$a['balance'];
        });
        $agingOut = [];
        foreach (['current', 'd1_30', 'd31_60', 'over60'] as $bucket) {
            $agingOut[$bucket] = [
                'amount' => num0($aging[$bucket]['amount']),
                'count' => (int)$aging[$bucket]['count'],
            ];
        }
        $partyOut = [];
        foreach (['room', 'casino'] as $partyType) {
            $partyOut[$partyType] = [
                'amount' => num0($byPartyType[$partyType]['amount']),
                'count' => (int)$byPartyType[$partyType]['count'],
            ];
        }
        $oldestAgeDays = null;
        if ($oldestDate !== null) {
            $oldestAgeDays = (int)floor(($todayTs - strtotime($oldestDate)) / 86400);
        }
        $receivables = [
            'available' => true,
            'asOf' => $today,
            'totalUnpaid' => num0($totalUnpaid),
            'count' => $unpaidCount,
            'over30Amount' => num0($over30Amount),
            'over30Count' => $over30Count,
            'oldestDate' => $oldestDate,
            'oldestAgeDays' => $oldestAgeDays,
            'aging' => $agingOut,
            'byPartyType' => $partyOut,
            'branches' => $recvBranchOut,
            'agingAlertDays' => $agingAlertDays,
            'thresholdAlertCount' => $thresholdAlertCount,
            'agingAlertCount' => $agingAlertCount,
        ];
    }

    /* ---- attendance on the report date ---- */
    $attendance = ['available' => false, 'date' => $reportDate];
    if (!$scopeEmpty && hasPerm($user, 'attendance.view')) {
        $roster = attendanceRoster($user);
        $rosterIds = [];
        foreach ($roster as $row) { $rosterIds[] = (int)$row['id']; }
        $firstIn = [];
        if (!empty($rosterIds)) {
            $where = ['DATE(a.recorded_at) = ?', "a.status <> 'rejected'",
                      'a.user_id IN (' . inPlaceholders($rosterIds) . ')'];
            $params = array_merge([$reportDate], $rosterIds);
            if (!$owner && !empty($user['branch_ids'])) {
                $where[] = '(a.branch_id IN ('
                    . inPlaceholders($user['branch_ids'])
                    . ') OR a.user_id = ? OR a.branch_id IS NULL)';
                $params = array_merge($params, $user['branch_ids'],
                                      [(int)$user['id']]);
            }
            $rows = qAll(
                'SELECT a.*, b.name AS branch_name FROM attendance_records a'
                . ' LEFT JOIN branches b ON b.id = a.branch_id'
                . ' WHERE ' . implode(' AND ', $where)
                . ' ORDER BY a.recorded_at, a.id',
                $params);
            foreach ($rows as $r) {
                if ($r['type'] !== 'check_in') { continue; }
                $uid = (int)$r['user_id'];
                if (!isset($firstIn[$uid])) { $firstIn[$uid] = $r; }
            }
        }
        $late = [];
        $absent = [];
        $presentCount = 0;
        foreach ($roster as $row) {
            $uid = (int)$row['id'];
            if (!isset($firstIn[$uid])) {
                $absent[] = [
                    'userId' => sid($row['id']),
                    'name' => (string)$row['name'],
                    'role' => sstr($row['role']),
                ];
                continue;
            }
            $presentCount++;
            if ((int)$firstIn[$uid]['is_late'] === 1) {
                $late[] = [
                    'userId' => sid($row['id']),
                    'name' => (string)$row['name'],
                    'time' => substr((string)$firstIn[$uid]['recorded_at'], 11, 5),
                    'branchName' => sstr($firstIn[$uid]['branch_name']),
                ];
            }
        }
        $attendance = [
            'available' => true,
            'date' => $reportDate,
            'rosterCount' => count($roster),
            'presentCount' => $presentCount,
            'lateCount' => count($late),
            'absentCount' => count($absent),
            'late' => $late,
            'absent' => $absent,
        ];
    }

    /* ---- open alert counts now ---- */
    $alerts = [
        'odometer' => ['available' => false],
        'tripFlags' => ['available' => false],
        'pendingDevices' => ['available' => false],
        'pendingAttendance' => ['available' => false],
        'maintenanceDue' => ['available' => false],
        'carried' => ['available' => false],
        'totalAvailable' => 0,
        'unavailableCount' => 0,
    ];
    if (!$scopeEmpty && hasPerm($user, 'alerts.view')) {
        $params = [];
        $scope = morningScopeClause('branch_id', $scopeIds, $params);
        $open = 0;
        $acknowledged = 0;
        foreach (qAll('SELECT status, COUNT(*) AS alert_count'
                      . ' FROM odometer_alerts'
                      . " WHERE status <> 'resolved'" . $scope
                      . ' GROUP BY status', $params) as $r) {
            if ($r['status'] === 'open') { $open = (int)$r['alert_count']; }
            if ($r['status'] === 'acknowledged') {
                $acknowledged = (int)$r['alert_count'];
            }
        }
        $alerts['odometer'] = [
            'available' => true,
            'open' => $open,
            'acknowledged' => $acknowledged,
            'unresolved' => $open + $acknowledged,
        ];
    }
    if (!$scopeEmpty && hasPerm($user, 'trip_flags.view')) {
        $params = [];
        $scope = morningScopeClause('branch_id', $scopeIds, $params);
        $alerts['tripFlags'] = [
            'available' => true,
            'open' => (int)qVal(
                'SELECT COUNT(*) FROM trip_flags'
                . " WHERE status = 'open'" . $scope, $params),
        ];
    }
    if (!$scopeEmpty && hasPerm($user, 'devices.view')) {
        $deviceScope = deviceScopeUserIds($user);
        $deviceSql = 'SELECT COUNT(*) FROM user_devices'
            . " WHERE status = 'pending'";
        $deviceParams = [];
        if ($deviceScope !== null) {
            $deviceSql .= ' AND user_id IN ('
                . inPlaceholders($deviceScope) . ')';
            $deviceParams = $deviceScope;
        }
        $alerts['pendingDevices'] = [
            'available' => true,
            'count' => (int)qVal($deviceSql, $deviceParams),
        ];
    }
    if (!$scopeEmpty
        && (hasPerm($user, 'attendance.view')
            || hasPerm($user, 'attendance.manage'))) {
        // The owner sees their OWN pending records in the count too
        // (they still cannot approve their own — attendance.approve
        // refuses self-approval); everyone else's count excludes
        // their own records, which they cannot act on.
        $pendingSql = 'SELECT COUNT(*) FROM attendance_records'
            . " WHERE status = 'pending'";
        $pendingParams = [];
        if (!$owner) {
            $pendingSql .= ' AND user_id <> ?';
            $pendingParams[] = (int)$user['id'];
        }
        if (!$owner && !hasPerm($user, 'attendance.manage')) {
            $pendingSql .= ' AND branch_id IN ('
                . inPlaceholders($user['branch_ids']) . ')';
            $pendingParams = array_merge($pendingParams, $user['branch_ids']);
        }
        $alerts['pendingAttendance'] = [
            'available' => true,
            'count' => (int)qVal($pendingSql, $pendingParams),
        ];
    }
    if (!$scopeEmpty && hasPerm($user, 'maintenance.view')) {
        $params = [];
        $scope = morningScopeClause('c.branch_id', $scopeIds, $params);
        $dueRows = qAll(
            'SELECT c.id, c.plate, c.model, c.branch_id, b.name AS branch_name,'
            . ' c.odometer, c.last_service_km, c.service_every,'
            . ' c.base_status FROM cars c'
            . ' JOIN branches b ON b.id = c.branch_id'
            . ' WHERE c.is_active = 1 AND c.service_every > 0'
            . ' AND c.odometer >= c.last_service_km + c.service_every'
            . $scope . ' ORDER BY c.branch_id, c.plate',
            $params);
        $dueCars = [];
        foreach (array_slice($dueRows, 0, 50) as $r) {
            $dueKm = (float)$r['last_service_km'] + (float)$r['service_every'];
            $dueCars[] = [
                'carId' => sid($r['id']),
                'plate' => sstr($r['plate']),
                'model' => sstr($r['model']),
                'branchId' => sid($r['branch_id']),
                'branchName' => sstr($r['branch_name']),
                'odometer' => num0($r['odometer']),
                'dueKm' => num0($dueKm),
                'overdueKm' => num0((float)$r['odometer'] - $dueKm),
                'baseStatus' => sstr($r['base_status']),
            ];
        }
        // Feature 13: count = every predictive alert item in scope
        // (oil + custom schedules + license/insurance expiry, overdue
        // or inside the warning window); cars list stays the oil-
        // overdue cars for the detail line.
        $predictive = maintenanceAlertItems(
            $owner ? null : $scopeIds, settingsValues());
        $alerts['maintenanceDue'] = [
            'available' => true,
            'count' => count($predictive),
            'overdueCount' => count(array_filter($predictive,
                function ($it) { return $it['status'] === 'overdue'; })),
            'dueSoonCount' => count(array_filter($predictive,
                function ($it) { return $it['status'] === 'due_soon'; })),
            'items' => array_slice($predictive, 0, 50),
            'itemsTruncated' => count($predictive) > 50,
            'cars' => $dueCars,
            'truncated' => count($dueRows) > count($dueCars),
        ];
    }
    /* ---- carried open movements now (migration 19) ---- */
    $carriedMovements = ['available' => false, 'count' => 0,
                         'overdueCount' => 0, 'list' => []];
    if (!$scopeEmpty && ($owner || hasPerm($user, 'shifts.view')
                         || hasPerm($user, 'movements.manage'))) {
        $carriedList = carriedOpenMovements($owner ? null : $scopeIds);
        $carriedOverdue = 0;
        foreach ($carriedList as $cm) {
            if ($cm['overdue']) { $carriedOverdue++; }
        }
        $carriedMovements = [
            'available' => true,
            'count' => count($carriedList),
            'overdueCount' => $carriedOverdue,
            'list' => $carriedList,
        ];
        $alerts['carried'] = [
            'available' => true,
            'count' => count($carriedList),
            'overdueCount' => $carriedOverdue,
        ];
    }
    $alertTotal = 0;
    $unavailable = 0;
    $alertCounts = [
        'odometer' => 'unresolved',
        'tripFlags' => 'open',
        'pendingDevices' => 'count',
        'pendingAttendance' => 'count',
        'maintenanceDue' => 'count',
        'carried' => 'count',
    ];
    foreach ($alertCounts as $key => $field) {
        if (!empty($alerts[$key]['available'])) {
            $alertTotal += (int)$alerts[$key][$field];
        } else {
            $unavailable++;
        }
    }
    $alerts['totalAvailable'] = $alertTotal;
    $alerts['unavailableCount'] = $unavailable;

    /* ---- bookings today ---- */
    $bookingsToday = ['available' => false, 'date' => $today];
    if (!$scopeEmpty && hasPerm($user, 'bookings.view')) {
        $params = [$today];
        $scope = morningScopeClause('b.branch_id', $scopeIds, $params);
        $byStatus = [
            'new' => 0, 'confirmed' => 0, 'assigned' => 0,
            'in_progress' => 0, 'completed' => 0,
            'cancelled' => 0, 'no_show' => 0,
        ];
        foreach (qAll('SELECT b.status, COUNT(*) AS booking_count'
                      . ' FROM bookings b'
                      . ' WHERE DATE(b.pickup_at) = ?' . $scope
                      . ' GROUP BY b.status', $params) as $r) {
            if (isset($byStatus[$r['status']])) {
                $byStatus[$r['status']] = (int)$r['booking_count'];
            }
        }
        $activeCount = $byStatus['new'] + $byStatus['confirmed']
            + $byStatus['assigned'] + $byStatus['in_progress'];
        $listParams = [$today];
        $listScope = morningScopeClause('b.branch_id', $scopeIds, $listParams);
        $listRows = qAll(
            bookingSelectSql()
            . ' WHERE DATE(b.pickup_at) = ?' . $listScope
            . " AND b.status IN ('new', 'confirmed', 'assigned', 'in_progress')"
            . ' ORDER BY b.pickup_at, b.id LIMIT 50',
            $listParams);
        $list = [];
        foreach ($listRows as $r) {
            $shaped = shapeBooking($r);
            $list[] = [
                'id' => $shaped['id'],
                'branchId' => $shaped['branchId'],
                'branchName' => $shaped['branchName'],
                'clientName' => $shaped['clientName'],
                'roomNo' => $shaped['roomNo'],
                'pickupAt' => $shaped['pickupAt'],
                'pickupTime' => $shaped['pickupTime'],
                'from' => $shaped['from'],
                'to' => $shaped['to'],
                'status' => $shaped['status'],
                'statusLbl' => $shaped['statusLbl'],
                'carPlate' => $shaped['carPlate'],
                'driverName' => $shaped['driverName'],
            ];
        }
        $bookingsToday = [
            'available' => true,
            'date' => $today,
            'total' => array_sum($byStatus),
            'activeCount' => $activeCount,
            'byStatus' => $byStatus,
            'list' => $list,
            'truncated' => $activeCount > count($list),
        ];
    }

    /* ---- cars out now ---- */
    $carsOut = ['available' => false];
    if (!$scopeEmpty && hasPerm($user, 'fleet.view')) {
        $fleet = fleetLiveData($user);
        $outList = [];
        foreach ($fleet['out'] as $row) {
            $outList[] = [
                'movementId' => $row['movementId'],
                'plate' => $row['plate'],
                'model' => $row['model'],
                'driverName' => $row['driverName'],
                'branchId' => $row['branchId'],
                'branchName' => $row['branchName'],
                'from' => $row['from'],
                'to' => $row['to'],
                'outAt' => $row['outAt'],
                'outTime' => $row['outTime'],
                'elapsedMinutes' => $row['elapsedMinutes'],
                'expectedReturnAt' => $row['expectedReturnAt'],
                'overdue' => $row['overdue'],
                'overdueMinutes' => $row['overdueMinutes'],
                'hoursOut' => isset($row['hoursOut']) ? $row['hoursOut'] : null,
                'carriedFromShiftId' => isset($row['carriedFromShiftId'])
                    ? $row['carriedFromShiftId'] : null,
                'isCarried' => !empty($row['isCarried']),
                'chainRootId' => isset($row['chainRootId'])
                    ? $row['chainRootId'] : null,
                'chainSeq' => isset($row['chainSeq']) ? $row['chainSeq'] : 1,
                'isChained' => !empty($row['isChained']),
                'lastLocation' => isset($row['lastLocation'])
                    ? $row['lastLocation'] : null,
            ];
        }
        $carsOut = [
            'available' => true,
            'generatedAt' => $fleet['generatedAt'],
            'summary' => $fleet['summary'],
            'out' => $outList,
        ];
    }

    $notes = [
        'الإيراد والرحلات والحضور عن يوم التقرير المختار (الافتراضي أمس) — الإيراد من الحركات المقفلة فقط بتاريخ الحركة وفرع الوردية، والدولار واليورو منفصلان عن الجنيه لعدم وجود سعر صرف معتمد.',
        'العهدة والخزنة والمستحقات والتنبيهات المفتوحة وحجوزات اليوم والسيارات البره لقطة حالية وقت إنشاء التقرير، وليست أرقاماً تاريخية ليوم التقرير.',
        'عهدة الفرع هي المتوقعة في وردياته المفتوحة، وإن لم توجد وردية مفتوحة فهي رصيد العهدة المرحّل من آخر وردية مقفلة (الرصيد الذي يفتح الوردية التالية، وقد يكون بالسالب — وليست النقدية المعدودة فعلياً) — وفرع بلا ورديات أصلاً يظهر بلا رصيد بدل صفر مخترع. رصيد الخزنة للمالك فقط.',
        'المستحقات هي المتبقي غير المحصل الآن، وائتمان الكازينو منسوب لفرع الكازينو المطابق لكود الحركة، والتقادم محسوب حتى اليوم.',
        '«بدون تسجيل حضور» يعني موظفاً نشطاً بلا تسجيل حضور ذلك اليوم — لا يوجد جدول إجازات أو عطلات في النظام، فلا يُقدَّم كغياب مؤكد.',
        'أي قسم صلاحيته مقفولة عن حسابك يظهر «غير متاح بصلاحياتك» بلا أرقام — تقرير الصباح لا يتجاوز صلاحيات العرض الخاصة بكل قسم.',
        'مشاركة واتساب رابط wa.me بنص عربي جاهز تختار فيه المستلم وترسل بنفسك — لا يُرسَل شيء تلقائياً. الترقية: عند تعاقد العميل على حساب WhatsApp Business API ببيانات اعتماد خارجية يمكن إرسال التقرير تلقائياً من الخادم بقالب معتمد.',
    ];
    if ($reportDate === $today) {
        $notes[] = 'يوم التقرير هو اليوم الحالي ولم يكتمل بعد — أرقام الإيراد والحضور جزئية حتى نهاية اليوم.';
    }

    $data = [
        'reportDate' => $reportDate,
        'today' => $today,
        'generatedAt' => date('Y-m-d H:i:s'),
        'scopeEmpty' => $scopeEmpty,
        'isOwner' => $owner,
        'branches' => $branches,
        'revenue' => $revenue,
        'custody' => $custody,
        'receivables' => $receivables,
        'attendance' => $attendance,
        'alerts' => $alerts,
        'carriedMovements' => $carriedMovements,
        'bookingsToday' => $bookingsToday,
        'carsOut' => $carsOut,
        'notes' => $notes,
    ];
    $data['shareText'] = $scopeEmpty ? '' : morningShareText($data);
    out($data);
}

function actionAuditList($user)
{
    requirePerm($user, 'audit.view');
    $limit = vInt($_GET, ['limit'], 'الحد', false, 1, 1000, 300);
    out(['audit' => shapeAuditRows($user, $limit)]);
}

/* ------------------------------------------------------------------ auth actions */

function actionLogin()
{
    $b = body();
    $username = vStr($b, ['username'], 'اسم المستخدم', true, 50);
    $password = inp($b, ['password'], null);
    if (!is_string($password) || $password === '') {
        failValidation('كلمة المرور مطلوبة');
    }
    $ip = clientIp();

    // Throttle: 5 failures for this username+IP inside 15 minutes locks further tries.
    $failures = (int)qVal(
        'SELECT COUNT(*) FROM login_attempts
         WHERE username = ? AND ip_address = ? AND success = 0
           AND attempted_at >= (NOW() - INTERVAL 15 MINUTE)',
        [$username, $ip]);
    if ($failures >= 5) {
        fail(429, 'too_many_attempts', 'محاولات دخول كثيرة، حاول مرة أخرى بعد 15 دقيقة');
    }

    $row = qOne('SELECT u.*, r.code AS role_code, r.name_ar AS role_name_ar
                 FROM users u JOIN roles r ON r.id = u.role_id WHERE u.username = ?', [$username]);
    $ok = $row !== null
        && (int)$row['is_active'] === 1
        && password_verify($password, (string)$row['password_hash']);

    q('INSERT INTO login_attempts (username, ip_address, success, attempted_at) VALUES (?, ?, ?, NOW())',
      [$username, $ip, $ok ? 1 : 0]);

    if (!$ok) {
        fail(401, 'invalid_credentials', 'اسم المستخدم أو كلمة المرور غير صحيحة');
    }

    // Device fingerprint: first device auto-approved, a new later device
    // is pending (login allowed, owner alerted), a blocked device is
    // denied here before any session is created.
    $device = registerUserDevice((int)$row['id'], (string)$row['name'],
                                 deviceFingerprintFromBody($b), 'login');

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$row['id'];
    $_SESSION['last_activity'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    if ($device !== null) { $_SESSION['user_device_id'] = $device['id']; }
    else { unset($_SESSION['user_device_id']); }

    q('UPDATE users SET last_login_at = NOW() WHERE id = ?', [(int)$row['id']]);
    $deviceNote = $device === null ? 'missing' : $device['status'];
    audit((int)$row['id'], 'تسجيل دخول: ' . $row['name'], 'user', (int)$row['id'],
          'username:' . $row['username'] . ';device_status:' . $deviceNote . ';');

    $user = loadUserById((int)$row['id']);
    $deviceOut = null;
    if ($device !== null) {
        $deviceOut = ['id' => (string)$device['id'], 'status' => $device['status'],
                      'statusLbl' => deviceStatusAr($device['status']),
                      'isNew' => $device['isNew'], 'isFirst' => $device['isFirst']];
    }
    out(['user' => userPayload($user), 'csrf' => $_SESSION['csrf'],
         'device' => $deviceOut]);
}

function actionLogout($user)
{
    audit((int)$user['id'], 'تسجيل خروج: ' . $user['name'], 'user', (int)$user['id'], null);
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => 'Lax',
        ]);
    }
    session_destroy();
    out(['loggedOut' => true]);
}

function actionChangePassword($user)
{
    $b = body();
    $current = inp($b, ['current_password', 'currentPassword', 'current'], null);
    $new     = inp($b, ['new_password', 'newPassword', 'password'], null);
    if (!is_string($current) || $current === '') { failValidation('كلمة المرور الحالية مطلوبة'); }
    if (!is_string($new) || mb_strlen($new) < 8) {
        failValidation('كلمة المرور الجديدة يجب ألا تقل عن 8 أحرف');
    }
    if (!password_verify($current, (string)$user['password_hash'])) {
        fail(401, 'invalid_credentials', 'كلمة المرور الحالية غير صحيحة');
    }
    txBegin();
    q('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?',
      [password_hash($new, PASSWORD_DEFAULT), (int)$user['id']]);
    audit((int)$user['id'], 'تغيير كلمة المرور: ' . $user['name'], 'user', (int)$user['id'], null);
    txCommit();
    out(['changed' => true, 'csrf' => $_SESSION['csrf']]);
}

/* ------------------------------------------------------------------ users (owner only) */

function roleIdByCode($code)
{
    $id = qVal('SELECT id FROM roles WHERE code = ?', [$code]);
    if ($id === null) { failValidation('الدور غير صالح'); }
    return (int)$id;
}

function validateBranchIdsExist($ids)
{
    if ($ids === null || empty($ids)) { return; }
    $found = (int)qVal('SELECT COUNT(*) FROM branches WHERE id IN (' . inPlaceholders($ids) . ')', $ids);
    if ($found !== count($ids)) { failValidation('أحد الفروع المحددة غير موجود'); }
}

function replaceUserBranches($userId, $branchIds)
{
    q('DELETE FROM user_branches WHERE user_id = ?', [$userId]);
    foreach ($branchIds as $bid) {
        q('INSERT INTO user_branches (user_id, branch_id) VALUES (?, ?)', [$userId, $bid]);
    }
}

/**
 * Optional per-user permission overrides from the request:
 *  - "permissions": [codes...]  desired effective set (stored as diff vs role)
 *  - "permissionOverrides": {code: bool, ...}
 * Absent both => leave overrides untouched (create: none), returns null.
 * Otherwise returns ['opened'=>[labels], 'closed'=>[labels],
 * 'openedCodes'=>[...], 'closedCodes'=>[...]] vs the previous effective set
 * (create: vs role defaults) so callers can audit the exact change.
 * Owner-role accounts always keep the full set (the manager cannot lock
 * himself out); owner-only permissions cannot be opened for non-owners.
 */
function applyPermissionOverrides($b, $userId, $roleId, $roleCode = null, $beforeEffective = null)
{
    $hasList = hasInp($b, ['permissions']);
    $hasMap  = hasInp($b, ['permissionOverrides', 'permission_overrides']);
    if (!$hasList && !$hasMap) { return null; }
    if ($roleCode === null) {
        $roleCode = (string)qVal('SELECT code FROM roles WHERE id = ?', [$roleId]);
    }

    $permIdByCode = [];
    $labelByCode = [];
    foreach (qAll('SELECT id, code, name_ar FROM permissions') as $r) {
        $permIdByCode[$r['code']] = (int)$r['id'];
        $labelByCode[$r['code']] = (string)$r['name_ar'];
    }
    $roleSet = [];
    foreach (qAll('SELECT p.code FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                   WHERE rp.role_id = ?', [$roleId]) as $r) {
        $roleSet[$r['code']] = true;
    }

    $desired = $roleSet;
    if ($hasList) {
        $list = inp($b, ['permissions']);
        if (!is_array($list)) { failValidation('قائمة الصلاحيات غير صالحة'); }
        $desired = [];
        foreach ($list as $code) {
            if (!is_string($code) || !isset($permIdByCode[$code])) {
                failValidation('صلاحية غير صالحة: ' . (is_scalar($code) ? (string)$code : ''));
            }
            $desired[$code] = true;
        }
    }
    if ($hasMap) {
        $map = inp($b, ['permissionOverrides', 'permission_overrides']);
        if (!is_array($map)) { failValidation('تعديلات الصلاحيات غير صالحة'); }
        foreach ($map as $code => $granted) {
            if (!isset($permIdByCode[$code])) { failValidation('صلاحية غير صالحة: ' . $code); }
            if ($granted) { $desired[$code] = true; } else { unset($desired[$code]); }
        }
    }

    if ($roleCode === 'owner') {
        foreach (array_keys($permIdByCode) as $code) {
            if (empty($desired[$code])) {
                failValidation('صلاحيات المالك/المدير كاملة ولا يمكن إغلاق أي منها');
            }
        }
    } else {
        foreach (ownerOnlyPermissions() as $code) {
            if (!empty($desired[$code])) {
                failValidation('صلاحية «' . (isset($labelByCode[$code]) ? $labelByCode[$code] : $code)
                    . '» للمالك/المدير فقط ولا تُفتح لغيره');
            }
        }
    }

    $before = [];
    if ($beforeEffective === null) {
        $before = $roleSet;
    } else {
        foreach ($beforeEffective as $code) { $before[$code] = true; }
    }
    $opened = []; $closed = []; $openedCodes = []; $closedCodes = [];
    foreach (canonicalPermissions() as $code) {
        if (!isset($permIdByCode[$code])) { continue; }
        if (!empty($desired[$code]) && empty($before[$code])) {
            $openedCodes[] = $code;
            $opened[] = isset($labelByCode[$code]) ? $labelByCode[$code] : $code;
        }
        if (empty($desired[$code]) && !empty($before[$code])) {
            $closedCodes[] = $code;
            $closed[] = isset($labelByCode[$code]) ? $labelByCode[$code] : $code;
        }
    }

    q('DELETE FROM user_permissions WHERE user_id = ?', [$userId]);
    foreach ($permIdByCode as $code => $pid) {
        $inRole = !empty($roleSet[$code]);
        $wanted = !empty($desired[$code]);
        if ($inRole !== $wanted) {
            q('INSERT INTO user_permissions (user_id, permission_id, granted) VALUES (?, ?, ?)',
              [$userId, $pid, $wanted ? 1 : 0]);
        }
    }
    return ['opened' => $opened, 'closed' => $closed,
            'openedCodes' => $openedCodes, 'closedCodes' => $closedCodes];
}

/** Arabic audit fragment describing a permission change, or '' when none. */
function permissionChangeNote($change)
{
    if ($change === null || (empty($change['opened']) && empty($change['closed']))) { return ''; }
    $parts = [];
    if (!empty($change['opened'])) { $parts[] = 'فُتحت: ' . implode('، ', $change['opened']); }
    if (!empty($change['closed'])) { $parts[] = 'أُغلقت: ' . implode('، ', $change['closed']); }
    return ' — صلاحيات فردية (' . implode(' · ', $parts) . ')';
}

function permissionChangeDetails($change)
{
    if ($change === null) { return ''; }
    return 'perm_opened:' . implode(',', $change['openedCodes'])
         . ';perm_closed:' . implode(',', $change['closedCodes']) . ';';
}

function validateUsername($username, $excludeUserId = null)
{
    if (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)) {
        failValidation('اسم المستخدم يجب أن يكون من 3 إلى 50 حرفًا (حروف وأرقام و . _ -)');
    }
    $sql = 'SELECT id FROM users WHERE username = ?';
    $params = [$username];
    if ($excludeUserId !== null) { $sql .= ' AND id <> ?'; $params[] = $excludeUserId; }
    if (qOne($sql, $params) !== null) {
        failConflict('اسم المستخدم مستخدم بالفعل');
    }
}

function activeOwnerCount()
{
    return (int)qVal("SELECT COUNT(*) FROM users u JOIN roles r ON r.id = u.role_id
                      WHERE r.code = 'owner' AND u.is_active = 1");
}

function getTargetUser($id)
{
    $row = qOne('SELECT u.*, r.code AS role_code FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [(int)$id]);
    if ($row === null) { failNotFound('المستخدم غير موجود'); }
    return $row;
}

function actionUsersCreate($user)
{
    requireOwner($user);
    requirePerm($user, 'users.manage');
    $b = body();
    $name     = vStr($b, ['name'], 'الاسم', true, 120);
    $username = vStr($b, ['username'], 'اسم المستخدم', true, 50);
    $roleCode = vEnum($b, ['role', 'role_code'], 'الدور', ['owner', 'supervisor', 'maintenance'], true);
    $password = inp($b, ['password'], null);
    if (!is_string($password) || mb_strlen($password) < 8) {
        failValidation('كلمة المرور يجب ألا تقل عن 8 أحرف');
    }
    $branchIds = vIdList($b, ['branch_ids', 'branchIds'], 'الفروع');
    if ($branchIds === null) { $branchIds = []; }
    if ($roleCode === 'supervisor' && count($branchIds) === 0) {
        failValidation('المشرف يجب أن يرتبط بفرع واحد على الأقل — اختر فرعاً قبل إنشاء الحساب');
    }
    validateUsername($username);
    validateBranchIdsExist($branchIds);
    $roleId = roleIdByCode($roleCode);
    $mustChange = vBool($b, ['must_change_password', 'mustChangePassword'], true);

    txBegin();
    q('INSERT INTO users (name, username, password_hash, must_change_password, is_active, role_id)
       VALUES (?, ?, ?, ?, 1, ?)',
      [$name, $username, password_hash($password, PASSWORD_DEFAULT), $mustChange ? 1 : 0, $roleId]);
    $newId = (int)db()->lastInsertId();
    replaceUserBranches($newId, $branchIds);
    $permChange = applyPermissionOverrides($b, $newId, $roleId, $roleCode);
    audit((int)$user['id'],
          'إنشاء مستخدم: ' . $name . ' (' . $username . ')' . permissionChangeNote($permChange),
          'user', $newId,
          'role:' . $roleCode . ';' . permissionChangeDetails($permChange));
    txCommit();
    out(['id' => (string)$newId]);
}

function actionUsersUpdate($user)
{
    requireOwner($user);
    requirePerm($user, 'users.manage');
    $b = body();
    $id = vInt($b, ['id', 'user_id', 'userId'], 'المستخدم', true, 1);
    $target = getTargetUser($id);
    $isSelf = (int)$target['id'] === (int)$user['id'];

    $name = hasInp($b, ['name']) ? vStr($b, ['name'], 'الاسم', true, 120) : $target['name'];
    $username = $target['username'];
    if (hasInp($b, ['username'])) {
        $username = vStr($b, ['username'], 'اسم المستخدم', true, 50);
        validateUsername($username, $id);
    }
    $roleCode = $target['role_code'];
    $roleId = (int)$target['role_id'];
    if (hasInp($b, ['role', 'role_code'])) {
        $roleCode = vEnum($b, ['role', 'role_code'], 'الدور', ['owner', 'supervisor', 'maintenance'], true);
        $roleId = roleIdByCode($roleCode);
    }
    $isActive = (int)$target['is_active'] === 1;
    if (hasInp($b, ['is_active', 'isActive', 'active', 'status'])) {
        $isActive = vBool($b, ['is_active', 'isActive', 'active', 'status'], $isActive);
    }
    $branchIds = vIdList($b, ['branch_ids', 'branchIds'], 'الفروع');
    if ($branchIds !== null) { validateBranchIdsExist($branchIds); }
    if ($roleCode === 'supervisor' && $branchIds !== null && count($branchIds) === 0) {
        failValidation('المشرف يجب أن يرتبط بفرع واحد على الأقل — اختر فرعاً قبل الحفظ');
    }

    if ($isSelf && $roleCode !== 'owner') {
        failForbidden('لا يمكنك تخفيض دورك بنفسك');
    }
    if ($isSelf && !$isActive) {
        failForbidden('لا يمكنك إيقاف حسابك بنفسك');
    }
    if ($target['role_code'] === 'owner' && (int)$target['is_active'] === 1
        && ($roleCode !== 'owner' || !$isActive) && activeOwnerCount() <= 1) {
        failConflict('لا يمكن إزالة آخر مالك نشط في النظام');
    }

    $beforeEffective = effectivePermissions($id, (int)$target['role_id']);
    txBegin();
    q('UPDATE users SET name = ?, username = ?, role_id = ?, is_active = ? WHERE id = ?',
      [$name, $username, $roleId, $isActive ? 1 : 0, $id]);
    if ($branchIds !== null) { replaceUserBranches($id, $branchIds); }
    $permChange = applyPermissionOverrides($b, $id, $roleId, $roleCode, $beforeEffective);
    audit((int)$user['id'],
          'تعديل مستخدم: ' . $name . ' (' . $username . ')' . permissionChangeNote($permChange),
          'user', $id,
          'role:' . $roleCode . ';active:' . ($isActive ? '1' : '0') . ';'
              . permissionChangeDetails($permChange));
    txCommit();
    out(['id' => (string)$id]);
}

function actionUsersAssignBranches($user)
{
    requireOwner($user);
    requirePerm($user, 'users.manage');
    $b = body();
    $id = vInt($b, ['id', 'user_id', 'userId'], 'المستخدم', true, 1);
    $target = getTargetUser($id);
    $branchIds = vIdList($b, ['branch_ids', 'branchIds'], 'الفروع');
    if ($branchIds === null) { failValidation('قائمة الفروع مطلوبة'); }
    if (($target['role_code'] ?? '') === 'supervisor' && count($branchIds) === 0) {
        failValidation('المشرف يجب أن يرتبط بفرع واحد على الأقل — اختر فرعاً قبل الحفظ');
    }
    validateBranchIdsExist($branchIds);
    txBegin();
    replaceUserBranches($id, $branchIds);
    audit((int)$user['id'], 'تعيين فروع المستخدم: ' . $target['name'], 'user', $id,
          'branches:' . implode(',', $branchIds) . ';');
    txCommit();
    out(['id' => (string)$id]);
}

function actionUsersResetPassword($user)
{
    requireOwner($user);
    requirePerm($user, 'users.manage');
    $b = body();
    $id = vInt($b, ['id', 'user_id', 'userId'], 'المستخدم', true, 1);
    $target = getTargetUser($id);
    $password = inp($b, ['password', 'new_password', 'newPassword'], null);
    if (!is_string($password) || mb_strlen($password) < 8) {
        failValidation('كلمة المرور يجب ألا تقل عن 8 أحرف');
    }
    txBegin();
    q('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?',
      [password_hash($password, PASSWORD_DEFAULT), $id]);
    audit((int)$user['id'], 'إعادة تعيين كلمة مرور المستخدم: ' . $target['name'], 'user', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionUsersSetActive($user)
{
    requireOwner($user);
    requirePerm($user, 'users.manage');
    $b = body();
    $id = vInt($b, ['id', 'user_id', 'userId'], 'المستخدم', true, 1);
    $target = getTargetUser($id);
    $isActive = vBool($b, ['is_active', 'isActive', 'active', 'status'], null);
    if ($isActive === null) { failValidation('حالة التفعيل مطلوبة'); }
    if (!$isActive && (int)$target['id'] === (int)$user['id']) {
        failForbidden('لا يمكنك إيقاف حسابك بنفسك');
    }
    if (!$isActive && $target['role_code'] === 'owner' && (int)$target['is_active'] === 1
        && activeOwnerCount() <= 1) {
        failConflict('لا يمكن إيقاف آخر مالك نشط في النظام');
    }
    txBegin();
    q('UPDATE users SET is_active = ? WHERE id = ?', [$isActive ? 1 : 0, $id]);
    audit((int)$user['id'],
          ($isActive ? 'تفعيل مستخدم: ' : 'إيقاف مستخدم: ') . $target['name'], 'user', $id, null);
    txCommit();
    out(['id' => (string)$id, 'isActive' => $isActive]);
}

/* ------------------------------------------------------------------ branches / cars / drivers */

function branchFields($b, $existing = null)
{
    $isCreate = $existing === null;
    $name = ($isCreate || hasInp($b, ['name']))
        ? vStr($b, ['name'], 'اسم الفرع', true, 150)
        : $existing['name'];
    $type = ($isCreate || hasInp($b, ['type']))
        ? vEnum($b, ['type'], 'نوع الفرع', ['hotel', 'casino'], $isCreate, 'hotel')
        : $existing['type'];
    $code = $existing !== null ? $existing['code'] : null;
    if ($isCreate || hasInp($b, ['code'])) {
        $code = vStr($b, ['code'], 'كود الفرع', false, 20, '');
        $code = $code === '' ? null : strtoupper($code);
    }
    $payRule = ($isCreate || hasInp($b, ['pay_rule', 'payRule']))
        ? vEnum($b, ['pay_rule', 'payRule'], 'قاعدة الدفع', ['all', 'room'], $isCreate, 'all')
        : $existing['pay_rule'];
    $target = ($isCreate || hasInp($b, ['daily_target', 'dailyTarget', 'target']))
        ? vNum($b, ['daily_target', 'dailyTarget', 'target'], 'الهدف اليومي', false, 0, 100000000, 0)
        : (float)$existing['daily_target'];
    $isActive = $existing !== null ? (int)$existing['is_active'] === 1 : true;
    if (hasInp($b, ['is_active', 'isActive', 'active'])) {
        $isActive = vBool($b, ['is_active', 'isActive', 'active'], $isActive);
    }
    // Geofence location (attendance): nullable; empty string clears it.
    $lat = $existing !== null && isset($existing['latitude']) ? $existing['latitude'] : null;
    $lng = $existing !== null && isset($existing['longitude']) ? $existing['longitude'] : null;
    $radius = $existing !== null && isset($existing['geofence_radius_m']) ? $existing['geofence_radius_m'] : null;
    if (hasInp($b, ['latitude', 'lat'])) {
        $v = inp($b, ['latitude', 'lat']);
        $lat = ($v === '' || $v === null) ? null : vCoord($b, ['latitude', 'lat'], 'خط العرض', -90, 90);
    }
    if (hasInp($b, ['longitude', 'lng'])) {
        $v = inp($b, ['longitude', 'lng']);
        $lng = ($v === '' || $v === null) ? null : vCoord($b, ['longitude', 'lng'], 'خط الطول', -180, 180);
    }
    if (hasInp($b, ['geofence_radius_m', 'geofenceRadiusM', 'radius'])) {
        $v = inp($b, ['geofence_radius_m', 'geofenceRadiusM', 'radius']);
        $radius = ($v === '' || $v === null) ? null
            : vInt($b, ['geofence_radius_m', 'geofenceRadiusM', 'radius'], 'نطاق الحضور (متر)', true, 10, 100000);
    }
    if (($lat === null) !== ($lng === null)) {
        failValidation('يجب تدخل خط العرض وخط الطول معاً أو تسيبهم فاضيين');
    }
    return [$name, $type, $code, $payRule, $target, $isActive, $lat, $lng, $radius];
}

function checkBranchCodeUnique($code, $excludeId = null)
{
    if ($code === null || $code === '') { return; }
    $sql = 'SELECT id FROM branches WHERE UPPER(code) = ?';
    $params = [strtoupper($code)];
    if ($excludeId !== null) { $sql .= ' AND id <> ?'; $params[] = $excludeId; }
    if (qOne($sql, $params) !== null) { failConflict('كود الفرع مستخدم بالفعل'); }
}

function actionBranchesCreate($user)
{
    requireOwner($user);
    requirePerm($user, 'branches.manage');
    $b = body();
    list($name, $type, $code, $payRule, $target, $isActive, $lat, $lng, $radius) = branchFields($b);
    checkBranchCodeUnique($code);
    txBegin();
    q('INSERT INTO branches (name, type, code, pay_rule, daily_target, is_active, latitude, longitude, geofence_radius_m)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [$name, $type, $code, $payRule, $target, $isActive ? 1 : 0, $lat, $lng, $radius]);
    $id = (int)db()->lastInsertId();
    audit((int)$user['id'], 'إنشاء فرع: ' . $name, 'branch', $id, 'branch:' . $name . ';');
    txCommit();
    out(['id' => (string)$id]);
}

function actionBranchesUpdate($user)
{
    requireOwner($user);
    requirePerm($user, 'branches.manage');
    $b = body();
    $id = vInt($b, ['id', 'branch_id', 'branchId'], 'الفرع', true, 1);
    $existing = getBranch($id);
    list($name, $type, $code, $payRule, $target, $isActive, $lat, $lng, $radius) = branchFields($b, $existing);
    checkBranchCodeUnique($code, $id);
    txBegin();
    q('UPDATE branches SET name = ?, type = ?, code = ?, pay_rule = ?, daily_target = ?, is_active = ?,
          latitude = ?, longitude = ?, geofence_radius_m = ? WHERE id = ?',
      [$name, $type, $code, $payRule, $target, $isActive ? 1 : 0, $lat, $lng, $radius, $id]);
    audit((int)$user['id'], 'تعديل فرع: ' . $name, 'branch', $id, 'branch:' . $name . ';');
    txCommit();
    out(['id' => (string)$id]);
}

function actionBranchesLocation($user)
{
    requireOwner($user);
    requirePerm($user, 'branches.manage');
    $b = body();
    $id = vInt($b, ['id', 'branch_id', 'branchId'], 'الفرع', true, 1);
    $existing = getBranch($id);
    list($name, $type, $code, $payRule, $target, $isActive, $lat, $lng, $radius) = branchFields($b, $existing);
    txBegin();
    q('UPDATE branches SET latitude = ?, longitude = ?, geofence_radius_m = ? WHERE id = ?',
      [$lat, $lng, $radius, $id]);
    audit((int)$user['id'],
          'تحديد موقع فرع الحضور: ' . $existing['name']
              . ($lat === null ? ' — اتمسح الموقع' : ' — نطاق ' . ($radius === null ? 200 : $radius) . ' متر'),
          'branch', $id, 'branch:' . $existing['name'] . ';');
    txCommit();
    out(['id' => (string)$id, 'latitude' => $lat, 'longitude' => $lng, 'geofenceRadiusM' => $radius]);
}

function actionCarsCreate($user)
{
    // Default off for supervisors; works only if the manager explicitly
    // opened cars.manage for this person (per-user permission override).
    requirePerm($user, 'cars.manage');
    $b = body();
    $branchId = vInt($b, ['branch_id', 'branchId'], 'الفرع', true, 1);
    getBranch($branchId);
    if (!isMaintenance($user)) { requireBranchAccess($user, $branchId); }
    $plate = normDigitsStr(vStr($b, ['plate'], 'رقم اللوحة', true, 30));
    $model = vStr($b, ['model'], 'الموديل', false, 80, '');
    $status = vEnum($b, ['base_status', 'baseStatus', 'status'], 'حالة السيارة',
                    ['available', 'maintenance'], false, 'available');
    $odometer = vNum($b, ['odometer'], 'العداد', false, 0, 10000000, 0);
    $lastService = vNum($b, ['last_service_km', 'lastServiceKm'], 'آخر صيانة (كم)', false, 0, 10000000, 0);
    $serviceEvery = vNum($b, ['service_every', 'serviceEvery'], 'الصيانة كل (كم)', false, 0, 1000000, 0);
    $licenseExp = vDate($b, ['license_exp', 'licenseExp'], 'انتهاء الترخيص', false, null);
    $insuranceExp = vDate($b, ['insurance_exp', 'insuranceExp'], 'انتهاء التأمين', false, null);
    foreach (qAll('SELECT id, plate FROM cars WHERE is_active = 1') as $existingCar) {
        if (normMatchKey($existingCar['plate']) === normMatchKey($plate)) {
            failValidation('رقم اللوحة «' . $plate . '» مسجل من قبل لسيارة أخرى');
        }
    }
    txBegin();
    q('INSERT INTO cars (branch_id, plate, model, base_status, odometer, last_service_km, service_every, license_exp, insurance_exp, is_active)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)',
      [$branchId, $plate, $model, $status, $odometer, $lastService, $serviceEvery, $licenseExp, $insuranceExp]);
    $id = (int)db()->lastInsertId();
    audit((int)$user['id'], 'إضافة سيارة: ' . $plate, 'car', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionCarsUpdate($user)
{
    // Default off for supervisors; works only if the manager explicitly
    // opened cars.manage for this person (per-user permission override).
    requirePerm($user, 'cars.manage');
    $b = body();
    $id = vInt($b, ['id', 'car_id', 'carId'], 'السيارة', true, 1);
    $car = getCar($id);
    if (!canAccessCar($user, $car)) { failForbidden(); }
    $branchId = (int)$car['branch_id'];
    if (hasInp($b, ['branch_id', 'branchId'])) {
        $branchId = vInt($b, ['branch_id', 'branchId'], 'الفرع', true, 1);
        getBranch($branchId);
        requireBranchAccess($user, $branchId);
    }
    $plate = hasInp($b, ['plate']) ? normDigitsStr(vStr($b, ['plate'], 'رقم اللوحة', true, 30)) : $car['plate'];
    $model = hasInp($b, ['model']) ? vStr($b, ['model'], 'الموديل', false, 80, '') : $car['model'];
    $status = hasInp($b, ['base_status', 'baseStatus', 'status'])
        ? vEnum($b, ['base_status', 'baseStatus', 'status'], 'حالة السيارة', ['available', 'maintenance'], true)
        : $car['base_status'];
    $odometer = hasInp($b, ['odometer'])
        ? vNum($b, ['odometer'], 'العداد', true, 0, 10000000) : (float)$car['odometer'];
    $lastService = hasInp($b, ['last_service_km', 'lastServiceKm'])
        ? vNum($b, ['last_service_km', 'lastServiceKm'], 'آخر صيانة (كم)', true, 0, 10000000)
        : (float)$car['last_service_km'];
    $serviceEvery = hasInp($b, ['service_every', 'serviceEvery'])
        ? vNum($b, ['service_every', 'serviceEvery'], 'الصيانة كل (كم)', true, 0, 1000000)
        : (float)$car['service_every'];
    $licenseExp = hasKey($b, ['license_exp', 'licenseExp'])
        ? vDate($b, ['license_exp', 'licenseExp'], 'انتهاء الترخيص', false, null)
        : $car['license_exp'];
    $insuranceExp = hasKey($b, ['insurance_exp', 'insuranceExp'])
        ? vDate($b, ['insurance_exp', 'insuranceExp'], 'انتهاء التأمين', false, null)
        : (isset($car['insurance_exp']) ? $car['insurance_exp'] : null);
    $isActive = (int)$car['is_active'] === 1;
    if (hasInp($b, ['is_active', 'isActive', 'active'])) {
        $isActive = vBool($b, ['is_active', 'isActive', 'active'], $isActive);
    }
    foreach (qAll('SELECT id, plate FROM cars WHERE is_active = 1 AND id <> ?', [$id]) as $existingCar) {
        if (normMatchKey($existingCar['plate']) === normMatchKey($plate)) {
            failValidation('رقم اللوحة «' . $plate . '» مسجل من قبل لسيارة أخرى');
        }
    }
    txBegin();
    q('UPDATE cars SET branch_id = ?, plate = ?, model = ?, base_status = ?, odometer = ?,
          last_service_km = ?, service_every = ?, license_exp = ?, insurance_exp = ?, is_active = ? WHERE id = ?',
      [$branchId, $plate, $model, $status, $odometer, $lastService, $serviceEvery,
       $licenseExp, $insuranceExp, $isActive ? 1 : 0, $id]);
    audit((int)$user['id'], 'تعديل سيارة: ' . $plate, 'car', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionCarsSetStatus($user)
{
    // Default off for supervisors; works only if the manager explicitly
    // opened cars.manage for this person (per-user permission override).
    requirePerm($user, 'cars.manage');
    $b = body();
    $id = vInt($b, ['id', 'car_id', 'carId'], 'السيارة', true, 1);
    $car = getCar($id);
    if (!canAccessCar($user, $car)) { failForbidden(); }
    $status = vEnum($b, ['base_status', 'baseStatus', 'status'], 'حالة السيارة',
                    ['available', 'maintenance'], true);
    if ($status === 'maintenance') {
        $open = qOne("SELECT id FROM movements WHERE car_id = ? AND status = 'open'", [$id]);
        if ($open !== null) { failConflict('السيارة في حركة مفتوحة ولا يمكن تحويلها للصيانة الآن'); }
    }
    txBegin();
    q('UPDATE cars SET base_status = ? WHERE id = ?', [$status, $id]);
    audit((int)$user['id'],
          ($status === 'maintenance' ? 'تحويل سيارة للصيانة: ' : 'إعادة سيارة للخدمة: ') . $car['plate'],
          'car', $id, null);
    txCommit();
    out(['id' => (string)$id, 'baseStatus' => $status]);
}

function actionDriversCreate($user)
{
    // Default off for supervisors; works only if the manager explicitly
    // opened drivers.manage for this person (per-user permission override).
    requirePerm($user, 'drivers.manage');
    $b = body();
    $branchId = vInt($b, ['branch_id', 'branchId'], 'الفرع', true, 1);
    getBranch($branchId);
    if (!isMaintenance($user)) { requireBranchAccess($user, $branchId); }
    $name = vStr($b, ['name'], 'اسم السائق', true, 120);
    $phone = normDigitsStr(vStr($b, ['phone'], 'رقم الهاتف', false, 30, ''));
    txBegin();
    q('INSERT INTO drivers (branch_id, name, phone, is_active) VALUES (?, ?, ?, 1)',
      [$branchId, $name, $phone]);
    $id = (int)db()->lastInsertId();
    audit((int)$user['id'], 'إضافة سائق: ' . $name, 'driver', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionDriversUpdate($user)
{
    // Default off for supervisors; works only if the manager explicitly
    // opened drivers.manage for this person (per-user permission override).
    requirePerm($user, 'drivers.manage');
    $b = body();
    $id = vInt($b, ['id', 'driver_id', 'driverId'], 'السائق', true, 1);
    $driver = getDriver($id);
    if (!isMaintenance($user)) { requireBranchAccess($user, (int)$driver['branch_id']); }
    $branchId = (int)$driver['branch_id'];
    if (hasInp($b, ['branch_id', 'branchId'])) {
        $branchId = vInt($b, ['branch_id', 'branchId'], 'الفرع', true, 1);
        getBranch($branchId);
        requireBranchAccess($user, $branchId);
    }
    $name = hasInp($b, ['name']) ? vStr($b, ['name'], 'اسم السائق', true, 120) : $driver['name'];
    $phone = hasInp($b, ['phone']) ? normDigitsStr(vStr($b, ['phone'], 'رقم الهاتف', false, 30, '')) : $driver['phone'];
    $isActive = (int)$driver['is_active'] === 1;
    if (hasInp($b, ['is_active', 'isActive', 'active'])) {
        $isActive = vBool($b, ['is_active', 'isActive', 'active'], $isActive);
    }
    txBegin();
    q('UPDATE drivers SET branch_id = ?, name = ?, phone = ?, is_active = ? WHERE id = ?',
      [$branchId, $name, $phone, $isActive ? 1 : 0, $id]);
    audit((int)$user['id'], 'تعديل سائق: ' . $name, 'driver', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

/* ------------------------------------------------------------------ shifts */

function validateSupervisorForBranch($supervisorId, $branchId)
{
    $row = qOne('SELECT u.id, u.name, u.is_active, r.code AS role_code
                 FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [(int)$supervisorId]);
    if ($row === null) { failNotFound('المشرف غير موجود'); }
    if ($row['role_code'] !== 'supervisor') {
        failValidation('المسؤول عن الوردية يجب أن يكون مشرفًا');
    }
    if ((int)$row['is_active'] !== 1) { failValidation('حساب المشرف موقوف'); }
    $linked = qOne('SELECT user_id FROM user_branches WHERE user_id = ? AND branch_id = ?',
                   [(int)$supervisorId, (int)$branchId]);
    if ($linked === null) { failValidation('المشرف غير مرتبط بهذا الفرع'); }
    return $row;
}


/** Qualifying attendance check-in for opening a shift: same user, same
 *  branch, on the shift start date (evening 19:00-07:00 keeps start date),
 *  not rejected, and not already checked out after it. Pending counts. */
function qualifyingCheckin($userId, $branchId, $shiftDate)
{
    return qOne("SELECT a.* FROM attendance_records a
                 WHERE a.user_id = ? AND a.branch_id = ? AND a.type = 'check_in'
                   AND a.status <> 'rejected' AND DATE(a.recorded_at) = ?
                   AND NOT EXISTS (SELECT 1 FROM attendance_records o
                                   WHERE o.user_id = a.user_id AND o.type = 'check_out'
                                     AND o.status <> 'rejected' AND o.id > a.id)
                 ORDER BY a.id DESC LIMIT 1",
                [(int)$userId, (int)$branchId, $shiftDate]);
}


/** Smart shift from check-in time: 17:00-04:59 => evening (start date is
 *  the evening's date; after-midnight belongs to previous date), else morning.
 *  E.g. check-in 18:00 (early for 19:00) => evening automatically. */
function deriveShiftFromCheckin($recordedAt)
{
    // attendance_records.recorded_at is DB NOW() (UTC); convert to Cairo.
    $ts = strtotime((string)$recordedAt . ' UTC');
    $h = (int)date('G', $ts);
    if ($h >= 17 || $h < 5) {
        $start = $h < 5 ? $ts - 86400 : $ts;
        return ['type' => 'evening', 'date' => date('Y-m-d', $start)];
    }
    return ['type' => 'morning', 'date' => date('Y-m-d', $ts)];
}

function actionShiftsOpen($user)
{
    requirePerm($user, 'shifts.open');
    $b = body();
    $branchId = vInt($b, ['branch_id', 'branchId'], 'الفرع', true, 1);
    $branch = getBranch($branchId);
    if ((int)$branch['is_active'] !== 1) { failValidation('هذا الفرع موقوف'); }

    $date = vNotFutureDate(
        vDate($b, ['shift_date', 'date'], 'تاريخ الوردية', false, date('Y-m-d')),
        'تاريخ الوردية');
    $typeRaw = inp($b, ['shift_type', 'type'], null);
    if ($typeRaw === 'صباحية') { $typeRaw = 'morning'; }
    if ($typeRaw === 'مسائية') { $typeRaw = 'evening'; }
    if ($typeRaw !== null) { $b['shift_type'] = $typeRaw; }
    $type = vEnum($b, ['shift_type'], 'نوع الوردية', ['morning', 'evening'], true);

    if (isSupervisor($user)) {
        // Never trust the front end: a supervisor opens only for themselves,
        // only in a branch they are linked to.
        $supervisorId = (int)$user['id'];
        requireBranchAccess($user, $branchId);
    } elseif (isOwner($user)) {
        $supervisorId = vInt($b, ['supervisor_id', 'supervisorId'], 'المشرف', true, 1);
    } else {
        failForbidden();
        $supervisorId = 0;
    }
    $supervisor = validateSupervisorForBranch($supervisorId, $branchId);

    // Attendance first + smart shift (Ahmed): supervisor must check in at
    // the branch first; shift type/date are derived from check-in time
    // (17:00 check-in => evening). Owner opening for others is exempt.
    if (isSupervisor($user)) {
        $checkin = qOne("SELECT a.* FROM attendance_records a
                         WHERE a.user_id = ? AND a.branch_id = ? AND a.type = 'check_in'
                           AND a.status <> 'rejected'
                           AND a.recorded_at >= DATE_SUB(NOW(), INTERVAL 36 HOUR)
                           AND NOT EXISTS (SELECT 1 FROM attendance_records o
                                           WHERE o.user_id = a.user_id AND o.type = 'check_out'
                                             AND o.status <> 'rejected' AND o.id > a.id)
                         ORDER BY a.id DESC LIMIT 1",
                        [(int)$user['id'], $branchId]);
        if ($checkin === null) {
            failValidation('سجّل دخولك على فرع ' . $branch['name']
                . ' أولاً من صفحة الحضور والانصراف، وبعدها يمكنك فتح وردية عليه');
        }
        $derived = deriveShiftFromCheckin($checkin['recorded_at']);
        $type = $derived['type'];
        $date = $derived['date'];
    }

    txBegin();
    // Serialize opens per branch (duplicate check + custody chain): the
    // branch row lock makes concurrent opens for this branch queue up, so
    // the duplicate check below cannot race. This enforces one open shift
    // per branch/date/type in code — MariaDB forbids the generated-column
    // unique key that would do it in the schema (error 1901: generated
    // column referencing the FK column branch_id).
    qOne('SELECT id FROM branches WHERE id = ? FOR UPDATE', [$branchId]);

    $dup = qOne("SELECT id FROM shifts
                 WHERE branch_id = ? AND shift_date = ? AND shift_type = ? AND status = 'open'
                 LIMIT 1",
                [$branchId, $date, $type]);
    if ($dup !== null) {
        failConflict('توجد وردية مفتوحة بالفعل لهذا الفرع في نفس التاريخ والنوع');
    }

    $prev = qOne("SELECT * FROM shifts WHERE branch_id = ? AND status = 'closed'
                  ORDER BY closed_at DESC, id DESC LIMIT 1", [$branchId]);
    $custodyIn = ['EGP' => 0.0, 'USD' => 0.0, 'EUR' => 0.0];
    if ($prev !== null) {
        // «المصروفات ماشية مع العهدة»: the carried BALANCE (expected at
        // close, possibly negative) opens the next shift — not just the
        // physically counted cash. custody_out_* when present, else the
        // handover amount snapshot, else legacy counted_*.
        $custodyIn = custodyBalanceFromRow($prev);
    }

    // Lock the current top serial row so concurrent opens cannot reuse a serial.
    $top = qOne('SELECT serial FROM shifts ORDER BY serial DESC LIMIT 1 FOR UPDATE');
    $serial = $top === null ? 1 : (int)$top['serial'] + 1;

    q("INSERT INTO shifts (serial, branch_id, supervisor_id, shift_date, shift_type, status,
          custody_in_egp, custody_in_usd, custody_in_eur, opened_by, opened_at)
       VALUES (?, ?, ?, ?, ?, 'open', ?, ?, ?, ?, NOW())",
      [$serial, $branchId, $supervisorId, $date, $type,
       $custodyIn['EGP'], $custodyIn['USD'], $custodyIn['EUR'], (int)$user['id']]);
    $shiftId = (int)db()->lastInsertId();

    // Opening a new shift confirms a pending handover addressed to this supervisor.
    if ($prev !== null && $prev['receiver_id'] !== null
        && (int)$prev['receiver_id'] === $supervisorId
        && empty($prev['handover_confirmed_at'])) {
        q('UPDATE shifts SET handover_confirmed_at = NOW() WHERE id = ?', [(int)$prev['id']]);
        q('UPDATE custody_handovers SET confirmed_by = ?, confirmed_at = NOW()
           WHERE shift_id = ? AND confirmed_at IS NULL', [$supervisorId, (int)$prev['id']]);
        audit((int)$user['id'],
              'تأكيد استلام العهدة عند فتح وردية جديدة — فرع ' . $branch['name'],
              'shift', (int)$prev['id'],
              'branch:' . $branch['name'] . ';receiver_id:' . $supervisorId . ';');
    }

    // Carried movements: open movements left in CLOSED shifts of this
    // branch (shift closed while cars were still out) move into the
    // new shift so its supervisor can close them; the origin shift is
    // kept in carried_from_shift_id and each transfer is audited.
    $carriedIds = [];
    if (movementColumnExists('carried_from_shift_id')) {
        $carriedRows = qAll(
            "SELECT m.id, m.shift_id AS old_shift_id, m.car_id, c.plate
             FROM movements m
             JOIN shifts old ON old.id = m.shift_id
             JOIN cars c ON c.id = m.car_id
             WHERE m.status = 'open' AND old.status = 'closed'
               AND old.branch_id = ? AND m.shift_id <> ?
             ORDER BY m.id FOR UPDATE",
            [$branchId, $shiftId]);
        foreach ($carriedRows as $cm) {
            q('UPDATE movements SET shift_id = ?, carried_from_shift_id = ? WHERE id = ?',
              [$shiftId, (int)$cm['old_shift_id'], (int)$cm['id']]);
            $carriedIds[] = (string)(int)$cm['id'];
            audit((int)$user['id'],
                  'ترحيل حركة مفتوحة — سيارة ' . $cm['plate']
                      . ' — من وردية مغلقة رقم #' . (int)$cm['old_shift_id']
                      . ' إلى الوردية الجديدة رقم ' . $serial
                      . ' — فرع ' . $branch['name'],
                  'movement', (int)$cm['id'],
                  'shift_id:' . $shiftId . ';carried_from_shift_id:'
                      . (int)$cm['old_shift_id'] . ';');
        }
    }

    audit((int)$user['id'],
          'فتح وردية ' . shiftTypeAr($type) . ' رقم ' . $serial . ' — فرع ' . $branch['name']
              . ' — المشرف ' . $supervisor['name'],
          'shift', $shiftId, 'branch:' . $branch['name'] . ';');
    txCommit();

    out([
        'id'        => (string)$shiftId,
        'serial'    => $serial,
        'carriedMovements' => count($carriedIds),
        'carriedMovementIds' => $carriedIds,
        'custodyIn' => [
            'EGP' => num0($custodyIn['EGP']),
            'USD' => num0($custodyIn['USD']),
            'EUR' => num0($custodyIn['EUR']),
        ],
    ]);
}

/** True once migration-17 added shifts.custody_out_* (checked once per
 *  request). The code tolerates the columns being absent so deploying
 *  before the migration runs is safe: the carried balance then lives
 *  only in custody_handovers.amount_*. */
function custodyOutColumnsExist()
{
    static $exists = null;
    if ($exists === null) {
        try {
            $exists = qOne("SHOW COLUMNS FROM shifts LIKE 'custody_out_egp'") !== null;
        } catch (Throwable $e) {
            $exists = false;
        }
    }
    return $exists;
}

/** Carried custody balance of a CLOSED shift row, per currency.
 *  Rule (Ahmed): «المصروفات تبقى ماشية مع العهدة» — expenses stay
 *  deducted from custody and the balance, even negative (room-charge
 *  branches with expenses but no cash), rolls to the next shift.
 *  Source order: custody_out_* (migration-17) -> custody_handovers
 *  amount_* snapshot (handover_amount_* when joined, else looked up)
 *  -> legacy counted_*. */
function custodyBalanceFromRow($row)
{
    $cols = ['EGP' => 'egp', 'USD' => 'usd', 'EUR' => 'eur'];
    $out = [];
    $handover = null;
    foreach ($cols as $cur => $lc) {
        $v = null;
        if (isset($row['custody_out_' . $lc]) && $row['custody_out_' . $lc] !== null) {
            $v = (float)$row['custody_out_' . $lc];
        } elseif (isset($row['handover_amount_' . $lc]) && $row['handover_amount_' . $lc] !== null) {
            $v = (float)$row['handover_amount_' . $lc];
        }
        if ($v === null && isset($row['id'])) {
            if ($handover === null) {
                $handover = qOne('SELECT amount_egp, amount_usd, amount_eur
                                  FROM custody_handovers WHERE shift_id = ?',
                                 [(int)$row['id']]);
                if ($handover === null) { $handover = []; }
            }
            if (isset($handover['amount_' . $lc]) && $handover['amount_' . $lc] !== null) {
                $v = (float)$handover['amount_' . $lc];
            }
        }
        if ($v === null) {
            $v = isset($row['counted_' . $lc]) && $row['counted_' . $lc] !== null
                ? (float)$row['counted_' . $lc] : 0.0;
        }
        $out[$cur] = round($v, 2);
    }
    return $out;
}

/** Expected custody per currency for a shift, computed entirely server-side. */
function expectedCustody($shift)
{
    $expected = [
        'EGP' => (float)$shift['custody_in_egp'],
        'USD' => (float)$shift['custody_in_usd'],
        'EUR' => (float)$shift['custody_in_eur'],
    ];
    // Cash actually collected: cash payment lines per currency, plus
    // legacy closed cash movements that have no payment lines.
    // Paid orders only — free/tourism never enter custody.
    if (v18TableExists('movement_payments')) {
        foreach (qAll("SELECT mp.currency, COALESCE(SUM(mp.amount),0) AS total
                       FROM movement_payments mp
                       JOIN movements m ON m.id = mp.movement_id
                       WHERE m.shift_id = ? AND m.status = 'closed'
                         AND mp.method = 'cash'" . paidTripClause('m') . "
                       GROUP BY mp.currency", [(int)$shift['id']]) as $r) {
            if (isset($expected[$r['currency']])) { $expected[$r['currency']] += (float)$r['total']; }
        }
        foreach (qAll("SELECT currency, COALESCE(SUM(price),0) AS total FROM movements
                       WHERE shift_id = ? AND status = 'closed' AND pay_method = 'cash'"
                      . paidTripClause('movements') . "
                         AND NOT EXISTS (SELECT 1 FROM movement_payments mp
                                         WHERE mp.movement_id = movements.id)
                       GROUP BY currency", [(int)$shift['id']]) as $r) {
            if (isset($expected[$r['currency']])) { $expected[$r['currency']] += (float)$r['total']; }
        }
    } else {
        foreach (qAll("SELECT currency, COALESCE(SUM(price),0) AS total FROM movements
                       WHERE shift_id = ? AND status = 'closed' AND pay_method = 'cash'"
                      . paidTripClause('movements') . "
                       GROUP BY currency", [(int)$shift['id']]) as $r) {
            if (isset($expected[$r['currency']])) { $expected[$r['currency']] += (float)$r['total']; }
        }
    }
    foreach (qAll('SELECT currency, COALESCE(SUM(amount),0) AS total FROM safe_withdrawals
                   WHERE shift_id = ? GROUP BY currency', [(int)$shift['id']]) as $r) {
        if (isset($expected[$r['currency']])) { $expected[$r['currency']] -= (float)$r['total']; }
    }
    $expenses = (float)qVal('SELECT COALESCE(SUM(tolls + parking + fuel + other),0)
                             FROM shift_expenses WHERE shift_id = ?', [(int)$shift['id']]);
    $expected['EGP'] -= $expenses;
    foreach ($expected as $k => $v) { $expected[$k] = round($v, 2); }
    return $expected;
}

function countedFromBody($b)
{
    $counted = inp($b, ['counted'], null);
    if (is_array($counted)) {
        return [
            'EGP' => vNum($counted, ['EGP', 'egp'], 'العهدة المعدودة (جنيه)', false, 0, 100000000, 0),
            'USD' => vNum($counted, ['USD', 'usd'], 'العهدة المعدودة (دولار)', false, 0, 100000000, 0),
            'EUR' => vNum($counted, ['EUR', 'eur'], 'العهدة المعدودة (يورو)', false, 0, 100000000, 0),
        ];
    }
    return [
        'EGP' => vNum($b, ['counted_egp', 'countedEgp'], 'العهدة المعدودة (جنيه)', false, 0, 100000000, 0),
        'USD' => vNum($b, ['counted_usd', 'countedUsd'], 'العهدة المعدودة (دولار)', false, 0, 100000000, 0),
        'EUR' => vNum($b, ['counted_eur', 'countedEur'], 'العهدة المعدودة (يورو)', false, 0, 100000000, 0),
    ];
}


/* ---- Feature 3: shift-close photos (counted cash + revenue sheet) ---- */

function shiftClosePhotoKindAr($kind)
{
    return $kind === 'revenue_sheet' ? 'صورة كشف الإيراد' : 'صورة النقدية المعدودة';
}

/** Who may view a shift's close photos: owner, the shift's own supervisor,
 *  or a custody.view holder linked to the shift's branch (scoped). */
function canViewShiftClosePhotos($user, $shift)
{
    if (isOwner($user)) { return true; }
    if ((int)$shift['supervisor_id'] === (int)$user['id']) { return true; }
    return hasPerm($user, 'custody.view')
        && in_array((int)$shift['branch_id'], $user['branch_ids'], true);
}

/** Shape photo rows for bootstrap. The stored path is never exposed. */
function shapeShiftClosePhotos($rows)
{
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id'           => sid($r['id']),
            'kind'         => sstr($r['photo_kind']),
            'label'        => shiftClosePhotoKindAr($r['photo_kind']),
            'url'          => 'api.php?action=shifts.close_photo&id=' . (int)$r['id'],
            'uploadedBy'   => sstr(isset($r['uploaded_by_name']) ? $r['uploaded_by_name'] : ''),
            'uploadedAt'   => isset($r['created_at']) ? (string)$r['created_at'] : null,
        ];
    }
    return $out;
}

/** Decode + validate one close-photo data URI (same rules as the attendance
 *  selfie: size-capped, real image mime, GD re-encode strips payloads).
 *  Returns ['bin'=>..., 'ext'=>...] or null when absent and not required. */
function shiftCloseDecodePhoto($b, $keys, $label, $required)
{
    $photo = inp($b, $keys, null);
    if ($photo === null || $photo === '') {
        if ($required) {
            failValidation('يجب تصوير ' . $label . ' قبل إغلاق الوردية — الصور تظهر للإدارة فقط');
        }
        return null;
    }
    if (!is_string($photo)) { failValidation($label . ' غير صالحة'); }
    if (strlen($photo) > 2200000) { failValidation($label . ' كبيرة جدًا — حاول تاني'); }
    if (preg_match('#^data:image/(jpeg|jpg|png|webp);base64,#', $photo, $m)) {
        $photo = substr($photo, strlen($m[0]));
    }
    $bin = base64_decode($photo, true);
    if ($bin === false || $bin === '' || strlen($bin) > 1572864) {
        failValidation($label . ' غير صالحة أو كبيرة جدًا');
    }
    $info = @getimagesizefromstring($bin);
    $mimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if ($info === false || !isset($info['mime']) || !isset($mimes[$info['mime']])) {
        failValidation($label . ' غير صالحة — يجب أن تكون صورة JPEG أو PNG');
    }
    $ext = $mimes[$info['mime']];
    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $img = @imagecreatefromstring($bin);
        if ($img !== false) {
            ob_start();
            $ok = imagejpeg($img, null, 82);
            $re = ob_get_clean();
            imagedestroy($img);
            if ($ok && is_string($re) && $re !== '') { $bin = $re; $ext = 'jpg'; }
        }
    }
    return ['bin' => $bin, 'ext' => $ext];
}

/** uploads/ holds private files only (selfies, shift-close photos, car
 *  documents). Direct web access is denied for everyone — the frontend
 *  never links into uploads/; every file is streamed through api.php
 *  after authentication + permission checks. This guard is (re)written
 *  whenever the on-disk copy is missing or is an older, weaker guard. */
function ensureUploadsGuard($base)
{
    $guard = $base . '/.htaccess';
    $current = is_file($guard) ? @file_get_contents($guard) : false;
    if ($current === false
        || strpos($current, 'Require all denied') === false
        || strpos($current, '<FilesMatch') !== false) {
        @file_put_contents($guard,
            "# Travitell uploads: private files, served only via api.php streaming.\n"
            . "Options -Indexes -ExecCGI\n"
            . "Require all denied\n");
    }
}

/** Persist a decoded close photo under uploads/shift-close/ (random name,
 *  direct access denied via the shared uploads/.htaccess guard). */
function shiftCloseSavePhoto($decoded)
{
    if ($decoded === null) { return null; }
    $base = __DIR__ . '/uploads';
    $dir = $base . '/shift-close';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        fail(500, 'photo_save_failed', 'تعذّر حفظ صورة إغلاق الوردية على الخادم');
    }
    ensureUploadsGuard($base);
    if (!is_file($base . '/index.html')) { @file_put_contents($base . '/index.html', ''); }
    $name = bin2hex(random_bytes(16)) . '.' . $decoded['ext'];
    if (@file_put_contents($dir . '/' . $name, $decoded['bin'], LOCK_EX) === false) {
        fail(500, 'photo_save_failed', 'تعذّر حفظ صورة إغلاق الوردية على الخادم');
    }
    return 'uploads/shift-close/' . $name;
}

/** Stream a shift-close photo with RBAC (see canViewShiftClosePhotos).
 *  The stored path is never exposed. */
function actionShiftClosePhoto($user)
{
    $id = vInt($_GET, ['id', 'photo_id', 'photoId'], 'صورة إغلاق الوردية', true, 1);
    $rec = qOne('SELECT scp.*, s.serial AS shift_serial, s.supervisor_id AS shift_supervisor_id,
                        s.branch_id AS shift_branch_id
                 FROM shift_close_photos scp
                 JOIN shifts s ON s.id = scp.shift_id WHERE scp.id = ?', [$id]);
    if ($rec === null || empty($rec['photo_path'])) {
        failNotFound('صورة إغلاق الوردية غير موجودة');
    }
    $shiftRef = ['supervisor_id' => $rec['shift_supervisor_id'],
                 'branch_id' => $rec['shift_branch_id']];
    if (!canViewShiftClosePhotos($user, $shiftRef)) {
        failForbidden('صور إغلاق الوردية تظهر للمالك ومشرف الوردية وحاملي صلاحية عرض العهدة في الفرع فقط');
    }
    $file = __DIR__ . '/uploads/shift-close/' . basename((string)$rec['photo_path']);
    if (!is_file($file)) { failNotFound('صورة إغلاق الوردية غير موجودة'); }
    try {
        audit((int)$user['id'],
              'عرض ' . shiftClosePhotoKindAr($rec['photo_kind'])
                  . ' — وردية رقم ' . (int)$rec['shift_serial'],
              'shift_close_photo', $id,
              'photo_view:1;shift_id:' . (int)$rec['shift_id']
                  . ';kind:' . $rec['photo_kind'] . ';');
    } catch (Throwable $ignored) { /* viewing must not fail on audit */ }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
              'png' => 'image/png', 'webp' => 'image/webp'];
    header('Content-Type: ' . (isset($types[$ext]) ? $types[$ext] : 'application/octet-stream'));
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="shift-close-' . $rec['photo_kind'] . '.' . $ext . '"');
    readfile($file);
    exit;
}

function actionShiftsClose($user)
{
    requirePerm($user, 'shifts.close');
    $b = body();
    $shiftId = vInt($b, ['id', 'shift_id', 'shiftId'], 'الوردية', true, 1);

    txBegin();
    $shift = getShift($shiftId, true);
    requireShiftOperator($user, $shift);
    if ($shift['status'] !== 'open') { failConflict('الوردية مغلقة بالفعل'); }

    // Open movements no longer block closing: they stay in this
    // (closed) shift and are carried into the next open shift of the
    // branch (see actionShiftsOpen); the owner may also close them
    // directly. Their cash is not in this shift's custody yet.
    $carriedIds = [];
    foreach (qAll("SELECT id FROM movements WHERE shift_id = ? AND status = 'open' ORDER BY id",
                  [$shiftId]) as $r) {
        $carriedIds[] = (string)(int)$r['id'];
    }

    // Feature 3: close photos are validated before anything is written, so
    // a missing required photo leaves the shift open with a clear error.
    $photosRequired = settingsValues()['shift_close_photos_required'] === '1';
    $cashPhoto = shiftCloseDecodePhoto(
        $b, ['cash_photo', 'cashPhoto'], 'النقدية المعدودة (العهدة)', $photosRequired);
    $sheetPhoto = shiftCloseDecodePhoto(
        $b, ['revenue_sheet_photo', 'revenueSheetPhoto'], 'كشف الإيراد', $photosRequired);

    $counted = countedFromBody($b);
    $receiverId = vInt($b, ['receiver_id', 'receiverId'], 'المستلم', false, 1, null, (int)$shift['supervisor_id']);
    $receiver = validateSupervisorForBranch($receiverId, (int)$shift['branch_id']);
    $note = vStr($b, ['handover_note', 'handoverNote', 'note'], 'ملاحظة التسليم', false, 255, '');
    $branch = getBranch((int)$shift['branch_id']);

    $expected = expectedCustody($shift);
    // Carried balance = expected, even when negative: expenses stay with
    // the custody and roll forward. Physical counted cash is >= 0, so
    // the variance is measured against max(expected, 0): counted 0 vs
    // expected -130 is diff 0 (the -130 is carried, not a surplus).
    $balance = $expected;
    $diff = [
        'EGP' => round($counted['EGP'] - max($expected['EGP'], 0), 2),
        'USD' => round($counted['USD'] - max($expected['USD'], 0), 2),
        'EUR' => round($counted['EUR'] - max($expected['EUR'], 0), 2),
    ];

    if (custodyOutColumnsExist()) {
        q("UPDATE shifts SET status = 'closed', counted_egp = ?, counted_usd = ?, counted_eur = ?,
              custody_out_egp = ?, custody_out_usd = ?, custody_out_eur = ?,
              receiver_id = ?, handover_note = ?, closed_by = ?, closed_at = NOW()
           WHERE id = ?",
          [$counted['EGP'], $counted['USD'], $counted['EUR'],
           $balance['EGP'], $balance['USD'], $balance['EUR'], $receiverId,
           $note === '' ? null : $note, (int)$user['id'], $shiftId]);
    } else {
        // Pre-migration-17: balance snapshot lives in the handover row.
        q("UPDATE shifts SET status = 'closed', counted_egp = ?, counted_usd = ?, counted_eur = ?,
              receiver_id = ?, handover_note = ?, closed_by = ?, closed_at = NOW()
           WHERE id = ?",
          [$counted['EGP'], $counted['USD'], $counted['EUR'], $receiverId,
           $note === '' ? null : $note, (int)$user['id'], $shiftId]);
    }

    q('INSERT INTO custody_handovers
         (shift_id, from_supervisor_id, to_supervisor_id,
          amount_egp, amount_usd, amount_eur,
          expected_egp, expected_usd, expected_eur,
          diff_egp, diff_usd, diff_eur, note)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [$shiftId, (int)$shift['supervisor_id'], $receiverId,
       $balance['EGP'], $balance['USD'], $balance['EUR'],
       $expected['EGP'], $expected['USD'], $expected['EUR'],
       $diff['EGP'], $diff['USD'], $diff['EUR'], $note === '' ? null : $note]);

    $closePhotoKinds = [];
    foreach ([['cash', $cashPhoto], ['revenue_sheet', $sheetPhoto]] as $pair) {
        if ($pair[1] === null) { continue; }
        $path = shiftCloseSavePhoto($pair[1]);
        q('INSERT INTO shift_close_photos
             (shift_id, branch_id, supervisor_id, photo_kind, photo_path, uploaded_by)
           VALUES (?, ?, ?, ?, ?, ?)',
          [$shiftId, (int)$shift['branch_id'], (int)$shift['supervisor_id'],
           $pair[0], $path, (int)$user['id']]);
        $closePhotoKinds[] = $pair[0];
    }

    audit((int)$user['id'],
          'إغلاق وردية رقم ' . (int)$shift['serial'] . ' — فرع ' . $branch['name']
              . (empty($carriedIds) ? ''
                  : ' — مع ترحيل ' . count($carriedIds)
                    . ' حركة مفتوحة للوردية التالية')
              . ' — تسليم العهدة إلى ' . $receiver['name']
              . (empty($closePhotoKinds) ? ' — بدون صور إغلاق'
                  : ' — مع صور إغلاق (' . implode(' + ', array_map(
                        'shiftClosePhotoKindAr', $closePhotoKinds)) . ')'),
          'shift', $shiftId,
          'branch:' . $branch['name'] . ';receiver_id:' . $receiverId
              . ';close_photos:' . (empty($closePhotoKinds) ? 'none' : implode(',', $closePhotoKinds)) . ';');
    txCommit();

    out([
        'id'       => (string)$shiftId,
        'carriedMovements' => count($carriedIds),
        'carriedMovementIds' => $carriedIds,
        'counted'  => ['EGP' => num0($counted['EGP']), 'USD' => num0($counted['USD']), 'EUR' => num0($counted['EUR'])],
        'expected' => ['EGP' => num0($expected['EGP']), 'USD' => num0($expected['USD']), 'EUR' => num0($expected['EUR'])],
        'diff'     => ['EGP' => num0($diff['EGP']), 'USD' => num0($diff['USD']), 'EUR' => num0($diff['EUR'])],
        'custodyOut' => ['EGP' => num0($balance['EGP']), 'USD' => num0($balance['USD']), 'EUR' => num0($balance['EUR'])],
        'balance'  => ['EGP' => num0($balance['EGP']), 'USD' => num0($balance['USD']), 'EUR' => num0($balance['EUR'])],
        'closePhotos' => $closePhotoKinds,
    ]);
}

function actionShiftsConfirmHandover($user)
{
    requirePerm($user, 'custody.view');
    $b = body();
    $shiftId = vInt($b, ['id', 'shift_id', 'shiftId'], 'الوردية', true, 1);
    txBegin();
    $shift = getShift($shiftId, true);
    // Receiver only — the owner cannot confirm on the receiver's behalf.
    if ($shift['receiver_id'] === null || (int)$shift['receiver_id'] !== (int)$user['id']) {
        failForbidden('تأكيد استلام العهدة متاح للمستلم نفسه فقط');
    }
    if ($shift['status'] !== 'closed') { failConflict('الوردية لم تُغلق بعد'); }
    if (!empty($shift['handover_confirmed_at'])) {
        txCommit();
        out(['id' => (string)$shiftId, 'handoverConfirmed' => true]);
    }
    $branch = getBranch((int)$shift['branch_id']);
    q('UPDATE shifts SET handover_confirmed_at = NOW() WHERE id = ?', [$shiftId]);
    q('UPDATE custody_handovers SET confirmed_by = ?, confirmed_at = NOW()
       WHERE shift_id = ? AND confirmed_at IS NULL', [(int)$user['id'], $shiftId]);
    audit((int)$user['id'],
          'تأكيد استلام العهدة — وردية رقم ' . (int)$shift['serial'] . ' — فرع ' . $branch['name'],
          'shift', $shiftId,
          'branch:' . $branch['name'] . ';receiver_id:' . (int)$user['id'] . ';');
    txCommit();
    out(['id' => (string)$shiftId, 'handoverConfirmed' => true]);
}

/* ------------------------------------------------------------------ odometer-gap alerts */

/** Last closed movement for a car (highest id = last recorded; a car cannot
 *  open a new movement while one is open, so id order is trip order).
 *  $beforeMovementId restricts to movements recorded before that one. */
function previousClosedMovement($carId, $beforeMovementId = null)
{
    $sql = "SELECT * FROM movements
            WHERE car_id = ? AND status = 'closed' AND km_in IS NOT NULL";
    $params = [(int)$carId];
    if ($beforeMovementId !== null) {
        $sql .= ' AND id < ?';
        $params[] = (int)$beforeMovementId;
    }
    $sql .= ' ORDER BY id DESC LIMIT 1';
    return qOne($sql, $params);
}

/** Gap between a movement's km_out and the car's last recorded km_in.
 *  Null when there is no previous closed movement (first trip) or on an
 *  exact match (compared at the stored 0.1 km precision). */
function odometerGap($carId, $kmOut, $beforeMovementId = null)
{
    $prev = previousClosedMovement($carId, $beforeMovementId);
    if ($prev === null) { return null; }
    $expected = round((float)$prev['km_in'], 1);
    $actual = round((float)$kmOut, 1);
    $diff = round($actual - $expected, 1);
    if ($diff === 0.0) { return null; }
    return [
        'previous' => $prev,
        'expected' => $expected,
        'actual'   => $actual,
        'diff'     => $diff,
    ];
}

function odometerGapPayload($gap)
{
    return [
        'previousMovementId' => sid($gap['previous']['id']),
        'expectedKm' => num0($gap['expected']),
        'actualKm'   => num0($gap['actual']),
        'diffKm'     => num0($gap['diff']),
    ];
}

/** Warn-with-reason: a gap may proceed only with a recorded reason. Without
 *  one the request fails 409 with the gap figures so the UI can prompt. */
function requireOdometerGapReason($b, $gap, $car)
{
    $reason = vStr($b, ['odometer_gap_reason', 'km_gap_reason', 'gapReason', 'gap_reason'],
                   'سبب فرق العداد', false, 500, '');
    $reason = trim($reason);
    if ($reason === '') {
        fail(409, 'odometer_gap_reason_required',
             'تنبيه فرق عداد — السيارة ' . $car['plate']
                 . ': آخر دخول مسجل ' . num0($gap['expected']) . ' كم'
                 . ' وكيلومتر الخروج ' . num0($gap['actual']) . ' كم'
                 . ' (الفرق ' . num0($gap['diff']) . ' كم). اكتب سبب الفرق للمتابعة.',
             ['odometerGap' => odometerGapPayload($gap)]);
    }
    return $reason;
}

/** Persist the alert + audit entry. Caller holds the transaction. */
function createOdometerAlert($user, $shift, $car, $movementId, $gap, $reason)
{
    q('INSERT INTO odometer_alerts
         (movement_id, previous_movement_id, car_id, shift_id, branch_id,
          supervisor_id, created_by, expected_km, actual_km, diff_km, reason, status)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [(int)$movementId, (int)$gap['previous']['id'], (int)$car['id'], (int)$shift['id'],
       (int)$shift['branch_id'], (int)$shift['supervisor_id'], (int)$user['id'],
       $gap['expected'], $gap['actual'], $gap['diff'], $reason, 'open']);
    $alertId = (int)db()->lastInsertId();
    audit((int)$user['id'],
          'تنبيه فرق عداد — سيارة ' . $car['plate']
              . ' — المتوقع ' . num0($gap['expected']) . ' كم'
              . ' — الفعلي ' . num0($gap['actual']) . ' كم'
              . ' — الفرق ' . num0($gap['diff']) . ' كم'
              . ' — السبب: ' . $reason,
          'odometer_alert', $alertId,
          'shift_id:' . (int)$shift['id'] . ';movement_id:' . (int)$movementId
              . ';car_id:' . (int)$car['id']
              . ';expected_km:' . num0($gap['expected'])
              . ';actual_km:' . num0($gap['actual'])
              . ';diff_km:' . num0($gap['diff']) . ';');
    return $alertId;
}

function shapeOdometerAlert($r)
{
    return [
        'id'                 => sid($r['id']),
        'movementId'         => sid($r['movement_id']),
        'previousMovementId' => sid($r['previous_movement_id']),
        'carId'              => sid($r['car_id']),
        'plate'              => sstr($r['plate']),
        'model'              => sstr($r['model']),
        'branchId'           => sid($r['branch_id']),
        'branchName'         => sstr($r['branch_name']),
        'shiftId'            => sid($r['shift_id']),
        'shiftSerial'        => (int)$r['shift_serial'],
        'supervisorId'       => sid($r['supervisor_id']),
        'supervisorName'     => sstr($r['supervisor_name']),
        'createdByName'      => sstr($r['created_by_name']),
        'expectedKm'         => num0($r['expected_km']),
        'actualKm'           => num0($r['actual_km']),
        'diffKm'             => num0($r['diff_km']),
        'reason'             => sstr($r['reason']),
        'status'             => sstr($r['status']),
        'acknowledgedByName' => sstr($r['acknowledged_by_name']),
        'acknowledgedAt'     => $r['acknowledged_at'] === null ? null : (string)$r['acknowledged_at'],
        'resolvedByName'     => sstr($r['resolved_by_name']),
        'resolvedAt'         => $r['resolved_at'] === null ? null : (string)$r['resolved_at'],
        'resolutionNote'     => sstr($r['resolution_note']),
        'createdAt'          => sstr($r['created_at']),
    ];
}

/** Alerts visible to the caller: alerts.view required; owner sees all, a
 *  granted non-owner only his branches. Unresolved first, then newest. */
function odometerAlertsForUser($user)
{
    if (!hasPerm($user, 'alerts.view')) { return []; }
    $sql = 'SELECT oa.*, c.plate, c.model, br.name AS branch_name,
                   sh.serial AS shift_serial, sup.name AS supervisor_name,
                   cb.name AS created_by_name, ab.name AS acknowledged_by_name,
                   rb.name AS resolved_by_name
            FROM odometer_alerts oa
            JOIN cars c ON c.id = oa.car_id
            JOIN branches br ON br.id = oa.branch_id
            JOIN shifts sh ON sh.id = oa.shift_id
            LEFT JOIN users sup ON sup.id = oa.supervisor_id
            LEFT JOIN users cb ON cb.id = oa.created_by
            LEFT JOIN users ab ON ab.id = oa.acknowledged_by
            LEFT JOIN users rb ON rb.id = oa.resolved_by';
    $params = [];
    if (!isOwner($user)) {
        if (empty($user['branch_ids'])) { return []; }
        $sql .= ' WHERE oa.branch_id IN (' . inPlaceholders($user['branch_ids']) . ')';
        $params = $user['branch_ids'];
    }
    $sql .= " ORDER BY (oa.status = 'resolved') ASC, oa.id DESC LIMIT 300";
    $alerts = [];
    foreach (qAll($sql, $params) as $r) {
        $alerts[] = shapeOdometerAlert($r);
    }
    return $alerts;
}

/** Acknowledge (open -> acknowledged) or resolve (-> resolved) an alert. */
function actionAlertsSetStatus($user, $target)
{
    requirePerm($user, 'alerts.manage');
    $b = body();
    $id = vInt($b, ['id', 'alert_id', 'alertId'], 'التنبيه', true, 1);
    $note = '';
    if ($target === 'resolved') {
        $note = trim(vStr($b, ['resolution_note', 'resolutionNote', 'note'],
                          'ملاحظة الحل', false, 500, ''));
    }
    txBegin();
    $alert = qOne('SELECT * FROM odometer_alerts WHERE id = ? FOR UPDATE', [$id]);
    if ($alert === null) { failNotFound('التنبيه غير موجود'); }
    if (!isOwner($user)) { requireBranchAccess($user, (int)$alert['branch_id']); }
    if ($alert['status'] === $target) {
        txCommit();
        out(['id' => (string)$id, 'status' => $target]);
    }
    if ($target === 'acknowledged' && $alert['status'] === 'resolved') {
        failConflict('هذا التنبيه تم حلّه بالفعل');
    }
    $car = getCar((int)$alert['car_id']);
    if ($target === 'acknowledged') {
        q("UPDATE odometer_alerts
           SET status = 'acknowledged', acknowledged_by = ?, acknowledged_at = NOW()
           WHERE id = ?", [(int)$user['id'], $id]);
        $actionText = 'اطّلاع على تنبيه فرق عداد — سيارة ' . $car['plate']
            . ' — الفرق ' . num0($alert['diff_km']) . ' كم';
    } else {
        q("UPDATE odometer_alerts
           SET status = 'resolved', resolved_by = ?, resolved_at = NOW(),
               resolution_note = ?
           WHERE id = ?",
          [(int)$user['id'], $note === '' ? null : $note, $id]);
        $actionText = 'حل تنبيه فرق عداد — سيارة ' . $car['plate']
            . ' — الفرق ' . num0($alert['diff_km']) . ' كم'
            . ($note !== '' ? ' — ملاحظة: ' . $note : '');
    }
    audit((int)$user['id'], $actionText, 'odometer_alert', $id,
          'shift_id:' . (int)$alert['shift_id']
              . ';movement_id:' . (int)$alert['movement_id'] . ';');
    txCommit();
    out(['id' => (string)$id, 'status' => $target]);
}

function actionAlertsAcknowledge($user) { actionAlertsSetStatus($user, 'acknowledged'); }
function actionAlertsResolve($user)     { actionAlertsSetStatus($user, 'resolved'); }

/* ------------------------------------------------------------------ fake-trip detection */

/** Suspicious-trip flags (Feature 2): movements are flagged for owner
 *  review, never blocked. Rules, evaluated server-side on movement
 *  create (duplicate receipt only — price/duration are not final yet)
 *  and on movement close (all three):
 *   - price_below_minimum: closed EGP price below the owner-set minimum
 *     (settings trip_flag_min_price_egp); a minimum of 0 keeps this
 *     rule honestly
 *     off until the owner sets a real minimum. Non-EGP prices are skipped
 *     (no exchange rate to compare with).
 *   - impossible_duration: distance > 0 with zero/negative duration
 *     (in_time <= out_time; a trip past midnight therefore flags for
 *     review, it is not accused), or average speed above the owner-set
 *     limit (settings trip_flag_max_speed_kmh, default 140; 0 turns the
 *     speed part off, zero/negative duration still flags).
 *   - duplicate_receipt: same receipt_no on another non-cancelled
 *     movement, scoped globally (receipt numbers are company-wide, as
 *     the old unique key was). The unique key was dropped by
 *     migration-02 so a duplicate is recorded and flagged, not refused.
 *  One flag row per (movement, flag_type): re-evaluation refreshes an
 *  open flag's figures and never reopens a reviewed/dismissed one.
 *  metric_value/threshold_value carry the compared numbers (price vs
 *  minimum, average speed vs limit; null for duplicate receipt). */

function tripFlagTypeAr($type)
{
    $map = [
        'price_below_minimum' => 'سعر أقل من الحد الأدنى',
        'impossible_duration' => 'مدة غير منطقية للمسافة',
        'duplicate_receipt'   => 'رقم إيصال مكرر',
    ];
    return isset($map[$type]) ? $map[$type] : (string)$type;
}

/** Minutes since midnight for an 'HH:MM' time, or null when unparsable. */
function timeToMinutes($time)
{
    $time = sstr($time);
    if (!preg_match('/^(\d{1,2}):(\d{2})/', $time, $m)) { return null; }
    return ((int)$m[1]) * 60 + (int)$m[2];
}

/** Persist one flag + audit entry. Caller holds the transaction.
 *  Returns the new flag id, or null when the (movement, type) flag
 *  already existed (open flags get their figures refreshed in place). */
function createTripFlag($user, $shift, $car, $driverId, $movementId,
                        $type, $details, $metric, $threshold, $relatedMovementId)
{
    $existing = qOne('SELECT id, status FROM trip_flags
                      WHERE movement_id = ? AND flag_type = ?',
                     [(int)$movementId, $type]);
    if ($existing !== null) {
        if ($existing['status'] === 'open') {
            q('UPDATE trip_flags
               SET details = ?, metric_value = ?, threshold_value = ?,
                   related_movement_id = ?
               WHERE id = ?',
              [$details, $metric, $threshold, $relatedMovementId,
               (int)$existing['id']]);
        }
        return null;
    }
    q('INSERT INTO trip_flags
         (movement_id, related_movement_id, car_id, driver_id, shift_id,
          branch_id, supervisor_id, created_by, flag_type, details,
          metric_value, threshold_value, status)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [(int)$movementId, $relatedMovementId, (int)$car['id'], (int)$driverId,
       (int)$shift['id'], (int)$shift['branch_id'], (int)$shift['supervisor_id'],
       (int)$user['id'], $type, $details, $metric, $threshold, 'open']);
    $flagId = (int)db()->lastInsertId();
    audit((int)$user['id'],
          'تنبيه رحلة مشبوهة — ' . tripFlagTypeAr($type)
              . ' — سيارة ' . $car['plate'] . ' — ' . $details,
          'trip_flag', $flagId,
          'shift_id:' . (int)$shift['id'] . ';movement_id:' . (int)$movementId
              . ';car_id:' . (int)$car['id'] . ';flag_type:' . $type . ';');
    return $flagId;
}

/** Evaluate the fake-trip rules for one movement. Flag-only: this never
 *  fails the movement operation. $vals carries the final movement values
 *  (price, currency, receipt, kmOut, kmIn, outTime, inTime); price and
 *  duration are only judged at close ($isClose), when they are final.
 *  Returns the ids of newly created flags. Caller holds the transaction. */
function detectTripFlags($user, $shift, $car, $driverId, $movementId, $vals, $isClose)
{
    $settings = settingsValues();
    $created = [];

    if ($isClose) {
        // (a) Price below the owner-set minimum.
        $minPrice = (float)$settings['trip_flag_min_price_egp'];
        $price = (float)$vals['price'];
        // Free/tourism orders are price 0 by design — never flag them.
        $tripType = isset($vals['tripType']) ? $vals['tripType'] : 'paid';
        if ($tripType === 'paid' && $minPrice > 0
            && $vals['currency'] === 'EGP' && $price < $minPrice) {
            $belowDetails = 'السعر المسجل ' . num0($price)
                . ' ج.م أقل من الحد الأدنى المعتمد ' . num0($minPrice) . ' ج.م';
            $flagId = createTripFlag(
                $user, $shift, $car, $driverId, $movementId,
                'price_below_minimum', $belowDetails,
                round($price, 2), round($minPrice, 2), null);
            if ($flagId !== null) { $created[] = $flagId; }
        }

        // (b) Impossible duration for the distance covered.
        if ($vals['kmIn'] !== null) {
            $distance = round((float)$vals['kmIn'] - (float)$vals['kmOut'], 1);
            $outMin = timeToMinutes($vals['outTime']);
            $inMin = timeToMinutes($vals['inTime']);
            if ($distance > 0 && $outMin !== null && $inMin !== null) {
                $duration = $inMin - $outMin;
                $maxSpeed = (float)$settings['trip_flag_max_speed_kmh'];
                if ($duration <= 0) {
                    $details = $duration === 0
                        ? 'مسافة ' . num0($distance)
                            . ' كم ووقت الدخول هو نفس وقت الخروج ('
                            . sstr($vals['outTime']) . ') — مدة صفر'
                        : 'مسافة ' . num0($distance) . ' كم ووقت الدخول ('
                            . sstr($vals['inTime']) . ') قبل وقت الخروج ('
                            . sstr($vals['outTime'])
                            . ') — قد تكون رحلة عبر منتصف الليل وتحتاج مراجعة';
                    $flagId = createTripFlag(
                        $user, $shift, $car, $driverId, $movementId,
                        'impossible_duration', $details,
                        null, $maxSpeed > 0 ? round($maxSpeed, 2) : null, null);
                    if ($flagId !== null) { $created[] = $flagId; }
                } elseif ($maxSpeed > 0) {
                    $speed = round($distance / ($duration / 60), 1);
                    if ($speed > $maxSpeed) {
                        $flagId = createTripFlag(
                            $user, $shift, $car, $driverId, $movementId,
                            'impossible_duration',
                            'مسافة ' . num0($distance) . ' كم في ' . $duration
                                . ' دقيقة = متوسط سرعة ' . num0($speed)
                                . ' كم/ساعة، أعلى من الحد المنطقي '
                                . num0($maxSpeed) . ' كم/ساعة',
                            $speed, round($maxSpeed, 2), null);
                        if ($flagId !== null) { $created[] = $flagId; }
                    }
                }
            }
        }
    }

    // (c) Duplicate receipt number, global scope, cancelled excluded.
    $receipt = trim(normDigitsStr(sstr($vals['receipt'])));
    if ($receipt !== '') {
        /* Legacy receipts may be stored with Arabic-Indic digits: match both forms. */
        $receiptAr = strtr($receipt, ['0'=>'٠','1'=>'١','2'=>'٢','3'=>'٣','4'=>'٤',
                                       '5'=>'٥','6'=>'٦','7'=>'٧','8'=>'٨','9'=>'٩']);
        $other = qOne("SELECT id FROM movements
                       WHERE receipt_no IN (?, ?) AND id <> ? AND status <> 'cancelled'
                       ORDER BY id ASC LIMIT 1",
                      [$receipt, $receiptAr, (int)$movementId]);
        if ($other !== null) {
            $flagId = createTripFlag(
                $user, $shift, $car, $driverId, $movementId,
                'duplicate_receipt',
                'رقم الإيصال ' . $receipt
                    . ' مستخدم أيضاً في حركة أخرى (رقم #' . (int)$other['id'] . ')',
                null, null, (int)$other['id']);
            if ($flagId !== null) { $created[] = $flagId; }
        }
    }

    return $created;
}

function shapeTripFlag($r)
{
    return [
        'id'                => sid($r['id']),
        'movementId'        => sid($r['movement_id']),
        'relatedMovementId' => sid($r['related_movement_id']),
        'flagType'          => sstr($r['flag_type']),
        'flagTypeLbl'       => tripFlagTypeAr($r['flag_type']),
        'details'           => sstr($r['details']),
        'metricValue'       => num($r['metric_value']),
        'thresholdValue'    => num($r['threshold_value']),
        'carId'             => sid($r['car_id']),
        'plate'             => sstr($r['plate']),
        'model'             => sstr($r['model']),
        'driverId'          => sid($r['driver_id']),
        'driverName'        => sstr($r['driver_name']),
        'branchId'          => sid($r['branch_id']),
        'branchName'        => sstr($r['branch_name']),
        'shiftId'           => sid($r['shift_id']),
        'shiftSerial'       => (int)$r['shift_serial'],
        'supervisorId'      => sid($r['supervisor_id']),
        'supervisorName'    => sstr($r['supervisor_name']),
        'createdByName'     => sstr($r['created_by_name']),
        'movementStatus'    => sstr($r['movement_status']),
        'moveDate'          => dstr($r['move_date']),
        'outTime'           => tstr($r['out_time']),
        'inTime'            => tstr($r['in_time']),
        'kmOut'             => num0($r['km_out']),
        'kmIn'              => num($r['km_in']),
        'price'             => num($r['price']),
        'currency'          => sstr($r['currency']),
        'receipt'           => sstr($r['receipt_no']),
        'fromPlace'         => sstr($r['from_place']),
        'toPlace'           => sstr($r['to_place']),
        'status'            => sstr($r['status']),
        'reviewedByName'    => sstr($r['reviewed_by_name']),
        'reviewedAt'        => $r['reviewed_at'] === null ? null : (string)$r['reviewed_at'],
        'reviewNote'        => sstr($r['review_note']),
        'createdAt'         => sstr($r['created_at']),
    ];
}

/** Flags visible to the caller: trip_flags.view required; owner sees all,
 *  a granted non-owner only his branches. Open first, then newest. */
function tripFlagsForUser($user)
{
    if (!hasPerm($user, 'trip_flags.view')) { return []; }
    $sql = 'SELECT tf.*, c.plate, c.model, d.name AS driver_name,
                   br.name AS branch_name, sh.serial AS shift_serial,
                   sup.name AS supervisor_name, cb.name AS created_by_name,
                   rb.name AS reviewed_by_name,
                   m.move_date, m.out_time, m.in_time, m.km_out, m.km_in,
                   m.price, m.currency, m.receipt_no, m.from_place, m.to_place,
                   m.status AS movement_status
            FROM trip_flags tf
            JOIN movements m ON m.id = tf.movement_id
            JOIN cars c ON c.id = tf.car_id
            JOIN drivers d ON d.id = tf.driver_id
            JOIN branches br ON br.id = tf.branch_id
            JOIN shifts sh ON sh.id = tf.shift_id
            LEFT JOIN users sup ON sup.id = tf.supervisor_id
            LEFT JOIN users cb ON cb.id = tf.created_by
            LEFT JOIN users rb ON rb.id = tf.reviewed_by';
    $params = [];
    if (!isOwner($user)) {
        if (empty($user['branch_ids'])) { return []; }
        $sql .= ' WHERE tf.branch_id IN (' . inPlaceholders($user['branch_ids']) . ')';
        $params = $user['branch_ids'];
    }
    $sql .= " ORDER BY (tf.status <> 'open') ASC, tf.id DESC LIMIT 300";
    $flags = [];
    foreach (qAll($sql, $params) as $r) {
        $flags[] = shapeTripFlag($r);
    }
    return $flags;
}

/** Mark a flag reviewed or dismissed (with an optional note). */
function actionTripFlagsSetStatus($user, $target)
{
    requirePerm($user, 'trip_flags.manage');
    $b = body();
    $id = vInt($b, ['id', 'flag_id', 'flagId'], 'التنبيه', true, 1);
    $note = trim(vStr($b, ['review_note', 'reviewNote', 'note'],
                      'ملاحظة المراجعة', false, 500, ''));
    txBegin();
    $flag = qOne('SELECT * FROM trip_flags WHERE id = ? FOR UPDATE', [$id]);
    if ($flag === null) { failNotFound('التنبيه غير موجود'); }
    if (!isOwner($user)) { requireBranchAccess($user, (int)$flag['branch_id']); }
    if ($flag['status'] === $target) {
        txCommit();
        out(['id' => (string)$id, 'status' => $target]);
    }
    $car = getCar((int)$flag['car_id']);
    q('UPDATE trip_flags
       SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = ?
       WHERE id = ?',
      [$target, (int)$user['id'], $note === '' ? null : $note, $id]);
    $verb = $target === 'reviewed' ? 'مراجعة' : 'استبعاد';
    audit((int)$user['id'],
          $verb . ' تنبيه رحلة مشبوهة — ' . tripFlagTypeAr($flag['flag_type'])
              . ' — سيارة ' . $car['plate']
              . ($note !== '' ? ' — ملاحظة: ' . $note : ''),
          'trip_flag', $id,
          'shift_id:' . (int)$flag['shift_id']
              . ';movement_id:' . (int)$flag['movement_id']
              . ';flag_type:' . $flag['flag_type'] . ';');
    txCommit();
    out(['id' => (string)$id, 'status' => $target]);
}

function actionTripFlagsReview($user)  { actionTripFlagsSetStatus($user, 'reviewed'); }
function actionTripFlagsDismiss($user) { actionTripFlagsSetStatus($user, 'dismissed'); }


/* ------------------------------------------------------------------ device fingerprint */

/** Device fingerprint per employee (Feature 4): the browser generates a
 *  persistent UUID in localStorage and sends it (with user agent, platform
 *  and screen) on login and attendance check-in/out; only its SHA-256 hash
 *  is stored in user_devices. The first device seen for a user is
 *  auto-approved (baseline; approved_by stays NULL = system). Every later
 *  new device starts 'pending': login and attendance are still allowed,
 *  but the owner is alerted (devices.view surface in bootstrap, like
 *  odometer/trip-flag alerts) and attendance records carry the device
 *  reference + status snapshot. A 'blocked' device cannot log in or record
 *  attendance; blocking takes effect at the next login and immediately
 *  for attendance (an already-open session is not killed mid-work).
 *  Honest limit: this is a browser fingerprint — clearing site data or
 *  switching browser looks like a new device, which then appears as
 *  pending for the owner. A request with no fingerprint at all (old cached
 *  page / API client) is allowed but recorded as device-less in the audit
 *  log and on the attendance record, never silently treated as approved. */

function deviceStatusAr($status)
{
    $map = ['approved' => 'معتمد', 'pending' => 'بانتظار الاعتماد',
            'blocked' => 'محظور'];
    return isset($map[$status]) ? $map[$status] : (string)$status;
}

/** Parse + validate the fingerprint payload (nested device{...} or flat
 *  device_uuid/... keys). Returns null when absent or malformed. */
function deviceFingerprintFromBody($b)
{
    $dev = inp($b, ['device'], null);
    $src = is_array($dev) ? $dev : $b;
    $uuid = inp($src, ['uuid', 'device_uuid', 'deviceUuid'], null);
    if (!is_string($uuid) && !is_numeric($uuid)) { return null; }
    $uuid = trim((string)$uuid);
    if (!preg_match('/^[A-Za-z0-9_-]{8,128}$/', $uuid)) { return null; }
    $ua = inp($src, ['user_agent', 'userAgent'], null);
    if (!is_string($ua) || trim($ua) === '') {
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string)$_SERVER['HTTP_USER_AGENT'] : '';
    }
    $platform = inp($src, ['platform'], null);
    if (!is_string($platform)) { $platform = ''; }
    $platform = trim((string)preg_replace('/[\x00-\x1F\x7F]/u', '', $platform));
    $screen = inp($src, ['screen'], null);
    if (!is_string($screen) || !preg_match('/^\d{1,5}x\d{1,5}(@\d(\.\d)?)?$/', trim($screen))) {
        $screen = '';
    }
    return [
        'uuid'      => $uuid,
        'userAgent' => mb_substr(trim($ua), 0, 500),
        'platform'  => mb_substr($platform, 0, 100),
        'screen'    => trim($screen),
    ];
}

/** Register/refresh the caller's device for a user. MUST be called outside
 *  a transaction (login, and attendance before its insert transaction) so
 *  the blocked-device audit + last_seen survive the 403. Returns
 *  ['id'=>, 'status'=>, 'isNew'=>, 'isFirst'=>] or null without fingerprint.
 *  Fails 403 device_blocked for a blocked device. */
function registerUserDevice($userId, $userName, $fp, $context)
{
    if ($fp === null) { return null; }
    $contextAr = $context === 'login' ? 'تسجيل الدخول' : 'تسجيل الحضور والانصراف';
    $hash = hash('sha256', $fp['uuid']);
    $startedTx = false;
    if (!db()->inTransaction()) { txBegin(); $startedTx = true; }
    // Lock the user row so two simultaneous first logins cannot both
    // become the auto-approved baseline device.
    qOne('SELECT id FROM users WHERE id = ? FOR UPDATE', [(int)$userId]);
    $existing = qOne('SELECT * FROM user_devices
                      WHERE user_id = ? AND device_uuid_hash = ? FOR UPDATE',
                     [(int)$userId, $hash]);
    if ($existing !== null) {
        // Keep the stored value when the new fingerprint field is empty.
        // Done in PHP, not in SQL: with native prepares
        // (ATTR_EMULATE_PREPARES=false) MariaDB fatals on a NULLIF
        // placeholder inside COALESCE, breaking repeat-device logins.
        $ua = $fp['userAgent'] !== '' ? $fp['userAgent'] : $existing['user_agent'];
        $platform = $fp['platform'] !== '' ? $fp['platform'] : $existing['platform'];
        $screen = $fp['screen'] !== '' ? $fp['screen'] : $existing['screen'];
        q('UPDATE user_devices
           SET last_seen_at = NOW(), seen_count = seen_count + 1, last_ip = ?,
               user_agent = ?, platform = ?, screen = ?
           WHERE id = ?',
          [clientIp(), $ua, $platform, $screen, (int)$existing['id']]);
        if ($existing['status'] === 'blocked') {
            audit((int)$userId,
                  'محاولة ' . $contextAr . ' من جهاز محظور — ' . $userName,
                  'user_device', (int)$existing['id'],
                  'device_status:blocked;context:' . $context . ';');
            if ($startedTx) { txCommit(); }
            fail(403, 'device_blocked',
                 'هذا الجهاز محظور من الإدارة — لا يمكن تسجيل الدخول أو الحضور منه. تواصل مع المدير لو ده جهازك فعلاً');
        }
        if ($startedTx) { txCommit(); }
        return ['id' => (int)$existing['id'], 'status' => (string)$existing['status'],
                'isNew' => false, 'isFirst' => false];
    }
    $deviceCount = (int)qVal('SELECT COUNT(*) FROM user_devices WHERE user_id = ?',
                             [(int)$userId]);
    $isFirst = $deviceCount === 0;
    $status = $isFirst ? 'approved' : 'pending';
    $approvedAt = $isFirst ? date('Y-m-d H:i:s') : null;
    q('INSERT INTO user_devices
         (user_id, device_uuid_hash, user_agent, platform, screen, status,
          seen_count, last_ip, first_seen_at, last_seen_at, approved_at)
       VALUES (?, ?, ?, ?, ?, ?, 1, ?, NOW(), NOW(), ?)',
      [(int)$userId, $hash,
       $fp['userAgent'] === '' ? null : $fp['userAgent'],
       $fp['platform'] === '' ? null : $fp['platform'],
       $fp['screen'] === '' ? null : $fp['screen'],
       $status, clientIp(), $approvedAt]);
    $deviceId = (int)db()->lastInsertId();
    $auditText = $isFirst
        ? 'تسجيل أول جهاز للموظف واعتماده تلقائياً — ' . $userName
        : 'جهاز جديد للموظف بانتظار اعتماد المدير — ' . $userName;
    audit((int)$userId, $auditText, 'user_device', $deviceId,
          'device_status:' . $status . ';context:' . $context
              . ';platform:' . $fp['platform'] . ';screen:' . $fp['screen'] . ';');
    if ($startedTx) { txCommit(); }
    return ['id' => $deviceId, 'status' => $status,
            'isNew' => true, 'isFirst' => $isFirst];
}

function shapeUserDevice($r)
{
    $labelParts = [];
    if (sstr($r['platform']) !== '') { $labelParts[] = sstr($r['platform']); }
    if (sstr($r['screen']) !== '') { $labelParts[] = sstr($r['screen']); }
    $isCurrent = isset($_SESSION['user_device_id'])
        && (int)$_SESSION['user_device_id'] === (int)$r['id'];
    return [
        'id'              => sid($r['id']),
        'userId'          => sid($r['user_id']),
        'userName'        => sstr($r['user_name']),
        'username'        => sstr($r['username']),
        'roleLbl'         => roleLabel($r['role_code'], $r['role_name_ar']),
        'status'          => sstr($r['status']),
        'statusLbl'       => deviceStatusAr($r['status']),
        'deviceLabel'     => implode(' · ', $labelParts),
        'userAgent'       => sstr($r['user_agent']),
        'platform'        => sstr($r['platform']),
        'screen'          => sstr($r['screen']),
        'seenCount'       => (int)$r['seen_count'],
        'lastIp'          => sstr($r['last_ip']),
        'firstSeenAt'     => sstr($r['first_seen_at']),
        'lastSeenAt'      => sstr($r['last_seen_at']),
        'approvedByName'  => sstr($r['approved_by_name']),
        'approvedAt'      => $r['approved_at'] === null ? null : (string)$r['approved_at'],
        'blockedByName'   => sstr($r['blocked_by_name']),
        'blockedAt'       => $r['blocked_at'] === null ? null : (string)$r['blocked_at'],
        'isCurrentDevice' => $isCurrent,
    ];
}

/** User ids whose devices the caller may see/manage: null = all (owner).
 *  A granted non-owner is scoped to himself plus non-owner users sharing
 *  one of his branches (devices have no branch of their own, and the
 *  owner's devices are never exposed to a granted supervisor). */
function deviceScopeUserIds($user)
{
    if (isOwner($user)) { return null; }
    $ids = [(int)$user['id']];
    if (!empty($user['branch_ids'])) {
        foreach (qAll('SELECT DISTINCT ub.user_id
                       FROM user_branches ub
                       JOIN users u ON u.id = ub.user_id
                       JOIN roles r ON r.id = u.role_id
                       WHERE r.code <> \'owner\'
                         AND ub.branch_id IN (' . inPlaceholders($user['branch_ids']) . ')',
                      $user['branch_ids']) as $r) {
            $ids[] = (int)$r['user_id'];
        }
    }
    return array_values(array_unique($ids));
}

/** Devices visible to the caller: devices.view required, scoped as above.
 *  Pending first (the owner alert), then approved, then blocked. The
 *  stored UUID hash is never exposed. */
function userDevicesForUser($user)
{
    if (!hasPerm($user, 'devices.view')) { return []; }
    $sql = 'SELECT ud.*, u.name AS user_name, u.username,
                   r.code AS role_code, r.name_ar AS role_name_ar,
                   ab.name AS approved_by_name, bb.name AS blocked_by_name
            FROM user_devices ud
            JOIN users u ON u.id = ud.user_id
            JOIN roles r ON r.id = u.role_id
            LEFT JOIN users ab ON ab.id = ud.approved_by
            LEFT JOIN users bb ON bb.id = ud.blocked_by';
    $params = [];
    $scope = deviceScopeUserIds($user);
    if ($scope !== null) {
        $sql .= ' WHERE ud.user_id IN (' . inPlaceholders($scope) . ')';
        $params = $scope;
    }
    $sql .= " ORDER BY FIELD(ud.status, 'pending', 'approved', 'blocked'),
              ud.last_seen_at DESC, ud.id DESC LIMIT 500";
    $devices = [];
    foreach (qAll($sql, $params) as $r) {
        $devices[] = shapeUserDevice($r);
    }
    return $devices;
}

/** Approve (pending/blocked -> approved) or block a device. */
function actionDevicesSetStatus($user, $target)
{
    requirePerm($user, 'devices.manage');
    $b = body();
    $id = vInt($b, ['id', 'device_id', 'deviceId'], 'الجهاز', true, 1);
    txBegin();
    $device = qOne('SELECT * FROM user_devices WHERE id = ? FOR UPDATE', [$id]);
    if ($device === null) { failNotFound('الجهاز غير موجود'); }
    $scope = deviceScopeUserIds($user);
    if ($scope !== null && !in_array((int)$device['user_id'], $scope, true)) {
        failForbidden('أجهزة هذا الموظف خارج نطاق صلاحياتك');
    }
    if ($device['status'] === $target) {
        txCommit();
        out(['id' => (string)$id, 'status' => $target]);
    }
    if ($target === 'blocked' && isset($_SESSION['user_device_id'])
        && (int)$_SESSION['user_device_id'] === $id) {
        failConflict('لا يمكنك حظر الجهاز الذي تستخدمه الآن — ادخل من جهاز آخر واحظره من هناك');
    }
    $ownerName = (string)qVal('SELECT name FROM users WHERE id = ?',
                               [(int)$device['user_id']]);
    if ($target === 'approved') {
        q("UPDATE user_devices
           SET status = 'approved', approved_by = ?, approved_at = NOW(),
               blocked_by = NULL, blocked_at = NULL
           WHERE id = ?", [(int)$user['id'], $id]);
        $verb = 'اعتماد جهاز موظف';
    } else {
        q("UPDATE user_devices
           SET status = 'blocked', blocked_by = ?, blocked_at = NOW()
           WHERE id = ?", [(int)$user['id'], $id]);
        $verb = 'حظر جهاز موظف';
    }
    $label = trim(sstr($device['platform']) . ' ' . sstr($device['screen']));
    audit((int)$user['id'],
          $verb . ' — ' . $ownerName . ($label !== '' ? ' (' . $label . ')' : ''),
          'user_device', $id,
          'user_id:' . (int)$device['user_id']
              . ';from_status:' . $device['status'] . ';to_status:' . $target . ';');
    txCommit();
    out(['id' => (string)$id, 'status' => $target]);
}

function actionDevicesApprove($user) { actionDevicesSetStatus($user, 'approved'); }
function actionDevicesBlock($user)   { actionDevicesSetStatus($user, 'blocked'); }

/* ------------------------------------------------------------------ movements */

/* ------------------------------------------------------------------ advance bookings */

/** Advance bookings + scheduling (Feature 5): a booking is created ahead
 *  of the trip (new -> confirmed -> assigned), dispatched to the driver
 *  over WhatsApp, then converted into a real movement inside an open
 *  shift at the branch (movements.booking_id, unique). Closing that
 *  movement completes the booking; cancelling it returns the booking to
 *  assigned and severs the link so it can be converted again.
 *  Conflict rule: assigning a car/driver whose other live booking
 *  (new/confirmed/assigned/in_progress) overlaps the pickup window
 *  [pickup_at, pickup_at + duration_minutes), or who is on an open
 *  movement while the pickup window intersects the near term, is blocked
 *  with 409 booking_conflict — the dispatcher may force it only with a
 *  recorded reason (warn-with-reason, like the odometer gap). A car in
 *  maintenance or an inactive car/driver can never be assigned.
 *  WhatsApp dispatch is a wa.me deep link with a prefilled Arabic
 *  message opened in the dispatcher's own WhatsApp; dispatched_at/by
 *  record when that dispatch was prepared. Upgrade path: when the
 *  client contracts a WhatsApp Business API account, replace the wa.me
 *  link in actionBookingsDispatch with a server-side template send and
 *  store the provider message id — no schema change needed for the
 *  timestamp/by already recorded here. */

function bookingStatusAr($status)
{
    $map = [
        'new' => 'جديد', 'confirmed' => 'مؤكد', 'assigned' => 'تم التعيين',
        'in_progress' => 'جارٍ الآن', 'completed' => 'مكتمل',
        'cancelled' => 'ملغي', 'no_show' => 'لم يحضر العميل',
    ];
    return isset($map[$status]) ? $map[$status] : (string)$status;
}

function bookingPayAr($pay)
{
    $map = [
        'cash' => 'نقدي', 'visa' => 'فيزا', 'hotel' => 'إضافة على الغرفة',
        'hotel_credit' => 'إضافة على الغرفة',
        'casino' => 'ائتمان كازينو', 'room' => 'إضافة على الغرفة',
    ];
    return isset($map[$pay]) ? $map[$pay] : '';
}

/** Pickup datetime from 'YYYY-MM-DDTHH:MM' (datetime-local) or with seconds. */
function vDateTime($b, $keys, $label, $required = false, $default = null)
{
    $v = inp($b, $keys, null);
    if ($v === null || $v === '') {
        if ($required) { failValidation('حقل «' . $label . '» مطلوب'); }
        return $default;
    }
    $v = str_replace('T', ' ', trim((string)$v));
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i'] as $fmt) {
        $dt = DateTime::createFromFormat($fmt, $v);
        if ($dt !== false && $dt->format($fmt) === $v) {
            return $dt->format('Y-m-d H:i:s');
        }
    }
    failValidation('موعد «' . $label . '» غير صالح');
    return $default;
}

function shapeBooking($r)
{
    $pickup = sstr($r['pickup_at']);
    $trackingLink = shapeTrackingLinkMeta($r);
    if ($trackingLink !== null && sstr($r['status']) === 'completed'
        && !empty($r['updated_at'])
        && strtotime((string)$r['updated_at']) + 2 * 3600 < time()) {
        // Public view stops 2 hours after the trip completed.
        $trackingLink = null;
    }
    return [
        'id'               => sid($r['id']),
        'branchId'         => sid($r['branch_id']),
        'branchName'       => sstr($r['branch_name']),
        'clientName'       => sstr($r['client_name']),
        'clientPhone'      => sstr($r['client_phone']),
        'roomNo'           => sstr($r['room_no']),
        'pickupAt'         => $pickup,
        'pickupDate'       => substr($pickup, 0, 10),
        'pickupTime'       => substr($pickup, 11, 5),
        'durationMinutes'  => (int)$r['duration_minutes'],
        'from'             => sstr($r['from_place']),
        'to'               => sstr($r['to_place']),
        'passengers'       => $r['passengers'] === null ? null : (int)$r['passengers'],
        'notes'            => sstr($r['notes']),
        'requestedCarType' => sstr($r['requested_car_type']),
        'expectedPay'      => normalizePayMethod($r['expected_pay_method']),
        'expectedPrice'    => num($r['expected_price']),
        'estimatedKm'      => isset($r['estimated_km']) ? num($r['estimated_km']) : null,
        'status'           => sstr($r['status']),
        'statusLbl'        => bookingStatusAr($r['status']),
        'carId'            => sid($r['car_id']),
        'driverId'         => sid($r['driver_id']),
        'carPlate'         => sstr($r['car_plate']),
        'carModel'         => sstr($r['car_model']),
        'driverName'       => sstr($r['driver_name']),
        'driverPhone'      => sstr($r['driver_phone']),
        'movementId'       => sid($r['movement_id']),
        'movementStatus'   => sstr($r['movement_status']),
        'dispatchedAt'     => $r['dispatched_at'] === null ? null : (string)$r['dispatched_at'],
        'dispatchedByName' => sstr($r['dispatched_by_name']),
        'cancelReason'     => sstr($r['cancel_reason']),
        'createdByName'    => sstr($r['created_by_name']),
        'createdAt'        => sstr($r['created_at']),
        'trackingLink'     => $trackingLink,
        'ratingLink'       => shapeRatingLinkMeta($r),
        'tripRating'       => shapeTripRatingSummary($r),
    ];
}

function bookingSelectSql()
{
    return 'SELECT b.*, br.name AS branch_name,
                   c.plate AS car_plate, c.model AS car_model,
                   d.name AS driver_name, d.phone AS driver_phone,
                   m.id AS movement_id, m.status AS movement_status,
                   cb.name AS created_by_name, db.name AS dispatched_by_name,
                   tl.id AS tracking_link_id,
                   tl.expires_at AS tracking_expires_at,
                   tl.created_at AS tracking_created_at,
                   tl.view_count AS tracking_view_count,
                   tl.last_viewed_at AS tracking_last_viewed_at,
                   rl.id AS rating_link_id,
                   rl.expires_at AS rating_expires_at,
                   rl.created_at AS rating_created_at,
                   rl.view_count AS rating_view_count,
                   rl.last_viewed_at AS rating_last_viewed_at,
                   tr.id AS trip_rating_id,
                   tr.stars AS trip_rating_stars,
                   tr.created_at AS trip_rating_created_at
            FROM bookings b
            JOIN branches br ON br.id = b.branch_id
            LEFT JOIN cars c ON c.id = b.car_id
            LEFT JOIN drivers d ON d.id = b.driver_id
            LEFT JOIN movements m ON m.booking_id = b.id
            LEFT JOIN users cb ON cb.id = b.created_by
            LEFT JOIN users db ON db.id = b.dispatched_by
            LEFT JOIN tracking_links tl ON tl.id = (
                SELECT MAX(tl2.id) FROM tracking_links tl2
                WHERE tl2.booking_id = b.id
                  AND tl2.revoked_at IS NULL
                  AND tl2.expires_at > NOW())
            LEFT JOIN rating_links rl ON rl.id = (
                SELECT MAX(rl2.id) FROM rating_links rl2
                WHERE rl2.booking_id = b.id
                  AND rl2.revoked_at IS NULL
                  AND rl2.used_at IS NULL
                  AND rl2.expires_at > NOW())
            LEFT JOIN trip_ratings tr ON tr.booking_id = b.id';
}

function bookingsForUser($user)
{
    if (!hasPerm($user, 'bookings.view')) { return []; }
    $sql = bookingSelectSql()
        . ' WHERE b.pickup_at >= DATE_SUB(CURDATE(), INTERVAL 90 DAY)';
    $params = [];
    if (!isOwner($user)) {
        if (empty($user['branch_ids'])) { return []; }
        $sql .= ' AND b.branch_id IN (' . inPlaceholders($user['branch_ids']) . ')';
        $params = $user['branch_ids'];
    }
    $sql .= ' ORDER BY b.pickup_at ASC, b.id ASC LIMIT 1000';
    $rows = [];
    foreach (qAll($sql, $params) as $r) { $rows[] = shapeBooking($r); }
    return $rows;
}

function getBooking($user, $id, $forUpdate = false)
{
    $row = qOne('SELECT * FROM bookings WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''),
                [(int)$id]);
    if ($row === null) { failNotFound('الحجز غير موجود'); }
    if (!isOwner($user)) { requireBranchAccess($user, (int)$row['branch_id']); }
    return $row;
}

/** Validated booking fields for create ($existing null) or update. */
function bookingFields($user, $b, $existing)
{
    $isNew = $existing === null;
    if ($isNew) {
        $branchId = vInt($b, ['branch_id', 'branchId'], 'الفرع', true, 1);
    } else {
        $branchId = (int)$existing['branch_id'];
    }
    $branch = getBranch($branchId);
    if (!isOwner($user)) { requireBranchAccess($user, $branchId); }
    if ($branch['type'] !== 'hotel') {
        failValidation('الحجوزات تكون على فروع الفنادق فقط');
    }
    $pick = function ($keys) use ($b, $isNew) {
        if ($isNew) { return true; }
        foreach ((array)$keys as $k) {
            if (array_key_exists($k, $b)) { return true; }
        }
        return false;
    };
    $f = ['branch_id' => $branchId, '_branch' => $branch];
    $f['client_name'] = $pick(['client_name', 'clientName'])
        ? vStr($b, ['client_name', 'clientName'], 'اسم العميل', true, 150)
        : (string)$existing['client_name'];
    $f['client_phone'] = $pick(['client_phone', 'clientPhone'])
        ? normDigitsStr(vStr($b, ['client_phone', 'clientPhone'], 'هاتف العميل', false, 50, ''))
        : (string)$existing['client_phone'];
    if ($f['client_phone'] !== ''
        && !preg_match('/^[+0-9][0-9\s\-()]{5,24}$/', $f['client_phone'])) {
        failValidation('رقم هاتف العميل غير صالح');
    }
    $f['room_no'] = $pick(['room_no', 'roomNo'])
        ? vStr($b, ['room_no', 'roomNo'], 'رقم الغرفة', false, 50, '')
        : (string)$existing['room_no'];
    $f['pickup_at'] = $pick(['pickup_at', 'pickupAt'])
        ? vDateTime($b, ['pickup_at', 'pickupAt'], 'موعد الاستلام', true)
        : (string)$existing['pickup_at'];
    $f['duration_minutes'] = $pick(['duration_minutes', 'durationMinutes'])
        ? vInt($b, ['duration_minutes', 'durationMinutes'], 'المدة المتوقعة بالدقائق', false, 5, 1440, 60)
        : (int)$existing['duration_minutes'];
    $f['from_place'] = $pick(['from_place', 'from'])
        ? vStr($b, ['from_place', 'from'], 'بيان الرحلة — من', false, 255, '')
        : (string)$existing['from_place'];
    $f['to_place'] = $pick(['to_place', 'to'])
        ? vStr($b, ['to_place', 'to'], 'بيان الرحلة — إلى', false, 255, '')
        : (string)$existing['to_place'];
    if ($pick(['passengers'])) {
        $f['passengers'] = vInt($b, ['passengers'], 'عدد الركاب', false, 1, 50, null);
    } else {
        $f['passengers'] = $existing['passengers'] === null ? null : (int)$existing['passengers'];
    }
    $f['notes'] = $pick(['notes'])
        ? vStr($b, ['notes'], 'ملاحظات', false, 1000, '')
        : sstr($existing['notes']);
    $f['requested_car_type'] = $pick(['requested_car_type', 'requestedCarType'])
        ? vStr($b, ['requested_car_type', 'requestedCarType'], 'نوع السيارة المطلوب', false, 100, '')
        : (string)$existing['requested_car_type'];
    if ($pick(['expected_pay_method', 'expectedPay'])) {
        $f['expected_pay_method'] = normalizePayMethod(vEnum(
            $b, ['expected_pay_method', 'expectedPay'], 'طريقة الدفع المتوقعة',
            ['cash', 'visa', 'hotel', 'hotel_credit', 'casino', 'room'], false, null));
    } else {
        $f['expected_pay_method'] = normalizePayMethod($existing['expected_pay_method']);
    }
    if ($branch['pay_rule'] === 'room') { $f['expected_pay_method'] = 'room'; }
    if ($pick(['expected_price', 'expectedPrice'])) {
        $f['expected_price'] = vNum($b, ['expected_price', 'expectedPrice'],
                                    'السعر المتوقع', false, 0, 100000000, null);
    } else {
        $f['expected_price'] = $existing['expected_price'] === null
            ? null : (float)$existing['expected_price'];
    }
    if ($pick(['estimated_km', 'estimatedKm'])) {
        $f['estimated_km'] = vNum($b, ['estimated_km', 'estimatedKm'],
                                  'المسافة المتوقعة (كم)', false, 0, 100000, null);
    } else {
        $f['estimated_km'] = isset($existing['estimated_km'])
            && $existing['estimated_km'] !== null
            ? (float)$existing['estimated_km'] : null;
    }
    return $f;
}

function bookingAuditLabel($f, $branchName)
{
    return 'حجز ' . $f['client_name'] . ' — ' . $branchName
        . ' — الاستلام ' . substr((string)$f['pickup_at'], 0, 16);
}

function actionBookingsCreate($user)
{
    requirePerm($user, 'bookings.manage');
    $b = body();
    $f = bookingFields($user, $b, null);
    $branch = $f['_branch'];
    unset($f['_branch']);
    $status = vEnum($b, ['status'], 'حالة الحجز', ['new', 'confirmed'], false, 'new');
    txBegin();
    q('INSERT INTO bookings
         (branch_id, client_name, client_phone, room_no, pickup_at, duration_minutes,
          from_place, to_place, passengers, notes, requested_car_type,
          expected_pay_method, expected_price, estimated_km,
          status, created_by, updated_by)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [$f['branch_id'], $f['client_name'], $f['client_phone'], $f['room_no'],
       $f['pickup_at'], $f['duration_minutes'], $f['from_place'], $f['to_place'],
       $f['passengers'], $f['notes'] === '' ? null : $f['notes'],
       $f['requested_car_type'], $f['expected_pay_method'], $f['expected_price'],
       $f['estimated_km'],
       $status, (int)$user['id'], (int)$user['id']]);
    $id = (int)db()->lastInsertId();
    audit((int)$user['id'],
          'إنشاء ' . bookingAuditLabel($f, $branch['name'])
              . ' — الحالة ' . bookingStatusAr($status)
,
          'booking', $id, 'branch_id:' . (int)$f['branch_id'] . ';');
    txCommit();
    out(['id' => (string)$id, 'status' => $status]);
}

function actionBookingsUpdate($user)
{
    requirePerm($user, 'bookings.manage');
    $b = body();
    $id = vInt($b, ['id', 'booking_id', 'bookingId'], 'الحجز', true, 1);
    txBegin();
    $existing = getBooking($user, $id, true);
    if (in_array($existing['status'], ['in_progress', 'completed', 'cancelled', 'no_show'], true)) {
        failConflict('لا يمكن تعديل حجز حالته «' . bookingStatusAr($existing['status']) . '»');
    }
    $f = bookingFields($user, $b, $existing);
    $branch = $f['_branch'];
    unset($f['_branch']);
    $conflictReason = '';
    if ($existing['car_id'] !== null || $existing['driver_id'] !== null) {
        $conflicts = bookingConflicts($id,
            $existing['car_id'] === null ? null : (int)$existing['car_id'],
            $existing['driver_id'] === null ? null : (int)$existing['driver_id'],
            $f['pickup_at'], $f['duration_minutes']);
        $conflictReason = requireNoBookingConflict($b, $conflicts);
    }
    q('UPDATE bookings SET client_name = ?, client_phone = ?, room_no = ?,
          pickup_at = ?, duration_minutes = ?, from_place = ?, to_place = ?,
          passengers = ?, notes = ?, requested_car_type = ?,
          expected_pay_method = ?, expected_price = ?, estimated_km = ?,
          updated_by = ?
       WHERE id = ?',
      [$f['client_name'], $f['client_phone'], $f['room_no'], $f['pickup_at'],
       $f['duration_minutes'], $f['from_place'], $f['to_place'], $f['passengers'],
       $f['notes'] === '' ? null : $f['notes'], $f['requested_car_type'],
       $f['expected_pay_method'], $f['expected_price'], $f['estimated_km'],
       (int)$user['id'], $id]);
    audit((int)$user['id'],
          'تعديل ' . bookingAuditLabel($f, $branch['name'])
              . ($conflictReason !== '' ? ' — تجاوز تعارض: ' . $conflictReason : '')
,
          'booking', $id, 'branch_id:' . (int)$f['branch_id'] . ';');
    txCommit();
    out(['id' => (string)$id]);
}

/** Overlapping live bookings / near-term open movements for a car+driver. */
function bookingConflicts($excludeBookingId, $carId, $driverId, $pickupAt, $duration)
{
    $conflicts = [];
    if ($carId === null && $driverId === null) { return $conflicts; }
    $rows = qAll(
        "SELECT b.id, b.client_name, b.pickup_at, b.duration_minutes,
                b.car_id, b.driver_id, c.plate AS car_plate, d.name AS driver_name
         FROM bookings b
         LEFT JOIN cars c ON c.id = b.car_id
         LEFT JOIN drivers d ON d.id = b.driver_id
         WHERE b.id <> ?
           AND b.status IN ('new', 'confirmed', 'assigned', 'in_progress')
           AND ((? IS NOT NULL AND b.car_id = ?) OR (? IS NOT NULL AND b.driver_id = ?))
           AND b.pickup_at < DATE_ADD(?, INTERVAL ? MINUTE)
           AND DATE_ADD(b.pickup_at, INTERVAL b.duration_minutes MINUTE) > ?
         ORDER BY b.pickup_at",
        [(int)$excludeBookingId, $carId, $carId, $driverId, $driverId,
         $pickupAt, (int)$duration, $pickupAt]);
    foreach ($rows as $r) {
        $who = [];
        if ($carId !== null && (int)$r['car_id'] === (int)$carId) {
            $who[] = 'السيارة ' . sstr($r['car_plate']);
        }
        if ($driverId !== null && (int)$r['driver_id'] === (int)$driverId) {
            $who[] = 'السائق ' . sstr($r['driver_name']);
        }
        $conflicts[] = [
            'type' => 'booking',
            'bookingId' => sid($r['id']),
            'label' => implode(' و', $who) . ' محجوز في حجز متداخل للعميل '
                . sstr($r['client_name']) . ' — الاستلام '
                . substr((string)$r['pickup_at'], 0, 16)
                . ' (مدة متوقعة ' . (int)$r['duration_minutes'] . ' دقيقة)',
        ];
    }
    // Open movement: conflicts only while the pickup window intersects the
    // near term (a trip still out now cannot be promised for a pickup that
    // starts within its expected window; a pickup tomorrow is fine).
    $moves = qAll(
        "SELECT m.id, m.car_id, m.driver_id, m.out_time, m.to_place,
                c.plate AS car_plate, d.name AS driver_name
         FROM movements m
         JOIN cars c ON c.id = m.car_id
         JOIN drivers d ON d.id = m.driver_id
         WHERE m.status = 'open'
           AND ((? IS NOT NULL AND m.car_id = ?) OR (? IS NOT NULL AND m.driver_id = ?))
           AND ? < DATE_ADD(NOW(), INTERVAL ? MINUTE)
           AND DATE_ADD(?, INTERVAL ? MINUTE) > NOW()
         ORDER BY m.id",
        [$carId, $carId, $driverId, $driverId,
         $pickupAt, (int)$duration, $pickupAt, (int)$duration]);
    foreach ($moves as $r) {
        $who = [];
        if ($carId !== null && (int)$r['car_id'] === (int)$carId) {
            $who[] = 'السيارة ' . sstr($r['car_plate']);
        }
        if ($driverId !== null && (int)$r['driver_id'] === (int)$driverId) {
            $who[] = 'السائق ' . sstr($r['driver_name']);
        }
        $conflicts[] = [
            'type' => 'movement',
            'movementId' => sid($r['id']),
            'label' => implode(' و', $who) . ' في حركة مفتوحة الآن (خرجت '
                . sstr($r['out_time'])
                . (sstr($r['to_place']) !== '' ? ' إلى ' . sstr($r['to_place']) : '')
                . ') وموعد الاستلام قريب',
        ];
    }
    return $conflicts;
}

/** Block on conflict unless forced with a recorded reason. Returns reason. */
function requireNoBookingConflict($b, $conflicts)
{
    if (empty($conflicts)) { return ''; }
    $force = vBool($b, ['force_conflict', 'forceConflict'], false);
    if (!$force) {
        $labels = [];
        foreach ($conflicts as $c) { $labels[] = $c['label']; }
        fail(409, 'booking_conflict',
             'يوجد تعارض في التعيين: ' . implode('؛ ', $labels),
             ['conflicts' => $conflicts]);
    }
    $reason = trim(vStr($b, ['conflict_override_reason', 'conflictOverrideReason'],
                        'سبب تجاوز التعارض', false, 500, ''));
    if ($reason === '') {
        failValidation('يجب كتابة سبب تجاوز تعارض التعيين');
    }
    return $reason;
}

function validateBookingCarDriver($booking, $carId, $driverId)
{
    $car = null;
    $driver = null;
    if ($carId !== null) {
        $car = getCar($carId);
        // Cars serve all branches — no branch restriction on assignment.
        if ((int)$car['is_active'] !== 1) { failValidation('السيارة موقوفة'); }
        if ($car['base_status'] === 'maintenance') {
            failConflict('السيارة في الصيانة ولا يمكن تعيينها لحجز');
        }
    }
    if ($driverId !== null) {
        $driver = getDriver($driverId);
        if ((int)$driver['branch_id'] !== (int)$booking['branch_id']) {
            failValidation('السائق لا يتبع فرع الحجز');
        }
        if ((int)$driver['is_active'] !== 1) { failValidation('السائق موقوف'); }
    }
    return [$car, $driver];
}

function actionBookingsAssign($user)
{
    requirePerm($user, 'bookings.manage');
    $b = body();
    $id = vInt($b, ['id', 'booking_id', 'bookingId'], 'الحجز', true, 1);
    txBegin();
    $booking = getBooking($user, $id, true);
    if (!in_array($booking['status'], ['new', 'confirmed', 'assigned'], true)) {
        failConflict('لا يمكن تعيين سيارة/سائق لحجز حالته «'
            . bookingStatusAr($booking['status']) . '»');
    }
    // A key present with null/'' clears that side; an absent key keeps it.
    $carId = $booking['car_id'] === null ? null : (int)$booking['car_id'];
    if (array_key_exists('car_id', $b) || array_key_exists('carId', $b)) {
        $carId = vInt($b, ['car_id', 'carId'], 'السيارة', false, 1, null, null);
    }
    $driverId = $booking['driver_id'] === null ? null : (int)$booking['driver_id'];
    if (array_key_exists('driver_id', $b) || array_key_exists('driverId', $b)) {
        $driverId = vInt($b, ['driver_id', 'driverId'], 'السائق', false, 1, null, null);
    }
    list($car, $driver) = validateBookingCarDriver($booking, $carId, $driverId);
    $conflicts = bookingConflicts($id, $carId, $driverId,
                                  (string)$booking['pickup_at'],
                                  (int)$booking['duration_minutes']);
    $conflictReason = requireNoBookingConflict($b, $conflicts);
    if ($carId !== null || $driverId !== null) {
        $status = 'assigned';
    } elseif ($booking['status'] === 'assigned') {
        $status = 'confirmed';
    } else {
        $status = $booking['status'];
    }
    $driverChanged = $driverId !== ($booking['driver_id'] === null
        ? null : (int)$booking['driver_id']);
    q('UPDATE bookings SET car_id = ?, driver_id = ?, status = ?, updated_by = ?'
        . ($driverChanged ? ', dispatched_at = NULL, dispatched_by = NULL' : '')
        . ' WHERE id = ?',
      [$carId, $driverId, $status, (int)$user['id'], $id]);
    $parts = [];
    if ($car !== null) { $parts[] = 'سيارة ' . $car['plate']; }
    if ($driver !== null) { $parts[] = 'سائق ' . $driver['name']; }
    audit((int)$user['id'],
          'تعيين حجز ' . $booking['client_name'] . ' — الاستلام '
              . substr((string)$booking['pickup_at'], 0, 16) . ' — '
              . (empty($parts) ? 'إلغاء التعيين' : implode(' · ', $parts))
              . ($conflictReason !== '' ? ' — تجاوز تعارض: ' . $conflictReason : ''),
          'booking', $id, 'branch_id:' . (int)$booking['branch_id'] . ';');
    txCommit();
    out(['id' => (string)$id, 'status' => $status,
         'carId' => $carId === null ? null : (string)$carId,
         'driverId' => $driverId === null ? null : (string)$driverId]);
}

function actionBookingsStatus($user)
{
    requirePerm($user, 'bookings.manage');
    $b = body();
    $id = vInt($b, ['id', 'booking_id', 'bookingId'], 'الحجز', true, 1);
    $target = vEnum($b, ['status'], 'حالة الحجز',
                    ['new', 'confirmed', 'cancelled', 'no_show'], true);
    $reason = trim(vStr($b, ['cancel_reason', 'cancelReason', 'reason'],
                        'سبب الإلغاء', false, 255, ''));
    $allowed = [
        'new' => ['confirmed', 'cancelled', 'no_show'],
        'confirmed' => ['new', 'cancelled', 'no_show'],
        'assigned' => ['cancelled', 'no_show'],
        'in_progress' => [],
        'completed' => [],
        'cancelled' => [],
        'no_show' => [],
    ];
    txBegin();
    $booking = getBooking($user, $id, true);
    if ($booking['status'] === $target) {
        txCommit();
        out(['id' => (string)$id, 'status' => $target]);
    }
    if (!in_array($target, $allowed[$booking['status']], true)) {
        $hint = '';
        if ($target === 'confirmed' && $booking['status'] === 'assigned') {
            $hint = ' — لإلغاء التعيين استخدم زر التعيين واختر «بدون سيارة/سائق»';
        }
        failConflict('لا يمكن نقل حجز من «' . bookingStatusAr($booking['status'])
            . '» إلى «' . bookingStatusAr($target) . '»' . $hint);
    }
    q('UPDATE bookings SET status = ?, cancel_reason = ?, updated_by = ? WHERE id = ?',
      [$target, $target === 'cancelled' && $reason !== '' ? $reason : null,
       (int)$user['id'], $id]);
    audit((int)$user['id'],
          'حالة حجز ' . $booking['client_name'] . ' — الاستلام '
              . substr((string)$booking['pickup_at'], 0, 16) . ' — من «'
              . bookingStatusAr($booking['status']) . '» إلى «'
              . bookingStatusAr($target) . '»'
              . ($target === 'cancelled' && $reason !== '' ? ' — السبب: ' . $reason : ''),
          'booking', $id, 'branch_id:' . (int)$booking['branch_id'] . ';');
    txCommit();
    out(['id' => (string)$id, 'status' => $target]);
}

/** Free/busy cars + drivers of a branch for a requested pickup window. */
function actionBookingsAvailability($user)
{
    requirePerm($user, 'bookings.view');
    $g = $_GET;
    $branchId = vInt($g, ['branch_id', 'branchId'], 'الفرع', true, 1);
    $branch = getBranch($branchId);
    if (!isOwner($user)) { requireBranchAccess($user, $branchId); }
    $pickupAt = vDateTime($g, ['pickup_at', 'pickupAt'], 'موعد الاستلام', true);
    $duration = vInt($g, ['duration_minutes', 'durationMinutes'],
                     'المدة المتوقعة بالدقائق', false, 5, 1440, 60);
    $excludeId = vInt($g, ['exclude_booking_id', 'excludeBookingId'],
                      'الحجز', false, 1, null, 0);

    $busyCar = [];
    $busyDriver = [];
    $overlap = qAll(
        "SELECT b.id, b.client_name, b.pickup_at, b.car_id, b.driver_id
         FROM bookings b
         WHERE b.id <> ? AND b.branch_id = ?
           AND b.status IN ('new', 'confirmed', 'assigned', 'in_progress')
           AND b.pickup_at < DATE_ADD(?, INTERVAL ? MINUTE)
           AND DATE_ADD(b.pickup_at, INTERVAL b.duration_minutes MINUTE) > ?
         ORDER BY b.pickup_at",
        [$excludeId, $branchId, $pickupAt, $duration, $pickupAt]);
    foreach ($overlap as $r) {
        $label = 'محجوز للعميل ' . sstr($r['client_name']) . ' — الاستلام '
            . substr((string)$r['pickup_at'], 0, 16);
        if ($r['car_id'] !== null && !isset($busyCar[(int)$r['car_id']])) {
            $busyCar[(int)$r['car_id']] = $label;
        }
        if ($r['driver_id'] !== null && !isset($busyDriver[(int)$r['driver_id']])) {
            $busyDriver[(int)$r['driver_id']] = $label;
        }
    }
    $outCar = [];
    $outDriver = [];
    $openMoves = qAll(
        "SELECT m.car_id, m.driver_id, m.out_time, m.to_place
         FROM movements m JOIN shifts sh ON sh.id = m.shift_id
         WHERE m.status = 'open' AND sh.branch_id = ?",
        [$branchId]);
    foreach ($openMoves as $r) {
        $label = 'في رحلة الآن (خرجت ' . sstr($r['out_time']) . ')';
        $outCar[(int)$r['car_id']] = $label;
        $outDriver[(int)$r['driver_id']] = $label;
    }
    // An open movement only blocks a pickup whose window intersects the
    // near term (same rule as bookingConflicts); later pickups stay free
    // but carry the "currently out" note.
    $nearTerm = qVal('SELECT ? < DATE_ADD(NOW(), INTERVAL ? MINUTE)
                        AND DATE_ADD(?, INTERVAL ? MINUTE) > NOW()',
                     [$pickupAt, $duration, $pickupAt, $duration]);
    $nearTerm = (int)$nearTerm === 1;

    $cars = [];
    foreach (qAll('SELECT * FROM cars WHERE is_active = 1 ORDER BY id') as $r) {
        $cid = (int)$r['id'];
        $reason = '';
        $free = true;
        if ($r['base_status'] === 'maintenance') {
            $free = false;
            $reason = 'في الصيانة';
        } elseif (isset($busyCar[$cid])) {
            $free = false;
            $reason = $busyCar[$cid];
        } elseif ($nearTerm && isset($outCar[$cid])) {
            $free = false;
            $reason = $outCar[$cid] . ' وموعد الاستلام قريب';
        } elseif (isset($outCar[$cid])) {
            $reason = $outCar[$cid] . ' — متوقع تتحرر قبل الموعد';
        }
        $cars[] = [
            'id' => sid($r['id']), 'plate' => sstr($r['plate']),
            'model' => sstr($r['model']), 'free' => $free, 'reason' => $reason,
        ];
    }
    $drivers = [];
    foreach (qAll('SELECT * FROM drivers WHERE branch_id = ? AND is_active = 1 ORDER BY id',
                  [$branchId]) as $r) {
        $did = (int)$r['id'];
        $reason = '';
        $free = true;
        if (isset($busyDriver[$did])) {
            $free = false;
            $reason = $busyDriver[$did];
        } elseif ($nearTerm && isset($outDriver[$did])) {
            $free = false;
            $reason = $outDriver[$did] . ' وموعد الاستلام قريب';
        } elseif (isset($outDriver[$did])) {
            $reason = $outDriver[$did] . ' — متوقع يتحرر قبل الموعد';
        }
        $drivers[] = [
            'id' => sid($r['id']), 'name' => sstr($r['name']),
            'phone' => sstr($r['phone']), 'free' => $free, 'reason' => $reason,
        ];
    }
    out([
        'branchId' => (string)$branchId,
        'branchName' => (string)$branch['name'],
        'pickupAt' => $pickupAt,
        'durationMinutes' => $duration,
        'cars' => $cars,
        'drivers' => $drivers,
    ]);
}

/** wa.me number: digits only, Egyptian local 01… becomes 201…. */
function whatsappNumber($phone)
{
    $digits = preg_replace('/\D+/', '', normDigitsStr((string)$phone));
    if (strpos($digits, '0020') === 0) { $digits = substr($digits, 2); }
    if (strlen($digits) === 11 && $digits[0] === '0') {
        $digits = '20' . substr($digits, 1);
    }
    return $digits;
}

function actionBookingsDispatch($user)
{
    requirePerm($user, 'bookings.manage');
    $b = body();
    $id = vInt($b, ['id', 'booking_id', 'bookingId'], 'الحجز', true, 1);
    txBegin();
    $booking = getBooking($user, $id, true);
    if (!in_array($booking['status'], ['confirmed', 'assigned'], true)) {
        failConflict('إرسال الحجز للسائق يكون بعد تأكيده وتعيين سائق — الحالة الحالية «'
            . bookingStatusAr($booking['status']) . '»');
    }
    if ($booking['driver_id'] === null) {
        failValidation('عيّن سائقاً للحجز أولاً قبل الإرسال عبر واتساب');
    }
    $driver = getDriver((int)$booking['driver_id']);
    $number = whatsappNumber($driver['phone']);
    if (strlen($number) < 10) {
        failValidation('رقم هاتف السائق ' . $driver['name']
            . ' غير مسجل أو غير صالح — سجّله من صفحة السائقين أولاً');
    }
    $branch = getBranch((int)$booking['branch_id']);
    $carLabel = '';
    if ($booking['car_id'] !== null) {
        $car = getCar((int)$booking['car_id']);
        $carLabel = $car['plate'] . (sstr($car['model']) !== '' ? ' — ' . $car['model'] : '');
    }
    $lines = [
        'حجز جديد — Travitell Egypt',
        'الفرع: ' . $branch['name'],
        'العميل: ' . $booking['client_name']
            . (sstr($booking['room_no']) !== '' ? ' — غرفة ' . $booking['room_no'] : ''),
    ];
    if (sstr($booking['client_phone']) !== '') {
        $lines[] = 'هاتف العميل: ' . $booking['client_phone'];
    }
    $lines[] = 'موعد الاستلام: ' . substr((string)$booking['pickup_at'], 0, 16);
    if (sstr($booking['from_place']) !== '' || sstr($booking['to_place']) !== '') {
        $lines[] = 'الرحلة: من ' . sstr($booking['from_place'])
            . ' إلى ' . sstr($booking['to_place']);
    }
    if ($booking['passengers'] !== null) {
        $lines[] = 'عدد الركاب: ' . (int)$booking['passengers'];
    }
    if ($carLabel !== '') { $lines[] = 'السيارة: ' . $carLabel; }
    if (sstr($booking['requested_car_type']) !== '') {
        $lines[] = 'نوع السيارة المطلوب: ' . $booking['requested_car_type'];
    }
    $payLbl = bookingPayAr(sstr($booking['expected_pay_method']));
    if ($payLbl !== '') { $lines[] = 'الدفع المتوقع: ' . $payLbl; }
    if (sstr($booking['notes']) !== '') {
        $lines[] = 'ملاحظات: ' . $booking['notes'];
    }
    $message = implode("\n", $lines);
    $waUrl = 'https://wa.me/' . $number . '?text=' . rawurlencode($message);
    $now = date('Y-m-d H:i:s');
    q('UPDATE bookings SET dispatched_at = ?, dispatched_by = ?, updated_by = ?
       WHERE id = ?', [$now, (int)$user['id'], (int)$user['id'], $id]);
    audit((int)$user['id'],
          'إرسال حجز ' . $booking['client_name'] . ' للسائق ' . $driver['name']
              . ' عبر واتساب (wa.me) — الاستلام '
              . substr((string)$booking['pickup_at'], 0, 16),
          'booking', $id, 'branch_id:' . (int)$booking['branch_id'] . ';');
    txCommit();
    out(['id' => (string)$id, 'waUrl' => $waUrl, 'message' => $message,
         'driverName' => (string)$driver['name'], 'dispatchedAt' => $now]);
}

function actionBookingsConvert($user)
{
    requirePerm($user, 'bookings.manage');
    requirePerm($user, 'movements.manage');
    $b = body();
    $id = vInt($b, ['id', 'booking_id', 'bookingId'], 'الحجز', true, 1);
    txBegin();
    $booking = getBooking($user, $id, true);
    if ($booking['status'] !== 'assigned') {
        failConflict('بدء الرحلة يكون لحجز مُعيَّن له سيارة وسائق — الحالة الحالية «'
            . bookingStatusAr($booking['status']) . '»');
    }
    if ($booking['car_id'] === null || $booking['driver_id'] === null) {
        failValidation('عيّن السيارة والسائق للحجز أولاً قبل بدء الرحلة');
    }
    $existing = qOne('SELECT id FROM movements WHERE booking_id = ?', [$id]);
    if ($existing !== null) {
        failConflict('هذا الحجز اتحوّل لحركة بالفعل');
    }
    // Shift rules: the movement lives in an OPEN shift at the booking
    // branch operated by the caller (owner may use any open shift there).
    $shiftId = vInt($b, ['shift_id', 'shiftId'], 'الوردية', false, 1, null, null);
    if ($shiftId !== null) {
        $shift = getShift($shiftId, true);
        requireShiftOperator($user, $shift);
        if ((int)$shift['branch_id'] !== (int)$booking['branch_id']) {
            failValidation('الوردية المختارة لا تتبع فرع الحجز');
        }
        if ($shift['status'] !== 'open') {
            failConflict('الوردية المختارة مغلقة — افتح وردية في فرع الحجز أولاً');
        }
    } else {
        $sql = "SELECT * FROM shifts WHERE branch_id = ? AND status = 'open'";
        $params = [(int)$booking['branch_id']];
        if (!isOwner($user)) {
            $sql .= ' AND supervisor_id = ?';
            $params[] = (int)$user['id'];
        }
        $sql .= ' ORDER BY opened_at DESC, id DESC LIMIT 1';
        $shift = qOne($sql, $params);
        if ($shift === null) {
            $branch = getBranch((int)$booking['branch_id']);
            fail(409, 'no_open_shift',
                 'لا توجد وردية مفتوحة باسمك في فرع ' . $branch['name']
                 . ' — افتح وردية أولاً ثم ابدأ الرحلة من الحجز');
        }
        $shift = getShift((int)$shift['id'], true);
        if ($shift['status'] !== 'open') {
            failConflict('الوردية أُغلقت للتو — افتح وردية جديدة ثم ابدأ الرحلة');
        }
    }
    $carId = (int)$booking['car_id'];
    $driverId = (int)$booking['driver_id'];
    $car = qOne('SELECT * FROM cars WHERE id = ? FOR UPDATE', [$carId]);
    if ($car === null) { failNotFound('السيارة غير موجودة'); }
    $driver = qOne('SELECT * FROM drivers WHERE id = ? FOR UPDATE', [$driverId]);
    if ($driver === null) { failNotFound('السائق غير موجود'); }
    validateBookingCarDriver($booking, $carId, $driverId);
    $busyCar = qOne("SELECT id FROM movements WHERE car_id = ? AND status = 'open'", [$carId]);
    if ($busyCar !== null) { failConflict('السيارة لديها حركة مفتوحة بالفعل'); }
    $busyDriver = qOne("SELECT id FROM movements WHERE driver_id = ? AND status = 'open'", [$driverId]);
    if ($busyDriver !== null) { failConflict('السائق لديه حركة مفتوحة بالفعل'); }

    // Chained order: a car left at the customer chains into this
    // booking movement; km_out may not go below the parent's km_in.
    $chainParent = pendingChainParent($carId);
    $date = date('Y-m-d');
    $outTime = vTime($b, ['out_time', 'outTime'], 'وقت الخروج', false, date('H:i'));
    $kmOutDefault = $chainParent !== null && $chainParent['km_in'] !== null
        ? (float)$chainParent['km_in'] : (float)$car['odometer'];
    $kmOut = vNum($b, ['km_out', 'kmOut'], 'عداد الخروج', false, 0, 10000000,
                  $kmOutDefault);
    if ($chainParent !== null && $chainParent['km_in'] !== null
        && $kmOut + 0.001 < (float)$chainParent['km_in']) {
        failValidation('عداد خروج الطلب المتسلسل (' . num0($kmOut)
            . ') لا يمكن أن يكون أقل من عداد دخول الحركة السابقة ('
            . num0($chainParent['km_in']) . ')');
    }
    $receipt = normDigitsStr(vStr($b, ['receipt_no', 'receipt'], 'رقم الإيصال', false, 50, ''));
    $gap = odometerGap($carId, $kmOut);
    $gapReason = '';
    if ($gap !== null) {
        $gapReason = requireOdometerGapReason($b, $gap, $car);
    }
    $branch = getBranch((int)$booking['branch_id']);
    $pay = normalizePayMethod($booking['expected_pay_method']);
    if ($branch['pay_rule'] === 'room') { $pay = 'room'; }
    if ($pay === '') { $pay = 'cash'; }
    $price = $booking['expected_price'] === null ? 0 : (float)$booking['expected_price'];
    $client = (string)$booking['client_name'];
    if (sstr($booking['room_no']) !== '') {
        $client .= ' — غرفة ' . $booking['room_no'];
    }
    $notes = trim(vStr($b, ['notes'], 'ملاحظات', false, 500, ''));
    if ($notes === '') { $notes = sstr($booking['notes']); }
    // Expected return for the live fleet board: explicit value, else
    // out time + the booking's expected duration.
    $outAt = $date . ' ' . $outTime . ':00';
    $expectedReturn = parseExpectedReturn($b, $outAt);
    if ($expectedReturn === null) {
        $expectedReturn = date('Y-m-d H:i:s',
            strtotime($outAt) + (int)$booking['duration_minutes'] * 60);
    }
    $estimatedKm = isset($booking['estimated_km']) && $booking['estimated_km'] !== null
        ? (float)$booking['estimated_km'] : null;
    q("INSERT INTO movements
         (shift_id, booking_id, car_id, driver_id, move_date, out_time, out_at,
          expected_return_at, km_out,
          from_place, to_place, price, estimated_km, estimated_duration_minutes,
          currency, pay_method, casino_code,
          client_ref, receipt_no, notes, status, commission_rate, commission_amount,
          trip_type, parent_movement_id, created_by)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'EGP', ?, NULL, ?, ?, ?, 'open', 0, 0, 'paid', ?, ?)",
      [(int)$shift['id'], $id, $carId, $driverId, $date, $outTime,
       $outAt, $expectedReturn, $kmOut,
       sstr($booking['from_place']) !== '' ? sstr($booking['from_place'])
           : ($chainParent !== null ? sstr($chainParent['to_place']) : ''),
       sstr($booking['to_place']),
       $price, $estimatedKm, (int)$booking['duration_minutes'],
       $pay, mb_substr($client, 0, 150),
       $receipt === '' ? null : $receipt, $notes,
       $chainParent === null ? null : (int)$chainParent['id'],
       (int)$user['id']]);
    $movementId = (int)db()->lastInsertId();
    $alertId = null;
    if ($gap !== null) {
        $alertId = createOdometerAlert($user, $shift, $car, $movementId, $gap, $gapReason);
    }
    $tripFlagIds = detectTripFlags($user, $shift, $car, $driverId, $movementId, [
        'price' => $price, 'currency' => 'EGP', 'receipt' => $receipt,
        'kmOut' => $kmOut, 'kmIn' => null, 'outTime' => $outTime, 'inTime' => null,
        'tripType' => 'paid',
    ], false);
    q("UPDATE bookings SET status = 'in_progress', updated_by = ? WHERE id = ?",
      [(int)$user['id'], $id]);
    audit((int)$user['id'],
          'بدء رحلة حجز ' . $booking['client_name'] . ' — سيارة ' . $car['plate']
              . ' — سائق ' . $driver['name'] . ' — وردية مسلسل ' . (int)$shift['serial'],
          'booking', $id,
          'branch_id:' . (int)$booking['branch_id'] . ';movement_id:' . $movementId . ';'
              . ($chainParent !== null
                  ? 'parent_movement_id:' . (int)$chainParent['id'] . ';' : ''));
    txCommit();
    $gapOut = null;
    if ($gap !== null) { $gapOut = odometerGapPayload($gap); }
    $tripFlagIdsOut = [];
    if (hasPerm($user, 'trip_flags.view')) {
        foreach ($tripFlagIds as $fid) { $tripFlagIdsOut[] = (string)$fid; }
    }
    $chain = chainInfoForMovement([
        'id' => $movementId,
        'parent_movement_id' => $chainParent === null
            ? null : (int)$chainParent['id'],
    ]);
    out([
        'id' => (string)$id,
        'movementId' => (string)$movementId,
        'shiftId' => (string)(int)$shift['id'],
        'parentMovementId' => $chainParent === null
            ? null : (string)(int)$chainParent['id'],
        'chainRootId' => $chain['chainRootId'],
        'chainSeq' => $chain['chainSeq'],
        'isChained' => $chain['isChained'],
        'odometerAlertId' => $alertId === null ? null : (string)$alertId,
        'odometerGap' => $gapOut,
        'tripFlagIds' => $tripFlagIdsOut,
    ]);
}

/* ------------------------------------------------------------------ live fleet board */

/** Live fleet board (Feature 6): cars currently out on open movements,
 *  available cars per branch, and an OPTIONAL driver/supervisor location
 *  ping. Privacy rule: a location is recorded ONLY when the person in the
 *  car presses «مشاركة موقعي» and grants the browser geolocation prompt —
 *  there is no background tracking and no invented location. Only the
 *  LAST ping per movement is kept (fleet_location_pings, unique per
 *  movement, upserted); a ping older than FLEET_PING_STALE_MINUTES is
 *  shown as stale, never as a current position. Expected return comes
 *  from movements.expected_return_at (optional input at movement
 *  create); movements converted from a booking get out_at + the
 *  booking duration, and older converted movements without the field
 *  fall back to that same booking-duration computation. No expected
 *  return recorded = honestly shown as unknown, never overdue.
 *  fleet.view (owner + supervisor defaults) is branch-scoped for
 *  supervisors; fleet.ping is required to send a ping. */
define('FLEET_PING_STALE_MINUTES', 30);

function fleetScope($user, $branchAlias)
{
    if (isOwner($user)) { return ['', []]; }
    if (empty($user['branch_ids'])) { return [' AND 1 = 0', []]; }
    return [' AND ' . $branchAlias . '.id IN (' . inPlaceholders($user['branch_ids']) . ')',
            $user['branch_ids']];
}

function shapeFleetPing($r)
{
    if (!isset($r['ping_latitude']) || $r['ping_latitude'] === null) { return null; }
    $lat = (float)$r['ping_latitude'];
    $lng = (float)$r['ping_longitude'];
    $pingTs = strtotime((string)$r['ping_at']);
    $ageMinutes = $pingTs === false ? null : max(0, (int)floor((time() - $pingTs) / 60));
    return [
        'latitude'   => $lat,
        'longitude'  => $lng,
        'accuracyM'  => $r['ping_accuracy_m'] === null ? null : num0($r['ping_accuracy_m']),
        'pingedAt'   => (string)$r['ping_at'],
        'pingedTs'   => $pingTs === false ? null : $pingTs * 1000,
        'ageMinutes' => $ageMinutes,
        'stale'      => $ageMinutes === null ? true : $ageMinutes > FLEET_PING_STALE_MINUTES,
        'byName'     => sstr($r['ping_by_name']),
        'mapUrl'     => 'https://www.google.com/maps?q=' . $lat . ',' . $lng,
    ];
}

function fleetLiveData($user)
{
    list($scopeSql, $scopeParams) = fleetScope($user, 'b');
    $now = time();

    $out = [];
    foreach (qAll("SELECT m.*, s.branch_id AS branch_id, s.serial AS shift_serial,
                          s.supervisor_id AS supervisor_id,
                          sup.name AS supervisor_name, b.name AS branch_name,
                          c.plate AS plate, c.model AS model,
                          d.name AS driver_name, d.phone AS driver_phone,
                          bk.duration_minutes AS booking_duration_minutes,
                          p.latitude AS ping_latitude, p.longitude AS ping_longitude,
                          p.accuracy_m AS ping_accuracy_m, p.pinged_at AS ping_at,
                          pu.name AS ping_by_name,
                          tl.id AS tracking_link_id,
                          tl.expires_at AS tracking_expires_at,
                          tl.created_at AS tracking_created_at,
                          tl.view_count AS tracking_view_count,
                          tl.last_viewed_at AS tracking_last_viewed_at
                   FROM movements m
                   JOIN shifts s ON s.id = m.shift_id
                   JOIN branches b ON b.id = s.branch_id
                   JOIN cars c ON c.id = m.car_id
                   JOIN drivers d ON d.id = m.driver_id
                   LEFT JOIN users sup ON sup.id = s.supervisor_id
                   LEFT JOIN bookings bk ON bk.id = m.booking_id
                   LEFT JOIN fleet_location_pings p ON p.movement_id = m.id
                   LEFT JOIN users pu ON pu.id = p.pinged_by
                   LEFT JOIN tracking_links tl ON tl.id = (
                       SELECT MAX(tl2.id) FROM tracking_links tl2
                       WHERE (tl2.movement_id = m.id
                              OR (m.booking_id IS NOT NULL
                                  AND tl2.booking_id = m.booking_id))
                         AND tl2.revoked_at IS NULL
                         AND tl2.expires_at > NOW())
                   WHERE m.status = 'open'" . $scopeSql . "
                   ORDER BY m.out_at, m.id", $scopeParams) as $r) {
        $outTs = null;
        if (!empty($r['out_at'])) {
            $ts = strtotime((string)$r['out_at']);
            if ($ts !== false) { $outTs = $ts; }
        }
        if ($outTs === null && !empty($r['move_date']) && !empty($r['out_time'])) {
            $ts = strtotime($r['move_date'] . ' ' . $r['out_time']);
            if ($ts !== false) { $outTs = $ts; }
        }
        $expectedAt = null;
        $expectedSource = null;
        if (!empty($r['expected_return_at'])) {
            $expectedAt = (string)$r['expected_return_at'];
            $expectedSource = 'movement';
        } elseif ($outTs !== null && !empty($r['booking_duration_minutes'])) {
            $expectedAt = date('Y-m-d H:i:s',
                $outTs + (int)$r['booking_duration_minutes'] * 60);
            $expectedSource = 'booking';
        }
        $expectedTs = $expectedAt === null ? null : strtotime($expectedAt);
        if ($expectedTs === false) { $expectedTs = null; $expectedAt = null; $expectedSource = null; }
        $overdue = $expectedTs !== null && $now > $expectedTs;
        $fleetChain = chainInfoForMovement($r);
        $fleetHoursOut = movementHoursOut($r, $now);
        $out[] = [
            'movementId'    => sid($r['id']),
            'bookingId'     => isset($r['booking_id']) ? sid($r['booking_id']) : null,
            'carId'         => sid($r['car_id']),
            'plate'         => sstr($r['plate']),
            'model'         => sstr($r['model']),
            'driverId'      => sid($r['driver_id']),
            'driverName'    => sstr($r['driver_name']),
            'driverPhone'   => sstr($r['driver_phone']),
            'branchId'      => sid($r['branch_id']),
            'branchName'    => sstr($r['branch_name']),
            'shiftId'       => sid($r['shift_id']),
            'shiftSerial'   => (int)$r['shift_serial'],
            'supervisorName' => sstr($r['supervisor_name']),
            'from'          => sstr($r['from_place']),
            'to'            => sstr($r['to_place']),
            'client'        => sstr($r['client_ref']),
            'outAt'         => $outTs === null ? null : date('Y-m-d H:i:s', $outTs),
            'outTime'       => tstr($r['out_time']),
            'outTs'         => $outTs === null ? null : $outTs * 1000,
            'elapsedMinutes' => $outTs === null ? null : max(0, (int)floor(($now - $outTs) / 60)),
            'expectedReturnAt' => $expectedAt,
            'expectedReturnTs' => $expectedTs === null ? null : $expectedTs * 1000,
            'expectedSource' => $expectedSource,
            'overdue'       => $overdue,
            'overdueMinutes' => $overdue ? (int)floor(($now - $expectedTs) / 60) : 0,
            'hoursOut'      => $fleetHoursOut === null
                ? null : num0($fleetHoursOut),
            'overdue12h'    => $fleetHoursOut !== null && $fleetHoursOut > 12,
            'carriedFromShiftId' => isset($r['carried_from_shift_id'])
                ? sid($r['carried_from_shift_id']) : null,
            'isCarried'     => isset($r['carried_from_shift_id'])
                && $r['carried_from_shift_id'] !== null,
            'chainRootId'   => $fleetChain['chainRootId'],
            'chainSeq'      => $fleetChain['chainSeq'],
            'isChained'     => $fleetChain['isChained'],
            'lastLocation'  => sstr($r['to_place']) !== ''
                ? sstr($r['to_place']) : null,
            'ping'          => shapeFleetPing($r),
            'trackingLink'  => shapeTrackingLinkMeta($r),
        ];
    }
    // Overdue first (most overdue on top), then longest out.
    usort($out, function ($a, $b) {
        if ($a['overdue'] !== $b['overdue']) { return $a['overdue'] ? -1 : 1; }
        if ($a['overdueMinutes'] !== $b['overdueMinutes']) {
            return $b['overdueMinutes'] <=> $a['overdueMinutes'];
        }
        $ae = $a['elapsedMinutes'] === null ? -1 : $a['elapsedMinutes'];
        $be = $b['elapsedMinutes'] === null ? -1 : $b['elapsedMinutes'];
        return $be <=> $ae;
    });

    $branches = [];
    $branchIndex = [];
    foreach (qAll('SELECT b.id, b.name FROM branches b WHERE 1 = 1' . $scopeSql
                  . ' ORDER BY b.id', $scopeParams) as $r) {
        $branchIndex[(int)$r['id']] = count($branches);
        $branches[] = [
            'branchId' => sid($r['id']),
            'branchName' => (string)$r['name'],
            'available' => [],
            'availableCount' => 0,
            'outCount' => 0,
            'maintenanceCount' => 0,
            'totalActive' => 0,
        ];
    }
    list($carScopeSql, $carScopeParams) = fleetScope($user, 'b');
    $endStateExpr = movementColumnExists('end_state')
        ? "(SELECT lm.end_state FROM movements lm WHERE lm.car_id = c.id
             AND lm.status = 'closed' ORDER BY lm.id DESC LIMIT 1)"
        : 'NULL';
    $lastToExpr = "(SELECT lm.to_place FROM movements lm WHERE lm.car_id = c.id
                     AND lm.status = 'closed' ORDER BY lm.id DESC LIMIT 1)";
    foreach (qAll("SELECT c.id, c.plate, c.model, c.branch_id, c.base_status,
                          om.id AS open_movement_id,
                          " . $endStateExpr . " AS last_end_state,
                          " . $lastToExpr . " AS last_to_place
                   FROM cars c
                   JOIN branches b ON b.id = c.branch_id
                   LEFT JOIN movements om ON om.car_id = c.id AND om.status = 'open'
                   WHERE c.is_active = 1" . $carScopeSql . "
                   ORDER BY c.branch_id, c.plate", $carScopeParams) as $r) {
        $bid = (int)$r['branch_id'];
        if (!isset($branchIndex[$bid])) { continue; }
        $i = $branchIndex[$bid];
        $branches[$i]['totalActive']++;
        if ($r['base_status'] === 'maintenance') {
            $branches[$i]['maintenanceCount']++;
        } elseif ($r['open_movement_id'] !== null) {
            $branches[$i]['outCount']++;
        } elseif (isset($r['last_end_state']) && $r['last_end_state'] === 'outside') {
            /* لدى العميل: ليست متاحة — تظهر في القائمة بحالتها ولا تُحسب متاحة */
            $branches[$i]['available'][] = [
                'carId' => sid($r['id']),
                'plate' => sstr($r['plate']),
                'model' => sstr($r['model']),
                'isOut' => true,
                'endedOutside' => true,
                'lastLocation' => sstr($r['last_to_place']),
            ];
            if (!isset($branches[$i]['outsideCount'])) { $branches[$i]['outsideCount'] = 0; }
            $branches[$i]['outsideCount']++;
        } else {
            $branches[$i]['available'][] = [
                'carId' => sid($r['id']),
                'plate' => sstr($r['plate']),
                'model' => sstr($r['model']),
            ];
            $branches[$i]['availableCount']++;
        }
    }

    $overdueCount = 0;
    foreach ($out as $o) { if ($o['overdue']) { $overdueCount++; } }
    $availableCount = 0;
    $maintenanceCount = 0;
    $outsideCount = 0;
    $totalActive = 0;
    foreach ($branches as $br) {
        $availableCount += $br['availableCount'];
        $maintenanceCount += $br['maintenanceCount'];
        $outsideCount += isset($br['outsideCount']) ? $br['outsideCount'] : 0;
        $totalActive += $br['totalActive'];
    }
    return [
        'generatedAt' => date('Y-m-d H:i:s'),
        'generatedTs' => $now * 1000,
        'staleAfterMinutes' => FLEET_PING_STALE_MINUTES,
        'summary' => [
            'out' => count($out),
            'available' => $availableCount,
            'overdue' => $overdueCount,
            'maintenance' => $maintenanceCount,
            'outside' => $outsideCount,
            'totalActive' => $totalActive,
        ],
        'out' => $out,
        'branches' => $branches,
    ];
}

function fleetLiveForUser($user)
{
    if (!hasPerm($user, 'fleet.view')) { return null; }
    return fleetLiveData($user);
}

function actionFleetLive($user)
{
    requirePerm($user, 'fleet.view');
    out(fleetLiveData($user));
}

/* ------------------------------------------------------------------ QR history (feature 8)
 * Deep links ?car=ID / ?driver=ID printed as QR labels open this focused
 * history after login. No schema change: the QR encodes only the site URL
 * plus the entity id. RBAC: cars.view for a car, drivers.view for a driver;
 * a supervisor only sees entities of his linked branches, the owner sees
 * all, and maintenance sees every car (canAccessCar) but never movement
 * prices/payment/client refs (financial data stays hidden from that role).
 * History is read from the server (not the bootstrap slice, which for a
 * supervisor only carries his own shifts) and capped with honest totals. */
/* ---- Feature 14: full car file (dossier) ----
 * Extends the QR car history: photos + document scans (license /
 * insurance / other, image or PDF) under uploads/cars/, a violations /
 * fines log, and a manual fuel log. Viewing needs cars.view + car /
 * branch scope (supervisor linked branches only; owner/maintenance all
 * cars). Managing uploads/violations/fuel needs cars.manage OR
 * maintenance.manage (owner + maintenance by default; supervisor is
 * view-only unless the owner grants one of them per person), still
 * branch-scoped for a supervisor. Maintenance sees fuel / violation /
 * maintenance-cost totals inside the dossier, but movement prices,
 * payment methods and client data stay hidden exactly as before.
 * Shift fuel expenses (shift_expenses.fuel, cost only — no liters or
 * odometer) are listed separately: they never enter the consumption
 * calculation and are never summed with the manual log, so the same
 * fueling recorded in both places is not double-counted in any total.
 * Uploads and deletes (and attachment views) are audited. */

function carFileKindAr($kind)
{
    $map = ['photo' => 'صورة سيارة', 'license' => 'رخصة السيارة',
            'insurance' => 'وثيقة التأمين', 'other_doc' => 'مستند آخر'];
    return isset($map[$kind]) ? $map[$kind] : (string)$kind;
}

function canManageCarFile($user)
{
    return hasPerm($user, 'cars.manage')
        || hasPerm($user, 'maintenance.manage');
}

function requireCarFileView($user, $car)
{
    requirePerm($user, 'cars.view');
    if (!canAccessCar($user, $car)) {
        failForbidden('هذه السيارة خارج فروعك المرتبطة');
    }
}

function requireCarFileManage($user, $car)
{
    if (!canManageCarFile($user)) {
        failForbidden('إدارة ملف السيارة بصلاحية إدارة السيارات أو إدارة الصيانة فقط — المشرف يعرض فقط ما لم تُفتح له إحداهما');
    }
    if (!canAccessCar($user, $car)) {
        failForbidden('هذه السيارة خارج فروعك المرتبطة');
    }
}

/** Shape one attachment row. The stored path is never exposed; the file
 *  is streamed only through GET cars.file_attachment with RBAC. */
function shapeCarAttachment($r)
{
    return [
        'id'           => sid($r['id']),
        'kind'         => sstr($r['kind']),
        'kindLbl'      => carFileKindAr($r['kind']),
        'caption'      => sstr($r['caption']),
        'originalName' => sstr($r['original_name']),
        'mimeType'     => sstr($r['mime_type']),
        'fileSize'     => (int)$r['file_size'],
        'isPdf'        => sstr($r['mime_type']) === 'application/pdf',
        'url'          => 'api.php?action=cars.file_attachment&id='
                          . (int)$r['id'],
        'uploadedBy'   => sstr(isset($r['uploaded_by_name'])
            ? $r['uploaded_by_name'] : ''),
        'uploadedAt'   => isset($r['created_at'])
            ? (string)$r['created_at'] : null,
    ];
}

/** Decode + validate one dossier upload (base64 data URI, like the
 *  selfie / shift-close photos). Photos must be images; documents may
 *  be an image scan or a PDF (magic bytes checked, max 3 MB). Images
 *  are GD re-encoded when GD is available, stripping any payload. */
function carFileDecodeUpload($b, $kind)
{
    $data = inp($b, ['file_data', 'fileData', 'photo', 'file'], null);
    if ($data === null || $data === '') {
        failValidation('اختر ملفاً للرفع أولاً');
    }
    if (!is_string($data)) { failValidation('الملف المرفوع غير صالح'); }
    if (strlen($data) > 4500000) {
        failValidation('الملف كبير جداً — الحد الأقصى 3 ميجا للمستند و1.5 ميجا للصورة');
    }
    $declaredMime = '';
    if (preg_match('#^data:([^;,]+);base64,#', $data, $m)) {
        $declaredMime = strtolower(trim($m[1]));
        $data = substr($data, strlen($m[0]));
    }
    $bin = base64_decode($data, true);
    if ($bin === false || $bin === '') {
        failValidation('الملف المرفوع غير صالح');
    }
    if ($declaredMime === 'application/pdf'
        || substr($bin, 0, 5) === '%PDF-') {
        if ($kind === 'photo') {
            failValidation('صور السيارة يجب أن تكون صورة — ملف PDF يترفع كمستند');
        }
        if (substr($bin, 0, 5) !== '%PDF-') {
            failValidation('ملف PDF غير صالح');
        }
        if (strlen($bin) > 3145728) {
            failValidation('ملف PDF كبير جداً — الحد الأقصى 3 ميجا');
        }
        return ['bin' => $bin, 'ext' => 'pdf',
                'mime' => 'application/pdf'];
    }
    if (strlen($bin) > 1572864) {
        failValidation('الصورة كبيرة جداً — الحد الأقصى 1.5 ميجا بعد الضغط');
    }
    $info = @getimagesizefromstring($bin);
    $mimes = ['image/jpeg' => 'jpg', 'image/png' => 'png',
              'image/webp' => 'webp'];
    if ($info === false || !isset($info['mime'])
        || !isset($mimes[$info['mime']])) {
        failValidation('الملف غير صالح — يجب أن يكون صورة JPEG أو PNG أو مستند PDF');
    }
    $ext = $mimes[$info['mime']];
    $mime = $info['mime'];
    if (function_exists('imagecreatefromstring')
        && function_exists('imagejpeg')) {
        $img = @imagecreatefromstring($bin);
        if ($img !== false) {
            ob_start();
            $ok = imagejpeg($img, null, 82);
            $re = ob_get_clean();
            imagedestroy($img);
            if ($ok && is_string($re) && $re !== '') {
                $bin = $re;
                $ext = 'jpg';
                $mime = 'image/jpeg';
            }
        }
    }
    return ['bin' => $bin, 'ext' => $ext, 'mime' => $mime];
}

/** Persist a decoded dossier upload under uploads/cars/ (random name,
 *  direct access denied via the shared uploads/.htaccess guard). */
function carFileSaveUpload($decoded)
{
    $base = __DIR__ . '/uploads';
    $dir = $base . '/cars';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        fail(500, 'photo_save_failed', 'تعذّر حفظ الملف على الخادم');
    }
    ensureUploadsGuard($base);
    if (!is_file($base . '/index.html')) {
        @file_put_contents($base . '/index.html', '');
    }
    $name = bin2hex(random_bytes(16)) . '.' . $decoded['ext'];
    if (@file_put_contents($dir . '/' . $name, $decoded['bin'],
                           LOCK_EX) === false) {
        fail(500, 'photo_save_failed', 'تعذّر حفظ الملف على الخادم');
    }
    return 'uploads/cars/' . $name;
}

/** Consumption (L/100km) from manual fuel entries sorted by date,
 *  odometer, id. Method: full-tank intervals first — liters added
 *  after one full tank up to and including the next full tank, over
 *  the odometer distance between the two full tanks. With no valid
 *  full-tank interval, consecutive odometer intervals are used
 *  (liters of the later entry over the distance; less accurate when
 *  fillings are partial, and labelled as such). Intervals shorter
 *  than 20 km are ignored as noise. Overall = total liters over
 *  total distance of the counted intervals (weighted, not a mean of
 *  ratios). Insufficient data returns consumption null — never a
 *  guessed figure. */
function carFuelConsumption($entries)
{
    $fullIntervals = [];
    $prevFull = null;
    $pendingLiters = 0.0;
    foreach ($entries as $e) {
        if ($prevFull !== null) {
            $pendingLiters += (float)$e['liters'];
        }
        if ((int)$e['is_full_tank'] === 1) {
            if ($prevFull !== null) {
                $distance = (float)$e['odometer']
                    - (float)$prevFull['odometer'];
                if ($distance >= 20 && $pendingLiters > 0) {
                    $fullIntervals[] = [
                        'fromDate' => dstr($prevFull['entry_date']),
                        'toDate'   => dstr($e['entry_date']),
                        'distanceKm' => num0(round($distance, 1)),
                        'liters'   => num0(round($pendingLiters, 2)),
                        'per100'   => round(
                            $pendingLiters / $distance * 100, 2),
                    ];
                }
            }
            $prevFull = $e;
            $pendingLiters = 0.0;
        }
    }
    $intervals = $fullIntervals;
    $method = 'full_tank';
    if (empty($intervals)) {
        $method = 'odometer_interval';
        $prev = null;
        foreach ($entries as $e) {
            if ($prev !== null) {
                $distance = (float)$e['odometer']
                    - (float)$prev['odometer'];
                if ($distance >= 20 && (float)$e['liters'] > 0) {
                    $intervals[] = [
                        'fromDate' => dstr($prev['entry_date']),
                        'toDate'   => dstr($e['entry_date']),
                        'distanceKm' => num0(round($distance, 1)),
                        'liters'   => num0(round((float)$e['liters'], 2)),
                        'per100'   => round(
                            (float)$e['liters'] / $distance * 100, 2),
                    ];
                }
            }
            $prev = $e;
        }
    }
    $totalDistance = 0.0;
    $totalLiters = 0.0;
    foreach ($intervals as $iv) {
        $totalDistance += (float)$iv['distanceKm'];
        $totalLiters += (float)$iv['liters'];
    }
    $sufficient = !empty($intervals) && $totalDistance >= 20
        && $totalLiters > 0;
    return [
        'method'         => $sufficient ? $method : null,
        'sufficient'     => $sufficient,
        'per100'         => $sufficient
            ? round($totalLiters / $totalDistance * 100, 2) : null,
        'intervalCount'  => count($intervals),
        'totalDistanceKm' => num0(round($totalDistance, 1)),
        'totalLiters'    => num0(round($totalLiters, 2)),
        'intervals'      => $intervals,
    ];
}

function carFileMedian($values)
{
    if (empty($values)) { return null; }
    sort($values, SORT_NUMERIC);
    $n = count($values);
    $mid = intdiv($n, 2);
    if ($n % 2 === 1) { return (float)$values[$mid]; }
    return ((float)$values[$mid - 1] + (float)$values[$mid]) / 2;
}

/** Fleet consumption comparison for one car: median of the OTHER cars
 *  with sufficient data (aggregate only, no other car is identified).
 *  Outlier = this car more than 30% above that median, flagged only
 *  with at least 3 other cars and at least 2 intervals for this car. */
function carFuelFleetComparison($carId, $ownConsumption)
{
    $byCar = [];
    foreach (qAll('SELECT car_id, entry_date, liters, odometer,
                          is_full_tank
                   FROM car_fuel_entries
                   ORDER BY car_id, entry_date, odometer, id') as $r) {
        $byCar[(int)$r['car_id']][] = $r;
    }
    $others = [];
    foreach ($byCar as $cid => $rows) {
        if ($cid === (int)$carId) { continue; }
        $c = carFuelConsumption($rows);
        if ($c['sufficient']) { $others[] = (float)$c['per100']; }
    }
    $median = carFileMedian($others);
    $outlier = false;
    $abovePct = null;
    if ($median !== null && $median > 0
        && $ownConsumption['sufficient']) {
        $abovePct = round(
            ((float)$ownConsumption['per100'] / $median - 1) * 100, 1);
        if (count($others) >= 3
            && $ownConsumption['intervalCount'] >= 2
            && (float)$ownConsumption['per100'] > $median * 1.3) {
            $outlier = true;
        }
    }
    return [
        'fleetMedianPer100' => $median === null
            ? null : round($median, 2),
        'fleetSampleCars'   => count($others),
        'aboveMedianPct'    => $abovePct,
        'outlier'           => $outlier,
        'outlierThresholdPct' => 30,
    ];
}

/** Whole dossier payload for one car (caller already checked view). */
function carFileData($user, $car)
{
    $carId = (int)$car['id'];
    $settings = settingsValues();
    $photos = [];
    $documents = [];
    foreach (qAll('SELECT ca.*, u.name AS uploaded_by_name
                   FROM car_attachments ca
                   JOIN users u ON u.id = ca.uploaded_by
                   WHERE ca.car_id = ?
                   ORDER BY ca.created_at DESC, ca.id DESC
                   LIMIT 200', [$carId]) as $r) {
        if ($r['kind'] === 'photo') { $photos[] = shapeCarAttachment($r); }
        else { $documents[] = shapeCarAttachment($r); }
    }
    $violationsTotal = (int)qVal(
        'SELECT COUNT(*) FROM car_violations WHERE car_id = ?', [$carId]);
    $violations = [];
    foreach (qAll('SELECT cv.*, d.name AS driver_name,
                          u.name AS created_by_name
                   FROM car_violations cv
                   LEFT JOIN drivers d ON d.id = cv.driver_id
                   LEFT JOIN users u ON u.id = cv.created_by
                   WHERE cv.car_id = ?
                   ORDER BY cv.violation_date DESC, cv.id DESC
                   LIMIT 200', [$carId]) as $r) {
        $violations[] = [
            'id'          => sid($r['id']),
            'date'        => dstr($r['violation_date']),
            'amount'      => num0($r['amount']),
            'authority'   => sstr($r['authority']),
            'referenceNo' => sstr($r['reference_no']),
            'description' => sstr($r['description']),
            'driverId'    => sid($r['driver_id']),
            'driverName'  => sstr($r['driver_name']),
            'isPaid'      => (int)$r['is_paid'] === 1,
            'paidDate'    => dstr($r['paid_date']),
            'notes'       => sstr($r['notes']),
            'createdBy'   => sstr($r['created_by_name']),
        ];
    }
    $vAgg = qOne('SELECT COUNT(*) AS cnt,
                         COALESCE(SUM(amount), 0) AS total_amount,
                         COALESCE(SUM(CASE WHEN is_paid = 1
                             THEN amount ELSE 0 END), 0) AS paid_amount,
                         COALESCE(SUM(CASE WHEN is_paid = 1
                             THEN 0 ELSE amount END), 0) AS unpaid_amount,
                         COALESCE(SUM(CASE WHEN is_paid = 1
                             THEN 0 ELSE 1 END), 0) AS unpaid_count
                  FROM car_violations WHERE car_id = ?', [$carId]);
    $fuelRowsDesc = qAll(
        'SELECT cf.*, d.name AS driver_name, u.name AS created_by_name
         FROM car_fuel_entries cf
         LEFT JOIN drivers d ON d.id = cf.driver_id
         LEFT JOIN users u ON u.id = cf.created_by
         WHERE cf.car_id = ?
         ORDER BY cf.entry_date DESC, cf.odometer DESC, cf.id DESC
         LIMIT 500', [$carId]);
    $fuelAsc = array_reverse($fuelRowsDesc);
    $consumption = carFuelConsumption($fuelAsc);
    $fuelEntries = [];
    foreach (array_slice($fuelRowsDesc, 0, 200) as $r) {
        $fuelEntries[] = [
            'id'         => sid($r['id']),
            'date'       => dstr($r['entry_date']),
            'liters'     => num0($r['liters']),
            'cost'       => num0($r['cost']),
            'odometer'   => num0($r['odometer']),
            'isFullTank' => (int)$r['is_full_tank'] === 1,
            'driverId'   => sid($r['driver_id']),
            'driverName' => sstr($r['driver_name']),
            'notes'      => sstr($r['notes']),
            'createdBy'  => sstr($r['created_by_name']),
            'source'     => 'manual',
        ];
    }
    $fAgg = qOne('SELECT COUNT(*) AS cnt,
                         COALESCE(SUM(liters), 0) AS total_liters,
                         COALESCE(SUM(cost), 0) AS total_cost
                  FROM car_fuel_entries WHERE car_id = ?', [$carId]);
    // Derived from shift fuel expenses: cost only, shown separately.
    $shiftFuel = [];
    foreach (qAll('SELECT se.id, se.fuel, s.shift_date, s.serial,
                          b.name AS branch_name, d.name AS driver_name
                   FROM shift_expenses se
                   JOIN shifts s ON s.id = se.shift_id
                   JOIN branches b ON b.id = s.branch_id
                   JOIN drivers d ON d.id = se.driver_id
                   WHERE se.car_id = ? AND se.fuel > 0
                   ORDER BY s.shift_date DESC, se.id DESC
                   LIMIT 100', [$carId]) as $r) {
        $shiftFuel[] = [
            'id'         => sid($r['id']),
            'date'       => dstr($r['shift_date']),
            'shiftSerial' => (int)$r['serial'],
            'branchName' => sstr($r['branch_name']),
            'driverName' => sstr($r['driver_name']),
            'cost'       => num0($r['fuel']),
            'liters'     => null,
            'odometer'   => null,
            'source'     => 'shift_expense',
        ];
    }
    $sAgg = qOne('SELECT COUNT(*) AS cnt,
                         COALESCE(SUM(fuel), 0) AS total_cost
                  FROM shift_expenses
                  WHERE car_id = ? AND fuel > 0', [$carId]);
    $driverOptions = [];
    foreach (qAll('SELECT id, name, is_active FROM drivers
                   WHERE branch_id = ? ORDER BY name, id',
                  [(int)$car['branch_id']]) as $r) {
        $driverOptions[] = [
            'id'       => sid($r['id']),
            'name'     => sstr($r['name']),
            'isActive' => (int)$r['is_active'] === 1,
        ];
    }
    $insuranceExp = isset($car['insurance_exp'])
        ? $car['insurance_exp'] : null;
    return [
        'canManage'    => canManageCarFile($user),
        'photos'       => $photos,
        'documents'    => $documents,
        'licenseExp'   => dstr($car['license_exp']),
        'insuranceExp' => dstr($insuranceExp),
        'licenseDue'   => maintenanceExpiryStatus(
            $car['license_exp'], $settings),
        'insuranceDue' => maintenanceExpiryStatus(
            $insuranceExp, $settings),
        'violations'   => $violations,
        'violationsTotal' => $violationsTotal,
        'violationTotals' => [
            'count'        => (int)$vAgg['cnt'],
            'totalAmount'  => num0($vAgg['total_amount']),
            'paidAmount'   => num0($vAgg['paid_amount']),
            'unpaidAmount' => num0($vAgg['unpaid_amount']),
            'unpaidCount'  => (int)$vAgg['unpaid_count'],
        ],
        'fuelEntries'  => $fuelEntries,
        'fuelTotals'   => [
            'count'       => (int)$fAgg['cnt'],
            'totalLiters' => num0($fAgg['total_liters']),
            'totalCost'   => num0($fAgg['total_cost']),
        ],
        'shiftFuelExpenses' => $shiftFuel,
        'shiftFuelTotals'   => [
            'count'     => (int)$sAgg['cnt'],
            'totalCost' => num0($sAgg['total_cost']),
        ],
        'consumption'  => $consumption,
        'fleetComparison' => carFuelFleetComparison($carId, $consumption),
        'driverOptions' => $driverOptions,
        'methodNotes'  => [
            'الاستهلاك يتحسب أولاً بين تعبئتين «فل تانك»: اللترات المضافة بعد أول فل تانك لحد الفل تانك اللي بعده شاملاً، على فرق العداد — وده الأدق.',
            'لو مفيش فترتين فل تانك صالحين، يتحسب بين قراءات عداد متتالية (لترات التعبئة الأخيرة على المسافة) وده تقريبي لو التعبئات جزئية.',
            'الفترات أقل من 20 كم بتتستبعد كضوضاء، ولو البيانات أقل من كده الاستهلاك يظهر «غير كافٍ» من غير تخمين.',
            'مصروفات وقود الورديات تكلفة فقط (من غير لترات أو عداد): تظهر منفصلة ولا تدخل حساب الاستهلاك ولا تُجمع مع سجل الوقود اليدوي حتى لا تتكرر نفس التعبئة.',
            'تنبيه الاستهلاك الشاذ: أعلى من وسيط باقي السيارات بأكثر من 30%، وبشرط وجود 3 سيارات أخرى على الأقل ببيانات كافية وفترتين محسوبتين على الأقل لهذه السيارة.',
        ],
    ];
}

function actionCarsFile($user)
{
    $carId = vInt($_GET, ['car_id', 'carId', 'id'], 'السيارة', true, 1);
    $car = getCar($carId);
    requireCarFileView($user, $car);
    out(['carId' => (string)$carId,
         'carFile' => carFileData($user, $car)]);
}

/** Stream one dossier attachment with RBAC (cars.view + car scope).
 *  The stored path is never exposed. */
function actionCarsFileAttachment($user)
{
    $id = vInt($_GET, ['id', 'attachment_id', 'attachmentId'],
               'المرفق', true, 1);
    $rec = qOne('SELECT ca.*, c.branch_id AS car_branch_id,
                        c.plate AS car_plate
                 FROM car_attachments ca
                 JOIN cars c ON c.id = ca.car_id WHERE ca.id = ?', [$id]);
    if ($rec === null || empty($rec['file_path'])) {
        failNotFound('مرفق ملف السيارة غير موجود');
    }
    $carRef = ['branch_id' => $rec['car_branch_id']];
    requireCarFileView($user, $carRef);
    $file = __DIR__ . '/uploads/cars/'
        . basename((string)$rec['file_path']);
    if (!is_file($file)) { failNotFound('مرفق ملف السيارة غير موجود'); }
    try {
        audit((int)$user['id'],
              'عرض ' . carFileKindAr($rec['kind'])
                  . ' — سيارة ' . $rec['car_plate'],
              'car_attachment', $id,
              'car_file_view:1;car_id:' . (int)$rec['car_id']
                  . ';kind:' . $rec['kind'] . ';');
    } catch (Throwable $ignored) { /* viewing must not fail on audit */ }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
              'png' => 'image/png', 'webp' => 'image/webp',
              'pdf' => 'application/pdf'];
    header('Content-Type: '
        . (isset($types[$ext]) ? $types[$ext]
           : 'application/octet-stream'));
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    if ($ext === 'pdf') {
        header('Content-Security-Policy: sandbox');
    }
    header('Content-Disposition: inline; filename="car-file-'
        . (int)$rec['id'] . '.' . $ext . '"');
    readfile($file);
    exit;
}

function actionCarsFileUpload($user)
{
    $b = body();
    $carId = vInt($b, ['car_id', 'carId'], 'السيارة', true, 1);
    $car = getCar($carId);
    requireCarFileManage($user, $car);
    $kind = vEnum($b, ['kind'], 'نوع المرفق',
                  ['photo', 'license', 'insurance', 'other_doc'],
                  true);
    $caption = vStr($b, ['caption', 'note'], 'وصف المرفق', false, 255, '');
    $originalName = vStr($b, ['original_name', 'originalName'],
                         'اسم الملف', false, 255, '');
    $count = (int)qVal('SELECT COUNT(*) FROM car_attachments
                        WHERE car_id = ?', [$carId]);
    if ($count >= 100) {
        failValidation('ملف السيارة وصل للحد الأقصى (100 مرفق) — احذف مرفقات قديمة أولاً');
    }
    $decoded = carFileDecodeUpload($b, $kind);
    $path = carFileSaveUpload($decoded);
    txBegin();
    q('INSERT INTO car_attachments
         (car_id, kind, file_path, original_name, mime_type, file_size,
          caption, uploaded_by)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
      [$carId, $kind, $path, $originalName, $decoded['mime'],
       strlen($decoded['bin']), $caption, (int)$user['id']]);
    $id = (int)db()->lastInsertId();
    audit((int)$user['id'],
          'رفع ' . carFileKindAr($kind) . ' لملف سيارة ' . $car['plate']
              . ($caption === '' ? '' : ' — ' . $caption),
          'car_attachment', $id,
          'car_file_upload:1;car_id:' . $carId . ';kind:' . $kind . ';');
    txCommit();
    out(['id' => (string)$id, 'kind' => $kind]);
}

function actionCarsFileDelete($user)
{
    $b = body();
    $id = vInt($b, ['id', 'attachment_id', 'attachmentId'],
               'المرفق', true, 1);
    $rec = qOne('SELECT ca.*, c.branch_id AS car_branch_id,
                        c.plate AS car_plate
                 FROM car_attachments ca
                 JOIN cars c ON c.id = ca.car_id WHERE ca.id = ?', [$id]);
    if ($rec === null) { failNotFound('مرفق ملف السيارة غير موجود'); }
    requireCarFileManage($user, ['branch_id' => $rec['car_branch_id']]);
    txBegin();
    q('DELETE FROM car_attachments WHERE id = ?', [$id]);
    audit((int)$user['id'],
          'حذف ' . carFileKindAr($rec['kind'])
              . ' من ملف سيارة ' . $rec['car_plate'],
          'car_attachment', $id,
          'car_file_delete:1;car_id:' . (int)$rec['car_id']
              . ';kind:' . $rec['kind'] . ';');
    txCommit();
    $file = __DIR__ . '/uploads/cars/'
        . basename((string)$rec['file_path']);
    if (is_file($file)) { @unlink($file); }
    out(['id' => (string)$id]);
}

/** Optional driver reference: null/empty clears it, otherwise the
 *  driver must exist (inactive drivers stay valid for history). */
function carFileDriverId($b, $existing)
{
    if (!hasKey($b, ['driver_id', 'driverId'])) {
        if ($existing === null || $existing['driver_id'] === null) {
            return null;
        }
        return (int)$existing['driver_id'];
    }
    $raw = inp($b, ['driver_id', 'driverId'], null);
    if ($raw === null || $raw === '') { return null; }
    $driverId = vInt($b, ['driver_id', 'driverId'], 'السائق', true, 1);
    getDriver($driverId);
    return $driverId;
}

/** Validate violation fields (create: $existing null; update: missing
 *  fields keep existing values). */
function carViolationFields($b, $existing = null)
{
    $date = hasInp($b, ['violation_date', 'date'])
        ? vDate($b, ['violation_date', 'date'], 'تاريخ المخالفة', true)
        : ($existing === null ? date('Y-m-d')
           : dstr($existing['violation_date']));
    if ($date > date('Y-m-d')) {
        failValidation('تاريخ المخالفة لا يمكن أن يكون في المستقبل');
    }
    $amount = hasInp($b, ['amount'])
        ? vNum($b, ['amount'], 'قيمة المخالفة', true, 0, 100000000)
        : ($existing === null ? 0 : (float)$existing['amount']);
    $authority = hasInp($b, ['authority'])
        ? vStr($b, ['authority'], 'جهة المخالفة', true, 150)
        : ($existing === null ? '' : (string)$existing['authority']);
    if ($authority === '') {
        failValidation('حقل «جهة المخالفة» مطلوب');
    }
    $referenceNo = hasInp($b, ['reference_no', 'referenceNo'])
        ? vStr($b, ['reference_no', 'referenceNo'],
               'رقم المخالفة', false, 100, '')
        : ($existing === null ? '' : sstr($existing['reference_no']));
    $description = hasInp($b, ['description'])
        ? vStr($b, ['description'], 'وصف المخالفة', false, 500, '')
        : ($existing === null ? '' : sstr($existing['description']));
    $driverId = carFileDriverId($b, $existing);
    $isPaid = $existing === null
        ? false : (int)$existing['is_paid'] === 1;
    if (hasInp($b, ['is_paid', 'isPaid', 'paid'])) {
        $isPaid = vBool($b, ['is_paid', 'isPaid', 'paid'], $isPaid);
    }
    $paidDate = null;
    if ($isPaid) {
        if (hasKey($b, ['paid_date', 'paidDate'])) {
            $paidDate = vDate($b, ['paid_date', 'paidDate'],
                              'تاريخ الدفع', false, null);
        } elseif ($existing !== null
                  && $existing['paid_date'] !== null) {
            $paidDate = dstr($existing['paid_date']);
        }
        if ($paidDate === null) { $paidDate = date('Y-m-d'); }
        if ($paidDate > date('Y-m-d')) {
            failValidation('تاريخ دفع المخالفة لا يمكن أن يكون في المستقبل');
        }
        if ($paidDate < $date) {
            failValidation('تاريخ دفع المخالفة قبل تاريخ المخالفة — راجع التواريخ');
        }
    }
    $notes = hasInp($b, ['notes', 'note'])
        ? vStr($b, ['notes', 'note'], 'ملاحظات', false, 500, '')
        : ($existing === null ? '' : sstr($existing['notes']));
    return [$date, $amount, $authority, $referenceNo, $description,
            $driverId, $isPaid, $paidDate, $notes];
}

function getCarViolation($id)
{
    $row = qOne('SELECT cv.*, c.branch_id AS car_branch_id,
                        c.plate AS car_plate
                 FROM car_violations cv
                 JOIN cars c ON c.id = cv.car_id WHERE cv.id = ?',
                [(int)$id]);
    if ($row === null) { failNotFound('المخالفة غير موجودة'); }
    return $row;
}

function actionCarsViolationCreate($user)
{
    $b = body();
    $carId = vInt($b, ['car_id', 'carId'], 'السيارة', true, 1);
    $car = getCar($carId);
    requireCarFileManage($user, $car);
    list($date, $amount, $authority, $referenceNo, $description,
         $driverId, $isPaid, $paidDate, $notes) =
        carViolationFields($b);
    txBegin();
    q('INSERT INTO car_violations
         (car_id, driver_id, violation_date, amount, authority,
          reference_no, description, is_paid, paid_date, notes,
          created_by)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [$carId, $driverId, $date, $amount, $authority, $referenceNo,
       $description, $isPaid ? 1 : 0, $paidDate, $notes,
       (int)$user['id']]);
    $id = (int)db()->lastInsertId();
    audit((int)$user['id'],
          'تسجيل مخالفة على سيارة ' . $car['plate'] . ' — '
              . num0($amount) . ' جنيه — ' . $authority
              . ($isPaid ? ' — مدفوعة' : ' — غير مدفوعة'),
          'car_violation', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionCarsViolationUpdate($user)
{
    $b = body();
    $id = vInt($b, ['id', 'violation_id', 'violationId'],
               'المخالفة', true, 1);
    $existing = getCarViolation($id);
    requireCarFileManage($user,
        ['branch_id' => $existing['car_branch_id']]);
    list($date, $amount, $authority, $referenceNo, $description,
         $driverId, $isPaid, $paidDate, $notes) =
        carViolationFields($b, $existing);
    txBegin();
    q('UPDATE car_violations
       SET driver_id = ?, violation_date = ?, amount = ?,
           authority = ?, reference_no = ?, description = ?,
           is_paid = ?, paid_date = ?, notes = ?, updated_by = ?
       WHERE id = ?',
      [$driverId, $date, $amount, $authority, $referenceNo,
       $description, $isPaid ? 1 : 0, $paidDate, $notes,
       (int)$user['id'], $id]);
    audit((int)$user['id'],
          'تعديل مخالفة سيارة ' . $existing['car_plate'] . ' — '
              . num0($amount) . ' جنيه — ' . $authority
              . ($isPaid ? ' — مدفوعة' : ' — غير مدفوعة'),
          'car_violation', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionCarsViolationDelete($user)
{
    $b = body();
    $id = vInt($b, ['id', 'violation_id', 'violationId'],
               'المخالفة', true, 1);
    $existing = getCarViolation($id);
    requireCarFileManage($user,
        ['branch_id' => $existing['car_branch_id']]);
    txBegin();
    q('DELETE FROM car_violations WHERE id = ?', [$id]);
    audit((int)$user['id'],
          'حذف مخالفة سيارة ' . $existing['car_plate'] . ' — '
              . num0($existing['amount']) . ' جنيه — '
              . $existing['authority'] . ' — '
              . dstr($existing['violation_date']),
          'car_violation', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

/** Validate manual fuel-entry fields (create/update like violations). */
function carFuelFields($b, $existing = null)
{
    $date = hasInp($b, ['entry_date', 'date'])
        ? vDate($b, ['entry_date', 'date'], 'تاريخ التعبئة', true)
        : ($existing === null ? date('Y-m-d')
           : dstr($existing['entry_date']));
    if ($date > date('Y-m-d')) {
        failValidation('تاريخ تعبئة الوقود لا يمكن أن يكون في المستقبل');
    }
    $liters = hasInp($b, ['liters'])
        ? vNum($b, ['liters'], 'اللترات', true, 0, 500)
        : ($existing === null ? null : (float)$existing['liters']);
    if ($liters === null || $liters <= 0) {
        failValidation('حقل «اللترات» مطلوب ويجب أن يكون أكبر من صفر');
    }
    $cost = hasInp($b, ['cost'])
        ? vNum($b, ['cost'], 'تكلفة الوقود', true, 0, 1000000)
        : ($existing === null ? 0 : (float)$existing['cost']);
    $odometer = hasInp($b, ['odometer', 'km'])
        ? vNum($b, ['odometer', 'km'], 'قراءة العداد', true,
               0, 10000000)
        : ($existing === null ? null : (float)$existing['odometer']);
    if ($odometer === null) {
        failValidation('حقل «قراءة العداد» مطلوب لحساب الاستهلاك');
    }
    $isFullTank = $existing === null
        ? false : (int)$existing['is_full_tank'] === 1;
    if (hasInp($b, ['is_full_tank', 'isFullTank', 'full_tank'])) {
        $isFullTank = vBool(
            $b, ['is_full_tank', 'isFullTank', 'full_tank'],
            $isFullTank);
    }
    $driverId = carFileDriverId($b, $existing);
    $notes = hasInp($b, ['notes', 'note'])
        ? vStr($b, ['notes', 'note'], 'ملاحظات', false, 500, '')
        : ($existing === null ? '' : sstr($existing['notes']));
    return [$date, $liters, $cost, $odometer, $isFullTank,
            $driverId, $notes];
}

function getCarFuelEntry($id)
{
    $row = qOne('SELECT cf.*, c.branch_id AS car_branch_id,
                        c.plate AS car_plate
                 FROM car_fuel_entries cf
                 JOIN cars c ON c.id = cf.car_id WHERE cf.id = ?',
                [(int)$id]);
    if ($row === null) { failNotFound('قيد الوقود غير موجود'); }
    return $row;
}

function actionCarsFuelCreate($user)
{
    $b = body();
    $carId = vInt($b, ['car_id', 'carId'], 'السيارة', true, 1);
    $car = getCar($carId);
    requireCarFileManage($user, $car);
    list($date, $liters, $cost, $odometer, $isFullTank,
         $driverId, $notes) = carFuelFields($b);
    txBegin();
    q('INSERT INTO car_fuel_entries
         (car_id, driver_id, entry_date, liters, cost, odometer,
          is_full_tank, notes, created_by)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
      [$carId, $driverId, $date, $liters, $cost, $odometer,
       $isFullTank ? 1 : 0, $notes, (int)$user['id']]);
    $id = (int)db()->lastInsertId();
    audit((int)$user['id'],
          'تسجيل وقود لسيارة ' . $car['plate'] . ' — '
              . num0($liters) . ' لتر — ' . num0($cost)
              . ' جنيه — عداد ' . num0($odometer)
              . ($isFullTank ? ' — فل تانك' : ''),
          'car_fuel_entry', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionCarsFuelUpdate($user)
{
    $b = body();
    $id = vInt($b, ['id', 'fuel_id', 'fuelId', 'entry_id', 'entryId'],
               'قيد الوقود', true, 1);
    $existing = getCarFuelEntry($id);
    requireCarFileManage($user,
        ['branch_id' => $existing['car_branch_id']]);
    list($date, $liters, $cost, $odometer, $isFullTank,
         $driverId, $notes) = carFuelFields($b, $existing);
    txBegin();
    q('UPDATE car_fuel_entries
       SET driver_id = ?, entry_date = ?, liters = ?, cost = ?,
           odometer = ?, is_full_tank = ?, notes = ?, updated_by = ?
       WHERE id = ?',
      [$driverId, $date, $liters, $cost, $odometer,
       $isFullTank ? 1 : 0, $notes, (int)$user['id'], $id]);
    audit((int)$user['id'],
          'تعديل قيد وقود سيارة ' . $existing['car_plate'] . ' — '
              . num0($liters) . ' لتر — عداد ' . num0($odometer)
              . ($isFullTank ? ' — فل تانك' : ''),
          'car_fuel_entry', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionCarsFuelDelete($user)
{
    $b = body();
    $id = vInt($b, ['id', 'fuel_id', 'fuelId', 'entry_id', 'entryId'],
               'قيد الوقود', true, 1);
    $existing = getCarFuelEntry($id);
    requireCarFileManage($user,
        ['branch_id' => $existing['car_branch_id']]);
    txBegin();
    q('DELETE FROM car_fuel_entries WHERE id = ?', [$id]);
    audit((int)$user['id'],
          'حذف قيد وقود سيارة ' . $existing['car_plate'] . ' — '
              . num0($existing['liters']) . ' لتر — '
              . dstr($existing['entry_date']),
          'car_fuel_entry', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionQrHistory($user)
{
    $g = $_GET;
    $kind = isset($g['kind']) ? trim((string)$g['kind']) : '';
    if ($kind !== 'car' && $kind !== 'driver') {
        failValidation('رابط QR غير صالح — نوع العنصر غير معروف');
    }
    $id = vInt($g, ['id'], 'العنصر', true, 1);
    $isCar = $kind === 'car';
    requirePerm($user, $isCar ? 'cars.view' : 'drivers.view');
    $financialHidden = isMaintenance($user);

    $entity = null;
    $maintenance = [];
    $maintenanceSchedules = [];
    $maintenanceTotal = 0;
    $settlements = [];
    $settlementSums = ['paid' => 0, 'advances' => 0, 'deductions' => 0];
    $carFile = null;
    $ratings = null;
    if ($isCar) {
        $car = qOne('SELECT c.*, b.name AS branch_name FROM cars c
                     JOIN branches b ON b.id = c.branch_id WHERE c.id = ?', [$id]);
        if ($car === null) {
            failNotFound('رابط QR غير صالح — السيارة المطلوبة غير موجودة');
        }
        if (!canAccessCar($user, $car)) {
            failForbidden('هذه السيارة خارج فروعك المرتبطة');
        }
        $entity = [
            'id'            => sid($car['id']),
            'plate'         => sstr($car['plate']),
            'model'         => sstr($car['model']),
            'branchId'      => sid($car['branch_id']),
            'branchName'    => sstr($car['branch_name']),
            'baseStatus'    => sstr($car['base_status']),
            'odometer'      => num0($car['odometer']),
            'lastServiceKm' => num0($car['last_service_km']),
            'serviceEvery'  => num0($car['service_every']),
            'nextServiceKm' => num0($car['last_service_km']) + num0($car['service_every']),
            'licenseExp'    => dstr($car['license_exp']),
            'insuranceExp'  => isset($car['insurance_exp'])
                ? dstr($car['insurance_exp']) : null,
            'isActive'      => (int)$car['is_active'] === 1,
        ];
        $qrDueSettings = settingsValues();
        $entity['licenseDue'] = maintenanceExpiryStatus(
            $car['license_exp'], $qrDueSettings);
        $entity['insuranceDue'] = maintenanceExpiryStatus(
            isset($car['insurance_exp']) ? $car['insurance_exp'] : null,
            $qrDueSettings);
        // Feature 14: full car file inside the QR car history.
        $carFile = carFileData($user, $car);
        // Feature 13: schedules + maintenance history need maintenance.view
        // (supervisor default has it branch-scoped; canAccessCar above
        // already enforced the branch scope for this car).
        if (hasPerm($user, 'maintenance.view')) {
            $qrSettings = settingsValues();
            foreach (qAll('SELECT ms.*, c.plate AS car_plate,
                                  c.model AS car_model,
                                  c.branch_id AS car_branch_id,
                                  c.odometer AS car_odometer,
                                  b.name AS branch_name
                           FROM maintenance_schedules ms
                           JOIN cars c ON c.id = ms.car_id
                           JOIN branches b ON b.id = c.branch_id
                           WHERE ms.car_id = ? AND ms.is_active = 1
                           ORDER BY ms.item_name, ms.id', [$id]) as $sr) {
                $maintenanceSchedules[] =
                    shapeMaintenanceSchedule($sr, $qrSettings);
            }
        }
        $maintenanceTotal = hasPerm($user, 'maintenance.view')
            ? (int)qVal('SELECT COUNT(*) FROM maintenance_records WHERE car_id = ?', [$id])
            : 0;
        foreach ((hasPerm($user, 'maintenance.view')
            ? qAll('SELECT * FROM maintenance_records WHERE car_id = ?
                       ORDER BY record_date DESC, id DESC LIMIT 100', [$id])
            : []) as $r) {
            $maintenance[] = [
                'id'    => sid($r['id']),
                'type'  => sstr($r['type']),
                'cost'  => num0($r['cost']),
                'date'  => dstr($r['record_date']),
                'km'    => num($r['km']),
                'notes' => sstr($r['notes']),
            ];
        }
    } else {
        $driver = qOne('SELECT d.*, b.name AS branch_name FROM drivers d
                        JOIN branches b ON b.id = d.branch_id WHERE d.id = ?', [$id]);
        if ($driver === null) {
            failNotFound('رابط QR غير صالح — السائق المطلوب غير موجود');
        }
        if (!canAccessBranch($user, (int)$driver['branch_id'])) {
            failForbidden('هذا السائق خارج فروعك المرتبطة');
        }
        $entity = [
            'id'         => sid($driver['id']),
            'name'       => sstr($driver['name']),
            'phone'      => sstr($driver['phone']),
            'branchId'   => sid($driver['branch_id']),
            'branchName' => sstr($driver['branch_name']),
            'isActive'   => (int)$driver['is_active'] === 1,
        ];
        foreach (qAll('SELECT type, COALESCE(SUM(amount),0) AS total
                       FROM driver_settlements WHERE driver_id = ?
                       GROUP BY type', [$id]) as $r) {
            if ($r['type'] === 'paid') { $settlementSums['paid'] = num0($r['total']); }
            elseif ($r['type'] === 'advance') { $settlementSums['advances'] = num0($r['total']); }
            elseif ($r['type'] === 'deduction') { $settlementSums['deductions'] = num0($r['total']); }
        }
        foreach (qAll('SELECT ds.*, u.name AS by_name FROM driver_settlements ds
                       LEFT JOIN users u ON u.id = ds.created_by
                       WHERE ds.driver_id = ?
                       ORDER BY ds.settlement_date DESC, ds.id DESC LIMIT 100', [$id]) as $r) {
            $settlements[] = [
                'id'     => sid($r['id']),
                'type'   => sstr($r['type']),
                'amount' => num0($r['amount']),
                'date'   => dstr($r['settlement_date']),
                'note'   => sstr($r['note']),
                'by'     => sstr($r['by_name']),
            ];
        }
        // Feature 16: real post-trip ratings on the driver profile
        // (replaces the Feature 8 placeholder). Branch-scoped like the
        // rest of the history: a supervisor sees ratings from his
        // linked branches only, the owner sees all of the driver's.
        $ratings = driverRatingsData($user, $id);
    }

    $whereCol = $isCar ? 'm.car_id' : 'm.driver_id';
    $movementsTotal = (int)qVal(
        'SELECT COUNT(*) FROM movements m WHERE ' . $whereCol . ' = ?', [$id]);
    $movements = [];
    foreach (qAll('SELECT m.*, b.name AS branch_name, c.plate AS car_plate,
                          c.model AS car_model, d.name AS driver_name
                   FROM movements m
                   JOIN shifts s ON s.id = m.shift_id
                   JOIN branches b ON b.id = s.branch_id
                   JOIN cars c ON c.id = m.car_id
                   JOIN drivers d ON d.id = m.driver_id
                   WHERE ' . $whereCol . ' = ?
                   ORDER BY m.move_date DESC, m.out_time DESC, m.id DESC
                   LIMIT 200', [$id]) as $r) {
        $kmTrip = null;
        if ($r['km_in'] !== null) { $kmTrip = num0($r['km_in']) - num0($r['km_out']); }
        $movements[] = [
            'id'         => sid($r['id']),
            'date'       => dstr($r['move_date']),
            'outTime'    => tstr($r['out_time']),
            'inTime'     => tstr($r['in_time']),
            'branchName' => sstr($r['branch_name']),
            'carPlate'   => sstr($r['car_plate']),
            'carModel'   => sstr($r['car_model']),
            'driverName' => sstr($r['driver_name']),
            'from'       => sstr($r['from_place']),
            'to'         => sstr($r['to_place']),
            'kmOut'      => num0($r['km_out']),
            'kmIn'       => num($r['km_in']),
            'kmTrip'     => $kmTrip,
            'price'      => $financialHidden ? null : num($r['price']),
            'currency'    => $financialHidden ? '' : sstr($r['currency']),
            'pay'        => $financialHidden ? '' : normalizePayMethod($r['pay_method']),
            'client'     => $financialHidden ? '' : sstr($r['client_ref']),
            'status'     => sstr($r['status']),
            'tripType'   => movementTripType($r),
            'endState'   => isset($r['end_state']) && $r['end_state'] !== null
                ? sstr($r['end_state']) : null,
        ];
    }

    out([
        'kind'             => $kind,
        'entity'           => $entity,
        'financialHidden'  => $financialHidden,
        'movements'        => $movements,
        'movementsTotal'   => $movementsTotal,
        'maintenance'      => $maintenance,
        'maintenanceSchedules' => $maintenanceSchedules,
        'maintenanceTotal' => $maintenanceTotal,
        'settlements'      => $settlements,
        'settlementSums'   => $settlementSums,
        'carFile'          => $carFile,
        // Feature 16: driver ratings (average/count/items); null for cars.
        'ratings'          => $ratings,
    ]);
}

/** Optional expected return: after the out time, at most a week ahead. */
function parseExpectedReturn($b, $outAt)
{
    $expected = vDateTime($b, ['expected_return_at', 'expectedReturnAt'],
                          'موعد الرجوع المتوقع', false, null);
    if ($expected === null) { return null; }
    $outTs = strtotime($outAt);
    $expTs = strtotime($expected);
    if ($outTs === false || $expTs === false || $expTs <= $outTs) {
        failValidation('موعد الرجوع المتوقع يجب أن يكون بعد وقت الخروج');
    }
    if ($expTs > $outTs + 7 * 86400) {
        failValidation('موعد الرجوع المتوقع بعيد جداً — راجع التاريخ (أقصى حد أسبوع من الخروج)');
    }
    return $expected;
}

function actionFleetPing($user)
{
    requirePerm($user, 'fleet.ping');
    $b = body();
    $movementId = vInt($b, ['movement_id', 'movementId', 'id'], 'الحركة', true, 1);
    $lat = vCoord($b, ['latitude', 'lat'], 'خط العرض', -90, 90);
    $lng = vCoord($b, ['longitude', 'lng'], 'خط الطول', -180, 180);
    $accuracy = vNum($b, ['accuracy_m', 'accuracyM', 'accuracy'],
                     'دقة الموقع', false, 0, 100000, null);

    txBegin();
    $movement = qOne('SELECT m.*, s.branch_id AS branch_id
                      FROM movements m JOIN shifts s ON s.id = m.shift_id
                      WHERE m.id = ? FOR UPDATE', [$movementId]);
    if ($movement === null) { failNotFound('الحركة غير موجودة'); }
    requireBranchAccess($user, (int)$movement['branch_id']);
    if ($movement['status'] !== 'open') {
        failConflict('الحركة ليست مفتوحة — مشاركة الموقع للرحلات الجارية فقط');
    }
    $car = getCar((int)$movement['car_id']);
    $driver = getDriver((int)$movement['driver_id']);
    q('INSERT INTO fleet_location_pings
         (movement_id, car_id, branch_id, latitude, longitude, accuracy_m, pinged_by, pinged_at)
       VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
       ON DUPLICATE KEY UPDATE
         car_id = VALUES(car_id), branch_id = VALUES(branch_id),
         latitude = VALUES(latitude), longitude = VALUES(longitude),
         accuracy_m = VALUES(accuracy_m), pinged_by = VALUES(pinged_by),
         pinged_at = NOW()',
      [$movementId, (int)$movement['car_id'], (int)$movement['branch_id'],
       $lat, $lng, $accuracy, (int)$user['id']]);
    // Light audit: who shared a location for which trip — the coordinates
    // themselves stay out of the audit log.
    audit((int)$user['id'],
          'مشاركة موقع رحلة جارية — سيارة ' . $car['plate']
              . ' — سائق ' . $driver['name'],
          'movement', $movementId,
          'branch_id:' . (int)$movement['branch_id'] . ';fleet_ping:1;');
    $row = qOne('SELECT p.latitude AS ping_latitude, p.longitude AS ping_longitude,
                        p.accuracy_m AS ping_accuracy_m, p.pinged_at AS ping_at,
                        u.name AS ping_by_name
                 FROM fleet_location_pings p
                 LEFT JOIN users u ON u.id = p.pinged_by
                 WHERE p.movement_id = ?', [$movementId]);
    txCommit();
    out(['movementId' => (string)$movementId, 'ping' => shapeFleetPing($row)]);
}


/* ------------------------------------------------------------------ client tracking link */

/** Client tracking link (Feature 15): staff generate a public token
 *  link for one booking (confirmed / assigned / in progress) or one
 *  open movement, and send it to the client (WhatsApp wa.me link built
 *  in the UI from the phone returned here, or copy/paste). The client
 *  opens track.html?token=... with NO login; that page calls the
 *  unauthenticated GET track.view with the token only.
 *
 *  Security / privacy rules:
 *   - Token = 32 random bytes hex; ONLY hash('sha256', token) is stored
 *     (tracking_links.token_hash). The raw token is returned to the
 *     generating staff member exactly once and is never audited or
 *     readable back — a lost link is regenerated, and regeneration
 *     revokes every previous active link for the same trip (booking
 *     link and movement link of a converted booking are one trip).
 *   - Public payload is a strict whitelist built field by field below:
 *     status, car model + plate, driver FIRST name only, branch,
 *     pickup time, from/to, and the last manually shared location ping
 *     (Feature 6) as map link + age. Price, phone, room number, client
 *     name/ref, receipt, notes and other clients are never selected
 *     into the public response.
 *   - Expiry: stored expires_at caps the link (booking: pickup + 24h,
 *     at least generation + 12h; movement: expected return + 2h when
 *     recorded, else generation + 12h) and a completed/closed trip
 *     additionally stops showing 2 hours after it finished. Revoked,
 *     expired and cancelled trips answer 410 with an honest Arabic
 *     message and no trip data; an unknown token answers a generic 404.
 *   - Token guessing is rate-limited per IP (tracking_attempts, the
 *     login_attempts pattern): TRACKING_MAX_FAILURES failed lookups
 *     inside TRACKING_WINDOW_MINUTES refuse further tries with 429.
 *   - Generate/revoke RBAC: booking links need bookings.manage,
 *     movement links need movements.manage, always branch-scoped
 *     (owner: all branches). Both actions are audited (no token/phone
 *     in the audit text). No new permission codes. */
define('TRACKING_MAX_FAILURES', 20);
define('TRACKING_WINDOW_MINUTES', 15);

/** Staff-visible metadata of an active link (joined as tracking_*).
 *  The token itself can never appear here — only its hash is stored. */
function shapeTrackingLinkMeta($r)
{
    if (!isset($r['tracking_link_id']) || $r['tracking_link_id'] === null) {
        return null;
    }
    return [
        'id'           => sid($r['tracking_link_id']),
        'expiresAt'    => sstr($r['tracking_expires_at']),
        'createdAt'    => sstr($r['tracking_created_at']),
        'viewCount'    => isset($r['tracking_view_count'])
            ? (int)$r['tracking_view_count'] : 0,
        'lastViewedAt' => isset($r['tracking_last_viewed_at'])
            && $r['tracking_last_viewed_at'] !== null
            ? (string)$r['tracking_last_viewed_at'] : null,
    ];
}

/** Driver first name only for the public page. */
function trackingDriverFirstName($name)
{
    $name = trim((string)$name);
    if ($name === '') { return ''; }
    $parts = preg_split('/\s+/u', $name);
    if ($parts === false || empty($parts[0])) { return $name; }
    return $parts[0];
}

function actionTrackingGenerate($user)
{
    $b = body();
    $bookingId = vInt($b, ['booking_id', 'bookingId'], 'الحجز', false, 1, null, null);
    $movementId = vInt($b, ['movement_id', 'movementId'], 'الحركة', false, 1, null, null);
    if (($bookingId === null) === ($movementId === null)) {
        failValidation('حدّد حجزاً واحداً أو حركة جارية واحدة لإنشاء رابط التتبع');
    }
    // Optional client phone for the WhatsApp share link. It is validated
    // and handed back to the authorized staff member only — never stored
    // on the tracking link and never written to the audit log.
    $phoneIn = trim(normDigitsStr(vStr($b, ['client_phone', 'clientPhone'], 'هاتف العميل', false, 50, '')));
    if ($phoneIn !== '' && !preg_match('/^[+0-9][0-9\s\-()]{5,24}$/', $phoneIn)) {
        failValidation('رقم هاتف العميل غير صالح');
    }

    txBegin();
    $kind = 'booking';
    $branchId = 0;
    $expiresTs = 0;
    $clientPhone = $phoneIn;
    $auditLabel = '';
    $revokeSql = '';
    $revokeParams = [];
    if ($bookingId !== null) {
        requirePerm($user, 'bookings.manage');
        $booking = getBooking($user, $bookingId, true);
        if (!in_array($booking['status'], ['confirmed', 'assigned', 'in_progress'], true)) {
            failConflict('رابط تتبع العميل يُنشأ لحجز مؤكد أو مُعيَّن أو جارٍ — الحالة الحالية «'
                . bookingStatusAr($booking['status']) . '»');
        }
        $branchId = (int)$booking['branch_id'];
        $pickupTs = strtotime((string)$booking['pickup_at']);
        // Floor of generation + 12h so a delayed/overdue pickup still
        // gets a usable link; normally pickup + 24h is later.
        $expiresTs = time() + 12 * 3600;
        if ($pickupTs !== false && $pickupTs + 24 * 3600 > $expiresTs) {
            $expiresTs = $pickupTs + 24 * 3600;
        }
        if ($clientPhone === '') { $clientPhone = sstr($booking['client_phone']); }
        $auditLabel = 'حجز ' . $booking['client_name'] . ' — الاستلام '
            . substr((string)$booking['pickup_at'], 0, 16);
        // One active link per trip: also revoke a movement link created
        // for this booking's converted movement.
        $revokeSql = 'booking_id = ? OR movement_id IN
                      (SELECT id FROM movements WHERE booking_id = ?)';
        $revokeParams = [$bookingId, $bookingId];
    } else {
        requirePerm($user, 'movements.manage');
        $kind = 'movement';
        $movement = qOne('SELECT m.*, s.branch_id AS branch_id
                          FROM movements m JOIN shifts s ON s.id = m.shift_id
                          WHERE m.id = ? FOR UPDATE', [$movementId]);
        if ($movement === null) { failNotFound('الحركة غير موجودة'); }
        requireBranchAccess($user, (int)$movement['branch_id']);
        if ($movement['status'] !== 'open') {
            failConflict('رابط تتبع العميل يُنشأ لحركة جارية فقط — هذه الحركة ليست مفتوحة');
        }
        $branchId = (int)$movement['branch_id'];
        $expiresTs = time() + 12 * 3600;
        if (!empty($movement['expected_return_at'])) {
            $expectedTs = strtotime((string)$movement['expected_return_at']);
            if ($expectedTs !== false && $expectedTs + 2 * 3600 > $expiresTs) {
                $expiresTs = $expectedTs + 2 * 3600;
            }
        }
        if ($clientPhone === '' && !empty($movement['booking_id'])) {
            $linked = qOne('SELECT client_phone FROM bookings WHERE id = ?',
                           [(int)$movement['booking_id']]);
            if ($linked !== null) { $clientPhone = sstr($linked['client_phone']); }
        }
        $car = getCar((int)$movement['car_id']);
        $auditLabel = 'حركة جارية — سيارة ' . $car['plate'];
        $revokeSql = 'movement_id = ?';
        $revokeParams = [$movementId];
        if (!empty($movement['booking_id'])) {
            $revokeSql .= ' OR booking_id = ?';
            $revokeParams[] = (int)$movement['booking_id'];
        }
    }

    $replaced = q('UPDATE tracking_links
                   SET revoked_at = NOW(), revoked_by = ?
                   WHERE revoked_at IS NULL AND expires_at > NOW()
                     AND (' . $revokeSql . ')',
                  array_merge([(int)$user['id']], $revokeParams))->rowCount();

    $token = bin2hex(random_bytes(32));
    $expiresAt = date('Y-m-d H:i:s', $expiresTs);
    q('INSERT INTO tracking_links
         (booking_id, movement_id, branch_id, token_hash, expires_at, created_by)
       VALUES (?, ?, ?, ?, ?, ?)',
      [$bookingId, $movementId, $branchId, hash('sha256', $token),
       $expiresAt, (int)$user['id']]);
    $linkId = (int)db()->lastInsertId();
    audit((int)$user['id'],
          'إنشاء رابط تتبع عميل — ' . $auditLabel . ' — ينتهي ' . $expiresAt
              . ($replaced > 0 ? ' — وأُلغي الرابط السابق' : ''),
          $kind, $bookingId !== null ? $bookingId : $movementId,
          'branch_id:' . $branchId . ';tracking_link_id:' . $linkId
              . ';replaced:' . $replaced . ';');
    txCommit();
    out([
        'id'          => (string)$linkId,
        'kind'        => $kind,
        'bookingId'   => $bookingId === null ? null : (string)$bookingId,
        'movementId'  => $movementId === null ? null : (string)$movementId,
        // Shown exactly once: only the hash is stored server-side.
        'token'       => $token,
        'urlPath'     => 'track.html?token=' . $token,
        'expiresAt'   => $expiresAt,
        'clientPhone' => $clientPhone,
        'replaced'    => $replaced > 0,
    ]);
}

function actionTrackingRevoke($user)
{
    $b = body();
    $id = vInt($b, ['id', 'tracking_link_id', 'trackingLinkId'], 'رابط التتبع', true, 1);
    txBegin();
    $link = qOne('SELECT * FROM tracking_links WHERE id = ? FOR UPDATE', [$id]);
    if ($link === null) { failNotFound('رابط التتبع غير موجود'); }
    if ($link['booking_id'] !== null) {
        requirePerm($user, 'bookings.manage');
    } else {
        requirePerm($user, 'movements.manage');
    }
    requireBranchAccess($user, (int)$link['branch_id']);
    if ($link['revoked_at'] !== null) {
        txCommit();
        out(['id' => (string)$id, 'revoked' => true, 'alreadyRevoked' => true]);
    }
    q('UPDATE tracking_links SET revoked_at = NOW(), revoked_by = ? WHERE id = ?',
      [(int)$user['id'], $id]);
    $kind = $link['booking_id'] !== null ? 'booking' : 'movement';
    $entityId = $link['booking_id'] !== null
        ? (int)$link['booking_id'] : (int)$link['movement_id'];
    audit((int)$user['id'],
          'إلغاء رابط تتبع عميل — ' . ($kind === 'booking' ? 'حجز' : 'حركة جارية')
              . ' رقم ' . $entityId,
          $kind, $entityId,
          'branch_id:' . (int)$link['branch_id']
              . ';tracking_link_id:' . $id . ';');
    txCommit();
    out(['id' => (string)$id, 'revoked' => true, 'alreadyRevoked' => false]);
}

/** Record one failed public lookup and prune day-old attempt rows. */
function trackingRecordFailure($ip)
{
    q('INSERT INTO tracking_attempts (ip_address, success, attempted_at)
       VALUES (?, 0, NOW())', [$ip]);
    q('DELETE FROM tracking_attempts
       WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');
}

/** Public status key/label/step. 'on_way' is derived honestly: the
 *  booking is assigned AND already dispatched to the driver AND the
 *  pickup is within 90 minutes (or just passed) with no movement yet. */
function trackingStatus($booking, $movement)
{
    if ($movement !== null && $movement['status'] === 'closed') {
        return ['completed', 'اكتملت الرحلة', 5];
    }
    if ($booking !== null && $booking['status'] === 'completed') {
        return ['completed', 'اكتملت الرحلة', 5];
    }
    if ($movement !== null && $movement['status'] === 'open') {
        return ['in_progress', 'الرحلة جارية الآن', 4];
    }
    if ($booking !== null && $booking['status'] === 'in_progress') {
        return ['in_progress', 'الرحلة جارية الآن', 4];
    }
    if ($booking !== null && $booking['status'] === 'assigned') {
        $pickupTs = strtotime((string)$booking['pickup_at']);
        if (!empty($booking['dispatched_at']) && $pickupTs !== false
            && time() >= $pickupTs - 90 * 60) {
            return ['on_way', 'السيارة في الطريق إليك', 3];
        }
        return ['assigned', 'تم تعيين السيارة والسائق', 2];
    }
    if ($booking !== null && $booking['status'] === 'new') {
        return ['new', 'تم استلام الحجز', 0];
    }
    return ['confirmed', 'تم تأكيد الحجز', 1];
}

/** Unauthenticated public view: token only, strict field whitelist. */
function actionTrackView()
{
    $ip = clientIp();
    $failures = (int)qVal(
        'SELECT COUNT(*) FROM tracking_attempts
         WHERE ip_address = ? AND success = 0
           AND attempted_at >= (NOW() - INTERVAL ' . TRACKING_WINDOW_MINUTES . ' MINUTE)',
        [$ip]);
    if ($failures >= TRACKING_MAX_FAILURES) {
        fail(429, 'too_many_attempts',
             'محاولات كثيرة لفتح رابط التتبع، حاول مرة أخرى بعد '
             . TRACKING_WINDOW_MINUTES . ' دقيقة');
    }
    $token = isset($_GET['token']) ? trim((string)$_GET['token']) : '';
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        trackingRecordFailure($ip);
        fail(404, 'tracking_not_found',
             'رابط التتبع غير صالح — تأكد أنك فتحت الرابط كاملاً كما وصلك');
    }
    $link = qOne('SELECT * FROM tracking_links WHERE token_hash = ?',
                 [hash('sha256', $token)]);
    if ($link === null) {
        trackingRecordFailure($ip);
        fail(404, 'tracking_not_found',
             'رابط التتبع غير صالح — تأكد أنك فتحت الرابط كاملاً كما وصلك');
    }
    if ($link['revoked_at'] !== null) {
        fail(410, 'tracking_revoked',
             'أُلغي رابط التتبع هذا — تواصل مع فرع Travitell للحصول على رابط جديد');
    }
    if (strtotime((string)$link['expires_at']) < time()) {
        fail(410, 'tracking_expired',
             'انتهت صلاحية رابط التتبع — تواصل مع فرع Travitell إذا احتجت رابطاً جديداً');
    }

    // Load only what the whitelist needs. Price / phone / room / notes /
    // client identifiers are deliberately never read into this payload.
    $booking = null;
    $movement = null;
    if ($link['booking_id'] !== null) {
        $booking = qOne(
            'SELECT id, branch_id, pickup_at, from_place, to_place, status,
                    car_id, driver_id, dispatched_at, updated_at
             FROM bookings WHERE id = ?', [(int)$link['booking_id']]);
        if ($booking !== null) {
            $movement = qOne(
                'SELECT id, shift_id, car_id, driver_id, move_date, out_time,
                        out_at, from_place, to_place, status, updated_at
                 FROM movements WHERE booking_id = ?', [(int)$booking['id']]);
        }
    } else {
        $movement = qOne(
            'SELECT id, shift_id, booking_id, car_id, driver_id, move_date,
                    out_time, out_at, from_place, to_place, status, updated_at
             FROM movements WHERE id = ?', [(int)$link['movement_id']]);
        if ($movement !== null && !empty($movement['booking_id'])) {
            $booking = qOne(
                'SELECT id, branch_id, pickup_at, from_place, to_place, status,
                        car_id, driver_id, dispatched_at, updated_at
                 FROM bookings WHERE id = ?', [(int)$movement['booking_id']]);
        }
    }
    if ($booking === null && $movement === null) {
        fail(404, 'tracking_not_found',
             'رابط التتبع غير صالح — تأكد أنك فتحت الرابط كاملاً كما وصلك');
    }
    if (($booking !== null && in_array($booking['status'], ['cancelled', 'no_show'], true))
        || ($movement !== null && $movement['status'] === 'cancelled'
            && ($booking === null || $booking['status'] !== 'assigned'))) {
        fail(410, 'tracking_cancelled',
             'هذه الرحلة أُلغيت — تواصل مع فرع Travitell لأي استفسار');
    }

    // A finished trip stops showing 2 hours after it closed/completed,
    // even when the stored expires_at cap is later.
    $completedAt = null;
    if ($movement !== null && $movement['status'] === 'closed') {
        $completedAt = (string)$movement['updated_at'];
    } elseif ($booking !== null && $booking['status'] === 'completed') {
        $completedAt = (string)$booking['updated_at'];
    }
    if ($completedAt !== null
        && strtotime($completedAt) + 2 * 3600 < time()) {
        fail(410, 'tracking_expired',
             'انتهت صلاحية رابط التتبع بعد اكتمال الرحلة — شكراً لاستخدامك Travitell');
    }

    $branch = getBranch((int)$link['branch_id']);
    $carId = null;
    $driverId = null;
    if ($movement !== null && $movement['status'] !== 'cancelled') {
        $carId = (int)$movement['car_id'];
        $driverId = (int)$movement['driver_id'];
    } elseif ($booking !== null && $booking['car_id'] !== null) {
        $carId = (int)$booking['car_id'];
        if ($booking['driver_id'] !== null) {
            $driverId = (int)$booking['driver_id'];
        }
    } elseif ($booking !== null && $booking['driver_id'] !== null) {
        $driverId = (int)$booking['driver_id'];
    }
    $carModel = '';
    $carPlate = '';
    if ($carId !== null) {
        $car = qOne('SELECT model, plate FROM cars WHERE id = ?', [$carId]);
        if ($car !== null) {
            $carModel = sstr($car['model']);
            $carPlate = sstr($car['plate']);
        }
    }
    $driverFirstName = '';
    if ($driverId !== null) {
        $driver = qOne('SELECT name FROM drivers WHERE id = ?', [$driverId]);
        if ($driver !== null) {
            $driverFirstName = trackingDriverFirstName($driver['name']);
        }
    }

    $pickupAt = null;
    $pickupLabel = 'موعد الاستلام';
    if ($booking !== null) {
        $pickupAt = (string)$booking['pickup_at'];
    } elseif ($movement !== null) {
        $pickupLabel = 'وقت خروج السيارة';
        if (!empty($movement['out_at'])) {
            $pickupAt = (string)$movement['out_at'];
        } else {
            $pickupAt = (string)$movement['move_date'] . ' '
                . substr((string)$movement['out_time'], 0, 5) . ':00';
        }
    }
    $from = '';
    $to = '';
    if ($movement !== null && $movement['status'] !== 'cancelled') {
        $from = sstr($movement['from_place']);
        $to = sstr($movement['to_place']);
    }
    if (($from === '' && $to === '') && $booking !== null) {
        $from = sstr($booking['from_place']);
        $to = sstr($booking['to_place']);
    }

    // Last manually shared ping (Feature 6) — map link + age only, no
    // staff name. No ping shared = null, never an invented location.
    $ping = null;
    if ($movement !== null && $movement['status'] === 'open') {
        $pingRow = qOne('SELECT latitude, longitude, pinged_at
                         FROM fleet_location_pings WHERE movement_id = ?',
                        [(int)$movement['id']]);
        if ($pingRow !== null) {
            $pingTs = strtotime((string)$pingRow['pinged_at']);
            $ageMinutes = null;
            if ($pingTs !== false) {
                $ageMinutes = max(0, (int)floor((time() - $pingTs) / 60));
            }
            $ping = [
                'mapUrl'     => 'https://www.google.com/maps?q='
                    . (float)$pingRow['latitude'] . ','
                    . (float)$pingRow['longitude'],
                'pingedAt'   => (string)$pingRow['pinged_at'],
                'pingedTs'   => $pingTs === false ? null : $pingTs * 1000,
                'ageMinutes' => $ageMinutes,
                'stale'      => $ageMinutes === null
                    ? true : $ageMinutes > FLEET_PING_STALE_MINUTES,
            ];
        }
    }

    list($statusKey, $statusLbl, $statusStep) = trackingStatus($booking, $movement);
    q('UPDATE tracking_links
       SET last_viewed_at = NOW(), view_count = view_count + 1
       WHERE id = ?', [(int)$link['id']]);
    out([
        'status'          => $statusKey,
        'statusLbl'       => $statusLbl,
        'statusStep'      => $statusStep,
        'branchName'      => (string)$branch['name'],
        'pickupAt'        => $pickupAt,
        'pickupLabel'     => $pickupLabel,
        'from'            => $from,
        'to'              => $to,
        'carModel'        => $carModel,
        'carPlate'        => $carPlate,
        'driverFirstName' => $driverFirstName,
        'ping'            => $ping,
        'expiresAt'       => (string)$link['expires_at'],
        'generatedAt'     => date('Y-m-d H:i:s'),
    ]);
}


/* ------------------------------------------------------------------ post-trip rating */

/** Post-trip rating (Feature 16): after a trip completes (movement
 *  closed / booking completed) staff generate a public rating link and
 *  send it to the client on WhatsApp (wa.me prefilled message built in
 *  the UI from the phone returned here, or copy/paste; sending happens
 *  in the sender's WhatsApp). Upgrade path: with a WhatsApp Business
 *  API account the same link can later be sent automatically from the
 *  server with an approved template — no schema change needed.
 *
 *  Security / privacy rules:
 *   - Separate rating_links token table on purpose: a tracking token
 *     can never rate and a rating token can never track. Token = 32
 *     random bytes hex; ONLY hash('sha256', token) is stored. The raw
 *     token is returned to the generating staff member exactly once
 *     and is never audited or readable back — regeneration revokes
 *     every previous active rating link for the same trip (booking and
 *     its converted movement are one trip; both ids are stored when
 *     known so the one-rating rule holds from either side).
 *   - Generation is refused until the trip actually completed and a
 *     driver is known. The link expires RATING_EXPIRY_DAYS (7) after
 *     generation and can be revoked by staff. Generate RBAC: booking
 *     links need bookings.manage, movement links movements.manage,
 *     always branch-scoped (owner: all branches), audited.
 *   - Public payload is a strict whitelist: driver FIRST name, trip
 *     date, branch, expiry, already-rated state. Price, phone, room,
 *     route, client name/ref, receipt and notes are never selected
 *     into the public response.
 *   - Submit is token-only (no login, no CSRF session): stars 1-5 +
 *     optional comment (max 1000 chars, stored as plain text and
 *     escaped on every staff render). trip_ratings UNIQUE keys on
 *     movement_id / booking_id enforce one rating per trip even under
 *     double-submit races; the link row is locked FOR UPDATE too.
 *   - Token guessing is rate-limited per IP (rating_attempts, the
 *     tracking_attempts pattern): RATING_MAX_FAILURES failed lookups
 *     inside RATING_WINDOW_MINUTES refuse further tries with 429.
 *   - Staff side: ratings.view lists ratings branch-scoped (owner +
 *     supervisor defaults, maintenance denied even if granted);
 *     ratings.comment_moderate hides/unhides a comment (audited, stars
 *     never edited). A low rating (<= RATING_LOW_STARS) alerts the
 *     owner via bootstrap lowRatingAlerts for 30 days. */
define('RATING_MAX_FAILURES', 20);
define('RATING_WINDOW_MINUTES', 15);
define('RATING_EXPIRY_DAYS', 7);
define('RATING_LOW_STARS', 2);

/** Staff-visible metadata of an active rating link (joined as rating_*).
 *  The token itself can never appear here — only its hash is stored. */
function shapeRatingLinkMeta($r)
{
    if (!isset($r['rating_link_id']) || $r['rating_link_id'] === null) {
        return null;
    }
    return [
        'id'           => sid($r['rating_link_id']),
        'expiresAt'    => sstr($r['rating_expires_at']),
        'createdAt'    => sstr($r['rating_created_at']),
        'viewCount'    => isset($r['rating_view_count'])
            ? (int)$r['rating_view_count'] : 0,
        'lastViewedAt' => isset($r['rating_last_viewed_at'])
            && $r['rating_last_viewed_at'] !== null
            ? (string)$r['rating_last_viewed_at'] : null,
    ];
}

/** Submitted-rating summary joined onto a movement/booking row. */
function shapeTripRatingSummary($r)
{
    if (!isset($r['trip_rating_id']) || $r['trip_rating_id'] === null) {
        return null;
    }
    return [
        'id'        => sid($r['trip_rating_id']),
        'stars'     => (int)$r['trip_rating_stars'],
        'createdAt' => sstr($r['trip_rating_created_at']),
    ];
}

/** One staff-visible rating row (list / driver history / low alerts). */
function shapeTripRating($r, $canSeeHidden = true)
{
    // Moderation: a hidden comment's text is only sent to
    // ratings.manage holders (who moderate it); everyone else gets
    // the hidden flag with no text.
    $comment = sstr($r['comment']);
    if ((int)$r['comment_hidden'] === 1 && !$canSeeHidden) { $comment = ''; }
    return [
        'id'            => sid($r['id']),
        'bookingId'     => sid($r['booking_id']),
        'movementId'    => sid($r['movement_id']),
        'branchId'      => sid($r['branch_id']),
        'branchName'    => sstr($r['branch_name']),
        'driverId'      => sid($r['driver_id']),
        'driverName'    => sstr($r['driver_name']),
        'stars'         => (int)$r['stars'],
        'comment'       => $comment,
        'commentHidden' => (int)$r['comment_hidden'] === 1,
        'commentHiddenByName' => isset($r['comment_hidden_by_name'])
            ? sstr($r['comment_hidden_by_name']) : '',
        'tripDate'      => isset($r['trip_date']) ? dstr($r['trip_date']) : null,
        'createdAt'     => sstr($r['created_at']),
    ];
}

function tripRatingSelectSql()
{
    return 'SELECT tr.*, b.name AS branch_name, d.name AS driver_name,
                   hu.name AS comment_hidden_by_name,
                   COALESCE(m.move_date, DATE(bk.pickup_at)) AS trip_date
            FROM trip_ratings tr
            JOIN branches b ON b.id = tr.branch_id
            JOIN drivers d ON d.id = tr.driver_id
            LEFT JOIN users hu ON hu.id = tr.comment_hidden_by
            LEFT JOIN movements m ON m.id = tr.movement_id
            LEFT JOIN bookings bk ON bk.id = tr.booking_id';
}

/** Branch scope fragment for trip_ratings (alias tr). Null = no access. */
function tripRatingScope($user)
{
    if (isMaintenance($user)) { return null; }
    if (isOwner($user)) { return ['', []]; }
    if (empty($user['branch_ids'])) { return null; }
    return ['tr.branch_id IN (' . inPlaceholders($user['branch_ids']) . ')',
            $user['branch_ids']];
}

/** Ratings list for the ratings page: ratings.view holders only,
 *  branch-scoped, latest 300 (total carried separately, honest cap). */
function tripRatingsForUser($user)
{
    if (!hasPerm($user, 'ratings.view')) { return []; }
    $scope = tripRatingScope($user);
    if ($scope === null) { return []; }
    $sql = tripRatingSelectSql();
    if ($scope[0] !== '') { $sql .= ' WHERE ' . $scope[0]; }
    $sql .= ' ORDER BY tr.id DESC LIMIT 300';
    $canSeeHidden = hasPerm($user, 'ratings.manage');
    $rows = [];
    foreach (qAll($sql, $scope[1]) as $r) {
        $rows[] = shapeTripRating($r, $canSeeHidden);
    }
    return $rows;
}

function tripRatingsTotalForUser($user)
{
    if (!hasPerm($user, 'ratings.view')) { return 0; }
    $scope = tripRatingScope($user);
    if ($scope === null) { return 0; }
    $sql = 'SELECT COUNT(*) FROM trip_ratings tr';
    if ($scope[0] !== '') { $sql .= ' WHERE ' . $scope[0]; }
    return (int)qVal($sql, $scope[1]);
}

/** Owner alert feed: low ratings (<= 2 stars) from the last 30 days.
 *  Owner only — supervisors see the same ratings in the scoped list,
 *  but the bell/dashboard alert is the owner's per the feature spec. */
function lowRatingAlertsForUser($user)
{
    if (!isOwner($user)) { return []; }
    $rows = [];
    foreach (qAll(tripRatingSelectSql()
                  . ' WHERE tr.stars <= ' . RATING_LOW_STARS
                  . ' AND tr.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)'
                  . ' ORDER BY tr.id DESC LIMIT 50') as $r) {
        $rows[] = shapeTripRating($r);
    }
    return $rows;
}

/** Driver profile ratings: average + count + star distribution +
 *  latest items, branch-scoped for non-owners. Honest empty state:
 *  average null and count 0 when the driver has no ratings yet. */
function driverRatingsData($user, $driverId)
{
    $scope = tripRatingScope($user);
    if ($scope === null) {
        return ['average' => null, 'count' => 0,
                'distribution' => [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0],
                'items' => [], 'itemsTotal' => 0];
    }
    $where = 'tr.driver_id = ?';
    $params = [(int)$driverId];
    if ($scope[0] !== '') {
        $where .= ' AND ' . $scope[0];
        $params = array_merge($params, $scope[1]);
    }
    $agg = qOne('SELECT COUNT(*) AS rating_count, AVG(tr.stars) AS rating_avg
                 FROM trip_ratings tr WHERE ' . $where, $params);
    $count = $agg === null ? 0 : (int)$agg['rating_count'];
    $distribution = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
    foreach (qAll('SELECT tr.stars, COUNT(*) AS n FROM trip_ratings tr
                   WHERE ' . $where . ' GROUP BY tr.stars', $params) as $r) {
        $stars = (int)$r['stars'];
        if (isset($distribution[$stars])) { $distribution[$stars] = (int)$r['n']; }
    }
    $items = [];
    $canSeeHidden = hasPerm($user, 'ratings.manage');
    foreach (qAll(tripRatingSelectSql() . ' WHERE ' . $where
                  . ' ORDER BY tr.id DESC LIMIT 50', $params) as $r) {
        $items[] = shapeTripRating($r, $canSeeHidden);
    }
    return [
        'average'      => $count > 0 ? round((float)$agg['rating_avg'], 2) : null,
        'count'        => $count,
        'distribution' => $distribution,
        'items'        => $items,
        'itemsTotal'   => $count,
    ];
}

function actionRatingsGenerate($user)
{
    $b = body();
    $bookingId = vInt($b, ['booking_id', 'bookingId'], 'الحجز', false, 1, null, null);
    $movementId = vInt($b, ['movement_id', 'movementId'], 'الحركة', false, 1, null, null);
    if (($bookingId === null) === ($movementId === null)) {
        failValidation('حدّد حجزاً مكتملاً واحداً أو حركة مقفلة واحدة لإنشاء رابط التقييم');
    }
    // Optional client phone for the WhatsApp share link. Validated and
    // handed back to the authorized staff member only — never stored
    // on the rating link and never written to the audit log.
    $phoneIn = trim(normDigitsStr(vStr($b, ['client_phone', 'clientPhone'], 'هاتف العميل', false, 50, '')));
    if ($phoneIn !== '' && !preg_match('/^[+0-9][0-9\s\-()]{5,24}$/', $phoneIn)) {
        failValidation('رقم هاتف العميل غير صالح');
    }

    txBegin();
    $kind = 'booking';
    $branchId = 0;
    $driverId = null;
    $tripDate = null;
    $clientPhone = $phoneIn;
    $auditLabel = '';
    if ($bookingId !== null) {
        requirePerm($user, 'bookings.manage');
        $booking = getBooking($user, $bookingId, true);
        if ($booking['status'] !== 'completed') {
            failConflict('رابط التقييم يُنشأ بعد اكتمال الرحلة فقط — حالة الحجز الحالية «'
                . bookingStatusAr($booking['status']) . '»');
        }
        $branchId = (int)$booking['branch_id'];
        $tripDate = substr((string)$booking['pickup_at'], 0, 10);
        $movement = qOne('SELECT id, driver_id, move_date, status
                          FROM movements WHERE booking_id = ? FOR UPDATE',
                         [$bookingId]);
        if ($movement !== null) {
            if ($movement['status'] !== 'closed') {
                failConflict('رابط التقييم يُنشأ بعد إقفال حركة الرحلة — الحركة المرتبطة بالحجز ليست مقفلة');
            }
            $movementId = (int)$movement['id'];
            $driverId = (int)$movement['driver_id'];
            $tripDate = (string)$movement['move_date'];
        } elseif ($booking['driver_id'] !== null) {
            $driverId = (int)$booking['driver_id'];
        }
        if ($clientPhone === '') { $clientPhone = sstr($booking['client_phone']); }
        $auditLabel = 'حجز مكتمل — الاستلام '
            . substr((string)$booking['pickup_at'], 0, 16);
    } else {
        requirePerm($user, 'movements.manage');
        $kind = 'movement';
        $movement = qOne('SELECT m.*, s.branch_id AS branch_id
                          FROM movements m JOIN shifts s ON s.id = m.shift_id
                          WHERE m.id = ? FOR UPDATE', [$movementId]);
        if ($movement === null) { failNotFound('الحركة غير موجودة'); }
        requireBranchAccess($user, (int)$movement['branch_id']);
        if ($movement['status'] !== 'closed') {
            failConflict('رابط التقييم يُنشأ لحركة مقفلة فقط — هذه الحركة ليست مكتملة بعد');
        }
        $branchId = (int)$movement['branch_id'];
        $driverId = (int)$movement['driver_id'];
        $tripDate = (string)$movement['move_date'];
        if (!empty($movement['booking_id'])) {
            $bookingId = (int)$movement['booking_id'];
            $linked = qOne('SELECT client_phone FROM bookings WHERE id = ?',
                           [$bookingId]);
            if ($linked !== null && $clientPhone === '') {
                $clientPhone = sstr($linked['client_phone']);
            }
        }
        $car = getCar((int)$movement['car_id']);
        $auditLabel = 'حركة مقفلة — سيارة ' . $car['plate']
            . ' — ' . $tripDate;
    }
    if ($driverId === null) {
        failConflict('لا يوجد سائق معروف لهذه الرحلة — رابط التقييم يحتاج سائقاً معروفاً');
    }
    $driver = getDriver($driverId);

    // One rating per trip: an already-rated trip gets no new link.
    $ratedWhere = [];
    $ratedParams = [];
    if ($movementId !== null) { $ratedWhere[] = 'movement_id = ?'; $ratedParams[] = $movementId; }
    if ($bookingId !== null) { $ratedWhere[] = 'booking_id = ?'; $ratedParams[] = $bookingId; }
    $existingRating = qOne('SELECT id, stars FROM trip_ratings WHERE '
                           . implode(' OR ', $ratedWhere), $ratedParams);
    if ($existingRating !== null) {
        fail(409, 'rating_already_submitted',
             'العميل قيّم الرحلة دي بالفعل (' . (int)$existingRating['stars']
             . ' من 5) — كل رحلة لها تقييم واحد فقط');
    }

    // One active link per trip: regeneration revokes the previous one
    // from either side (booking link and movement link are one trip).
    $replaced = q('UPDATE rating_links
                   SET revoked_at = NOW(), revoked_by = ?
                   WHERE revoked_at IS NULL AND used_at IS NULL
                     AND expires_at > NOW()
                     AND (' . implode(' OR ', $ratedWhere) . ')',
                  array_merge([(int)$user['id']], $ratedParams))->rowCount();

    $token = bin2hex(random_bytes(32));
    $expiresAt = date('Y-m-d H:i:s', time() + RATING_EXPIRY_DAYS * 86400);
    q('INSERT INTO rating_links
         (booking_id, movement_id, branch_id, driver_id, token_hash,
          expires_at, created_by)
       VALUES (?, ?, ?, ?, ?, ?, ?)',
      [$bookingId, $movementId, $branchId, $driverId,
       hash('sha256', $token), $expiresAt, (int)$user['id']]);
    $linkId = (int)db()->lastInsertId();
    audit((int)$user['id'],
          'إنشاء رابط تقييم عميل — ' . $auditLabel . ' — السائق '
              . $driver['name'] . ' — ينتهي ' . $expiresAt
              . ($replaced > 0 ? ' — وأُلغي الرابط السابق' : ''),
          $kind, $kind === 'booking' ? $bookingId : $movementId,
          'branch_id:' . $branchId . ';rating_link_id:' . $linkId
              . ';replaced:' . $replaced . ';');
    txCommit();
    out([
        'id'              => (string)$linkId,
        'kind'            => $kind,
        'bookingId'       => $bookingId === null ? null : (string)$bookingId,
        'movementId'      => $movementId === null ? null : (string)$movementId,
        // Shown exactly once: only the hash is stored server-side.
        'token'           => $token,
        'urlPath'         => 'rate.html?token=' . $token,
        'expiresAt'       => $expiresAt,
        'clientPhone'     => $clientPhone,
        'driverFirstName' => trackingDriverFirstName($driver['name']),
        'tripDate'        => $tripDate,
        'replaced'        => $replaced > 0,
    ]);
}

function actionRatingsRevoke($user)
{
    $b = body();
    $id = vInt($b, ['id', 'rating_link_id', 'ratingLinkId'], 'رابط التقييم', true, 1);
    txBegin();
    $link = qOne('SELECT * FROM rating_links WHERE id = ? FOR UPDATE', [$id]);
    if ($link === null) { failNotFound('رابط التقييم غير موجود'); }
    // Booking-only link: bookings.manage; movement-only:
    // movements.manage; a converted trip carries both ids, either
    // manage permission may revoke it.
    $canRevoke = false;
    if ($link['booking_id'] !== null && hasPerm($user, 'bookings.manage')) {
        $canRevoke = true;
    }
    if ($link['movement_id'] !== null && hasPerm($user, 'movements.manage')) {
        $canRevoke = true;
    }
    if (!$canRevoke) { failForbidden(); }
    requireBranchAccess($user, (int)$link['branch_id']);
    if ($link['revoked_at'] !== null) {
        txCommit();
        out(['id' => (string)$id, 'revoked' => true, 'alreadyRevoked' => true]);
    }
    if ($link['used_at'] !== null) {
        failConflict('رابط التقييم ده اتستخدم بالفعل والتقييم اتسجّل — لا يمكن إلغاؤه');
    }
    q('UPDATE rating_links SET revoked_at = NOW(), revoked_by = ? WHERE id = ?',
      [(int)$user['id'], $id]);
    $kind = $link['movement_id'] !== null ? 'movement' : 'booking';
    $entityId = $link['movement_id'] !== null
        ? (int)$link['movement_id'] : (int)$link['booking_id'];
    audit((int)$user['id'],
          'إلغاء رابط تقييم عميل — ' . ($kind === 'booking' ? 'حجز مكتمل' : 'حركة مقفلة')
              . ' رقم ' . $entityId,
          $kind, $entityId,
          'branch_id:' . (int)$link['branch_id']
              . ';rating_link_id:' . $id . ';');
    txCommit();
    out(['id' => (string)$id, 'revoked' => true, 'alreadyRevoked' => false]);
}

/** Comment moderation: hide/unhide one rating comment. Stars and the
 *  rating itself are never edited or deleted here. */
function actionRatingsCommentModerate($user)
{
    requirePerm($user, 'ratings.manage');
    if (isMaintenance($user)) {
        failForbidden('تقييمات العملاء لا تظهر لمسؤول الصيانة');
    }
    $b = body();
    $id = vInt($b, ['id', 'rating_id', 'ratingId'], 'التقييم', true, 1);
    $hidden = vBool($b, ['hidden', 'comment_hidden', 'commentHidden'], null);
    if ($hidden === null) {
        failValidation('حدّد إخفاء التعليق أو إظهاره');
    }
    txBegin();
    $rating = qOne('SELECT tr.*, d.name AS driver_name
                    FROM trip_ratings tr
                    JOIN drivers d ON d.id = tr.driver_id
                    WHERE tr.id = ? FOR UPDATE', [$id]);
    if ($rating === null) { failNotFound('التقييم غير موجود'); }
    requireBranchAccess($user, (int)$rating['branch_id']);
    if (trim((string)$rating['comment']) === '') {
        failConflict('التقييم ده بدون تعليق — لا يوجد تعليق لإخفائه أو إظهاره');
    }
    if ($hidden) {
        q('UPDATE trip_ratings
           SET comment_hidden = 1, comment_hidden_by = ?,
               comment_hidden_at = NOW()
           WHERE id = ?', [(int)$user['id'], $id]);
    } else {
        q('UPDATE trip_ratings
           SET comment_hidden = 0, comment_hidden_by = NULL,
               comment_hidden_at = NULL
           WHERE id = ?', [$id]);
    }
    audit((int)$user['id'],
          ($hidden ? 'إخفاء' : 'إظهار') . ' تعليق تقييم عميل — السائق '
              . $rating['driver_name'] . ' — ' . (int)$rating['stars'] . ' من 5',
          'trip_rating', $id,
          'branch_id:' . (int)$rating['branch_id']
              . ';comment_hidden:' . ($hidden ? '1' : '0') . ';');
    txCommit();
    out(['id' => (string)$id, 'commentHidden' => $hidden]);
}

/** Record one failed public rating lookup and prune day-old rows. */
function ratingRecordFailure($ip)
{
    q('INSERT INTO rating_attempts (ip_address, success, attempted_at)
       VALUES (?, 0, NOW())', [$ip]);
    q('DELETE FROM rating_attempts
       WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');
}

/** Shared public token gate for rate.view / rate.submit. Returns the
 *  rating_links row or fails with an honest English message (the
 * public rating page is fully English). */
function ratingLinkFromToken($token)
{
    $ip = clientIp();
    $failures = (int)qVal(
        'SELECT COUNT(*) FROM rating_attempts
         WHERE ip_address = ? AND success = 0
           AND attempted_at >= (NOW() - INTERVAL ' . RATING_WINDOW_MINUTES . ' MINUTE)',
        [$ip]);
    if ($failures >= RATING_MAX_FAILURES) {
        fail(429, 'too_many_attempts',
             'Too many attempts to open this rating link — please try '
             . 'again in ' . RATING_WINDOW_MINUTES . ' minutes');
    }
    if (!preg_match('/^[a-f0-9]{64}$/', (string)$token)) {
        ratingRecordFailure($ip);
        fail(404, 'rating_not_found',
             'This rating link is not valid — please make sure you '
             . 'opened the full link exactly as you received it');
    }
    $link = qOne('SELECT * FROM rating_links WHERE token_hash = ?',
                 [hash('sha256', (string)$token)]);
    if ($link === null) {
        ratingRecordFailure($ip);
        fail(404, 'rating_not_found',
             'This rating link is not valid — please make sure you '
             . 'opened the full link exactly as you received it');
    }
    if ($link['revoked_at'] !== null) {
        fail(410, 'rating_revoked',
             'This rating link has been cancelled — please contact '
             . 'your Travitell branch if you need any help');
    }
    if (strtotime((string)$link['expires_at']) < time()) {
        fail(410, 'rating_expired',
             'This rating link has expired — thank you for choosing '
             . 'Travitell');
    }
    return $link;
}

/** English branch name for the fully-English public rating page.
 *  Known branches map by their Arabic name; Latin names pass through;
 *  an unknown Arabic name falls back to the brand so the page never
 *  shows Arabic text. */
function ratingBranchNameEn($name)
{
    $map = [
        'رمسيس هيلتون' => 'Ramses Hilton',
        'هيلتون دريم' => 'Hilton Dream',
        'هيلناند دريم' => 'Helinand Dream',
        'هيلتون الزمالك' => 'Hilton Zamalek',
    ];
    $name = trim((string)$name);
    if (isset($map[$name])) { return $map[$name]; }
    if (preg_match('/[\x{0600}-\x{06FF}]/u', $name)) {
        return 'Travitell Egypt';
    }
    return $name;
}

/** Public whitelist facts for one rating link: driver first name,
 *  trip date, branch, already-rated state. Nothing else is selected. */
function ratingPublicFacts($link)
{
    $tripDate = null;
    $completed = false;
    if ($link['movement_id'] !== null) {
        $movement = qOne('SELECT move_date, status FROM movements WHERE id = ?',
                         [(int)$link['movement_id']]);
        if ($movement !== null) {
            $tripDate = (string)$movement['move_date'];
            $completed = $movement['status'] === 'closed';
        }
    }
    if ($link['booking_id'] !== null) {
        $booking = qOne('SELECT pickup_at, status FROM bookings WHERE id = ?',
                        [(int)$link['booking_id']]);
        if ($booking !== null) {
            if ($tripDate === null) {
                $tripDate = substr((string)$booking['pickup_at'], 0, 10);
            }
            if ($booking['status'] === 'completed') { $completed = true; }
        }
    }
    if (!$completed) {
        fail(410, 'rating_not_available',
             'This rating link is not available — the trip is not '
             . 'completed yet');
    }
    $driver = qOne('SELECT name FROM drivers WHERE id = ?',
                   [(int)$link['driver_id']]);
    $branch = getBranch((int)$link['branch_id']);
    $where = [];
    $params = [];
    if ($link['movement_id'] !== null) {
        $where[] = 'movement_id = ?'; $params[] = (int)$link['movement_id'];
    }
    if ($link['booking_id'] !== null) {
        $where[] = 'booking_id = ?'; $params[] = (int)$link['booking_id'];
    }
    $existing = qOne('SELECT stars FROM trip_ratings WHERE '
                     . implode(' OR ', $where), $params);
    return [
        'driverFirstName' => $driver === null
            ? '' : trackingDriverFirstName($driver['name']),
        'tripDate'        => $tripDate,
        'branchName'      => ratingBranchNameEn($branch['name']),
        'expiresAt'       => (string)$link['expires_at'],
        'alreadyRated'    => $existing !== null,
        'submittedStars'  => $existing === null ? null : (int)$existing['stars'],
    ];
}

/** Unauthenticated public rating page data: token only, whitelist. */
function actionRateView()
{
    $token = isset($_GET['token']) ? trim((string)$_GET['token']) : '';
    $link = ratingLinkFromToken($token);
    $facts = ratingPublicFacts($link);
    q('UPDATE rating_links
       SET last_viewed_at = NOW(), view_count = view_count + 1
       WHERE id = ?', [(int)$link['id']]);
    out($facts);
}

/** Unauthenticated public rating submit: token only, one per trip. */
function actionRateSubmit()
{
    $b = body();
    $token = trim(vStr($b, ['token'], 'rating link', false, 128, ''));
    $link = ratingLinkFromToken($token);
    $stars = vInt($b, ['stars'], 'star rating', true, 1, 5);
    $comment = trim(vStr($b, ['comment'], 'comment', false, 1000, ''));

    txBegin();
    // Re-lock the link inside the transaction so a double submit (or a
    // revoke racing the submit) cannot create a second rating; the
    // UNIQUE keys on trip_ratings are the final guard.
    $locked = qOne('SELECT * FROM rating_links WHERE id = ? FOR UPDATE',
                   [(int)$link['id']]);
    if ($locked === null || $locked['revoked_at'] !== null) {
        fail(410, 'rating_revoked',
             'This rating link has been cancelled — please contact '
             . 'your Travitell branch if you need any help');
    }
    if (strtotime((string)$locked['expires_at']) < time()) {
        fail(410, 'rating_expired',
             'This rating link has expired — thank you for choosing '
             . 'Travitell');
    }
    $facts = ratingPublicFacts($locked);
    if ($facts['alreadyRated']) {
        fail(409, 'rating_already_submitted',
             'You have already rated this trip — thank you, each trip '
             . 'can be rated only once');
    }
    q('INSERT INTO trip_ratings
         (rating_link_id, booking_id, movement_id, branch_id, driver_id,
          stars, comment)
       VALUES (?, ?, ?, ?, ?, ?, ?)',
      [(int)$locked['id'], $locked['booking_id'], $locked['movement_id'],
       (int)$locked['branch_id'], (int)$locked['driver_id'], $stars, $comment]);
    $ratingId = (int)db()->lastInsertId();
    q('UPDATE rating_links SET used_at = NOW() WHERE id = ?',
      [(int)$locked['id']]);
    $driver = getDriver((int)$locked['driver_id']);
    // Public submit has no staff user; the comment itself stays out of
    // the audit log. Low ratings are flagged for the owner alert.
    audit(null,
          'تقييم عميل بعد الرحلة — السائق ' . $driver['name'] . ' — '
              . $stars . ' من 5'
              . ($stars <= RATING_LOW_STARS ? ' — تقييم منخفض يحتاج متابعة المالك' : ''),
          'trip_rating', $ratingId,
          'branch_id:' . (int)$locked['branch_id']
              . ';stars:' . $stars
              . ';low:' . ($stars <= RATING_LOW_STARS ? '1' : '0') . ';');
    txCommit();
    out([
        'rated'           => true,
        'stars'           => $stars,
        'driverFirstName' => $facts['driverFirstName'],
        'tripDate'        => $facts['tripDate'],
        'branchName'      => $facts['branchName'],
    ]);
}


function actionMovementsCreate($user)
{
    requirePerm($user, 'movements.manage');
    $b = body();
    $shiftId  = vInt($b, ['shift_id', 'shiftId'], 'الوردية', true, 1);
    $carId    = vInt($b, ['car_id', 'carId'], 'السيارة', true, 1);
    $driverId = vInt($b, ['driver_id', 'driverId'], 'السائق', true, 1);

    txBegin();
    $shift = getShift($shiftId, true);
    requireShiftOperator($user, $shift);
    if ($shift['status'] !== 'open') { failConflict('الوردية مغلقة ولا تقبل حركات جديدة'); }

    $car = qOne('SELECT * FROM cars WHERE id = ? FOR UPDATE', [$carId]);
    if ($car === null) { failNotFound('السيارة غير موجودة'); }
    $driver = qOne('SELECT * FROM drivers WHERE id = ? FOR UPDATE', [$driverId]);
    if ($driver === null) { failNotFound('السائق غير موجود'); }

    // Cars serve all branches; drivers stay branch-bound.
    if ((int)$driver['branch_id'] !== (int)$shift['branch_id']) {
        failValidation('السائق لا يتبع فرع الوردية');
    }
    if ((int)$car['is_active'] !== 1) { failValidation('السيارة موقوفة'); }
    if ($car['base_status'] === 'maintenance') { failConflict('السيارة في الصيانة'); }
    if ((int)$driver['is_active'] !== 1) { failValidation('السائق موقوف'); }

    // Car/driver availability: only an OPEN movement blocks (a car
    // left at the customer — end_state 'outside' — is free to chain).
    $busyCar = qOne("SELECT id FROM movements WHERE car_id = ? AND status = 'open'", [$carId]);
    if ($busyCar !== null) { failConflict('السيارة لديها حركة مفتوحة بالفعل'); }
    $busyDriver = qOne("SELECT id FROM movements WHERE driver_id = ? AND status = 'open'", [$driverId]);
    if ($busyDriver !== null) { failConflict('السائق لديه حركة مفتوحة بالفعل'); }

    // Trip type: paid (normal), free (مجاني — beneficiary required,
    // price 0) or tourism (سياحة يومية — daily_value, price 0).
    $tripType = vEnum($b, ['trip_type', 'tripType'], 'نوع الطلب',
                      ['paid', 'free', 'tourism'], false, 'paid');
    $beneficiary = vStr($b, ['beneficiary'], 'المستفيد من الطلب المجاني',
                        false, 255, '');
    if ($tripType === 'free' && $beneficiary === '') {
        failValidation('الطلب المجاني يجب تسجيل المستفيد منه');
    }
    $dailyValue = vNum($b, ['daily_value', 'dailyValue'], 'القيمة اليومية',
                       false, 0, 100000000, null);
    if ($tripType !== 'tourism') { $dailyValue = null; }

    // Chained order: parent must be closed with end_state 'outside'
    // («إنهاء عند العميل») on the same car. km_out / from_place then
    // default to the parent's km_in / to_place.
    $parentId = vInt($b, ['parent_movement_id', 'parentMovementId'],
                     'الحركة السابقة', false, 1, null, null);
    $parent = null;
    if ($parentId === null) {
        // Car still out at the customer: this order chains from that
        // movement automatically (one open movement per car above
        // already blocks a second concurrent order).
        $pending = pendingChainParent($carId);
        if ($pending !== null) { $parentId = (int)$pending['id']; }
    }
    if ($parentId !== null) {
        $parent = qOne('SELECT * FROM movements WHERE id = ? FOR UPDATE', [$parentId]);
        if ($parent === null) { failNotFound('الحركة السابقة غير موجودة'); }
        if ($parent['status'] !== 'closed'
            || !isset($parent['end_state']) || $parent['end_state'] !== 'outside') {
            failValidation('الطلب المتسلسل يكون بعد حركة منتهية عند العميل فقط');
        }
        if ((int)$parent['car_id'] !== $carId) {
            failValidation('الطلب المتسلسل يجب أن يكون على نفس سيارة الحركة السابقة');
        }
        $existingChild = qOne(
            "SELECT id FROM movements WHERE parent_movement_id = ?
              AND status <> 'cancelled' LIMIT 1", [$parentId]);
        if ($existingChild !== null) {
            failConflict('الحركة السابقة اتعمل منها طلب متسلسل بالفعل (#'
                . (int)$existingChild['id'] . ')');
        }
    }

    $date = vNotFutureDate(
        vDate($b, ['move_date', 'date'], 'تاريخ الحركة', false, dstr($shift['shift_date'])),
        'تاريخ الحركة');
    $outTime = vTime($b, ['out_time', 'outTime'], 'وقت الخروج', false, date('H:i'));
    $kmOutDefault = $parent !== null && $parent['km_in'] !== null
        ? (float)$parent['km_in'] : (float)$car['odometer'];
    $kmOut = vNum($b, ['km_out', 'kmOut'], 'عداد الخروج', false, 0, 10000000, $kmOutDefault);
    if ($parent !== null && $parent['km_in'] !== null
        && $kmOut + 0.001 < (float)$parent['km_in']) {
        failValidation('عداد خروج الطلب المتسلسل (' . num0($kmOut)
            . ') لا يمكن أن يكون أقل من عداد دخول الحركة السابقة ('
            . num0($parent['km_in']) . ')');
    }
    $fromDefault = $parent !== null ? sstr($parent['to_place']) : '';
    $from = hasInp($b, ['from_place', 'from'])
        ? vStr($b, ['from_place', 'from'], 'من', false, 150, '') : $fromDefault;
    $to = vStr($b, ['to_place', 'to'], 'إلى', false, 150, '');
    $client = vStr($b, ['client_ref', 'client'], 'العميل / الغرفة', false, 150, '');
    $receipt = normDigitsStr(vStr($b, ['receipt_no', 'receipt'], 'رقم الإيصال', false, 50, ''));
    $notes = vStr($b, ['notes'], 'ملاحظات', false, 500, '');
    // Optional pricing fields may be supplied early; they are only finalised at close.
    $price = vNum($b, ['price'], 'السعر', false, 0, 100000000, 0);
    $currency = vEnum($b, ['currency'], 'العملة', ['EGP', 'USD', 'EUR'], false, 'EGP');
    $pay = normalizePayMethod(vEnum($b, ['pay_method', 'pay'], 'طريقة الدفع',
                 ['cash', 'visa', 'hotel', 'hotel_credit', 'casino', 'room'], false, 'cash'));
    $casino = vStr($b, ['casino_code', 'casino'], 'كود الكازينو', false, 20, '');
    $casino = $casino === '' ? null : strtoupper($casino);
    if ($tripType !== 'paid') {
        // Free/tourism: no price, no payment method, no commission.
        $price = 0;
        $currency = 'EGP';
        $pay = null;
        $casino = null;
    }
    $outAt = $date . ' ' . $outTime . ':00';
    $expectedReturn = parseExpectedReturn($b, $outAt);
    $estimatedKm = vNum($b, ['estimated_km', 'estimatedKm'],
                        'المسافة المتوقعة (كم)', false, 0, 100000, null);
    $estimatedMinutes = vInt($b, ['estimated_duration_minutes', 'estimatedDurationMinutes'],
                             'المدة المتوقعة (دقيقة)', false, 1, 10080, null);
    $branch = getBranch((int)$shift['branch_id']);
    if ($tripType === 'paid' && isset($branch['pay_rule'])
        && $branch['pay_rule'] === 'room') {
        // Room-charge branch: payment is forced to room/EGP from the
        // start, and again line-by-line at close/edit.
        $pay = 'room';
        $currency = 'EGP';
        $casino = null;
    }
    // Tourism duplicate (same car + date): allowed, but warned.
    $duplicateIds = $tripType === 'tourism'
        ? tourismDuplicateIds($carId, $date) : [];

    // Tourism daily may be recorded already finished: close_immediately
    // or an in_time/km_in in the request creates it closed (km_in
    // optional, defaults to km_out).
    $status = 'open';
    $inTime = null;
    $kmIn = null;
    $endState = null;
    $closedBy = null;
    if ($tripType === 'tourism'
        && (vBool($b, ['close_immediately', 'closeImmediately'], false)
            || hasInp($b, ['in_time', 'inTime', 'km_in', 'kmIn']))) {
        $status = 'closed';
        $inTime = vTime($b, ['in_time', 'inTime'], 'وقت الدخول', false, date('H:i'));
        $kmIn = vNum($b, ['km_in', 'kmIn'], 'عداد الدخول', false, 0, 10000000, $kmOut);
        if ($kmIn < $kmOut) {
            failValidation('عداد الدخول لا يمكن أن يكون أقل من عداد الخروج');
        }
        $endState = vEnum($b, ['end_state', 'endState'], 'نهاية الحركة',
                          ['returned', 'outside'], false, 'returned');
        $closedBy = (int)$user['id'];
    }

    // Odometer-gap smart alert: km_out must equal the car's last recorded
    // km_in. Skipped for a chained order starting exactly at the
    // parent's km_in (the car never came back).
    $gap = null;
    $gapReason = '';
    $chainedExact = $parent !== null && $parent['km_in'] !== null
        && round($kmOut, 1) === round((float)$parent['km_in'], 1);
    if (!$chainedExact) {
        $gap = odometerGap($carId, $kmOut);
        if ($gap !== null) {
            $gapReason = requireOdometerGapReason($b, $gap, $car);
        }
    }

    q("INSERT INTO movements
         (shift_id, car_id, driver_id, move_date, out_time, in_time, out_at,
          expected_return_at, km_out, km_in,
          from_place, to_place, price, estimated_km, estimated_duration_minutes,
          currency, pay_method, casino_code,
          client_ref, receipt_no, notes, status, commission_rate, commission_amount,
          trip_type, end_state, parent_movement_id, beneficiary, daily_value,
          created_by, closed_by)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
               ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?, ?)",
      [$shiftId, $carId, $driverId, $date, $outTime, $inTime, $outAt,
       $expectedReturn, $kmOut, $kmIn,
       $from, $to, $price, $estimatedKm, $estimatedMinutes,
       $currency, $pay, $casino,
       $client, $receipt === '' ? null : $receipt, $notes, $status,
       $tripType, $endState, $parentId,
       $beneficiary === '' ? null : $beneficiary, $dailyValue,
       (int)$user['id'], $closedBy]);
    $id = (int)db()->lastInsertId();
    if ($status === 'closed' && $kmIn !== null && $kmIn > (float)$car['odometer']) {
        q('UPDATE cars SET odometer = ? WHERE id = ?', [$kmIn, $carId]);
    }
    $alertId = null;
    if ($gap !== null) {
        $alertId = createOdometerAlert($user, $shift, $car, $id, $gap, $gapReason);
    }
    // Fake-trip detection at create: duplicate receipt only (price and
    // duration are finalised at close). Flag-only, never blocking.
    $tripFlagIds = detectTripFlags($user, $shift, $car, $driverId, $id, [
        'price' => $price, 'currency' => $currency, 'receipt' => $receipt,
        'kmOut' => $kmOut, 'kmIn' => $kmIn, 'outTime' => $outTime,
        'inTime' => $inTime, 'tripType' => $tripType,
    ], $status === 'closed');
    $typeLbl = $tripType === 'free' ? 'طلب مجاني'
        : ($tripType === 'tourism' ? 'سياحة يومية' : 'حركة');
    audit((int)$user['id'],
          ($status === 'closed' ? 'تسجيل ' : 'فتح ') . $typeLbl
              . ' — سيارة ' . $car['plate'] . ' — سائق ' . $driver['name']
              . ($to !== '' ? ' — إلى ' . $to : '')
              . ($tripType === 'free' ? ' — المستفيد: ' . $beneficiary : '')
              . ($parentId !== null ? ' — طلب متسلسل بعد حركة #' . $parentId : ''),
          'movement', $id,
          'shift_id:' . $shiftId . ';trip_type:' . $tripType . ';'
              . ($parentId !== null ? 'parent_movement_id:' . $parentId . ';' : ''));
    txCommit();
    $gapOut = null;
    if ($gap !== null) { $gapOut = odometerGapPayload($gap); }
    $tripFlagIdsOut = [];
    if (hasPerm($user, 'trip_flags.view')) {
        foreach ($tripFlagIds as $fid) { $tripFlagIdsOut[] = (string)$fid; }
    }
    $chain = chainInfoForMovement([
        'id' => $id, 'parent_movement_id' => $parentId,
    ]);
    out([
        'id' => (string)$id,
        'status' => $status,
        'tripType' => $tripType,
        'endState' => $endState,
        'endedOutside' => $endState === 'outside',
        'parentMovementId' => $parentId === null ? null : (string)$parentId,
        'chainRootId' => $chain['chainRootId'],
        'chainSeq' => $chain['chainSeq'],
        'isChained' => $chain['isChained'],
        'lastLocation' => $to !== '' ? $to : null,
        'duplicateWarning' => !empty($duplicateIds),
        'duplicateMovementIds' => $duplicateIds,
        'odometerAlertId' => $alertId === null ? null : (string)$alertId,
        'odometerGap' => $gapOut,
        'tripFlagIds' => $tripFlagIdsOut,
    ]);
}

function getMovementForOperator($user, $movementId)
{
    $movement = qOne('SELECT * FROM movements WHERE id = ? FOR UPDATE', [(int)$movementId]);
    if ($movement === null) { failNotFound('الحركة غير موجودة'); }
    $shift = getShift((int)$movement['shift_id']);
    requireShiftOperator($user, $shift);
    return [$movement, $shift];
}

function actionMovementsClose($user)
{
    requirePerm($user, 'movements.manage');
    $b = body();
    $id = vInt($b, ['id', 'movement_id', 'movementId'], 'الحركة', true, 1);

    txBegin();
    list($movement, $shift) = getMovementForOperator($user, $id);
    if ($movement['status'] !== 'open') { failConflict('الحركة ليست مفتوحة'); }
    // Future-date guard (before any write/transfer): a supplied
    // move_date and the movement's own stored date must not be ahead
    // of today (Africa/Cairo).
    if (hasInp($b, ['move_date', 'date'])) {
        vNotFutureDate(vDate($b, ['move_date', 'date'], 'تاريخ الحركة', false, null),
                       'تاريخ الحركة');
    }
    vNotFutureDate(dstr($movement['move_date']), 'تاريخ الحركة');
    // Carried movement whose shift already closed: the owner may close
    // it — first transferring it to the latest open shift of the
    // branch when one exists (cash then lands in that shift's
    // custody), otherwise closing it in the closed shift with audit.
    // A supervisor closes carried movements once they reach his open
    // shift (normal operator check above).
    $transferredFromShiftId = null;
    if ($shift['status'] !== 'open') {
        if (!isOwner($user)) {
            failConflict('الوردية مغلقة — الحركة هتترحّل للوردية التالية أو يقفلها المالك');
        }
        $openShift = qOne(
            "SELECT * FROM shifts WHERE branch_id = ? AND status = 'open'
             ORDER BY opened_at DESC, id DESC LIMIT 1 FOR UPDATE",
            [(int)$shift['branch_id']]);
        if ($openShift !== null && (int)$openShift['id'] !== (int)$shift['id']) {
            $transferredFromShiftId = (int)$shift['id'];
            q('UPDATE movements SET shift_id = ?, carried_from_shift_id = ? WHERE id = ?',
              [(int)$openShift['id'], $transferredFromShiftId, $id]);
            audit((int)$user['id'],
                  'ترحيل حركة مفتوحة عند الإغلاق — من وردية مغلقة رقم #'
                      . $transferredFromShiftId . ' إلى وردية مفتوحة رقم '
                      . (int)$openShift['serial'],
                  'movement', $id,
                  'shift_id:' . (int)$openShift['id']
                      . ';carried_from_shift_id:' . $transferredFromShiftId . ';');
            $shift = $openShift;
            $movement['shift_id'] = (int)$openShift['id'];
        }
    }
    $branch = getBranch((int)$shift['branch_id']);
    $car = getCar((int)$movement['car_id']);

    // Trip type may be set/changed at close (e.g. order turns free).
    $tripType = vEnum($b, ['trip_type', 'tripType'], 'نوع الطلب',
                      ['paid', 'free', 'tourism'], false, movementTripType($movement));
    $beneficiary = hasInp($b, ['beneficiary'])
        ? vStr($b, ['beneficiary'], 'المستفيد من الطلب المجاني', false, 255, '')
        : (isset($movement['beneficiary']) && $movement['beneficiary'] !== null
            ? sstr($movement['beneficiary']) : '');
    $beneficiary = trim($beneficiary);
    if ($tripType === 'free' && $beneficiary === '') {
        failValidation('الطلب المجاني يجب تسجيل المستفيد منه');
    }
    $dailyValue = hasInp($b, ['daily_value', 'dailyValue'])
        ? vNum($b, ['daily_value', 'dailyValue'], 'القيمة اليومية',
               false, 0, 100000000, null)
        : (isset($movement['daily_value']) && $movement['daily_value'] !== null
            ? (float)$movement['daily_value'] : null);
    if ($tripType !== 'tourism') { $dailyValue = null; }

    // End state: 'returned' (رجعت الفرع) or 'outside' («إنهاء عند
    // العميل» — car stays out, next order chains from here).
    $endState = vEnum($b, ['end_state', 'endState'], 'نهاية الحركة',
                      ['returned', 'outside'], false, 'returned');

    // km_in required except tourism (optional, defaults to km_out).
    if ($tripType === 'tourism') {
        $kmIn = vNum($b, ['km_in', 'kmIn'], 'عداد الدخول', false, 0, 10000000,
                     (float)$movement['km_out']);
    } else {
        $kmIn = vNum($b, ['km_in', 'kmIn'], 'عداد الدخول', true, 0, 10000000);
    }
    if ($tripType === 'paid' && $kmIn <= (float)$movement['km_out']) {
        failValidation('كيلومتر الدخول يجب أن يكون أكبر من كيلومتر الخروج (' . num0($movement['km_out']) . ') — رحلة من غير كيلومترات ما تتُغلقش');
    }
    if ($kmIn < (float)$movement['km_out']) {
        failValidation('عداد الدخول لا يمكن أن يكون أقل من عداد الخروج');
    }
    if (!empty($movement['parent_movement_id'])) {
        $chainParent = qOne('SELECT km_in FROM movements WHERE id = ?',
                            [(int)$movement['parent_movement_id']]);
        if ($chainParent !== null && $chainParent['km_in'] !== null
            && $kmIn + 0.001 < (float)$chainParent['km_in']) {
            failValidation('عداد دخول الطلب المتسلسل (' . num0($kmIn)
                . ') لا يمكن أن يكون أقل من عداد دخول الحركة السابقة ('
                . num0($chainParent['km_in']) . ')');
        }
    }
    $duplicateIds = $tripType === 'tourism'
        ? tourismDuplicateIds((int)$movement['car_id'],
                              dstr($movement['move_date']), $id) : [];
    if ($tripType === 'paid') {
        $price = vNum($b, ['price'], 'السعر', true, 0, 100000000);
        if ($price <= 0) { failValidation('السعر يجب أن يكون أكبر من صفر'); }
    } else {
        $price = 0;
    }
    $payFallback = sstr($movement['pay_method']) !== '' ? normalizePayMethod($movement['pay_method']) : 'cash';
    $pay = normalizePayMethod(vEnum($b, ['pay_method', 'pay'], 'طريقة الدفع',
                 ['cash', 'visa', 'hotel', 'hotel_credit', 'casino', 'room'], false, $payFallback));
    $currencyFallback = sstr($movement['currency']) !== '' ? $movement['currency'] : 'EGP';
    $currency = vEnum($b, ['currency'], 'العملة', ['EGP', 'USD', 'EUR'], false,
                      $currencyFallback);
    $casino = vStr($b, ['casino_code', 'casino'], 'كود الكازينو', false, 20,
                   sstr($movement['casino_code']));
    $casino = $casino === '' ? null : strtoupper($casino);
    $inTime = vTime($b, ['in_time', 'inTime'], 'وقت الدخول', false, date('H:i'));
    $from = hasInp($b, ['from_place', 'from'])
        ? vStr($b, ['from_place', 'from'], 'من', false, 150, '') : sstr($movement['from_place']);
    $to = hasInp($b, ['to_place', 'to'])
        ? vStr($b, ['to_place', 'to'], 'إلى', false, 150, '') : sstr($movement['to_place']);
    $client = hasInp($b, ['client_ref', 'client'])
        ? vStr($b, ['client_ref', 'client'], 'العميل / الغرفة', false, 150, '') : sstr($movement['client_ref']);
    $receipt = hasInp($b, ['receipt_no', 'receipt'])
        ? normDigitsStr(vStr($b, ['receipt_no', 'receipt'], 'رقم الإيصال', false, 50, '')) : sstr($movement['receipt_no']);
    $notes = hasInp($b, ['notes'])
        ? vStr($b, ['notes'], 'ملاحظات', false, 500, '') : sstr($movement['notes']);

    // Odometer-gap re-check at close (skipped for an exact chained
    // start, and when an alert already exists).
    $existingAlert = qOne('SELECT id FROM odometer_alerts WHERE movement_id = ?', [$id]);
    $gap = null;
    $gapReason = '';
    if ($existingAlert === null) {
        $chainedExact = false;
        if (!empty($movement['parent_movement_id'])) {
            $parent = qOne('SELECT km_in FROM movements WHERE id = ?',
                           [(int)$movement['parent_movement_id']]);
            $chainedExact = $parent !== null && $parent['km_in'] !== null
                && round((float)$movement['km_out'], 1) === round((float)$parent['km_in'], 1);
        }
        if (!$chainedExact) {
            $gap = odometerGap((int)$movement['car_id'], (float)$movement['km_out'], $id);
            if ($gap !== null) {
                $gapReason = requireOdometerGapReason($b, $gap, $car);
            }
        }
    }

    // Payments: split lines when sent, else the legacy single triple.
    // Free/tourism: no lines, no receivable, no commission.
    $settings = settingsValues();
    if ($tripType === 'paid') {
        $lines = parseMovementPayments($b, $price, $branch, $pay, $currency, $casino);
        $summary = movementPaymentsSummary($lines, $price, $settings);
        $pay = $summary['pay'];
        $currency = $summary['currency'];
        $casino = $summary['casino'];
        $rate = $summary['rate'];
        $commission = $summary['commission'];
    } else {
        $lines = [];
        $pay = null;
        $currency = 'EGP';
        $casino = null;
        $rate = 0;
        $commission = 0;
    }

    q("UPDATE movements SET status = 'closed', in_time = ?, km_in = ?, from_place = ?, to_place = ?,
          price = ?,
          currency = ?, pay_method = ?, casino_code = ?, client_ref = ?,
          receipt_no = ?, notes = ?, commission_rate = ?, commission_amount = ?,
          trip_type = ?, end_state = ?, beneficiary = ?, daily_value = ?,
          closed_by = ?
       WHERE id = ?",
      [$inTime, $kmIn, $from, $to, $price,
       $currency, $pay, $casino, $client,
       $receipt === '' ? null : $receipt, $notes, $rate, $commission,
       $tripType, $endState, $beneficiary === '' ? null : $beneficiary,
       $dailyValue, (int)$user['id'], $id]);

    storeMovementPaymentLines($id, $lines);

    if (!empty($movement['booking_id'])) {
        q("UPDATE bookings SET status = 'completed', updated_by = ?
           WHERE id = ? AND status = 'in_progress'",
          [(int)$user['id'], (int)$movement['booking_id']]);
    }

    if ($kmIn > (float)$car['odometer']) {
        q('UPDATE cars SET odometer = ? WHERE id = ?', [$kmIn, (int)$car['id']]);
    }

    $alertId = null;
    if ($existingAlert !== null) { $alertId = (int)$existingAlert['id']; }
    if ($gap !== null) {
        $alertId = createOdometerAlert($user, $shift, $car, $id, $gap, $gapReason);
    }

    // Fake-trip detection at close: all three rules on the final values.
    // Flag-only, never blocking the close.
    $tripFlagIds = detectTripFlags($user, $shift, $car,
        (int)$movement['driver_id'], $id, [
            'price' => $price, 'currency' => $currency, 'receipt' => $receipt,
            'kmOut' => (float)$movement['km_out'], 'kmIn' => $kmIn,
            'outTime' => sstr($movement['out_time']), 'inTime' => $inTime,
            'tripType' => $tripType,
        ], true);

    $receivableIds = createReceivablesForPaymentLines(
        $id, $branch, (int)$shift['branch_id'], $lines, $receipt, $to,
        dstr($movement['move_date']));

    $typeLbl = $tripType === 'free' ? 'طلب مجاني'
        : ($tripType === 'tourism' ? 'سياحة يومية' : 'حركة');
    audit((int)$user['id'],
          'إغلاق ' . $typeLbl . ' — سيارة ' . $car['plate'] . ' — '
              . num0($price) . ' ' . $currency
              . ($to !== '' ? ' — إلى ' . $to : '')
              . ($endState === 'outside' ? ' — إنهاء عند العميل' : '')
              . ($tripType === 'free' ? ' — المستفيد: ' . $beneficiary : '')
              . (count($lines) > 1 ? ' — دفع مقسم على ' . count($lines) . ' بنود' : '')
              . ($transferredFromShiftId !== null
                  ? ' — بعد ترحيلها من وردية مغلقة' : ''),
          'movement', $id,
          'shift_id:' . (int)$shift['id'] . ';trip_type:' . $tripType
              . ';end_state:' . $endState . ';'
              . (empty($movement['booking_id']) ? ''
                  : 'booking_id:' . (int)$movement['booking_id'] . ';'));
    txCommit();

    $tripFlagIdsOut = [];
    if (hasPerm($user, 'trip_flags.view')) {
        foreach ($tripFlagIds as $fid) { $tripFlagIdsOut[] = (string)$fid; }
    }
    $paymentsOut = [];
    foreach ($lines as $line) { $paymentsOut[] = shapePaymentLine($line); }
    $receivableIdsOut = [];
    foreach ($receivableIds as $rid) { $receivableIdsOut[] = (string)$rid; }
    $chain = chainInfoForMovement($movement);
    out([
        'id'               => (string)$id,
        'shiftId'          => (string)(int)$shift['id'],
        'tripType'         => $tripType,
        'endState'         => $endState,
        'endedOutside'     => $endState === 'outside',
        'parentMovementId' => isset($movement['parent_movement_id'])
            ? sid($movement['parent_movement_id']) : null,
        'chainRootId'      => $chain['chainRootId'],
        'chainSeq'         => $chain['chainSeq'],
        'isChained'        => $chain['isChained'],
        'lastLocation'     => $endState === 'outside' && $to !== ''
            ? $to : null,
        'carriedFromShiftId' => isset($movement['carried_from_shift_id'])
            ? sid($movement['carried_from_shift_id']) : null,
        'duplicateWarning' => !empty($duplicateIds),
        'duplicateMovementIds' => $duplicateIds,
        'price'            => num0($price),
        'pay'              => $pay,
        'currency'         => $currency,
        'payments'         => $paymentsOut,
        'commissionRate'   => num0($rate),
        'commissionAmount' => num0($commission),
        'receivableId'     => empty($receivableIds) ? null : (string)$receivableIds[0],
        'receivableIds'    => $receivableIdsOut,
        'odometerAlertId'  => $alertId === null ? null : (string)$alertId,
        'tripFlagIds'      => $tripFlagIdsOut,
    ]);
}

/** Edit the collection (price + payment lines) of a CLOSED paid
 *  movement. Supervisor: only in his own OPEN shift. Owner: anytime,
 *  including a closed shift — then custody is NOT rewritten; the cash
 *  delta is recorded as a custody note on the edit history.
 *  Receivables are re-synced from the new lines; if any receivable
 *  already has a payment recorded the edit is blocked. */
function actionMovementsEditCollection($user)
{
    requirePerm($user, 'movements.manage');
    $b = body();
    $id = vInt($b, ['id', 'movement_id', 'movementId'], 'الحركة', true, 1);
    $reason = vStr($b, ['reason'], 'سبب تعديل التحصيل', true, 500);
    $price = vNum($b, ['price'], 'السعر', true, 0, 100000000);
    if ($price <= 0) { failValidation('السعر يجب أن يكون أكبر من صفر'); }

    txBegin();
    $movement = qOne('SELECT * FROM movements WHERE id = ? FOR UPDATE', [$id]);
    if ($movement === null) { failNotFound('الحركة غير موجودة'); }
    $shift = getShift((int)$movement['shift_id'], true);
    if (!isOwner($user)) {
        if (!isSupervisor($user) || (int)$shift['supervisor_id'] !== (int)$user['id']) {
            failForbidden('تعديل التحصيل للمشرف صاحب الوردية أو المالك فقط');
        }
        if ($shift['status'] !== 'open') {
            failConflict('الوردية مغلقة — تعديل التحصيل بعد الإغلاق للمالك فقط');
        }
    }
    if ($movement['status'] !== 'closed') {
        failConflict('تعديل التحصيل يكون لحركة مقفلة فقط');
    }
    if (movementTripType($movement) !== 'paid') {
        failValidation('الطلبات المجانية والسياحة اليومية ليس لها تحصيل للتعديل');
    }
    $branch = getBranch((int)$shift['branch_id']);
    $car = getCar((int)$movement['car_id']);

    // Old snapshot (lines or legacy synthesis).
    $oldMap = paymentsByMovementIds([$id]);
    $oldLines = isset($oldMap[$id]) ? $oldMap[$id] : synthesizeLegacyPayments($movement);
    $oldSnapshot = [
        'price' => num0($movement['price']),
        'pay' => normalizePayMethod($movement['pay_method']),
        'currency' => sstr($movement['currency']),
        'casinoCode' => isset($movement['casino_code']) ? $movement['casino_code'] : null,
        'commissionRate' => isset($movement['commission_rate'])
            ? num($movement['commission_rate']) : null,
        'commissionAmount' => isset($movement['commission_amount'])
            ? num($movement['commission_amount']) : null,
        'payments' => $oldLines,
    ];

    $payFallback = normalizePayMethod(vEnum($b, ['pay_method', 'pay'], 'طريقة الدفع',
                         ['cash', 'visa', 'hotel', 'hotel_credit', 'casino', 'room'], false,
                         sstr($movement['pay_method']) !== ''
                             ? normalizePayMethod($movement['pay_method']) : 'cash'));
    $currencyFallback = vEnum($b, ['currency'], 'العملة',
                              ['EGP', 'USD', 'EUR'], false,
                              sstr($movement['currency']) !== ''
                                  ? $movement['currency'] : 'EGP');
    $casinoFallback = vStr($b, ['casino_code', 'casino'], 'كود الكازينو',
                           false, 20, sstr($movement['casino_code']));
    $casinoFallback = $casinoFallback === '' ? null : strtoupper($casinoFallback);
    $lines = parseMovementPayments($b, $price, $branch,
                                   $payFallback, $currencyFallback, $casinoFallback);
    $summary = movementPaymentsSummary($lines, $price, settingsValues());

    // Receivables sync: block when money was already collected.
    $existingRecv = qAll('SELECT * FROM receivables WHERE movement_id = ? FOR UPDATE', [$id]);
    foreach ($existingRecv as $recv) {
        $paid = (float)qVal(
            'SELECT COALESCE(SUM(amount),0) FROM receivable_payments WHERE receivable_id = ?',
            [(int)$recv['id']]);
        if ($paid > 0.005 || $recv['status'] === 'paid' || $recv['status'] === 'partial') {
            failConflict('لا يمكن تعديل التحصيل — يوجد مستحق على هذه الحركة اتحصّل منه '
                . num0($paid) . ' جنيه بالفعل (مستحق #' . (int)$recv['id'] . ')');
        }
    }
    foreach ($existingRecv as $recv) {
        q('DELETE FROM receivable_payments WHERE receivable_id = ?', [(int)$recv['id']]);
        q('DELETE FROM receivables WHERE id = ?', [(int)$recv['id']]);
    }

    q('UPDATE movements SET price = ?, currency = ?, pay_method = ?, casino_code = ?,
          commission_rate = ?, commission_amount = ?, collection_edited = 1
       WHERE id = ?',
      [$price, $summary['currency'], $summary['pay'], $summary['casino'],
       $summary['rate'], $summary['commission'], $id]);
    storeMovementPaymentLines($id, $lines);
    $receivableIds = createReceivablesForPaymentLines(
        $id, $branch, (int)$shift['branch_id'], $lines,
        sstr($movement['receipt_no']), sstr($movement['to_place']),
        dstr($movement['move_date']));

    $paymentsOut = [];
    foreach ($lines as $line) { $paymentsOut[] = shapePaymentLine($line); }
    $newSnapshot = [
        'price' => num0($price),
        'pay' => $summary['pay'],
        'currency' => $summary['currency'],
        'casinoCode' => $summary['casino'],
        'commissionRate' => num0($summary['rate']),
        'commissionAmount' => num0($summary['commission']),
        'payments' => $paymentsOut,
    ];

    // Closed shift: custody stays as handed over; record the delta.
    $custodyNote = null;
    if ($shift['status'] !== 'open') {
        $oldCash = cashByCurrencyFromLines($oldLines);
        $newCash = cashByCurrencyFromLines($lines);
        $parts = [];
        foreach (['EGP', 'USD', 'EUR'] as $cur) {
            $delta = round($newCash[$cur] - $oldCash[$cur], 2);
            if ($delta != 0.0) {
                $parts[] = $cur . ' ' . ($delta > 0 ? '+' : '') . num0($delta);
            }
        }
        $custodyNote = 'تعديل بعد إغلاق الوردية — فرق عهدة: '
            . (empty($parts) ? '0' : implode('، ', $parts));
    }

    q('INSERT INTO movement_collection_edits
         (movement_id, edited_by, reason, old_json, new_json, custody_note)
       VALUES (?, ?, ?, ?, ?, ?)',
      [$id, (int)$user['id'], $reason,
       json_encode($oldSnapshot, JSON_UNESCAPED_UNICODE),
       json_encode($newSnapshot, JSON_UNESCAPED_UNICODE),
       $custodyNote]);
    $editId = (int)db()->lastInsertId();

    // Every collection edit raises an owner-only alert (alerts table,
    // type collection_edit) with the old/new snapshots, whoever made
    // the edit; supervisors never see this feed in bootstrap.
    $ownerAlertId = createOwnerAlert(
        'collection_edit', 'normal',
        'تعديل تحصيل — سيارة ' . $car['plate'],
        'اتعدّل تحصيل حركة سيارة ' . $car['plate'] . ' (' . $branch['name']
            . ') — السعر من ' . num0($movement['price']) . ' إلى '
            . num0($price) . ' — السبب: ' . $reason
            . ($custodyNote !== null ? ' — ' . $custodyNote : ''),
        $id, (int)$shift['branch_id'], (int)$shift['id'],
        (int)$user['id'],
        ['editId' => (string)$editId, 'reason' => $reason,
         'old' => $oldSnapshot, 'new' => $newSnapshot,
         'custodyNote' => $custodyNote]);

    audit((int)$user['id'],
          'تعديل تحصيل حركة — سيارة ' . $car['plate']
              . ' — السعر من ' . num0($movement['price'])
              . ' إلى ' . num0($price)
              . ' — السبب: ' . $reason
              . ($custodyNote !== null ? ' — ' . $custodyNote : ''),
          'movement', $id,
          'shift_id:' . (int)$shift['id'] . ';collection_edit_id:' . $editId . ';');
    txCommit();

    $receivableIdsOut = [];
    foreach ($receivableIds as $rid) { $receivableIdsOut[] = (string)$rid; }
    $editCount = (int)qVal(
        'SELECT COUNT(*) FROM movement_collection_edits WHERE movement_id = ?',
        [$id]);
    out([
        'id'               => (string)$id,
        'editId'           => (string)$editId,
        'alertId'          => $ownerAlertId === null
            ? null : (string)$ownerAlertId,
        'editCount'        => $editCount,
        'price'            => num0($price),
        'pay'              => $summary['pay'],
        'currency'         => $summary['currency'],
        'payments'         => $paymentsOut,
        'commissionRate'   => num0($summary['rate']),
        'commissionAmount' => num0($summary['commission']),
        'collectionEdited' => true,
        'custodyNote'      => $custodyNote,
        'receivableIds'    => $receivableIdsOut,
    ]);
}


/** Correct km_in on a closed movement (reason + audit + owner alert). */
function actionMovementsCorrectKm($user)
{
    requirePerm($user, 'movements.manage');
    $b = body();
    $id = vInt($b, ['id', 'movement_id', 'movementId'], 'الحركة', true, 1);
    txBegin();
    list($movement, $shift) = getMovementForOperator($user, $id);
    if ($movement['status'] !== 'closed') { failConflict('تصحيح العداد للحركة المقفلة فقط'); }
    if ($shift['status'] !== 'open' && !isOwner($user)) {
        failForbidden('تصحيح عداد حركة في وردية مقفلة للمالك فقط');
    }
    $kmIn = vNum($b, ['km_in', 'kmIn'], 'كيلومتر الدخول الصحيح', true, 0, 10000000);
    $reason = trim(vStr($b, ['reason'], 'سبب التصحيح', true, 255, ''));
    if ($reason === '') { failValidation('سبب تصحيح العداد إجباري'); }
    $type = movementTripType($movement);
    if ($type === 'paid' && $kmIn <= (float)$movement['km_out']) {
        failValidation('كيلومتر الدخول يجب أن يكون أكبر من كيلومتر الخروج (' . num0($movement['km_out']) . ')');
    }
    if ($kmIn < (float)$movement['km_out']) {
        failValidation('عداد الدخول لا يمكن أن يكون أقل من عداد الخروج');
    }
    $old = $movement['km_in'] === null ? null : (float)$movement['km_in'];
    q('UPDATE movements SET km_in = ? WHERE id = ?', [$kmIn, $id]);
    $car = getCar((int)$movement['car_id']);
    $latest = qOne("SELECT MAX(km_in) AS mx FROM movements WHERE car_id = ? AND status = 'closed' AND km_in IS NOT NULL", [(int)$movement['car_id']]);
    if ($latest !== null && $latest['mx'] !== null) {
        q('UPDATE cars SET odometer = ? WHERE id = ?', [(float)$latest['mx'], (int)$movement['car_id']]);
    }
    audit((int)$user['id'],
          'تصحيح كيلومتر الدخول — سيارة ' . $car['plate'] . ' — من '
              . ($old === null ? '—' : num0($old)) . ' إلى ' . num0($kmIn)
              . ' — السبب: ' . $reason,
          'movement', $id, 'shift_id:' . (int)$shift['id'] . ';km_correction:1;');
    if (function_exists('createOwnerAlert')) {
        try { createOwnerAlert('km_correction', 'warning', 'تصحيح عداد حركة', 'سيارة ' . $car['plate'] . ' — السبب: ' . $reason, $id, (int)$shift['branch_id'], (int)$shift['id'], (int)$user['id']); } catch (Throwable $e) {}
    }
    txCommit();
    out(['id' => (string)$id, 'kmIn' => num0($kmIn), 'kmTrip' => num0($kmIn - (float)$movement['km_out'])]);
}

function actionMovementsCancel($user)
{
    requirePerm($user, 'movements.manage');
    $b = body();
    $id = vInt($b, ['id', 'movement_id', 'movementId'], 'الحركة', true, 1);
    $reason = vStr($b, ['cancel_reason', 'cancelReason', 'reason'], 'سبب الإلغاء', true, 255);
    txBegin();
    list($movement, $shift) = getMovementForOperator($user, $id);
    if ($movement['status'] !== 'open') {
        failConflict('لا يمكن إلغاء حركة ليست مفتوحة');
    }
    if ($shift['status'] !== 'open' && !isOwner($user)) {
        failConflict('الوردية مغلقة — إلغاء الحركة المرحّلة للمالك أو لمشرف الوردية التالية');
    }
    $car = getCar((int)$movement['car_id']);
    q("UPDATE movements SET status = 'cancelled', cancel_reason = ?, closed_by = ?,
          booking_id = NULL WHERE id = ?",
      [$reason, (int)$user['id'], $id]);
    if (!empty($movement['booking_id'])) {
        q("UPDATE bookings SET status = 'assigned', updated_by = ?
           WHERE id = ? AND status = 'in_progress'",
          [(int)$user['id'], (int)$movement['booking_id']]);
    }
    audit((int)$user['id'],
          'إلغاء حركة — سيارة ' . $car['plate'] . ' — السبب: ' . $reason
              . (empty($movement['booking_id']) ? ''
                  : ' — ورجع الحجز لحالة «تم التعيين»'),
          'movement', $id,
          'shift_id:' . (int)$shift['id'] . ';'
              . (empty($movement['booking_id']) ? ''
                  : 'booking_id:' . (int)$movement['booking_id'] . ';'));
    txCommit();
    out(['id' => (string)$id]);
}

/* ------------------------------------------------------------------ expenses / commission */

/** Owner any time; the shift supervisor only while the shift is open. */
function requireExpenseOperator($user, $shift)
{
    if (isOwner($user)) { return; }
    if (isSupervisor($user) && (int)$shift['supervisor_id'] === (int)$user['id']) {
        if ($shift['status'] !== 'open') {
            failConflict('الوردية مغلقة ولا يمكن تعديل مصروفاتها أو عمولاتها');
        }
        return;
    }
    failForbidden('هذه الوردية ليست ورديتك');
}

function expenseKeyIds($b)
{
    return [
        vInt($b, ['shift_id', 'shiftId'], 'الوردية', true, 1),
        vInt($b, ['car_id', 'carId'], 'السيارة', true, 1),
        vInt($b, ['driver_id', 'driverId'], 'السائق', true, 1),
    ];
}

function validateCarDriverInShiftBranch($shift, $carId, $driverId)
{
    $car = getCar($carId);
    $driver = getDriver($driverId);
    // Cars serve all branches; drivers stay branch-bound.
    if ((int)$driver['branch_id'] !== (int)$shift['branch_id']) {
        failValidation('السائق لا يتبع فرع الوردية');
    }
    return [$car, $driver];
}

function actionExpensesSave($user)
{
    requirePerm($user, 'movements.manage');
    $b = body();
    list($shiftId, $carId, $driverId) = expenseKeyIds($b);
    $tolls   = vNum($b, ['tolls'], 'رسوم الطرق', false, 0, 1000000, 0);
    $parking = vNum($b, ['parking'], 'الانتظار', false, 0, 1000000, 0);
    $fuel    = vNum($b, ['fuel'], 'الوقود', false, 0, 1000000, 0);
    $other   = vNum($b, ['other'], 'مصروفات أخرى', false, 0, 1000000, 0);

    txBegin();
    $shift = getShift($shiftId, true);
    requireExpenseOperator($user, $shift);
    list($car, $driver) = validateCarDriverInShiftBranch($shift, $carId, $driverId);

    $existing = qOne('SELECT id FROM shift_expenses WHERE shift_id = ? AND car_id = ? AND driver_id = ?',
                     [$shiftId, $carId, $driverId]);
    if ($existing !== null) {
        q('UPDATE shift_expenses SET tolls = ?, parking = ?, fuel = ?, other = ?, updated_by = ? WHERE id = ?',
          [$tolls, $parking, $fuel, $other, (int)$user['id'], (int)$existing['id']]);
    } else {
        q('INSERT INTO shift_expenses (shift_id, car_id, driver_id, tolls, parking, fuel, other, updated_by)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
          [$shiftId, $carId, $driverId, $tolls, $parking, $fuel, $other, (int)$user['id']]);
    }
    audit((int)$user['id'],
          'حفظ مصروفات وردية رقم ' . (int)$shift['serial'] . ' — سيارة ' . $car['plate']
              . ' — سائق ' . $driver['name'] . ' — الإجمالي ' . num0($tolls + $parking + $fuel + $other) . ' جنيه',
          'shift_expense', $shiftId, 'shift_id:' . $shiftId . ';');
    txCommit();
    out(['shiftId' => (string)$shiftId, 'carId' => (string)$carId, 'driverId' => (string)$driverId]);
}

function actionCommissionAdjust($user)
{
    requirePerm($user, 'movements.manage');
    $b = body();
    list($shiftId, $carId, $driverId) = expenseKeyIds($b);
    $amount = vNum($b, ['amount', 'value'], 'قيمة تعديل العمولة', true, -1000000, 1000000);
    $reason = vStr($b, ['reason'], 'سبب التعديل', true, 255);

    txBegin();
    $shift = getShift($shiftId, true);
    requireExpenseOperator($user, $shift);
    list($car, $driver) = validateCarDriverInShiftBranch($shift, $carId, $driverId);

    $existing = qOne('SELECT id FROM commission_adjustments WHERE shift_id = ? AND car_id = ? AND driver_id = ?',
                     [$shiftId, $carId, $driverId]);
    if ($existing !== null) {
        q('UPDATE commission_adjustments SET amount = ?, reason = ?, adjusted_by = ? WHERE id = ?',
          [$amount, $reason, (int)$user['id'], (int)$existing['id']]);
    } else {
        q('INSERT INTO commission_adjustments (shift_id, car_id, driver_id, amount, reason, adjusted_by)
           VALUES (?, ?, ?, ?, ?, ?)',
          [$shiftId, $carId, $driverId, $amount, $reason, (int)$user['id']]);
    }
    audit((int)$user['id'],
          'تعديل عمولة وردية رقم ' . (int)$shift['serial'] . ' — سائق ' . $driver['name']
              . ' — القيمة ' . num0($amount) . ' — السبب: ' . $reason,
          'commission_adjustment', $shiftId, 'shift_id:' . $shiftId . ';');
    txCommit();
    out(['shiftId' => (string)$shiftId, 'carId' => (string)$carId, 'driverId' => (string)$driverId]);
}

function actionCommissionReset($user)
{
    requirePerm($user, 'movements.manage');
    $b = body();
    list($shiftId, $carId, $driverId) = expenseKeyIds($b);
    txBegin();
    $shift = getShift($shiftId, true);
    requireExpenseOperator($user, $shift);
    list($car, $driver) = validateCarDriverInShiftBranch($shift, $carId, $driverId);
    q('DELETE FROM commission_adjustments WHERE shift_id = ? AND car_id = ? AND driver_id = ?',
      [$shiftId, $carId, $driverId]);
    audit((int)$user['id'],
          'إلغاء تعديل عمولة وردية رقم ' . (int)$shift['serial'] . ' — سائق ' . $driver['name'],
          'commission_adjustment', $shiftId, 'shift_id:' . $shiftId . ';');
    txCommit();
    out(['shiftId' => (string)$shiftId, 'carId' => (string)$carId, 'driverId' => (string)$driverId]);
}

/* ------------------------------------------------------------------ safe withdrawals (owner only) */

function actionSafeWithdraw($user)
{
    requireOwner($user);
    requirePerm($user, 'safe.withdraw');
    $b = body();
    $shiftId = vInt($b, ['shift_id', 'shiftId'], 'الوردية', true, 1);
    $currency = vEnum($b, ['currency'], 'العملة', ['EGP', 'USD', 'EUR'], false, 'EGP');
    $amount = vNum($b, ['amount'], 'المبلغ', true, 0, 100000000);
    if ($amount <= 0) { failValidation('المبلغ يجب أن يكون أكبر من صفر'); }
    $note = vStr($b, ['note'], 'ملاحظة', false, 255, '');

    txBegin();
    $shift = getShift($shiftId, true);
    // Withdrawals come out of custody still held by an open shift (see header note).
    if ($shift['status'] !== 'open') {
        failConflict('لا يمكن السحب من وردية مغلقة؛ العهدة سُلّمت بالفعل');
    }
    $branch = getBranch((int)$shift['branch_id']);
    $expected = expectedCustody($shift);
    $available = $expected[$currency];
    if ($amount > $available + 0.005) {
        failValidation('المبلغ أكبر من العهدة الحالية في الوردية (' . num0($available) . ' ' . $currency . ')');
    }
    q('INSERT INTO safe_withdrawals (shift_id, branch_id, currency, amount, note, withdrawn_by)
       VALUES (?, ?, ?, ?, ?, ?)',
      [$shiftId, (int)$shift['branch_id'], $currency, $amount, $note, (int)$user['id']]);
    $id = (int)db()->lastInsertId();
    audit((int)$user['id'],
          'سحب من الخزنة ' . num0($amount) . ' ' . $currency . ' — فرع ' . $branch['name']
              . ' — وردية رقم ' . (int)$shift['serial'],
          'safe_withdrawal', $id, 'branch:' . $branch['name'] . ';');
    txCommit();
    out([
        'id'        => (string)$id,
        'remaining' => num0(round($available - $amount, 2)),
        'currency'  => $currency,
    ]);
}

/* ------------------------------------------------------------------ receivables / settlements / maintenance / settings */

/** Feature 10: hotel/casino receivables reconciliation.
 *  Attribution: a casino receivable belongs to the casino branch whose
 *  code matches the movement casino_code; room/hotel receivables belong
 *  to their hotel branch (receivables.branch_id). A casino code with no
 *  matching branch row falls back to the origin branch so nothing is
 *  silently dropped. Monthly statement for one branch:
 *    opening = charges before the month - payments before the month
 *    closing = opening + charges in month - payments in month
 *  Charge lines carry date / receipt / room / client / amount; payment
 *  lines carry date / amount / note / recorded-by. Aging buckets are
 *  the unpaid remainder as of the period end, by receivable age in
 *  days: current (age <= 0), 1-30, 31-60, over 60. Alerts compare the
 *  CURRENT unpaid balance with the owner-set per-branch threshold
 *  (branches.receivables_alert_threshold_egp) and the oldest unpaid
 *  age with settings receivables_aging_alert_days; both default to
 *  0 = alert off until the owner sets real values. Generation is
 *  recorded in receivable_statements with a totals/aging snapshot and
 *  the full detail in snapshot_text, so reprints are consistent.
 *  RBAC: receivables.view reads, receivables.manage generates and
 *  marks sent, supervisors are branch-scoped, maintenance is denied
 *  financials even if a permission was granted to the account. */
function requireReceivablesFinancial($user, $perm)
{
    requirePerm($user, $perm);
    if (isMaintenance($user)) {
        failForbidden('البيانات المالية والمستحقات لا تظهر لدور مسؤول الصيانة');
    }
}

function recvPartyTypeLbl($type)
{
    $map = ['room' => 'إضافة على الغرفة', 'hotel' => 'إضافة على الغرفة',
            'hotel_credit' => 'إضافة على الغرفة',
            'casino' => 'ائتمان كازينو'];
    if (isset($map[$type])) { return $map[$type]; }
    return (string)$type;
}

/** Validate a YYYY-MM month (default: current) -> [from, to, month]. */
function recvStatementPeriod($month)
{
    if ($month === '') { $month = date('Y-m'); }
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        failValidation('الشهر غير صالح — الصيغة المطلوبة YYYY-MM');
    }
    $first = DateTime::createFromFormat('Y-m-d', $month . '-01');
    if ($first === false) {
        failValidation('الشهر غير صالح — الصيغة المطلوبة YYYY-MM');
    }
    return [$first->format('Y-m-d'), $first->format('Y-m-t'), $month];
}

function recvStatementShareText($detail, $generatedId)
{
    $branchName = $detail['branch']['name'];
    $lines = [];
    $lines[] = 'كشف حساب مستحقات — Travitell Egypt';
    $lines[] = 'الجهة: ' . $branchName;
    $lines[] = 'الفترة: من ' . $detail['from'] . ' إلى ' . $detail['to'];
    if ($generatedId !== null && $generatedId !== '') {
        $lines[] = 'رقم الكشف: ' . $generatedId;
    }
    $lines[] = 'الرصيد الافتتاحي: ' . num0($detail['openingBalance']) . ' ج.م';
    $lines[] = 'إجمالي حركات المستحقات في الفترة: '
        . num0($detail['chargesTotal']) . ' ج.م ('
        . (int)$detail['chargesCount'] . ' حركة)';
    $lines[] = 'إجمالي السدادات المستلمة في الفترة: '
        . num0($detail['paymentsTotal']) . ' ج.م ('
        . (int)$detail['paymentsCount'] . ' سداد)';
    $lines[] = 'الرصيد الختامي المستحق: '
        . num0($detail['closingBalance']) . ' ج.م';
    $lines[] = 'برجاء مراجعة الكشف وتأكيد الرصيد أو إرسال أي ملاحظات. شكراً لتعاونكم.';
    return implode("\n", $lines);
}

/** Server aggregation for one branch + month. $branch is a branches row. */
function computeReceivablesStatement($branch, $from, $to, $month)
{
    $branchId = (int)$branch['id'];
    $attribJoin = ' JOIN movements m ON m.id = r.movement_id'
        . ' LEFT JOIN branches cb ON r.party_type = \'casino\''
        . ' AND cb.type = \'casino\' AND cb.code = ' . recvCasinoExpr();
    $attribWhere = ' WHERE COALESCE(cb.id, r.branch_id) = ?'
        . paidTripClause('m'); // free/tourism never carry a receivable

    $chargeRows = qAll(
        'SELECT r.*, m.receipt_no, m.client_ref, ' . recvCasinoExpr() . ' AS casino_code,'
        . ' m.from_place, m.to_place, ob.name AS origin_branch_name,'
        . ' bk.room_no AS booking_room_no, bk.client_name AS booking_client_name'
        . ' FROM receivables r' . $attribJoin
        . ' LEFT JOIN branches ob ON ob.id = r.branch_id'
        . ' LEFT JOIN bookings bk ON bk.id = m.booking_id'
        . $attribWhere . ' AND r.receivable_date <= ?'
        . ' ORDER BY r.receivable_date, r.id',
        [$branchId, $to]);
    $paymentRows = qAll(
        'SELECT rp.*, r.party, r.party_type, r.label, m.receipt_no,'
        . ' u.name AS by_name'
        . ' FROM receivable_payments rp'
        . ' JOIN receivables r ON r.id = rp.receivable_id'
        . $attribJoin
        . ' LEFT JOIN users u ON u.id = rp.received_by'
        . $attribWhere . ' AND rp.payment_date <= ?'
        . ' ORDER BY rp.payment_date, rp.id',
        [$branchId, $to]);

    $paidByRecv = [];
    $opening = 0.0;
    $chargesTotal = 0.0;
    $paymentsTotal = 0.0;
    $charges = [];
    $payments = [];
    foreach ($paymentRows as $p) {
        $rid = (int)$p['receivable_id'];
        if (!isset($paidByRecv[$rid])) { $paidByRecv[$rid] = 0.0; }
        $paidByRecv[$rid] += (float)$p['amount'];
        if ($p['payment_date'] < $from) {
            $opening -= (float)$p['amount'];
        } else {
            $paymentsTotal += (float)$p['amount'];
            $payments[] = [
                'id' => sid($p['id']),
                'receivableId' => sid($p['receivable_id']),
                'date' => dstr($p['payment_date']),
                'amount' => num0($p['amount']),
                'party' => sstr($p['party']),
                'partyType' => normalizePayMethod($p['party_type']),
                'partyTypeLbl' => recvPartyTypeLbl($p['party_type']),
                'receipt' => sstr($p['receipt_no']),
                'label' => sstr($p['label']),
                'by' => sstr($p['by_name']),
                'note' => sstr($p['note']),
            ];
        }
    }
    $aging = [
        'current' => ['amount' => 0.0, 'count' => 0],
        'd1_30' => ['amount' => 0.0, 'count' => 0],
        'd31_60' => ['amount' => 0.0, 'count' => 0],
        'over60' => ['amount' => 0.0, 'count' => 0],
    ];
    $periodEndTs = strtotime($to);
    foreach ($chargeRows as $r) {
        $amount = (float)$r['amount'];
        if ($r['receivable_date'] < $from) {
            $opening += $amount;
        } else {
            $chargesTotal += $amount;
            $client = sstr($r['client_ref']);
            if ($client === '') { $client = sstr($r['booking_client_name']); }
            $charges[] = [
                'id' => sid($r['id']),
                'movementId' => sid($r['movement_id']),
                'date' => dstr($r['receivable_date']),
                'receipt' => sstr($r['receipt_no']),
                'room' => sstr($r['booking_room_no']),
                'client' => $client,
                'party' => sstr($r['party']),
                'partyType' => normalizePayMethod($r['party_type']),
                'partyTypeLbl' => recvPartyTypeLbl($r['party_type']),
                'casinoCode' => sstr($r['casino_code']),
                'originBranchName' => sstr($r['origin_branch_name']),
                'fromPlace' => sstr($r['from_place']),
                'toPlace' => sstr($r['to_place']),
                'label' => sstr($r['label']),
                'amount' => num0($amount),
            ];
        }
        $paid = 0.0;
        if (isset($paidByRecv[(int)$r['id']])) {
            $paid = $paidByRecv[(int)$r['id']];
        }
        $remaining = round($amount - $paid, 2);
        if ($remaining > 0.005) {
            $ageDays = (int)floor(($periodEndTs - strtotime($r['receivable_date'])) / 86400);
            if ($ageDays <= 0) { $bucket = 'current'; }
            elseif ($ageDays <= 30) { $bucket = 'd1_30'; }
            elseif ($ageDays <= 60) { $bucket = 'd31_60'; }
            else { $bucket = 'over60'; }
            $aging[$bucket]['amount'] += $remaining;
            $aging[$bucket]['count']++;
        }
    }
    $opening = round($opening, 2);
    $chargesTotal = round($chargesTotal, 2);
    $paymentsTotal = round($paymentsTotal, 2);
    $closing = round($opening + $chargesTotal - $paymentsTotal, 2);
    $agingOut = ['asOf' => $to];
    $agingTotal = 0.0;
    foreach (['current', 'd1_30', 'd31_60', 'over60'] as $bucket) {
        $agingOut[$bucket] = [
            'amount' => num0(round($aging[$bucket]['amount'], 2)),
            'count' => (int)$aging[$bucket]['count'],
        ];
        $agingTotal += $aging[$bucket]['amount'];
    }
    $agingOut['totalUnpaid'] = num0(round($agingTotal, 2));

    /* Current position (all dates) for the threshold / aging alerts. */
    $currentRows = qAll(
        'SELECT r.receivable_date, r.amount,'
        . ' COALESCE(SUM(rp.amount), 0) AS paid_total'
        . ' FROM receivables r' . $attribJoin
        . ' LEFT JOIN receivable_payments rp ON rp.receivable_id = r.id'
        . $attribWhere
        . ' GROUP BY r.id, r.receivable_date, r.amount'
        . ' ORDER BY r.receivable_date, r.id',
        [$branchId]);
    $currentBalance = 0.0;
    $oldestUnpaidDate = null;
    foreach ($currentRows as $r) {
        $remaining = round((float)$r['amount'] - (float)$r['paid_total'], 2);
        if ($remaining > 0.005) {
            $currentBalance += $remaining;
            if ($oldestUnpaidDate === null) {
                $oldestUnpaidDate = dstr($r['receivable_date']);
            }
        }
    }
    $currentBalance = round($currentBalance, 2);
    $oldestAgeDays = null;
    if ($oldestUnpaidDate !== null) {
        $oldestAgeDays = (int)floor((strtotime(date('Y-m-d'))
            - strtotime($oldestUnpaidDate)) / 86400);
    }
    $settings = settingsValues();
    $threshold = 0.0;
    if (isset($branch['receivables_alert_threshold_egp'])) {
        $threshold = (float)$branch['receivables_alert_threshold_egp'];
    }
    $agingAlertDays = (int)$settings['receivables_aging_alert_days'];

    $detail = [
        'branch' => [
            'id' => sid($branch['id']),
            'name' => (string)$branch['name'],
            'type' => sstr($branch['type']),
            'code' => sstr($branch['code']),
        ],
        'month' => $month,
        'from' => $from,
        'to' => $to,
        'openingBalance' => num0($opening),
        'chargesTotal' => num0($chargesTotal),
        'paymentsTotal' => num0($paymentsTotal),
        'closingBalance' => num0($closing),
        'chargesCount' => count($charges),
        'paymentsCount' => count($payments),
        'charges' => $charges,
        'payments' => $payments,
        'aging' => $agingOut,
        'alerts' => [
            'threshold' => num0($threshold),
            'currentBalance' => num0($currentBalance),
            'balanceExceeded' => $threshold > 0 && $currentBalance > $threshold,
            'agingAlertDays' => $agingAlertDays,
            'oldestUnpaidDate' => $oldestUnpaidDate,
            'oldestAgeDays' => $oldestAgeDays,
            'agingExceeded' => $agingAlertDays > 0
                && $oldestAgeDays !== null && $oldestAgeDays > $agingAlertDays,
        ],
        'hasData' => !empty($charges) || !empty($payments)
            || abs($opening) > 0.005,
    ];
    $detail['shareText'] = recvStatementShareText($detail, null);
    return $detail;
}

function shapeReceivableStatementRow($r)
{
    return [
        'id' => sid($r['id']),
        'branchId' => sid($r['branch_id']),
        'branchName' => sstr($r['branch_name']),
        'branchType' => sstr($r['branch_type']),
        'branchCode' => sstr($r['branch_code']),
        'month' => substr((string)$r['period_start'], 0, 7),
        'from' => dstr($r['period_start']),
        'to' => dstr($r['period_end']),
        'openingBalance' => num0($r['opening_balance']),
        'chargesTotal' => num0($r['charges_total']),
        'paymentsTotal' => num0($r['payments_total']),
        'closingBalance' => num0($r['closing_balance']),
        'chargesCount' => (int)$r['charges_count'],
        'paymentsCount' => (int)$r['payments_count'],
        'agingCurrent' => num0($r['aging_current']),
        'aging1_30' => num0($r['aging_1_30']),
        'aging31_60' => num0($r['aging_31_60']),
        'agingOver60' => num0($r['aging_over_60']),
        'generatedBy' => sstr($r['generated_by_name']),
        'generatedAt' => sstr($r['generated_at']),
        'sentAt' => $r['sent_at'] === null ? null : (string)$r['sent_at'],
        'sentBy' => sstr($r['sent_by_name']),
        'sentChannel' => $r['sent_channel'] === null
            ? null : (string)$r['sent_channel'],
        'sentNote' => sstr($r['sent_note']),
    ];
}

function receivableStatementSelectSql()
{
    return 'SELECT rs.*, b.name AS branch_name, b.type AS branch_type,'
        . ' b.code AS branch_code, gu.name AS generated_by_name,'
        . ' su.name AS sent_by_name'
        . ' FROM receivable_statements rs'
        . ' JOIN branches b ON b.id = rs.branch_id'
        . ' LEFT JOIN users gu ON gu.id = rs.generated_by'
        . ' LEFT JOIN users su ON su.id = rs.sent_by';
}

function actionReceivablesStatement($user)
{
    requireReceivablesFinancial($user, 'receivables.view');
    $statementId = vInt($_GET, ['statement_id', 'statementId'],
        'الكشف', false, 1);
    if ($statementId !== null) {
        $row = qOne(receivableStatementSelectSql() . ' WHERE rs.id = ?',
            [$statementId]);
        if ($row === null) { failNotFound('الكشف المطلوب غير موجود'); }
        requireBranchAccess($user, (int)$row['branch_id']);
        $detail = null;
        if ($row['snapshot_text'] !== null && $row['snapshot_text'] !== '') {
            $decoded = json_decode((string)$row['snapshot_text'], true);
            if (is_array($decoded)) { $detail = $decoded; }
        }
        if ($detail === null) {
            /* No stored snapshot: recompute honestly and say so. */
            $branch = getBranch((int)$row['branch_id']);
            $detail = computeReceivablesStatement($branch,
                dstr($row['period_start']), dstr($row['period_end']),
                substr((string)$row['period_start'], 0, 7));
            $detail['snapshotMissing'] = true;
        }
        $detail['shareText'] = recvStatementShareText($detail, $row['id']);
        out([
            'statement' => $detail,
            'generated' => shapeReceivableStatementRow($row),
            'generatedList' => [],
            'isSnapshot' => true,
        ]);
    }
    $branchId = vInt($_GET, ['branch_id', 'branchId'], 'الفرع', true, 1);
    $month = vStr($_GET, ['month'], 'الشهر', false, 7, '');
    requireBranchAccess($user, $branchId);
    $branch = getBranch($branchId);
    list($from, $to, $month) = recvStatementPeriod($month);
    $detail = computeReceivablesStatement($branch, $from, $to, $month);
    $generatedList = [];
    foreach (qAll(receivableStatementSelectSql()
        . ' WHERE rs.branch_id = ? ORDER BY rs.id DESC LIMIT 24',
        [$branchId]) as $r) {
        $generatedList[] = shapeReceivableStatementRow($r);
    }
    out([
        'statement' => $detail,
        'generated' => null,
        'generatedList' => $generatedList,
        'isSnapshot' => false,
    ]);
}

function actionReceivablesStatementGenerate($user)
{
    requireReceivablesFinancial($user, 'receivables.manage');
    $b = body();
    $branchId = vInt($b, ['branch_id', 'branchId'], 'الفرع', true, 1);
    $month = vStr($b, ['month'], 'الشهر', false, 7, '');
    requireBranchAccess($user, $branchId);
    $branch = getBranch($branchId);
    list($from, $to, $month) = recvStatementPeriod($month);
    txBegin();
    $detail = computeReceivablesStatement($branch, $from, $to, $month);
    q('INSERT INTO receivable_statements'
        . ' (branch_id, period_start, period_end, opening_balance,'
        . ' charges_total, payments_total, closing_balance, charges_count,'
        . ' payments_count, aging_current, aging_1_30, aging_31_60,'
        . ' aging_over_60, snapshot_text, generated_by)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$branchId, $from, $to, $detail['openingBalance'],
         $detail['chargesTotal'], $detail['paymentsTotal'],
         $detail['closingBalance'], $detail['chargesCount'],
         $detail['paymentsCount'], $detail['aging']['current']['amount'],
         $detail['aging']['d1_30']['amount'],
         $detail['aging']['d31_60']['amount'],
         $detail['aging']['over60']['amount'],
         json_encode($detail, JSON_UNESCAPED_UNICODE), (int)$user['id']]);
    $id = (int)db()->lastInsertId();
    audit((int)$user['id'],
        'إصدار كشف حساب مستحقات — ' . $branch['name'] . ' — فترة '
            . $from . ' إلى ' . $to . ' — رصيد ختامي '
            . num0($detail['closingBalance']) . ' ج.م',
        'receivable_statement', $id,
        'branch_id:' . $branchId . ';period:' . $month . ';');
    $row = qOne(receivableStatementSelectSql() . ' WHERE rs.id = ?', [$id]);
    txCommit();
    $detail['shareText'] = recvStatementShareText($detail, $id);
    out([
        'statement' => $detail,
        'generated' => shapeReceivableStatementRow($row),
        'isSnapshot' => true,
    ]);
}

function actionReceivablesStatementSent($user)
{
    requireReceivablesFinancial($user, 'receivables.manage');
    $b = body();
    $id = vInt($b, ['statement_id', 'statementId', 'id'], 'الكشف', true, 1);
    $channel = vEnum($b, ['channel', 'sent_channel'], 'قناة الإرسال',
        ['whatsapp', 'email', 'manual'], false, 'manual');
    $note = vStr($b, ['note', 'sent_note'], 'ملاحظة الإرسال', false, 255, '');
    txBegin();
    $row = qOne(receivableStatementSelectSql() . ' WHERE rs.id = ?', [$id]);
    if ($row === null) { failNotFound('الكشف المطلوب غير موجود'); }
    requireBranchAccess($user, (int)$row['branch_id']);
    q('UPDATE receivable_statements'
        . ' SET sent_at = NOW(), sent_by = ?, sent_channel = ?, sent_note = ?'
        . ' WHERE id = ?',
        [(int)$user['id'], $channel, $note === '' ? null : $note, $id]);
    $channelLbl = ['whatsapp' => 'واتساب', 'email' => 'بريد إلكتروني',
                   'manual' => 'يدوياً'];
    audit((int)$user['id'],
        'تعليم كشف حساب مستحقات كمُرسل — ' . $row['branch_name']
            . ' — فترة ' . dstr($row['period_start']) . ' إلى '
            . dstr($row['period_end']) . ' — عبر ' . $channelLbl[$channel]
            . ($note === '' ? '' : ' — ' . $note),
        'receivable_statement', $id,
        'branch_id:' . (int)$row['branch_id'] . ';channel:' . $channel . ';');
    $fresh = qOne(receivableStatementSelectSql() . ' WHERE rs.id = ?', [$id]);
    txCommit();
    out(['generated' => shapeReceivableStatementRow($fresh)]);
}

function actionReceivablesPay($user)
{
    requireReceivablesFinancial($user, 'receivables.manage');
    $b = body();
    $id = vInt($b, ['id', 'receivable_id', 'receivableId'], 'المستحق', true, 1);
    $amount = vNum($b, ['amount'], 'المبلغ', true, 0, 100000000);
    if ($amount <= 0) { failValidation('المبلغ يجب أن يكون أكبر من صفر'); }
    $date = vDate($b, ['payment_date', 'date'], 'تاريخ التحصيل', false, date('Y-m-d'));
    vNotFutureDate($date, 'تاريخ التحصيل');
    $note = vStr($b, ['note'], 'ملاحظة', false, 255, '');

    txBegin();
    $recv = qOne('SELECT * FROM receivables WHERE id = ? FOR UPDATE', [$id]);
    if ($recv === null) { failNotFound('المستحق غير موجود'); }
    /* Origin branch or statement branch (casino) scope both allow
       recording the payment — see Feature 10 attribution above. */
    $statementBranchId = qVal(
        'SELECT COALESCE(cb.id, r.branch_id) FROM receivables r'
        . ' JOIN movements m ON m.id = r.movement_id'
        . ' LEFT JOIN branches cb ON r.party_type = \'casino\''
        . ' AND cb.type = \'casino\' AND cb.code = ' . recvCasinoExpr()
        . ' WHERE r.id = ?', [$id]);
    if (!canAccessBranch($user, (int)$recv['branch_id'])
        && !canAccessBranch($user, (int)$statementBranchId)) {
        failForbidden('هذا الفرع خارج نطاق صلاحياتك');
    }
    $paid = (float)qVal('SELECT COALESCE(SUM(amount),0) FROM receivable_payments WHERE receivable_id = ?', [$id]);
    $remaining = round((float)$recv['amount'] - $paid, 2);
    if ($amount > $remaining + 0.005) {
        failValidation('المبلغ أكبر من المتبقي على المستحق (' . num0($remaining) . ' جنيه)');
    }
    q('INSERT INTO receivable_payments (receivable_id, amount, payment_date, note, received_by)
       VALUES (?, ?, ?, ?, ?)',
      [$id, $amount, $date, $note, (int)$user['id']]);
    $paymentId = (int)db()->lastInsertId();
    $newRemaining = round($remaining - $amount, 2);
    $status = $newRemaining <= 0.005 ? 'paid' : 'partial';
    q('UPDATE receivables SET status = ? WHERE id = ?', [$status, $id]);
    audit((int)$user['id'],
          'تحصيل مستحق ' . num0($amount) . ' جنيه من ' . $recv['party'] . ' — ' . sstr($recv['label']),
          'receivable', $id, null);
    txCommit();
    out([
        'id'        => (string)$paymentId,
        'receivableId' => (string)$id,
        'remaining' => num0(max(0, $newRemaining)),
        'status'    => $status,
    ]);
}

function actionDriverSettlementsCreate($user)
{
    requirePerm($user, 'settlements.manage');
    $b = body();
    $driverId = vInt($b, ['driver_id', 'driverId'], 'السائق', true, 1);
    $driver = getDriver($driverId);
    requireBranchAccess($user, (int)$driver['branch_id']);
    $type = vEnum($b, ['type'], 'نوع التسوية', ['paid', 'advance', 'deduction'], true);
    $amount = vNum($b, ['amount'], 'المبلغ', true, 0, 100000000);
    if ($amount <= 0) { failValidation('المبلغ يجب أن يكون أكبر من صفر'); }
    $date = vDate($b, ['settlement_date', 'date'], 'تاريخ التسوية', false, date('Y-m-d'));
    $note = vStr($b, ['note'], 'ملاحظة', false, 255, '');

    $labels = ['paid' => 'صرف مستحقات', 'advance' => 'سلفة', 'deduction' => 'خصم'];
    txBegin();
    q('INSERT INTO driver_settlements (driver_id, type, amount, settlement_date, note, created_by)
       VALUES (?, ?, ?, ?, ?, ?)',
      [$driverId, $type, $amount, $date, $note, (int)$user['id']]);
    $id = (int)db()->lastInsertId();
    audit((int)$user['id'],
          $labels[$type] . ' للسائق ' . $driver['name'] . ' — ' . num0($amount) . ' جنيه',
          'driver_settlement', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionMaintenanceCreate($user)
{
    requirePerm($user, 'maintenance.manage');
    $b = body();
    $carId = vInt($b, ['car_id', 'carId'], 'السيارة', true, 1);
    $car = getCar($carId);
    if (!canAccessCar($user, $car)) { failForbidden('هذه السيارة خارج نطاق صلاحياتك'); }
    $type = vStr($b, ['type'], 'نوع الصيانة', true, 100);
    $cost = vNum($b, ['cost'], 'التكلفة', true, 0, 100000000);
    $date = vDate($b, ['record_date', 'date'], 'تاريخ الصيانة', false, date('Y-m-d'));
    if ($date > date('Y-m-d')) {
        failValidation('تاريخ الصيانة لا يمكن أن يكون في المستقبل');
    }
    $km = vNum($b, ['km'], 'العداد', false, 0, 10000000, null);
    $notes = vStr($b, ['notes', 'note'], 'ملاحظات', false, 500, '');
    // Feature 13: optional schedule this record resets. The schedule
    // must belong to the same car and still be active.
    $schedule = null;
    $scheduleId = vInt($b, ['schedule_id', 'scheduleId'], 'بند الجدول', false, 1);
    if ($scheduleId !== null) {
        $schedule = qOne('SELECT * FROM maintenance_schedules
                          WHERE id = ? AND car_id = ? AND is_active = 1',
                         [$scheduleId, $carId]);
        if ($schedule === null) {
            failValidation('بند جدول الصيانة غير موجود لهذه السيارة أو موقوف');
        }
    }
    $effectiveKm = $km === null ? (float)$car['odometer'] : $km;

    txBegin();
    q('INSERT INTO maintenance_records (car_id, schedule_id, type, cost, record_date, km, notes, created_by)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
      [$carId, $scheduleId, $type, $cost, $date, $km === null ? 0 : $km, $notes, (int)$user['id']]);
    $id = (int)db()->lastInsertId();
    if ($km !== null && $km > (float)$car['odometer']) {
        q('UPDATE cars SET odometer = ? WHERE id = ?', [$km, $carId]);
    }
    $resetNote = '';
    if ($schedule !== null) {
        q('UPDATE maintenance_schedules
           SET last_done_km = ?, last_done_date = ?, updated_by = ?
           WHERE id = ?',
          [$effectiveKm, $date, (int)$user['id'], $scheduleId]);
        $resetNote = ' — أُعيد ضبط جدول «' . $schedule['item_name']
            . '» عند ' . num0($effectiveKm) . ' كم / ' . $date;
    }
    if ($km !== null
        && (mb_strpos($type, 'دورية') !== false
            || mb_strpos($type, 'زيت') !== false)) {
        q('UPDATE cars SET last_service_km = ? WHERE id = ?', [$km, $carId]);
        $resetNote .= ' — أُعيد ضبط الصيانة الدورية (الزيت) عند '
            . num0($km) . ' كم';
    }
    audit((int)$user['id'],
          'تسجيل صيانة — سيارة ' . $car['plate'] . ' — ' . $type . ' — ' . num0($cost) . ' جنيه' . $resetNote,
          'maintenance_record', $id, null);
    txCommit();
    out(['id' => (string)$id,
         'scheduleId' => $scheduleId === null ? null : (string)$scheduleId]);
}

/** Validate schedule fields from $b (create: $existing null; update:
 *  missing fields keep existing values). Returns
 *  [itemName, intervalKm, intervalDays, lastDoneKm, lastDoneDate, notes].
 *  At least one interval (km or days) must be set; a last-done date in
 *  the future is refused (it would hide alerts). */
function maintenanceScheduleFields($b, $existing = null)
{
    $itemName = hasInp($b, ['item_name', 'itemName', 'name'])
        ? vStr($b, ['item_name', 'itemName', 'name'], 'اسم البند', true, 100)
        : ($existing === null ? '' : (string)$existing['item_name']);
    if ($itemName === '') { failValidation('حقل «اسم البند» مطلوب'); }
    $intervalKm = hasKey($b, ['interval_km', 'intervalKm'])
        ? vNum($b, ['interval_km', 'intervalKm'], 'الفترة بالكيلومتر', false, 0, 1000000, null)
        : ($existing === null || $existing['interval_km'] === null
            ? null : (float)$existing['interval_km']);
    if ($intervalKm !== null && $intervalKm <= 0) { $intervalKm = null; }
    $intervalDays = hasKey($b, ['interval_days', 'intervalDays'])
        ? vInt($b, ['interval_days', 'intervalDays'], 'الفترة بالأيام', false, 0, 36500, null)
        : ($existing === null || $existing['interval_days'] === null
            ? null : (int)$existing['interval_days']);
    if ($intervalDays !== null && $intervalDays <= 0) { $intervalDays = null; }
    if ($intervalKm === null && $intervalDays === null) {
        failValidation('يجب تحديد فترة للبند: كل كم كيلومتراً و/أو كل كم يوماً');
    }
    $lastDoneKm = hasKey($b, ['last_done_km', 'lastDoneKm'])
        ? vNum($b, ['last_done_km', 'lastDoneKm'], 'آخر مرة عند (كم)', false, 0, 10000000, null)
        : ($existing === null || $existing['last_done_km'] === null
            ? null : (float)$existing['last_done_km']);
    $lastDoneDate = hasKey($b, ['last_done_date', 'lastDoneDate'])
        ? vDate($b, ['last_done_date', 'lastDoneDate'], 'تاريخ آخر مرة', false, null)
        : ($existing === null ? null : dstr($existing['last_done_date']));
    if ($lastDoneDate !== null && $lastDoneDate > date('Y-m-d')) {
        failValidation('تاريخ آخر مرة لا يمكن أن يكون في المستقبل');
    }
    $notes = hasInp($b, ['notes', 'note'])
        ? vStr($b, ['notes', 'note'], 'ملاحظات', false, 500, '')
        : ($existing === null ? '' : sstr($existing['notes']));
    return [$itemName, $intervalKm, $intervalDays,
            $lastDoneKm, $lastDoneDate, $notes];
}

function getMaintenanceSchedule($id)
{
    $row = qOne('SELECT ms.*, c.plate AS car_plate, c.branch_id AS car_branch_id
                 FROM maintenance_schedules ms
                 JOIN cars c ON c.id = ms.car_id WHERE ms.id = ?', [(int)$id]);
    if ($row === null) { failNotFound('بند جدول الصيانة غير موجود'); }
    return $row;
}

function requireScheduleAccess($user, $schedule)
{
    $car = ['branch_id' => $schedule['car_branch_id']];
    if (!canAccessCar($user, $car)) {
        failForbidden('هذه السيارة خارج نطاق صلاحياتك');
    }
}

function checkScheduleNameUnique($carId, $itemName, $excludeId = null)
{
    $sql = 'SELECT id FROM maintenance_schedules
            WHERE car_id = ? AND is_active = 1 AND item_name = ?';
    $params = [$carId, $itemName];
    if ($excludeId !== null) { $sql .= ' AND id <> ?'; $params[] = $excludeId; }
    if (qOne($sql, $params) !== null) {
        failConflict('يوجد بند نشط بنفس الاسم لهذه السيارة بالفعل');
    }
}

function actionMaintenanceScheduleCreate($user)
{
    requirePerm($user, 'maintenance.manage');
    $b = body();
    $carId = vInt($b, ['car_id', 'carId'], 'السيارة', true, 1);
    $car = getCar($carId);
    if (!canAccessCar($user, $car)) { failForbidden('هذه السيارة خارج نطاق صلاحياتك'); }
    list($itemName, $intervalKm, $intervalDays,
         $lastDoneKm, $lastDoneDate, $notes) = maintenanceScheduleFields($b);
    checkScheduleNameUnique($carId, $itemName);
    txBegin();
    q('INSERT INTO maintenance_schedules
         (car_id, item_name, interval_km, interval_days,
          last_done_km, last_done_date, notes, is_active, created_by)
       VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)',
      [$carId, $itemName, $intervalKm, $intervalDays,
       $lastDoneKm, $lastDoneDate, $notes, (int)$user['id']]);
    $id = (int)db()->lastInsertId();
    audit((int)$user['id'],
          'إضافة بند صيانة تنبؤية — سيارة ' . $car['plate'] . ' — ' . $itemName
              . ($intervalKm === null ? '' : ' — كل ' . num0($intervalKm) . ' كم')
              . ($intervalDays === null ? '' : ' — كل ' . $intervalDays . ' يوم')
              . ($lastDoneKm === null && $lastDoneDate === null
                  ? ' — بدون أساس آخر مرة (الحالة غير معروفة حتى يُسجَّل)'
                  : ''),
          'maintenance_schedule', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionMaintenanceScheduleUpdate($user)
{
    requirePerm($user, 'maintenance.manage');
    $b = body();
    $id = vInt($b, ['id', 'schedule_id', 'scheduleId'], 'بند الجدول', true, 1);
    $schedule = getMaintenanceSchedule($id);
    requireScheduleAccess($user, $schedule);
    list($itemName, $intervalKm, $intervalDays,
         $lastDoneKm, $lastDoneDate, $notes) =
        maintenanceScheduleFields($b, $schedule);
    checkScheduleNameUnique((int)$schedule['car_id'], $itemName, $id);
    txBegin();
    q('UPDATE maintenance_schedules
       SET item_name = ?, interval_km = ?, interval_days = ?,
           last_done_km = ?, last_done_date = ?, notes = ?, updated_by = ?
       WHERE id = ?',
      [$itemName, $intervalKm, $intervalDays, $lastDoneKm, $lastDoneDate,
       $notes, (int)$user['id'], $id]);
    audit((int)$user['id'],
          'تعديل بند صيانة تنبؤية — سيارة ' . $schedule['car_plate']
              . ' — ' . $itemName,
          'maintenance_schedule', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

function actionMaintenanceScheduleDelete($user)
{
    requirePerm($user, 'maintenance.manage');
    $b = body();
    $id = vInt($b, ['id', 'schedule_id', 'scheduleId'], 'بند الجدول', true, 1);
    $schedule = getMaintenanceSchedule($id);
    requireScheduleAccess($user, $schedule);
    if ((int)$schedule['is_active'] !== 1) {
        failConflict('بند الجدول موقوف بالفعل');
    }
    txBegin();
    // Soft delete: history records keep their schedule link.
    q('UPDATE maintenance_schedules SET is_active = 0, updated_by = ?
       WHERE id = ?', [(int)$user['id'], $id]);
    audit((int)$user['id'],
          'إيقاف بند صيانة تنبؤية — سيارة ' . $schedule['car_plate']
              . ' — ' . $schedule['item_name'],
          'maintenance_schedule', $id, null);
    txCommit();
    out(['id' => (string)$id]);
}

/** Seed the default items for ONE car — owner only, explicit items from
 *  the owner-confirmed modal (names/intervals editable there, last-done
 *  blank unless the owner entered a real baseline). Existing active
 *  items with the same name are skipped, never duplicated or reset. */
function actionMaintenanceScheduleSeedDefaults($user)
{
    requireOwner($user);
    requirePerm($user, 'maintenance.manage');
    $b = body();
    $carId = vInt($b, ['car_id', 'carId'], 'السيارة', true, 1);
    $car = getCar($carId);
    $items = inp($b, ['items'], null);
    if (!is_array($items) || empty($items) || count($items) > 20) {
        failValidation('اختر بنداً واحداً على الأقل من البنود الافتراضية');
    }
    $parsed = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            failValidation('بند افتراضي غير صالح');
        }
        $parsed[] = maintenanceScheduleFields($item);
    }
    $created = [];
    $skipped = [];
    txBegin();
    foreach ($parsed as $fields) {
        list($itemName, $intervalKm, $intervalDays,
             $lastDoneKm, $lastDoneDate, $notes) = $fields;
        $exists = qOne('SELECT id FROM maintenance_schedules
                        WHERE car_id = ? AND is_active = 1 AND item_name = ?',
                       [$carId, $itemName]);
        if ($exists !== null) { $skipped[] = $itemName; continue; }
        q('INSERT INTO maintenance_schedules
             (car_id, item_name, interval_km, interval_days,
              last_done_km, last_done_date, notes, is_active, created_by)
           VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)',
          [$carId, $itemName, $intervalKm, $intervalDays,
           $lastDoneKm, $lastDoneDate, $notes, (int)$user['id']]);
        $created[] = $itemName;
    }
    audit((int)$user['id'],
          'إضافة بنود صيانة افتراضية — سيارة ' . $car['plate']
              . ' — أُضيف: ' . (empty($created) ? 'لا شيء' : implode('، ', $created))
              . (empty($skipped) ? ''
                  : ' — موجود من قبل وتخطّيناه: ' . implode('، ', $skipped)),
          'maintenance_schedule', null, null);
    txCommit();
    out(['created' => $created, 'skipped' => $skipped]);
}

/** Oil interval/baseline + license/insurance expiry for one car.
 *  maintenance.manage (owner/maintenance by default) so the maintenance
 *  role can keep these dates without cars.manage. */
function actionMaintenanceCarServiceUpdate($user)
{
    requirePerm($user, 'maintenance.manage');
    $b = body();
    $carId = vInt($b, ['car_id', 'carId'], 'السيارة', true, 1);
    $car = getCar($carId);
    if (!canAccessCar($user, $car)) { failForbidden('هذه السيارة خارج نطاق صلاحياتك'); }
    $lastService = hasInp($b, ['last_service_km', 'lastServiceKm'])
        ? vNum($b, ['last_service_km', 'lastServiceKm'], 'آخر صيانة دورية (كم)', true, 0, 10000000)
        : (float)$car['last_service_km'];
    $serviceEvery = hasInp($b, ['service_every', 'serviceEvery'])
        ? vNum($b, ['service_every', 'serviceEvery'], 'الصيانة الدورية كل (كم)', true, 0, 1000000)
        : (float)$car['service_every'];
    $licenseExp = hasKey($b, ['license_exp', 'licenseExp'])
        ? vDate($b, ['license_exp', 'licenseExp'], 'انتهاء الترخيص', false, null)
        : $car['license_exp'];
    $insuranceExp = hasKey($b, ['insurance_exp', 'insuranceExp'])
        ? vDate($b, ['insurance_exp', 'insuranceExp'], 'انتهاء التأمين', false, null)
        : (isset($car['insurance_exp']) ? $car['insurance_exp'] : null);
    txBegin();
    q('UPDATE cars SET last_service_km = ?, service_every = ?,
          license_exp = ?, insurance_exp = ? WHERE id = ?',
      [$lastService, $serviceEvery, $licenseExp, $insuranceExp, $carId]);
    audit((int)$user['id'],
          'تحديث صيانة وتراخيص سيارة ' . $car['plate']
              . ' — صيانة دورية كل ' . num0($serviceEvery)
              . ' كم، آخر مرة عند ' . num0($lastService) . ' كم'
              . ' — ترخيص ' . ($licenseExp === null ? 'غير مسجل' : $licenseExp)
              . ' — تأمين ' . ($insuranceExp === null ? 'غير مسجل' : $insuranceExp),
          'car', $carId, null);
    txCommit();
    out(['id' => (string)$carId]);
}

function actionSettingsUpdate($user)
{
    requireOwner($user);
    requirePerm($user, 'settings.manage');
    $b = body();
    $updates = [];
    if (hasInp($b, ['commNormal', 'commission_normal', 'commissionNormal'])) {
        $updates['commission_normal'] = vNum(
            $b, ['commNormal', 'commission_normal', 'commissionNormal'],
            'نسبة العمولة العادية', true, 0, 100);
    }
    if (hasInp($b, ['commCasino', 'commission_casino', 'commissionCasino'])) {
        $updates['commission_casino'] = vNum(
            $b, ['commCasino', 'commission_casino', 'commissionCasino'],
            'نسبة عمولة الكازينو', true, 0, 100);
    }
    if (hasInp($b, ['attLateAfter', 'attendance_late_after'])) {
        $updates['attendance_late_after'] = vTime(
            $b, ['attLateAfter', 'attendance_late_after'], 'وقت التأخير', true);
    }
    if (hasInp($b, ['attEarlyBefore', 'attendance_early_leave_before'])) {
        $updates['attendance_early_leave_before'] = vTime(
            $b, ['attEarlyBefore', 'attendance_early_leave_before'], 'وقت الانصراف المبكر', true);
    }
    if (hasInp($b, ['attSelfieRequired', 'attendance_selfie_required'])) {
        $selfieReq = vBool($b, ['attSelfieRequired', 'attendance_selfie_required'], null);
        if ($selfieReq === null) { failValidation('قيمة «السيلفي إجباري» غير صالحة'); }
        $updates['attendance_selfie_required'] = $selfieReq ? '1' : '0';
    }
    if (hasInp($b, ['shiftClosePhotosRequired', 'shift_close_photos_required'])) {
        $photosReq = vBool($b, ['shiftClosePhotosRequired', 'shift_close_photos_required'], null);
        if ($photosReq === null) { failValidation('قيمة «صور إغلاق الوردية إجبارية» غير صالحة'); }
        $updates['shift_close_photos_required'] = $photosReq ? '1' : '0';
    }
    if (hasInp($b, ['tripFlagMinPrice', 'trip_flag_min_price_egp'])) {
        $updates['trip_flag_min_price_egp'] = vNum(
            $b, ['tripFlagMinPrice', 'trip_flag_min_price_egp'],
            'الحد الأدنى لسعر الرحلة', true, 0, 100000000);
    }
    if (hasInp($b, ['tripFlagMaxSpeed', 'trip_flag_max_speed_kmh'])) {
        $updates['trip_flag_max_speed_kmh'] = vNum(
            $b, ['tripFlagMaxSpeed', 'trip_flag_max_speed_kmh'],
            'أقصى سرعة متوسطة منطقية', true, 0, 400);
    }
    // Receivables aging alert (Feature 10): days, 0 = alert off.
    if (hasInp($b, ['recvAgingAlertDays', 'receivables_aging_alert_days'])) {
        $updates['receivables_aging_alert_days'] = vInt(
            $b, ['recvAgingAlertDays', 'receivables_aging_alert_days'],
            'حد تنبيه تقادم المستحقات بالأيام', true, 0, 3650);
    }
    // Predictive-maintenance warning window (Feature 13): km/days,
    // 0 = no early warning for that dimension (overdue still alerts).
    if (hasInp($b, ['maintWarnKm', 'maintenance_warn_km'])) {
        $updates['maintenance_warn_km'] = vNum(
            $b, ['maintWarnKm', 'maintenance_warn_km'],
            'نافذة تنبيه الصيانة بالكيلومتر', true, 0, 1000000);
    }
    if (hasInp($b, ['maintWarnDays', 'maintenance_warn_days'])) {
        $updates['maintenance_warn_days'] = vInt(
            $b, ['maintWarnDays', 'maintenance_warn_days'],
            'نافذة تنبيه الصيانة بالأيام', true, 0, 3650);
    }
    // Per-branch receivables balance thresholds (Feature 10):
    // {branchId: threshold EGP}, >= 0, 0 = alert off for that branch.
    $recvThresholds = [];
    if (hasInp($b, ['receivablesBranchThresholds',
                    'receivables_branch_thresholds'])) {
        $rawThresholds = inp($b, ['receivablesBranchThresholds',
                                   'receivables_branch_thresholds']);
        if (!is_array($rawThresholds)) {
            failValidation('حقل «حدود تنبيه أرصدة المستحقات للفروع» غير صالح');
        }
        foreach ($rawThresholds as $branchKey => $thresholdValue) {
            if (!is_numeric($branchKey) || (int)$branchKey <= 0
                || is_bool($thresholdValue) || !is_numeric($thresholdValue)) {
                failValidation('حد تنبيه رصيد مستحقات فرع غير صالح');
            }
            $threshold = (float)$thresholdValue;
            if (!is_finite($threshold) || $threshold < 0
                || $threshold > 100000000) {
                failValidation('حد تنبيه رصيد المستحقات يجب أن يكون صفراً أو أكثر (صفر = التنبيه موقوف لهذا الفرع)');
            }
            getBranch((int)$branchKey);
            $recvThresholds[(int)$branchKey] = round($threshold, 2);
        }
    }
    if (empty($updates) && empty($recvThresholds)) {
        failValidation('لا توجد إعدادات لتحديثها');
    }

    txBegin();
    foreach ($recvThresholds as $branchId => $threshold) {
        q('UPDATE branches SET receivables_alert_threshold_egp = ? WHERE id = ?',
          [$threshold, $branchId]);
    }
    foreach ($updates as $key => $value) {
        $existing = qOne('SELECT setting_key FROM settings WHERE setting_key = ?', [$key]);
        if ($existing !== null) {
            q('UPDATE settings SET setting_value = ?, updated_by = ? WHERE setting_key = ?',
              [(string)$value, (int)$user['id'], $key]);
        } else {
            q('INSERT INTO settings (setting_key, setting_value, updated_by) VALUES (?, ?, ?)',
              [$key, (string)$value, (int)$user['id']]);
        }
    }
    $settings = settingsValues();
    audit((int)$user['id'],
          'تحديث الإعدادات — عمولة عادية ' . num0($settings['commission_normal'])
              . '% — كازينو ' . num0($settings['commission_casino'])
              . '% — تأخير بعد ' . $settings['attendance_late_after']
              . ' — انصراف مبكر قبل ' . $settings['attendance_early_leave_before']
              . ' — السيلفي ' . ($settings['attendance_selfie_required'] === '1' ? 'إجباري' : 'اختياري')
              . ' — صور إغلاق الوردية ' . ($settings['shift_close_photos_required'] === '1' ? 'إجبارية' : 'اختيارية')
              . ' — حد سعر الرحلة الأدنى ' . num0($settings['trip_flag_min_price_egp']) . ' ج.م'
              . ' — أقصى سرعة منطقية ' . num0($settings['trip_flag_max_speed_kmh']) . ' كم/ساعة'
              . ' — حد تنبيه تقادم المستحقات '
              . num0($settings['receivables_aging_alert_days']) . ' يوم'
              . ((int)$settings['receivables_aging_alert_days'] > 0
                  ? '' : ' (موقوف — صفر)')
              . ' — تنبيه صيانة تنبؤية قبل '
              . num0($settings['maintenance_warn_km']) . ' كم / '
              . num0($settings['maintenance_warn_days']) . ' يوم',
          'settings', null,
          'recv_aging_days:'
              . num0($settings['receivables_aging_alert_days']) . ';'
              . 'maint_warn_km:'
              . num0($settings['maintenance_warn_km']) . ';'
              . 'maint_warn_days:'
              . num0($settings['maintenance_warn_days']) . ';'
              . (empty($recvThresholds) ? ''
                  : 'recv_thresholds:' . json_encode($recvThresholds) . ';'));
    txCommit();
    out(['settings' => [
        'commNormal' => num0($settings['commission_normal']),
        'commCasino' => num0($settings['commission_casino']),
        'attLateAfter' => $settings['attendance_late_after'],
        'attEarlyBefore' => $settings['attendance_early_leave_before'],
        'attSelfieRequired' => $settings['attendance_selfie_required'] === '1',
        'shiftClosePhotosRequired' => $settings['shift_close_photos_required'] === '1',
        'tripFlagMinPrice' => num0($settings['trip_flag_min_price_egp']),
        'tripFlagMaxSpeed' => num0($settings['trip_flag_max_speed_kmh']),
        'recvAgingAlertDays' => num0($settings['receivables_aging_alert_days']),
        'maintWarnKm' => num0($settings['maintenance_warn_km']),
        'maintWarnDays' => num0($settings['maintenance_warn_days']),
    ]]);
}

/* ------------------------------------------------------------------ attendance (GPS) */

function haversineM($lat1, $lng1, $lat2, $lng2)
{
    $r = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) * sin($dLat / 2)
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
    return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/** Branches this user may check in at: owner/maintenance = all active;
 *  supervisor = linked branches (all active if not linked yet, so the
 *  nearest-branch detection still works; board scoping stays linked-only). */
function attendanceCandidateBranches($user)
{
    if (isOwner($user) || isMaintenance($user) || empty($user['branch_ids'])) {
        return qAll('SELECT * FROM branches WHERE is_active = 1 ORDER BY id');
    }
    return qAll('SELECT * FROM branches WHERE is_active = 1 AND id IN ('
        . inPlaceholders($user['branch_ids']) . ') ORDER BY id', $user['branch_ids']);
}

function shapeAttendance($r)
{
    $lat = isset($r['latitude']) && $r['latitude'] !== null ? (float)$r['latitude'] : null;
    $lng = isset($r['longitude']) && $r['longitude'] !== null ? (float)$r['longitude'] : null;
    return [
        'id' => sid($r['id']),
        'userId' => sid($r['user_id']),
        'userName' => sstr(isset($r['user_name']) ? $r['user_name'] : ''),
        'branchId' => isset($r['branch_id']) ? sid($r['branch_id']) : null,
        'branchName' => sstr(isset($r['branch_name']) ? $r['branch_name'] : ''),
        'type' => sstr($r['type']),
        'recordedAt' => sstr($r['recorded_at']),
        'date' => dstr($r['recorded_at']),
        'time' => substr((string)$r['recorded_at'], 11, 5),
        'latitude' => $lat,
        'longitude' => $lng,
        'accuracyM' => isset($r['accuracy_m']) && $r['accuracy_m'] !== null ? num0($r['accuracy_m']) : null,
        'distanceM' => isset($r['distance_m']) && $r['distance_m'] !== null ? num0($r['distance_m']) : null,
        'insideGeofence' => !isset($r['inside_geofence']) || $r['inside_geofence'] === null
            ? null : (int)$r['inside_geofence'] === 1,
        'status' => sstr($r['status']),
        'isLate' => (int)$r['is_late'] === 1,
        'isEarlyLeave' => (int)$r['is_early_leave'] === 1,
        'reason' => sstr($r['reason']),
        'deviceInfo' => sstr($r['device_info']),
        'userDeviceId' => isset($r['user_device_id']) ? sid($r['user_device_id']) : null,
        'deviceStatus' => isset($r['device_status']) ? $r['device_status'] : null,
        'deviceStatusLbl' => isset($r['device_status']) && $r['device_status'] !== null
            ? deviceStatusAr($r['device_status']) : null,
        'deviceCurrentStatus' => isset($r['device_current_status'])
            ? $r['device_current_status'] : null,
        'devicePlatform' => sstr(isset($r['device_platform']) ? $r['device_platform'] : ''),
        'mapUrl' => ($lat !== null && $lng !== null)
            ? 'https://www.google.com/maps?q=' . $lat . ',' . $lng : null,
        'hasPhoto' => isset($r['photo_path']) && $r['photo_path'] !== null && $r['photo_path'] !== '',
        'photoUrl' => (isset($r['photo_path']) && $r['photo_path'] !== null && $r['photo_path'] !== '')
            ? 'api.php?action=attendance.photo&id=' . (int)$r['id'] : null,
        'approvedByName' => sstr(isset($r['approved_by_name']) ? $r['approved_by_name'] : ''),
        'approvedAt' => isset($r['approved_at']) ? $r['approved_at'] : null,
    ];
}

function attendanceSelectSql()
{
    return 'SELECT a.*, u.name AS user_name, b.name AS branch_name, ap.name AS approved_by_name,
                   ud.status AS device_current_status, ud.platform AS device_platform
            FROM attendance_records a
            JOIN users u ON u.id = a.user_id
            LEFT JOIN branches b ON b.id = a.branch_id
            LEFT JOIN users ap ON ap.id = a.approved_by
            LEFT JOIN user_devices ud ON ud.id = a.user_device_id';
}

/** Last non-rejected record of a user (the open-state source of truth). */
function attendanceLastRecord($userId, $forUpdate = false)
{
    return qOne(attendanceSelectSql()
        . " WHERE a.user_id = ? AND a.status <> 'rejected' ORDER BY a.id DESC LIMIT 1"
        . ($forUpdate ? ' FOR UPDATE' : ''), [(int)$userId]);
}

function attendanceState($user)
{
    $last = attendanceLastRecord((int)$user['id']);
    $open = ($last !== null && $last['type'] === 'check_in') ? $last : null;
    $today = qAll(attendanceSelectSql()
        . ' WHERE a.user_id = ? AND DATE(a.recorded_at) = CURDATE() ORDER BY a.id',
        [(int)$user['id']]);
    $todayShaped = [];
    foreach ($today as $r) { $todayShaped[] = shapeAttendance($r); }
    $settings = settingsValues();
    $sessionDevice = null;
    if (!empty($_SESSION['user_device_id'])) {
        $devRow = qOne('SELECT id, status FROM user_devices
                        WHERE id = ? AND user_id = ?',
                       [(int)$_SESSION['user_device_id'], (int)$user['id']]);
        if ($devRow !== null) {
            $sessionDevice = ['id' => sid($devRow['id']),
                              'status' => sstr($devRow['status']),
                              'statusLbl' => deviceStatusAr($devRow['status'])];
        }
    }
    return [
        'device' => $sessionDevice,
        'checkedIn' => $open !== null,
        'openRecord' => $open !== null ? shapeAttendance($open) : null,
        'missingCheckout' => $open !== null && dstr($open['recorded_at']) < date('Y-m-d'),
        'today' => $todayShaped,
        'lateAfter' => $settings['attendance_late_after'],
        'earlyBefore' => $settings['attendance_early_leave_before'],
        'selfieRequired' => $settings['attendance_selfie_required'] === '1',
        'serverTime' => date('Y-m-d H:i:s'),
    ];
}

/** Decode + validate a selfie data URI. Returns ['bin'=>..., 'ext'=>...]
 *  or null when absent (and not required). Re-encodes via GD when available
 *  (strips metadata/payloads); size-capped at ~1.5MB binary. */
function attendanceDecodePhoto($b, $settings)
{
    $photo = inp($b, ['photo', 'photo_data', 'selfie'], null);
    $required = isset($settings['attendance_selfie_required'])
        && $settings['attendance_selfie_required'] === '1';
    if ($photo === null || $photo === '') {
        if ($required) {
            failValidation('يجب التقاط صورة من مكانك للتسجيل — تظهر الصورة للإدارة فقط');
        }
        return null;
    }
    if (!is_string($photo)) { failValidation('صورة السيلفي غير صالحة'); }
    if (strlen($photo) > 2200000) { failValidation('صورة السيلفي كبيرة جدًا — حاول تاني'); }
    if (preg_match('#^data:image/(jpeg|jpg|png|webp);base64,#', $photo, $m)) {
        $photo = substr($photo, strlen($m[0]));
    }
    $bin = base64_decode($photo, true);
    if ($bin === false || $bin === '' || strlen($bin) > 1572864) {
        failValidation('صورة السيلفي غير صالحة أو كبيرة جدًا');
    }
    $info = @getimagesizefromstring($bin);
    $mimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if ($info === false || !isset($info['mime']) || !isset($mimes[$info['mime']])) {
        failValidation('صورة السيلفي غير صالحة — يجب أن تكون صورة JPEG أو PNG');
    }
    $ext = $mimes[$info['mime']];
    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $img = @imagecreatefromstring($bin);
        if ($img !== false) {
            ob_start();
            $ok = imagejpeg($img, null, 82);
            $re = ob_get_clean();
            imagedestroy($img);
            if ($ok && is_string($re) && $re !== '') { $bin = $re; $ext = 'jpg'; }
        }
    }
    return ['bin' => $bin, 'ext' => $ext];
}

/** Persist a decoded selfie under uploads/attendance/ (random name, script
 *  direct access denied via .htaccess). Returns the relative path stored in DB. */
function attendanceSavePhoto($decoded)
{
    if ($decoded === null) { return null; }
    $base = __DIR__ . '/uploads';
    $dir = $base . '/attendance';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        fail(500, 'photo_save_failed', 'تعذّر حفظ صورة السيلفي على الخادم');
    }
    ensureUploadsGuard($base);
    if (!is_file($base . '/index.html')) { @file_put_contents($base . '/index.html', ''); }
    $name = bin2hex(random_bytes(16)) . '.' . $decoded['ext'];
    if (@file_put_contents($dir . '/' . $name, $decoded['bin'], LOCK_EX) === false) {
        fail(500, 'photo_save_failed', 'تعذّر حفظ صورة السيلفي على الخادم');
    }
    return 'uploads/attendance/' . $name;
}

/** Stream a selfie with RBAC: owner, attendance.manage, branch supervisor,
 *  or the employee themselves. The stored path is never exposed. */
function actionAttendancePhoto($user)
{
    $id = vInt($_GET, ['id', 'record_id', 'recordId'], 'سجل الحضور', true, 1);
    $rec = qOne('SELECT a.*, u.name AS user_name FROM attendance_records a
                 JOIN users u ON u.id = a.user_id WHERE a.id = ?', [$id]);
    if ($rec === null || empty($rec['photo_path'])) {
        failNotFound('صورة السيلفي غير موجودة');
    }
    $canView = (int)$rec['user_id'] === (int)$user['id']
        || isOwner($user) || hasPerm($user, 'attendance.manage')
        || (isSupervisor($user) && $rec['branch_id'] !== null
            && in_array((int)$rec['branch_id'], $user['branch_ids'], true));
    if (!$canView) { failForbidden('صورة الحضور تظهر للإدارة فقط'); }
    $file = __DIR__ . '/uploads/attendance/' . basename((string)$rec['photo_path']);
    if (!is_file($file)) { failNotFound('صورة السيلفي غير موجودة'); }
    try {
        audit((int)$user['id'],
              'عرض سيلفي ' . ($rec['type'] === 'check_in' ? 'حضور' : 'انصراف')
                  . ' — ' . $rec['user_name'],
              'attendance_record', $id, 'photo_view:1;');
    } catch (Throwable $ignored) { /* viewing must not fail on audit */ }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
              'png' => 'image/png', 'webp' => 'image/webp'];
    header('Content-Type: ' . (isset($types[$ext]) ? $types[$ext] : 'application/octet-stream'));
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="selfie.' . $ext . '"');
    readfile($file);
    exit;
}

function actionAttendanceStatus($user)
{
    requirePerm($user, 'attendance.view');
    out(attendanceState($user));
}

function actionAttendanceRecord($user, $type)
{
    requirePerm($user, 'attendance.checkin');
    $b = body();
    $lat = vCoord($b, ['latitude', 'lat'], 'خط العرض', -90, 90);
    $lng = vCoord($b, ['longitude', 'lng'], 'خط الطول', -180, 180);
    $accuracy = vNum($b, ['accuracy_m', 'accuracyM', 'accuracy'], 'دقة الموقع', false, 0, 100000, null);
    $reason = vStr($b, ['reason'], 'سبب التسجيل خارج النطاق', false, 500, '');
    $deviceInfo = vStr($b, ['device_info', 'deviceInfo'], 'الجهاز', false, 500, '');
    if ($deviceInfo === '' && isset($_SERVER['HTTP_USER_AGENT'])) {
        $deviceInfo = mb_substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 500);
    }
    $branchIdIn = vInt($b, ['branch_id', 'branchId'], 'الفرع', false, 1);
    $photoDecoded = attendanceDecodePhoto($b, settingsValues());

    // Resolve branch: selected (must be a candidate) or nearest located candidate.
    $candidates = attendanceCandidateBranches($user);
    $branch = null; $distance = null; $inside = null;
    if ($branchIdIn !== null) {
        foreach ($candidates as $c) {
            if ((int)$c['id'] === $branchIdIn) { $branch = $c; break; }
        }
        if ($branch === null) { failForbidden('هذا الفرع خارج نطاق صلاحياتك'); }
    } else {
        foreach ($candidates as $c) {
            if (!isset($c['latitude']) || $c['latitude'] === null
                || !isset($c['longitude']) || $c['longitude'] === null) { continue; }
            $d = haversineM($lat, $lng, (float)$c['latitude'], (float)$c['longitude']);
            if ($distance === null || $d < $distance) { $distance = $d; $branch = $c; }
        }
        if ($branch === null && !empty($candidates)) {
            // No branch location set yet: attach to first candidate, unverifiable.
            $branch = $candidates[0];
        }
    }
    if ($branch !== null && isset($branch['latitude']) && $branch['latitude'] !== null
        && isset($branch['longitude']) && $branch['longitude'] !== null) {
        $distance = haversineM($lat, $lng, (float)$branch['latitude'], (float)$branch['longitude']);
        $radius = isset($branch['geofence_radius_m']) && $branch['geofence_radius_m'] !== null
            ? (int)$branch['geofence_radius_m'] : 200;
        $inside = $distance <= $radius;
    }

    $settings = settingsValues();
    // 7-7 shifts (07:00-19:00 / 19:00-07:00): late vs nearest shift start
    // + grace (attLateAfter is the morning threshold, default 07:15);
    // early checkout vs the open check-in's shift end (start + 12h).
    $graceMin = 15;
    if (preg_match('/^(\d{2}):(\d{2})$/', $settings['attendance_late_after'], $gm)) {
        $g = ((int)$gm[1] * 60 + (int)$gm[2]) - 420;
        if ($g >= 0 && $g <= 120) { $graceMin = $g; }
    }
    $nowTs = time();
    $starts = [strtotime(date('Y-m-d') . ' 07:00'), strtotime(date('Y-m-d') . ' 19:00'),
               strtotime(date('Y-m-d', $nowTs - 86400) . ' 19:00'),
               strtotime(date('Y-m-d', $nowTs + 86400) . ' 07:00')];
    $nearestStart = $starts[0];
    foreach ($starts as $cand) {
        if (abs($nowTs - $cand) < abs($nowTs - $nearestStart)) { $nearestStart = $cand; }
    }
    $isLate = $type === 'check_in' && $nowTs > $nearestStart + $graceMin * 60;
    $isEarly = false;
    if ($type === 'check_out') {
        $openIn = attendanceLastRecord((int)$user['id']);
        if ($openIn !== null && $openIn['type'] === 'check_in') {
            $inTs = strtotime((string)$openIn['recorded_at']);
            $inStarts = [strtotime(date('Y-m-d', $inTs) . ' 07:00'),
                         strtotime(date('Y-m-d', $inTs) . ' 19:00'),
                         strtotime(date('Y-m-d', $inTs - 86400) . ' 19:00')];
            $inStart = $inStarts[0];
            foreach ($inStarts as $cand) {
                if (abs($inTs - $cand) < abs($inTs - $inStart)) { $inStart = $cand; }
            }
            $isEarly = $nowTs < $inStart + 12 * 3600 - 900;
        }
    }

    // Status: inside + accurate GPS = approved. Outside needs a reason and
    // waits for approval. No branch location / poor accuracy also waits.
    $status = 'approved';
    if ($inside === false) {
        if ($reason === '') {
            failValidation('أنت خارج نطاق الفرع — اكتب سبب التسجيل من هنا ليُرسل للاعتماد');
        }
        $status = 'pending';
    } elseif ($inside === null) {
        $status = 'pending';
        if ($reason === '') { $reason = 'موقع الفرع غير محدد بعد — يحتاج اعتماد'; }
    }
    if ($accuracy !== null && $accuracy > 100) {
        $status = 'pending';
        if ($reason === '') { $reason = 'دقة GPS ضعيفة (' . round($accuracy) . ' متر) — يحتاج اعتماد'; }
    }

    // Device fingerprint (outside the insert transaction so a blocked
    // device's audit survives the 403): pending devices may record and
    // are flagged on the record; blocked devices are denied here.
    $device = registerUserDevice((int)$user['id'], (string)$user['name'],
                                 deviceFingerprintFromBody($b), 'attendance');
    if ($device !== null) { $_SESSION['user_device_id'] = $device['id']; }

    txBegin();
    // Lock the user row so rapid double-taps cannot race the state check.
    qOne('SELECT id FROM users WHERE id = ? FOR UPDATE', [(int)$user['id']]);
    $last = attendanceLastRecord((int)$user['id'], true);
    if ($last !== null && strtotime((string)$last['recorded_at']) > time() - 60
        && $last['type'] === $type) {
        failConflict('تم التسجيل منذ لحظات — انتظر دقيقة وحاول مجدداً');
    }
    if ($type === 'check_in' && $last !== null && $last['type'] === 'check_in') {
        failConflict('أنت مسجل حضور بالفعل من ' . substr((string)$last['recorded_at'], 0, 16)
            . ' — سجل انصراف الأول');
    }
    if ($type === 'check_out' && ($last === null || $last['type'] !== 'check_in')) {
        failConflict('لا يوجد حضور مفتوح لتسجيل الانصراف عليه');
    }
    $photoPath = attendanceSavePhoto($photoDecoded);
    q('INSERT INTO attendance_records
         (user_id, branch_id, type, recorded_at, latitude, longitude, accuracy_m,
          distance_m, inside_geofence, status, is_late, is_early_leave, reason,
          device_info, user_device_id, device_status, ip_address, photo_path, created_at)
       VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
      [(int)$user['id'], $branch !== null ? (int)$branch['id'] : null, $type,
       $lat, $lng, $accuracy,
       $distance === null ? null : round($distance, 2),
       $inside === null ? null : ($inside ? 1 : 0),
       $status, $isLate ? 1 : 0, $isEarly ? 1 : 0,
       $reason === '' ? null : $reason,
       $deviceInfo === '' ? null : $deviceInfo,
       $device === null ? null : $device['id'],
       $device === null ? null : $device['status'],
       clientIp(), $photoPath]);
    $id = (int)db()->lastInsertId();
    $branchName = $branch !== null ? (string)$branch['name'] : 'بدون فرع';
    $deviceAuditNote = '';
    if ($device === null) { $deviceAuditNote = ' — بدون بصمة جهاز'; }
    elseif ($device['status'] === 'pending') {
        $deviceAuditNote = ' — من جهاز بانتظار اعتماد المدير';
    }
    $deviceIdNote = $device === null ? '' : (string)$device['id'];
    $deviceStatusNote = $device === null ? 'missing' : $device['status'];
    audit((int)$user['id'],
          ($type === 'check_in' ? 'تسجيل حضور' : 'تسجيل انصراف') . ' — ' . $branchName
              . ($distance === null ? '' : ' — على بعد ' . round($distance) . ' متر')
              . ($inside === true ? ' (داخل النطاق)' : ($inside === false ? ' (خارج النطاق)' : ''))
              . ($status === 'pending' ? ' — بانتظار الاعتماد' : '')
              . ($isLate ? ' — متأخر' : '') . ($isEarly ? ' — انصراف مبكر' : '')
              . ($photoPath !== null ? ' — مع سيلفي' : '')
              . $deviceAuditNote,
          'attendance_record', $id,
          'branch:' . $branchName . ';lat:' . $lat . ';lng:' . $lng
              . ';photo:' . ($photoPath !== null ? '1' : '0')
              . ';device_id:' . $deviceIdNote
              . ';device_status:' . $deviceStatusNote . ';');
    txCommit();
    $row = qOne(attendanceSelectSql() . ' WHERE a.id = ?', [$id]);
    out([
        'record' => shapeAttendance($row),
        'state' => attendanceState($user),
    ]);
}

function actionAttendanceCheckin($user)  { actionAttendanceRecord($user, 'check_in'); }
function actionAttendanceCheckout($user) { actionAttendanceRecord($user, 'check_out'); }

/** Employees visible on the attendance board for this user. */
function attendanceRoster($user)
{
    if (isOwner($user)) {
        $rows = qAll('SELECT u.id, u.name, r.code AS role_code FROM users u
                      JOIN roles r ON r.id = u.role_id WHERE u.is_active = 1 ORDER BY u.id');
    } elseif (isSupervisor($user) && !empty($user['branch_ids'])) {
        $rows = qAll('SELECT DISTINCT u.id, u.name, r.code AS role_code FROM users u
                      JOIN roles r ON r.id = u.role_id
                      LEFT JOIN user_branches ub ON ub.user_id = u.id
                      WHERE u.is_active = 1 AND (u.id = ? OR ub.branch_id IN ('
                      . inPlaceholders($user['branch_ids']) . ')) ORDER BY u.id',
                     array_merge([(int)$user['id']], $user['branch_ids']));
    } else {
        $rows = qAll('SELECT u.id, u.name, r.code AS role_code FROM users u
                      JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [(int)$user['id']]);
    }
    $links = [];
    foreach (qAll('SELECT user_id, branch_id FROM user_branches ORDER BY branch_id') as $r) {
        $links[(int)$r['user_id']][] = (string)(int)$r['branch_id'];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => sid($r['id']), 'name' => (string)$r['name'],
            'role' => (string)$r['role_code'],
            'branchIds' => isset($links[(int)$r['id']]) ? $links[(int)$r['id']] : [],
        ];
    }
    return $out;
}

function actionAttendanceList($user)
{
    requirePerm($user, 'attendance.view');
    $g = $_GET;
    $month = isset($g['month']) ? trim((string)$g['month']) : '';
    if ($month !== '' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
        failValidation('الشهر غير صالح');
    }
    $date = vDate($g, ['date'], 'التاريخ', false, null);
    $from = vDate($g, ['from'], 'من تاريخ', false, null);
    $to = vDate($g, ['to'], 'إلى تاريخ', false, null);
    if ($month !== '') {
        $from = $month . '-01';
        $to = date('Y-m-t', strtotime($from));
    } elseif ($date !== null) {
        $from = $date; $to = $date;
    }
    if ($from === null) { $from = date('Y-m-01'); }
    if ($to === null) { $to = date('Y-m-d'); }
    if ($from > $to) { failValidation('تاريخ البداية بعد تاريخ النهاية'); }
    $branchId = vInt($g, ['branch_id', 'branchId'], 'الفرع', false, 1);
    $userId = vInt($g, ['user_id', 'userId'], 'الموظف', false, 1);

    $roster = attendanceRoster($user);
    $rosterIds = [];
    foreach ($roster as $r) { $rosterIds[] = (int)$r['id']; }

    $where = ['DATE(a.recorded_at) BETWEEN ? AND ?'];
    $params = [$from, $to];
    if (!isOwner($user)) {
        // Supervisor: roster scope. Maintenance/others: own records only
        // (roster already collapses to self for them).
        $where[] = 'a.user_id IN (' . inPlaceholders($rosterIds) . ')';
        $params = array_merge($params, $rosterIds);
        if (isSupervisor($user) && !empty($user['branch_ids'])) {
            $where[] = '(a.branch_id IN (' . inPlaceholders($user['branch_ids'])
                . ') OR a.user_id = ? OR a.branch_id IS NULL)';
            $params = array_merge($params, $user['branch_ids'], [(int)$user['id']]);
        }
    }
    if ($branchId !== null) { $where[] = 'a.branch_id = ?'; $params[] = $branchId; }
    if ($userId !== null) { $where[] = 'a.user_id = ?'; $params[] = $userId; }

    $records = [];
    foreach (qAll(attendanceSelectSql() . ' WHERE ' . implode(' AND ', $where)
                  . ' ORDER BY a.recorded_at DESC, a.id DESC LIMIT 2000', $params) as $r) {
        $records[] = shapeAttendance($r);
    }
    $settings = settingsValues();
    out([
        'records' => $records,
        'employees' => $roster,
        'from' => $from, 'to' => $to,
        'lateAfter' => $settings['attendance_late_after'],
        'earlyBefore' => $settings['attendance_early_leave_before'],
        'selfieRequired' => $settings['attendance_selfie_required'] === '1',
        'serverTime' => date('Y-m-d H:i:s'),
    ]);
}

function actionAttendanceApprove($user, $approve)
{
    $b = body();
    $id = vInt($b, ['id', 'record_id', 'recordId'], 'سجل الحضور', true, 1);
    txBegin();
    $rec = qOne('SELECT a.*, u.name AS user_name, br.name AS branch_name
                 FROM attendance_records a
                 JOIN users u ON u.id = a.user_id
                 LEFT JOIN branches br ON br.id = a.branch_id
                 WHERE a.id = ? FOR UPDATE', [$id]);
    if ($rec === null) { failNotFound('سجل الحضور غير موجود'); }
    if ((int)$rec['user_id'] === (int)$user['id']) {
        failForbidden('لا يمكنك اعتماد تسجيلك بنفسك');
    }
    $canApprove = isOwner($user) || hasPerm($user, 'attendance.manage');
    if (!$canApprove) { failForbidden('اعتماد الحضور متاح للمالك فقط'); }
    if ($rec['status'] !== 'pending') {
        failConflict('هذا السجل ليس بانتظار الاعتماد');
    }
    $newStatus = $approve ? 'approved' : 'rejected';
    q('UPDATE attendance_records SET status = ?, approved_by = ?, approved_at = NOW() WHERE id = ?',
      [$newStatus, (int)$user['id'], $id]);
    audit((int)$user['id'],
          ($approve ? 'اعتماد' : 'رفض') . ' '
              . ($rec['type'] === 'check_in' ? 'حضور' : 'انصراف')
              . ' ' . $rec['user_name'] . ' — ' . sstr($rec['branch_name']),
          'attendance_record', $id, null);
    txCommit();
    out(['id' => (string)$id, 'status' => $newStatus]);
}

function actionAttendanceApproveYes($user) { actionAttendanceApprove($user, true); }
function actionAttendanceReject($user)     { actionAttendanceApprove($user, false); }

/* ------------------------------------------------------------------ TEST data cleanup */

/** Owner-only one-off cleanup of TEST operational data (approved by Ahmed
 *  2026-12-14). Guarded by owner role + exact confirmation string.
 *  Keeps branches, users/permissions, settings, car plate 956 and driver
 *  Mahmoud Mohamed. Aborts untouched if real-looking data beyond the
 *  known TEST inventory is found (bookings, maintenance, car files,
 *  settlements, non-TEST cars). Non-TEST drivers other than Mahmoud are
 *  KEPT and reported, never deleted silently. */
function actionAdminCleanupTestData($user)
{
    requireOwner($user);
    $b = body();
    if ((string)inp($b, ['confirm'], '') !== 'CLEANUP_TEST_DATA') {
        failValidation('يلزم تأكيد صريح لتنظيف بيانات التجربة');
    }
    $tableExists = function ($t) {
        return qVal('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]) !== null;
    };
    $count = function ($t) use ($tableExists) {
        return $tableExists($t) ? (int)qVal("SELECT COUNT(*) FROM `$t`") : 0;
    };
    // Preflight guards: real-looking data beyond TEST inventory => abort.
    if ($tableExists('bookings')) {
        $realBookings = (int)qVal("SELECT COUNT(*) FROM bookings
            WHERE client_name NOT LIKE '%TEST%' AND COALESCE(notes,'') NOT LIKE '%TEST%'");
        if ($realBookings > 0) {
            failConflict('التنضيف اتوقف: فيه حجوزات ليس موسومة TEST');
        }
    }
    foreach (['maintenance_records', 'maintenance_schedules',
              'car_attachments', 'car_violations', 'car_fuel_entries',
              'driver_settlements', 'receivable_payments',
              'receivable_statements', 'trip_ratings'] as $t) {
        if ($count($t) > 0) {
            failConflict('التنضيف اتوقف: فيه بيانات في ' . $t . ' ليس ضمن بيانات التجربة المعروفة');
        }
    }
    $keepCar = qOne("SELECT id FROM cars WHERE plate = '956'");
    if ($keepCar === null) { failConflict('التنضيف اتوقف: عربية 956 ليس موجودة'); }
    $keepDriver = qOne("SELECT id FROM drivers WHERE name = 'Mahmoud Mohamed'");
    if ($keepDriver === null) { failConflict('التنضيف اتوقف: السواق Mahmoud Mohamed ليس موجود'); }
    $testCarIds = [];
    foreach (qAll('SELECT id, plate, model FROM cars WHERE id <> ?', [(int)$keepCar['id']]) as $c) {
        if (preg_match('/test|اختبار/iu', $c['plate'] . ' ' . $c['model'])) {
            $testCarIds[] = (int)$c['id'];
        } else {
            failConflict('التنضيف اتوقف: عربية ليس موسومة TEST: ' . $c['plate']);
        }
    }
    $testDriverIds = [];
    $keptExtraDrivers = [];
    foreach (qAll('SELECT id, name FROM drivers WHERE id <> ?', [(int)$keepDriver['id']]) as $d) {
        if (preg_match('/test|اختبار/iu', $d['name'])) {
            $testDriverIds[] = (int)$d['id'];
        } else {
            $keptExtraDrivers[] = $d['name'];
        }
    }
    // Collect uploaded files to remove after commit.
    $files = [];
    if ($tableExists('shift_close_photos')) {
        foreach (qAll('SELECT photo_path FROM shift_close_photos') as $r) {
            $files[] = (string)$r['photo_path'];
        }
    }
    if ($tableExists('attendance_records')) {
        foreach (qAll("SELECT photo_path FROM attendance_records
                       WHERE photo_path IS NOT NULL AND photo_path <> ''") as $r) {
            $files[] = (string)$r['photo_path'];
        }
    }
    $deleted = [];
    $wipe = function ($t, $where = '', $params = []) use (&$deleted, $tableExists) {
        if (!$tableExists($t)) { $deleted[$t] = 0; return; }
        $st = q("DELETE FROM `$t`" . ($where === '' ? '' : ' WHERE ' . $where), $params);
        $deleted[$t] = $st->rowCount();
    };
    txBegin();
    foreach (['rating_attempts', 'rating_links', 'tracking_attempts', 'tracking_links',
              'fleet_location_pings', 'bookings', 'shift_close_photos', 'trip_flags',
              'odometer_alerts', 'alerts', 'movement_collection_edits',
              'movement_payments', 'receivables', 'commission_adjustments',
              'shift_expenses', 'custody_handovers', 'safe_withdrawals'] as $t) {
        $wipe($t);
    }
    if ($tableExists('movements')) {
        q('UPDATE movements SET parent_movement_id = NULL, carried_from_shift_id = NULL');
    }
    $wipe('movements');
    $wipe('shifts');
    $wipe('attendance_records');
    $wipe('user_devices', "status = 'pending'");
    $wipe('login_attempts');
    $deleted['test_cars'] = 0;
    foreach ($testCarIds as $id) {
        $deleted['test_cars'] += q('DELETE FROM cars WHERE id = ?', [$id])->rowCount();
    }
    $deleted['test_drivers'] = 0;
    foreach ($testDriverIds as $id) {
        $deleted['test_drivers'] += q('DELETE FROM drivers WHERE id = ?', [$id])->rowCount();
    }
    audit((int)$user['id'], 'تنضيف بيانات التجربة TEST وتصفير العهدة والمستحقات',
          'admin', null,
          'cleanup_test_data:' . json_encode($deleted)
          . ';kept_extra_drivers:' . implode(',', $keptExtraDrivers) . ';');
    txCommit();
    // Remove uploaded TEST files (inside uploads/ only).
    $filesDeleted = 0;
    foreach ($files as $p) {
        $rel = ltrim(str_replace('\\', '/', $p), '/');
        if (strpos($rel, 'uploads/') !== 0) { continue; }
        $full = __DIR__ . '/' . $rel;
        if (is_file($full) && @unlink($full)) { $filesDeleted++; }
    }
    // Reset auto-increment on emptied tables (DDL: after commit).
    foreach (['shifts', 'movements', 'movement_payments', 'movement_collection_edits',
              'alerts', 'shift_expenses', 'commission_adjustments', 'custody_handovers',
              'safe_withdrawals', 'receivables', 'attendance_records',
              'shift_close_photos', 'trip_flags', 'odometer_alerts',
              'tracking_links', 'rating_links', 'fleet_location_pings'] as $t) {
        if ($tableExists($t)) {
            try { q("ALTER TABLE `$t` AUTO_INCREMENT = 1"); } catch (Throwable $ignored) { }
        }
    }
    out(['deleted' => $deleted, 'filesDeleted' => $filesDeleted,
         'keptExtraDrivers' => $keptExtraDrivers]);
}

/* ------------------------------------------------------------------ dispatch */

$action = isset($_GET['action']) ? (string)$_GET['action'] : '';
$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string)$_SERVER['REQUEST_METHOD']) : 'GET';

$publicGetActions = ['track.view', 'rate.view'];
$publicPostActions = ['rate.submit'];
$getActions = ['auth.me', 'bootstrap', 'reports.data', 'audit.list',
               'attendance.status', 'attendance.list', 'attendance.photo',
               'shifts.close_photo', 'bookings.availability', 'fleet.live',
               'qr.history', 'cars.file', 'cars.file_attachment',
               'reports.profitability', 'reports.demand',
               'reports.morning',
               'receivables.statement'];
$postActions = [
    'auth.login', 'auth.logout', 'auth.change_password',
    'users.create', 'users.update', 'users.assign_branches', 'users.reset_password', 'users.set_active',
    'branches.create', 'branches.update',
    'cars.create', 'cars.update', 'cars.set_status',
    'cars.file_upload', 'cars.file_delete',
    'cars.violation_create', 'cars.violation_update',
    'cars.violation_delete',
    'cars.fuel_create', 'cars.fuel_update', 'cars.fuel_delete',
    'drivers.create', 'drivers.update',
    'shifts.open', 'shifts.close', 'shifts.confirm_handover',
    'movements.create', 'movements.close', 'movements.cancel',
    'movements.edit_collection', 'movements.correct_km',
    'alerts.acknowledge', 'alerts.resolve',
    'trip_flags.review', 'trip_flags.dismiss',
    'devices.approve', 'devices.block',
    'bookings.create', 'bookings.update', 'bookings.assign',
    'bookings.status', 'bookings.dispatch', 'bookings.convert',
    'fleet.ping', 'tracking.generate', 'tracking.revoke',
    'ratings.generate', 'ratings.revoke', 'ratings.comment_moderate',
    'expenses.save', 'commission.adjust', 'commission.reset',
    'safe.withdraw', 'receivables.pay',
    'receivables.statement_generate', 'receivables.statement_sent',
    'driver_settlements.create',
    'maintenance.create', 'maintenance.schedule_create',
    'maintenance.schedule_update', 'maintenance.schedule_delete',
    'maintenance.schedule_seed_defaults',
    'maintenance.car_service_update', 'settings.update',
    'branches.location',
    'attendance.checkin', 'attendance.checkout',
    'attendance.approve', 'attendance.reject', 'admin.cleanup_test_data',
];

try {
    if (in_array($action, $publicGetActions, true)) {
        // Unauthenticated token-only public views: Feature 15 tracking
        // (track.view) and Feature 16 rating page (rate.view) — strict
        // whitelist payloads, rate-limited per IP.
        if ($method !== 'GET') { fail(405, 'method_not_allowed', 'طريقة الطلب غير مسموحة'); }
        if ($action === 'rate.view') { actionRateView(); }
        actionTrackView();
    } elseif (in_array($action, $publicPostActions, true)) {
        // Feature 16: token-only public rating submit (rate.submit) —
        // no login and no CSRF session exists for the client; the
        // unguessable token + per-IP rate limit + one-rating-per-trip
        // unique keys are the protection.
        if ($method !== 'POST') { fail(405, 'method_not_allowed', 'طريقة الطلب غير مسموحة'); }
        actionRateSubmit();
    } elseif (in_array($action, $getActions, true)) {
        if ($method !== 'GET') { fail(405, 'method_not_allowed', 'طريقة الطلب غير مسموحة'); }
        $user = requireAuth();
        ensureV18Schema();
        if ($action === 'auth.me') {
            out(['user' => userPayload($user), 'csrf' => $_SESSION['csrf']]);
        } elseif ($action === 'bootstrap') {
            actionBootstrap($user);
        } elseif ($action === 'reports.data') {
            actionReportsData($user);
        } elseif ($action === 'reports.profitability') {
            actionReportsProfitability($user);
        } elseif ($action === 'reports.demand') {
            actionReportsDemand($user);
        } elseif ($action === 'reports.morning') {
            actionReportsMorning($user);
        } elseif ($action === 'attendance.status') {
            actionAttendanceStatus($user);
        } elseif ($action === 'attendance.list') {
            actionAttendanceList($user);
        } elseif ($action === 'attendance.photo') {
            actionAttendancePhoto($user);
        } elseif ($action === 'shifts.close_photo') {
            actionShiftClosePhoto($user);
        } elseif ($action === 'bookings.availability') {
            actionBookingsAvailability($user);
        } elseif ($action === 'fleet.live') {
            actionFleetLive($user);
        } elseif ($action === 'qr.history') {
            actionQrHistory($user);
        } elseif ($action === 'cars.file') {
            actionCarsFile($user);
        } elseif ($action === 'cars.file_attachment') {
            actionCarsFileAttachment($user);
        } elseif ($action === 'receivables.statement') {
            actionReceivablesStatement($user);
        } else {
            actionAuditList($user);
        }
    } elseif (in_array($action, $postActions, true)) {
        if ($method !== 'POST') { fail(405, 'method_not_allowed', 'طريقة الطلب غير مسموحة'); }
        if ($action === 'auth.login') {
            actionLogin();
        }
        $user = requireAuth();
        $csrfHeader = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? (string)$_SERVER['HTTP_X_CSRF_TOKEN'] : '';
        if ($csrfHeader === '' || !hash_equals((string)$_SESSION['csrf'], $csrfHeader)) {
            fail(403, 'csrf_failed', 'رمز الحماية غير صالح، حدّث الصفحة وحاول مرة أخرى');
        }
        ensureV18Schema();
        switch ($action) {
            case 'auth.logout':            actionLogout($user); break;
            case 'auth.change_password':   actionChangePassword($user); break;
            case 'users.create':           actionUsersCreate($user); break;
            case 'users.update':           actionUsersUpdate($user); break;
            case 'users.assign_branches':  actionUsersAssignBranches($user); break;
            case 'users.reset_password':   actionUsersResetPassword($user); break;
            case 'users.set_active':       actionUsersSetActive($user); break;
            case 'branches.create':        actionBranchesCreate($user); break;
            case 'branches.update':        actionBranchesUpdate($user); break;
            case 'cars.create':            actionCarsCreate($user); break;
            case 'cars.update':            actionCarsUpdate($user); break;
            case 'cars.set_status':        actionCarsSetStatus($user); break;
            case 'cars.file_upload':       actionCarsFileUpload($user); break;
            case 'cars.file_delete':       actionCarsFileDelete($user); break;
            case 'cars.violation_create':  actionCarsViolationCreate($user); break;
            case 'cars.violation_update':  actionCarsViolationUpdate($user); break;
            case 'cars.violation_delete':  actionCarsViolationDelete($user); break;
            case 'cars.fuel_create':       actionCarsFuelCreate($user); break;
            case 'cars.fuel_update':       actionCarsFuelUpdate($user); break;
            case 'cars.fuel_delete':       actionCarsFuelDelete($user); break;
            case 'drivers.create':         actionDriversCreate($user); break;
            case 'drivers.update':         actionDriversUpdate($user); break;
            case 'shifts.open':            actionShiftsOpen($user); break;
            case 'shifts.close':           actionShiftsClose($user); break;
            case 'shifts.confirm_handover': actionShiftsConfirmHandover($user); break;
            case 'movements.create':       actionMovementsCreate($user); break;
            case 'movements.close':        actionMovementsClose($user); break;
            case 'movements.cancel':       actionMovementsCancel($user); break;
            case 'movements.edit_collection': actionMovementsEditCollection($user); break;
            case 'movements.correct_km':   actionMovementsCorrectKm($user); break;
            case 'alerts.acknowledge':     actionAlertsAcknowledge($user); break;
            case 'alerts.resolve':         actionAlertsResolve($user); break;
            case 'trip_flags.review':      actionTripFlagsReview($user); break;
            case 'trip_flags.dismiss':     actionTripFlagsDismiss($user); break;
            case 'devices.approve':        actionDevicesApprove($user); break;
            case 'devices.block':          actionDevicesBlock($user); break;
            case 'bookings.create':        actionBookingsCreate($user); break;
            case 'bookings.update':        actionBookingsUpdate($user); break;
            case 'bookings.assign':        actionBookingsAssign($user); break;
            case 'bookings.status':        actionBookingsStatus($user); break;
            case 'bookings.dispatch':      actionBookingsDispatch($user); break;
            case 'bookings.convert':       actionBookingsConvert($user); break;
            case 'fleet.ping':             actionFleetPing($user); break;
            case 'tracking.generate':      actionTrackingGenerate($user); break;
            case 'tracking.revoke':        actionTrackingRevoke($user); break;
            case 'ratings.generate':       actionRatingsGenerate($user); break;
            case 'ratings.revoke':         actionRatingsRevoke($user); break;
            case 'ratings.comment_moderate': actionRatingsCommentModerate($user); break;
            case 'expenses.save':          actionExpensesSave($user); break;
            case 'commission.adjust':      actionCommissionAdjust($user); break;
            case 'commission.reset':       actionCommissionReset($user); break;
            case 'safe.withdraw':          actionSafeWithdraw($user); break;
            case 'receivables.pay':        actionReceivablesPay($user); break;
            case 'receivables.statement_generate': actionReceivablesStatementGenerate($user); break;
            case 'receivables.statement_sent': actionReceivablesStatementSent($user); break;
            case 'driver_settlements.create': actionDriverSettlementsCreate($user); break;
            case 'maintenance.create':     actionMaintenanceCreate($user); break;
            case 'maintenance.schedule_create': actionMaintenanceScheduleCreate($user); break;
            case 'maintenance.schedule_update': actionMaintenanceScheduleUpdate($user); break;
            case 'maintenance.schedule_delete': actionMaintenanceScheduleDelete($user); break;
            case 'maintenance.schedule_seed_defaults': actionMaintenanceScheduleSeedDefaults($user); break;
            case 'maintenance.car_service_update': actionMaintenanceCarServiceUpdate($user); break;
            case 'settings.update':        actionSettingsUpdate($user); break;
            case 'branches.location':      actionBranchesLocation($user); break;
            case 'attendance.checkin':     actionAttendanceCheckin($user); break;
            case 'attendance.checkout':    actionAttendanceCheckout($user); break;
            case 'attendance.approve':     actionAttendanceApproveYes($user); break;
            case 'attendance.reject':      actionAttendanceReject($user); break;
            case 'admin.cleanup_test_data': actionAdminCleanupTestData($user); break;
            default:                       fail(404, 'unknown_action', 'إجراء غير معروف');
        }
    } else {
        fail(404, 'unknown_action', 'إجراء غير معروف');
    }
} catch (PDOException $e) {
    if (db()->inTransaction()) {
        try { db()->rollBack(); } catch (Throwable $ignored) { /* nothing to roll back */ }
    }
    error_log('travitell api pdo error [' . $action . ']: ' . $e->getMessage());
    if ((string)$e->getCode() === '23000') {
        fail(409, 'conflict', 'تعارض مع بيانات موجودة بالفعل');
    }
    fail(500, 'server_error', 'حدث خطأ في الخادم، حاول مرة أخرى');
} catch (Throwable $e) {
    if (db()->inTransaction()) {
        try { db()->rollBack(); } catch (Throwable $ignored) { /* nothing to roll back */ }
    }
    error_log('travitell api error [' . $action . ']: ' . $e->getMessage());
    fail(500, 'server_error', 'حدث خطأ في الخادم، حاول مرة أخرى');
}
