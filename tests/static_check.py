#!/usr/bin/env python3
"""Static checks for Travitell backend (no PHP runtime available locally).
Checks: file presence, JS syntax via node --check, balanced braces/parens in PHP,
no hardcoded passwords, required API actions present in api.php and used by index.html,
schema tables present."""
import re, subprocess, sys, os

ROOT = os.path.join(os.path.dirname(__file__), '..')
PH = os.path.join(ROOT, 'public_html')
fails = []
def check(cond, msg):
    print(('PASS ' if cond else 'FAIL ') + msg)
    if not cond: fails.append(msg)

for f in ['index.html', 'api.php', 'install.php', 'schema.sql', '.htaccess', 'config.sample.php']:
    check(os.path.isfile(os.path.join(PH, f)), f'public_html/{f} exists')
check(os.path.isfile(os.path.join(ROOT, 'schema.sql')), 'schema.sql exists')

# JS syntax
html = open(os.path.join(PH, 'index.html'), encoding='utf-8').read()
scripts = re.findall(r'<script>(.*?)</script>', html, re.S)
for i, s in enumerate(scripts):
    p = f'/tmp/trav_scr{i}.js'
    open(p, 'w', encoding='utf-8').write(s)
    r = subprocess.run(['node', '--check', p], capture_output=True, text=True)
    check(r.returncode == 0, f'JS block {i} syntax' + ('' if r.returncode == 0 else ': ' + r.stderr[:200]))

# No role switcher / local-only mutations left
for bad in ['roleSelect', 'S.movements.push', 'S.shifts.push', 'set-role']:
    check(bad not in html, f'front-end free of {bad}')

# PHP balance + no hardcoded passwords
for f in ['api.php', 'install.php']:
    src = open(os.path.join(PH, f), encoding='utf-8').read()
    php_only = '\n'.join(re.findall(r'<\?php(.*?)(?:\?>|$)', src, re.S))
    # string/comment-aware strip
    out, i, n = [], 0, len(php_only)
    while i < n:
        c = php_only[i]
        if c in "'\"":
            q = c; i += 1
            while i < n and php_only[i] != q:
                if php_only[i] == '\\': i += 1
                i += 1
            i += 1; out.append("''")
        elif php_only.startswith('//', i) or c == '#':
            while i < n and php_only[i] != '\n': i += 1
        elif php_only.startswith('/*', i):
            j = php_only.find('*/', i + 2); i = n if j < 0 else j + 2
        else:
            out.append(c); i += 1
    stripped = ''.join(out)
    # alternative syntax (if:/foreach: ... endif;) uses no braces; account for it
    alt_open = len(re.findall(r'\b(?:if|foreach|while|for|switch)\s*\([^)]*\)\s*:', stripped))
    stripped = stripped.replace('endif;', '}').replace('endforeach;', '}').replace('endwhile;', '}').replace('endfor;', '}').replace('endswitch;', '}')
    stripped += '{' * alt_open
    for a, b in [('{', '}'), ('(', ')'), ('[', ']')]:
        check(stripped.count(a) == stripped.count(b), f'{f} balanced {a}{b} ({stripped.count(a)} vs {stripped.count(b)})')
    check('password_hash' in src or f == 'api.php', f'{f} uses password_hash where expected')
    check(not re.search(r"password\s*=\s*['\"][^'\"]{4,}['\"]", src, re.I), f'{f} no hardcoded password literal')

api = open(os.path.join(PH, 'api.php'), encoding='utf-8').read()
check('password_verify' in api, 'api.php uses password_verify')
check('prepare(' in api, 'api.php uses prepared statements')
check('X-CSRF-Token' in api or 'HTTP_X_CSRF_TOKEN' in api, 'api.php checks CSRF header')

actions = ['auth.login','auth.logout','auth.change_password','bootstrap','users.create','users.update',
 'users.assign_branches','users.reset_password','users.set_active','branches.create','branches.update',
 'cars.create','cars.set_status','drivers.create','shifts.open','shifts.close','shifts.confirm_handover',
 'movements.create','movements.close','movements.cancel','expenses.save','commission.adjust',
 'commission.reset','safe.withdraw','receivables.pay','driver_settlements.create','maintenance.create',
 'settings.update']
for a in actions:
    check(a in api, f'api.php handles {a}')
    check(a in html, f'index.html calls {a}')

schema = open(os.path.join(ROOT, 'schema.sql'), encoding='utf-8').read()
for tbl in ['roles','permissions','role_permissions','users','user_permissions','user_branches','branches',
 'cars','drivers','shifts','movements','shift_expenses','commission_adjustments','custody_handovers',
 'safe_withdrawals','receivables','receivable_payments','driver_settlements','maintenance_records',
 'settings','audit_log','login_attempts']:
    check(re.search(r'CREATE TABLE( IF NOT EXISTS)?\s+`?' + tbl + r'`?', schema) is not None, f'schema has {tbl}')
check('utf8mb4' in schema, 'schema utf8mb4')
check('FOREIGN KEY' in schema, 'schema has FKs')

# MariaDB compatibility (Hostinger shared): no generated columns (MariaDB
# error 1901 when they reference FK columns), no CHECK/JSON/functional-index
# constructs; both schema copies byte-identical; one-open-shift rule lives
# in api.php instead of a generated-column unique key.
ph_schema = open(os.path.join(PH, 'schema.sql'), encoding='utf-8').read()
check(ph_schema == schema, 'public_html/schema.sql identical to root schema.sql')
for bad in ['GENERATED ALWAYS', 'open_key', 'CHECK (', 'utf8mb4_0900']:
    check(bad not in schema.upper() if bad.isupper() else bad not in schema,
          f'schema free of MariaDB-incompatible {bad}')
check(' JSON ' not in schema.upper() and 'JSON NOT' not in schema.upper()
      and 'old_json TEXT' in schema and 'new_json TEXT' in schema,
      'schema free of JSON type (old_json/new_json are TEXT snapshots)')
check("status = 'open'" in api and 'توجد وردية مفتوحة بالفعل' in api,
      'api.php enforces one open shift per branch/date/type')


# Logo assets present and referenced (login, sidebar, print header, favicon)
for f in ['logo.svg', 'logo-white.svg', 'logo.png', 'logo-white.png', 'favicon.png', 'favicon.ico']:
    check(os.path.isfile(os.path.join(PH, 'assets', f)), f'public_html/assets/{f} exists')
for ref in ['assets/logo.svg', 'assets/logo-white.svg', 'assets/favicon.ico', 'assets/favicon.png']:
    check(ref in html, f'index.html references {ref}')
check('data:image/svg+xml;base64,' in html, 'print download inlines logo (standalone file)')


# Master data (cars/drivers): default off for supervisors (seed view-only),
# but an explicit per-user grant by the manager must work — API requires the
# manage perm only (no requireOwner), front-end gates controls on ME.permissions.
for fn, perm in [('actionCarsCreate','cars.manage'),('actionCarsUpdate','cars.manage'),
                 ('actionCarsSetStatus','cars.manage'),('actionDriversCreate','drivers.manage'),
                 ('actionDriversUpdate','drivers.manage')]:
    body = api.split(f'function {fn}($user)',1)[-1].split('\nfunction ',1)[0]
    check(f"requirePerm($user, '{perm}')" in body and 'requireOwner($user)' not in body,
          f'{fn} requires {perm} only (manager grant works)')
sup_seed = schema.split("WHERE r.code = 'supervisor'")[0].rsplit('INSERT IGNORE INTO role_permissions',1)[-1]
check("'cars.view'" in sup_seed and "'drivers.view'" in sup_seed, 'supervisor seed keeps cars/drivers view')
check("'cars.manage'" not in sup_seed and "'drivers.manage'" not in sup_seed,
      'supervisor seed has no cars/drivers manage')
for gate in ['hasPerm("cars.manage")', 'hasPerm("drivers.manage")', 'ME.permissions']:
    check(gate in html, f'index.html gates master-data controls via {gate}')
check('data-act="add-car"' in html and 'data-act="add-driver"' in html,
      'add-car/add-driver controls still present for owner')

# Per-user permission management: manager opens/closes permissions per person.
for token in ['function permissionCatalog()', 'function rolePermissionsMap()',
              'function ownerOnlyPermissions()', "'permissionCatalog' => $permCatalog",
              "'rolePermissions'", "permissionOverrides", 'effectivePermissions((int)$r[\'id\']']:
    check(token in api, f'api.php bootstrap permission data: {token}')
check('صلاحيات المالك/المدير كاملة ولا يمكن إغلاق أي منها' in api,
      'api.php protects owner from locking himself out')
check('للمالك/المدير فقط ولا تُفتح لغيره' in api,
      'api.php rejects opening owner-only permissions for non-owners')
check('function permissionChangeNote' in api and 'perm_opened:' in api and 'perm_closed:' in api,
      'api.php audits exact permission changes')
check(api.count('permissionChangeNote($permChange)') >= 2,
      'users.create and users.update audit permission changes')
for token in ['data-act="user-permissions"', 'function userPermissionsModal',
              'function permissionTogglesHTML', 'PERM_GROUPS', 'OWNER_ONLY_PERMS',
              'مفتوحة فردياً', 'مقفولة فردياً', 'افتراضي الدور', 'للمالك فقط',
              'collectPerms("up")', 'collectPerms("nu")', 'payload.permissions',
              'S.permissionCatalog', 'S.rolePermissions', 'رجوع لافتراضي الدور']:
    check(token in html, f'index.html per-user permissions UI: {token}')
for group in ['المستخدمون','الفروع','السيارات','السائقون','الورديات والحركات',
              'العهدة والخزنة','المستحقات والتسويات','الصيانة','التقارير والتدقيق','الإعدادات']:
    check(group in html and group in api, f'permission group present in UI+API: {group}')


# Smart attendance (GPS check-in/out)
check('attendance_records' in schema and 'geofence_radius_m' in schema
      and 'latitude' in schema and 'longitude' in schema,
      'schema has attendance_records + branch geofence columns')
for perm in ['attendance.checkin', 'attendance.view', 'attendance.manage']:
    check(perm in schema and perm in api and perm in html,
          f'attendance permission wired in schema+api+ui: {perm}')
sup_seed = schema.split("WHERE r.code = 'supervisor'")[0].rsplit('INSERT IGNORE INTO role_permissions',1)[-1]
maint_seed = schema.split("WHERE r.code = 'maintenance'")[0].rsplit('INSERT IGNORE INTO role_permissions',1)[-1]
check("'attendance.checkin'" in sup_seed and "'attendance.view'" in sup_seed
      and "'attendance.manage'" not in sup_seed,
      'supervisor seed: attendance checkin+view, no manage')
check("'attendance.checkin'" in maint_seed and "'attendance.view'" in maint_seed,
      'maintenance seed: attendance checkin+view')
for token in ['function haversineM', 'function actionAttendanceRecord',
              'function actionAttendanceStatus', 'function actionAttendanceList',
              'function actionAttendanceApprove', 'function actionBranchesLocation',
              'attendance_late_after', 'attendance_early_leave_before',
              'خارج نطاق الفرع', 'لا يمكنك اعتماد تسجيلك بنفسك', 'function vCoord']:
    check(token in api, f'api.php attendance: {token}')
for act in ['attendance.status', 'attendance.list', 'attendance.checkin',
            'attendance.checkout', 'attendance.approve', 'attendance.reject',
            'branches.location']:
    check(act in api and act in html, f'attendance action wired api+ui: {act}')
for token in ['RENDER.attendance', 'navigator.geolocation', 'الحضور والانصراف',
              'تسجيل حضور', 'تسجيل انصراف', 'لوحة حضور النهاردة',
              'تسجيلات بانتظار الاعتماد', 'تقرير الشهر', 'استخدم موقعي الحالي',
              'mapUrl', 'attendance-']:
    check(token in html, f'index.html attendance UI: {token}')
check('الحضور والانصراف' in api, 'permission group present in UI+API: الحضور والانصراف')
mig_path = os.path.join(ROOT, 'migration-attendance.sql')
check(os.path.isfile(mig_path), 'migration-attendance.sql exists')
if os.path.isfile(mig_path):
    mig = open(mig_path, encoding='utf-8').read()
    for token in ['ADD COLUMN IF NOT EXISTS latitude',
                  'ADD COLUMN IF NOT EXISTS geofence_radius_m',
                  'CREATE TABLE IF NOT EXISTS attendance_records',
                  "('attendance.checkin'", "('attendance.manage'",
                  'attendance_late_after', 'INSERT IGNORE INTO role_permissions']:
        check(token in mig, f'migration-attendance.sql: {token}')


# Selfie check-in (photo required by default, management-only viewing)
check('photo_path' in schema and "('attendance_selfie_required', '1')" in schema,
      'schema has photo_path + selfie-required setting seed')
for token in ['function attendanceDecodePhoto', 'function attendanceSavePhoto',
              'function actionAttendancePhoto', 'getimagesizefromstring',
              'imagecreatefromstring', 'random_bytes(16)', 'uploads/attendance/',
              'attendance_selfie_required', 'attendance.photo',
              'يجب التقاط صورة', 'تظهر الصورة للإدارة فقط', "'photoUrl'",
              ';photo:', 'photo_view:1']:
    check(token in api, f'api.php selfie: {token}')
check("'photoPath'" not in api.split('function shapeAttendance')[1].split('function attendanceSelectSql')[0],
      'shapeAttendance never exposes stored photo_path')
for token in ['function attSelfieModal', 'getUserMedia', 'facingMode: "user"',
              'capture="user"', 'function attCompressImage', 'function attPhotoThumb',
              'data-att-photo', 'attSelfieReq', 'الصورة إجبارية عند الحضور والانصراف',
              'تظهر الصورة للإدارة فقط', 'photo: photo']:
    check(token in html, f'index.html selfie UI: {token}')
mig2_path = os.path.join(ROOT, 'migration-selfie.sql')
check(os.path.isfile(mig2_path), 'migration-selfie.sql exists')
if os.path.isfile(mig2_path):
    mig2 = open(mig2_path, encoding='utf-8').read()
    for token in ['ADD COLUMN IF NOT EXISTS photo_path',
                  "('attendance_selfie_required', '1')", 'INSERT IGNORE INTO settings']:
        check(token in mig2, f'migration-selfie.sql: {token}')
# PHP 8 fatal guard: no unparenthesized nested ternary (broke live 2026-12-09)
check(not re.search(r"\?[^?;\n]*\?[^;\n]*:[^;\n]*:", api),
      'api.php free of unparenthesized nested ternary')
ht = open(os.path.join(PH, '.htaccess'), encoding='utf-8').read()
check('camera=(self)' in ht and 'geolocation=(self)' in ht and 'microphone=()' in ht,
      '.htaccess Permissions-Policy allows self camera+geolocation')


# Feature 1: odometer-gap smart alert (warn-with-reason + owner alert record)
check(re.search(r'CREATE TABLE( IF NOT EXISTS)?\s+`?odometer_alerts`?', schema) is not None,
      'schema has odometer_alerts')
for col in ['movement_id', 'previous_movement_id', 'expected_km', 'actual_km', 'diff_km',
            'reason', "ENUM('open', 'acknowledged', 'resolved')", 'acknowledged_by',
            'resolved_by', 'resolution_note', 'uq_odometer_alerts_movement',
            'fk_odometer_alerts_movement', 'fk_odometer_alerts_car',
            'fk_odometer_alerts_shift', 'fk_odometer_alerts_supervisor']:
    check(col in schema, f'schema odometer_alerts: {col}')
for perm in ['alerts.view', 'alerts.manage']:
    check(perm in schema and perm in api and perm in html,
          f'odometer-alert permission wired in schema+api+ui: {perm}')
sup_seed = schema.split("WHERE r.code = 'supervisor'")[0].rsplit('INSERT IGNORE INTO role_permissions',1)[-1]
check("'alerts.view'" not in sup_seed and "'alerts.manage'" not in sup_seed,
      'supervisor seed has no alerts perms (owner-visible by default, grantable per user)')
for token in ['function previousClosedMovement', 'function odometerGap',
              'function requireOdometerGapReason', 'function createOdometerAlert',
              'function shapeOdometerAlert', 'function odometerAlertsForUser',
              'function actionAlertsAcknowledge', 'function actionAlertsResolve',
              "status = 'closed' AND km_in IS NOT NULL",
              'if ($prev === null) { return null; }',
              'if ($diff === 0.0) { return null; }',
              'odometer_gap_reason_required', "'odometerGap' => odometerGapPayload($gap)",
              "requirePerm($user, 'alerts.manage')",
              "if (!hasPerm($user, 'alerts.view')) { return []; }",
              "'odometerAlerts' => odometerAlertsForUser($user)",
              'LEFT JOIN odometer_alerts oa ON oa.movement_id = m.id',
              "'kmGap'", 'تنبيه فرق عداد', 'اطّلاع على تنبيه فرق عداد',
              'حل تنبيه فرق عداد', "'odometer_alert'"]:
    check(token in api, f'api.php odometer-gap: {token}')
check(api.count('createOdometerAlert($user, $shift, $car, $id, $gap, $gapReason)') == 2,
      'odometer alert created from both movements.create and movements.close')
check('SELECT id FROM odometer_alerts WHERE movement_id = ?' in api,
      'movements.close never duplicates an existing odometer alert')
for act in ['alerts.acknowledge', 'alerts.resolve']:
    check(act in api and act in html, f'odometer-alert action wired api+ui: {act}')
for token in ['odometerAlerts', 'mvGapReason', 'cmGapReason', 'odometer_gap_reason',
              'odometer_gap_reason_required', 'سبب فرق العداد (إجباري)',
              'تنبيهات فرق العداد', 'فرق عداد ', 'm.kmGap', 'signedKm',
              'data-act="ack-odometer-alert"', 'data-act="resolve-odometer-alert"',
              'hasPerm("alerts.view")', 'hasPerm("alerts.manage")',
              'عرض تنبيهات فرق العداد',
              'اعتماد وحل تنبيهات فرق العداد']:
    check(token in html, f'index.html odometer-gap UI: {token}')
check('فرق كيلومترات غير مُسجل' not in html,
      'derived client-side gap alert replaced by persistent odometer alerts')
mig1_path = os.path.join(ROOT, 'migration-01-odometer-alerts.sql')
check(os.path.isfile(mig1_path), 'migration-01-odometer-alerts.sql exists')
if os.path.isfile(mig1_path):
    mig1 = open(mig1_path, encoding='utf-8').read()
    for token in ['CREATE TABLE IF NOT EXISTS odometer_alerts',
                  'uq_odometer_alerts_movement', "('alerts.view'",
                  "('alerts.manage'", 'INSERT IGNORE INTO permissions',
                  'INSERT IGNORE INTO role_permissions']:
        check(token in mig1, f'migration-01-odometer-alerts.sql: {token}')
    check('GENERATED ALWAYS' not in mig1.upper(),
          'migration-01 free of generated columns (MariaDB-safe)')


# Feature 2: fake-trip detection (flag-only, owner review)
check(re.search(r'CREATE TABLE( IF NOT EXISTS)?\s+`?trip_flags`?', schema) is not None,
      'schema has trip_flags')
for col in ['movement_id', 'related_movement_id', 'driver_id', 'flag_type',
            "ENUM('price_below_minimum', 'impossible_duration', 'duplicate_receipt')",
            'details', 'metric_value', 'threshold_value',
            "ENUM('open', 'reviewed', 'dismissed')", 'reviewed_by', 'review_note',
            'uq_trip_flags_movement_type', 'fk_trip_flags_movement',
            'fk_trip_flags_related_movement', 'fk_trip_flags_driver',
            'fk_trip_flags_shift', 'fk_trip_flags_supervisor']:
    check(col in schema, f'schema trip_flags: {col}')
check('uq_movements_receipt_no' not in schema
      and 'idx_movements_receipt_no' in schema,
      'schema receipt_no indexed, not unique (duplicate is flagged, not blocked)')
for perm in ['trip_flags.view', 'trip_flags.manage']:
    check(perm in schema and perm in api and perm in html,
          f'trip-flag permission wired in schema+api+ui: {perm}')
sup_seed = schema.split("WHERE r.code = 'supervisor'")[0].rsplit('INSERT IGNORE INTO role_permissions',1)[-1]
check("'trip_flags.view'" not in sup_seed and "'trip_flags.manage'" not in sup_seed,
      'supervisor seed has no trip_flags perms (owner-visible by default, grantable per user)')
for token in ['function tripFlagTypeAr', 'function timeToMinutes',
              'function createTripFlag', 'function detectTripFlags',
              'function shapeTripFlag', 'function tripFlagsForUser',
              'function actionTripFlagsSetStatus', 'function actionTripFlagsReview',
              'function actionTripFlagsDismiss',
              "'price_below_minimum'", "'impossible_duration'", "'duplicate_receipt'",
              'trip_flag_min_price_egp', 'trip_flag_max_speed_kmh',
              "if ($tripType === 'paid' && $minPrice > 0",
              'if ($duration <= 0)', 'if ($speed > $maxSpeed)',
              "status <> 'cancelled'", "WHERE movement_id = ? AND flag_type = ?",
              "if ($existing['status'] === 'open')",
              "requirePerm($user, 'trip_flags.manage')",
              "if (!hasPerm($user, 'trip_flags.view')) { return []; }",
              "'tripFlags' => tripFlagsForUser($user)",
              'LEFT JOIN (SELECT movement_id, COUNT(*) AS flag_count',
              "shapeMovement($r, false,",
              "shapeMovement($r, true, hasPerm($user, 'trip_flags.view'),",
              "'tripFlagIds' => $tripFlagIdsOut", "'trip_flag'",
              'تنبيه رحلة مشبوهة', 'سعر أقل من الحد الأدنى',
              'مدة غير منطقية للمسافة', 'رقم إيصال مكرر',
              'قد تكون رحلة عبر منتصف الليل']:
    check(token in api, f'api.php fake-trip: {token}')
check(api.count('= detectTripFlags($user, $shift, $car') == 3,
      'trip-flag detection runs on movements.create, movements.close and bookings.convert')
check('], false);' in api and '], true);' in api,
      'detection: duplicate-only at create (false), all rules at close (true)')
check('checkReceiptUnique' not in api,
      'duplicate receipt no longer blocks movement create/close (flag-only)')
for act in ['trip_flags.review', 'trip_flags.dismiss']:
    check(act in api and act in html, f'trip-flag action wired api+ui: {act}')
for token in ['tripFlags', 'm.tripFlags', 'رحلة مشبوهة', 'تنبيهات الرحلات المشبوهة',
              'function tripFlagHTML', 'function tripFlagNoteModal', 'TRIP_FLAG_STATUS',
              'data-act="review-trip-flag"', 'data-act="dismiss-trip-flag"',
              'hasPerm("trip_flags.view")', 'hasPerm("trip_flags.manage")',
              'عرض تنبيهات الرحلات المشبوهة', 'مراجعة واستبعاد تنبيهات الرحلات المشبوهة',
              'setTripMinPrice', 'setTripMaxSpeed', 'tripFlagMinPrice', 'tripFlagMaxSpeed',
              'f.movementStatus', 'حركة ملغاة',
              'الحد الأدنى لسعر الرحلة', 'أقصى سرعة متوسطة (كم/ساعة)']:
    check(token in html, f'index.html fake-trip UI: {token}')
check("('trip_flag_min_price_egp', '0')" in schema
      and "('trip_flag_max_speed_kmh', '140')" in schema,
      'schema seeds trip-flag thresholds (min price off at 0, max speed 140)')
