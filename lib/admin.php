<?php
/**
 * M&J Music admin backend — framework, auth, layout and views.
 * Entry point: /badmin.php
 */
declare(strict_types=1);
require_once __DIR__ . '/track.php';

const MJ_ADMIN_CONFIG   = '/home/mjmusic/data/admin-config.php';
const MJ_ADMIN_ATTEMPTS = '/home/mjmusic/data/admin-attempts.json';
const MJ_COOKIE_DEST    = '/home/mjmusic/.youtube-cookies.txt';
const MJ_SYNC_SCRIPT    = '/home/mjmusic/bin/sync-youtube-mp3.sh';
const MJ_SYNC_LOG       = '/home/mjmusic/logs/sync-youtube-mp3.log';
const MJ_MEDIA_SCRIPT   = '/home/mjmusic/bin/generate-media.php';
const MJ_MEDIA_LOG      = '/home/mjmusic/logs/generate-media.log';
const MJ_ADMIN_IDLE     = 7200;   // 2h idle
const MJ_ADMIN_MAXAGE   = 43200;  // 12h absolute
const MJ_ADMIN_MAX_FAILS = 5;
const MJ_ADMIN_WINDOW    = 900;   // 15 min

/* -------------------------------------------------------------------------
 * Small helpers
 * ---------------------------------------------------------------------- */

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

function mj_fmt_bytes(int $b): string {
    if ($b >= 1073741824) return number_format($b / 1073741824, 2) . ' GB';
    if ($b >= 1048576) return number_format($b / 1048576, 1) . ' MB';
    if ($b >= 1024) return number_format($b / 1024, 0) . ' KB';
    return $b . ' B';
}

function mj_admin_url(string $view = 'dashboard', array $params = []): string {
    $params = array_merge(['view' => $view], $params);
    return '/badmin.php?' . http_build_query($params);
}

/* -------------------------------------------------------------------------
 * Session / auth
 * ---------------------------------------------------------------------- */

function mj_admin_start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || isset($_SERVER['HTTP_CF_VISITOR']);
    session_name('mjadmin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

function mj_admin_client_key(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
    return substr(hash('sha256', $ip . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 24);
}

function mj_admin_attempts(): array {
    $raw = is_file(MJ_ADMIN_ATTEMPTS) ? (string)@file_get_contents(MJ_ADMIN_ATTEMPTS) : '';
    $d = json_decode($raw !== '' ? $raw : '{}', true);
    return is_array($d) ? $d : [];
}
function mj_admin_save_attempts(array $d): void {
    @file_put_contents(MJ_ADMIN_ATTEMPTS, json_encode($d), LOCK_EX);
    @chmod(MJ_ADMIN_ATTEMPTS, 0600);
}
function mj_admin_locked_for(): int {
    $row = mj_admin_attempts()[mj_admin_client_key()] ?? null;
    if (!is_array($row)) return 0;
    if ((int)($row['fails'] ?? 0) < MJ_ADMIN_MAX_FAILS) return 0;
    $left = MJ_ADMIN_WINDOW - (time() - (int)($row['last'] ?? 0));
    return $left > 0 ? $left : 0;
}
function mj_admin_record_fail(): void {
    $key = mj_admin_client_key();
    $d = mj_admin_attempts();
    $now = time();
    if (!isset($d[$key]) || !is_array($d[$key]) || ($now - (int)($d[$key]['first'] ?? 0)) > MJ_ADMIN_WINDOW) {
        $d[$key] = ['fails' => 0, 'first' => $now, 'last' => $now];
    }
    $d[$key]['fails'] = (int)($d[$key]['fails'] ?? 0) + 1;
    $d[$key]['last'] = $now;
    mj_admin_save_attempts($d);
}
function mj_admin_reset_fail(): void {
    $key = mj_admin_client_key();
    $d = mj_admin_attempts();
    unset($d[$key]);
    mj_admin_save_attempts($d);
}

function mj_admin_config(): ?array {
    if (!is_file(MJ_ADMIN_CONFIG)) return null;
    $c = @include MJ_ADMIN_CONFIG;
    return is_array($c) ? $c : null;
}

function mj_admin_user_by_username(string $username): ?array {
    $pdo = mj_db();
    if (!$pdo) return null;
    try {
        $st = $pdo->prepare("SELECT id,username,display_name,password_hash,role,is_active FROM users WHERE username=? LIMIT 1");
        $st->execute([$username]);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) { return null; }
}

function mj_admin_user_by_id(int $id): ?array {
    $pdo = mj_db();
    if (!$pdo) return null;
    try {
        $st = $pdo->prepare("SELECT id,username,display_name,password_hash,role,is_active FROM users WHERE id=? LIMIT 1");
        $st->execute([$id]);
        $row = $st->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) { return null; }
}

function mj_admin_find_user_for_login(string $username): ?array {
    $u = mj_admin_user_by_username($username);
    if ($u) return $u;
    // Back-compat: allow "admin" when only legacy single-password config exists.
    $pdo = mj_db();
    if ($pdo) {
        try {
            $n = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
            if ($n === 0 && $username === 'admin') {
                $cfg = mj_admin_config();
                $hash = is_array($cfg) ? (string)($cfg['password_hash'] ?? '') : '';
                if ($hash !== '') return ['id'=>0,'username'=>'admin','display_name'=>'Owner','password_hash'=>$hash,'role'=>'owner','is_active'=>1,'_legacy'=>true];
            }
        } catch (Throwable $e) { /* ignore */ }
    } else {
        $cfg = mj_admin_config();
        $hash = is_array($cfg) ? (string)($cfg['password_hash'] ?? '') : '';
        if ($username === 'admin' && $hash !== '') return ['id'=>0,'username'=>'admin','display_name'=>'Owner','password_hash'=>$hash,'role'=>'owner','is_active'=>1,'_legacy'=>true];
    }
    return null;
}

function mj_admin_verify_password(string $pw): bool {
    // Legacy compatibility (used only as fallback)
    $cfg = mj_admin_config();
    $hash = is_array($cfg) ? (string)($cfg['password_hash'] ?? '') : '';
    return $hash !== '' && password_verify($pw, $hash);
}

function mj_admin_update_password(string $pw): bool {
    $uid = (int)($_SESSION['mj_admin_uid'] ?? 0);
    $hash = password_hash($pw, PASSWORD_DEFAULT);
    $pdo = mj_db();
    if ($pdo && $uid > 0) {
        try {
            $st = $pdo->prepare("UPDATE users SET password_hash=? WHERE id=?");
            $st->execute([$hash, $uid]);
            if ($st->rowCount() >= 0) return true;
        } catch (Throwable $e) { /* fallback below */ }
    }
    // Legacy file fallback
    $payload = "<?php\nreturn " . var_export(['password_hash' => $hash, 'updated_at' => gmdate('c')], true) . ";\n";
    $tmp = MJ_ADMIN_CONFIG . '.tmp';
    if (@file_put_contents($tmp, $payload) === false) return false;
    @chmod($tmp, 0600);
    if (!@rename($tmp, MJ_ADMIN_CONFIG)) { @unlink($tmp); return false; }
    @chmod(MJ_ADMIN_CONFIG, 0600);
    return true;
}

function mj_admin_current_user(): ?array {
    if (empty($_SESSION['mj_admin_auth'])) return null;
    $uid = (int)($_SESSION['mj_admin_uid'] ?? 0);
    if ($uid > 0) {
        $u = mj_admin_user_by_id($uid);
        if ($u && (int)($u['is_active'] ?? 0) === 1) return $u;
    }
    // legacy session
    if (!empty($_SESSION['mj_admin_legacy'])) {
        return ['id'=>0,'username'=>'admin','display_name'=>'Owner','role'=>'owner','is_active'=>1];
    }
    return null;
}

function mj_admin_is_authed(): bool { return mj_admin_current_user() !== null; }

function mj_admin_role(): string {
    $u = mj_admin_current_user();
    return is_array($u) ? (string)($u['role'] ?? 'editor') : '';
}
function mj_admin_is_owner(): bool { return mj_admin_role() === 'owner'; }

function mj_audit(string $action, ?string $entityType = null, ?string $entityId = null, array $details = []): void {
    $pdo = mj_db();
    if (!$pdo) return;
    $u = mj_admin_current_user();
    try {
        $st = $pdo->prepare("INSERT INTO audit_log (user_id,username,action,entity_type,entity_id,details_json,ip) VALUES (?,?,?,?,?,?,?)");
        $st->execute([
            $u ? (int)($u['id'] ?? 0) ?: null : null,
            $u ? (string)($u['username'] ?? null) : null,
            $action,
            $entityType,
            $entityId,
            $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        ]);
    } catch (Throwable $e) { /* ignore */ }
}

/* -------------------------------------------------------------------------
 * Password reset (forgot password)
 * ---------------------------------------------------------------------- */

function mj_password_reset_create(string $username): array {
    $pdo = mj_db();
    if (!$pdo) return ['ok'=>false,'msg'=>'Няма DB връзка.'];
    $username = trim($username);
    $u = mj_admin_user_by_username($username);
    if (!$u || (int)($u['is_active'] ?? 0) !== 1) {
        // Don't reveal whether user exists.
        return ['ok'=>true,'msg'=>'Ако акаунтът съществува, ще бъде генериран линк за смяна на парола.','link'=>null];
    }
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $expires = gmdate('Y-m-d H:i:s', time() + 1800); // 30 min
    try {
        $st = $pdo->prepare("INSERT INTO password_resets (user_id, token_hash, expires_at, ip) VALUES (?,?,?,?)");
        $st->execute([(int)$u['id'], $hash, $expires, (string)($_SERVER['REMOTE_ADDR'] ?? '')]);
    } catch (Throwable $e) {
        return ['ok'=>false,'msg'=>'Грешка при създаване на reset token.'];
    }
    $base = 'https://mjmusic.top';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
    if ($host !== '') $base = $scheme . '://' . $host;
    $link = $base . '/badmin.php?view=reset&token=' . rawurlencode($token);

    // Save locally (protected) so owner can recover from server even without mail.
    @file_put_contents('/home/mjmusic/data/last-reset-link.txt', $link . "\nuser=" . $username . "\nexpires=" . $expires . "Z\n", LOCK_EX);
    @chmod('/home/mjmusic/data/last-reset-link.txt', 0600);

    $email = trim((string)($u['email'] ?? ''));
    $sent = false;
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $subj = 'M&J Music admin password reset';
        $body = "Password reset link (valid 30 min):\n" . $link . "\n\nIf you did not request this, ignore this message.";
        $headers = "Content-Type: text/plain; charset=UTF-8\r\nFrom: no-reply@" . preg_replace('/[^a-z0-9.-]/i','', $host ?: 'mjmusic.top');
        $sent = @mail($email, $subj, $body, $headers);
    }

    mj_audit('password_reset_request','user',(string)$u['username'],['email_sent'=>$sent]);
    return ['ok'=>true,'msg'=>'Ако акаунтът съществува, линк за смяна на парола е генериран.','link'=>$link,'sent'=>$sent,'username'=>$username];
}

function mj_password_reset_consume(string $token, string $newPassword): array {
    $pdo = mj_db();
    if (!$pdo) return ['ok'=>false,'msg'=>'Няма DB връзка.'];
    $token = trim($token);
    if ($token === '' || strlen($token) < 32) return ['ok'=>false,'msg'=>'Невалиден или изтекъл линк.'];
    $hash = hash('sha256', $token);
    try {
        $st = $pdo->prepare("SELECT pr.id, pr.user_id, pr.expires_at, pr.used_at, u.username, u.is_active FROM password_resets pr JOIN users u ON u.id=pr.user_id WHERE pr.token_hash=? LIMIT 1");
        $st->execute([$hash]);
        $row = $st->fetch();
        if (!is_array($row)) return ['ok'=>false,'msg'=>'Невалиден или изтекъл линк.'];
        if (!empty($row['used_at'])) return ['ok'=>false,'msg'=>'Този линк вече е използван.'];
        if (strtotime((string)$row['expires_at'] . ' UTC') < time()) return ['ok'=>false,'msg'=>'Линкът е изтекъл.'];
        if ((int)($row['is_active'] ?? 0) !== 1) return ['ok'=>false,'msg'=>'Акаунтът е деактивиран.'];
        $pwHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $pdo->beginTransaction();
        $up = $pdo->prepare("UPDATE users SET password_hash=? WHERE id=?");
        $up->execute([$pwHash, (int)$row['user_id']]);
        $mk = $pdo->prepare("UPDATE password_resets SET used_at=NOW() WHERE id=?");
        $mk->execute([(int)$row['id']]);
        $pdo->commit();
        mj_audit('password_reset_done','user',(string)$row['username']);
        return ['ok'=>true,'msg'=>'Паролата е сменена. Влез с новата парола.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok'=>false,'msg'=>'Грешка при смяна на паролата.'];
    }
}

function mj_admin_csrf(): string {
    if (empty($_SESSION['mj_csrf'])) $_SESSION['mj_csrf'] = bin2hex(random_bytes(24));
    return (string)$_SESSION['mj_csrf'];
}
function mj_admin_csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . h(mj_admin_csrf()) . '">';
}
function mj_admin_check_csrf(): bool {
    $t = (string)($_POST['csrf'] ?? '');
    return $t !== '' && hash_equals((string)($_SESSION['mj_csrf'] ?? ''), $t);
}

