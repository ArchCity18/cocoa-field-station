<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');

$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) { fail(500, 'Server setup incomplete. Copy config.example.php to config.php.'); }
$config = require $configPath;
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigins = $config['allowed_origins'] ?? [];
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    if ($origin !== '' && !in_array($origin, $allowedOrigins, true)) { http_response_code(403); exit; }
    http_response_code(204); exit;
}
try {
    $driver = (string)($config['db_driver'] ?? 'mysql');
    $dsn = trim((string)($config['db_dsn'] ?? ''));
    if ($dsn === '') {
        $dsn = $driver === 'pgsql'
            ? sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=require', $config['db_host'], (int)($config['db_port'] ?? 5432), $config['db_name'])
            : sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $config['db_host'], $config['db_name']);
    }
    $pdo = new PDO(
        $dsn,
        $config['db_user'], $config['db_password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );
    $isPostgres = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    $pdo->exec($isPostgres ? "SET TIME ZONE 'UTC'" : "SET time_zone = '+00:00'");
} catch (Throwable $e) { fail(500, 'Database unavailable. Check the private database configuration and required PDO driver.'); }

$path = isset($_GET['route']) ? '/' . trim((string)$_GET['route'], '/') : (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$apiPrefix = '/cocoa-security/api.php';
if (str_starts_with($path, $apiPrefix)) { $path = substr($path, strlen($apiPrefix)); }
$path = '/' . trim($path, '/');
$method = $_SERVER['REQUEST_METHOD'];
$body = json_decode(file_get_contents('php://input') ?: '{}', true);
if (!is_array($body)) { fail(400, 'Request body must be JSON.'); }

if ($method === 'GET' && $path === '/health') {
    echo json_encode(['ok' => true, 'service' => 'Cocoa Field Station security API']); exit;
}

if ($method === 'GET' && $path === '/public-config') {
    echo json_encode(['ok' => true, 'google_web_client_id' => (string)($config['google_web_client_id'] ?? ''), 'google_android_client_id' => (string)($config['google_android_client_id'] ?? ''), 'google_ios_client_id' => (string)($config['google_ios_client_id'] ?? '')]); exit;
}

if ($method === 'POST' && $path === '/register') {
    $name = trim((string)($body['name'] ?? ''));
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');
    if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || !preg_match('/^[\p{L}\p{M} .\'-]+$/u', $name)) { fail(422, 'Enter a valid name between 2 and 120 characters.'); }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fail(422, 'Enter a valid email address.'); }
    if (strlen($password) < 12 || strlen($password) > 1024) { fail(422, 'Use a password between 12 and 1024 characters.'); }
    // Without an email verification provider, only allow addresses explicitly
    // invited by a manager/administrator to create password accounts.
    $invite = $pdo->prepare('SELECT 1 FROM inputer_invites WHERE LOWER(email)=?');
    $invite->execute([$email]);
    if (!$invite->fetchColumn()) { fail(403, 'Password registration is invitation-only. Ask a manager to add your email first, or use verified Google sign-in.'); }
    $hash = password_hash($password . $config['pepper'], PASSWORD_ARGON2ID);
    try {
        $stmt = $pdo->prepare("INSERT INTO users (name,email,password_hash,role) VALUES (?,?,?,'inputer')");
        $stmt->execute([$name, $email, $hash]);
        $pdo->prepare('DELETE FROM inputer_invites WHERE email=?')->execute([$email]);
    } catch (PDOException $e) {
        if (in_array((string)$e->getCode(), ['23000', '23505'], true)) { fail(409, 'An account with that email already exists.'); }
        fail(500, 'Could not create the account.');
    }
    http_response_code(201); echo json_encode(['ok' => true, 'message' => 'Account created. Sign in, then connect your authenticator app.']); exit;
}

if ($method === 'POST' && $path === '/login') {
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');
    $stmt = $pdo->prepare('SELECT id,name,email,password_hash,role,totp_enabled FROM users WHERE email=? AND is_active=1');
    $stmt->execute([$email]); $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user || !password_verify($password . $config['pepper'], $user['password_hash'])) { fail(401, 'Email or password is incorrect.'); }
    start_totp_challenge($pdo, $config, $user);
}

if ($method === 'POST' && $path === '/google-login') {
    $idToken = (string)($body['id_token'] ?? '');
    if ($idToken === '' || strlen($idToken) > 10000) { fail(422, 'Google sign-in token is missing.'); }
    // Bound auth artifact growth during ordinary auth traffic without a cron job.
    if (random_int(1, 100) === 1) {
        $pdo->exec('DELETE FROM login_challenges WHERE created_at < ' . ($isPostgres ? "CURRENT_TIMESTAMP - INTERVAL '7 days'" : "DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 7 DAY)"));
        $pdo->exec('DELETE FROM api_tokens WHERE expires_at < ' . ($isPostgres ? "CURRENT_TIMESTAMP - INTERVAL '7 days'" : "DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 7 DAY)"));
    }
    try { $claims = verify_google_id_token($idToken, $config); }
    catch (Throwable $e) { fail(401, 'Google sign-in could not be verified. Try again.'); }
    $sub = (string)($claims->sub ?? ''); $email = strtolower((string)($claims->email ?? ''));
    $name = trim((string)($claims->name ?? 'Google user'));
    if ($sub === '' || $email === '' || empty($claims->email_verified)) { fail(401, 'Google did not provide a verified account.'); }
    $stmt = $pdo->prepare('SELECT id,name,email,role,totp_enabled FROM users WHERE google_sub=? AND is_active=1');
    $stmt->execute([$sub]); $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email=?'); $stmt->execute([$email]);
        if ($stmt->fetchColumn()) { fail(409, 'This email already has a password account. Sign in with its password first.'); }
        try {
            $stmt = $pdo->prepare("INSERT INTO users (name,email,password_hash,role,google_sub) VALUES (?,?,?,'inputer',?)");
            $stmt->execute([$name !== '' ? mb_substr($name, 0, 120) : 'Google user', $email, password_hash(bin2hex(random_bytes(32)) . $config['pepper'], PASSWORD_ARGON2ID), $sub]);
            $pdo->prepare('DELETE FROM inputer_invites WHERE email=?')->execute([$email]);
            $newUserId = generated_id($pdo, 'users');
            $user = ['id' => (int)$newUserId, 'name' => $name, 'email' => $email, 'role' => 'inputer', 'totp_enabled' => 0];
        } catch (PDOException $e) { fail(409, 'That Google account could not be linked.'); }
    }
    start_totp_challenge($pdo, $config, $user);
}