mig2f_path = os.path.join(ROOT, 'migration-02-fake-trip-detection.sql')
check(os.path.isfile(mig2f_path), 'migration-02-fake-trip-detection.sql exists')
if os.path.isfile(mig2f_path):
    mig2f = open(mig2f_path, encoding='utf-8').read()
    for token in ['CREATE TABLE IF NOT EXISTS trip_flags',
                  'uq_trip_flags_movement_type', "('trip_flags.view'",
                  "('trip_flags.manage'", 'INSERT IGNORE INTO permissions',
                  'INSERT IGNORE INTO role_permissions',
                  'ADD INDEX IF NOT EXISTS idx_movements_receipt_no',
                  'DROP INDEX IF EXISTS uq_movements_receipt_no',
                  "('trip_flag_min_price_egp', '0')",
                  "('trip_flag_max_speed_kmh', '140')",
                  'INSERT IGNORE INTO settings']:
        check(token in mig2f, f'migration-02-fake-trip-detection.sql: {token}')
    check('GENERATED ALWAYS' not in mig2f.upper(),
          'migration-02 free of generated columns (MariaDB-safe)')


# Feature 3: shift-close photos (counted cash + revenue sheet, required by default)
check(re.search(r'CREATE TABLE( IF NOT EXISTS)?\s+`?shift_close_photos`?', schema) is not None,
      'schema has shift_close_photos')
for col in ['shift_id', 'branch_id', 'supervisor_id',
            "ENUM('cash', 'revenue_sheet')", 'photo_path', 'uploaded_by',
            'uq_shift_close_photos_shift_kind', 'fk_shift_close_photos_shift',
            'fk_shift_close_photos_branch', 'fk_shift_close_photos_supervisor',
            'fk_shift_close_photos_uploaded_by']:
    check(col in schema, f'schema shift_close_photos: {col}')
check("('shift_close_photos_required', '1')" in schema,
      'schema seeds shift-close photos required by default')
for token in ['function shiftClosePhotoKindAr', 'function canViewShiftClosePhotos',
              'function shapeShiftClosePhotos', 'function shiftCloseDecodePhoto',
              'function shiftCloseSavePhoto', 'function actionShiftClosePhoto',
              'shift_close_photos_required', 'uploads/shift-close/',
              'shifts.close_photo', "'closePhotos'",
              "hasPerm($user, 'custody.view')",
              "in_array((int)$shift['branch_id'], $user['branch_ids'], true)",
              'يجب تصوير', 'قبل إغلاق الوردية',
              "'cash_photo', 'cashPhoto'", "'revenue_sheet_photo', 'revenueSheetPhoto'",
              'INSERT INTO shift_close_photos', "'shift_close_photo'",
              'close_photos:', 'صور إغلاق الوردية تظهر للمالك ومشرف الوردية',
              'صورة النقدية المعدودة', 'صورة كشف الإيراد',
              "'shiftClosePhotosRequired'"]:
    check(token in api, f'api.php shift-close photos: {token}')
check(api.index('shiftCloseDecodePhoto(') < api.index("UPDATE shifts SET status = 'closed'"),
      'close photos validated before the shift is closed (missing required photo keeps it open)')
check("'photoPath'" not in api.split('function shapeShiftClosePhotos')[1].split('function shiftCloseDecodePhoto')[0],
      'shapeShiftClosePhotos never exposes stored photo_path')
check('shifts.close_photo' in api and 'closePhotos' in html,
      'shift-close photo action wired api+ui')
for token in ['function scCaptureModal', 'function scCompressImage',
              'function closePhotoThumbsHTML', 'canViewClosePhotos',
              'facingMode: "environment"', 'capture="environment"',
              '1200 / Math.max', 'data-close-photo', 'data-sc-capture', 'data-sc-file',
              'cash_photo: cashPhoto', 'revenue_sheet_photo: sheetPhoto',
              'shiftClosePhotosRequired', 'setShiftClosePhotosReq',
              'صور إغلاق الوردية إجبارية', 'صورة النقدية المعدودة (العهدة)',
              'صورة كشف الإيراد', 'صور إغلاق الوردية',
              'لا توجد صور إغلاق مسجلة لهذه الوردية',
              'صور إغلاق الورديات المقفلة',
              'لا توجد ورديات مقفلة بعد',
              'يجب تصوير النقدية المعدودة وكشف الإيراد قبل إغلاق الوردية',
              'hasPerm("custody.view")']:
    check(token in html, f'index.html shift-close photos UI: {token}')
mig3_path = os.path.join(ROOT, 'migration-03-shift-close-photos.sql')
check(os.path.isfile(mig3_path), 'migration-03-shift-close-photos.sql exists')
if os.path.isfile(mig3_path):
    mig3 = open(mig3_path, encoding='utf-8').read()
    for token in ['CREATE TABLE IF NOT EXISTS shift_close_photos',
                  'uq_shift_close_photos_shift_kind',
                  "ENUM('cash', 'revenue_sheet')",
                  "('shift_close_photos_required', '1')",
                  'INSERT IGNORE INTO settings']:
        check(token in mig3, f'migration-03-shift-close-photos.sql: {token}')
    check('GENERATED ALWAYS' not in mig3.upper(),
          'migration-03 free of generated columns (MariaDB-safe)')


# Feature 4: device fingerprint per employee (first auto-approved, later
# pending-but-allowed + owner alert, blocked denied at login/attendance)
check(re.search(r'CREATE TABLE( IF NOT EXISTS)?\s+`?user_devices`?', schema) is not None,
      'schema has user_devices')
for col in ['user_id', 'device_uuid_hash CHAR(64)', 'user_agent', 'platform', 'screen',
            "ENUM('approved', 'pending', 'blocked')", 'seen_count', 'last_ip',
            'first_seen_at', 'last_seen_at', 'approved_by', 'approved_at',
            'blocked_by', 'blocked_at', 'uq_user_devices_user_hash',
            'fk_user_devices_user', 'fk_user_devices_approved_by',
            'fk_user_devices_blocked_by', 'user_device_id', 'device_status',
            'idx_attendance_user_device', 'fk_attendance_user_device']:
    check(col in schema, f'schema user_devices/attendance: {col}')
check(schema.index('CREATE TABLE IF NOT EXISTS user_devices')
      < schema.index('CREATE TABLE IF NOT EXISTS attendance_records'),
      'user_devices defined before attendance_records FK references it')
for perm in ['devices.view', 'devices.manage']:
    check(perm in schema and perm in api and perm in html,
          f'device permission wired in schema+api+ui: {perm}')
sup_seed = schema.split("WHERE r.code = 'supervisor'")[0].rsplit('INSERT IGNORE INTO role_permissions',1)[-1]
maint_seed = schema.split("WHERE r.code = 'maintenance'")[0].rsplit('INSERT IGNORE INTO role_permissions',1)[-1]
check("'devices.view'" not in sup_seed and "'devices.manage'" not in sup_seed
      and "'devices.view'" not in maint_seed and "'devices.manage'" not in maint_seed,
      'supervisor/maintenance seeds have no devices perms (owner default, grantable per user)')
for token in ['function deviceStatusAr', 'function deviceFingerprintFromBody',
              'function registerUserDevice', 'function shapeUserDevice',
              'function deviceScopeUserIds', 'function userDevicesForUser',
              'function actionDevicesSetStatus', 'function actionDevicesApprove',
              'function actionDevicesBlock',
              "hash('sha256', $fp['uuid'])",
              "'/^[A-Za-z0-9_-]{8,128}$/'",
              'SELECT id FROM users WHERE id = ? FOR UPDATE',
              'WHERE user_id = ? AND device_uuid_hash = ? FOR UPDATE',
              "$status = $isFirst ? 'approved' : 'pending';",
              "fail(403, 'device_blocked'",
              'هذا الجهاز محظور من الإدارة',
              'تسجيل أول جهاز للموظف واعتماده تلقائياً',
              'جهاز جديد للموظف بانتظار اعتماد المدير',
              'محاولة ',
              "requirePerm($user, 'devices.manage')",
              "if (!hasPerm($user, 'devices.view')) { return []; }",
              "'userDevices' => userDevicesForUser($user)",
              "FIELD(ud.status, 'pending', 'approved', 'blocked')",
              "r.code <> \\'owner\\'",
              'أجهزة هذا الموظف خارج نطاق صلاحياتك',
              'لا يمكنك حظر الجهاز الذي تستخدمه الآن',
              'اعتماد جهاز موظف', 'حظر جهاز موظف', "'user_device'",
              'from_status:', 'to_status:',
              "deviceFingerprintFromBody($b), 'login')",
              "deviceFingerprintFromBody($b), 'attendance')",
              "$_SESSION['user_device_id']",
              "'device' => $deviceOut",
              'device_status:', 'من جهاز بانتظار اعتماد المدير',
              'بدون بصمة جهاز', 'user_device_id, device_status',
              'LEFT JOIN user_devices ud ON ud.id = a.user_device_id',
              "'userDeviceId'", "'deviceStatus'", "'deviceCurrentStatus'",
              'Honest limit: this is a browser fingerprint']:
    check(token in api, f'api.php device fingerprint: {token}')
check(api.count('registerUserDevice((int)') == 2,
      'device registered on both login and attendance record')
check(api.index("deviceFingerprintFromBody($b), 'login')")
      < api.index("$_SESSION['user_id'] = (int)$row['id'];"),
      'blocked device denied before any login session is created')
check(api.index("deviceFingerprintFromBody($b), 'attendance')")
      < api.index('INSERT INTO attendance_records'),
      'blocked device denied before the attendance record is inserted')
check('device_uuid_hash' not in api.split('function shapeUserDevice')[1].split('function deviceScopeUserIds')[0],
      'shapeUserDevice never exposes the stored UUID hash')
for act in ['devices.approve', 'devices.block']:
    check(act in api and act in html, f'device action wired api+ui: {act}')
for token in ['function deviceFingerprint', 'function newDeviceUuid',
              'travitell_device_uuid', 'localStorage.getItem(key)',
              'localStorage.setItem(key, uuid)', 'crypto.randomUUID',
              'crypto.getRandomValues', 'navigator.userAgentData',
              'window.screen.width', 'device: deviceFingerprint()',
              'userDevices', 'function userDeviceHTML', 'DEVICE_STATUS',
              'أول جهاز لكل موظف يُعتمد تلقائياً',
              'جهاز جديد بانتظار الاعتماد', 'أجهزة الموظفين',
              'data-act="approve-device"', 'data-act="block-device"',
              'hasPerm("devices.view")', 'hasPerm("devices.manage")',
              'عرض أجهزة الموظفين', 'اعتماد وحظر أجهزة الموظفين',
              'اعتماد تلقائي (أول جهاز للموظف)', 'جهازك الحالي',
              'لا توجد أجهزة مسجلة بعد', 'devicesByUser', 'devicesSection',
              'scopedServerSide', 'جهاز بانتظار الاعتماد',
              'جهاز معتمد', 'بدون بصمة جهاز',
              'من جهاز جديد بانتظار اعتماد المدير',
              'api.php']:
    check(token in html, f'index.html device fingerprint UI: {token}')
check(html.count('device: deviceFingerprint()') == 2,
      'fingerprint sent on both login and attendance check-in/out')
mig4_path = os.path.join(ROOT, 'migration-04-device-fingerprint.sql')
check(os.path.isfile(mig4_path), 'migration-04-device-fingerprint.sql exists')
if os.path.isfile(mig4_path):
    mig4 = open(mig4_path, encoding='utf-8').read()
    for token in ['CREATE TABLE IF NOT EXISTS user_devices',
                  'uq_user_devices_user_hash',
                  "ENUM('approved', 'pending', 'blocked')",
                  'ADD COLUMN IF NOT EXISTS user_device_id',
                  'ADD COLUMN IF NOT EXISTS device_status',
                  'ADD INDEX IF NOT EXISTS idx_attendance_user_device',
                  'fk_attendance_user_device',
                  'information_schema.TABLE_CONSTRAINTS',
                  "('devices.view'", "('devices.manage'",
                  'INSERT IGNORE INTO permissions',
                  'INSERT IGNORE INTO role_permissions']:
        check(token in mig4, f'migration-04-device-fingerprint.sql: {token}')
    check('GENERATED ALWAYS' not in mig4.upper(),
          'migration-04 free of generated columns (MariaDB-safe)')



# Feature 5: advance bookings + scheduling (conflict warn-with-reason,
# WhatsApp wa.me dispatch, convert to movement in an open shift)
check(re.search(r'CREATE TABLE( IF NOT EXISTS)?\s+`?bookings`?', schema) is not None,
      'schema has bookings')
for col in ['branch_id', 'client_name', 'client_phone', 'room_no', 'pickup_at',
            'duration_minutes', 'from_place', 'to_place', 'passengers',
            'requested_car_type', 'expected_pay_method', 'expected_price',
            "ENUM('new', 'confirmed', 'assigned', 'in_progress', 'completed', 'cancelled', 'no_show')",
            'car_id', 'driver_id', 'dispatched_at', 'dispatched_by',
            'cancel_reason', 'created_by', 'updated_by',
            'idx_bookings_branch_pickup', 'idx_bookings_status_pickup',
            'fk_bookings_branch', 'fk_bookings_car', 'fk_bookings_driver',
            'fk_bookings_created_by', 'booking_id INT UNSIGNED NULL',
            'uq_movements_booking', 'fk_movements_booking']:
    check(col in schema, f'schema bookings: {col}')
check(schema.index('CREATE TABLE IF NOT EXISTS bookings')
      < schema.index('CREATE TABLE IF NOT EXISTS movements'),
      'bookings defined before movements FK references it')
for perm in ['bookings.view', 'bookings.manage']:
    check(perm in schema and perm in api and perm in html,
          f'booking permission wired in schema+api+ui: {perm}')
sup_seed = schema.split("WHERE r.code = 'supervisor'")[0].rsplit('INSERT IGNORE INTO role_permissions',1)[-1]
maint_seed = schema.split("WHERE r.code = 'maintenance'")[0].rsplit('INSERT IGNORE INTO role_permissions',1)[-1]
check("'bookings.view'" in sup_seed and "'bookings.manage'" in sup_seed,
      'supervisor seed: bookings view+manage (branch-scoped in api.php)')
check("'bookings.view'" not in maint_seed and "'bookings.manage'" not in maint_seed,
      'maintenance seed has no bookings perms')
for token in ['function bookingStatusAr', 'function bookingPayAr',
              'function vDateTime', 'function shapeBooking',
              'function bookingSelectSql', 'function bookingsForUser',
              'function getBooking', 'function bookingFields',
              'function actionBookingsCreate', 'function actionBookingsUpdate',
              'function bookingConflicts', 'function requireNoBookingConflict',
              'function validateBookingCarDriver', 'function actionBookingsAssign',
              'function actionBookingsStatus', 'function actionBookingsAvailability',
              'function whatsappNumber', 'function actionBookingsDispatch',
              'function actionBookingsConvert',
              "requirePerm($user, 'bookings.manage')",
              "requirePerm($user, 'bookings.view')",
              "if (!hasPerm($user, 'bookings.view')) { return []; }",
              "'bookings' => bookingsForUser($user)",
              'LEFT JOIN movements m ON m.booking_id = b.id',
              "DATE_SUB(CURDATE(), INTERVAL 90 DAY)",
              'الحجوزات تكون على فروع الفنادق فقط',
              "if ($branch['pay_rule'] === 'room') { $f['expected_pay_method'] = 'room'; }",
              "b.status IN ('new', 'confirmed', 'assigned', 'in_progress')",
              'DATE_ADD(b.pickup_at, INTERVAL b.duration_minutes MINUTE) > ?',
              "m.status = 'open'",
              "'booking_conflict'", 'force_conflict', 'conflict_override_reason',
              'يجب كتابة سبب تجاوز تعارض التعيين',
              'السيارة في الصيانة ولا يمكن تعيينها لحجز',
              'السائق لا يتبع فرع الحجز',
              "'in_progress' => []", 'لم يحضر العميل',
              'https://wa.me/', 'rawurlencode($message)',
              'حجز جديد — Travitell Egypt', 'موعد الاستلام: ',
              'dispatched_at = ?', 'عبر واتساب (wa.me)',
              'WhatsApp Business API',
              "requirePerm($user, 'movements.manage')",
              "'no_open_shift'", 'لا توجد وردية مفتوحة باسمك في فرع ',
              'INSERT INTO movements', '(shift_id, booking_id, car_id, driver_id',
              "status = 'in_progress', updated_by = ?",
              "status = 'completed', updated_by = ?",
              "status = 'assigned', updated_by = ?",
              'booking_id = NULL WHERE id = ?',
              "'bookingId'    => isset($r['booking_id'])",
              "'booking'"]:
    check(token in api, f'api.php bookings: {token}')
check(api.count("requirePerm($user, 'bookings.manage')") >= 6,
      'every booking mutation requires bookings.manage')
for act in ['bookings.create', 'bookings.update', 'bookings.assign',
            'bookings.status', 'bookings.dispatch', 'bookings.convert',
            'bookings.availability']:
    check(act in api and act in html, f'booking action wired api+ui: {act}')
for token in ['RENDER.bookings', 'function bookingModal',
              'function bookingAssignModal', 'function bookingDispatch',
              'function bookingConvertModal', 'function bookingCancelModal',
              'BK_STATUS', 'bkFiltered', 'bkRowHTML', 'bkTableHTML',
              'bookingDay', 'bookingBranch', 'bookingStatus', 'bookingView',
              'تقويم اليوم', 'قائمة القادمة', 'كل الحالات', 'كل الفروع',
              'data-act="booking-new"', 'data-act="booking-assign"',
              'data-act="booking-dispatch"', 'data-act="booking-convert"',
              'data-act="booking-confirm"', 'data-act="booking-cancel"',
              'data-act="booking-noshow"', 'data-act="booking-edit"',
              'hasPerm("bookings.manage")', 'perm: "bookings.view"',
              'عرض الحجوزات', 'إدارة الحجوزات', '["الحجوزات"',
              'حجز مسبق جديد', 'موعد الاستلام', 'رقم الغرفة',
              'نوع السيارة المطلوب', 'طريقة الدفع المتوقعة',
              'المدة المتوقعة (دقيقة)', 'المتاح في موعد الاستلام',
              'سبب تجاوز التعارض (إجباري للمتابعة)', 'booking_conflict',
              'force_conflict', 'conflict_override_reason',
              'واتساب للسائق', 'wa.me', 'WhatsApp Business API',
              'فُتح رابط واتساب للسائق', 'بدء الرحلة', 'لا توجد وردية مفتوحة',
              'لا توجد حجوزات مسجلة بعد', 'لا توجد حجوزات في هذا اليوم',
              'لا توجد حجوزات قادمة', 'غير مُعيَّن بعد',
              'datetime-local', 'bookings: []']:
    check(token in html, f'index.html bookings UI: {token}')
mig5_path = os.path.join(ROOT, 'migration-05-bookings.sql')
check(os.path.isfile(mig5_path), 'migration-05-bookings.sql exists')
if os.path.isfile(mig5_path):
    mig5 = open(mig5_path, encoding='utf-8').read()
    for token in ['CREATE TABLE IF NOT EXISTS bookings',
                  "ENUM('new', 'confirmed', 'assigned', 'in_progress', 'completed', 'cancelled', 'no_show')",
                  'ADD COLUMN IF NOT EXISTS booking_id',
                  'ADD UNIQUE INDEX IF NOT EXISTS uq_movements_booking',
                  'fk_movements_booking',
                  'information_schema.TABLE_CONSTRAINTS',
                  "('bookings.view'", "('bookings.manage'",
                  'INSERT IGNORE INTO permissions',
                  'INSERT IGNORE INTO role_permissions',
                  "WHERE r.code = 'supervisor'"]:
        check(token in mig5, f'migration-05-bookings.sql: {token}')
    check('GENERATED ALWAYS' not in mig5.upper(),
          'migration-05 free of generated columns (MariaDB-safe)')



# Feature 6: live fleet board (open movements + available per branch +
# optional manual location ping, expected return + overdue, auto-refresh)
check(re.search(r'CREATE TABLE( IF NOT EXISTS)?\s+`?fleet_location_pings`?', schema) is not None,
      'schema has fleet_location_pings')
for col in ['movement_id', 'car_id', 'branch_id', 'latitude DECIMAL(10,7)',
            'longitude DECIMAL(10,7)', 'accuracy_m', 'pinged_by', 'pinged_at',
            'uq_fleet_location_pings_movement',
            'idx_fleet_location_pings_branch_pinged',
            'fk_fleet_location_pings_movement', 'fk_fleet_location_pings_car',
            'fk_fleet_location_pings_branch', 'fk_fleet_location_pings_pinged_by',
            'expected_return_at DATETIME NULL',
            'idx_movements_status_expected']:
    check(col in schema, f'schema fleet: {col}')
check(schema.index('CREATE TABLE IF NOT EXISTS movements')
      < schema.index('CREATE TABLE IF NOT EXISTS fleet_location_pings'),
      'movements defined before fleet_location_pings FK references it')
for perm in ['fleet.view', 'fleet.ping']:
    check(perm in schema and perm in api and perm in html,
          f'fleet permission wired in schema+api+ui: {perm}')
sup_seed = schema.split("WHERE r.code = 'supervisor'")[0].rsplit('INSERT IGNORE INTO role_permissions',1)[-1]
maint_seed = schema.split("WHERE r.code = 'maintenance'")[0].rsplit('INSERT IGNORE INTO role_permissions',1)[-1]
check("'fleet.view'" in sup_seed and "'fleet.ping'" in sup_seed,
      'supervisor seed: fleet view+ping (branch-scoped in api.php)')
check("'fleet.view'" not in maint_seed and "'fleet.ping'" not in maint_seed,
      'maintenance seed has no fleet perms')
for token in ['function fleetScope', 'function shapeFleetPing',
              'function fleetLiveData', 'function fleetLiveForUser',
              'function actionFleetLive', 'function parseExpectedReturn',
              'function actionFleetPing', 'FLEET_PING_STALE_MINUTES',
              "define('FLEET_PING_STALE_MINUTES', 30)",
              "requirePerm($user, 'fleet.view')",
              "requirePerm($user, 'fleet.ping')",
              "if (!hasPerm($user, 'fleet.view')) { return null; }",
              "'fleet' => fleetLiveForUser($user)",
              "WHERE m.status = 'open'",
              'LEFT JOIN fleet_location_pings p ON p.movement_id = m.id',
              'LEFT JOIN bookings bk ON bk.id = m.booking_id',
              "bk.duration_minutes AS booking_duration_minutes",
              "'expectedSource' => $expectedSource",
              "'overdue'       => $overdue",
              "'elapsedMinutes'",
              'https://www.google.com/maps?q=',
              "'stale'      =>",
              "om.status = 'open'",
              "c.is_active = 1",
              "'availableCount'", "'maintenanceCount'",
              'موعد الرجوع المتوقع يجب أن يكون بعد وقت الخروج',
              'expected_return_at, km_out',
              'strtotime($outAt) + (int)$booking[\'duration_minutes\'] * 60',
              "'expectedReturnAt' => empty($r['expected_return_at'])",
              'INSERT INTO fleet_location_pings',
              'ON DUPLICATE KEY UPDATE',
              "requireBranchAccess($user, (int)$movement['branch_id'])",
              'الحركة ليست مفتوحة — مشاركة الموقع للرحلات الجارية فقط',
              'مشاركة موقع رحلة جارية',
              'fleet_ping:1;',
              'coordinates',
              'no background tracking']:
    check(token in api, f'api.php live fleet: {token}')