function mj_admin_flash(string $type, string $msg): void {
    $_SESSION['mj_flash'][] = ['t' => $type, 'm' => $msg];
}
function mj_admin_take_flashes(): array {
    $f = $_SESSION['mj_flash'] ?? [];
    unset($_SESSION['mj_flash']);
    return is_array($f) ? $f : [];
}

function mj_admin_require_network(): void {
    if (PHP_SAPI === 'cli') return;
    if (!mj_is_trusted_admin_network()) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><title>403</title>'
           . '<body style="background:#080809;color:#f4f2f2;font:16px system-ui;display:grid;place-items:center;height:100vh;margin:0">'
           . '<div style="text-align:center"><h1>403</h1><p>Admin access is restricted to Cloudflare or the private network.</p></div></body>';
        exit;
    }
}

function mj_admin_redirect(string $view = 'dashboard', array $params = []): void {
    header('Location: ' . mj_admin_url($view, $params), true, 303);
    exit;
}

function mj_admin_enforce_session(): bool {
    if (empty($_SESSION['mj_admin_auth'])) return false;
    $now = time();
    $auth = (int)($_SESSION['mj_admin_auth'] ?? 0);
    $seen = (int)($_SESSION['mj_admin_seen'] ?? 0);
    if (($now - $auth) > MJ_ADMIN_MAXAGE || ($now - $seen) > MJ_ADMIN_IDLE) {
        unset($_SESSION['mj_admin_auth'], $_SESSION['mj_admin_seen'], $_SESSION['mj_admin_uid'], $_SESSION['mj_admin_user'], $_SESSION['mj_admin_role'], $_SESSION['mj_admin_legacy']);
        mj_admin_flash('warn', 'Сесията изтече. Влез отново.');
        return false;
    }
    // Validate user still active (DB-backed sessions)
    $uid = (int)($_SESSION['mj_admin_uid'] ?? 0);
    if ($uid > 0) {
        $u = mj_admin_user_by_id($uid);
        if (!$u || (int)($u['is_active'] ?? 0) !== 1) {
            $_SESSION = [];
            mj_admin_flash('err', 'Акаунтът е деактивиран или липсва.');
            return false;
        }
        $_SESSION['mj_admin_role'] = (string)($u['role'] ?? 'editor');
        $_SESSION['mj_admin_user'] = (string)($u['username'] ?? '');
    } elseif (empty($_SESSION['mj_admin_legacy'])) {
        return false;
    }
    $_SESSION['mj_admin_seen'] = $now;
    return true;
}

function mj_admin_require_owner(): void {
    if (!mj_admin_is_owner()) {
        mj_admin_flash('err', 'Нямаш права за това действие.');
        mj_admin_redirect('dashboard');
    }
}

/* -------------------------------------------------------------------------
 * Action dispatch (POST -> redirect)
 * ---------------------------------------------------------------------- */

function mj_admin_check_upload(array $f): array {
    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) return [false, 'Няма избран файл.'];
    if ($err !== UPLOAD_ERR_OK) return [false, 'Грешка при качване (код ' . $err . ').'];
    if (!is_uploaded_file((string)($f['tmp_name'] ?? ''))) return [false, 'Невалиден upload.'];
    if ((int)($f['size'] ?? 0) > 1048576) return [false, 'Файлът е твърде голям (макс 1 MB).'];
    $content = (string)@file_get_contents((string)$f['tmp_name']);
    if ($content === '') return [false, 'Празен файл.'];
    if (strpos($content, 'Netscape HTTP Cookie File') === false && strpos($content, '# HTTP Cookie File') === false) {
        return [false, 'Файлът не изглежда като Netscape cookies файл.'];
    }
    return [true, $content];
}

function mj_admin_run_sync(): string {
    $lock = '/tmp/mjmusic-sync.lock';
    if (is_file($lock)) {
        $pid = trim((string)@file_get_contents($lock));
        if ($pid !== '' && ctype_digit($pid) && is_dir('/proc/' . $pid)) {
            return 'Синхронизация вече работи.';
        }
    }
    @mkdir(dirname(MJ_SYNC_LOG), 0750, true);
    $cmd = "nohup bash -c 'echo \$\$ > /tmp/mjmusic-sync.lock; bash " . escapeshellarg(MJ_SYNC_SCRIPT)
         . " >> " . escapeshellarg(MJ_SYNC_LOG) . " 2>&1; rm -f /tmp/mjmusic-sync.lock' >/dev/null 2>&1 &";
    @exec($cmd);
    return 'Синхронизацията е стартирана във фонов режим.';
}