if ($method === 'POST' && $path === '/verify-totp') {
    $challengeId = filter_var($body['challenge_id'] ?? null, FILTER_VALIDATE_INT);
    $code = trim((string)($body['code'] ?? ''));
    if (!$challengeId || !preg_match('/^\d{6}$/', $code)) { fail(422, 'Enter the six-digit code.'); }
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT c.*,u.id AS uid,u.name,u.email,u.role,u.totp_secret_enc,u.totp_enabled FROM login_challenges c JOIN users u ON u.id=c.user_id WHERE c.id=? FOR UPDATE');
    $stmt->execute([$challengeId]); $challenge = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$challenge || $challenge['consumed_at'] !== null || strtotime($challenge['expires_at'] . ' UTC') < time() || (int)$challenge['attempts'] >= 5) {
        $pdo->rollBack(); fail(401, 'Code expired or attempts exceeded. Sign in again for a new code.');
    }
    $encryptedSecret = $challenge['purpose'] === 'totp_setup' ? $challenge['pending_totp_secret_enc'] : $challenge['totp_secret_enc'];
    $secret = $encryptedSecret ? decrypt_totp_secret($encryptedSecret, $config['pepper']) : '';
    if (!verify_totp($secret, $code)) {
        $pdo->prepare('UPDATE login_challenges SET attempts=attempts+1 WHERE id=?')->execute([$challengeId]);
        $pdo->commit(); fail(401, 'That verification code is incorrect.');
    }
    if ($challenge['purpose'] === 'totp_setup') {
        $pdo->prepare('UPDATE users SET totp_secret_enc=?,totp_enabled=1 WHERE id=?')->execute([$challenge['pending_totp_secret_enc'], $challenge['uid']]);
    }
    $pdo->prepare('UPDATE login_challenges SET consumed_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$challengeId]);
    $pdo->prepare("INSERT INTO login_audit_events(app_name,account_id,email) VALUES('expo',?,?)")
        ->execute([(string)$challenge['uid'], strtolower($challenge['email'])]);
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $pdo->prepare('INSERT INTO api_tokens (user_id,token_hash,expires_at) VALUES (?,?,?)')
        ->execute([$challenge['uid'], $tokenHash, gmdate('Y-m-d H:i:s', time() + 43200)]);
    $pdo->commit();
    echo json_encode(['ok' => true, 'token' => $token, 'user' => ['id' => (int)$challenge['uid'], 'name' => $challenge['name'], 'email' => $challenge['email'], 'role' => $challenge['role']]]); exit;
}

if ($method === 'GET' && $path === '/me') {
    $user = require_user($pdo); echo json_encode(['ok' => true, 'user' => $user]); exit;
}

if ($method === 'POST' && $path === '/logout') {
    $token = bearer_token();
    if ($token) { $pdo->prepare('DELETE FROM api_tokens WHERE token_hash=?')->execute([hash('sha256', $token)]); }
    echo json_encode(['ok' => true]); exit;
}


// Password recovery: a one-time token is emailed to the account holder.
// Only its SHA-256 hash is stored. The response is identical whether or
// not the email has a password account, so it cannot enumerate users.
// Google-linked accounts recover through Google, not a local password.
if ($method === 'POST' && $path === '/password/forgot') {
    $email = strtolower(trim((string)($body['email'] ?? '')));
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $stmt = $pdo->prepare('SELECT id,email FROM users WHERE email=? AND is_active=1 AND google_sub IS NULL');
        $stmt->execute([$email]); $account = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($account && !recovery_rate_limited($pdo, (int)$account['id'])) {
            create_recovery_token($pdo, $config, $account);
            admin_audit($pdo, null, 'password_recovery_requested', $email, 'expo');
        }
    }
    echo json_encode(['ok' => true, 'message' => 'If that email has a password account, a reset code is on its way. It expires soon and can be used once.']); exit;
}

if ($method === 'POST' && $path === '/password/reset') {
    $token = strtolower(trim((string)($body['token'] ?? '')));
    $password = (string)($body['password'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) { fail(422, 'Enter the reset code from your email.'); }
    if (strlen($password) < 12 || strlen($password) > 1024) { fail(422, 'Use a password between 12 and 1024 characters.'); }
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT t.id,t.user_id,u.email FROM password_reset_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=? AND t.consumed_at IS NULL AND t.expires_at>? AND u.is_active=1 FOR UPDATE');
    $stmt->execute([hash('sha256', $token), gmdate('Y-m-d H:i:s')]); $reset = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$reset) { $pdo->rollBack(); fail(401, 'That reset code is invalid or has expired. Request a new one.'); }
    $hash = password_hash($password . $config['pepper'], PASSWORD_ARGON2ID);
    $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([$hash, $reset['user_id']]);
    $pdo->prepare('UPDATE password_reset_tokens SET consumed_at=CURRENT_TIMESTAMP WHERE user_id=? AND consumed_at IS NULL')->execute([$reset['user_id']]);
    // A password change ends every existing API session for the account.
    $pdo->prepare('DELETE FROM api_tokens WHERE user_id=?')->execute([$reset['user_id']]);
    $pdo->commit();
    admin_audit($pdo, null, 'password_reset_completed', $reset['email'], 'expo');
    echo json_encode(['ok' => true, 'message' => 'Password updated. Sign in with your new password and authenticator code.']); exit;
}