check(api.count('expected_return_at, km_out') == 2,
      'expected return stored by movements.create and bookings.convert')
check('latitude' not in api.split('function actionFleetPing')[1].split('audit(')[1].split(');')[0],
      'fleet ping audit entry carries no coordinates')
for act in ['fleet.live', 'fleet.ping']:
    check(act in api and act in html, f'fleet action wired api+ui: {act}')
for token in ['RENDER.fleet', 'function refreshFleet', 'function fleetPing',
              'function fleetGetPos', 'function fleetOutCardHTML',
              'function fleetPingHTML', 'function tickFleetTimers',
              'function fleetFmtDur', 'function fleetAgeText',
              'الأسطول', 'السيارات خارج الفرع الآن',
              'السيارات حسب الفرع (المتاحة ولدى العميل)', 'مشاركة موقعي',
              'perm: "fleet.view"', 'hasPerm("fleet.ping")',
              'data-act="fleet-ping"', 'data-act="fleet-refresh"',
              'fleetBranch', 'fleetBranchSel', 'fleet: null',
              'S.fleet = d.fleet || null',
              'navigator.geolocation.getCurrentPosition',
              'maximumAge: 0',
              'الموقع على خرائط جوجل', 'موقع قديم — ليس الموقع الحالي',
              'لا يوجد موقع مشارَك لهذه الرحلة بعد',
              'لا يوجد موعد رجوع متوقع مسجل',
              'متأخرة عن موعد الرجوع', 'من مدة الحجز المتوقعة',
              'لا توجد سيارات خارج الفرع الآن', 'لا توجد سيارات متاحة في هذا الفرع الآن',
              '}, 45000);', '}, 1000);',
              'mvExpectedReturn', 'bkExpectedReturn',
              'موعد الرجوع المتوقع (اختياري)',
              'expected_return_at: $("#mvExpectedReturn").value',
              'expected_return_at: $("#bkExpectedReturn").value',
              'عرض الأسطول', 'مشاركة موقع رحلة جارية', '["الأسطول"',
              'حسابك غير مرتبط بأي فرع بعد — لا يوجد أسطول لعرضه']:
    check(token in html, f'index.html live fleet UI: {token}')
check('الأسطول' in api, 'permission group present in UI+API: الأسطول')
mig6_path = os.path.join(ROOT, 'migration-06-live-fleet.sql')
check(os.path.isfile(mig6_path), 'migration-06-live-fleet.sql exists')
if os.path.isfile(mig6_path):
    mig6 = open(mig6_path, encoding='utf-8').read()
    for token in ['CREATE TABLE IF NOT EXISTS fleet_location_pings',
                  'uq_fleet_location_pings_movement',
                  'ADD COLUMN IF NOT EXISTS expected_return_at',
                  'ADD INDEX IF NOT EXISTS idx_movements_status_expected',
                  "('fleet.view'", "('fleet.ping'",
                  'INSERT IGNORE INTO permissions',
                  'INSERT IGNORE INTO role_permissions',
                  "WHERE r.code = 'supervisor'",
                  'no background tracking']:
        check(token in mig6, f'migration-06-live-fleet.sql: {token}')
    check('GENERATED ALWAYS' not in mig6.upper(),
          'migration-06 free of generated columns (MariaDB-safe)')



# Feature 7 smart tariff FULLY REMOVED (migration 18 voice notes +
# migration 19 strengthening): no seeds, no stubs, no suggestedPrice
# anywhere in api.php/index.html (zero grep). Only the legacy DB
# columns stay in schema.sql for history; api.php never reads them
# and migration-19 deletes the old settings rows on live DBs.
for col in ['tariff_multiplier DECIMAL(6,3) NOT NULL DEFAULT 1.000',
            'estimated_km DECIMAL(12,1) NULL',
            'estimated_duration_minutes INT UNSIGNED NULL',
            'suggested_price DECIMAL(12,2) NULL',
            'override_reason VARCHAR(500) NULL']:
    check(col in schema, f'schema legacy columns kept for history: {col}')
check(schema.count('suggested_price DECIMAL(12,2) NULL') == 2
      and schema.count('override_reason VARCHAR(500) NULL') == 2,
      'suggested_price + override_reason kept on movements and bookings')
for key in ['tariff_base_egp', 'tariff_per_km_egp',
            'tariff_per_minute_egp', 'tariff_minimum_egp']:
    check(f"('{key}'" not in schema,
          f'schema seed removed: {key}')
check(not re.search(r'tariff|suggested_?price', api, re.I)
      and "'overrideReason'" not in api,
      'tariff zero grep: api.php')
check(not re.search(r'tariff|suggested_?price', html, re.I)
      and 'overrideReason' not in html.replace('conflictOverrideReason', ''),
      'tariff zero grep: index.html')
settings_body = api.split('function actionSettingsUpdate($user)', 1)[-1].split('\nfunction ', 1)[0]
check('requireOwner($user)' in settings_body
      and "requirePerm($user, 'settings.manage')" in settings_body,
      'settings update owner-only (no tariff fields exist to ignore)')
mig7_path = os.path.join(ROOT, 'migration-07-smart-tariff.sql')
check(os.path.isfile(mig7_path), 'migration-07-smart-tariff.sql exists (history)')
if os.path.isfile(mig7_path):
    mig7 = open(mig7_path, encoding='utf-8').read()
    for token in ['ADD COLUMN IF NOT EXISTS tariff_multiplier DECIMAL(6,3) NOT NULL DEFAULT 1.000',
                  'ADD COLUMN IF NOT EXISTS suggested_price',
                  "('tariff_base_egp', '0')",
                  'INSERT IGNORE INTO settings']:
        check(token in mig7, f'migration-07-smart-tariff.sql: {token}')


# Feature 8: QR per car/driver (local inline encoder, deep link ?car=ID /
# ?driver=ID on the current origin+pathname, login-then-history, printable
# labels, server RBAC + branch scoping). No schema change / no migration.
for token in ['function actionQrHistory', "'qr.history'",
              "requirePerm($user, $isCar ? 'cars.view' : 'drivers.view')",
              'canAccessCar($user, $car)',
              "canAccessBranch($user, (int)$driver['branch_id'])",
              'هذه السيارة خارج فروعك المرتبطة',
              'هذا السائق خارج فروعك المرتبطة',
              'رابط QR غير صالح — السيارة المطلوبة غير موجودة',
              'رابط QR غير صالح — السائق المطلوب غير موجود',
              'رابط QR غير صالح — نوع العنصر غير معروف',
              "'financialHidden'  => $financialHidden",
              "'price'      => $financialHidden ? null : num($r['price'])",
              "'ratings'          => $ratings",
              'maintenance_records WHERE car_id = ?',
              'driver_settlements WHERE driver_id = ?',
              "'movementsTotal'   => $movementsTotal",
              'LIMIT 200']:
    check(token in api, f'api.php QR history: {token}')
get_actions = api.split('$getActions', 1)[-1].split('$postActions', 1)[0]
check("'qr.history'" in get_actions, 'qr.history is a GET action (auth required)')
check(not os.path.isfile(os.path.join(ROOT, 'migration-08-qr.sql')),
      'feature 8 needs no migration (QR encodes URL + entity id only)')
for token in ['QR-ENCODER-BEGIN', 'QR-ENCODER-END', 'function qrEncodeMatrix',
              'function qrSvg', 'function qrRsRemainder', 'function qrDrawMatrix',
              'function qrDeepLinkUrl', 'location.origin + location.pathname',
              '"?" + kind + "=" + encodeURIComponent(id)',
              'let pendingQrTarget = null', 'parseQrDeepLink',
              'new URLSearchParams(location.search)',
              'function consumeQrDeepLink', 'history.replaceState',
              'loginQrNote', 'سجّل دخولك وسيُفتح سجلّه مباشرة بعد الدخول',
              'رابط QR غير صالح: ',
              'function openQrHistory', 'qr.history?kind=',
              'function qrHistoryModal', 'function qrModal',
              'function qrLabelHTML', 'function qrLabelsSheetHTML',
              'function printQrLabels',
              "data-act='car-qr'", "data-act='driver-qr'",
              'data-act="print-car-qr-labels"', 'data-act="print-driver-qr-labels"',
              'hasPerm("cars.view")', 'hasPerm("drivers.view")',
              'تنزيل نسخة للطباعة (ملصقات QR للسيارات)', 'تنزيل نسخة للطباعة (ملصقات QR للسائقين)',
              'امسح لفتح السجل (يتطلب تسجيل دخول)',
              'لا توجد تقييمات مسجلة لهذا السائق بعد',
              'api.php']:
    check(token in html, f'index.html QR UI: {token}')
for bad in ['api.qrserver', 'chart.googleapis.com/chart', 'quickchart',
            'qrcode.min.js', 'cdn.jsdelivr.net/npm/qrcode', 'unpkg.com/qrcode',
            'googleapis.com/chart?cht=qr']:
    check(bad not in html, f'QR generated locally, no external service: {bad}')
# Run the embedded encoder itself under node: structure, format bits,
# determinism, capacity limits (byte mode EC-M up to version 10 = 213 bytes).
enc = html.split('QR-ENCODER-BEGIN', 1)[-1].split('*/', 1)[-1] \
          .split('/* QR-ENCODER-END */')[0]
node_src = enc + r'''
const url = "https://example.com/index.html?car=12";
const r = qrEncodeMatrix(url);
const r2 = qrEncodeMatrix(url);
let fmt = 0;
const coords = [[8,0],[8,1],[8,2],[8,3],[8,4],[8,5],[8,7],[8,8],[7,8],
  [5,8],[4,8],[3,8],[2,8],[1,8],[0,8]];
coords.forEach((c, i) => { if (r.modules[c[1]][c[0]]) fmt |= (1 << i); });
const fmtData = (fmt ^ 0x5412) >> 10;
const svg = qrSvg(url, 200, "test");
console.log(JSON.stringify({
  version: r.version, size: r.size, mask: r.mask,
  deterministic: JSON.stringify(r.modules) === JSON.stringify(r2.modules),
  finder: r.modules[0].slice(0, 7).every(Boolean) &&
    r.modules[1][0] && !r.modules[1][1] && !r.modules[1][2] && r.modules[2][2] &&
    r.modules[6].slice(0, 7).every(Boolean) && r.modules[r.size - 8][8],
  formatEcM: (fmtData >> 3) === 0, formatMask: (fmtData & 7) === r.mask,
  cap213: qrEncodeMatrix("x".repeat(213)) !== null,
  cap214: qrEncodeMatrix("x".repeat(214)) === null,
  svgOk: svg.indexOf("<svg") === 0 && svg.indexOf('viewBox="0 0 ') > 0 &&
    svg.indexOf("<path") > 0 && svg.indexOf('fill="#ffffff"') > 0,
  dataCw: [1,2,3,4,5,6,7,8,9,10].map(qrNumDataCodewords)
}));
'''
open('/tmp/trav_qr_check.js', 'w', encoding='utf-8').write(node_src)
qr_run = subprocess.run(['node', '/tmp/trav_qr_check.js'],
                        capture_output=True, text=True)
check(qr_run.returncode == 0,
      'embedded QR encoder runs under node' +
      ('' if qr_run.returncode == 0 else ': ' + qr_run.stderr[:200]))
if qr_run.returncode == 0:
    import json as _json
    qr_out = _json.loads(qr_run.stdout)
    check(qr_out['size'] == qr_out['version'] * 4 + 17,
          'QR matrix size matches version')
    check(qr_out['deterministic'], 'QR encoder is deterministic')
    check(qr_out['finder'], 'QR finder patterns + dark module present')
    check(qr_out['formatEcM'] and qr_out['formatMask'],
          'QR format bits declare EC level M and the applied mask')
    check(qr_out['cap213'] and qr_out['cap214'],
          'QR capacity: 213 bytes fits version 10-M, 214 honestly refused')
    check(qr_out['svgOk'], 'QR SVG output has quiet-zone viewBox and modules path')
    check(qr_out['dataCw'] == [16, 28, 44, 64, 86, 108, 124, 154, 182, 216],
          'QR data codewords per version match EC-M table')


# Feature 9: profitability per car/branch/driver (server aggregation,
# reports.view + supervisor branch scope, maintenance denied financials,
# foreign currencies separate, no schema change / no migration).
import glob as _glob
check(not _glob.glob(os.path.join(ROOT, 'migration-09-*.sql')),
      'feature 9 needs no migration (existing tables suffice)')
for token in ['function actionReportsProfitability', "'reports.profitability'",
              'function profitBlankEntry', 'function profitAddGroup',
              'function profitFinalizeEntry', 'function profitRankEntries',
              'function profitScopeClause', 'function profitAttributionNotes',
              "requirePerm($user, 'reports.view')",
              'البيانات المالية والربحية لا تظهر لدور مسؤول الصيانة',
              "preg_match('/^\\d{4}-(0[1-9]|1[0-2])$/'",
              'للفترة المخصصة حدّد تاريخ البداية والنهاية معاً',
              'الفترة أطول من خمس سنوات',
              "m.status = 'closed' AND m.move_date BETWEEN ? AND ?",
              'FROM commission_adjustments ca',
              'FROM shift_expenses se',
              'FROM maintenance_records mr',
              'mr.record_date BETWEEN ? AND ?',
              'COALESCE(m.commission_amount,',
              'm.km_in IS NOT NULL AND m.km_in >= m.km_out',
              'profitRankEntries($cars, true)',
              'profitRankEntries($branches, true)',
              'profitRankEntries($drivers, false)',
              "'scopeEmpty' => $scopeEmpty",
              "'attribution' => profitAttributionNotes()",
              'يحل محل عمولتها التلقائية بالجنيه',
              'ولا تُوزَّع على السائقين',
              'لعدم وجود سعر صرف معتمد في النظام']:
    check(token in api, f'api.php profitability: {token}')
check(api.count('s.shift_date BETWEEN ? AND ?') >= 2,
      'commission adjustments + shift expenses dated by shift_date')
profit_body = api.split('function actionReportsProfitability($user)', 1)[-1] \
                 .split('\nfunction ', 1)[0]
check("requirePerm($user, 'reports.view')" in profit_body
      and 'isMaintenance($user)' in profit_body
      and 'requireBranchAccess($user, $branchId)' in profit_body
      and "$scopeIds = $user['branch_ids']" in profit_body,
      'profitability RBAC: reports.view, maintenance denied, branch-scoped')
get_actions = api.split('$getActions', 1)[-1].split('$postActions', 1)[0]
check("'reports.profitability'" in get_actions,
      'reports.profitability is a GET action (auth required)')
maint_seed = schema.split("WHERE r.code = 'maintenance'")[0] \
                   .rsplit('INSERT IGNORE INTO role_permissions', 1)[-1]
check("'reports.view'" not in maint_seed,
      'maintenance seed has no reports.view (no financials)')
for token in ['{ id: "profitability", title: "الربحية"',
              'perm: "reports.view"',
              'RENDER.profitability = function',
              'reports.profitability?',
              'function refreshProfitability',
              'function profitTableHTML',
              'function profitExportRows',
              'function exportProfitability',
              'data-act="export-profitability"',
              'data-act="profitability-retry"',
              'data-goto="profitability"',
              'data-profit-tab', 'data-profit-mode',
              'type="month"', 'فترة مخصصة',
              'صافي قبل الصيانة',
              'لا توجد حركات مقفلة ولا مصروفات ولا صيانة مسجلة في الفترة',
              'حسابك غير مرتبط بأي فرع بعد — الربحية تظهر هنا',
              'downloadCSV("profitability-"',
              'تصدير CSV / إكسيل',
              'الترتيب حسب الصافي', 'إيراد/كم', 'هامش الصافي']:
    check(token in html, f'index.html profitability UI: {token}')
# Run the profitability table/export builders under node with stubs:
# driver maintenance renders as not-allocated, bars scale to max |net|,
# foreign amounts stay separate, CSV carries all three sections.
prof_js = html.split('      const PROF =', 1)[-1].split('      RENDER.reports', 1)[0]
node_src = '''
const fmt = n => String(Math.round(n * 100) / 100);
const esc = s => String(s ?? "");
const emptyHTML = m => "<empty>" + m + "</empty>";
const hasPerm = () => true;
const S = { role: "owner" };
const ui = { view: "profitability", profit: { mode: "month", month: "2026-12",
  from: "2026-12-01", to: "2026-12-31", branchId: "all", tab: "cars" } };
const RENDER = {};
const api = async () => ({}); const toast = () => {}; const showLogin = () => {};
const downloadCSV = () => {};
const PROF =''' + prof_js + '''
const row = (over) => Object.assign({ rank: 1, name: "X", sub: "", branchName: "B",
  trips: 2, tripsWithKm: 1, km: 100, revenueEGP: 1000, revenueUSD: 50,
  revenueEUR: 0, commissionEGP: 50, commissionUSD: 2.5, commissionEUR: 0,
  fuel: 100, tolls: 20, parking: 10, other: 5, expensesTotal: 135,
  maintenance: 200, netEGP: 615, revenuePerKm: 10, marginPct: 61.5 }, over);
const carHtml = profitTableHTML([row({}), row({ rank: 2, name: "Y", netEGP: -307.5 })], "cars");
const drvHtml = profitTableHTML([row({ maintenance: null })], "drivers");
const emptyHtml = profitTableHTML([], "branches");
PROF.data = { from: "2026-12-01", to: "2026-12-31", hasData: true,
  cars: [row({})], branches: [row({})],
  drivers: [row({ maintenance: null })], totals: row({}) };
PROF.dataKey = profitKey();
const csv = profitExportRows();
console.log(JSON.stringify({
  barFull: carHtml.includes("width:100%"),
  barHalf: carHtml.includes("width:50%"),
  foreignSeparate: carHtml.includes("منفصلة عن صافي الجنيه"),
  kmNote: carHtml.includes("كم صالح لـ1 من 2 رحلة"),
  driverMaintDash: drvHtml.includes("الصيانة لا تُوزَّع على السائقين"),
  emptyHonest: emptyHtml.includes("لا توجد فروع لها حركات مقفلة"),
  csvSections: csv.filter(r => ["السيارات", "الفروع", "الإجمالي"].includes(r[0])).length,
  csvDriverSection: csv.some(r => String(r[0]).includes("قبل الصيانة")),
  csvDriverMaint: csv.some(r => r.includes("غير موزعة على السائق")),
  csvPeriod: csv[0][2] === "2026-12-01" && csv[0][4] === "2026-12-31"
}));
'''
open('/tmp/trav_profit_check.js', 'w', encoding='utf-8').write(node_src)
prof_run = subprocess.run(['node', '/tmp/trav_profit_check.js'],
                          capture_output=True, text=True)
check(prof_run.returncode == 0,
      'profitability UI builders run under node'
      + ('' if prof_run.returncode == 0 else ': ' + prof_run.stderr[:200]))
if prof_run.returncode == 0:
    import json as _json2
    prof_out = _json2.loads(prof_run.stdout)
    for key in ['barFull', 'barHalf', 'foreignSeparate', 'kmNote',
                'driverMaintDash', 'emptyHonest', 'csvDriverSection',
                'csvDriverMaint', 'csvPeriod']:
        check(prof_out[key] is True, f'profitability node check: {key}')
    check(prof_out['csvSections'] == 3,
          'profitability CSV carries cars + branches + totals sections')

# Feature 10: hotel/casino receivables reconciliation (monthly statement
# per branch, aging buckets, owner-set threshold/aging alerts default
# off, generation snapshot + manual sent mark, share text).
check('receivable_statements' in schema
      and 'receivables_alert_threshold_egp DECIMAL(12,2) NOT NULL DEFAULT 0' in schema
      and "('receivables_aging_alert_days', '0')" in schema
      and 'snapshot_text TEXT' in schema
      and 'sent_channel' in schema,
      'schema has receivable_statements + threshold column + aging setting seed')
for token in ['function computeReceivablesStatement',
              'function actionReceivablesStatement',
              'function actionReceivablesStatementGenerate',
              'function actionReceivablesStatementSent',
              'function requireReceivablesFinancial',
              'function recvStatementPeriod',
              'function recvStatementShareText',
              'function shapeReceivableStatementRow',
              "'receivables.statement'",
              "'receivables.statement_generate'",
              "'receivables.statement_sent'",
              "requireReceivablesFinancial($user, 'receivables.view')",
              "requireReceivablesFinancial($user, 'receivables.manage')",
              'البيانات المالية والمستحقات لا تظهر لدور مسؤول الصيانة',
              "recvCasinoExpr()",
              'COALESCE(cb.id, r.branch_id)',
              "'statementBranchId' => sid($r['statement_branch_id'])",
              "hasPerm($user, 'receivables.view')",
              "'recvAgingAlertDays'",
              'receivables_aging_alert_days',
              'receivables_alert_threshold_egp',
              'INSERT INTO receivable_statements',
              'snapshot_text',
              'json_encode($detail, JSON_UNESCAPED_UNICODE)',
              'إصدار كشف حساب مستحقات',
              'تعليم كشف حساب مستحقات كمُرسل',
              "'balanceExceeded' => $threshold > 0",
              "'agingExceeded' => $agingAlertDays > 0",
              "'d1_30'", "'d31_60'", "'over60'",
              'requireBranchAccess($user, (int)$row[\'branch_id\'])']:
    check(token in api, f'api.php receivables statement: {token}')
check(api.count("requireReceivablesFinancial($user, 'receivables.manage')") >= 3,
      'generate + mark-sent + pay all require receivables.manage')
stmt_body = api.split('function actionReceivablesStatement($user)', 1)[-1] \
               .split('\nfunction ', 1)[0]
check("requireReceivablesFinancial($user, 'receivables.view')" in stmt_body
      and 'requireBranchAccess($user, $branchId)' in stmt_body
      and 'json_decode' in stmt_body,
      'statement read RBAC: view perm, branch scope, snapshot reprint')
get_actions = api.split('$getActions', 1)[-1].split('$postActions', 1)[0]
post_actions = api.split('$postActions', 1)[-1].split('try {', 1)[0]
check("'receivables.statement'" in get_actions,
      'receivables.statement is a GET action (auth required)')
check("'receivables.statement_generate'" in post_actions
      and "'receivables.statement_sent'" in post_actions,
      'statement generate/sent are POST actions (CSRF required)')
maint_seed = schema.split("WHERE r.code = 'maintenance'")[0] \
                   .rsplit('INSERT IGNORE INTO role_permissions', 1)[-1]
check("'receivables.view'" not in maint_seed
      and "'receivables.manage'" not in maint_seed,
      'maintenance seed has no receivables permissions (no financials)')
for token in ['RECV-STMT-BEGIN', 'RECV-STMT-END',
              'function recvStmtShareText', 'function recvStmtPrintHTML',
              'function recvStmtChargesRowsHTML',
              'function recvStmtPaymentsRowsHTML',
              'function refreshRecvStatement',
              'function generateRecvStatement',
              'function markRecvStatementSent',
              'function loadRecvStatementSnapshot',
              'function recvStmtSectionHTML',
              'receivables.statement?', 'receivables.statement_generate',
              'receivables.statement_sent',
              'data-act="recv-stmt-generate"', 'data-act="recv-stmt-print"',
              'data-act="recv-stmt-sent"', 'data-act="recv-stmt-reprint"',
              'data-act="recv-stmt-copy"', 'id="recvStmtBranch"',
              'id="recvStmtMonth"', 'id="recvStmtShareText"',
              'id="setRecvAgingDays"', 'setRecvThreshold',
              'recvAgingAlertDays', 'receivablesBranchThresholds',
              'https://wa.me/?text=', 'mailto:?subject=',
              'كشف حساب شهري — تسوية الفنادق والكازينو',
              'الرصيد الافتتاحي', 'الرصيد الختامي المستحق',
              'تقادم غير المسدد', 'أكثر من 60 يوماً',
              'حد تقادم المستحقات (يوم)',
              'لا توجد كشوف مُصدَرة مسجلة لهذا الفرع بعد',
              'perm: "receivables.view"',
              'showPrintSheet(recvStmtPrintHTML']:
    check(token in html, f'index.html receivables statement UI: {token}')