function mj_admin_dispatch(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return;

    if (!mj_admin_check_csrf()) {
        mj_admin_flash('err', 'Невалиден CSRF токен. Опитай отново.');
        mj_admin_redirect('dashboard');
    }

    $action = (string)($_POST['action'] ?? '');


    if ($action === 'forgot_password') {
        $left = mj_admin_locked_for();
        if ($left > 0) { mj_admin_flash('err', 'Изчакай ' . (int)ceil($left/60) . ' мин.'); mj_admin_redirect('forgot'); }
        $username = trim((string)($_POST['username'] ?? 'admin'));
        if ($username === '') $username = 'admin';
        $res = mj_password_reset_create($username);
        if (!empty($res['link'])) {
            // Show link once (safe fallback when no mail transport). Also saved server-side.
            $_SESSION['mj_reset_link_once'] = (string)$res['link'];
        }
        mj_admin_flash($res['ok'] ? 'ok' : 'err', (string)$res['msg'] . (!empty($res['sent']) ? ' (изпратен е и имейл)' : ''));
        mj_admin_redirect('forgot');
    }

    if ($action === 'reset_password') {
        $token = (string)($_POST['token'] ?? '');
        $new = (string)($_POST['new'] ?? '');
        $new2 = (string)($_POST['new2'] ?? '');
        if (strlen($new) < 12) { mj_admin_flash('err','Новата парола трябва да е поне 12 символа.'); mj_admin_redirect('reset', ['token'=>$token]); }
        if ($new !== $new2) { mj_admin_flash('err','Паролите не съвпадат.'); mj_admin_redirect('reset', ['token'=>$token]); }
        $res = mj_password_reset_consume($token, $new);
        mj_admin_flash($res['ok'] ? 'ok':'err', (string)$res['msg']);
        mj_admin_redirect($res['ok'] ? 'login' : 'reset', $res['ok'] ? [] : ['token'=>$token]);
    }
    if ($action === 'login') {
        if (mj_admin_is_authed()) mj_admin_redirect('dashboard');
        $left = mj_admin_locked_for();
        if ($left > 0) {
            mj_admin_flash('err', 'Твърде много опити. Изчакай ' . (int)ceil($left / 60) . ' мин.');
            mj_admin_redirect('login');
        }
        $username = trim((string)($_POST['username'] ?? 'admin'));
        if ($username === '') $username = 'admin';
        $pw = (string)($_POST['password'] ?? '');
        $user = mj_admin_find_user_for_login($username);
        $ok = false;
        if (is_array($user) && (int)($user['is_active'] ?? 0) === 1) {
            $hash = (string)($user['password_hash'] ?? '');
            $ok = $hash !== '' && password_verify($pw, $hash);
        }
        if ($ok && is_array($user)) {
            mj_admin_reset_fail();
            session_regenerate_id(true);
            $_SESSION['mj_admin_auth'] = time();
            $_SESSION['mj_admin_seen'] = time();
            $_SESSION['mj_admin_ip'] = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            $_SESSION['mj_admin_uid'] = (int)($user['id'] ?? 0);
            $_SESSION['mj_admin_user'] = (string)($user['username'] ?? 'admin');
            $_SESSION['mj_admin_role'] = (string)($user['role'] ?? 'owner');
            $_SESSION['mj_admin_legacy'] = !empty($user['_legacy']);
            $_SESSION['mj_csrf'] = bin2hex(random_bytes(24));
            try {
                $pdo = mj_db();
                if ($pdo && (int)($user['id'] ?? 0) > 0) {
                    $st = $pdo->prepare("UPDATE users SET last_login_at=NOW() WHERE id=?");
                    $st->execute([(int)$user['id']]);
                }
            } catch (Throwable $e) { }
            mj_audit('login', 'user', (string)($user['username'] ?? 'admin'));
            mj_admin_flash('ok', 'Добре дошъл, ' . ($user['display_name'] ?: $user['username']) . '.');
            mj_admin_redirect('dashboard');
        }
        mj_admin_record_fail();
        $why = $user === null ? 'Грешен потребител или парола.' : 'Грешен потребител или парола.';
        mj_admin_flash('err', $why);
        mj_admin_redirect('login');
    }

    if ($action === 'logout') {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool)$p['secure'], (bool)$p['httponly']);
        }
        session_destroy();
        header('Location: /badmin.php', true, 303);
        exit;
    }

    if (!mj_admin_enforce_session()) {
        mj_admin_redirect('login');
    }

    switch ($action) {
        case 'change_password':
            $cur = (string)($_POST['current'] ?? '');
            $new = (string)($_POST['new'] ?? '');
            $new2 = (string)($_POST['new2'] ?? '');
            $me = mj_admin_current_user();
            $curOk = false;
            if ($me && (int)($me['id'] ?? 0) > 0) {
                $row = mj_admin_user_by_id((int)$me['id']);
                $curOk = is_array($row) && password_verify($cur, (string)($row['password_hash'] ?? ''));
            } else {
                $curOk = mj_admin_verify_password($cur); // legacy
            }
            if (!$curOk) {
                mj_admin_flash('err', 'Текущата парола е грешна.');
            } elseif (strlen($new) < 12) {
                mj_admin_flash('err', 'Новата парола трябва да е поне 12 символа.');
            } elseif ($new !== $new2) {
                mj_admin_flash('err', 'Новите пароли не съвпадат.');
            } elseif (!mj_admin_update_password($new)) {
                mj_admin_flash('err', 'Неуспешен запис на новата парола.');
            } else {
                session_regenerate_id(true);
                $_SESSION['mj_csrf'] = bin2hex(random_bytes(24));
                mj_audit('password_change', 'user', (string)($me['username'] ?? 'admin'));
                mj_admin_flash('ok', 'Паролата е сменена.');
            }
            mj_admin_redirect('security');

        case 'save_song':
            $sid = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['song_id'] ?? ''));
            if ($sid === '') { mj_admin_flash('err', 'Липсва песен.'); mj_admin_redirect('songs'); }
            mj_save_song_meta($sid, [
                'story' => trim((string)($_POST['story'] ?? '')),
                'lyrics' => trim((string)($_POST['lyrics'] ?? '')),
                'spotify' => trim((string)($_POST['spotify'] ?? '')),
                'apple' => trim((string)($_POST['apple'] ?? '')),
                'description' => trim((string)($_POST['description'] ?? '')),
            ]);
            $pdo = mj_db();
            if ($pdo) {
                try {
                    $st = $pdo->prepare("INSERT INTO song_overrides(video_id,hidden,pinned) VALUES(?,?,?)
                        ON DUPLICATE KEY UPDATE hidden=VALUES(hidden), pinned=VALUES(pinned)");
                    $st->execute([$sid, isset($_POST['hidden']) ? 1 : 0, isset($_POST['pinned']) ? 1 : 0]);
                } catch (Throwable $e) { /* ignore */ }
            }
            mj_audit('song_save','song',$sid);
            mj_admin_flash('ok', 'Песента е запазена.');
            mj_admin_redirect('songs', ['song' => $sid]);

        case 'save_playlist':
            $pid = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['playlist_id'] ?? ''));
            if ($pid !== '') {
                $pdo = mj_db();
                if ($pdo) {
                    try {
                        $st = $pdo->prepare("UPDATE playlists SET title=?, sort_order=? WHERE playlist_id=?");
                        $st->execute([trim((string)($_POST['title'] ?? '')), (int)($_POST['sort_order'] ?? 0), $pid]);
                        mj_audit('playlist_save','playlist',$pid);
                        mj_admin_flash('ok', 'Плейлистът е обновен.');
                    } catch (Throwable $e) { mj_admin_flash('err', 'Грешка при запис.'); }
                }
            }
            mj_admin_redirect('playlists');

        case 'upload_cookies':
        case 'upload_sync':
        case 'sync':
            $err = '';
            $f = $_FILES['cookies'] ?? null;
            if (in_array($action, ['upload_cookies', 'upload_sync'], true) && is_array($f)) {
                [$ok, $data] = mj_admin_check_upload($f);
                if (!$ok) {
                    $err = (string)$data;
                } else {
                    $tmp = MJ_COOKIE_DEST . '.tmp';
                    if (@file_put_contents($tmp, (string)$data) === false) {
                        $err = 'Неуспешен запис на cookies файла.';
                    } else {
                        @chmod($tmp, 0600);
                        if (!@rename($tmp, MJ_COOKIE_DEST)) { @unlink($tmp); $err = 'Неуспешно записване.'; }
                        else { @chmod(MJ_COOKIE_DEST, 0600); mj_audit('cookies_upload','sync'); mj_admin_flash('ok', 'Cookies файлът е качен.'); }
                    }
                }
            }
            if ($err === '' && in_array($action, ['sync', 'upload_sync'], true)) {
                if ($action === 'upload_sync' && !is_file(MJ_COOKIE_DEST)) {
                    mj_admin_flash('err', 'Няма cookies файл.');
                } else {
                    $msg = mj_admin_run_sync(); mj_audit('sync_start','sync',null,['msg'=>$msg]); mj_admin_flash('ok', $msg);
                }
            } elseif ($err !== '') {
                mj_admin_flash('err', $err);
            }
            mj_admin_redirect('sync');

        case 'save_settings':
            $allowed = ['site_tagline', 'contact_email', 'privacy_updated', 'analytics_enabled'];
            foreach ($allowed as $k) {
                $v = trim((string)($_POST[$k] ?? ''));
                if ($k === 'analytics_enabled') $v = isset($_POST[$k]) ? '1' : '0';
                mj_setting_set($k, $v);
            }
            mj_audit('settings_save','settings');
            mj_audit('settings_save','settings');
            mj_admin_flash('ok', 'Настройките са запазени.');
            mj_admin_redirect('settings');

        case 'save_profile':
            $pdo = mj_db();
            if (!$pdo) { mj_admin_flash('err','Няма DB.'); mj_admin_redirect('profile'); }
            $fields = ['name','tagline','bio','email','website','youtube_url','spotify_url','apple_url','facebook_url','x_url'];
            $data = [];
            foreach ($fields as $f) $data[$f] = trim((string)($_POST[$f] ?? ''));
            try {
                $st = $pdo->prepare("INSERT INTO artist_profile (id,name,tagline,bio,email,website,youtube_url,spotify_url,apple_url,facebook_url,x_url)
                    VALUES (1,?,?,?,?,?,?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE name=VALUES(name),tagline=VALUES(tagline),bio=VALUES(bio),email=VALUES(email),website=VALUES(website),youtube_url=VALUES(youtube_url),spotify_url=VALUES(spotify_url),apple_url=VALUES(apple_url),facebook_url=VALUES(facebook_url),x_url=VALUES(x_url)");
                $st->execute([$data['name'] ?: 'M&J Music',$data['tagline'],$data['bio'],$data['email'],$data['website'],$data['youtube_url'],$data['spotify_url'],$data['apple_url'],$data['facebook_url'],$data['x_url']]);
                mj_setting_set('site_tagline', $data['tagline']);
                mj_setting_set('contact_email', $data['email']);
                mj_audit('profile_save','artist_profile','1');
                mj_admin_flash('ok','Профилът е запазен.');
            } catch (Throwable $e) { mj_admin_flash('err','Грешка при запис: '.$e->getMessage()); }
            mj_admin_redirect('profile');

        case 'upload_hero':
            $f = $_FILES['hero'] ?? null;
            if (!is_array($f) || (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                mj_admin_flash('err','Няма избран файл.'); mj_admin_redirect('profile');
            }
            $err = (int)($f['error'] ?? UPLOAD_ERR_OK);
            if ($err !== UPLOAD_ERR_OK) { mj_admin_flash('err','Грешка при качване (код '.$err.').'); mj_admin_redirect('profile'); }
            $tmp = (string)($f['tmp_name'] ?? '');
            $size = (int)($f['size'] ?? 0);
            if ($size <= 0 || $size > 8*1024*1024) { mj_admin_flash('err','Невалиден размер (макс 8 MB).'); mj_admin_redirect('profile'); }
            if (!is_uploaded_file($tmp)) { mj_admin_flash('err','Невалиден upload.'); mj_admin_redirect('profile'); }
            $info = @getimagesize($tmp);
            $mime = (string)($info['mime'] ?? '');
            if (!in_array($mime, ['image/jpeg','image/png','image/webp'], true)) { mj_admin_flash('err','Разрешени формати: JPG, PNG, WebP.'); mj_admin_redirect('profile'); }
            $src = null;
            switch ($mime) {
                case 'image/jpeg': $src = @imagecreatefromjpeg($tmp); break;
                case 'image/png': $src = @imagecreatefrompng($tmp); if ($src) { imagepalettetotruecolor($src); imagealphablending($src,true); imagesavealpha($src,true); } break;
                case 'image/webp': $src = @imagecreatefromwebp($tmp); break;
            }
            if (!$src) { mj_admin_flash('err','Неуспешно четене на изображението.'); mj_admin_redirect('profile'); }
            $sw = imagesx($src); $sh = imagesy($src);
            if ($sw < 200 || $sh < 200) { imagedestroy($src); mj_admin_flash('err','Изображението е твърде малко.'); mj_admin_redirect('profile'); }

            $make = function($dstW, $dstH, $jpgPath, $webpPath) use ($src, $sw, $sh) {
                $dst = imagecreatetruecolor($dstW, $dstH);
                // fill white for jpg transparency safety
                $white = imagecolorallocate($dst, 255,255,255);
                imagefilledrectangle($dst,0,0,$dstW,$dstH,$white);
                imagecopyresampled($dst, $src, 0,0,0,0, $dstW,$dstH, $sw,$sh);
                imagejpeg($dst, $jpgPath, 88);
                imagewebp($dst, $webpPath, 84);
                imagedestroy($dst);
            };

            $dir = '/home/mjmusic/public_html';
            // full size: limit width to 1600, keep aspect
            $fullW = min(1600, $sw);
            $fullH = (int)max(1, round($sh * ($fullW / $sw)));
            // 900px variant
            $w900 = min(900, $fullW);
            $h900 = (int)max(1, round($sh * ($w900 / $sw)));

            $ok1 = $ok2 = $ok3 = $ok4 = false;
            // save
            $tmpFullJ = $dir.'/mj-official-photo.jpg.tmp';
            $tmpFullW = $dir.'/mj-official-photo.webp.tmp';
            $tmp900J  = $dir.'/mj-official-photo-900.jpg.tmp';
            $tmp900W  = $dir.'/mj-official-photo-900.webp.tmp';
            $make($fullW,$fullH,$tmpFullJ,$tmpFullW);
            $make($w900,$h900,$tmp900J,$tmp900W);
            imagedestroy($src);
            foreach ([[$tmpFullJ,$dir.'/mj-official-photo.jpg'],[$tmpFullW,$dir.'/mj-official-photo.webp'],[$tmp900J,$dir.'/mj-official-photo-900.jpg'],[$tmp900W,$dir.'/mj-official-photo-900.webp']] as $pair) {
                @rename($pair[0], $pair[1]);
            }
            mj_setting_set('hero_w', (string)$fullW);
            mj_setting_set('hero_h', (string)$fullH);
            mj_setting_set('hero_w900', (string)$w900);
            mj_setting_set('hero_h900', (string)$h900);
            mj_setting_set('hero_updated', gmdate('c'));
            $alt = trim((string)($_POST['hero_alt'] ?? ''));
            if ($alt !== '') mj_setting_set('hero_alt', $alt);
            mj_audit('hero_upload','media','hero',['w'=>$fullW,'h'=>$fullH]);
            mj_admin_flash('ok','Hero снимката е обновена.');
            mj_admin_redirect('profile');

        case 'prune_stats':
            $days = max(30, min(3650, (int)($_POST['days'] ?? 365)));
            $pdo = mj_db();
            $n = 0;
            if ($pdo) {
                try {
                    $since = gmdate('Y-m-d', strtotime('-' . $days . ' days'));
                    foreach ([
                        "DELETE FROM ip_stats WHERE day < ?",
                        "DELETE FROM visitor_hashes WHERE day < ?",
                        "DELETE FROM hit_guard WHERE last_hit < ?",
                    ] as $i => $sql) {
                        $st = $pdo->prepare($sql);
                        $st->execute([$i === 2 ? gmdate('Y-m-d H:i:s', strtotime('-1 day')) : $since]);
                        $n += $st->rowCount();
                    }
                } catch (Throwable $e) {
                    mj_admin_flash('err', 'Грешка при изчистване: ' . $e->getMessage());
                    mj_admin_redirect('settings');
                }
            }
            mj_admin_flash('ok', 'Изчистени ' . $n . ' стари записа (по-стари от ' . $days . ' дни).');
            mj_admin_redirect('settings');

        case 'regen_media':
            if (!is_file(MJ_MEDIA_SCRIPT)) {
                mj_admin_flash('err', 'Media скриптът липсва.');
            } else {
                @mkdir(dirname(MJ_MEDIA_LOG), 0750, true);
                @exec('nohup php ' . escapeshellarg(MJ_MEDIA_SCRIPT) . ' >> ' . escapeshellarg(MJ_MEDIA_LOG) . ' 2>&1 &');
                mj_audit('regen_media', 'media');
                mj_admin_flash('ok', 'Генерирането на thumbnail/OG изображения стартира.');
            }
            mj_admin_redirect('downloads');

        case 'user_create':
            mj_admin_require_owner();
            $username = preg_replace('/[^a-zA-Z0-9._-]/', '', (string)($_POST['username'] ?? ''));
            $display = trim((string)($_POST['display_name'] ?? ''));
            $role = ((string)($_POST['role'] ?? 'editor') === 'owner') ? 'owner' : 'editor';
            $pw = (string)($_POST['password'] ?? '');
            if ($username === '' || strlen($username) < 3) mj_admin_flash('err', 'Потребителското име е твърде кратко.');
            elseif (strlen($pw) < 12) mj_admin_flash('err', 'Паролата трябва да е поне 12 символа.');
            else {
                $pdo = mj_db();
                if (!$pdo) mj_admin_flash('err', 'Няма DB връзка.');
                else {
                    try {
                        $st = $pdo->prepare("INSERT INTO users (username,display_name,password_hash,role,is_active) VALUES (?,?,?,?,1)");
                        $st->execute([$username, $display !== '' ? $display : $username, password_hash($pw, PASSWORD_DEFAULT), $role]);
                        mj_audit('user_create', 'user', $username, ['role'=>$role]);
                        mj_admin_flash('ok', 'Потребителят е създаден.');
                    } catch (Throwable $e) { mj_admin_flash('err', 'Грешка: потребителят вероятно вече съществува.'); }
                }
            }
            mj_admin_redirect('users');

        case 'user_toggle':
            mj_admin_require_owner();
            $uid = (int)($_POST['user_id'] ?? 0);
            $active = (int)($_POST['is_active'] ?? 0) === 1 ? 1 : 0;
            $me = mj_admin_current_user();
            if ($uid <= 0) { mj_admin_flash('err', 'Невалиден потребител.'); mj_admin_redirect('users'); }
            if ($me && (int)$me['id'] === $uid && $active === 0) { mj_admin_flash('err', 'Не можеш да деактивираш собствения си акаунт.'); mj_admin_redirect('users'); }
            $pdo = mj_db();
            if ($pdo) {
                try { $st=$pdo->prepare("UPDATE users SET is_active=? WHERE id=?"); $st->execute([$active,$uid]); mj_audit('user_toggle','user',(string)$uid,['active'=>$active]); mj_admin_flash('ok','Потребителят е обновен.'); }
                catch (Throwable $e) { mj_admin_flash('err','Грешка при запис.'); }
            }
            mj_admin_redirect('users');

        case 'user_reset_password':
            mj_admin_require_owner();
            $uid = (int)($_POST['user_id'] ?? 0);
            $pw = (string)($_POST['password'] ?? '');
            $pw2 = (string)($_POST['password2'] ?? '');
            if ($uid <= 0) mj_admin_flash('err','Невалиден потребител.');
            elseif (strlen($pw) < 12) mj_admin_flash('err','Паролата трябва да е поне 12 символа.');
            elseif ($pw !== $pw2) mj_admin_flash('err','Паролите не съвпадат.');
            else {
                $pdo = mj_db();
                if ($pdo) {
                    try { $st=$pdo->prepare("UPDATE users SET password_hash=? WHERE id=?"); $st->execute([password_hash($pw,PASSWORD_DEFAULT),$uid]); mj_audit('user_reset_password','user',(string)$uid); mj_admin_flash('ok','Паролата е сменена.'); }
                    catch (Throwable $e) { mj_admin_flash('err','Грешка при запис.'); }
                }
            }
            mj_admin_redirect('users');
    }

    mj_admin_redirect('dashboard');
}

/* -------------------------------------------------------------------------
 * Layout
 * ---------------------------------------------------------------------- */

function mj_admin_nav(): array {
    $nav = [
        'dashboard' => 'Табло',
        'stats'     => 'Статистики',
        'profile'   => 'Профил',
        'songs'     => 'Песни',
        'playlists' => 'Плейлисти',
        'downloads' => 'Файлове',
        'sync'      => 'YouTube Sync',
        'settings'  => 'Настройки',
        'security'  => 'Сигурност',
    ];
    if (mj_admin_is_owner()) {
        $nav['users'] = 'Потребители';
        $nav['audit'] = 'Audit';
    }
    return $nav;
}

function mj_admin_header(string $active, string $title): void {
    $nav = mj_admin_nav();
    ?><!doctype html>
<html lang="bg">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= h($title) ?> — M&amp;J Admin</title>
<style>
:root{color-scheme:dark;--bg:#080809;--panel:#111113;--line:#26262b;--text:#f4f2f2;--muted:#a5a1a3;--red:#d51e2b;--ok:#2d6a45;--warn:#7a5a1f}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:15px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif}
a{color:#e4cdd0;text-decoration:none}a:hover{color:#fff}
.app{display:grid;grid-template-columns:230px 1fr;min-height:100vh}
aside{background:#0c0c0e;border-right:1px solid var(--line);padding:18px 14px;position:sticky;top:0;height:100vh}
.brand{font-weight:800;letter-spacing:-.02em;font-size:1.05rem;margin:0 0 2px}.brand small{display:block;font-weight:400;color:var(--muted);font-size:.72rem;letter-spacing:.12em;text-transform:uppercase}
nav.menu{display:flex;flex-direction:column;gap:4px;margin-top:18px}
nav.menu a{padding:9px 11px;border-radius:9px;color:#cfc9ca;font-size:.92rem}
nav.menu a:hover{background:#161618;color:#fff}
nav.menu a.active{background:#1c1214;color:#fff;box-shadow:inset 0 0 0 1px #5a2027}
.sidefoot{margin-top:22px;padding-top:14px;border-top:1px solid var(--line);font-size:.8rem;color:var(--muted)}
.content{padding:24px 30px 60px;max-width:1180px}
.topbar{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:18px}
.topbar h1{margin:0;font-size:1.5rem;letter-spacing:-.03em}
.topbar .actions{display:flex;gap:8px;align-items:center}
.card{border:1px solid var(--line);border-radius:14px;background:#0f0f11;padding:18px;margin:0 0 16px}
.card h2{margin:0 0 12px;font-size:1.05rem;letter-spacing:-.01em}
.grid{display:grid;gap:14px}.g2{grid-template-columns:repeat(2,minmax(0,1fr))}.g3{grid-template-columns:repeat(3,minmax(0,1fr))}.g4{grid-template-columns:repeat(4,minmax(0,1fr))}
.kpi{border:1px solid var(--line);border-radius:12px;background:linear-gradient(145deg,#141315,#0c0c0d);padding:14px 16px}
.kpi b{display:block;font-size:1.5rem;letter-spacing:-.03em}.kpi span{color:var(--muted);font-size:.78rem;text-transform:uppercase;letter-spacing:.1em}
table{width:100%;border-collapse:collapse;font-size:.88rem}th,td{text-align:left;padding:8px 9px;border-bottom:1px solid #1d1d20;vertical-align:middle}th{color:#c4bcbe;font-weight:600;font-size:.74rem;text-transform:uppercase;letter-spacing:.08em}
tr:hover td{background:#111114}
.btn,.btn:visited{display:inline-flex;align-items:center;gap:6px;border:1px solid #4a2a2f;background:#171114;color:#f3eaea;border-radius:9px;padding:8px 13px;font-size:.86rem;cursor:pointer}
.btn:hover{background:#241318;border-color:var(--red);color:#fff}
.btn.primary{background:#2a1216;border-color:#7a3038}
.btn.ghost{background:transparent;border-color:#333}
.btn.danger{border-color:#7a3038;color:#f3c9ce}
input,select,textarea{width:100%;padding:9px 11px;border-radius:9px;border:1px solid #35353b;background:#0b0b0c;color:#fff;font:inherit}
textarea{resize:vertical}
label{display:block;margin:10px 0 5px;color:#ddd;font-size:.86rem}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.flash{padding:11px 14px;border-radius:10px;margin:0 0 12px;font-size:.9rem}
.flash.ok{background:#0f2116;border:1px solid #2d6a45}.flash.err{background:#2a1214;border:1px solid #7a3038}.flash.warn{background:#241d0f;border:1px solid #7a5a1f}
.muted{color:var(--muted);font-size:.86rem}
.badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:.7rem;border:1px solid #3a3a40;color:#cfc9ca}
.badge.on{background:#102216;border-color:#2d6a45;color:#bfe9cf}.badge.off{background:#1a1214;border-color:#7a3038;color:#f3c9ce}
pre{white-space:pre-wrap;word-break:break-word;background:#0b0b0c;border:1px solid var(--line);border-radius:10px;padding:13px;max-height:420px;overflow:auto;font-size:.8rem;line-height:1.5}
.login{max-width:420px;margin:8vh auto;padding:0 18px}
.login .card{padding:26px}
.small{font-size:.78rem}
@media(max-width:820px){.app{grid-template-columns:1fr}aside{position:static;height:auto}nav.menu{flex-direction:row;flex-wrap:wrap}.g4,.g3,.g2{grid-template-columns:1fr 1fr}.content{padding:18px 16px 50px}}
@media(max-width:520px){.g4,.g3,.g2{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="app">
<aside>
  <div class="brand">M&amp;J Music<small>Backend</small></div>
  <nav class="menu">
    <?php foreach ($nav as $key => $label): ?>
      <a href="<?= h(mj_admin_url($key)) ?>" class="<?= $key === $active ? 'active' : '' ?>"><?= h($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="sidefoot">
    <a href="/" target="_blank" rel="noopener">Отвори сайта ↗</a>
  </div>
</aside>
<main class="content">
  <div class="topbar">
    <h1><?= h($title) ?></h1>
    <div class="actions">
      <?php if (mj_admin_is_authed()): ?>
        <form method="post" style="margin:0"><?= mj_admin_csrf_field() ?><input type="hidden" name="action" value="logout"><button class="btn ghost" type="submit">Изход</button></form>
      <?php endif; ?>
    </div>
  </div>
  <?php foreach (mj_admin_take_flashes() as $f): ?>
    <div class="flash <?= h((string)$f['t']) ?>"><?= h((string)$f['m']) ?></div>
  <?php endforeach; ?>
<?php
}

function mj_admin_footer(): void {
    ?></main>
</div>
</body></html><?php
}

/* -------------------------------------------------------------------------
 * Login view
 * ---------------------------------------------------------------------- */

function mj_admin_view_login(): void {
    mj_admin_header('login', 'Вход');
    $locked = mj_admin_locked_for();
    $cfg = mj_admin_config();
    $hasUsers = false;
    $pdo = mj_db();
    if ($pdo) { try { $hasUsers = ((int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn()) > 0; } catch (Throwable $e) { $hasUsers = false; } }
    ?>
    <div class="login">
      <div class="card">
        <h2>Админ вход</h2>
        <?php if (!$hasUsers && $cfg === null): ?>
          <div class="flash err">Няма конфигуриран админ достъп. Пусни <code>php bin/migrate.php</code> или създай <code>data/admin-config.php</code>.</div>
        <?php endif; ?>
        <?php if ($locked > 0): ?>
          <div class="flash warn">Твърде много опити. Опитай след <?= (int)ceil($locked / 60) ?> мин.</div>
        <?php endif; ?>
        <form method="post">
          <?= mj_admin_csrf_field() ?>
          <input type="hidden" name="action" value="login">
          <label for="username">Потребител</label>
          <input type="text" id="username" name="username" value="admin" required autocomplete="username" autofocus>
          <label for="password">Парола</label>
          <input type="password" id="password" name="password" required autocomplete="current-password">
          <div class="row" style="margin-top:14px;justify-content:space-between">
            <button class="btn primary" type="submit">Влез</button>
            <a class="btn ghost" href="<?= h(mj_admin_url('forgot')) ?>">Забравена парола</a>
          </div>
        </form>
      </div>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_view_forgot(): void {
    mj_admin_header('login', 'Забравена парола');
    $link = (string)($_SESSION['mj_reset_link_once'] ?? '');
    unset($_SESSION['mj_reset_link_once']);
    ?>
    <div class="login">
      <div class="card">
        <h2>Забравена парола</h2>
        <p class="muted">Въведи потребителско име. Ще се генерира линк за смяна (валиден 30 мин). Ако има конфигуриран имейл и mail transport, ще се изпрати и по имейл.</p>
        <?php if ($link !== ''): ?>
          <div class="flash ok">Линк за смяна (пази го):<br><code style="word-break:break-all"><?= h($link) ?></code></div>
        <?php endif; ?>
        <form method="post">
          <?= mj_admin_csrf_field() ?>
          <input type="hidden" name="action" value="forgot_password">
          <label>Потребител</label>
          <input type="text" name="username" value="admin" required autocomplete="username">
          <div class="row" style="margin-top:14px;justify-content:space-between">
            <button class="btn primary" type="submit">Генерирай линк</button>
            <a class="btn ghost" href="<?= h(mj_admin_url('login')) ?>">Назад</a>
          </div>
        </form>
        <p class="muted small" style="margin-top:12px">Линкът се записва и в <code>data/last-reset-link.txt</code> (само на сървъра).</p>
      </div>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_view_reset(): void {
    mj_admin_header('login', 'Нова парола');
    $token = (string)($_GET['token'] ?? '');
    ?>
    <div class="login">
      <div class="card">
        <h2>Нова парола</h2>
        <form method="post">
          <?= mj_admin_csrf_field() ?>
          <input type="hidden" name="action" value="reset_password">
          <input type="hidden" name="token" value="<?= h($token) ?>">
          <label>Нова парола (мин. 12)</label>
          <input type="password" name="new" required minlength="12" autocomplete="new-password">
          <label>Повтори</label>
          <input type="password" name="new2" required minlength="12" autocomplete="new-password">
          <div class="row" style="margin-top:14px;justify-content:space-between">
            <button class="btn primary" type="submit">Смени паролата</button>
            <a class="btn ghost" href="<?= h(mj_admin_url('login')) ?>">Вход</a>
          </div>
        </form>
      </div>
    </div>
    <?php
    mj_admin_footer();
}

/* -------------------------------------------------------------------------
 * Views
 * ---------------------------------------------------------------------- */

function mj_admin_view_dashboard(): void {
    mj_admin_header('dashboard', 'Табло');

    $songs = mj_songs(true);
    $playlists = mj_playlists();
    $manifest = mj_manifest_items();
    $sum = mj_stats_summary();
    $dstats = mj_all_download_counts();
    $pstats = mj_all_play_counts();
    $totalDownloads = array_sum(array_map('intval', $dstats));
    $totalPlays = array_sum(array_map('intval', $pstats));
    $me = mj_admin_current_user();

    $manifestPath = '/home/mjmusic/public_html/downloads/manifest.json';
    $manifestUpdated = '-';
    if (is_file($manifestPath)) {
        $mj = json_decode((string)@file_get_contents($manifestPath), true);
        $manifestUpdated = (string)($mj['updated_at'] ?? '-');
    }
    $cookieExists = is_file(MJ_COOKIE_DEST);
    $visible = 0; $hidden = 0; $pinned = 0;
    foreach ($songs as $s) {
        if (!empty($s['hidden'])) $hidden++; else $visible++;
        if (!empty($s['pinned'])) $pinned++;
    }
    ?>
    <div class="grid g4">
      <div class="kpi"><span>Показвания днес</span><b><?= (int)$sum['today_views'] ?></b><small class="muted"><?= (int)$sum['today_unique'] ?> уникални</small></div>
      <div class="kpi"><span>Последни 7 дни</span><b><?= (int)$sum['views7'] ?></b><small class="muted"><?= (int)$sum['unique7'] ?> уникални</small></div>
      <div class="kpi"><span>Последни 30 дни</span><b><?= (int)$sum['views30'] ?></b><small class="muted"><?= (int)$sum['unique30'] ?> уникални</small></div>
      <div class="kpi"><span>Общо показвания</span><b><?= (int)$sum['total_views'] ?></b><small class="muted">от началото</small></div>
    </div>

    <div class="grid g4" style="margin-top:14px">
      <div class="kpi"><span>Песни</span><b><?= count($songs) ?></b><small class="muted"><?= $visible ?> видими · <?= $hidden ?> скрити · <?= $pinned ?> закачени</small></div>
      <div class="kpi"><span>Плейлисти</span><b><?= count($playlists) ?></b></div>
      <div class="kpi"><span>MP3 файлове</span><b><?= count($manifest) ?></b></div>
      <div class="kpi"><span>Изтегляния / Прослушвания</span><b><?= $totalDownloads ?> / <?= $totalPlays ?></b></div>
    </div>

    <div class="card" style="margin-top:16px">
      <h2>Системен статус</h2>
      <?php if ($me): ?><p class="muted">Влязъл като: <b><?= h((string)($me['display_name'] ?: $me['username'])) ?></b> (<?= h((string)($me['role'] ?? '')) ?>)</p><?php endif; ?>
      <table>
        <tr><td>Manifest обновен</td><td><?= h($manifestUpdated) ?></td></tr>
        <tr><td>YouTube cookies</td><td><?= $cookieExists ? '<span class="badge on">наличен</span>' : '<span class="badge off">липсва</span>' ?></td></tr>
        <tr><td>Последен sync лог</td><td><?php $lm = is_file(MJ_SYNC_LOG) ? filemtime(MJ_SYNC_LOG) : 0; echo $lm ? h(date('Y-m-d H:i:s', $lm)) : 'няма'; ?></td></tr>
        <tr><td>PHP / база</td><td><?= h(PHP_VERSION) ?> / <?= mj_db() ? '<span class="badge on">OK</span>' : '<span class="badge off">няма връзка</span>' ?></td></tr>
        <tr><td>Аналитика</td><td><?= mj_setting('analytics_enabled', '1') === '1' ? '<span class="badge on">включена</span>' : '<span class="badge off">изключена</span>' ?></td></tr>
      </table>
      <div class="row" style="margin-top:14px">
        <a class="btn primary" href="<?= h(mj_admin_url('songs')) ?>">Управление на песни</a>
        <a class="btn" href="<?= h(mj_admin_url('sync')) ?>">Sync</a>
        <a class="btn ghost" href="<?= h(mj_admin_url('settings')) ?>">Настройки</a>
      </div>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_view_songs(): void {
    mj_admin_header('songs', 'Песни');
    $songs = mj_songs(true);
    $pstats = mj_all_play_counts();
    $dstats = mj_all_download_counts();
    $selected = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_GET['song'] ?? ''));
    $current = null;
    foreach ($songs as $s) { if ((string)$s['id'] === $selected) { $current = $s; break; } }
    ?>
    <div class="card">
      <h2>Всички песни</h2>
      <table>
        <thead><tr><th>Заглавие</th><th>Статус</th><th>MP3</th><th>Plays</th><th>DL</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($songs as $s): $sid = (string)$s['id']; ?>
          <tr>
            <td><?= h(mj_song_title((string)$s['title'])) ?><div class="muted small"><?= h($sid) ?><?= !empty($s['published']) ? ' · ' . h(substr((string)$s['published'], 0, 10)) : '' ?></div></td>
            <td>
              <?php if (!empty($s['hidden'])): ?><span class="badge off">скрита</span><?php else: ?><span class="badge on">видима</span><?php endif; ?>
              <?php if (!empty($s['pinned'])): ?><span class="badge">📌</span><?php endif; ?>
              <?php if (!empty($s['upcoming'])): ?><span class="badge">coming soon</span><?php endif; ?>
            </td>
            <td><?= !empty($s['mp3_file']) ? '<span class="badge on">да</span>' : '<span class="badge off">не</span>' ?></td>
            <td><?= (int)($pstats[$sid] ?? 0) ?></td>
            <td><?= (int)($dstats[$sid] ?? 0) ?></td>
            <td><a class="btn ghost" href="<?= h(mj_admin_url('songs', ['song' => $sid])) ?>">Редакция</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($current): $meta = mj_get_song_meta((string)$current['id']); ?>
    <div class="card">
      <h2>Редакция: <?= h(mj_song_title((string)$current['title'])) ?></h2>
      <form method="post">
        <?= mj_admin_csrf_field() ?>
        <input type="hidden" name="action" value="save_song">
        <input type="hidden" name="song_id" value="<?= h((string)$current['id']) ?>">
        <label>Описание (ако е празно се ползва YouTube описанието)</label>
        <textarea name="description" rows="6"><?= h((string)($meta['description'] ?? '')) ?></textarea>
        <label>Story / About</label>
        <textarea name="story" rows="4"><?= h((string)($meta['story'] ?? '')) ?></textarea>
        <label>Lyrics</label>
        <textarea name="lyrics" rows="7"><?= h((string)($meta['lyrics'] ?? '')) ?></textarea>
        <div class="grid g2">
          <div><label>Spotify link</label><input type="text" name="spotify" value="<?= h((string)($meta['spotify'] ?? '')) ?>"></div>
          <div><label>Apple Music link</label><input type="text" name="apple" value="<?= h((string)($meta['apple'] ?? '')) ?>"></div>
        </div>
        <div class="row" style="margin-top:14px">
          <label style="margin:0;display:flex;gap:8px;align-items:center"><input type="checkbox" name="hidden" value="1" style="width:auto" <?= !empty($current['hidden']) ? 'checked' : '' ?>> Скрий от сайта</label>
          <label style="margin:0;display:flex;gap:8px;align-items:center"><input type="checkbox" name="pinned" value="1" style="width:auto" <?= !empty($current['pinned']) ? 'checked' : '' ?>> Закачи най-отгоре</label>
        </div>
        <div class="row" style="margin-top:16px">
          <button class="btn primary" type="submit">Запази</button>
          <a class="btn ghost" target="_blank" rel="noopener" href="<?= h('https://mjmusic.top' . mj_song_url($current)) ?>">Виж страницата ↗</a>
        </div>
      </form>
    </div>
    <?php endif; ?>
    <?php
    mj_admin_footer();
}

function mj_admin_view_playlists(): void {
    mj_admin_header('playlists', 'Плейлисти');
    $pdo = mj_db();
    $rows = [];
    if ($pdo) {
        try { $rows = $pdo->query("SELECT playlist_id,title,url,thumbnail,sort_order FROM playlists ORDER BY sort_order,title")->fetchAll() ?: []; }
        catch (Throwable $e) { $rows = []; }
    }
    if (!$rows) $rows = mj_playlists();
    ?>
    <div class="card">
      <h2>Плейлисти</h2>
      <?php if (!$rows): ?><p class="muted">Няма плейлисти.</p><?php endif; ?>
      <?php foreach ($rows as $r): $pid = (string)($r['playlist_id'] ?? $r['id'] ?? ''); ?>
      <form method="post" class="row" style="border-bottom:1px solid #1d1d20;padding:10px 0">
        <?= mj_admin_csrf_field() ?>
        <input type="hidden" name="action" value="save_playlist">
        <input type="hidden" name="playlist_id" value="<?= h($pid) ?>">
        <div style="flex:1;min-width:220px"><label>Заглавие</label><input type="text" name="title" value="<?= h((string)($r['title'] ?? '')) ?>"></div>
        <div style="width:120px"><label>Ред</label><input type="number" name="sort_order" value="<?= (int)($r['sort_order'] ?? 0) ?>"></div>
        <div style="align-self:end"><button class="btn" type="submit">Запази</button></div>
        <?php if (!empty($r['url'])): ?><div style="align-self:end"><a class="btn ghost" href="<?= h((string)$r['url']) ?>" target="_blank" rel="noopener">Отвори ↗</a></div><?php endif; ?>
      </form>
      <?php endforeach; ?>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_view_downloads(): void {
    mj_admin_header('downloads', 'Файлове');
    $songs = mj_songs(true);
    $dstats = mj_all_download_counts();
    $pstats = mj_all_play_counts();
    $total = 0;
    foreach ($songs as $s) { if (!empty($s['mp3_size'])) $total += (int)$s['mp3_size']; }
    ?>
    <div class="card">
      <h2>MP3 файлове</h2>
      <p class="muted">Общо: <?= count(array_filter($songs, fn($s) => !empty($s['mp3_file']))) ?> файла · <?= h(mj_fmt_bytes($total)) ?></p>
      <div class="row" style="margin:12px 0">
        <form method="post" style="margin:0"><?= mj_admin_csrf_field() ?><input type="hidden" name="action" value="regen_media"><button class="btn" type="submit">Генерирай thumbnail/OG</button></form>
        <a class="btn ghost" href="<?= h(mj_admin_url('sync')) ?>">Sync</a>
      </div>
      <table>
        <thead><tr><th>Песен</th><th>Файл</th><th>Размер</th><th>Plays</th><th>DL</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($songs as $s): $sid = (string)$s['id']; $file = (string)($s['mp3_file'] ?? ''); ?>
          <tr>
            <td><?= h(mj_song_title((string)$s['title'])) ?><?= !empty($s['hidden']) ? ' <span class="badge off">скрита</span>' : '' ?></td>
            <td class="muted small"><?= $file !== '' ? h($file) : '—' ?></td>
            <td><?= !empty($s['mp3_size']) ? h(mj_fmt_bytes((int)$s['mp3_size'])) : '—' ?></td>
            <td><?= (int)($pstats[$sid] ?? 0) ?></td>
            <td><?= (int)($dstats[$sid] ?? 0) ?></td>
            <td>
              <?php if ($file !== ''): ?>
                <a class="btn ghost" href="/downloads/<?= h(rawurlencode($file)) ?>" target="_blank" rel="noopener">Файл</a>
                <a class="btn ghost" href="/download.php?id=<?= h(rawurlencode($sid)) ?>">DL</a>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_view_sync(): void {
    mj_admin_header('sync', 'YouTube Sync');
    $lock = '/tmp/mjmusic-sync.lock';
    $running = false;
    if (is_file($lock)) {
        $pid = trim((string)@file_get_contents($lock));
        if ($pid !== '' && ctype_digit($pid) && is_dir('/proc/' . $pid)) $running = true;
    }
    $cookieExists = is_file(MJ_COOKIE_DEST);
    $tail = '';
    if (is_file(MJ_SYNC_LOG)) {
        $lines = @file(MJ_SYNC_LOG, FILE_IGNORE_NEW_LINES);
        if (is_array($lines)) $tail = implode("\n", array_slice($lines, -120));
    }
    ?>
    <div class="card">
      <h2>Статус</h2>
      <table>
        <tr><td>Синхронизация</td><td><?= $running ? '<span class="badge on">работи</span>' : '<span class="badge">не работи</span>' ?></td></tr>
        <tr><td>Cookies</td><td><?= $cookieExists ? '<span class="badge on">наличен</span> (' . h(date('Y-m-d H:i:s', (int)filemtime(MJ_COOKIE_DEST))) . ')' : '<span class="badge off">липсва</span>' ?></td></tr>
      </table>
    </div>

    <div class="card">
      <h2>Качване на YouTube cookies</h2>
      <p class="muted">Netscape формат. Макс 1 MB. Файлът се записва извън webroot с права 600.</p>
      <form method="post" enctype="multipart/form-data">
        <?= mj_admin_csrf_field() ?>
        <label for="cookies">Cookies файл</label>
        <input type="file" id="cookies" name="cookies" accept=".txt,text/plain">
        <div class="row" style="margin-top:14px">
          <button class="btn primary" type="submit" name="action" value="upload_sync">Качи и синхронизирай</button>
          <button class="btn" type="submit" name="action" value="upload_cookies">Само качи</button>
        </div>
      </form>
      <form method="post" style="margin-top:10px"><?= mj_admin_csrf_field() ?><input type="hidden" name="action" value="sync"><button class="btn" type="submit">Синхронизирай сега</button></form>
    </div>

    <div class="card">
      <h2>Лог (последни редове)</h2>
      <?php if ($tail !== ''): ?><pre><?= h($tail) ?></pre><?php else: ?><p class="muted">Няма лог.</p><?php endif; ?>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_view_settings(): void {
    mj_admin_header('settings', 'Настройки');
    $tagline = mj_setting('site_tagline', 'Two Souls. One Sound.');
    $email = mj_setting('contact_email', '');
    $privacy = mj_setting('privacy_updated', gmdate('Y-m-d'));
    $analytics = mj_setting('analytics_enabled', '1') === '1';
    ?>
    <div class="card">
      <h2>Сайт настройки</h2>
      <form method="post">
        <?= mj_admin_csrf_field() ?>
        <input type="hidden" name="action" value="save_settings">
        <label>Tagline</label>
        <input type="text" name="site_tagline" value="<?= h($tagline) ?>">
        <label>Контакт имейл (за privacy/политики)</label>
        <input type="email" name="contact_email" value="<?= h($email) ?>">
        <label>Privacy policy — последна промяна</label>
        <input type="date" name="privacy_updated" value="<?= h($privacy) ?>">
        <label style="display:flex;gap:8px;align-items:center;margin-top:14px"><input type="checkbox" name="analytics_enabled" value="1" style="width:auto" <?= $analytics ? 'checked' : '' ?>> Включи аналитика</label>
        <div class="row" style="margin-top:16px"><button class="btn primary" type="submit">Запази</button></div>
      </form>
    </div>

    <div class="card">
      <h2>Поддръжка</h2>
      <p class="muted">Изчистване на детайлни статистики по-стари от зададения брой дни. Агрегираните показвания се запазват.</p>
      <form method="post" class="row">
        <?= mj_admin_csrf_field() ?>
        <input type="hidden" name="action" value="prune_stats">
        <div style="width:160px"><label>Дни</label><input type="number" name="days" value="<?= (int)mj_setting('retention_days', '365') ?>" min="30" max="3650"></div>
        <div style="align-self:end"><button class="btn danger" type="submit">Изчисти стари данни</button></div>
      </form>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_view_security(): void {
    mj_admin_header('security', 'Сигурност');
    $cfg = mj_admin_config();
    $auth = (int)($_SESSION['mj_admin_auth'] ?? 0);
    $ip = (string)($_SESSION['mj_admin_ip'] ?? '');
    $me = mj_admin_current_user();
    $noAuthUntil = mj_admin_locked_for();
    $headers = [
        'HTTPS' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
        'Cloudflare' => mj_is_cloudflare_ip((string)($_SERVER['REMOTE_ADDR'] ?? '')),
        'HTTPOnly cookie' => true,
        'Secure cookie' => ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || isset($_SERVER['HTTP_CF_VISITOR'])),
    ];
    ?>
    <div class="card">
      <h2>Сесия</h2>
      <table>
        <tr><td>Потребител</td><td><?= h($me ? ((string)($me['display_name'] ?: $me['username']) . ' (' . (string)$me['role'] . ')') : '-') ?></td></tr>
        <tr><td>Влязъл от</td><td><?= h($ip !== '' ? $ip : (string)($_SERVER['REMOTE_ADDR'] ?? '')) ?></td></tr>
        <tr><td>Сесия започна</td><td><?= $auth ? h(date('Y-m-d H:i:s', $auth)) : '-' ?></td></tr>
        <tr><td>Rate limit</td><td><?= $noAuthUntil > 0 ? '<span class="badge off">заключен ' . (int)ceil($noAuthUntil / 60) . ' мин</span>' : '<span class="badge on">OK</span>' ?></td></tr>
        <tr><td>Парола</td><td><?= ($cfg !== null || ($me && (int)($me['id'] ?? 0) > 0)) ? '<span class="badge on">конфигурирана</span>' : '<span class="badge off">липсва</span>' ?></td></tr>
      </table>
    </div>

    <div class="card">
      <h2>Проверки</h2>
      <table>
        <?php foreach ($headers as $k => $v): ?>
          <tr><td><?= h($k) ?></td><td><?= $v ? '<span class="badge on">да</span>' : '<span class="badge off">не</span>' ?></td></tr>
        <?php endforeach; ?>
      </table>
      <p class="muted small" style="margin-top:10px">За максимална сигурност сложи <code>/badmin.php</code> зад Cloudflare Access и включи Cloudflare Full (Strict).</p>
    </div>

    <div class="card">
      <h2>Смяна на парола</h2>
      <form method="post">
        <?= mj_admin_csrf_field() ?>
        <input type="hidden" name="action" value="change_password">
        <label>Текуща парола</label>
        <input type="password" name="current" required autocomplete="current-password">
        <div class="grid g2">
          <div><label>Нова парола (мин. 12)</label><input type="password" name="new" required minlength="12" autocomplete="new-password"></div>
          <div><label>Повтори новата</label><input type="password" name="new2" required minlength="12" autocomplete="new-password"></div>
        </div>
        <div class="row" style="margin-top:16px"><button class="btn primary" type="submit">Смени паролата</button></div>
      </form>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_view_profile(): void {
    mj_admin_header('profile', 'Профил на артиста');
    $pdo = mj_db();
    $p = ['name'=>'M&J Music','tagline'=>mj_setting('site_tagline','Two Souls. One Sound.'),'bio'=>'','email'=>mj_setting('contact_email',''),'website'=>'https://mjmusic.top/','youtube_url'=>'','spotify_url'=>'','apple_url'=>'','facebook_url'=>'','x_url'=>''];
    if ($pdo) {
        try { $row = $pdo->query("SELECT * FROM artist_profile WHERE id=1")->fetch(); if (is_array($row)) $p = array_merge($p,$row); } catch (Throwable $e) {}
    }
    ?>
    <div class="card">
      <h2>Artist / Band Profile (single)</h2>
      <form method="post">
        <?= mj_admin_csrf_field() ?>
        <input type="hidden" name="action" value="save_profile">
        <div class="grid g2">
          <div><label>Име</label><input type="text" name="name" value="<?= h((string)$p['name']) ?>"></div>
          <div><label>Tagline</label><input type="text" name="tagline" value="<?= h((string)$p['tagline']) ?>"></div>
        </div>
        <label>Bio</label><textarea name="bio" rows="5"><?= h((string)($p['bio'] ?? '')) ?></textarea>
        <div class="grid g2">
          <div><label>Email</label><input type="email" name="email" value="<?= h((string)($p['email'] ?? '')) ?>"></div>
          <div><label>Website</label><input type="text" name="website" value="<?= h((string)($p['website'] ?? '')) ?>"></div>
          <div><label>YouTube</label><input type="text" name="youtube_url" value="<?= h((string)($p['youtube_url'] ?? '')) ?>"></div>
          <div><label>Spotify</label><input type="text" name="spotify_url" value="<?= h((string)($p['spotify_url'] ?? '')) ?>"></div>
          <div><label>Apple Music</label><input type="text" name="apple_url" value="<?= h((string)($p['apple_url'] ?? '')) ?>"></div>
          <div><label>Facebook</label><input type="text" name="facebook_url" value="<?= h((string)($p['facebook_url'] ?? '')) ?>"></div>
          <div><label>X</label><input type="text" name="x_url" value="<?= h((string)($p['x_url'] ?? '')) ?>"></div>
        </div>
        <div class="row" style="margin-top:14px"><button class="btn primary" type="submit">Запази профила</button></div>
      </form>
    </div>

    <div class="card">
      <h2>Hero снимка (начална страница)</h2>
      <?php $hero = function_exists('mj_hero_image') ? mj_hero_image() : []; ?>
      <?php if (!empty($hero['src'])): ?>
        <p class="muted small">Текуща: <code><?= h((string)$hero['src']) ?></code> (<?= (int)($hero['width']??0) ?>×<?= (int)($hero['height']??0) ?>)</p>
        <img src="<?= h((string)$hero['src']) ?>" alt="" style="max-width:320px;width:100%;height:auto;border-radius:10px;border:1px solid #333;margin:8px 0 12px">
      <?php endif; ?>
      <form method="post" enctype="multipart/form-data">
        <?= mj_admin_csrf_field() ?>
        <input type="hidden" name="action" value="upload_hero">
        <label>Нов файл (JPG/PNG/WebP, макс 8 MB)</label>
        <input type="file" name="hero" accept="image/jpeg,image/png,image/webp" required>
        <label>Alt текст</label>
        <input type="text" name="hero_alt" value="<?= h((string)mj_setting('hero_alt','John Stalker and Milena Orchid — M&J Music')) ?>">
        <div class="row" style="margin-top:14px"><button class="btn primary" type="submit">Качи hero снимка</button></div>
      </form>
      <p class="muted small" style="margin-top:10px">Снимката се записва като <code>public_html/mj-official-photo*.jpg/webp</code> и се показва веднага на home.</p>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_view_audit(): void {
    mj_admin_require_owner();
    mj_admin_header('audit', 'Audit log');
    $pdo = mj_db();
    $rows = [];
    $byUser = [];
    $byAction = [];
    if ($pdo) {
        try { $rows = $pdo->query("SELECT id,created_at,username,action,entity_type,entity_id,ip,details_json FROM audit_log ORDER BY id DESC LIMIT 200")->fetchAll() ?: []; } catch (Throwable $e) { $rows = []; }
        try { $byUser = $pdo->query("SELECT COALESCE(username,'(unknown)') as username, COUNT(*) c, MAX(created_at) last_at FROM audit_log GROUP BY username ORDER BY c DESC LIMIT 50")->fetchAll() ?: []; } catch (Throwable $e) {}
        try { $byAction = $pdo->query("SELECT action, COUNT(*) c FROM audit_log GROUP BY action ORDER BY c DESC LIMIT 50")->fetchAll() ?: []; } catch (Throwable $e) {}
    }
    ?>
    <div class="grid g2">
      <div class="card"><h2>Кой какво е правил</h2>
        <table><thead><tr><th>Потребител</th><th>Действия</th><th>Последно</th></tr></thead><tbody>
        <?php foreach ($byUser as $r): ?><tr><td><?= h((string)$r['username']) ?></td><td><?= (int)$r['c'] ?></td><td class="muted small"><?= h((string)$r['last_at']) ?></td></tr><?php endforeach; ?>
        <?php if (!$byUser): ?><tr><td colspan="3" class="muted">Няма записи.</td></tr><?php endif; ?>
        </tbody></table>
      </div>
      <div class="card"><h2>По тип действие</h2>
        <table><thead><tr><th>Action</th><th>Брой</th></tr></thead><tbody>
        <?php foreach ($byAction as $r): ?><tr><td><?= h((string)$r['action']) ?></td><td><?= (int)$r['c'] ?></td></tr><?php endforeach; ?>
        <?php if (!$byAction): ?><tr><td colspan="2" class="muted">Няма записи.</td></tr><?php endif; ?>
        </tbody></table>
      </div>
    </div>
    <div class="card">
      <h2>Последни действия</h2>
      <table>
        <thead><tr><th>Време</th><th>Потребител</th><th>Действие</th><th>Обект</th><th>IP</th><th>Детайли</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td class="muted small"><?= h((string)$r['created_at']) ?></td>
            <td><?= h((string)($r['username'] ?? '')) ?></td>
            <td><?= h((string)$r['action']) ?></td>
            <td class="muted small"><?= h((string)($r['entity_type'] ?? '')) ?> <?= h((string)($r['entity_id'] ?? '')) ?></td>
            <td class="muted small"><?= h((string)($r['ip'] ?? '')) ?></td>
            <td class="muted small"><?= h((string)($r['details_json'] ?? '')) ?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="6" class="muted">Няма записи.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_view_stats(): void {
    mj_admin_header('stats', 'Статистики');
    $pdo = mj_db();
    $days = max(1, min(365, (int)($_GET['days'] ?? 30)));
    $since = gmdate('Y-m-d', strtotime('-' . ($days-1) . ' days'));
    $sum = function_exists('mj_stats_summary') ? mj_stats_summary() : [];
    $topSongs = []; $byCountry = []; $recent = []; $refRows = []; $totals = ['downloads'=>0,'plays'=>0];
    if ($pdo) {
        try { $totals['downloads'] = (int)$pdo->query("SELECT COALESCE(SUM(downloads),0) FROM download_counts")->fetchColumn(); } catch (Throwable $e) {}
        try { $totals['plays'] = (int)$pdo->query("SELECT COALESCE(SUM(plays),0) FROM play_counts")->fetchColumn(); } catch (Throwable $e) {}
        try {
            $st=$pdo->prepare("SELECT dl.video_id, COALESCE(s.title, dl.video_id) title, COUNT(*) c FROM download_log dl LEFT JOIN songs s ON s.video_id=dl.video_id WHERE dl.day>=? GROUP BY dl.video_id, title ORDER BY c DESC LIMIT 20");
            $st->execute([$since]); $topSongs=$st->fetchAll() ?: [];
        } catch (Throwable $e) {
            // fallback: totals from download_counts
            try { $topSongs = $pdo->query("SELECT dc.video_id, COALESCE(s.title, dc.video_id) title, dc.downloads c FROM download_counts dc LEFT JOIN songs s ON s.video_id=dc.video_id ORDER BY dc.downloads DESC LIMIT 20")->fetchAll() ?: []; } catch (Throwable $e2) {}
        }
        try {
            $st=$pdo->prepare("SELECT COALESCE(country,'ZZ') country, COUNT(*) c FROM download_log WHERE day>=? GROUP BY country ORDER BY c DESC LIMIT 30");
            $st->execute([$since]); $byCountry=$st->fetchAll() ?: [];
        } catch (Throwable $e) {}
        try {
            $st=$pdo->prepare("SELECT dl.created_at, dl.video_id, COALESCE(s.title,dl.video_id) title, dl.country, dl.ip_anon, dl.referrer FROM download_log dl LEFT JOIN songs s ON s.video_id=dl.video_id ORDER BY dl.id DESC LIMIT 100");
            $st->execute(); $recent=$st->fetchAll() ?: [];
        } catch (Throwable $e) {}
        try {
            $st=$pdo->prepare("SELECT referrer_domain, SUM(views) views FROM referrer_daily WHERE day>=? GROUP BY referrer_domain ORDER BY views DESC LIMIT 20");
            $st->execute([$since]); $refRows=$st->fetchAll() ?: [];
        } catch (Throwable $e) {}
    }
    $countryNames = ['BG'=>'Bulgaria','US'=>'United States','DE'=>'Germany','GB'=>'United Kingdom','FR'=>'France','NL'=>'Netherlands','ES'=>'Spain','IT'=>'Italy','RO'=>'Romania','GR'=>'Greece','TR'=>'Turkey','CA'=>'Canada','UA'=>'Ukraine','RU'=>'Russia','MK'=>'North Macedonia','RS'=>'Serbia','ZZ'=>'Unknown'];
    ?>
    <div class="row" style="margin-bottom:10px">
      <span class="muted">Период:</span>
      <?php foreach ([7,30,90,365] as $d): ?><a class="btn <?= $days===$d?'primary':'ghost' ?>" href="<?= h(mj_admin_url('stats',['days'=>$d])) ?>"><?= $d ?> дни</a><?php endforeach; ?>
    </div>
    <div class="grid g4">
      <div class="kpi"><span>Общо гледания</span><b><?= (int)($sum['total_views'] ?? 0) ?></b><small class="muted">всички страници</small></div>
      <div class="kpi"><span>Днес</span><b><?= (int)($sum['today_views'] ?? 0) ?></b><small class="muted"><?= (int)($sum['today_unique'] ?? 0) ?> уникални</small></div>
      <div class="kpi"><span>Общо сваляния</span><b><?= (int)$totals['downloads'] ?></b><small class="muted">MP3</small></div>
      <div class="kpi"><span>Общо plays</span><b><?= (int)$totals['plays'] ?></b><small class="muted">вграден плеър</small></div>
    </div>

    <div class="grid g2" style="margin-top:14px">
      <div class="card"><h2>Кои песни се свалят (<?= $days ?> дни)</h2>
        <table><thead><tr><th>Песен</th><th>Сваляния</th></tr></thead><tbody>
        <?php foreach ($topSongs as $r): ?><tr><td><?= h((string)$r['title']) ?><div class="muted small"><?= h((string)$r['video_id']) ?></div></td><td><b><?= (int)$r['c'] ?></b></td></tr><?php endforeach; ?>
        <?php if (!$topSongs): ?><tr><td colspan="2" class="muted">Няма данни още. (логът започва да се пълни от сега)</td></tr><?php endif; ?>
        </tbody></table>
      </div>
      <div class="card"><h2>Откъде (GeoIP/държава, <?= $days ?> дни)</h2>
        <table><thead><tr><th>Държава</th><th>Сваляния</th></tr></thead><tbody>
        <?php foreach ($byCountry as $r): $cc=strtoupper((string)$r['country']); $name=$countryNames[$cc] ?? $cc; ?><tr><td><?= h($name) ?> <span class="muted small">(<?= h($cc) ?>)</span></td><td><b><?= (int)$r['c'] ?></b></td></tr><?php endforeach; ?>
        <?php if (!$byCountry): ?><tr><td colspan="2" class="muted">Няма GeoIP данни още.</td></tr><?php endif; ?>
        </tbody></table>
        <p class="muted small" style="margin-top:10px">Държавата се взима от Cloudflare header (`CF-IPCountry`) или локален GeoIP (ако е наличен). IP се пази анонимизирано.</p>
      </div>
    </div>

    <div class="grid g2" style="margin-top:14px">
      <div class="card"><h2>Топ referrers (<?= $days ?> дни)</h2>
        <table><thead><tr><th>Source</th><th>Views</th></tr></thead><tbody>
        <?php foreach ($refRows as $r): ?><tr><td><?= h((string)$r['referrer_domain']) ?></td><td><?= (int)$r['views'] ?></td></tr><?php endforeach; ?>
        <?php if (!$refRows): ?><tr><td colspan="2" class="muted">Няма данни.</td></tr><?php endif; ?>
        </tbody></table>
      </div>
      <div class="card"><h2>Последни сваляния</h2>
        <table><thead><tr><th>Време</th><th>Песен</th><th>Държава</th><th>IP (anon)</th></tr></thead><tbody>
        <?php foreach ($recent as $r): ?><tr><td class="muted small"><?= h((string)$r['created_at']) ?></td><td><?= h((string)$r['title']) ?></td><td><?= h((string)($r['country'] ?? '-')) ?></td><td class="muted small"><?= h((string)($r['ip_anon'] ?? '-')) ?></td></tr><?php endforeach; ?>
        <?php if (!$recent): ?><tr><td colspan="4" class="muted">Няма логове още.</td></tr><?php endif; ?>
        </tbody></table>
      </div>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_view_users(): void {
    mj_admin_require_owner();
    mj_admin_header('users', 'Потребители');
    $pdo = mj_db();
    $users = [];
    if ($pdo) {
        try { $users = $pdo->query("SELECT id,username,display_name,role,is_active,created_at,last_login_at FROM users ORDER BY id ASC")->fetchAll() ?: []; }
        catch (Throwable $e) { $users = []; }
    }
    ?>
    <div class="card">
      <h2>Потребители (Owner/Editor)</h2>
      <table>
        <thead><tr><th>ID</th><th>Потребител</th><th>Име</th><th>Роля</th><th>Статус</th><th>Последен вход</th><th>Действие</th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): ?>
          <tr>
            <td><?= (int)$u['id'] ?></td>
            <td><?= h((string)$u['username']) ?></td>
            <td><?= h((string)($u['display_name'] ?? '')) ?></td>
            <td><?= h((string)$u['role']) ?></td>
            <td><?= ((int)$u['is_active']===1) ? '<span class="badge on">активен</span>' : '<span class="badge off">изключен</span>' ?></td>
            <td class="muted small"><?= h((string)($u['last_login_at'] ?? '-')) ?></td>
            <td>
              <form method="post" style="display:inline">
                <?= mj_admin_csrf_field() ?>
                <input type="hidden" name="action" value="user_toggle">
                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                <input type="hidden" name="is_active" value="<?= ((int)$u['is_active']===1) ? 0 : 1 ?>">
                <button class="btn ghost" type="submit"><?= ((int)$u['is_active']===1) ? 'Деактивирай' : 'Активирай' ?></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="card">
      <h2>Нов потребител</h2>
      <form method="post">
        <?= mj_admin_csrf_field() ?>
        <input type="hidden" name="action" value="user_create">
        <div class="grid g2">
          <div><label>Потребителско име</label><input type="text" name="username" required minlength="3" pattern="[a-zA-Z0-9._-]+"></div>
          <div><label>Име за показване</label><input type="text" name="display_name"></div>
          <div><label>Роля</label><select name="role"><option value="editor">editor</option><option value="owner">owner</option></select></div>
          <div><label>Начална парола (мин. 12)</label><input type="password" name="password" required minlength="12" autocomplete="new-password"></div>
        </div>
        <div class="row" style="margin-top:14px"><button class="btn primary" type="submit">Създай</button></div>
      </form>
    </div>

    <div class="card">
      <h2>Смяна на парола на потребител</h2>
      <form method="post">
        <?= mj_admin_csrf_field() ?>
        <input type="hidden" name="action" value="user_reset_password">
        <div class="grid g3">
          <div><label>User ID</label><input type="number" name="user_id" min="1" required></div>
          <div><label>Нова парола</label><input type="password" name="password" minlength="12" required autocomplete="new-password"></div>
          <div><label>Повтори</label><input type="password" name="password2" minlength="12" required autocomplete="new-password"></div>
        </div>
        <div class="row" style="margin-top:14px"><button class="btn" type="submit">Смени</button></div>
      </form>
      <p class="muted small" style="margin-top:10px">Само Owner може да управлява потребители.</p>
    </div>
    <?php
    mj_admin_footer();
}

function mj_admin_render(string $view): void {
    switch ($view) {
        case 'stats':     mj_admin_view_stats(); break;
        case 'profile':   mj_admin_view_profile(); break;
        case 'songs':     mj_admin_view_songs(); break;
        case 'playlists': mj_admin_view_playlists(); break;
        case 'downloads': mj_admin_view_downloads(); break;
        case 'sync':      mj_admin_view_sync(); break;
        case 'settings':  mj_admin_view_settings(); break;
        case 'security':  mj_admin_view_security(); break;
        case 'users':     mj_admin_view_users(); break;
        case 'audit':     mj_admin_view_audit(); break;
        case 'dashboard':
        default:          mj_admin_view_dashboard(); break;
    }
}