// Super Admin (administrator role): platform counts and recovery actions.
// Account metadata only — password hashes, salts, the pepper and
// authenticator secrets are never returned by any endpoint.
if ($method === 'GET' && $path === '/admin/super/stats') {
    $user = require_user($pdo);
    require_role($user, ['administrator']);
    $cutoff = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
    $byRole = [];
    foreach ($pdo->query('SELECT role,COUNT(*) AS total FROM users GROUP BY role')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byRole[$row['role']] = (int)$row['total'];
    }
    $count = fn(string $sql, array $params = []) => (function () use ($pdo, $sql, $params) {
        $stmt = $pdo->prepare($sql); $stmt->execute($params); return (int)$stmt->fetchColumn();
    })();
    $stats = [
        'total_users' => $count('SELECT COUNT(*) FROM users'),
        'active_users' => $count('SELECT COUNT(*) FROM users WHERE is_active=1'),
        'inactive_users' => $count('SELECT COUNT(*) FROM users WHERE is_active=0'),
        'by_role' => $byRole,
        'totp_enabled' => $count('SELECT COUNT(*) FROM users WHERE totp_enabled=1'),
        'google_linked' => $count('SELECT COUNT(*) FROM users WHERE google_sub IS NOT NULL'),
        'pending_invites' => $count('SELECT COUNT(*) FROM inputer_invites'),
        'logins_last_7d' => $count('SELECT COUNT(*) FROM login_audit_events WHERE logged_in_at>?', [$cutoff]),
        'recovery_requests_last_7d' => $count('SELECT COUNT(*) FROM password_reset_tokens WHERE created_at>?', [$cutoff]),
    ];
    $audit = $pdo->query('SELECT actor_email,action,target_email,app_name,created_at FROM admin_audit_events ORDER BY created_at DESC,id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['ok' => true, 'stats' => $stats, 'audit' => $audit]); exit;
}

if ($method === 'POST' && $path === '/admin/super/recovery') {
    $user = require_user($pdo);
    require_role($user, ['administrator']);
    $email = strtolower(trim((string)($body['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fail(422, 'Choose a valid account email.'); }
    $stmt = $pdo->prepare('SELECT id,email,google_sub FROM users WHERE email=? AND is_active=1');
    $stmt->execute([$email]); $account = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$account) { fail(404, 'No active account matched that email.'); }
    if (!empty($account['google_sub'])) { fail(409, 'That account signs in with Google, so it has no local password to reset.'); }
    $sent = create_recovery_token($pdo, $config, $account);
    admin_audit($pdo, $user['email'], 'password_recovery_sent_by_admin', $email, 'expo');
    echo json_encode(['ok' => true, 'message' => $sent
        ? 'Reset code sent to the account holder. You will not see it.'
        : 'Reset code created, but email delivery is not configured on the server yet.']); exit;
}

if ($method === 'POST' && $path === '/admin/super/reset-totp') {
    $user = require_user($pdo);
    require_role($user, ['administrator']);
    $email = strtolower(trim((string)($body['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fail(422, 'Choose a valid account email.'); }
    $stmt = $pdo->prepare('SELECT id FROM users WHERE email=?');
    $stmt->execute([$email]); $accountId = $stmt->fetchColumn();
    if (!$accountId) { fail(404, 'No account matched that email.'); }
    // Lost-authenticator recovery: clear enrolment and end all sessions.
    // The user re-enrols on next sign-in after password/Google + identity.
    $pdo->prepare('UPDATE users SET totp_secret_enc=NULL,totp_enabled=0 WHERE id=?')->execute([$accountId]);
    $pdo->prepare('DELETE FROM api_tokens WHERE user_id=?')->execute([$accountId]);
    $pdo->prepare('DELETE FROM login_challenges WHERE user_id=?')->execute([$accountId]);
    admin_audit($pdo, $user['email'], 'authenticator_reset_by_admin', $email, 'expo');
    echo json_encode(['ok' => true, 'message' => 'Authenticator reset. The user will connect a new one at next sign-in.']); exit;
}


// Password-storage demonstration for the administrator: shows HOW
// credentials are stored, never the stored values. The example below
// is a fixed illustration, not any user's hash.
if ($method === 'GET' && $path === '/admin/super/password-storage') {
    $user = require_user($pdo);
    require_role($user, ['administrator']);
    $stmt = $pdo->query("SELECT COUNT(*) AS total,
        SUM(CASE WHEN google_sub IS NULL THEN 1 ELSE 0 END) AS password_accounts,
        SUM(CASE WHEN google_sub IS NOT NULL THEN 1 ELSE 0 END) AS google_accounts
        FROM users");
    $counts = $stmt->fetch(PDO::FETCH_ASSOC);
    echo json_encode(['ok' => true, 'storage' => [
        'algorithm' => 'Argon2id (PHP password_hash / password_verify)',
        'hash_location' => 'users.password_hash column — one encoded string per account',
        'salt' => 'Random and unique per password, generated by PHP and embedded inside the encoded hash string. There is no separate salt column, and the salt is not secret by itself.',
        'pepper' => 'A server-side secret in backend/config.php only. It is combined with the password before hashing, is never stored in the database, and is never returned by this API.',
        'example_format' => '$argon2id$v=19$m=65536,t=4,p=1$<base64-salt>$<base64-hash>',
        'example_parts' => [
            'argon2id' => 'algorithm',
            'v=19' => 'algorithm version',
            'm=65536,t=4,p=1' => 'cost parameters (memory KB, iterations, threads)',
            '<base64-salt>' => 'the unique per-password salt, stored here inside the string',
            '<base64-hash>' => 'the resulting hash — the password itself is never stored',
        ],
        'verification' => 'At sign-in, PHP re-hashes the entered password with the stored salt and the server pepper, then compares. A database leak alone does not reveal passwords, and without the pepper the hashes cannot be attacked offline.',
        'google_accounts' => 'Google-linked accounts have no user-chosen local password; Streamlit stores no password at all (Google OIDC).',
        'password_accounts' => (int)($counts['password_accounts'] ?? 0),
        'google_accounts_count' => (int)($counts['google_accounts'] ?? 0),
        'never_shown' => 'Real hashes, salts, the pepper and authenticator secrets are not displayed to any role, including the administrator.',
    ]]); exit;
}

// Backup status for the administrator. Backups are created by
// backend/backup.php (CLI / scheduled task), never over HTTP, and
// this endpoint returns metadata only — never backup contents,
// which contain password hashes.
if ($method === 'GET' && $path === '/admin/super/backups') {
    $user = require_user($pdo);
    require_role($user, ['administrator']);
    $dir = backup_directory($config);
    $manifestPath = $dir . DIRECTORY_SEPARATOR . 'last_backup.json';
    $last = is_file($manifestPath)
        ? json_decode((string)file_get_contents($manifestPath), true)
        : null;
    $files = [];
    foreach (glob($dir . DIRECTORY_SEPARATOR . 'cocoa-backup-*.sql*') ?: [] as $file) {
        $files[] = ['name' => basename($file), 'bytes' => filesize($file),
                    'modified_at' => gmdate('Y-m-d H:i:s', filemtime($file)) . ' UTC'];
    }
    usort($files, fn($a, $b) => strcmp($b['name'], $a['name']));
    echo json_encode(['ok' => true, 'backups' => [
        'directory_configured' => is_dir($dir),
        'retention' => max(1, (int)($config['backup_retention'] ?? 7)),
        'last_backup' => $last,
        'files' => array_slice($files, 0, 20),
        'how_to_schedule' => 'Run backend/backup.php daily from Windows Task Scheduler or cron. See README.',
    ]]); exit;
}

if ($method === 'GET' && $path === '/admin/users') {
    $user = require_user($pdo);
    require_role($user, ['manager','admin','administrator']);
    $canViewAccounts = in_array($user['role'], ['admin','administrator'], true);
    if ($canViewAccounts) {
        $idCast = $isPostgres ? 'CAST(u.id AS TEXT)' : 'CAST(u.id AS CHAR)';
        $users = $pdo->query("SELECT u.id,name,email,role,is_active,u.totp_enabled,(u.google_sub IS NOT NULL) AS google_linked,created_at,
            COALESCE(l.login_count,0) AS login_count,l.last_login_at
            FROM users u LEFT JOIN (
                SELECT account_id,COUNT(*) AS login_count,MAX(logged_in_at) AS last_login_at
                FROM login_audit_events WHERE app_name='expo' GROUP BY account_id
            ) l ON l.account_id={$idCast}
            ORDER BY u.created_at DESC")->fetchAll(PDO::FETCH_ASSOC);
    } else {
        // Managers can manage invitations, but cannot enumerate registered users.
        $users = [];
    }
    foreach ($users as &$account) { $account['is_active'] = (bool)$account['is_active']; $account['totp_enabled'] = (bool)($account['totp_enabled'] ?? false); $account['google_linked'] = (bool)($account['google_linked'] ?? false); }
    unset($account);
    $invites = $pdo->query('SELECT email,name,invited_by,created_at FROM inputer_invites ORDER BY created_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['ok' => true, 'users' => $users, 'invites' => $invites]); exit;
}

if ($method === 'GET' && $path === '/admin/login-audit') {
    $user = require_user($pdo);
    require_role($user, ['admin','administrator']);
    $stmt = $pdo->prepare("SELECT account_id,email,logged_in_at FROM login_audit_events
        WHERE app_name='expo' ORDER BY logged_in_at DESC,id DESC LIMIT ?");
    $stmt->bindValue(1, 100, PDO::PARAM_INT);
    $stmt->execute();
    echo json_encode(['ok' => true, 'events' => $stmt->fetchAll(PDO::FETCH_ASSOC)]); exit;
}

if ($method === 'POST' && $path === '/admin/inputers') {
    $user = require_user($pdo);
    require_role($user, ['manager','administrator']);
    $name = trim((string)($body['name'] ?? '')); $email = strtolower(trim((string)($body['email'] ?? '')));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 120) { fail(422, 'Enter a name between 2 and 120 characters.'); }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fail(422, 'Enter a valid email address.'); }
    $stmt = $pdo->prepare('SELECT 1 FROM users WHERE email=?'); $stmt->execute([$email]);
    if ($stmt->fetchColumn()) { fail(409, 'An account with that email already exists.'); }
    try {
        $stmt = $pdo->prepare('INSERT INTO inputer_invites(email,name,invited_by) VALUES(?,?,?)');
        $stmt->execute([$email,$name,(string)$user['id']]);
    } catch (PDOException $e) { if (in_array((string)$e->getCode(), ['23000', '23505'], true)) fail(409, 'An invitation for that email already exists.'); fail(500, 'Could not add the inputer.'); }
    echo json_encode(['ok' => true, 'message' => 'Inputer added. They can register using this Google/email address.']); exit;
}

if ($method === 'DELETE' && $path === '/admin/inputers') {
    $user = require_user($pdo);
    require_role($user, ['admin','administrator']);
    $email = strtolower(trim((string)($body['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fail(422, 'Choose a valid inputer email.'); }
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("UPDATE users SET is_active=0 WHERE email=? AND role='inputer' AND is_active=1"); $stmt->execute([$email]);
    $deleted = $stmt->rowCount() > 0;
    if ($deleted) {
        $stmt = $pdo->prepare('DELETE FROM api_tokens WHERE user_id=(SELECT id FROM users WHERE email=?)'); $stmt->execute([$email]);
    }
    if (!$deleted) { $stmt = $pdo->prepare('DELETE FROM inputer_invites WHERE email=?'); $stmt->execute([$email]); $deleted = $stmt->rowCount() > 0; }
    $pdo->commit();
    if (!$deleted) { fail(404, 'No inputer account or invitation matched that email.'); }
    echo json_encode(['ok' => true]); exit;
}

if ($method === 'GET' && $path === '/field/plots') {
    require_user($pdo);
    seed_field_workspace($pdo);
    $plots = $pdo->query('SELECT plot_id,description FROM field_plots ORDER BY plot_id')->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['ok' => true, 'plots' => $plots]); exit;
}

if ($method === 'GET' && $path === '/field/plot') {
    require_user($pdo);
    seed_field_workspace($pdo);
    $plotId = trim((string)($_GET['plot_id'] ?? 'Plot A'));
    $days = min(30, max(7, (int)($_GET['days'] ?? 14)));
    $stmt = $pdo->prepare('SELECT plot_id,description FROM field_plots WHERE plot_id=?');
    $stmt->execute([$plotId]); $plot = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$plot) { fail(404, 'Plot not found.'); }
    $enteredBySql = $isPostgres ? 'COALESCE(w.entered_by_email,u.email)' : 'u.email';
    $stmt = $pdo->prepare("SELECT w.observation_date AS date,w.rainfall_mm,w.humidity_pct,w.temp_c,w.days_since_last_spray,w.inspection_note,{$enteredBySql} AS entered_by FROM field_weather w LEFT JOIN users u ON u.id=w.entered_by WHERE w.plot_id=? ORDER BY w.observation_date DESC LIMIT ?");
    $stmt->bindValue(1, $plotId); $stmt->bindValue(2, $days, PDO::PARAM_INT); $stmt->execute();
    $observations = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
    foreach ($observations as &$row) { foreach (['rainfall_mm','humidity_pct','temp_c'] as $key) $row[$key] = (float)$row[$key]; $row['days_since_last_spray'] = (int)$row['days_since_last_spray']; }
    unset($row);
    $recent = array_slice($observations, -7); $count = count($recent);
    $summary = ['rainfall_7d_mm' => round(array_sum(array_column($recent, 'rainfall_mm')), 1),
        'humidity_7d_pct' => $count ? round(array_sum(array_column($recent, 'humidity_pct')) / $count) : 0,
        'temperature_7d_c' => $count ? round(array_sum(array_column($recent, 'temp_c')) / $count, 1) : 0,
        'latest_date' => $observations ? $observations[count($observations)-1]['date'] : null,
        'completeness_days' => $count];
    echo json_encode(['ok' => true, 'plot' => $plot, 'observations' => $observations, 'summary' => $summary]); exit;
}


if ($method === 'POST' && $path === '/field/recommendation') {
    $user = require_user($pdo);
    $plotId = trim((string)($body['plot_id'] ?? ''));
    $result = create_field_recommendation($pdo, (int)$user['id'], $plotId, $config);
    echo json_encode(['ok' => true, 'recommendation' => $result]); exit;
}

if ($method === 'POST' && $path === '/field/observation') {
    $user = require_user($pdo);
    require_role($user, ['inputer','manager','administrator']);
    $plotId = trim((string)($body['plot_id'] ?? '')); $date = trim((string)($body['date'] ?? ''));
    $rain = filter_var($body['rainfall_mm'] ?? null, FILTER_VALIDATE_FLOAT);
    $humidity = filter_var($body['humidity_pct'] ?? null, FILTER_VALIDATE_FLOAT);
    $temperature = filter_var($body['temp_c'] ?? null, FILTER_VALIDATE_FLOAT);
    $daysSince = filter_var($body['days_since_last_spray'] ?? null, FILTER_VALIDATE_INT);
    $note = trim((string)($body['inspection_note'] ?? ''));
    $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$dateObject || $dateObject->format('Y-m-d') !== $date || $date > gmdate('Y-m-d')) { fail(422, 'Enter a valid observation date that is not in the future.'); }
    if ($rain === false || $rain < 0 || $rain > 1000 || $humidity === false || $humidity < 0 || $humidity > 100 || $temperature === false || $temperature < -20 || $temperature > 60 || $daysSince === false || $daysSince < 0 || $daysSince > 3650 || mb_strlen($note) > 500) { fail(422, 'Check the rainfall, humidity, temperature, spray interval, and note values.'); }
    $stmt = $pdo->prepare('SELECT 1 FROM field_plots WHERE plot_id=?'); $stmt->execute([$plotId]);
    if (!$stmt->fetchColumn()) { fail(404, 'Choose a valid plot.'); }
    try {
        $stmt = $pdo->prepare('INSERT INTO field_weather(plot_id,observation_date,rainfall_mm,humidity_pct,temp_c,days_since_last_spray,inspection_note,entered_by) VALUES(?,?,?,?,?,?,?,?)');
        $stmt->execute([$plotId,$date,$rain,$humidity,$temperature,$daysSince,$note !== '' ? mb_substr($note,0,500) : null,$user['id']]);
    } catch (PDOException $e) { if ($e->getCode() === '23000') fail(409, 'An observation already exists for this plot and date.'); fail(500, 'Could not save the observation.'); }
    echo json_encode(['ok' => true]); exit;
}

if ($method === 'POST' && $path === '/field/decision') {
    $user = require_user($pdo);
    $decisionId = filter_var($body['decision_id'] ?? null, FILTER_VALIDATE_INT);
    $action = (string)($body['action'] ?? ''); $reason = trim((string)($body['reason'] ?? ''));
    if (!$decisionId || !in_array($action, ['spray','wait','inspect'], true)) { fail(422, 'Select a valid field decision.'); }
    $stmt = $pdo->prepare('SELECT recommendation,human_decision FROM field_decisions WHERE id=? AND user_id=?');
    $stmt->execute([$decisionId, $user['id']]); $decision = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$decision) { fail(404, 'Decision not found.'); }
    if ($decision['human_decision'] !== null) { fail(409, 'This decision has already been recorded.'); }
    if ($action !== $decision['recommendation'] && mb_strlen($reason) < 3) { fail(422, 'Add a short reason when you change the suggestion.'); }
    $stmt = $pdo->prepare('UPDATE field_decisions SET human_decision=?,human_reason=? WHERE id=? AND user_id=? AND human_decision IS NULL');
    $stmt->execute([$action, $reason !== '' ? mb_substr($reason,0,1000) : null, $decisionId, $user['id']]);
    echo json_encode(['ok' => true]); exit;
}

    if ($method === 'GET' && $path === '/field/journal') {
    require_user($pdo);
    $plotId = trim((string)($_GET['plot_id'] ?? ''));
    $status = (string)($_GET['status'] ?? 'all');
    $growerNameSql = $isPostgres ? 'COALESCE(u.name,d.entered_by_email)' : 'u.name';
    $sql = "SELECT d.id,d.plot_id,d.created_at,d.risk_bucket,d.recommendation,d.rationale,d.evidence_json,d.confidence,d.gated,d.human_decision,d.human_reason,{$growerNameSql} AS grower_name FROM field_decisions d LEFT JOIN users u ON u.id=d.user_id WHERE 1=1";
    $params = [];
    if ($plotId !== '' && $plotId !== 'All plots') { $sql .= ' AND d.plot_id=?'; $params[] = $plotId; }
    if ($status === 'pending') $sql .= ' AND d.human_decision IS NULL';
    elseif ($status === 'recorded') $sql .= ' AND d.human_decision IS NOT NULL';
    $sql .= ' ORDER BY d.created_at DESC LIMIT 100';
    $stmt = $pdo->prepare($sql); $stmt->execute($params); $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) { $row['id'] = (int)$row['id']; $row['confidence'] = (float)$row['confidence']; $row['gated'] = (bool)$row['gated']; $row['evidence'] = json_decode((string)$row['evidence_json'], true) ?: []; unset($row['evidence_json']); }
    unset($row);
    echo json_encode(['ok' => true, 'decisions' => $rows]); exit;
}

if ($method === 'GET' && $path === '/field/summary') {
    $user = require_user($pdo);
    $total = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    echo json_encode(['ok' => true, 'message' => 'User workspace', 'signed_in_as' => $user['name'], 'account_count' => $total]); exit;
}

function seed_field_workspace(PDO $pdo): void {
    $plots = ['Plot A' => 'Rising rain and humidity', 'Plot B' => 'Recent gaps in observations', 'Plot C' => 'Middle-range conditions'];
    $isPostgres = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    $insertPlot = $pdo->prepare($isPostgres
        ? 'INSERT INTO field_plots(plot_id,description) VALUES(?,?) ON CONFLICT(plot_id) DO NOTHING'
        : 'INSERT IGNORE INTO field_plots(plot_id,description) VALUES(?,?)');
    foreach ($plots as $id => $description) $insertPlot->execute([$id,$description]);
    $insertWeather = $pdo->prepare($isPostgres
        ? 'INSERT INTO field_weather(plot_id,observation_date,rainfall_mm,humidity_pct,temp_c,days_since_last_spray,inspection_note) VALUES(?,?,?,?,?,?,?) ON CONFLICT(plot_id,observation_date) DO NOTHING'
        : 'INSERT IGNORE INTO field_weather(plot_id,observation_date,rainfall_mm,humidity_pct,temp_c,days_since_last_spray,inspection_note) VALUES(?,?,?,?,?,?,?)');
    foreach ($plots as $plot => $_description) {
        // Attempt the current 30-day simulated window on each workspace load.
        // Conflicts preserve existing field records, while advancing dates keep
        // the demo from becoming stale after its first month.
        for ($ago = 29; $ago >= 0; $ago--) {
            if ($plot === 'Plot B' && in_array($ago, [1,3,5,6], true)) continue;
            $step = 29 - $ago; $n1 = (sin(($step + 1) * 12.9898 + ord($plot[5])) + 1) / 2; $n2 = (sin(($step + 1) * 78.233 + ord($plot[5]) * 0.7) + 1) / 2;
            if ($plot === 'Plot A') { $rain = 2 + $step * 0.25 + $n1 * 1.8; $humidity = min(96, 68 + $step * 0.72 + $n2 * 4); $since = 22 + $ago; }
            elseif ($plot === 'Plot B') { $rain = $n1 * 5; $humidity = 70 + $n2 * 12; $since = 18 + $ago; }
            else { $rain = 2.5 + $n1 * 3; $humidity = 79 + $n2 * 9; $since = 20 + $ago; }
            $temp = 23 + $n1 * 7; $date = gmdate('Y-m-d', time() - $ago * 86400);
            $note = $step % 8 === 0 ? 'Routine simulated field observation.' : null;
            $insertWeather->execute([$plot,$date,round($rain,1),round($humidity,1),round($temp,1),$since,$note]);
        }
    }
}

function create_field_recommendation(PDO $pdo, int $userId, string $plotId, array $config = []): array {
    $stmt = $pdo->prepare('SELECT observation_date AS date,rainfall_mm,humidity_pct,temp_c,days_since_last_spray FROM field_weather WHERE plot_id=? ORDER BY observation_date DESC LIMIT 7');
    $stmt->execute([$plotId]); $days = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
    if (!$days) fail(404, 'Plot observations are not available.');
    $count = count($days); $rain = array_sum(array_map(fn($r)=>(float)$r['rainfall_mm'],$days)); $humidity = array_sum(array_map(fn($r)=>(float)$r['humidity_pct'],$days))/$count; $since = (int)$days[$count-1]['days_since_last_spray'];
    if ($rain >= 50 && $humidity >= 90) { $bucket = 'high'; $suggestion = $since >= 14 ? 'spray' : 'inspect'; }
    elseif ($rain >= 25 || $humidity >= 82) { $bucket = 'medium'; $suggestion = 'inspect'; }
    else { $bucket = 'low'; $suggestion = 'wait'; }
    $model = request_field_model_recommendation($config, $plotId, $days, $bucket, $suggestion);
    $engine = $model ? 'llm' : 'rules';
    $confidence = round(($count / 7) * ($model ? ($model['action'] === $suggestion ? 1 : 0.75) : 1), 3);
    $gated = $confidence < 0.7;
    $action = $gated ? 'inspect' : ($model['action'] ?? $suggestion);
    $evidence = ['Data completeness: ' . $count . '/7 observations', 'Placeholder rule bucket: ' . $bucket . ' (' . $suggestion . ')', '7-day rainfall: ' . round($rain,1) . ' mm', 'Average humidity: ' . round($humidity) . '%'];
    $rationale = $model
        ? $model['rationale'] . ' This is an AI-generated advisory based on simulated/entered observations; thresholds and advice need agronomy review.'
        : 'Rule-based suggestion from simulated plot observations. Thresholds are illustrative placeholders and need agronomy review. A grower must review the evidence and record the decision; the app never acts on the plot.';
    if ($model) $evidence[] = 'Model suggestion: ' . $model['action'] . '; rule comparison: ' . ($model['action'] === $suggestion ? 'agrees' : 'differs');
    $stmt = $pdo->prepare('INSERT INTO field_decisions(user_id,plot_id,risk_bucket,recommendation,rationale,evidence_json,confidence,gated) VALUES(?,?,?,?,?,?,?,?)');
    $stmt->execute([$userId,$plotId,$bucket,$action,$rationale,json_encode($evidence),$confidence,(int)$gated]);
    $decisionId = generated_id($pdo, 'field_decisions');
    return ['id'=>(int)$decisionId,'plot_id'=>$plotId,'risk_bucket'=>$bucket,'action'=>$action,'engine'=>$engine,'rationale'=>$rationale,'evidence'=>$evidence,'confidence'=>$confidence,'gated'=>$gated,'pending'=>true,'human_decision'=>null,'human_reason'=>null,'ts'=>gmdate(DATE_ATOM)];
}

/** Optional OpenAI-compatible model call. Empty/misconfigured settings use rules. */
function request_field_model_recommendation(array $config, string $plotId, array $days, string $risk, string $ruleAction): ?array {
    $baseUrl = trim((string)($config['llm_base_url'] ?? ''));
    $model = trim((string)($config['llm_model'] ?? ''));
    $apiKey = trim((string)($config['llm_api_key'] ?? ''));
    if (empty($config['llm_enabled']) || $baseUrl === '' || $model === '' || !function_exists('curl_init')) return null;

    $endpoint = rtrim($baseUrl, '/');
    if (!str_ends_with($endpoint, '/chat/completions')) $endpoint .= '/chat/completions';
    $payload = [
        'model' => $model,
        'temperature' => 0.1,
        'max_tokens' => 350,
        'messages' => [
            ['role' => 'system', 'content' => 'You are a cautious cocoa field decision-support assistant. Return only JSON with keys action (spray, wait, or inspect) and rationale (brief string). Do not claim certainty. This is advisory only; a human grower decides.'],
            ['role' => 'user', 'content' => json_encode(['plot_id'=>$plotId,'observations'=>$days,'placeholder_risk_bucket'=>$risk,'rule_suggestion'=>$ruleAction], JSON_UNESCAPED_SLASHES)],
        ],
    ];
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($apiKey !== '') $headers[] = 'Authorization: Bearer ' . $apiKey;
    $curl = curl_init($endpoint);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if (!is_string($raw) || $status < 200 || $status >= 300) return null;
    $response = json_decode($raw, true);
    $content = $response['choices'][0]['message']['content'] ?? null;
    if (!is_string($content)) return null;
    $content = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($content));
    $advice = json_decode($content, true);
    if (!is_array($advice)) return null;
    $action = $advice['action'] ?? '';
    $rationale = trim((string)($advice['rationale'] ?? ''));
    if (!in_array($action, ['spray','wait','inspect'], true) || $rationale === '') return null;
    return ['action'=>$action, 'rationale'=>mb_substr($rationale, 0, 1200)];
}

fail(404, 'Endpoint not found.');

function bearer_token(): ?string {
    // Apache/XAMPP may expose Authorization under a redirected server key,
    // and some SAPIs only provide it through getallheaders().
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string)$name, 'Authorization') === 0) {
                $header = (string)$value;
                break;
            }
        }
    }
    if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $header, $match)) return null;
    return $match[1];
}

function generated_id(PDO $pdo, string $table): int {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
        return (int)$pdo->lastInsertId();
    }
    $sequences = [
        'users' => "SELECT currval(pg_get_serial_sequence('public.users', 'id'))",
        'login_challenges' => "SELECT currval(pg_get_serial_sequence('public.login_challenges', 'id'))",
        'field_decisions' => "SELECT currval(pg_get_serial_sequence('public.field_decisions', 'id'))",
    ];
    if (!isset($sequences[$table])) {
        throw new InvalidArgumentException('Unknown generated ID table.');
    }
    return (int)$pdo->query($sequences[$table])->fetchColumn();
}