mig10_path = os.path.join(ROOT, 'migration-10-receivables-statements.sql')
check(os.path.isfile(mig10_path),
      'migration-10-receivables-statements.sql exists')
if os.path.isfile(mig10_path):
    mig10 = open(mig10_path, encoding='utf-8').read()
    for token in ['ADD COLUMN IF NOT EXISTS receivables_alert_threshold_egp DECIMAL(12,2) NOT NULL DEFAULT 0',
                  'CREATE TABLE IF NOT EXISTS receivable_statements',
                  'snapshot_text TEXT',
                  "('receivables_aging_alert_days', '0')",
                  'INSERT IGNORE INTO settings',
                  'BOTH',
                  'default to 0 = alert off']:
        check(token in mig10, f'migration-10: {token}')
    check('GENERATED ALWAYS' not in mig10.upper(),
          'migration-10 free of generated columns (MariaDB-safe)')
# Run the statement print/share builders under node with stubs.
stmt_js = html.split('/* RECV-STMT-BEGIN */', 1)[-1] \
              .split('/* RECV-STMT-END */', 1)[0]
node_src = '''
const fmt = n => String(Math.round(n * 100) / 100);
const esc = s => String(s ?? "");
const sheetHead = (serial, title) => "<head>" + serial + "|" + title + "</head>";
''' + stmt_js + '''
const detail = {
  branch: { id: "5", name: "كازينو RHC", type: "casino", code: "RHC" },
  month: "2026-12", from: "2026-12-01", to: "2026-12-31",
  openingBalance: 1000, chargesTotal: 2500, paymentsTotal: 700,
  closingBalance: 2800, chargesCount: 1, paymentsCount: 1,
  charges: [{ date: "2026-12-05", receipt: "R-9", room: "412",
    client: "Guest A", partyTypeLbl: "ائتمان كازينو",
    originBranchName: "رمسيس هيلتون", label: "حركة R-9", amount: 2500 }],
  payments: [{ date: "2026-12-20", party: "كازينو RHC", receipt: "R-9",
    amount: 700, by: "Ahmed", note: "تحويل" }],
  aging: { asOf: "2026-12-31", current: { amount: 0, count: 0 },
    d1_30: { amount: 1800, count: 1 }, d31_60: { amount: 0, count: 0 },
    over60: { amount: 1000, count: 1 }, totalUnpaid: 2800 }
};
const gen = { id: "7", generatedBy: "Owner", generatedAt: "2027-01-02 10:00:00",
  sentAt: null, sentChannel: null };
const printHtml = recvStmtPrintHTML(detail, gen);
const previewHtml = recvStmtPrintHTML(detail, null);
const emptyDetail = Object.assign({}, detail, { charges: [], payments: [] });
const share = recvStmtShareText(detail, gen);
console.log(JSON.stringify({
  serial: printHtml.includes("<head>7|"),
  previewHonest: previewHtml.includes("معاينة — لم يُصدَر بعد"),
  totals: printHtml.includes("2800") && printHtml.includes("1000"),
  lineDetail: printHtml.includes("R-9") && printHtml.includes("412")
    && printHtml.includes("Guest A") && printHtml.includes("رمسيس هيلتون"),
  aging: printHtml.includes("1–30 يوماً")
    && printHtml.includes("أكثر من 60 يوماً")
    && printHtml.includes("إجمالي غير المسدد"),
  emptyHonest: recvStmtChargesRowsHTML(emptyDetail).includes("لا توجد حركات مستحقات")
    && recvStmtPaymentsRowsHTML(emptyDetail).includes("لا توجد سدادات"),
  shareLines: share.includes("رقم الكشف: 7")
    && share.includes("الرصيد الختامي المستحق: 2800 ج.م")
    && share.includes("كازينو RHC")
}));
'''
open('/tmp/trav_recv_stmt_check.js', 'w', encoding='utf-8').write(node_src)
stmt_run = subprocess.run(['node', '/tmp/trav_recv_stmt_check.js'],
                          capture_output=True, text=True)
check(stmt_run.returncode == 0,
      'receivables statement builders run under node'
      + ('' if stmt_run.returncode == 0 else ': ' + stmt_run.stderr[:200]))
if stmt_run.returncode == 0:
    import json as _json3
    stmt_out = _json3.loads(stmt_run.stdout)
    for key in ['serial', 'previewHonest', 'totals', 'lineDetail',
                'aging', 'emptyHonest', 'shareLines']:
        check(stmt_out[key] is True, f'receivables statement node check: {key}')


# Feature 11: demand forecast (server aggregation reports.demand from
# closed movements on complete days, heatmap dow x hour per branch +
# overall, peak slots, same-weekday next-7-days average, peak-hour car
# recommendation from average concurrency, 30-trip/14-day minimum-data
# threshold with honest insufficient state, no schema change).
check(not _glob.glob(os.path.join(ROOT, 'migration-11-*.sql')),
      'feature 11 needs no migration (existing tables suffice)')
for token in ['function actionReportsDemand', "'reports.demand'",
              'function demandBlankUnit', 'function demandAddMovement',
              'function demandTimeMinutes',
              'function demandWeekdayOccurrences',
              'function demandSlotConcurrency',
              'function demandFinalizeUnit', 'function demandMethodNotes',
              'function demandWeekdayLabels', 'function demandWeekdayOrder',
              'توقع الطلب لا يظهر لدور مسؤول الصيانة',
              'عدد الأسابيع يجب أن يكون 4 أو 8 أو 12',
              'توقع الطلب لفروع الفنادق فقط',
              "$minTrips = 30", "$minHistoryDays = 14",
              "$historyEnd = date('Y-m-d', strtotime('-1 day'))",
              "$forecastStart = date('Y-m-d', strtotime('+1 day'))",
              "m.status = 'closed' AND m.move_date BETWEEN ? AND ?",
              "b.type = 'hotel'",
              "'sufficient' => $sufficient",
              "'missingTrips' => max(0, $minTrips",
              "'missingHistoryDays' => max(0, $minHistoryDays",
              "'expectedTrips' => $expected",
              "'reason' => 'insufficient_data'",
              "$recommendation['reason'] = 'no_valid_duration';",
              'ceil($basis[\'avgConcurrent\']',
              'highest average concurrency over ALL weekday+hour',
              "diff($endDt)->format('%a')",
              '$duration > 720',
              "'thresholds' => ['minTrips' => $minTrips",
              "'method' => demandMethodNotes($weeks)",
              'متوسط نفس اليوم من الأسبوع',
              'لا تُخترع أرقام',
              'اليوم الحالي غير مكتمل فلا يدخل']:
    check(token in api, f'api.php demand forecast: {token}')
demand_body = api.split('function actionReportsDemand($user)', 1)[-1] \
                 .split('\nfunction ', 1)[0]
check("requirePerm($user, 'reports.view')" in demand_body
      and 'isMaintenance($user)' in demand_body
      and 'requireBranchAccess($user, $branchId)' in demand_body
      and "$scopeIds = $user['branch_ids']" in demand_body,
      'demand RBAC: reports.view, maintenance denied, branch-scoped')
get_actions = api.split('$getActions', 1)[-1].split('$postActions', 1)[0]
check("'reports.demand'" in get_actions,
      'reports.demand is a GET action (auth required)')
check("'reports.view'" not in maint_seed,
      'maintenance seed has no reports.view (demand denied)')
for token in ['{ id: "demand", title: "توقع الطلب"',
              'demand: { weeks: "8", unit: "overall" }',
              'DEMAND-BEGIN', 'DEMAND-END',
              'RENDER.demand = function',
              'function refreshDemand', 'function demandSelectedUnit',
              'function demandInsufficientHTML',
              'function demandHeatmapHTML', 'function demandPeakHTML',
              'function demandNext7HTML',
              'function demandRecommendationHTML',
              'reports.demand?weeks=',
              'data-act="demand-retry"', 'data-demand-weeks',
              'data-goto="demand"', 'id="dmUnit"',
              'الخريطة الحرارية (',
              'أعلى خانات الذروة (',
              'الرحلات المتوقعة — الأيام السبعة القادمة',
              'السيارات الموصى بها لساعات الذروة — لكل فرع',
              'بيانات غير كافية للتوقع بعد',
              'حسابك غير مرتبط بأي فرع بعد — توقع الطلب يظهر هنا',
              'rgba(224,127,19,']:
    check(token in html, f'index.html demand forecast UI: {token}')
# Run the demand builders under node with stubs: heatmap intensity
# scales to the max cell, insufficient units show the exact shortfall
# and dashes instead of invented forecasts, recommendation basis shows.
demand_js = html.split('/* DEMAND-BEGIN */', 1)[-1] \
                .split('/* DEMAND-END */', 1)[0]
node_src = '''
const fmt = n => String(Math.round(n * 100) / 100);
const esc = s => String(s ?? "");
const emptyHTML = m => "<empty>" + m + "</empty>";
const hasPerm = () => true;
const S = { role: "owner" };
const ui = { view: "demand", demand: { weeks: "8", unit: "overall" } };
const RENDER = {};
const api = async () => ({}); const toast = () => {}; const showLogin = () => {};
const myBranches = () => [];
const $ = () => ({ innerHTML: "", onchange: null });
const $$ = () => [];
const bindCommon = () => {};
''' + demand_js + '''
const cells = (hot) => { const c = Array(24).fill(0);
  Object.keys(hot).forEach(h => { c[Number(h)] = hot[h]; }); return c; };
const heatRow = (label, total, occ, hot) =>
  ({ dow: 5, label, cells: cells(hot || {}), total, occurrences: occ });
const next7 = (expected) => ["السبت","الأحد","الاثنين","الثلاثاء","الأربعاء","الخميس","الجمعة"]
  .map((label, i) => ({ date: "2026-12-" + (12 + i), dow: i, label,
    weekdayTrips: 8, weekdayOccurrences: 4, expectedTrips: expected }));
const overall = { id: null, name: "الإجمالي", trips: 40, historyDays: 28,
  activeDays: 20, sufficient: true, missingTrips: 0, missingHistoryDays: 0,
  maxCell: 4,
  heatmap: [heatRow("السبت", 6, 4, { 20: 4, 21: 2 }),
    heatRow("الأحد", 5, 4), heatRow("الاثنين", 5, 4),
    heatRow("الثلاثاء", 5, 4), heatRow("الأربعاء", 5, 4),
    heatRow("الخميس", 6, 4), heatRow("الجمعة", 8, 4)],
  peakSlots: [{ rank: 1, label: "السبت", hour: 20, hourLabel: "20:00",
    count: 4, avgPerOccurrence: 1, sharePct: 10, avgConcurrent: 1.5,
    maxConcurrent: 3 }],
  peakHours: [{ hour: 20, hourLabel: "20:00", count: 9, avgPerDay: 0.32 }],
  next7: next7(2), expectedTotal: 14,
  recommendation: { cars: 2, reason: "ok", basisLabel: "السبت",
    basisHourLabel: "20:00", avgConcurrent: 1.5, maxConcurrent: 3,
    validDurationTrips: 38, excludedDurationTrips: 2 } };
const branchOk = Object.assign({}, overall,
  { id: "3", name: "رمسيس هيلتون" });
const branchLow = { id: "4", name: "هيلتون الزمالك", trips: 10,
  historyDays: 9, activeDays: 6, sufficient: false, missingTrips: 20,
  missingHistoryDays: 5, maxCell: 1,
  heatmap: overall.heatmap, peakSlots: [], peakHours: [],
  next7: next7(null), expectedTotal: null,
  recommendation: { cars: null, reason: "insufficient_data",
    validDurationTrips: 8, excludedDurationTrips: 2 } };
const d = { overall, branches: [branchOk, branchLow],
  forecastFrom: "2026-12-12", forecastTo: "2026-12-18",
  thresholds: { minTrips: 30, minHistoryDays: 14 } };
const heat = demandHeatmapHTML(overall);
const peak = demandPeakHTML(overall);
const peakEmpty = demandPeakHTML(branchLow);
const next = demandNext7HTML(d);
const rec = demandRecommendationHTML(d);
const insuff = demandInsufficientHTML(branchLow, d.thresholds);
ui.demand.unit = "4";
const selected = demandSelectedUnit(d);
console.log(JSON.stringify({
  heatMax: heat.includes("rgba(224,127,19,1.00)"),
  heatHalf: heat.includes("rgba(224,127,19,0.56)"),
  heatLabels: heat.includes("السبت") && heat.includes("مرات التكرار"),
  peakRow: peak.includes("20:00") && peak.includes("1.5")
    && peak.includes("أعلى ساعات بدء الرحلات"),
  peakEmptyHonest: peakEmpty.includes("لا توجد رحلات مقفلة"),
  nextExpected: next.includes("<b>2</b>") && next.includes("<b>14</b>"),
  nextDash: next.includes("غير كافية — ينقص 20 حركة و5 يوم"),
  recCars: rec.includes("<b>2 سيارة</b>")
    && rec.includes("متوسط تزامن 1.5"),
  recInsufficient: rec.includes("بيانات غير كافية بعد — ينقص 20"),
  insuffMissing: insuff.length > 0,
  suffSilent: demandInsufficientHTML(overall, d.thresholds) === "",
  selectedBranch: selected.id === "4"
}));
'''
open('/tmp/trav_demand_check.js', 'w', encoding='utf-8').write(node_src)
demand_run = subprocess.run(['node', '/tmp/trav_demand_check.js'],
                            capture_output=True, text=True)
check(demand_run.returncode == 0,
      'demand forecast UI builders run under node'
      + ('' if demand_run.returncode == 0 else ': ' + demand_run.stderr[:200]))
if demand_run.returncode == 0:
    import json as _json4
    demand_out = _json4.loads(demand_run.stdout)
    for key in ['heatMax', 'heatHalf', 'heatLabels', 'peakRow',
                'peakEmptyHonest', 'nextExpected', 'nextDash', 'recCars',
                'recInsufficient', 'insuffMissing', 'suffSilent',
                'selectedBranch']:
        check(demand_out[key] is True, f'demand node check: {key}')


# Feature 12: morning report for the manager (server aggregation
# reports.morning: revenue/trips/attendance for a chosen day default
# yesterday, current custody/safe + receivables aging + open alert
# counts + today's bookings + cars out now, supervisor branch-scoped,
# section permissions respected, safe owner-only, wa.me share text +
# copy, print sheet with logo, no schema change).
check(not _glob.glob(os.path.join(ROOT, 'migration-12-*.sql')),
      'feature 12 needs no migration (existing tables suffice)')
for token in ['function actionReportsMorning', "'reports.morning'",
              'function morningShareText', 'function morningPayKeys',
              'function morningBlankPay', 'function morningFinalizePay',
              'function morningScopeClause', 'function morningMoneyLine',
              'تقرير الصباح والبيانات المالية لا تظهر لدور مسؤول الصيانة',
              "vDate($_GET, ['date'], 'يوم التقرير', false, $yesterday)",
              'يوم التقرير لا يمكن أن يكون في المستقبل',
              "$scopeIds = $user['branch_ids']",
              "'scopeEmpty' => $scopeEmpty",
              "m.move_date = ?",
              'GROUP BY s.branch_id, mp.currency, mp.method',
              "hasPerm($user, 'custody.view')",
              'expectedCustody($shift)',
              "$entry['source'] = 'open_shifts'",
              "$entry['source'] = 'last_closed'",
              "'safeAvailable' => $owner",
              'FROM safe_withdrawals GROUP BY currency',
              "hasPerm($user, 'receivables.view')",
              "COALESCE(cb.id, r.branch_id) AS statement_branch_id",
              "'over30Amount' => num0($over30Amount)",
              "'thresholdAlertCount' => $thresholdAlertCount",
              "'agingAlertCount' => $agingAlertCount",
              "hasPerm($user, 'attendance.view')",
              'attendanceRoster($user)',
              "'absentCount' => count($absent)",
              "hasPerm($user, 'alerts.view')",
              "hasPerm($user, 'trip_flags.view')",
              "hasPerm($user, 'devices.view')",
              'deviceScopeUserIds($user)',
              "hasPerm($user, 'attendance.manage')",
              "hasPerm($user, 'maintenance.view')",
              'c.service_every > 0',
              'c.odometer >= c.last_service_km + c.service_every',
              "hasPerm($user, 'bookings.view')",
              'DATE(b.pickup_at) = ?',
              "hasPerm($user, 'fleet.view')",
              'fleetLiveData($user)',
              "$alerts['totalAvailable'] = $alertTotal",
              "$alerts['unavailableCount'] = $unavailable",
              'WhatsApp Business API',
              "['available' => false]",
              "$data['shareText'] = $scopeEmpty ? '' : morningShareText($data);"]:
    check(token in api, f'api.php morning report: {token}')
morning_body = api.split('function actionReportsMorning($user)', 1)[-1] \
                  .split('\nfunction ', 1)[0]
check("requirePerm($user, 'reports.view')" in morning_body
      and 'isMaintenance($user)' in morning_body
      and "$scopeIds = $user['branch_ids']" in morning_body
      and "'safeAvailable' => $owner" in morning_body,
      'morning RBAC: reports.view, maintenance denied, branch-scoped, safe owner-only')
check("'reports.morning'" in get_actions,
      'reports.morning is a GET action (auth required)')
check("'reports.view'" not in maint_seed,
      'maintenance seed has no reports.view (morning denied)')
for token in ['{ id: "morning", title: "تقرير الصباح"',
              'morning: { date: YEST }',
              'MORNING-BEGIN', 'MORNING-END',
              'RENDER.morning = function',
              'function refreshMorning', 'function morningKey',
              'function morningUnavailableHTML',
              'function morningBalancesText',
              'function morningRevenueHTML',
              'function morningCustodyHTML',
              'function morningReceivablesHTML',
              'function morningAttendanceHTML',
              'function morningAlertsHTML',
              'function morningBookingsHTML',
              'function morningCarsOutHTML',
              'function morningShareHTML',
              'function morningPrintHTML',
              'reports.morning?date=',
              'data-act="morning-retry"', 'data-act="morning-copy"',
              'data-act="morning-print"', 'data-goto="morning"',
              'id="morningDate"', 'id="morningShareText"',
              'https://wa.me/?text=',
              'مشاركة واتساب', 'نسخ نص الملخص', 'تنزيل نسخة للطباعة (التقرير)',
              'إيراد ورحلات يوم التقرير',
              'العهدة والخزنة — الآن',
              'رصيد الخزنة يظهر للمالك فقط',
              'المستحقات — الآن',
              'الحضور يوم التقرير',
              'بدون تسجيل حضور',
              'تنبيهات مفتوحة — الآن',
              'غير متاح بصلاحياتك',
              'حجوزات اليوم',
              'سيارات خارج الفرع الآن',
              'حسابك غير مرتبط بأي فرع بعد — تقرير الصباح يظهر هنا',
              'WhatsApp Business API',
              'sheetHead("صباح-"']:
    check(token in html, f'index.html morning report UI: {token}')
# Run the morning builders under node with stubs: revenue table, custody
# safe owner-only vs supervisor, unavailable sections show no numbers,
# alerts partial total note, share wa.me link, print sheet with logo head.
morning_js = html.split('/* MORNING-BEGIN */', 1)[-1] \
                 .split('/* MORNING-END */', 1)[0]
node_src = '''
const fmt = n => String(Math.round(n * 100) / 100);
const esc = s => String(s ?? "").replace(/[&<>"]/g, "");
const emptyHTML = m => "<empty>" + m + "</empty>";
const hasPerm = () => true;
const money = (n, cur) => fmt(n) + " " + ({EGP: "ج.م", USD: "$", EUR: "€"}[cur] || "ج.م");
const PAY_LBL = {cash: "نقدي", visa: "فيزا", hotel: "إضافة على الغرفة", casino: "ائتمان كازينو", room: "إضافة على الغرفة"};
const sheetHead = (serial, title) => "<head>" + serial + " " + title + " assets/logo.svg</head>";
const S = { role: "owner" };
const ui = { view: "morning", morning: { date: "2026-12-08" } };
const RENDER = {};
const api = async () => ({}); const toast = () => {}; const showLogin = () => {};
const TODAY = "2026-12-09";
const $ = () => ({ innerHTML: "", onchange: null });
const bindCommon = () => {};
''' + morning_js + '''
const pay = (cash, room) => ({
  cash: {amount: cash, count: cash ? 2 : 0},
  visa: {amount: 0, count: 0}, hotel: {amount: 0, count: 0},
  casino: {amount: 0, count: 0}, room: {amount: room, count: room ? 1 : 0}});
const d = {
  reportDate: "2026-12-08", today: "2026-12-09",
  generatedAt: "2026-12-09 08:00:00", scopeEmpty: false, isOwner: true,
  revenue: { date: "2026-12-08", tripsClosed: 3, tripsOpen: 1,
    tripsCancelled: 0, revenueEGP: 1500, revenueUSD: 20, revenueEUR: 0,
    byPay: pay(900, 600),
    byBranch: [
      {branchId: "1", name: "رمسيس هيلتون", type: "hotel", tripsClosed: 3,
       tripsOpen: 1, tripsCancelled: 0, revenueEGP: 1500, revenueUSD: 20,
       revenueEUR: 0, byPay: pay(900, 600)},
      {branchId: "2", name: "هيلتون الزمالك", type: "hotel", tripsClosed: 0,
       tripsOpen: 0, tripsCancelled: 0, revenueEGP: 0, revenueUSD: 0,
       revenueEUR: 0, byPay: pay(0, 0)}]},
  custody: { available: true, safeAvailable: true,
    branches: [
      {branchId: "1", name: "رمسيس هيلتون", source: "open_shifts",
       balances: {EGP: 5000, USD: 20, EUR: 0}, openShiftCount: 1,
       shifts: [{serial: 7, type: "صباحية", date: "2026-12-09",
                 supervisor: "زياد", balances: {EGP: 5000, USD: 20, EUR: 0}}],
       lastClosed: null},
      {branchId: "2", name: "هيلتون الزمالك", source: "none",
       balances: null, openShiftCount: 0, shifts: [], lastClosed: null}],
    totals: {EGP: 5000, USD: 20, EUR: 0},
    safe: {balances: {EGP: 9000, USD: 0, EUR: 0}, withdrawalsCount: 4}},
  receivables: { available: true, asOf: "2026-12-09", totalUnpaid: 7000,
    count: 5, over30Amount: 2000, over30Count: 2,
    oldestDate: "2026-10-01", oldestAgeDays: 69,
    aging: {current: {amount: 1000, count: 1}, d1_30: {amount: 2000, count: 1},
            d31_60: {amount: 2000, count: 1}, over60: {amount: 2000, count: 2}},
    byPartyType: {room: {amount: 6000, count: 4}, hotel: {amount: 0, count: 0},
                  casino: {amount: 1000, count: 1}},
    branches: [{branchId: "1", name: "رمسيس هيلتون", balance: 7000, count: 5,
                oldestDate: "2026-10-01", oldestAgeDays: 69, threshold: 5000,
                thresholdExceeded: true, agingExceeded: false}],
    agingAlertDays: 0, thresholdAlertCount: 1, agingAlertCount: 0},
  attendance: { available: true, date: "2026-12-08", rosterCount: 3,
    presentCount: 2, lateCount: 1, absentCount: 1,
    late: [{userId: "2", name: "زياد", time: "09:40", branchName: "رمسيس هيلتون"}],
    absent: [{userId: "3", name: "موظف غائب", role: "supervisor"}]},
  alerts: { odometer: {available: true, open: 1, acknowledged: 1, unresolved: 2},
    tripFlags: {available: false},
    pendingDevices: {available: true, count: 1},
    pendingAttendance: {available: true, count: 2},
    maintenanceDue: {available: true, count: 1, truncated: false,
      cars: [{carId: "9", plate: "أ ب ج 123", model: "هيونداي",
              branchId: "1", branchName: "رمسيس هيلتون", odometer: 51000,
              dueKm: 50000, overdueKm: 1000, baseStatus: "available"}]},
    carried: {available: true, count: 1, overdueCount: 1},
    totalAvailable: 7, unavailableCount: 1},
  bookingsToday: { available: true, date: "2026-12-09", total: 2,
    activeCount: 1, truncated: false,
    byStatus: {new: 1, confirmed: 0, assigned: 0, in_progress: 0,
               completed: 1, cancelled: 0, no_show: 0},
    list: [{id: "5", branchId: "1", branchName: "رمسيس هيلتون",
            clientName: "عميل", roomNo: "101", pickupAt: "2026-12-09 10:00:00",
            pickupTime: "10:00", from: "الفندق", to: "المطار",
            status: "new", statusLbl: "جديد", carPlate: "", driverName: ""}]},
  carsOut: { available: true, generatedAt: "2026-12-09 08:00:00",
    summary: {out: 1, available: 3, overdue: 1, maintenance: 0},
    out: [{movementId: "8", plate: "أ ب ج 123", model: "هيونداي",
           driverName: "سائق", branchId: "1", branchName: "رمسيس هيلتون",
           from: "الفندق", to: "المطار", outAt: "2026-12-09 06:00:00",
           outTime: "06:00", elapsedMinutes: 120,
           expectedReturnAt: "2026-12-09 07:00:00",
           overdue: true, overdueMinutes: 60}]},
  carriedMovements: {available: true, count: 1, overdueCount: 1,
    list: [{movementId: "8", shiftId: "3", branchId: "1",
            branchName: "رمسيس هيلتون", carId: "9", plate: "أ ب ج 123",
            driverId: "4", driverName: "سائق", lastLocation: "المطار",
            chainRootId: "8", chainSeq: 1, isChained: false,
            hoursOut: 26, overdue: true, severity: "high"}]},
  notes: ["ملحوظة"],
  shareText: "تقرير الصباح — Travitell Egypt\\nالإيراد: 1500 ج.م"};
const rev = morningRevenueHTML(d);
const custOwner = morningCustodyHTML(d);
const dSup = JSON.parse(JSON.stringify(d));
dSup.custody.safeAvailable = false; dSup.custody.safe = null;
const custSup = morningCustodyHTML(dSup);
const dNoCust = JSON.parse(JSON.stringify(d));
dNoCust.custody = {available: false, safeAvailable: false, safe: null};
const custNone = morningCustodyHTML(dNoCust);
const recv = morningReceivablesHTML(d);
const att = morningAttendanceHTML(d);
const alerts = morningAlertsHTML(d);
const bk = morningBookingsHTML(d);
const cars = morningCarsOutHTML(d);
const share = morningShareHTML(d);
const print = morningPrintHTML(d);
const carriedHtml = morningCarriedHTML(d);
const carriedDenied = morningCarriedHTML({carriedMovements:
  {available: false, count: 0, overdueCount: 0, list: []}});
const carriedAbsent = morningCarriedHTML(null);
console.log(JSON.stringify({
  revenueTotals: rev.includes("1500") && rev.includes("900") && rev.includes("600"),
  revenueZeroBranch: rev.includes("هيلتون الزمالك"),
  custodyOpen: custOwner.includes("5000") && custOwner.includes("مسلسل 7"),
  custodyNoShiftDash: custOwner.includes("لا توجد وردية لهذا الفرع بعد"),
  safeOwner: custOwner.includes("الخزنة الرئيسية") && custOwner.includes("9000"),
  safeHiddenSupervisor: custSup.includes("رصيد الخزنة يظهر للمالك فقط") && !custSup.includes("9000"),
  custodyUnavailable: custNone.includes("غير متاح بصلاحياتك"),
  recvAging: recv.includes("7000") && recv.includes("أكثر من 60 يوماً") && recv.includes("تجاوز حد الرصيد"),
  attendanceLists: att.includes("زياد") && att.includes("09:40") && att.includes("موظف غائب") && att.includes("لا يعني غياباً مؤكداً"),
  alertsPartial: alerts.includes("7 تنبيه") && alerts.includes("غير متاح بصلاحياتك") && alerts.includes("صيانة تنبؤية متأخرة/قريبة") && alerts.includes("حركات مرحّلة ما تزال مفتوحة"),
  bookingsToday: bk.includes("عميل") && bk.includes("10:00") && bk.includes("حجز قائم"),
  carsOutOverdue: cars.includes("متأخرة عن الرجوع المتوقع") && cars.includes("أ ب ج 123"),
  shareWa: share.includes("https://wa.me/?text=") && share.includes("morning-copy"),
  carriedServerList: carriedHtml.includes("حركات مرحّلة خارج الفرع") && carriedHtml.includes("المطار") && carriedHtml.includes("متأخرة أكثر من 12 ساعة"),
  carriedDeniedEmpty: carriedDenied === "",
  carriedAbsentSafe: carriedAbsent === "",
  shareCarried: share.includes("حركات مرحّلة خارج الفرع (1)"),
  printCarried: print.includes("مرحّلة خارج الفرع — أ ب ج 123"),
  printLogo: print.includes("صباح-2026-12-08") && print.includes("assets/logo.svg") && print.includes("تقرير الصباح")
}));
'''
open('/tmp/trav_morning_check.js', 'w', encoding='utf-8').write(node_src)
morning_run = subprocess.run(['node', '/tmp/trav_morning_check.js'],
                             capture_output=True, text=True)
check(morning_run.returncode == 0,
      'morning report UI builders run under node'
      + ('' if morning_run.returncode == 0 else ': ' + morning_run.stderr[:200]))
if morning_run.returncode == 0:
    import json as _json5
    morning_out = _json5.loads(morning_run.stdout)
    for key in ['revenueTotals', 'revenueZeroBranch', 'custodyOpen',
                'custodyNoShiftDash', 'safeOwner', 'safeHiddenSupervisor',
                'custodyUnavailable', 'recvAging', 'attendanceLists',
                'alertsPartial', 'bookingsToday', 'carsOutOverdue',
                'carriedServerList', 'carriedDeniedEmpty',
                'carriedAbsentSafe', 'shareCarried', 'printCarried',
                'shareWa', 'printLogo']:
        check(morning_out[key] is True, f'morning node check: {key}')


# Feature 13: predictive maintenance by km (oil on existing
# cars.service_every/last_service_km, custom maintenance_schedules
# interval_km and/or interval_days + last-done baseline, license +
# insurance expiry, server-computed overdue/due_soon/ok/unknown against
# the owner warning window, bell/dashboard + maintenance page alerts,
# recording resets the schedule, owner/maintenance manage, supervisor
# view branch-scoped, default items seeded only by the owner).
mig13_path = os.path.join(ROOT, 'migration-13-predictive-maintenance.sql')
check(os.path.isfile(mig13_path), 'migration-13-predictive-maintenance.sql exists')
mig13 = open(mig13_path, encoding='utf-8').read() if os.path.isfile(mig13_path) else ''
for token in ['CREATE TABLE IF NOT EXISTS maintenance_schedules',
              'ADD COLUMN IF NOT EXISTS insurance_exp',
              'ADD COLUMN IF NOT EXISTS schedule_id',
              'ADD INDEX IF NOT EXISTS idx_maintenance_records_schedule',
              'fk_maintenance_records_schedule',
              "('maintenance_warn_km', '500')",
              "('maintenance_warn_days', '30')",
              "r.code = 'supervisor' AND p.code = 'maintenance.manage'",
              'INSERT IGNORE INTO settings']:
    check(token in mig13, f'migration-13 idempotent/wired: {token}')
check('INSERT INTO maintenance_schedules' not in mig13
      and 'INSERT IGNORE INTO maintenance_schedules' not in mig13,
      'migration-13 seeds no schedule items/dates for existing cars')
for token in ['CREATE TABLE IF NOT EXISTS maintenance_schedules',
              'interval_km DECIMAL(12,1) NULL',
              'interval_days INT UNSIGNED NULL',
              'last_done_km DECIMAL(12,1) NULL',
              'last_done_date DATE NULL',
              'insurance_exp DATE NULL',
              'schedule_id INT UNSIGNED NULL',
              "('maintenance_warn_km', '500')",
              "('maintenance_warn_days', '30')"]:
    check(token in schema, f'schema predictive maintenance: {token}')
sup_seed13 = schema.split("WHERE r.code = 'supervisor'")[0] \
    .rsplit('INSERT IGNORE INTO role_permissions', 1)[-1]
maint_seed13 = schema.split("WHERE r.code = 'maintenance'")[0] \
    .rsplit('INSERT IGNORE INTO role_permissions', 1)[-1]
check("'maintenance.view'" in sup_seed13
      and "'maintenance.manage'" not in sup_seed13,
      'supervisor seed: maintenance view only (branch-scoped)')
check("'maintenance.view'" in maint_seed13
      and "'maintenance.manage'" in maint_seed13,
      'maintenance seed: view + manage')
for token in ['function maintenanceDueStatus',
              'function maintenanceExpiryStatus',
              'function maintenanceOilStatus',
              'function shapeMaintenanceSchedule',
              'function maintenanceSchedulesForUser',
              'function maintenanceAlertItems',
              'function maintenanceScheduleFields',
              'function actionMaintenanceScheduleCreate',
              'function actionMaintenanceScheduleUpdate',
              'function actionMaintenanceScheduleDelete',
              'function actionMaintenanceScheduleSeedDefaults',
              'function actionMaintenanceCarServiceUpdate',
              "'maintenance.schedule_create'",
              "'maintenance.schedule_update'",
              "'maintenance.schedule_delete'",
              "'maintenance.schedule_seed_defaults'",
              "'maintenance.car_service_update'",
              "'maintenanceSchedules' => maintenanceSchedulesForUser($user, $settings)",
              "'oilDue'", "'licenseDue'", "'insuranceDue'",
              "'insuranceExp'",
              "'maintWarnKm'", "'maintWarnDays'",
              "'maintenance_warn_km' => 500.0",
              "'maintenance_warn_days' => 30.0",
              'if ($remainingKm <= 0) { $kmStatus = \'overdue\'; }',
              'elseif ($warnKm > 0 && $remainingKm <= $warnKm)',
              'if ($remainingDays <= 0) { $dayStatus = \'overdue\'; }',
              'elseif ($warnDays > 0 && $remainingDays <= $warnDays)',
              "$kmStatus = 'unknown';",
              "$dayStatus = 'unknown';",
              'if ($remainingDays < 0) { $status = \'overdue\'; }',
              'يجب تحديد فترة للبند',
              'تاريخ آخر مرة لا يمكن أن يكون في المستقبل',
              'تاريخ الصيانة لا يمكن أن يكون في المستقبل',
              'بند جدول الصيانة غير موجود لهذه السيارة أو موقوف',
              'SET last_done_km = ?, last_done_date = ?',
              "mb_strpos($type, 'زيت')",
              'يوجد بند نشط بنفس الاسم لهذه السيارة بالفعل',
              'maintenanceAlertItems(',
              "'overdueCount'", "'dueSoonCount'"]:
    check(token in api, f'api.php predictive maintenance: {token}')
for fn in ['actionMaintenanceCreate', 'actionMaintenanceScheduleCreate',
           'actionMaintenanceScheduleUpdate',
           'actionMaintenanceScheduleDelete',
           'actionMaintenanceCarServiceUpdate']:
    body13 = api.split(f'function {fn}($user)', 1)[-1].split('\nfunction ', 1)[0]
    check("requirePerm($user, 'maintenance.manage')" in body13
          and 'canAccessCar($user' in body13 or
          "requirePerm($user, 'maintenance.manage')" in body13
          and 'requireScheduleAccess($user' in body13,
          f'{fn} RBAC: maintenance.manage + car/branch scope')
seed_body = api.split('function actionMaintenanceScheduleSeedDefaults($user)', 1)[-1] \
    .split('\nfunction ', 1)[0]
check('requireOwner($user)' in seed_body
      and "requirePerm($user, 'maintenance.manage')" in seed_body
      and 'موجود من قبل وتخطّيناه' in seed_body,
      'seed defaults: owner only, existing items skipped not reset')
sched_for_user = api.split('function maintenanceSchedulesForUser($user, $settings)', 1)[-1] \
    .split('\nfunction ', 1)[0]
check("hasPerm($user, 'maintenance.view')" in sched_for_user
      and "inPlaceholders($user['branch_ids'])" in sched_for_user
      and 'isMaintenance($user)' in sched_for_user,
      'schedules bootstrap: maintenance.view, supervisor branch-scoped')
post_actions13 = api.split('$postActions', 1)[-1].split('try {', 1)[0]
for act in ['maintenance.schedule_create', 'maintenance.schedule_update',
            'maintenance.schedule_delete',
            'maintenance.schedule_seed_defaults',
            'maintenance.car_service_update']:
    check(f"'{act}'" in post_actions13, f'{act} is a POST action (CSRF)')
for token in ['maintenanceSchedules: []',
              '"maintenanceSchedules"',
              'maintWarnKm: 500, maintWarnDays: 30',
              'id="setMaintWarnKm"', 'id="setMaintWarnDays"',
              'تنبيه قبل (كم) — 0 = إيقاف',
              'maintWarnKm: maintWarnKm, maintWarnDays: maintWarnDays',
              'MAINT13-BEGIN', 'MAINT13-END',
              'function maintStatusPill', 'function maintRemainText',
              'function maintIntervalText', 'function maintLastDoneText',
              'function maintDueText',
              'data-tab="schedules"', 'جدول الصيانة التنبؤية',
              'data-act="add-schedule"', "data-act='edit-schedule'",
              "data-act='delete-schedule'", "data-act='record-schedule'",
              'data-act="seed-schedules"', "data-act='car-service'",
              'function scheduleModal', 'function seedSchedulesModal',
              'function carServiceModal',
              'maintenance.schedule_create', 'maintenance.schedule_update',
              'maintenance.schedule_delete',
              'maintenance.schedule_seed_defaults',
              'maintenance.car_service_update',
              'schedule_id: schedId',
              'إضافة بنود افتراضية لسيارة',
              'لا توجد بنود صيانة تنبؤية بعد',
              'عرض الصيانة غير مفتوح لحسابك',
              'إدارة الصيانة بصلاحية إدارة الصيانة فقط — المشرف يعرض فقط',
              'انتهاء التأمين', 'id="ncIns"', 'id="csIns"',
              'صيانة تنبؤية متأخرة/قريبة']:
    check(token in html, f'index.html predictive maintenance UI: {token}')
check('value="2027-12-31"' not in html,
      'add-car no longer prefills a fake license expiry date')
fallback13 = html.split('const ROLE_DEFAULT_FALLBACK', 1)[-1].split('};', 1)[0]
sup_fallback = fallback13.split('supervisor: [', 1)[-1].split(']', 1)[0]
check('"maintenance.view"' in sup_fallback
      and '"maintenance.manage"' not in sup_fallback,
      'UI role fallback: supervisor maintenance view only')
# Run the maintenance label helpers under node.
maint13_js = html.split('/* MAINT13-BEGIN */', 1)[-1] \
    .split('/* MAINT13-END */', 1)[0]
node13_src = "const fmt = n => String(Math.round(n * 100) / 100);\n" \
    + maint13_js + """
console.log(JSON.stringify({
  overduePill: maintStatusPill("overdue").includes("متأخر"),
  soonPill: maintStatusPill("due_soon").includes("قريب"),
  unknownPill: maintStatusPill("unknown").includes("غير معروف"),
  remainOverKm: maintRemainText({remainingKm: -250, remainingDays: null}).includes("تجاوز بـ250 كم"),
  remainSoonDays: maintRemainText({remainingKm: null, remainingDays: 5}).includes("متبقي 5 يوم"),
  remainUnknown: maintRemainText({remainingKm: null, remainingDays: null}).includes("لا يوجد أساس"),
  intervalBoth: maintIntervalText({intervalKm: 30000, intervalDays: 365}).includes("كل 30000 كم"),
  lastDoneEmpty: maintLastDoneText({lastDoneKm: null, lastDoneDate: null}) === "غير مسجل",
  dueText: maintDueText({dueKm: 80000, dueDate: null}).includes("80000 كم")
}));
"""
open('/tmp/trav_maint13_check.js', 'w', encoding='utf-8').write(node13_src)
maint13_run = subprocess.run(['node', '/tmp/trav_maint13_check.js'],
                             capture_output=True, text=True)
check(maint13_run.returncode == 0,
      'maintenance label helpers run under node'
      + ('' if maint13_run.returncode == 0 else ': ' + maint13_run.stderr[:200]))
if maint13_run.returncode == 0:
    import json as _json13
    maint13_out = _json13.loads(maint13_run.stdout)
    for key in ['overduePill', 'soonPill', 'unknownPill', 'remainOverKm',
                'remainSoonDays', 'remainUnknown', 'intervalBoth',
                'lastDoneEmpty', 'dueText']:
        check(maint13_out[key] is True, f'maintenance node check: {key}')



# Feature 14: full car file (dossier extends QR car history: photos +
# license/insurance/other document scans image-or-PDF under uploads/cars/
# served RBAC-only, violations log, manual fuel log + consumption
# full-tank-first vs fleet-median outlier, shift fuel expenses derived
# separately and never merged, owner/maintenance manage via
# cars.manage OR maintenance.manage, supervisor view branch-scoped,
# maintenance sees only fuel/violation/maintenance totals).
mig14_path = os.path.join(ROOT, 'migration-14-car-file.sql')
check(os.path.isfile(mig14_path), 'migration-14-car-file.sql exists')
mig14 = open(mig14_path, encoding='utf-8').read() if os.path.isfile(mig14_path) else ''
for token in ['CREATE TABLE IF NOT EXISTS car_attachments',
              'CREATE TABLE IF NOT EXISTS car_violations',
              'CREATE TABLE IF NOT EXISTS car_fuel_entries',
              "ENUM('photo', 'license', 'insurance', 'other_doc')",
              'is_full_tank TINYINT(1)',
              'is_paid TINYINT(1)',
              'uploads/cars/',
              'cars.manage OR maintenance.manage']:
    check(token in mig14, f'migration-14 idempotent/wired: {token}')
check('INSERT INTO car_attachments' not in mig14
      and 'INSERT INTO car_violations' not in mig14
      and 'INSERT INTO car_fuel_entries' not in mig14,
      'migration-14 seeds no demo dossier rows')
for token in ['CREATE TABLE IF NOT EXISTS car_attachments',
              'CREATE TABLE IF NOT EXISTS car_violations',
              'CREATE TABLE IF NOT EXISTS car_fuel_entries',
              'liters DECIMAL(10,2)',
              'odometer DECIMAL(12,1) NOT NULL DEFAULT 0',
              'authority VARCHAR(150)',
              'paid_date DATE NULL',
              'fk_car_attachments_car',
              'fk_car_violations_driver',
              'fk_car_fuel_entries_car']:
    check(token in schema, f'schema car file: {token}')
for token in ['function carFileKindAr',
              'function canManageCarFile',
              'function requireCarFileView',
              'function requireCarFileManage',
              'function shapeCarAttachment',
              'function carFileDecodeUpload',
              'function carFileSaveUpload',
              'function carFuelConsumption',
              'function carFileMedian',
              'function carFuelFleetComparison',
              'function carFileData',
              'function actionCarsFile',
              'function actionCarsFileAttachment',
              'function actionCarsFileUpload',
              'function actionCarsFileDelete',
              'function carViolationFields',
              'function actionCarsViolationCreate',
              'function actionCarsViolationUpdate',
              'function actionCarsViolationDelete',
              'function carFuelFields',
              'function actionCarsFuelCreate',
              'function actionCarsFuelUpdate',
              'function actionCarsFuelDelete',
              "'carFile'          => $carFile",
              '$carFile = carFileData($user, $car);',
              "hasPerm($user, 'cars.manage')",
              "hasPerm($user, 'maintenance.manage')",
              "requirePerm($user, 'cars.view')",
              'uploads/cars/',
              "substr($bin, 0, 5) === '%PDF-'",
              '3145728',
              'getimagesizefromstring',
              'random_bytes(16)',
              "'method'         => $sufficient ? $method : null",
              "$method = 'full_tank';",
              "$method = 'odometer_interval';",
              'if ($distance >= 20 && $pendingLiters > 0)',
              'count($others) >= 3',
              "$ownConsumption['intervalCount'] >= 2",
              '$median * 1.3',
              "'outlierThresholdPct' => 30",
              'FROM shift_expenses se',
              "'source'     => 'shift_expense'",
              "'source'     => 'manual'",
              'car_file_upload:1',
              'car_file_delete:1',
              'car_file_view:1',
              'تاريخ المخالفة لا يمكن أن يكون في المستقبل',
              'تاريخ تعبئة الوقود لا يمكن أن يكون في المستقبل',
              'حقل «اللترات» مطلوب ويجب أن يكون أكبر من صفر',
              'إدارة ملف السيارة بصلاحية إدارة السيارات أو إدارة الصيانة فقط']:
    check(token in api, f'api.php car file: {token}')
shape_att = api.split('function shapeCarAttachment($r)', 1)[-1] \
    .split('\nfunction ', 1)[0]
check('file_path' not in shape_att
      and 'cars.file_attachment' in shape_att,
      'shapeCarAttachment never exposes stored file_path')
for fn in ['actionCarsFileUpload', 'actionCarsFileDelete',
           'actionCarsViolationCreate', 'actionCarsViolationUpdate',
           'actionCarsViolationDelete', 'actionCarsFuelCreate',
           'actionCarsFuelUpdate', 'actionCarsFuelDelete']:
    body14 = api.split(f'function {fn}($user)', 1)[-1].split('\nfunction ', 1)[0]
    check('requireCarFileManage($user' in body14
          and 'audit((int)$user' in body14,
          f'{fn} RBAC manage + audited')
view_body14 = api.split('function actionCarsFileAttachment($user)', 1)[-1] \
    .split('\nfunction ', 1)[0]
check('requireCarFileView($user' in view_body14
      and 'Content-Security-Policy: sandbox' in view_body14,
      'attachment streaming: cars.view + car scope, PDF sandboxed')
get_actions14 = api.split('$getActions', 1)[-1].split('$postActions', 1)[0]
for act in ['cars.file', 'cars.file_attachment']:
    check(f"'{act}'" in get_actions14, f'{act} is a GET action')