function require_user(PDO $pdo): array {
    $token = bearer_token(); if (!$token) fail(401, 'Sign in required.');
    $stmt = $pdo->prepare('SELECT u.id,u.name,u.email,u.role FROM api_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=? AND t.expires_at>? AND u.is_active=1');
    $stmt->execute([hash('sha256', $token), gmdate('Y-m-d H:i:s')]); $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) fail(401, 'Session expired. Sign in again.');
    $user['id'] = (int)$user['id']; return $user;
}

function require_role(array $user, array $roles): void {
    if (!in_array($user['role'] ?? '', $roles, true)) { fail(403, 'Your role is not allowed to perform this action.'); }
}

function start_totp_challenge(PDO $pdo, array $config, array $user): never {
    $setup = empty($user['totp_enabled']);
    $secret = $setup ? base32_encode(random_bytes(20)) : null;
    $pending = $setup ? encrypt_totp_secret($secret, $config['pepper']) : null;
    $stmt = $pdo->prepare('INSERT INTO login_challenges (user_id,code_hash,expires_at,purpose,pending_totp_secret_enc) VALUES (?,?,?,?,?)');
    $stmt->execute([$user['id'], hash_hmac('sha256', bin2hex(random_bytes(32)), $config['pepper']), gmdate('Y-m-d H:i:s', time() + 600), $setup ? 'totp_setup' : 'totp_login', $pending]);
    $challengeId = generated_id($pdo, 'login_challenges');
    $response = ['ok' => true, 'challenge_id' => (int)$challengeId, 'setup_required' => $setup];
    if ($setup) {
        $label = rawurlencode('Cocoa Field Station:' . $user['email']);
        $response['secret'] = $secret;
        $response['otpauth_uri'] = 'otpauth://totp/' . $label . '?secret=' . $secret . '&issuer=Cocoa%20Field%20Station&algorithm=SHA1&digits=6&period=30';
    }
    echo json_encode($response); exit;
}