post_actions14 = api.split('$postActions', 1)[-1].split('try {', 1)[0]
for act in ['cars.file_upload', 'cars.file_delete',
            'cars.violation_create', 'cars.violation_update',
            'cars.violation_delete', 'cars.fuel_create',
            'cars.fuel_update', 'cars.fuel_delete']:
    check(f"'{act}'" in post_actions14, f'{act} is a POST action (CSRF)')
for token in ['CARFILE14-BEGIN', 'CARFILE14-END',
              'function carFilePaidPill',
              'function carFileMethodLbl',
              'function carFileConsumptionText',
              'function carFileHTML',
              'function bindCarFile',
              'function violationModal',
              'function fuelModal',
              'function carFileUploadFiles',
              'ملف السيارة',
              'صور السيارة',
              'المستندات',
              'انتهاء رخصة السيارة',
              'المخالفات',
              'الوقود والاستهلاك',
              'بيانات الوقود غير كافية لحساب الاستهلاك بعد',
              'تنبيه استهلاك شاذ',
              'مصروفات وقود الورديات (منفصلة)',
              'لا توجد صور مسجلة لهذه السيارة بعد',
              'لا توجد مستندات مرفوعة لهذه السيارة بعد',
              'لا توجد مخالفات مسجلة لهذه السيارة بعد',
              'لا توجد تعبئات وقود يدوية مسجلة لهذه السيارة بعد',
              'id="cfPhotoFiles"', 'multiple',
              'id="cfPhotoCam"', 'capture="environment"',
              'id="cfDocFile"', 'accept="image/*,application/pdf"',
              'data-cf-act="add-violation"',
              'data-cf-act="add-fuel"',
              'cars.file_upload', 'cars.file_delete',
              'cars.violation_create', 'cars.violation_update',
              'cars.violation_delete',
              'cars.fuel_create', 'cars.fuel_update', 'cars.fuel_delete',
              'carFileHTML(data)', 'bindCarFile(data)',
              'api.php']:
    check(token in html, f'index.html car file UI: {token}')
# Run the car-file label helpers under node.
carfile14_js = html.split('/* CARFILE14-BEGIN */', 1)[-1] \
    .split('/* CARFILE14-END */', 1)[0]
node14_src = carfile14_js + """
console.log(JSON.stringify({
  paidPill: carFilePaidPill(true).includes("مدفوعة"),
  unpaidPill: carFilePaidPill(false).includes("غير مدفوعة"),
  fullTankLbl: carFileMethodLbl("full_tank").includes("فل تانك"),
  odoLbl: carFileMethodLbl("odometer_interval").includes("تقريبي"),
  insufficient: carFileConsumptionText({consumption: {sufficient: false, per100: null}}).includes("غير كافية"),
  sufficient: carFileConsumptionText({consumption: {sufficient: true, per100: 9.5, method: "full_tank", intervalCount: 2, totalLiters: 76, totalDistanceKm: 800}}).includes("9.5 لتر/100 كم")
}));
"""
open('/tmp/trav_carfile14_check.js', 'w', encoding='utf-8').write(node14_src)
carfile14_run = subprocess.run(['node', '/tmp/trav_carfile14_check.js'],
                               capture_output=True, text=True)
check(carfile14_run.returncode == 0,
      'car file label helpers run under node'
      + ('' if carfile14_run.returncode == 0 else ': ' + carfile14_run.stderr[:200]))
if carfile14_run.returncode == 0:
    import json as _json14
    carfile14_out = _json14.loads(carfile14_run.stdout)
    for key in ['paidPill', 'unpaidPill', 'fullTankLbl', 'odoLbl',
                'insufficient', 'sufficient']:
        check(carfile14_out[key] is True, f'car file node check: {key}')



# Feature 15: client tracking link (public token link per booking/open
# movement, hash-only storage, one active link per trip, expiry +
# completed+2h cutoff, revoke, per-IP token-guessing rate limit,
# strict public whitelist, WhatsApp share to client phone, RBAC
# bookings.manage/movements.manage branch-scoped, audited).
mig15_path = os.path.join(ROOT, 'migration-15-tracking-links.sql')
check(os.path.isfile(mig15_path), 'migration-15-tracking-links.sql exists')
mig15 = open(mig15_path, encoding='utf-8').read() if os.path.isfile(mig15_path) else ''
for token in ['CREATE TABLE IF NOT EXISTS tracking_links',
              'CREATE TABLE IF NOT EXISTS tracking_attempts',
              'token_hash CHAR(64) NOT NULL',
              'uq_tracking_links_token_hash',
              'booking_id INT UNSIGNED NULL',
              'movement_id INT UNSIGNED NULL',
              'expires_at DATETIME NOT NULL',
              'revoked_at DATETIME NULL',
              'last_viewed_at DATETIME NULL',
              'view_count INT UNSIGNED NOT NULL DEFAULT 0',
              'fk_tracking_links_booking',
              'fk_tracking_links_movement',
              'fk_tracking_links_branch',
              'idx_tracking_attempts_ip_time',
              'SHA-256',
              'track.html?token=',
              'bookings.manage',
              'movements.manage']:
    check(token in mig15, f'migration-15 idempotent/wired: {token}')
check('INSERT INTO tracking_links' not in mig15
      and 'INSERT INTO tracking_attempts' not in mig15
      and 'INSERT IGNORE INTO permissions' not in mig15,
      'migration-15 seeds no demo links and no new permissions')
for token in ['CREATE TABLE IF NOT EXISTS tracking_links',
              'CREATE TABLE IF NOT EXISTS tracking_attempts',
              'token_hash CHAR(64) NOT NULL',
              'uq_tracking_links_token_hash',
              'fk_tracking_links_booking',
              'fk_tracking_links_movement',
              'fk_tracking_links_created_by',
              'fk_tracking_links_revoked_by']:
    check(token in schema, f'schema tracking: {token}')
for token in ['function shapeTrackingLinkMeta',
              'function trackingDriverFirstName',
              'function actionTrackingGenerate',
              'function actionTrackingRevoke',
              'function trackingRecordFailure',
              'function trackingStatus',
              'function actionTrackView',
              "define('TRACKING_MAX_FAILURES', 20)",
              "define('TRACKING_WINDOW_MINUTES', 15)",
              'bin2hex(random_bytes(32))',
              "hash('sha256', $token)",
              "'token'       => $token",
              "'urlPath'     => 'track.html?token=' . $token",
              'إنشاء رابط تتبع عميل',
              'إلغاء رابط تتبع عميل',
              'tracking_link_id:',
              'replaced:',
              "'trackingLink'     => $trackingLink",
              "'trackingLink'  => shapeTrackingLinkMeta($r)",
              "$m['trackingLink'] = shapeTrackingLinkMeta($r)"]:
    check(token in api, f'api.php tracking: {token}')
check(api.count('LEFT JOIN tracking_links tl ON tl.id = (') >= 3,
      'active tracking link joined for bookings + fleet + bootstrap movements')
gen_body15 = api.split('function actionTrackingGenerate($user)', 1)[-1] \
    .split('\nfunction ', 1)[0]
for token in ["requirePerm($user, 'bookings.manage')",
              "requirePerm($user, 'movements.manage')",
              'getBooking($user, $bookingId, true)',
              'requireBranchAccess($user, (int)$movement[\'branch_id\'])',
              "['confirmed', 'assigned', 'in_progress']",
              "$movement['status'] !== 'open'",
              '$pickupTs + 24 * 3600',
              'time() + 12 * 3600',
              '$expectedTs + 2 * 3600',
              'UPDATE tracking_links',
              'revoked_at = NOW(), revoked_by = ?',
              'INSERT INTO tracking_links',
              'audit((int)$user']:
    check(token in gen_body15, f'tracking.generate RBAC/expiry/audit: {token}')
check('client_phone' in gen_body15 and 'never stored' in gen_body15,
      'tracking.generate: client phone validated for WhatsApp, never stored')
rev_body15 = api.split('function actionTrackingRevoke($user)', 1)[-1] \
    .split('\nfunction ', 1)[0]
for token in ["requirePerm($user, 'bookings.manage')",
              "requirePerm($user, 'movements.manage')",
              "requireBranchAccess($user, (int)$link['branch_id'])",
              'alreadyRevoked',
              'audit((int)$user']:
    check(token in rev_body15, f'tracking.revoke RBAC/audit: {token}')
view_body15 = api.split('function actionTrackView()', 1)[-1] \
    .split('\nfunction ', 1)[0]
check('requireAuth' not in view_body15 and 'requirePerm' not in view_body15,
      'track.view is unauthenticated (token only)')
for token in ['FROM tracking_attempts',
              'TRACKING_MAX_FAILURES',
              "fail(429, 'too_many_attempts'",
              "preg_match('/^[a-f0-9]{64}$/', $token)",
              "hash('sha256', $token)",
              "fail(410, 'tracking_revoked'",
              "fail(410, 'tracking_expired'",
              "fail(410, 'tracking_cancelled'",
              "fail(404, 'tracking_not_found'",
              'أُلغي رابط التتبع هذا',
              'انتهت صلاحية رابط التتبع',
              'هذه الرحلة أُلغيت',
              'strtotime($completedAt) + 2 * 3600 < time()',
              'FROM fleet_location_pings WHERE movement_id = ?',
              'https://www.google.com/maps?q=',
              'FLEET_PING_STALE_MINUTES',
              'trackingDriverFirstName($driver[\'name\'])',
              'view_count = view_count + 1']:
    check(token in view_body15, f'track.view security/expiry/ping: {token}')
# Public payload is a strict whitelist: exact key set, no private fields
# ever selected or returned (price/phone/room/notes/client identifiers).
payload15 = view_body15.rsplit('out([', 1)[-1]
keys15 = re.findall(r"'(\w+)'\s*=>", payload15)
check(keys15 == ['status', 'statusLbl', 'statusStep', 'branchName',
                 'pickupAt', 'pickupLabel', 'from', 'to', 'carModel',
                 'carPlate', 'driverFirstName', 'ping', 'expiresAt',
                 'generatedAt'],
      f'track.view payload whitelist exact keys: {keys15}')
for bad in ['client_phone', 'room_no', 'client_ref', 'receipt_no',
            'expected_price', 'suggested_price', "'price'", "'notes'",
            'd.phone', 'driver_phone', 'client_name', 'cancel_reason']:
    check(bad not in view_body15,
          f'track.view never touches private field {bad}')
status_body15 = api.split('function trackingStatus($booking, $movement)', 1)[-1] \
    .split('\nfunction ', 1)[0]
for token in ["'completed', 'اكتملت الرحلة', 5",
              "'in_progress', 'الرحلة جارية الآن', 4",
              "'on_way', 'السيارة في الطريق إليك', 3",
              "'assigned', 'تم تعيين السيارة والسائق', 2",
              "'confirmed', 'تم تأكيد الحجز', 1",
              'dispatched_at',
              '$pickupTs - 90 * 60']:
    check(token in status_body15, f'tracking status mapping: {token}')
public15 = api.split('$publicGetActions', 1)[-1].split('$getActions', 1)[0]
check("'track.view'" in public15, 'track.view is the public GET action')
get_actions15 = api.split('$getActions', 1)[-1].split('$postActions', 1)[0]
check("'track.view'" not in get_actions15,
      'track.view not behind authenticated GET actions')
post_actions15 = api.split('$postActions', 1)[-1].split('try {', 1)[0]
for act in ['tracking.generate', 'tracking.revoke']:
    check(f"'{act}'" in post_actions15, f'{act} is a POST action (CSRF)')
check("'track.view'" not in post_actions15, 'track.view is not a POST action')
check('actionTrackView();' in api.split('try {', 1)[-1].split('$getActions', 1)[0]
      or 'in_array($action, $publicGetActions, true)' in api,
      'dispatcher routes public track.view before authenticated actions')
# Public page track.html
track_path = os.path.join(PH, 'track.html')
check(os.path.isfile(track_path), 'public_html/track.html exists')
track_html = open(track_path, encoding='utf-8').read() if os.path.isfile(track_path) else ''
for token in ['assets/logo.svg', 'assets/logo-white.svg',
              'assets/favicon.ico',
              'name="robots" content="noindex, nofollow"',
              'name="referrer" content="no-referrer"',
              'تتبع رحلتك مع Travitell Egypt',
              'api.php?action=track.view&token=',
              'credentials: "omit"',
              'TRACK15PAGE-BEGIN', 'TRACK15PAGE-END',
              'function trackStepsHTML', 'function trackAgeText',
              'السيارة في الطريق', 'الموقع على خرائط جوجل',
              'لا يوجد موقع مشارَك لهذه الرحلة بعد',
              'لسه ما اتعيّنتش سيارة',
              'هذا الرابط خاص برحلتك فقط',
              '45000']:
    check(token in track_html, f'track.html public page: {token}')
for bad in ['d.price', 'd.clientPhone', 'd.roomNo', 'd.notes',
            'd.clientName', 'auth.login', 'bootstrap']:
    check(bad not in track_html, f'track.html never uses {bad}')
track_scripts = re.findall(r'<script>(.*?)</script>', track_html, re.S)
for i, s15 in enumerate(track_scripts):
    p15 = f'/tmp/trav_track_scr{i}.js'
    open(p15, 'w', encoding='utf-8').write(s15)
    r15 = subprocess.run(['node', '--check', p15], capture_output=True, text=True)
    check(r15.returncode == 0, f'track.html JS block {i} syntax'
          + ('' if r15.returncode == 0 else ': ' + r15.stderr[:200]))
# Staff UI in index.html
for token in ['TRACK15-BEGIN', 'TRACK15-END',
              'function trackWhatsappNumber',
              'function trackShareText',
              'function trackLinkMetaText',
              'function trackingLinkModal',
              'data-act="booking-tracking"',
              'data-act="fleet-tracking"',
              'data-act="manifest-tracking"',
              'رابط تتبع العميل', 'رابط التتبع (فعّال)',
              'tracking.generate', 'tracking.revoke',
              'https://wa.me/',
              'إرسال واتساب للعميل', 'نسخ الرابط',
              'إنشاء رابط جديد وإلغاء السابق',
              'إلغاء الرابط الفعّال',
              'api.php']:
    check(token in html, f'index.html tracking UI: {token}')
check('act === "booking-tracking") trackingLinkModal("booking", id)' in html
      and 'trackingLinkModal("movement", id)' in html,
      'dispatcher wires booking/movement tracking modals')
check('fleet-tracking" || act === "manifest-tracking") && !hasPerm("movements.manage")' in html,
      'dispatcher guards movement tracking with movements.manage')
# Run the tracking label/share helpers under node (staff + public page).
track15_js = html.split('/* TRACK15-BEGIN */', 1)[-1] \
    .split('/* TRACK15-END */', 1)[0]
trackpage15_js = track_html.split('/* TRACK15PAGE-BEGIN */', 1)[-1] \
    .split('/* TRACK15PAGE-END */', 1)[0]
node15_src = track15_js + trackpage15_js + """
console.log(JSON.stringify({
  waEgypt: trackWhatsappNumber("01000000000") === "201000000000",
  waIntl: trackWhatsappNumber("+20 100 000 0000") === "201000000000",
  waEmpty: trackWhatsappNumber("") === "",
  shareHasUrl: trackShareText("https://example.test/track.html?token=abc", "2026-12-10 12:00:00").includes("track.html?token=abc"),
  shareHasExpiry: trackShareText("u", "2026-12-10 12:00:00").includes("2026-12-10 12:00"),
  metaViews: trackLinkMetaText({createdAt: "2026-12-09 10:00:00", expiresAt: "2026-12-10 10:00:00", viewCount: 3, lastViewedAt: null}).includes("اتفتح 3 مرة"),
  stepsCount: (trackStepsHTML(3).match(/class="step[ "]/g) || []).length === 5,
  stepsNow: trackStepsHTML(3).includes("step now"),
  stepsDone: trackStepsHTML(5).includes("اكتملت"),
  ageNow: trackAgeText(0) === "الآن",
  ageMins: trackAgeText(25).includes("25 دقيقة"),
  ageHours: trackAgeText(125).includes("2 ساعة"),
  escWorks: trackEsc("<b>") === "&lt;b&gt;"
}));
"""
open('/tmp/trav_track15_check.js', 'w', encoding='utf-8').write(node15_src)
track15_run = subprocess.run(['node', '/tmp/trav_track15_check.js'],
                             capture_output=True, text=True)
check(track15_run.returncode == 0,
      'tracking helpers run under node'
      + ('' if track15_run.returncode == 0 else ': ' + track15_run.stderr[:200]))
if track15_run.returncode == 0:
    import json as _json15
    track15_out = _json15.loads(track15_run.stdout)
    for key in ['waEgypt', 'waIntl', 'waEmpty', 'shareHasUrl',
                'shareHasExpiry', 'metaViews', 'stepsCount', 'stepsNow',
                'stepsDone', 'ageNow', 'ageMins', 'ageHours', 'escWorks']:
        check(track15_out[key] is True, f'tracking node check: {key}')
# Both deploy zips must carry the public tracking page.
import zipfile as _zip15
for zname, needed in [('travitell-public_html.zip',
                       ['track.html', 'index.html', 'api.php', 'schema.sql',
                        '.htaccess', 'assets/logo.svg']),
                      ('travitell-logo-update.zip',
                       ['track.html', 'index.html', 'api.php',
                        '.htaccess', 'assets/logo.svg'])]:
    zpath = os.path.join(ROOT, zname)
    names15 = []
    if os.path.isfile(zpath):
        with _zip15.ZipFile(zpath) as zf:
            names15 = zf.namelist()
    for need in needed:
        check(need in names15, f'{zname} contains {need}')


# Feature 16: post-trip rating (separate rating token table, completed
# trip only, 7-day expiry, one rating per trip, public rate.html with
# driver first name/date/branch whitelist, WhatsApp wa.me share +
# Business API upgrade note, driver average/profile, branch-scoped
# ratings list + comment moderation, owner low-rating alert).
mig16_path = os.path.join(ROOT, 'migration-16-trip-ratings.sql')
check(os.path.isfile(mig16_path), 'migration-16-trip-ratings.sql exists')
mig16 = open(mig16_path, encoding='utf-8').read() if os.path.isfile(mig16_path) else ''
for token in ['CREATE TABLE IF NOT EXISTS rating_links',
              'CREATE TABLE IF NOT EXISTS trip_ratings',
              'CREATE TABLE IF NOT EXISTS rating_attempts',
              'token_hash CHAR(64) NOT NULL',
              'uq_rating_links_token_hash',
              'uq_trip_ratings_movement',
              'uq_trip_ratings_booking',
              'uq_trip_ratings_link',
              'stars TINYINT UNSIGNED NOT NULL',
              'comment VARCHAR(1000) NOT NULL',
              'comment_hidden TINYINT(1) NOT NULL DEFAULT 0',
              'used_at DATETIME NULL',
              'fk_rating_links_booking',
              'fk_rating_links_movement',
              'fk_trip_ratings_driver',
              'idx_rating_attempts_ip_time',
              'SHA-256',
              'rate.html?token=',
              'WhatsApp Business API',
              "('ratings.view', 'عرض تقييمات العملاء')",
              "('ratings.manage', 'إشراف تعليقات التقييمات')",
              "p.code IN ('ratings.view', 'ratings.manage')"]:
    check(token in mig16, f'migration-16 idempotent/wired: {token}')
check('INSERT INTO rating_links' not in mig16
      and 'INSERT INTO trip_ratings' not in mig16
      and 'INSERT INTO rating_attempts' not in mig16,
      'migration-16 seeds no demo ratings/links')
check('GENERATED ALWAYS' not in mig16.upper() and 'CHECK (' not in mig16.upper(),
      'migration-16 MariaDB-safe (no generated columns / CHECK)')
for token in ['CREATE TABLE IF NOT EXISTS rating_links',
              'CREATE TABLE IF NOT EXISTS trip_ratings',
              'CREATE TABLE IF NOT EXISTS rating_attempts',
              'uq_trip_ratings_movement',
              'uq_trip_ratings_booking',
              "('ratings.view', 'عرض تقييمات العملاء')",
              "('ratings.manage', 'إشراف تعليقات التقييمات')"]:
    check(token in schema, f'schema ratings: {token}')
sup_seed16 = schema.split("WHERE r.code = 'supervisor'")[0] \
    .rsplit('INSERT IGNORE INTO role_permissions', 1)[-1]
check("'ratings.view'" in sup_seed16 and "'ratings.manage'" not in sup_seed16,
      'supervisor seed ratings view only (manage owner-granted)')
maint_seed16 = schema.split("WHERE r.code = 'maintenance'")[0] \
    .rsplit('INSERT IGNORE INTO role_permissions', 1)[-1]
check("'ratings.view'" not in maint_seed16
      and "'ratings.manage'" not in maint_seed16,
      'maintenance seed has no ratings permissions')
for token in ['function shapeRatingLinkMeta',
              'function shapeTripRatingSummary',
              'function shapeTripRating',
              'function tripRatingsForUser',
              'function lowRatingAlertsForUser',
              'function driverRatingsData',
              'function actionRatingsGenerate',
              'function actionRatingsRevoke',
              'function actionRatingsCommentModerate',
              'function ratingRecordFailure',
              'function ratingLinkFromToken',
              'function ratingPublicFacts',
              'function actionRateView',
              'function actionRateSubmit',
              "define('RATING_MAX_FAILURES', 20)",
              "define('RATING_WINDOW_MINUTES', 15)",
              "define('RATING_EXPIRY_DAYS', 7)",
              "define('RATING_LOW_STARS', 2)",
              "'ratings.view', 'ratings.manage'",
              "'ratingAvg'",
              "'ratingCount'",
              "'tripRatings' => tripRatingsForUser($user)",
              "'lowRatingAlerts' => lowRatingAlertsForUser($user)",
              "'ratingLink'       => shapeRatingLinkMeta($r)",
              "$m['ratingLink'] = shapeRatingLinkMeta($r)",
              "$m['tripRating'] = shapeTripRatingSummary($r)",
              "'ratings'          => $ratings",
              'driverRatingsData($user, $id)']:
    check(token in api, f'api.php ratings: {token}')
check(api.count('LEFT JOIN rating_links rl ON rl.id = (') >= 2,
      'active rating link joined for bookings + bootstrap movements')
check(api.count('LEFT JOIN trip_ratings tr ON tr.') >= 2,
      'submitted rating joined for bookings + bootstrap movements')
gen16 = api.split('function actionRatingsGenerate($user)', 1)[-1] \
    .split('\nfunction ', 1)[0]
for token in ["requirePerm($user, 'bookings.manage')",
              "requirePerm($user, 'movements.manage')",
              'getBooking($user, $bookingId, true)',
              "requireBranchAccess($user, (int)$movement['branch_id'])",
              "$booking['status'] !== 'completed'",
              "$movement['status'] !== 'closed'",
              'رابط التقييم يُنشأ بعد اكتمال الرحلة فقط',
              'لا يوجد سائق معروف لهذه الرحلة',
              "fail(409, 'rating_already_submitted'",
              'UPDATE rating_links',
              'revoked_at = NOW(), revoked_by = ?',
              'INSERT INTO rating_links',
              "hash('sha256', $token)",
              'RATING_EXPIRY_DAYS * 86400',
              "'urlPath'         => 'rate.html?token=' . $token",
              'إنشاء رابط تقييم عميل',
              'rating_link_id:',
              'audit((int)$user']:
    check(token in gen16, f'ratings.generate RBAC/completed/audit: {token}')
check('client_phone' in gen16 and 'never stored' in gen16,
      'ratings.generate: client phone validated for WhatsApp, never stored')
rev16 = api.split('function actionRatingsRevoke($user)', 1)[-1] \
    .split('\nfunction ', 1)[0]
for token in ["hasPerm($user, 'bookings.manage')",
              "hasPerm($user, 'movements.manage')",
              "requireBranchAccess($user, (int)$link['branch_id'])",
              'alreadyRevoked',
              'إلغاء رابط تقييم عميل',
              'audit((int)$user']:
    check(token in rev16, f'ratings.revoke RBAC/audit: {token}')
mod16 = api.split('function actionRatingsCommentModerate($user)', 1)[-1] \
    .split('\nfunction ', 1)[0]
for token in ["requirePerm($user, 'ratings.manage')",
              'isMaintenance($user)',
              "requireBranchAccess($user, (int)$rating['branch_id'])",
              'comment_hidden = 1',
              'comment_hidden = 0',
              'تعليق تقييم عميل',
              'audit((int)$user']:
    check(token in mod16, f'ratings.comment_moderate RBAC/audit: {token}')
gate16 = api.split('function ratingLinkFromToken($token)', 1)[-1] \
    .split('\nfunction ', 1)[0]
for token in ['FROM rating_attempts',
              'RATING_MAX_FAILURES',
              "fail(429, 'too_many_attempts'",
              "preg_match('/^[a-f0-9]{64}$/', (string)$token)",
              "hash('sha256', (string)$token)",
              "fail(410, 'rating_revoked'",
              "fail(410, 'rating_expired'",
              "fail(404, 'rating_not_found'",
              'This rating link has been cancelled',
              'This rating link has expired',
              'This rating link is not valid']:
    check(token in gate16, f'rating token gate security: {token}')
facts16 = api.split('function ratingPublicFacts($link)', 1)[-1] \
    .split('\nfunction ', 1)[0]
keys16 = re.findall(r"'(\w+)'\s*=>", facts16.rsplit('return [', 1)[-1])
check(keys16 == ['driverFirstName', 'tripDate', 'branchName', 'expiresAt',
                 'alreadyRated', 'submittedStars'],
      f'rate.view payload whitelist exact keys: {keys16}')
for bad in ['client_phone', 'room_no', 'client_ref', 'receipt_no',
            'expected_price', 'suggested_price', "'price'", "'notes'",
            'driver_phone', 'client_name', 'from_place', 'to_place']:
    check(bad not in facts16,
          f'rate.view never touches private field {bad}')
check('trackingDriverFirstName($driver' in facts16,
      'rate.view shows driver first name only')
view16 = api.split('function actionRateView()', 1)[-1] \
    .split('\nfunction ', 1)[0]
check('requireAuth' not in view16 and 'requirePerm' not in view16,
      'rate.view is unauthenticated (token only)')
check('view_count = view_count + 1' in view16,
      'rate.view bumps view counter')
submit16 = api.split('function actionRateSubmit()', 1)[-1] \
    .split('\nfunction ', 1)[0]
check('requireAuth' not in submit16 and 'requirePerm' not in submit16,
      'rate.submit is unauthenticated (token only)')
for token in ["vInt($b, ['stars'], 'star rating', true, 1, 5)",
              "vStr($b, ['comment'], 'comment', false, 1000, '')",
              'FOR UPDATE',
              "fail(409, 'rating_already_submitted'",
              'INSERT INTO trip_ratings',
              'used_at = NOW()',
              'تقييم عميل بعد الرحلة',
              'تقييم منخفض يحتاج متابعة المالك',
              'RATING_LOW_STARS',
              'audit(null,']:
    check(token in submit16, f'rate.submit one-per-trip/audit: {token}')
low16 = api.split('function lowRatingAlertsForUser($user)', 1)[-1] \
    .split('\nfunction ', 1)[0]
check('isOwner($user)' in low16 and 'RATING_LOW_STARS' in low16
      and 'INTERVAL 30 DAY' in low16,
      'low rating alert is owner-only, <=2 stars, 30 days')
list16 = api.split('function tripRatingsForUser($user)', 1)[-1] \
    .split('\nfunction ', 1)[0]
check("hasPerm($user, 'ratings.view')" in list16
      and 'tripRatingScope($user)' in list16 and 'LIMIT 300' in list16,
      'ratings list is ratings.view + branch-scoped + capped')
public_get16 = api.split('$publicGetActions', 1)[-1].split('$getActions', 1)[0]
check("'rate.view'" in public_get16 and "'track.view'" in public_get16,
      'rate.view + track.view are the public GET actions')
check("$publicPostActions = ['rate.submit']" in api,
      'rate.submit is the only public POST action')
post_actions16 = api.split('$postActions', 1)[-1].split('try {', 1)[0]
for act in ['ratings.generate', 'ratings.revoke', 'ratings.comment_moderate']:
    check(f"'{act}'" in post_actions16, f'{act} is a POST action (CSRF)')
check("'rate.submit'" not in post_actions16
      and "'rate.view'" not in post_actions16,
      'public rate actions not behind authenticated POST')
# Public page rate.html
rate_path = os.path.join(PH, 'rate.html')
check(os.path.isfile(rate_path), 'public_html/rate.html exists')
rate_html = open(rate_path, encoding='utf-8').read() if os.path.isfile(rate_path) else ''
for token in ['assets/logo.svg', 'assets/logo-white.svg',
              'assets/favicon.ico',
              'name="robots" content="noindex, nofollow"',
              'name="referrer" content="no-referrer"',
              'Rate your trip with Travitell Egypt',
              '<html lang="en" dir="ltr">',
              'Rate Your Trip',
              'api.php?action=rate.view&token=',
              'api.php?action=rate.submit',
              'credentials: "omit"',
              'RATE16PAGE-BEGIN', 'RATE16PAGE-END',
              'function rateStarsHTML', 'RATE_STAR_LBLS',
              'How was your trip?',
              'You have already rated this trip',
              'Your trip rating has been recorded successfully',
              'Your comment is visible to Travitell management only',
              'This link is private to your trip',
              'Submit rating',
              'This link is valid until',
              '"Excellent"',
              'maxlength="1000"']:
    check(token in rate_html, f'rate.html public page: {token}')
check(not re.search(r'[\u0600-\u06FF]', rate_html),
      'rate.html is fully English (zero Arabic characters)')
for token in ['function ratingBranchNameEn', "'Ramses Hilton'",
              "'Hilton Zamalek'", 'ratingBranchNameEn($branch',
              'You have already rated this trip — thank you']:
    check(token in api, f'api.php English rating page: {token}')
for bad in ['d.price', 'd.clientPhone', 'd.roomNo', 'd.notes',
            'd.clientName', 'auth.login', 'bootstrap']:
    check(bad not in rate_html, f'rate.html never uses {bad}')
rate_scripts = re.findall(r'<script>(.*?)</script>', rate_html, re.S)
for i, s16 in enumerate(rate_scripts):
    p16 = f'/tmp/trav_rate_scr{i}.js'
    open(p16, 'w', encoding='utf-8').write(s16)
    r16 = subprocess.run(['node', '--check', p16], capture_output=True, text=True)
    check(r16.returncode == 0, f'rate.html JS block {i} syntax'
          + ('' if r16.returncode == 0 else ': ' + r16.stderr[:200]))
# Staff UI in index.html
for token in ['RATE16-BEGIN', 'RATE16-END',
              'function ratingStarsText',
              'function ratingAvgText',
              'function ratingShareText',
              'function ratingLinkMetaText',
              'function ratingLinkModal',
              'function driverRatingsHTML',
              'RENDER.ratings',
              '{ id: "ratings", title: "تقييمات العملاء"',
              'data-act="booking-rating"',
              'data-act="manifest-rating"',
              'data-act="rating-moderate"',
              'رابط تقييم العميل', 'رابط التقييم (فعّال)',
              'قيّم العميل',
              'ratings.generate', 'ratings.revoke',
              'ratings.comment_moderate',
              'https://wa.me/',
              'إرسال واتساب للعميل', 'نسخ الرابط',
              'WhatsApp Business API',
              'لا توجد تقييمات بعد',
              'لا توجد تقييمات عملاء بعد',
              'تقييم منخفض',
              'إخفاء التعليق', 'إظهار التعليق',
              'تقييم العملاء</th>',
              '["ratings.view", "عرض تقييمات العملاء"]']:
    check(token in html, f'index.html ratings UI: {token}')
check('act === "booking-rating") ratingLinkModal("booking", id)' in html
      and 'act === "manifest-rating") ratingLinkModal("movement", id)' in html,
      'dispatcher wires booking/movement rating modals')
check('act === "manifest-rating" && !hasPerm("movements.manage")' in html,
      'dispatcher guards movement rating with movements.manage')
check('act === "rating-moderate" && (!hasPerm("ratings.manage")' in html,
      'dispatcher guards comment moderation with ratings.manage')
check(api.count('shapeTripRating($r, $canSeeHidden)') >= 2
      and "hasPerm($user, 'ratings.manage')" in api,
      'hidden comment text only sent to ratings.manage holders')
check('تعليق مخفي بالإشراف' in html,
      'hidden comment placeholder in ratings list + driver history')
check('لسه ما اتفعّلش في النظام' not in html,
      'feature 8 ratings placeholder replaced by real ratings')
# Run the rating helpers under node (staff + public page).
rate16_js = html.split('/* RATE16-BEGIN */', 1)[-1] \
    .split('/* RATE16-END */', 1)[0]
track16_js = html.split('/* TRACK15-BEGIN */', 1)[-1] \
    .split('/* TRACK15-END */', 1)[0]
ratepage16_js = rate_html.split('/* RATE16PAGE-BEGIN */', 1)[-1] \
    .split('/* RATE16PAGE-END */', 1)[0]
node16_src = track16_js + rate16_js + ratepage16_js + """
console.log(JSON.stringify({
  stars5: ratingStarsText(5) === "★★★★★",
  stars2: ratingStarsText(2) === "★★☆☆☆",
  stars0: ratingStarsText(0) === "☆☆☆☆☆",
  avgEmpty: ratingAvgText(null, 0).includes("لا توجد تقييمات بعد"),
  avgText: ratingAvgText(4.5, 3).includes("4.5") && ratingAvgText(4.5, 3).includes("3 تقييم"),
  shareHasUrl: ratingShareText("https://example.test/rate.html?token=abc", "2026-12-16 12:00:00").includes("rate.html?token=abc"),
  shareHasExpiry: ratingShareText("u", "2026-12-16 12:00:00").includes("2026-12-16 12:00"),
  metaViews: ratingLinkMetaText({createdAt: "2026-12-09 10:00:00", expiresAt: "2026-12-16 10:00:00", viewCount: 2, lastViewedAt: null}).includes("اتفتح 2 مرة"),
  pageStars: (rateStarsHTML(3).match(/data-star=/g) || []).length === 5,
  pageStarsOn: (rateStarsHTML(3).match(/class="star on"/g) || []).length === 3,
  pageLbl: RATE_STAR_LBLS[5] === "Excellent" && RATE_STAR_LBLS[1] === "Very poor",
  pageDate: rateDateText("2026-12-21 10:00:00") === "21 December 2026",
  escWorks: rateEsc("<b>") === "&lt;b&gt;"
}));
"""
open('/tmp/trav_rate16_check.js', 'w', encoding='utf-8').write(node16_src)
rate16_run = subprocess.run(['node', '/tmp/trav_rate16_check.js'],
                            capture_output=True, text=True)
check(rate16_run.returncode == 0,
      'rating helpers run under node'
      + ('' if rate16_run.returncode == 0 else ': ' + rate16_run.stderr[:200]))
if rate16_run.returncode == 0:
    import json as _json16
    rate16_out = _json16.loads(rate16_run.stdout)
    for key in ['stars5', 'stars2', 'stars0', 'avgEmpty', 'avgText',
                'shareHasUrl', 'shareHasExpiry', 'metaViews', 'pageStars',
                'pageStarsOn', 'pageLbl', 'pageDate', 'escWorks']:
        check(rate16_out[key] is True, f'rating node check: {key}')
# Both deploy zips must carry the public rating page.
import zipfile as _zip16
for zname, needed in [('travitell-public_html.zip',
                       ['rate.html', 'track.html', 'index.html', 'api.php',
                        'schema.sql', '.htaccess', 'assets/logo.svg']),
                      ('travitell-logo-update.zip',
                       ['rate.html', 'track.html', 'index.html', 'api.php',
                        '.htaccess', 'assets/logo.svg'])]:
    zpath = os.path.join(ROOT, zname)
    names16 = []
    if os.path.isfile(zpath):
        with _zip16.ZipFile(zpath) as zf:
            names16 = zf.namelist()
    for need in needed:
        check(need in names16, f'{zname} contains {need}')

# Regression: repeat-device login fataled on MariaDB native prepares with
# COALESCE(NULLIF(?, ''), col) in registerUserDevice's UPDATE. The fallback
# must stay in PHP and the NULLIF-parameter form must not return.
_api_src = open(os.path.join(PH, 'api.php'), encoding='utf-8').read()
check('NULLIF(?' not in _api_src,
      'api.php free of NULLIF(?) native-prepare fatal form')
check("$ua = $fp['userAgent'] !== ''" in _api_src
      and 'user_agent = ?, platform = ?, screen = ?' in _api_src,
      'registerUserDevice existing-device update uses PHP fallback + plain UPDATE')

# Custody balance carry-forward (migration 17): expenses stay with the
# custody; negative balance rolls to the next shift, diff vs max(exp,0).
_html_src = open(os.path.join(PH, 'index.html'), encoding='utf-8').read()
_schema_src = open(os.path.join(ROOT, 'schema.sql'), encoding='utf-8').read()
_schema_pub = open(os.path.join(PH, 'schema.sql'), encoding='utf-8').read()
check(_schema_src == _schema_pub, 'schema.sql copies identical (custody balance)')
for col in ['custody_out_egp', 'custody_out_usd', 'custody_out_eur']:
    check(col in _schema_src, f'schema has shifts.{col}')
check(os.path.isfile(os.path.join(ROOT, 'migration-17-custody-balance.sql')),
      'migration-17-custody-balance.sql exists')
_mig17 = open(os.path.join(ROOT, 'migration-17-custody-balance.sql'), encoding='utf-8').read()
check('ADD COLUMN IF NOT EXISTS custody_out_egp' in _mig17,
      'migration-17 idempotent custody_out columns')
check('function custodyBalanceFromRow' in _api_src
      and 'function custodyOutColumnsExist' in _api_src
      and "SHOW COLUMNS FROM shifts LIKE 'custody_out_egp'" in _api_src,
      'api.php custody balance helper + column-tolerant deploy')
check("max($expected['EGP'], 0)" in _api_src and '$balance = $expected;' in _api_src,
      'shift close diff vs max(expected,0), balance = expected')
check("$balance['EGP'], $balance['USD'], $balance['EUR']," in _api_src,
      'handover amount snapshots carried balance')
check("'custodyOut'" in _api_src and "'balance'" in _api_src,
      'bootstrap/close expose custodyOut + balance')
check('$custodyIn = custodyBalanceFromRow($prev);' in _api_src,
      'shift open custody_in from carried balance')
check('Math.max(now[cur], 0)' in _html_src
      and 'shift.custodyOut' in _html_src
      and 'رصيد عهدة بالسالب — مصروفات مرحّلة' in _html_src,
      'UI diff vs max(expected,0) + negative-balance Arabic label')


# Migration 18 voice notes: chained orders, carried movements, split
# payments, collection edits, free + tourism daily orders.
_api18 = open(os.path.join(PH, 'api.php'), encoding='utf-8').read()
_schema18 = open(os.path.join(ROOT, 'schema.sql'), encoding='utf-8').read()
for col in ["trip_type VARCHAR(20) NOT NULL DEFAULT 'paid'",
            'end_state VARCHAR(20) NULL',
            'parent_movement_id INT UNSIGNED NULL',
            'carried_from_shift_id INT UNSIGNED NULL',
            'beneficiary VARCHAR(255) NULL',
            'daily_value DECIMAL(12,2) NULL',
            'collection_edited TINYINT(1) NOT NULL DEFAULT 0',
            'casino_code VARCHAR(10) NULL']:
    check(col in _schema18, f'schema migration-18 column: {col}')
for tbl in ['movement_payments', 'movement_collection_edits']:
    check(re.search(r'CREATE TABLE( IF NOT EXISTS)?\s+`?' + tbl + r'`?', _schema18) is not None,
          f'schema has {tbl}')
check('uq_receivables_movement' not in _schema18
      and 'KEY idx_receivables_movement (movement_id)' in _schema18,
      'receivables: one-per-movement unique key dropped for split lines')
check('old_json TEXT' in _schema18 and 'new_json TEXT' in _schema18
      and 'custody_note VARCHAR(500)' in _schema18
      and 'edited_by INT UNSIGNED' in _schema18,
      'movement_collection_edits shape (history + custody note)')
_mig18_path = os.path.join(ROOT, 'migration-18-voice-notes.sql')
check(os.path.isfile(_mig18_path), 'migration-18-voice-notes.sql exists')
if os.path.isfile(_mig18_path):
    _mig18 = open(_mig18_path, encoding='utf-8').read()
    for token in ['ADD COLUMN IF NOT EXISTS trip_type',
                  'ADD COLUMN IF NOT EXISTS end_state',
                  'ADD COLUMN IF NOT EXISTS parent_movement_id',
                  'ADD COLUMN IF NOT EXISTS carried_from_shift_id',
                  'ADD COLUMN IF NOT EXISTS beneficiary',
                  'ADD COLUMN IF NOT EXISTS daily_value',
                  'ADD COLUMN IF NOT EXISTS collection_edited',
                  'CREATE TABLE IF NOT EXISTS movement_payments',
                  'CREATE TABLE IF NOT EXISTS movement_collection_edits',
                  'ADD COLUMN IF NOT EXISTS casino_code',
                  'DROP INDEX uq_receivables_movement',
                  'information_schema.STATISTICS']:
        check(token in _mig18, f'migration-18: {token}')
    check('GENERATED ALWAYS' not in _mig18.upper(),
          'migration-18 free of generated columns (MariaDB-safe)')
for token in ['function ensureV18Schema()',
              'SHOW COLUMNS FROM movements',
              'CREATE TABLE IF NOT EXISTS movement_payments',
              'CREATE TABLE IF NOT EXISTS movement_collection_edits',
              "SHOW INDEX FROM receivables WHERE Key_name = 'uq_receivables_movement'",
              'DROP INDEX uq_receivables_movement',
              'function parseMovementPayments(',
              'function movementPaymentsSummary(',
              'function storeMovementPaymentLines(',
              'function createReceivablesForPaymentLines(',
              'function synthesizeLegacyPayments(',
              'function paymentsByMovementIds(',
              'function collectionEditsByMovementIds(',
              'function actionMovementsEditCollection($user)',
              "'movements.edit_collection'",
              "case 'movements.edit_collection':",
              "'tripType'", "'endState'", "'parentMovementId'",
              "'carriedFromShiftId'", "'beneficiary'", "'dailyValue'",
              "'collectionEdited'", "'payments'", "'collectionEdits'",
              "'tourismDaily'",
              "'carriedMovements'", "'carriedMovementIds'",
              "['paid', 'free', 'tourism']",
              "['returned', 'outside']",
              'إنهاء عند العميل',
              'الطلب المتسلسل يكون بعد حركة منتهية عند العميل فقط',
              'الطلب المجاني يجب تسجيل المستفيد منه',
              'close_immediately',
              'مجموع بنود الدفع',
              'الدفع غير النقدي بالجنيه فقط',
              'كود الكازينو مطلوب لبند دفع الكازينو',
              'تعديل بعد إغلاق الوردية — فرق عهدة: ',
              'لا يمكن تعديل التحصيل — يوجد مستحق',
              'ترحيل حركة مفتوحة',
              'paidTripClause(',
              'recvCasinoExpr()',
              "mp.method = 'cash'",
              'NOT EXISTS (SELECT 1 FROM movement_payments']:
    check(token in _api18, f'api.php migration-18: {token}')
check(_api18.count('ensureV18Schema();') >= 2,
      'ensureV18Schema hooked into central dispatch (GET + POST)')
check('لا يمكن إغلاق الوردية وبها حركات مفتوحة' not in _api18,
      'shift close no longer hard-blocked by open movements')
_close_body = _api18.split('function actionMovementsClose($user)', 1)[-1].split('\nfunction ', 1)[0]
check("if ($tripType === 'paid')" in _close_body
      and 'parseMovementPayments($b, $price, $branch' in _close_body
      and 'storeMovementPaymentLines($id, $lines)' in _close_body
      and 'createReceivablesForPaymentLines(' in _close_body,
      'movements.close: split payments + per-line receivables, free/tourism skip')
_create_body = _api18.split('function actionMovementsCreate($user)', 1)[-1].split('\nfunction ', 1)[0]
check('parent_movement_id' in _create_body
      and "$parent['end_state'] !== 'outside'" in _create_body
      and 'chainedExact' in _create_body,
      'movements.create: chained parent validation + odometer-gap skip')
_edit_body = _api18.split('function actionMovementsEditCollection($user)', 1)[-1].split('\nfunction ', 1)[0]
check("requirePerm($user, 'movements.manage')" in _edit_body
      and 'movement_collection_edits' in _edit_body
      and 'collection_edited = 1' in _edit_body
      and 'custodyNote' in _edit_body,
      'movements.edit_collection: perm + history + custody note')
_open_body = _api18.split('function actionShiftsOpen($user)', 1)[-1].split('\nfunction ', 1)[0]
check('carried_from_shift_id' in _open_body and 'carriedMovementIds' in _open_body,
      'shifts.open carries open movements from closed shifts of the branch')
check('movement_payments mp' in _api18 and 'expectedCustody' in _api18,
      'expectedCustody sums cash payment lines with legacy fallback')

# Backend strengthening (migration 19) + frontend adapter alignment:
# alerts table + owner-only feed, bootstrap paymentEdits[] with
# old/new snapshot objects, freeSummary/tourismSummary OBJECTS,
# carriedMovements[] top-level, movement/car chain + out fields,
# duplicateWarning, room split forcing, tariff zero grep.
mig19_path = os.path.join(ROOT, 'migration-19-backend-strengthening.sql')
check(os.path.isfile(mig19_path), 'migration-19-backend-strengthening.sql exists')
mig19 = open(mig19_path, encoding='utf-8').read() if os.path.isfile(mig19_path) else ''
for token in ['CREATE TABLE IF NOT EXISTS alerts',
              'idx_alerts_type_status_created',
              'details_json TEXT NULL',
              "status ENUM('open', 'acknowledged', 'resolved')",
              'ADD INDEX IF NOT EXISTS idx_movements_car_status (car_id, status)',
              'ADD INDEX IF NOT EXISTS idx_movements_trip_type_date (trip_type, move_date)',
              'ADD INDEX IF NOT EXISTS idx_movements_carried (carried_from_shift_id, status)',
              'DELETE FROM settings WHERE setting_key IN',
              "'tariff_base_egp', 'tariff_per_km_egp'",
              "'tariff_per_minute_egp', 'tariff_minimum_egp'"]:
    check(token in mig19, f'migration-19: {token}')
check('GENERATED ALWAYS' not in mig19.upper(),
      'migration-19 free of generated columns (MariaDB-safe)')
for token in ['CREATE TABLE IF NOT EXISTS alerts',
              'idx_alerts_type_status_created',
              'KEY idx_movements_car_status (car_id, status)',
              'KEY idx_movements_trip_type_date (trip_type, move_date)',
              'KEY idx_movements_carried (carried_from_shift_id, status)']:
    check(token in schema, f'schema migration-19: {token}')