function base32_encode(string $data): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = '';
    foreach (str_split($data) as $char) $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
    $out = ''; foreach (str_split($bits, 5) as $chunk) $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}

function base32_decode(string $value): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = '';
    foreach (str_split(strtoupper(rtrim($value, '='))) as $char) { $n = strpos($alphabet, $char); if ($n === false) throw new RuntimeException('Invalid secret'); $bits .= str_pad(decbin($n), 5, '0', STR_PAD_LEFT); }
    $out = ''; foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

function verify_totp(string $secret, string $code): bool {
    if ($secret === '' || !preg_match('/^\d{6}$/', $code)) return false;
    $key = base32_decode($secret); $counter = (int)floor(time() / 30);
    for ($offset = -1; $offset <= 1; $offset++) {
        $binary = pack('N2', 0, $counter + $offset); $hash = hash_hmac('sha1', $binary, $key, true); $index = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$index]) & 0x7f) << 24) | ((ord($hash[$index + 1]) & 0xff) << 16) | ((ord($hash[$index + 2]) & 0xff) << 8) | (ord($hash[$index + 3]) & 0xff);
        if (hash_equals(str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT), $code)) return true;
    }
    return false;
}

function totp_key(string $pepper): string { return hash('sha256', 'cocoa-field-station:totp:' . $pepper, true); }
function encrypt_totp_secret(string $secret, string $pepper): string {
    $iv = random_bytes(12); $tag = ''; $cipher = openssl_encrypt($secret, 'aes-256-gcm', totp_key($pepper), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) throw new RuntimeException('Encryption failed'); return base64_encode($iv . $tag . $cipher);
}
function decrypt_totp_secret(string $stored, string $pepper): string {
    $raw = base64_decode($stored, true); if ($raw === false || strlen($raw) < 29) return '';
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', totp_key($pepper), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? '' : $plain;
}