for token in ['function createOwnerAlert(', 'function ownerAlertsForBootstrap($user)',
              'function carriedOpenMovements(', 'function paymentEditsForBootstrap($user)',
              'function freeSummaryForUser($user)', 'function tourismSummaryForUser($user)',
              'function chainInfoForMovement(', 'function pendingChainParent(',
              "'alerts' => ownerAlertsForBootstrap($user)",
              "'carriedMovements' => ($maint || !$canShifts) ? []",
              "'paymentEdits' => paymentEditsForBootstrap($user)",
              "'freeSummary' => freeSummaryForUser($user)",
              "'tourismSummary' => tourismSummaryForUser($user)",
              "if (!isOwner($user)) { return []; }",
              "'type'       => 'carried_movement'",
              "'message'    =>", "'severity'   => $cm['severity']",
              "createOwnerAlert(\n        'collection_edit', 'normal',",
              "$summary['byBeneficiary'] = $byBeneficiary;",
              "'totalCount' => 0, 'openCount' => 0",
              "'perCar' => [], 'perDriver' => []",
              "'totalValue' => 0, 'count' => 0",
              "'chainSeq'", "'chainRootId'", "'isChained'", "'endedOutside'",
              "'lastLocation'", "'hoursOut'", "'overdue'", "'editCount'",
              "'collectionEdited'", "'isOut'", "'chainCount'",
              "'duplicateWarning' => !empty($duplicateIds)",
              "'duplicateMovementIds' => $duplicateIds",
              'function tourismDuplicateIds(']:
    check(token in api, f'api.php strengthening: {token}')
check(api.count("'duplicateWarning' => !empty($duplicateIds)") == 2,
      'duplicateWarning on movements.create and movements.close')
_alerts_body = api.split('function ownerAlertsForBootstrap($user)', 1)[-1].split('\nfunction ', 1)[0]
check('isOwner($user)' in _alerts_body and "'message'" in _alerts_body
      and "'detail'" not in _alerts_body,
      'bootstrap alerts owner-only, message not detail')
_payedits_body = api.split('function paymentEditsForBootstrap($user)', 1)[-1].split('\nfunction ', 1)[0]
for _k in ["'movementId'", "'shiftId'", "'branchId'", "'branchName'",
           "'carId'", "'plate'", "'driverId'", "'driverName'", "'editedBy'",
           "'editedByName'", "'reason'", "'old'", "'new'", "'custodyNote'",
           "'createdAt'"]:
    check(_k in _payedits_body, f'paymentEdits[] shape: {_k}')
check("'price' => num0($movement['price'])" in api
      and "'payments' => $oldLines" in api
      and "'payments' => $paymentsOut" in api,
      'payment edit old/new snapshots are {price,pay,currency,casinoCode,payments[]}')
# Room split forcing: every split line becomes room/EGP server-side,
# amounts kept and still summing to the price.
_parse_body = api.split('function parseMovementPayments(', 1)[-1].split('\nfunction ', 1)[0]
check("$roomOnly = isset($branch['pay_rule']) && $branch['pay_rule'] === 'room';" in _parse_body
      and "$method = 'room';" in _parse_body
      and "$currency = 'EGP';" in _parse_body
      and '$casino = null;' in _parse_body
      and 'abs(round($sum, 2) - $price) > 0.01' in _parse_body,
      'room split forcing: all lines room/EGP, sum still equals price')
# Frontend adapters consume the actual backend shapes.
for token in ['freeSummary: null', 'carriedMovements: []',
              'S.carriedMovements = Array.isArray(d.carriedMovements) ? d.carriedMovements : [];',
              'S.paymentEdits = Array.isArray(d.paymentEdits) ? d.paymentEdits : [];',
              'S.serverAlerts = Array.isArray(d.alerts) ? d.alerts : [];',
              'const editOldPrice = e => e && e.old && e.old.price != null',
              'const editNewPrice = e => e && e.new && e.new.price != null',
              '(e.old && e.old.payments)', '(e.new && e.new.payments)',
              'e.custodyNote', 'e.editedByName',
              'srv.byBeneficiary', 'String(srv.month || "") === month',
              'srv.perCar', 'srv.perDriver', 'srv.totalValue', 'srv.openCount',
              'd: a.message || a.detail',
              'sev === "normal"', 'sev === "low"',
              'raw.available === false', 'raw.list',
              'typeof carriedMoves !== "function"',
              'm.chainSeq', 'm.chainRootId', 'm.isChained', 'm.endedOutside',
              'm.lastLocation', 'm.hoursOut', 'm.overdue', 'm.editCount',
              'm.collectionEdited', 'car.isOut', 'car.lastLocation',
              'car.chainCount', 'r.duplicateWarning',
              'currency: roomOnly ? "EGP"']:
    check(token in html, f'index.html adapter: {token}')
check('S.freeSummary = Array.isArray(d.freeSummary)' not in html
      and 'srv.byCar || srv.cars' not in html.replace('srv.perCar || srv.byCar || srv.cars', ''),
      'freeSummary object not discarded; tourism uses perCar/perDriver')
check('برة' not in html and 'برة' not in api,
      'label بره everywhere (no برة in api.php/index.html)')


# --- final-review fix batch ---
# 1) Future-date guard on shifts.open + movements.create/close (bookings stay future-allowed)
check('function vNotFutureDate' in api and api.count('vNotFutureDate(') >= 5,
      'future-date guard helper + call sites (shift open, movement create/close)')
check('لا يمكن أن يكون بعد اليوم' in api, 'future-date guard Arabic human error')
_book = api[api.index('function actionBookingsCreate'):api.index('function actionBookingsCreate') + 6000]
check('vNotFutureDate' not in _book, 'bookings create stays future-allowed (no future guard)')
# 2) Bootstrap permission gating
check('$canShifts' in api and '$canCars' in api and '$canDrivers' in api,
      'bootstrap section gating vars (shifts/cars/drivers)')
check('if (!$maint && $canDrivers)' in api and 'if (!$maint && $canShifts)' in api
      and '!$canCars ? []' in api and '($maint || !$canShifts)' in api,
      'bootstrap drivers/shifts/cars/carried gated by view permission')
_audit_fn = api[api.index('function shapeAuditRows'):api.index('function shapeAuditRows') + 400]
check("hasPerm($user, 'audit.view')" in _audit_fn, 'bootstrap audit gated by audit.view')
_scope_fn = api[api.index('function summaryScopeIds'):api.index('function summaryScopeIds') + 700]
check("hasPerm($user, 'shifts.view')" in _scope_fn, 'free/tourism summaries follow movements permission')
check("hasPerm($user, 'settlements.view')" in api, 'bootstrap driverTxns gated by settlements.view')
# 3) Printed revenue sheet columns + totals row + consistent title
_rev_print = html[html.index('function revenuePrintHTML'):html.index('function adjustCommModal')]
check('<th>باركينج</th>' in _rev_print and '<th>أخرى</th>' in _rev_print
      and '<th>كم الوردية</th>' in _rev_print and '<tfoot>' in _rev_print
      and 'g.exp.parking' in _rev_print and 'g.exp.other' in _rev_print
      and 'T.commission + T.tolls' not in _rev_print,
      'printed revenue sheet has parking/other/km-shift columns + totals row')
check('كشف إيرادات' not in html and 'كشف الإيراد' in _rev_print,
      'printed revenue title consistent: كشف الإيراد')
# 4) .htaccess hardening + uploads deny-all
_ht = open(os.path.join(PH, '.htaccess'), encoding='utf-8').read()
check('Strict-Transport-Security "max-age=31536000; includeSubDomains"' in _ht,
      '.htaccess HSTS max-age=31536000 includeSubDomains')
check(all(t in _ht for t in ['install\\.php', 'sql', 'bak', 'log', 'env', 'config.*', 'lock']),
      '.htaccess sensitive deny covers install/sql/bak/log/env/config/lock')
_up = open(os.path.join(PH, 'uploads', '.htaccess'), encoding='utf-8').read()
check('Require all denied' in _up and 'FilesMatch' not in _up,
      'uploads/.htaccess denies ALL direct access')
check('uploads/' not in html, 'frontend has no direct uploads/ links (api.php streaming only)')
check('function ensureUploadsGuard' in api and api.count('ensureUploadsGuard($base);') == 3
      and 'Require all denied' in api,
      'api.php uploads guard template matches deny-all (3 save sites)')
# 5) Morning custody note: carried balance, not counted
check('رصيد العهدة المرحّل من آخر وردية مقفلة' in api
      and 'فهي المعدودة في آخر وردية' not in api,
      'morning custody note says carried balance, not counted')
# 6) Labels
check('تصدير Excel' not in html and html.count('تصدير CSV / Excel') >= 2,
      'CSV download buttons labelled تصدير CSV / Excel')
check('m.receipt, m.status]))' not in html and 'مكتملة' in html,
      'reports CSV status Arabic, not raw English')
check('أحمد هشام' not in html, 'no hardcoded owner name in pre-login HTML')
# 7) Safe lookups + dead code removed
check(html.count('missing: true') >= 4 and '!sh.missing' in html,
      'branch/car/driver/shift lookups have safe missing fallbacks')
for _dead in ['minsAgo', 'timeOf', 'branchOf', 'payRuleText', 'logAudit',
              'renderRoleOptions', 'setAccount', 'setRole',
              'brand-mark', 'brand-plane', 'brand-name', 'role-chip']:
    check(_dead not in html, f'dead code removed: {_dead}')
# 8) pendingAttendance owner count includes own
_pend = api[api.index("$pendingSql = 'SELECT COUNT(*) FROM attendance_records'") - 600:
            api.index("$pendingSql = 'SELECT COUNT(*) FROM attendance_records'") + 700]
check('if (!$owner)' in _pend and 'user_id <> ?' in _pend,
      'pendingAttendance count includes owner own pending, excludes others own')
# 9) Print file CSS + filename
check('@page{size:A4 landscape' in html and 'table-header-group' in html
      and '.tot-box,.signs{break-inside:avoid}' in html,
      'print HTML: landscape wide sheets, thead repeat, totals/signatures break-inside avoid')
check('travitell-sheet.html' not in html and 'travitell-revenue-' in html
      and 'travitell-manifest-' in html and 'travitell-morning-' in html,
      'print filename includes sheet type + date')

# 10) TEST-data cleanup action: owner-only + confirmation + keep-list guards
_cl = api[api.index('function actionAdminCleanupTestData'):api.index('/* ------------------------------------------------------------------ dispatch */')]
check('requireOwner($user)' in _cl and 'CLEANUP_TEST_DATA' in _cl
      and "plate = '956'" in _cl and "name = 'Mahmoud Mohamed'" in _cl
      and 'keptExtraDrivers' in _cl and 'التنضيف اتوقف' in _cl,
      'cleanup action owner-only, confirmation, keep 956/Mahmoud, abort guards')
check(api.count('admin.cleanup_test_data') == 2
      and "case 'admin.cleanup_test_data': actionAdminCleanupTestData($user); break;" in api,
      'cleanup action registered in post actions + dispatch')
check('cleanup_test_data:' in _cl and 'audit(' in _cl,
      'cleanup writes audit entry with deleted counts')


# 11) Movement-open: departure time + expected payment method
check('toLocaleTimeString("ar-EG", { hour: "2-digit", minute: "2-digit" })' not in html
      and '_p2(d.getHours())' in html,
      'nowT sends 24h Latin HH:MM, not Arabic-Indic ar-EG time')
_vt = api[api.index('function vTime'):api.index('function vIdList')]
check("'١'=>'1'" in _vt and "$ampm = 'PM'" in _vt and 'sprintf' in _vt,
      'vTime normalises Arabic-Indic digits and ص/م markers')
check('id="mvPay"' in html and 'طريقة الدفع المتوقعة' in html
      and 'cash_USD' in html and 'id="mvCasino"' in html
      and 'pay_method: tripType === "paid"' in html,
      'movement-open form has expected payment selector incl cash currencies + casino')
check('(m.pay || "cash")' in html and 'casino_code: m.casino || null' in html,
      'close form prefills expected payment method from movement')

# Simplified movement-open form: essential fields in order, rare ones
# collapsed under المزيد, no duplicated labels.
_mv = html[html.index('function addMoveModal'):html.index('const carSel = $("#mvCar")')]
_mv_order = ['>الفرع<', '>العربية<', '>السائق<', '>وقت الخروج<',
             '>كيلومتر الخروج<', '>من<', '>إلى<', '>طريقة الدفع<',
             '>التحصيل<', '>رقم الغرفة / اسم العميل<', '>رقم الإيصال<',
             '>المزيد<', '>نوع الرحلة<', '>موعد الرجوع المتوقع (اختياري)<',
             '>ملاحظات<']
_mv_pos = [_mv.index(t) for t in _mv_order]
check(_mv_pos == sorted(_mv_pos),
      'movement form essential field order, rare fields under المزيد')
check('id="mvMore"' in _mv and '<details' in _mv
      and 'بيان الرحلة' not in _mv
      and 'إضافة على الغرفة فقط' not in _mv
      and 'طريقة الدفع المتوقعة' not in _mv,
      'movement form: المزيد collapsed, duplicated/long labels removed')


# 12) Cars registered for ALL branches (home branch = info only)
check('السيارة لا تتبع فرع الوردية' not in api
      and 'السيارة لا تتبع فرع الحجز' not in api
      and 'Cars serve all branches' in api,
      'no car-branch restriction in movements/bookings/expenses')
check("qAll('SELECT * FROM cars ORDER BY id')" in api
      and 'return !empty($user[\'branch_ids\']);' in api,
      'bootstrap + canAccessCar fleet-wide for supervisors')
check('const cars = S.cars.slice();' in html
      and 'العربية متاحة لكل الفروع' in html,
      'movement form offers every car; car form says all branches')


check('id="mvBranch"' in html and 'S.branches.filter(b => b.type !== "casino")' in html
      and '$("#mvBranch").onchange' in html,
      'movement form: all branches selectable, switches to that branch open shift')


# 13) Payment labels: نقدي not كاش, no آجل فندق option, ائتمان كازينو, التحصيل
check('كاش' not in html and 'كاش' not in api and 'آجل' not in html and 'آجل' not in api,
      'no كاش/آجل wording anywhere in UI or API')
check('نقدي جنيه' in html and 'نقدي دولار' in html and 'نقدي يورو' in html
      and 'ائتمان كازينو' in html and '<option value="hotel">' not in html.replace('<option value="hotel">فرع فندقي</option>',''),
      'payment options: نقدي currencies + ائتمان كازينو, no hotel-credit option')
check('function normalizePayMethod' in api and "'hotel_credit'" in api
      and "normalizePayMethod($r['party_type'])" in api,
      'server maps legacy hotel/hotel_credit to room charge')
check('<label>التحصيل</label>' in html and 'السعر المتفق عليه' not in html,
      'movement price field labelled التحصيل')

# 14) km_in strictly greater than km_out for paid trips; no silent prefill
check("كيلومتر الدخول يجب أن يكون أكبر من كيلومتر الخروج" in api
      and "$tripType === 'paid' && $kmIn <=" in api,
      'server rejects km_in <= km_out on paid close')
check('id="cmKmIn" min="0" step="any" placeholder="اكتب عداد الدخول" value=""' in html
      and "value=\"' + m.kmOut" not in html.split('id="cmKmIn"')[1][:200],
      'close form km_in starts empty, not prefilled with km_out')
check('movements.correct_km' in api and 'تصحيح العداد' in html
      and 'سبب تصحيح العداد إجباري' in api,
      'closed movement km correction with mandatory reason + audit')

# 15) Tab-by-tab audit fixes (2026-12-14)
check('function normDigitsStr' in api and 'normDigitsStr(inp($b' in api
      and 'const normDigits' in html and 'normSearch' in html,
      'Arabic-Indic digit normalization server vNum/vInt + client inputs/search')
check("csvCell" in html and "/^\\s*[=+\\-@\\t\\r]/" in html,
      'CSV formula-injection prefix')
check(html.count('تنزيل نسخة للطباعة') >= 8 and 'طباعة التقرير' not in html
      and 'طباعة المانيفستو' not in html and 'طباعة الكشف' not in html,
      'print-download buttons renamed تنزيل نسخة للطباعة')
check('position:sticky;inset-inline-start:0' in html
      and 'table.live-tbl:not(.att-tbl)' in html and 'att-tbl' in html,
      'sticky first column; attendance tables keep core columns on mobile')
check('bShifts.reduce' in html and 'yesterdaySameTime' in html
      and 'S.yesterdaySameTime' not in html.split('RENDER.overview')[1].split('RENDER.shifts')[0],
      'branch cards aggregate all today shifts; yesterdaySameTime computed')
check('recvRemaining(r) > 0).reduce' in html and 'outsideCars' in html
      and 'الصافي بعد العمولات والمصروفات' in html and '_emptySet' in html,
      'dueTotal remaining>0; fleet excludes ended-outside; branch net; settings empty rejected')
check('sh.receiverId === S.account);' in html.split('visibleShifts')[1][:200]
      and 'مقفلة — بانتظار تأكيد الاستلام' in html and 'max="' in html.split('id="sfDate"')[1][:80]
      and 'اكتب المعدود' in html and 'cnt-diff' in html,
      'shifts receiver visible, badge, date max, counted empty + live diff')
check('step="any" required' in html.split('mvKmOut')[1][:80]
      and 'يوميات سياحة معروضة' in html and '_sortedShifts.find(s => s.status === "open")' in html
      and 'كيلومتر الخروج مطلوب ويجب أن يكون أكبر من صفر' in html,
      'manifest step any, footer totals, latest-open default, kmOut required')
check('const useServer = false' in html and 'مسح الفلاتر' in html
      and '<th>الحالة</th>' in html.split('RENDER.tourism')[1].split('nextReceipt')[0],
      'tourism totals from displayed rows + status column + clear filters')
check('فُتح رابط واتساب للسائق' in html and 'normDigits($("#bkPhone")' in html,
      'bookings dispatched label + phone normalization')
check('لدى العميل' in html and "last_end_state" in api
      and 'disabled title="السيارة في حركة مفتوحة">طلب جديد من موقع العميل' not in html.split('RENDER.fleet')[1].split('RENDER.revenue')[0]
      and 'مشاركة موقعك الحالي الآن؟' in html,
      'fleet outside not available, dead button removed, share confirm')
check('m.commissionAmount != null' in html and 'shiftExpenses(sh); /* كل صفوف المصروفات' in html
      and 'kmTrip: ms.reduce' in html and 'مديونية على السائق' in html
      and 'إعادة العمولة للتلقائي' in html,
      'stored commission, revenue expenses=all rows, shift km sum, مديونية, reset confirm')
check('إجمالي المسحوب للخزنة' in html and 'افتتاحي ' in html
      and 'سجل حركات السحب إلى الخزنة يظهر للمالك فقط' not in html,
      'custody rename + breakdown + safe hidden for non-owner')
check('(b.total - b.paid) - (a.total - a.paid)' in html
      and 'vNotFutureDate($date' in api and 'sentChannelLbl' in html
      and 'لا توجد بيانات لإصدار كشف' in html,
      'receivables sort/oldest/key, future payment rejected, channel Arabic, issue disabled')
check('ATT.todayList' in html and 'الملخص الشهري للمعتمد فقط' in html
      and 'لا توجد بيانات حضور معتمدة' in html,
      'attendance today independent, monthly approved only, empty rows')
check('متوسط المعروض' in html and 'الربحية منذ البداية' in html
      and 'تكلفة الصيانة مطلوبة صراحة' in html
      and "vNum($b, ['cost'], 'التكلفة', true" in api
      and 'normMatchKey($existingCar' in api,
      'ratings filtered chips, cars profit label/cost/plate dup normalized')
check('{ id: "reports", title: "التقارير", group: "الإدارة", roles: ["owner", "supervisor"], perm: "reports.view" }' in html
      and 'مقفلة بالجنيه فقط' in html and 'تاريخ البداية (' in html,
      'reports perm gate + totals label + from>to message')
check('الالكيلومترات' not in html and 'صافي السائقين قبل خصم الصيانة' in html
      and '<tfoot><tr><td>الإجمالي</td>' in html.split('profitTableHTML')[1].split('profitExportRows')[0],
      'profitability typo + drivers note + totals footer')
check('بدل جداول فارغة متكررة' in html and 'دليل الألوان' in html,
      'demand insufficient collapse + heatmap legend')
check('«حتى الآن»' in html and html.count('data-act="morning-print"') == 1
      and 'b.type === "casino" && !b.tripsClosed' in html,
      'morning حتى الآن banner, one print button, casino zero rows excluded')
check('r.perms.map' in html and 'المشرف يجب أن يرتبط بفرع واحد على الأقل' in html
      and 'المشرف يجب أن يرتبط بفرع واحد على الأقل' in api,
      'users role perms rendered + supervisor zero branches blocked client+server')
check('آخر 300 قيد' in html and 'myNames.some' not in html
      and 'حالة غير معروفة' in html and 'تفاصيل تقنية (IP / المتصفح)' in html
      and 'S.odometerAlerts' in html.split('id: "audit"')[1][:300],
      'audit badge counts, 300 note, no branch-name filter, unknown Arabic, IP/UA details')

check('qualifyingCheckin' in api and 'سجّل دخولك على فرع' in api
      and "a.status <> 'rejected'" in api and 'myCheckins' in api,
      'attendance-first shift open server-enforced, pending counts, rejected excluded')
check('attendanceFlowBanner' in html and 'تسجيل دخول على الفرع' in html
      and 'صباحية 7 صباحاً–7 مساءً' in html and 'مسائية 7 مساءً–7 صباحاً' in html
      and 'shiftWindowNow' in html and 'attBranchSel' in html,
      'attendance-first UI flow + 7-7 shift labels/defaults')
check("'attendance_late_after' => '07:15'" in api and 'nearestStart' in api,
      'shift-based late/early thresholds 7-7')

check(all(w not in html for w in ['لسه','عشان','دلوقتي','مفيش','مش قادر']),
      'formal Arabic UI: no common colloquial words')

check('deriveShiftFromCheckin' in api and '$h >= 17 || $h < 5' in api
      and 'deriveShiftWindow' in html and 'h >= 17 || h < 5' in html,
      'smart shift from check-in time: 18:00 => evening')


# 16) Shift-manager least privilege + formal titles (2026-12-19)
check('function supervisorRestrictedPermissions' in api
      and "'receivables.manage', 'settlements.manage', 'ratings.manage', 'reports.view'" in api
      and 'explicitGrants' in api,
      'supervisor restricted defaults unless explicit owner grant')
check('اعتماد الحضور متاح للمالك فقط' in api
      and "hasPerm($user, 'attendance.manage')" in api,
      'attendance approval owner/manage only, not branch supervisor')
check("'movements.correct_km'," in api.split('$postActions')[1].split('];')[0],
      'movements.correct_km in POST whitelist')
check("'outside' => $outsideCount" in api and "'totalActive' => $totalActive" in api
      and 'c.isActive && c.baseStatus' in html,
      'fleet summary outside/totalActive; KPI active cars only')
check('title: "السائقون والتسويات"' in html and 'title: "السيارات والصيانة"' in html
      and 'title: "الحركات اليومية"' in html and 'السواقين' not in html
      and 'العربيات' not in html and 'مانيفستو' not in html,
      'formal nav titles, no colloquial سواقين/عربيات/مانيفستو')


print('\n%d failures' % len(fails))
sys.exit(1 if fails else 0)