function verify_google_id_token(string $token, array $config): object {
    $clientIds = array_values(array_filter([$config['google_web_client_id'] ?? '', $config['google_android_client_id'] ?? '', $config['google_ios_client_id'] ?? '']));
    if (!$clientIds) throw new RuntimeException('Google OAuth clients not configured.');
    $cacheFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cocoa-google-jwks.json';
    $jwks = is_file($cacheFile) && filemtime($cacheFile) > time() - 3600 ? json_decode((string)file_get_contents($cacheFile), true) : null;
    if (!$jwks) {
        $ctx = stream_context_create(['http' => ['timeout' => 5, 'header' => "Accept: application/json\r\n"]]);
        $raw = @file_get_contents('https://www.googleapis.com/oauth2/v3/certs', false, $ctx);
        $jwks = $raw ? json_decode($raw, true) : null;
        if (!is_array($jwks)) throw new RuntimeException('Google verification keys unavailable.');
        @file_put_contents($cacheFile, json_encode($jwks), LOCK_EX);
    }
    $parts = explode('.', $token);
    if (count($parts) !== 3) throw new RuntimeException('Malformed Google token.');
    $header = json_decode(base64url_decode($parts[0]), true);
    $claimsArray = json_decode(base64url_decode($parts[1]), true);
    $signature = base64url_decode($parts[2]);
    if (!is_array($header) || ($header['alg'] ?? '') !== 'RS256' || !is_array($claimsArray)) throw new RuntimeException('Invalid Google token format.');
    $jwk = null;
    foreach (($jwks['keys'] ?? []) as $candidate) if (($candidate['kid'] ?? '') === ($header['kid'] ?? '') && ($candidate['kty'] ?? '') === 'RSA') { $jwk = $candidate; break; }
    if (!$jwk) throw new RuntimeException('Google signing key not recognized.');
    $key = openssl_pkey_get_public(rsa_jwk_pem($jwk));
    if (!$key || openssl_verify($parts[0] . '.' . $parts[1], $signature, $key, OPENSSL_ALGO_SHA256) !== 1) throw new RuntimeException('Google token signature invalid.');
    $audiences = (array)($claimsArray['aud'] ?? []);
    if (!array_intersect($clientIds, $audiences) || !in_array($claimsArray['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true) || ($claimsArray['exp'] ?? 0) < time() || ($claimsArray['iat'] ?? PHP_INT_MAX) > time() + 60) throw new RuntimeException('Invalid Google token claims.');
    $claims = (object)$claimsArray;
    return $claims;
}

function base64url_decode(string $value): string {
    $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
    if ($decoded === false) throw new RuntimeException('Invalid base64url value.');
    return $decoded;
}

function der_length(int $length): string {
    if ($length < 128) return chr($length);
    $bytes = ''; while ($length > 0) { $bytes = chr($length & 0xff) . $bytes; $length >>= 8; }
    return chr(0x80 | strlen($bytes)) . $bytes;
}
function der_element(int $tag, string $data): string { return chr($tag) . der_length(strlen($data)) . $data; }
function der_integer(string $value): string {
    $value = ltrim($value, "\0"); if ($value === '' || (ord($value[0]) & 0x80)) $value = "\0" . $value;
    return der_element(0x02, $value);
}
function rsa_jwk_pem(array $jwk): string {
    $modulus = base64url_decode((string)($jwk['n'] ?? '')); $exponent = base64url_decode((string)($jwk['e'] ?? ''));
    if ($modulus === '' || $exponent === '') throw new RuntimeException('Invalid Google RSA key.');
    $rsa = der_element(0x30, der_integer($modulus) . der_integer($exponent));
    $algorithm = hex2bin('300d06092a864886f70d0101010500');
    $spki = der_element(0x30, $algorithm . der_element(0x03, "\0" . $rsa));
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}


function admin_audit(PDO $pdo, ?string $actorEmail, string $action, ?string $targetEmail, string $appName): void {
    try {
        $pdo->prepare('INSERT INTO admin_audit_events(actor_email,action,target_email,app_name) VALUES(?,?,?,?)')
            ->execute([$actorEmail, $action, $targetEmail, $appName]);
    } catch (Throwable $e) { /* Audit must never break authentication flows. */ }
}

function recovery_rate_limited(PDO $pdo, int $userId): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM password_reset_tokens WHERE user_id=? AND created_at>?');
    $stmt->execute([$userId, gmdate('Y-m-d H:i:s', time() - 3600)]);
    return (int)$stmt->fetchColumn() >= 3;
}

function create_recovery_token(PDO $pdo, array $config, array $account): bool {
    $ttl = max(5, min(120, (int)($config['recovery_ttl_minutes'] ?? 30)));
    $token = bin2hex(random_bytes(32));
    // Only the newest code works.
    $pdo->prepare('UPDATE password_reset_tokens SET consumed_at=CURRENT_TIMESTAMP WHERE user_id=? AND consumed_at IS NULL')
        ->execute([$account['id']]);
    $pdo->prepare('INSERT INTO password_reset_tokens(user_id,token_hash,expires_at) VALUES(?,?,?)')
        ->execute([$account['id'], hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + $ttl * 60)]);
    return send_recovery_email($config, (string)$account['email'], $token, $ttl);
}

function send_recovery_email(array $config, string $email, string $token, int $ttlMinutes): bool {
    $delivery = (string)($config['recovery_delivery'] ?? 'mail');
    if ($delivery === 'log') {
        // Local development only: the code goes to the server log, never
        // to an API response or an admin screen.
        error_log('[cocoa-field-station] Password reset code for ' . $email . ': ' . $token);
        return true;
    }
    $from = trim((string)($config['mail_from'] ?? ''));
    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) return false;
    $base = rtrim(trim((string)($config['app_base_url'] ?? '')), '/');
    $link = $base !== '' ? "\nOpen the app and choose \"Forgot password\", or use this link:\n{$base}/?reset_token={$token}\n" : '';
    $body = "A password reset was requested for your Cocoa Field Station account.\n\n"
        . "Reset code: {$token}\n{$link}\n"
        . "The code expires in {$ttlMinutes} minutes and can be used once. "
        . "If you did not request this, ignore this email — your password has not changed.";
    $headers = 'From: Cocoa Field Station <' . $from . ">\r\nContent-Type: text/plain; charset=utf-8";
    return @mail($email, 'Cocoa Field Station password reset code', $body, $headers);
}

function backup_directory(array $config): string {
    $dir = trim((string)($config['backup_dir'] ?? ''));
    return $dir !== '' ? $dir : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'backups';
}

function fail(int $status, string $message): never {
    http_response_code($status); echo json_encode(['ok' => false, 'error' => $message]); exit;
}
