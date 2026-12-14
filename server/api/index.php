<?php
// OutMark influencer platform API: everything the pages used Supabase for, on this server's own MySQL.
// One endpoint, ?a=<action>. JSON in, JSON out. Login = httpOnly session cookie.
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$CFG = require __DIR__ . '/config.php';
const COLS = ['campaigns', 'library', 'settings'];
const FIN_COLS = ['camps', 'banks', 'months', 'settings'];
const ROLES = ['admin', 'member', 'viewer'];
const USER_RE = '/^[a-z0-9][a-z0-9._-]{2,29}$/';
const SESSION_DAYS = 30;
const COOKIE = 'inf_s';

function out($data, int $code = 200): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function fail(string $msg, int $code = 400, string $err = ''): void { out(['error' => ['message' => $msg, 'code' => $err ?: (string)$code]], $code); }

set_exception_handler(function (Throwable $e) {
  error_log('inf-api: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
  fail('server error', 500);
});

function db(): PDO {
  static $pdo = null; global $CFG;
  if ($pdo) return $pdo;
  $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=' . $CFG['db_name'] . ';charset=utf8mb4', $CFG['db_user'], $CFG['db_pass'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
  migrate($pdo);
  return $pdo;
}

function migrate(PDO $pdo): void {
  $v = (int)($pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'inf_meta'")->fetchColumn());
  if ($v) { $ver = (int)$pdo->query("SELECT v FROM inf_meta WHERE k = 'schema'")->fetchColumn(); if ($ver >= 2) return; }
  $pdo->exec("CREATE TABLE IF NOT EXISTS inf_meta (k VARCHAR(40) PRIMARY KEY, v BIGINT NOT NULL DEFAULT 0) ENGINE=InnoDB");
  $pdo->exec("CREATE TABLE IF NOT EXISTS inf_users (
    username VARCHAR(30) PRIMARY KEY, role VARCHAR(10) NOT NULL DEFAULT 'viewer', pass_hash VARCHAR(255) NULL,
    added_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3), added_by VARCHAR(30) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS inf_sessions (
    token_hash CHAR(64) PRIMARY KEY, username VARCHAR(30) NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL,
    INDEX (username)) ENGINE=InnoDB");
  $pdo->exec("CREATE TABLE IF NOT EXISTS inf_docs (
    collection VARCHAR(20) NOT NULL, id VARCHAR(120) NOT NULL, data LONGTEXT NOT NULL,
    updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3), updated_by VARCHAR(30) NULL,
    PRIMARY KEY (collection, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS inf_links (
    id VARCHAR(12) PRIMARY KEY, camp_id VARCHAR(120) NOT NULL, link_key VARCHAR(40) NOT NULL, pin_hash VARCHAR(255) NOT NULL,
    offer LONGTEXT NOT NULL, fails INT NOT NULL DEFAULT 0, scope VARCHAR(10) NOT NULL DEFAULT 'client',
    created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3), created_by VARCHAR(80) NULL, INDEX (camp_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS inf_files (
    path VARCHAR(255) PRIMARY KEY, mime VARCHAR(100) NOT NULL, size INT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_by VARCHAR(30) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS inf_hits (
    hk CHAR(64) PRIMARY KEY, n INT NOT NULL, since DATETIME NOT NULL) ENGINE=InnoDB");
  $pdo->exec("INSERT IGNORE INTO inf_users (username, role, added_by) VALUES ('admin', 'admin', 'setup')");
  foreach (COLS as $c) $pdo->exec("INSERT IGNORE INTO inf_meta (k, v) VALUES ('ver:$c', 1)");
  // v2: the finance page (finance.html) with its own accounts and data, apart from the influencer team
  $pdo->exec("CREATE TABLE IF NOT EXISTS inf_fin_users (
    username VARCHAR(30) PRIMARY KEY, role VARCHAR(10) NOT NULL DEFAULT 'member', pass_hash VARCHAR(255) NULL,
    added_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3), added_by VARCHAR(30) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("CREATE TABLE IF NOT EXISTS inf_fin_sessions (
    token_hash CHAR(64) PRIMARY KEY, username VARCHAR(30) NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL,
    INDEX (username)) ENGINE=InnoDB");
  $pdo->exec("CREATE TABLE IF NOT EXISTS inf_fin_docs (
    collection VARCHAR(20) NOT NULL, id VARCHAR(120) NOT NULL, data LONGTEXT NOT NULL,
    updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3), updated_by VARCHAR(30) NULL,
    PRIMARY KEY (collection, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $pdo->exec("INSERT IGNORE INTO inf_fin_users (username, role, added_by) VALUES ('admin', 'admin', 'setup')");
  foreach (FIN_COLS as $c) $pdo->exec("INSERT IGNORE INTO inf_meta (k, v) VALUES ('fver:$c', 1)");
  $pdo->exec("INSERT INTO inf_meta (k, v) VALUES ('schema', 2) ON DUPLICATE KEY UPDATE v = 2");
}

// ---------- helpers ----------
function body(): array {
  static $b = null; if ($b !== null) return $b;
  $raw = file_get_contents('php://input') ?: '';
  if (strlen($raw) > 12 * 1024 * 1024) fail('too large', 413);
  $b = $raw === '' ? [] : json_decode($raw, true);
  if (!is_array($b)) fail('bad json');
  return $b;
}
function str($v, int $max = 100000): string { return is_string($v) ? mb_substr($v, 0, $max) : (is_numeric($v) ? (string)$v : ''); }
function now3(): string { return (new DateTime())->format('Y-m-d H:i:s.v'); }
function ip(): string { return $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0'; }
function bump(string $col): void { db()->prepare("UPDATE inf_meta SET v = v + 1 WHERE k = ?")->execute(['ver:' . $col]); }

// simple fixed-window limiter: max $n per $sec for this key
function limit(string $what, int $n, int $sec): void {
  $k = hash('sha256', $what . '|' . ip());
  $p = db();
  $r = $p->prepare("SELECT n, since FROM inf_hits WHERE hk = ?"); $r->execute([$k]); $row = $r->fetch();
  if ($row && strtotime($row['since']) > time() - $sec) {
    if ($row['n'] >= $n) fail('rate limit: too many attempts', 429, 'rate');
    $p->prepare("UPDATE inf_hits SET n = n + 1 WHERE hk = ?")->execute([$k]);
  } else {
    $p->prepare("REPLACE INTO inf_hits (hk, n, since) VALUES (?, 1, NOW())")->execute([$k]);
  }
  if (random_int(1, 200) === 1) $p->exec("DELETE FROM inf_hits WHERE since < NOW() - INTERVAL 1 DAY");
}

function sessCookie(string $val, int $exp): void {
  setcookie(COOKIE, $val, ['expires' => $exp, 'path' => '/influencers-offer/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
}
function me(): ?array {
  static $me = false; if ($me !== false) return $me;
  $t = $_COOKIE[COOKIE] ?? '';
  $me = null;
  if (!preg_match('/^[A-Za-z0-9_-]{40,60}$/', $t)) return null;
  $q = db()->prepare("SELECT u.username, u.role FROM inf_sessions s JOIN inf_users u ON u.username = s.username WHERE s.token_hash = ? AND s.expires_at > NOW() AND u.pass_hash IS NOT NULL");
  $q->execute([hash('sha256', $t)]);
  $me = $q->fetch() ?: null;
  return $me;
}
function need(string ...$roles): array {
  $m = me();
  if (!$m) fail('not signed in', 401, 'auth');
  if ($roles && !in_array($m['role'], $roles, true)) fail('not allowed', 403, '42501');
  return $m;
}
function newSession(string $user): void {
  $t = rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '=');
  db()->prepare("INSERT INTO inf_sessions (token_hash, username, created_at, expires_at) VALUES (?, ?, NOW(), NOW() + INTERVAL " . SESSION_DAYS . " DAY)")
    ->execute([hash('sha256', $t), $user]);
  sessCookie($t, time() + SESSION_DAYS * 86400);
  if (random_int(1, 50) === 1) db()->exec("DELETE FROM inf_sessions WHERE expires_at < NOW()");
}
function needsSetup(): bool {
  return !(int)db()->query("SELECT COUNT(*) FROM inf_users WHERE role = 'admin' AND pass_hash IS NOT NULL")->fetchColumn();
}
function hashPass(string $p): string { return password_hash($p, PASSWORD_BCRYPT); }
function isBank(string $col, string $id): bool { return $col === 'settings' && str_starts_with($id, 'bank|'); }
function jsonText($v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
function rid(string $prefix, int $n = 14): string { $a = 'abcdefghijklmnopqrstuvwxyz0123456789'; $s = $prefix; for ($i = 0; $i < $n; $i++) $s .= $a[random_int(0, 35)]; return $s; }
function insertDoc(string $col, string $id, array $data, ?string $by): bool {
  $q = db()->prepare("INSERT IGNORE INTO inf_docs (collection, id, data, updated_at, updated_by) VALUES (?, ?, ?, ?, ?)");
  $q->execute([$col, $id, jsonText($data), now3(), $by]);
  if ($q->rowCount()) { bump($col); return true; }
  return false;
}

// the one-time import is posted from the Supabase dashboard tab, and only while config has an import token
if (($_GET['a'] ?? '') === 'import' && (string)($CFG['import_token'] ?? '') !== '') {
  header('Access-Control-Allow-Origin: https://supabase.com');
  header('Access-Control-Allow-Methods: POST');
  header('Access-Control-Allow-Headers: Content-Type, X-Import, X-Inf');
  if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }
}
// same-origin guard for writes (the cookie is SameSite=Strict too)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_SERVER['HTTP_X_INF'] ?? '') !== '1') fail('bad request', 400);

$a = $_GET['a'] ?? '';
switch ($a) {

// ---------- auth ----------
case 'state':
  $m = me();
  out(['setup' => needsSetup(), 'me' => $m]);

case 'login': {
  limit('login', 10, 300);
  $b = body(); $u = strtolower(trim(str($b['user'] ?? '', 40))); $p = str($b['pass'] ?? '', 200);
  if (!preg_match(USER_RE, $u) || $p === '') fail('Invalid login credentials', 400, 'cred');
  if (needsSetup()) {
    // first run: the admin chooses a password
    if ($u !== 'admin') fail('Invalid login credentials', 400, 'cred');
    if (strlen($p) < 8) fail('PASSWORD_TOO_SHORT', 400);
    db()->prepare("UPDATE inf_users SET pass_hash = ? WHERE username = 'admin' AND pass_hash IS NULL")->execute([hashPass($p)]);
    newSession('admin');
    out(['me' => ['username' => 'admin', 'role' => 'admin']]);
  }
  $q = db()->prepare("SELECT username, role, pass_hash FROM inf_users WHERE username = ?"); $q->execute([$u]); $r = $q->fetch();
  if (!$r || !$r['pass_hash'] || !password_verify($p, $r['pass_hash'])) fail('Invalid login credentials', 400, 'cred');
  if (password_needs_rehash($r['pass_hash'], PASSWORD_BCRYPT)) db()->prepare("UPDATE inf_users SET pass_hash = ? WHERE username = ?")->execute([hashPass($p), $u]);
  newSession($u);
  out(['me' => ['username' => $r['username'], 'role' => $r['role']]]);
}

case 'logout': {
  $t = $_COOKIE[COOKIE] ?? '';
  if ($t) db()->prepare("DELETE FROM inf_sessions WHERE token_hash = ?")->execute([hash('sha256', $t)]);
  sessCookie('', time() - 3600);
  out(['ok' => true]);
}

// ---------- team documents ----------
case 'vers': {
  need();
  $v = [];
  foreach (db()->query("SELECT k, v FROM inf_meta WHERE k LIKE 'ver:%'") as $r) $v[substr($r['k'], 4)] = (int)$r['v'];
  out(['vers' => $v]);
}

case 'docs': {
  $m = need();
  $col = $_GET['col'] ?? '';
  if (!in_array($col, COLS, true)) fail('bad collection');
  $q = db()->prepare("SELECT id, data FROM inf_docs WHERE collection = ?"); $q->execute([$col]);
  $rows = [];
  foreach ($q as $r) {
    if ($m['role'] === 'viewer' && isBank($col, $r['id'])) continue;
    $rows[] = '{"id":' . jsonText($r['id']) . ',"data":' . $r['data'] . '}';
  }
  $ver = (int)db()->query("SELECT v FROM inf_meta WHERE k = " . db()->quote('ver:' . $col))->fetchColumn();
  http_response_code(200);
  echo '{"ver":' . $ver . ',"rows":[' . implode(',', $rows) . ']}';
  exit;
}

case 'set': {
  $m = need();
  $b = body(); $col = str($b['col'] ?? '', 20); $id = str($b['id'] ?? '', 200); $data = $b['data'] ?? null;
  if (!in_array($col, COLS, true) || $id === '' || strlen($id) > 120 || !is_array($data)) fail('bad document');
  if ($m['role'] === 'viewer') {
    // a viewer may only file a new campaign request
    $ok = $col === 'campaigns' && ($data['kind'] ?? '') === 'request' && ($data['status'] ?? '') === 'new'
      && (string)($data['campId'] ?? '') === '' && strlen(jsonText($data)) < 8000;
    if (!$ok) fail('not allowed', 403, '42501');
    if (!insertDoc($col, $id, $data, $m['username'])) fail('duplicate key', 409, '23505');
    out(['ok' => true]);
  }
  db()->prepare("INSERT INTO inf_docs (collection, id, data, updated_at, updated_by) VALUES (?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)")
    ->execute([$col, $id, jsonText($data), now3(), $m['username']]);
  bump($col);
  out(['ok' => true]);
}

case 'del': {
  need('admin', 'member');
  $b = body(); $col = str($b['col'] ?? '', 20); $id = str($b['id'] ?? '', 200);
  if (!in_array($col, COLS, true) || $id === '') fail('bad document');
  db()->prepare("DELETE FROM inf_docs WHERE collection = ? AND id = ?")->execute([$col, $id]);
  bump($col);
  out(['ok' => true]);
}

// ---------- users (admins) ----------
case 'users': {
  need('admin');
  $rows = db()->query("SELECT username, role, DATE_FORMAT(added_at, '%Y-%m-%dT%H:%i:%s') AS added_at, pass_hash IS NOT NULL AS has_login FROM inf_users ORDER BY added_at")->fetchAll();
  out(['users' => $rows]);
}

case 'user_add': {
  $m = need('admin');
  $b = body(); $u = strtolower(trim(str($b['user'] ?? '', 40))); $p = str($b['pass'] ?? '', 200); $role = str($b['role'] ?? 'viewer', 10);
  if (!preg_match(USER_RE, $u)) fail('bad username');
  if (strlen($p) < 8) fail('PASSWORD_TOO_SHORT');
  if (!in_array($role, ROLES, true)) fail('bad role');
  $q = db()->prepare("INSERT IGNORE INTO inf_users (username, role, pass_hash, added_by) VALUES (?, ?, ?, ?)");
  $q->execute([$u, $role, hashPass($p), $m['username']]);
  if (!$q->rowCount()) fail('duplicate', 409, 'dup');
  out(['ok' => true]);
}

case 'user_role': {
  $m = need('admin');
  $b = body(); $u = strtolower(str($b['user'] ?? '', 40)); $role = str($b['role'] ?? '', 10);
  if (!in_array($role, ROLES, true)) fail('bad role');
  if ($u === $m['username']) fail('NOT_SELF');
  $q = db()->prepare("UPDATE inf_users SET role = ? WHERE username = ?"); $q->execute([$role, $u]);
  out(['ok' => true]);
}

case 'user_del': {
  $m = need('admin');
  $u = strtolower(str(body()['user'] ?? '', 40));
  if ($u === $m['username']) fail('NOT_SELF');
  $q = db()->prepare("DELETE FROM inf_users WHERE username = ?"); $q->execute([$u]);
  if (!$q->rowCount()) fail('NO_USER', 404);
  db()->prepare("DELETE FROM inf_sessions WHERE username = ?")->execute([$u]);
  out(['ok' => true]);
}

case 'user_pw': {
  need('admin');
  $b = body(); $u = strtolower(str($b['user'] ?? '', 40)); $p = str($b['pass'] ?? '', 200);
  if (strlen($p) < 8) fail('PASSWORD_TOO_SHORT');
  $q = db()->prepare("UPDATE inf_users SET pass_hash = ? WHERE username = ?"); $q->execute([hashPass($p), $u]);
  if (!$q->rowCount()) fail('NO_LOGIN', 404);
  db()->prepare("DELETE FROM inf_sessions WHERE username = ?")->execute([$u]);
  out(['ok' => true]);
}

// ---------- approval links ----------
case 'appr_create': {
  $m = need();
  $b = body();
  $id = str($b['p_id'] ?? '', 20); $camp = str($b['p_camp'] ?? '', 200); $key = str($b['p_key'] ?? '', 60); $pin = str($b['p_pin'] ?? '', 20);
  $scope = str($b['p_scope'] ?? 'client', 10); $offer = $b['p_offer'] ?? null;
  if (!preg_match('/^[a-z0-9]{6,12}$/', $id) || $camp === '' || $key === '') fail('bad link');
  if (!preg_match('/^[0-9]{4,8}$/', $pin)) fail('pin must be 4-8 digits');
  if (!in_array($scope, ['client', 'internal'], true)) fail('bad scope');
  $ot = jsonText($offer);
  if (!is_array($offer) || strlen($ot) > 300000) fail('offer too large');
  $p = db();
  $p->prepare("DELETE FROM inf_links WHERE camp_id = ? AND scope = ?")->execute([$camp, $scope]);
  $p->prepare("INSERT INTO inf_links (id, camp_id, link_key, pin_hash, offer, scope, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
    ->execute([$id, $camp, $key, hashPass($pin), $ot, $scope, $m['username']]);
  out(['ok' => true]);
}

case 'appr_open':
case 'appr_submit': {
  limit('appr', 60, 600);
  $b = body(); $id = str($b['p_id'] ?? '', 20); $pin = str($b['p_pin'] ?? '', 20);
  $q = db()->prepare("SELECT * FROM inf_links WHERE id = ?"); $q->execute([$id]); $r = $q->fetch();
  if (!$r) out(['data' => ['err' => 'missing']]);
  if ($r['fails'] >= 10) out(['data' => ['err' => 'locked']]);
  if (!password_verify($pin, $r['pin_hash'])) {
    db()->prepare("UPDATE inf_links SET fails = fails + 1 WHERE id = ?")->execute([$id]);
    out(['data' => ['err' => 'pin', 'left' => max(0, 9 - (int)$r['fails'])]]);
  }
  if ($r['fails'] > 0) db()->prepare("UPDATE inf_links SET fails = 0 WHERE id = ?")->execute([$id]);
  $offer = json_decode($r['offer'], true);
  if ($a === 'appr_open') out(['data' => ['offer' => $offer, 'scope' => $r['scope']]]);
  $dec = $b['p_decisions'] ?? null;
  if (!is_array($dec) || array_is_list($dec) && $dec !== [] || strlen(jsonText($dec)) > 60000) out(['data' => ['err' => 'bad']]);
  $ids = array_map(fn($x) => is_array($x) ? ($x[0] ?? null) : null, is_array($offer['it'] ?? null) ? $offer['it'] : []);
  insertDoc('campaigns', rid('a'), [
    'kind' => 'approval', 'via' => 'pin', 'scope' => $r['scope'], 'campId' => $r['camp_id'], 'key' => $r['link_key'], 'link' => $r['id'],
    'campName' => mb_substr((string)($offer['n'] ?? ''), 0, 120), 'by' => mb_substr(str($b['p_by'] ?? ''), 0, 80),
    'notes' => mb_substr(str($b['p_notes'] ?? ''), 0, 600), 'decisions' => (object)$dec, 'ids' => $ids,
    'product' => (string)($offer['p'] ?? ''), 'createdAt' => (int)floor(microtime(true) * 1000)], null);
  out(['data' => ['ok' => true]]);
}

// ---------- open request form (no login) ----------
case 'request': {
  limit('request', 20, 3600);
  $b = body(); $id = str($b['id'] ?? '', 40); $data = $b['data'] ?? null;
  $ok = preg_match('/^r[a-z0-9]{6,30}$/', $id) && is_array($data) && ($data['kind'] ?? '') === 'request' && ($data['via'] ?? '') === 'form'
    && ($data['status'] ?? '') === 'new' && (string)($data['campId'] ?? '') === '' && strlen(jsonText($data)) < 4000;
  if (!$ok) fail('not allowed', 403, '42501');
  if (!insertDoc('campaigns', $id, $data, null)) fail('duplicate key', 409, '23505');
  out(['ok' => true]);
}

// ---------- private files (receipts, contracts) ----------
case 'file_put': {
  $m = need();
  $path = str($_GET['path'] ?? '', 255);
  if (!preg_match('#^[A-Za-z0-9._/-]{3,255}$#', $path) || str_contains($path, '..')) fail('bad path');
  $f = $_FILES['file'] ?? null;
  if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail('upload failed');
  if ($f['size'] > 10 * 1024 * 1024) fail('file too large', 413);
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: 'application/octet-stream';
  if (!str_starts_with($mime, 'image/') && $mime !== 'application/pdf') fail('only images and PDF', 415);
  $q = db()->prepare("INSERT IGNORE INTO inf_files (path, mime, size, created_by) VALUES (?, ?, ?, ?)");
  $q->execute([$path, $mime, (int)$f['size'], $m['username']]);
  if (!$q->rowCount()) fail('The resource already exists', 409, 'dup');
  $dest = filesDir() . '/' . hash('sha256', $path);
  if (!move_uploaded_file($f['tmp_name'], $dest)) { db()->prepare("DELETE FROM inf_files WHERE path = ?")->execute([$path]); fail('store failed', 500); }
  out(['ok' => true]);
}

case 'file_url': {
  need();
  $path = str($_GET['path'] ?? '', 255);
  $exp = time() + 300;
  out(['url' => 'api/?a=file&path=' . rawurlencode($path) . '&e=' . $exp . '&s=' . sign($path . '|' . $exp)]);
}

case 'file': {
  // opened in a new tab, so it is checked by its 5-minute signature, not the cookie
  $path = str($_GET['path'] ?? '', 255); $exp = (int)($_GET['e'] ?? 0); $s = (string)($_GET['s'] ?? '');
  if ($exp < time() || !hash_equals(sign($path . '|' . $exp), $s)) fail('link expired', 403);
  $q = db()->prepare("SELECT mime, size FROM inf_files WHERE path = ?"); $q->execute([$path]); $r = $q->fetch();
  $fp = filesDir() . '/' . hash('sha256', $path);
  if (!$r || !is_file($fp)) fail('not found', 404);
  header_remove('Content-Type');
  header('Content-Type: ' . $r['mime']);
  header('Content-Length: ' . filesize($fp));
  header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', basename($path)) . '"');
  header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
  readfile($fp);
  exit;
}

case 'file_del': {
  need();
  $path = str(body()['path'] ?? '', 255);
  db()->prepare("DELETE FROM inf_files WHERE path = ?")->execute([$path]);
  @unlink(filesDir() . '/' . hash('sha256', $path));
  out(['ok' => true]);
}

// ---------- one-time import from Supabase (only while config has an import token) ----------
case 'import': {
  global $CFG;
  $tok = (string)($CFG['import_token'] ?? '');
  if ($tok === '' || !hash_equals($tok, (string)($_SERVER['HTTP_X_IMPORT'] ?? ''))) fail('not found', 404);
  $b = body(); $p = db();
  $n = ['users' => 0, 'docs' => 0, 'links' => 0, 'files' => 0];
  $p->beginTransaction();
  foreach ($b['users'] ?? [] as $u) {
    $h = (string)($u['hash'] ?? ''); if ($h !== '' && str_starts_with($h, '$2a$')) $h = '$2y$' . substr($h, 4);
    $p->prepare("REPLACE INTO inf_users (username, role, pass_hash, added_at, added_by) VALUES (?, ?, ?, ?, ?)")
      ->execute([$u['username'], in_array($u['role'] ?? '', ROLES, true) ? $u['role'] : 'viewer', $h ?: null,
        substr(str_replace('T', ' ', (string)($u['added_at'] ?? now3())), 0, 23), $u['added_by'] ?? null]);
    $n['users']++;
  }
  foreach ($b['docs'] ?? [] as $d) {
    if (!in_array($d['collection'] ?? '', COLS, true)) continue;
    $p->prepare("REPLACE INTO inf_docs (collection, id, data, updated_at, updated_by) VALUES (?, ?, ?, ?, ?)")
      ->execute([$d['collection'], $d['id'], jsonText($d['data']), substr(str_replace('T', ' ', (string)($d['updated_at'] ?? now3())), 0, 23), $d['updated_by'] ?? null]);
    $n['docs']++;
  }
  foreach ($b['links'] ?? [] as $l) {
    $h = (string)$l['pin_hash']; if (str_starts_with($h, '$2a$')) $h = '$2y$' . substr($h, 4);
    $p->prepare("REPLACE INTO inf_links (id, camp_id, link_key, pin_hash, offer, fails, scope, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
      ->execute([$l['id'], $l['camp_id'], $l['key'], $h, jsonText($l['offer']), (int)($l['fails'] ?? 0), $l['scope'] ?? 'client',
        substr(str_replace('T', ' ', (string)($l['created_at'] ?? now3())), 0, 23), $l['created_by'] ?? null]);
    $n['links']++;
  }
  foreach ($b['fin_users'] ?? [] as $u) {
    $h = (string)($u['hash'] ?? ''); if ($h !== '' && str_starts_with($h, '$2a$')) $h = '$2y$' . substr($h, 4);
    $p->prepare("REPLACE INTO inf_fin_users (username, role, pass_hash, added_at, added_by) VALUES (?, ?, ?, ?, ?)")
      ->execute([$u['username'], ($u['role'] ?? '') === 'admin' ? 'admin' : 'member', $h ?: null,
        substr(str_replace('T', ' ', (string)($u['added_at'] ?? now3())), 0, 23), $u['added_by'] ?? null]);
    $n['fin_users'] = ($n['fin_users'] ?? 0) + 1;
  }
  foreach ($b['fin_docs'] ?? [] as $d) {
    if (!in_array($d['collection'] ?? '', FIN_COLS, true)) continue;
    $p->prepare("REPLACE INTO inf_fin_docs (collection, id, data, updated_at, updated_by) VALUES (?, ?, ?, ?, ?)")
      ->execute([$d['collection'], $d['id'], jsonText($d['data']), substr(str_replace('T', ' ', (string)($d['updated_at'] ?? now3())), 0, 23), $d['updated_by'] ?? null]);
    $n['fin_docs'] = ($n['fin_docs'] ?? 0) + 1;
  }
  foreach ($b['files'] ?? [] as $f) {
    $bin = base64_decode((string)($f['b64'] ?? ''), true); if ($bin === false) continue;
    $p->prepare("REPLACE INTO inf_files (path, mime, size, created_by) VALUES (?, ?, ?, 'import')")->execute([$f['path'], $f['mime'] ?? 'application/octet-stream', strlen($bin)]);
    file_put_contents(filesDir() . '/' . hash('sha256', $f['path']), $bin);
    $n['files']++;
  }
  $p->commit();
  foreach (COLS as $c) bump($c);
  foreach (FIN_COLS as $c) db()->prepare("UPDATE inf_meta SET v = v + 1 WHERE k = ?")->execute(['fver:' . $c]);
  out(['imported' => $n]);
}

// ---------- finance page (finance.html): own accounts, own session cookie, own documents ----------
case 'fin_state':
  out(['setup' => finNeedsSetup(), 'me' => finMe()]);

case 'fin_login': {
  limit('login', 10, 300);
  $b = body(); $u = strtolower(trim(str($b['user'] ?? '', 40))); $p = str($b['pass'] ?? '', 200);
  if (!preg_match(USER_RE, $u) || $p === '') fail('Invalid login credentials', 400, 'cred');
  if (finNeedsSetup()) {
    if ($u !== 'admin') fail('Invalid login credentials', 400, 'cred');
    if (strlen($p) < 8) fail('PASSWORD_TOO_SHORT');
    db()->prepare("UPDATE inf_fin_users SET pass_hash = ? WHERE username = 'admin' AND pass_hash IS NULL")->execute([hashPass($p)]);
    finSession('admin');
    out(['me' => ['username' => 'admin', 'role' => 'admin']]);
  }
  $q = db()->prepare("SELECT username, role, pass_hash FROM inf_fin_users WHERE username = ?"); $q->execute([$u]); $r = $q->fetch();
  if (!$r || !$r['pass_hash'] || !password_verify($p, $r['pass_hash'])) fail('Invalid login credentials', 400, 'cred');
  finSession($u);
  out(['me' => ['username' => $r['username'], 'role' => $r['role']]]);
}

case 'fin_logout': {
  $t = $_COOKIE['fin_s'] ?? '';
  if ($t) db()->prepare("DELETE FROM inf_fin_sessions WHERE token_hash = ?")->execute([hash('sha256', $t)]);
  setcookie('fin_s', '', ['expires' => time() - 3600, 'path' => '/influencers-offer/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
  out(['ok' => true]);
}

case 'fin_vers': {
  finNeed();
  $v = [];
  foreach (db()->query("SELECT k, v FROM inf_meta WHERE k LIKE 'fver:%'") as $r) $v[substr($r['k'], 5)] = (int)$r['v'];
  out(['vers' => $v]);
}

case 'fin_docs': {
  finNeed();
  $col = $_GET['col'] ?? '';
  if (!in_array($col, FIN_COLS, true)) fail('bad collection');
  $q = db()->prepare("SELECT id, data FROM inf_fin_docs WHERE collection = ?"); $q->execute([$col]);
  $rows = [];
  foreach ($q as $r) $rows[] = '{"id":' . jsonText($r['id']) . ',"data":' . $r['data'] . '}';
  echo '{"rows":[' . implode(',', $rows) . ']}';
  exit;
}

case 'fin_set': {
  $m = finNeed();
  $b = body(); $col = str($b['col'] ?? '', 20); $id = str($b['id'] ?? '', 200); $data = $b['data'] ?? null;
  if (!in_array($col, FIN_COLS, true) || $id === '' || strlen($id) > 120 || !is_array($data)) fail('bad document');
  db()->prepare("INSERT INTO inf_fin_docs (collection, id, data, updated_at, updated_by) VALUES (?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at), updated_by = VALUES(updated_by)")
    ->execute([$col, $id, jsonText($data), now3(), $m['username']]);
  db()->prepare("UPDATE inf_meta SET v = v + 1 WHERE k = ?")->execute(['fver:' . $col]);
  out(['ok' => true]);
}

case 'fin_del': {
  finNeed();
  $b = body(); $col = str($b['col'] ?? '', 20); $id = str($b['id'] ?? '', 200);
  if (!in_array($col, FIN_COLS, true) || $id === '') fail('bad document');
  db()->prepare("DELETE FROM inf_fin_docs WHERE collection = ? AND id = ?")->execute([$col, $id]);
  db()->prepare("UPDATE inf_meta SET v = v + 1 WHERE k = ?")->execute(['fver:' . $col]);
  out(['ok' => true]);
}

case 'fin_users': {
  $m = finNeed();
  if ($m['role'] === 'admin') $rows = db()->query("SELECT username, role, DATE_FORMAT(added_at, '%Y-%m-%dT%H:%i:%s') AS added_at FROM inf_fin_users ORDER BY added_at")->fetchAll();
  else { $q = db()->prepare("SELECT username, role, DATE_FORMAT(added_at, '%Y-%m-%dT%H:%i:%s') AS added_at FROM inf_fin_users WHERE username = ?"); $q->execute([$m['username']]); $rows = $q->fetchAll(); }
  out(['users' => $rows]);
}

case 'fin_user_add': {
  $m = finNeed('admin');
  $b = body(); $u = strtolower(trim(str($b['user'] ?? '', 40))); $p = str($b['pass'] ?? '', 200); $role = str($b['role'] ?? 'member', 10);
  if (!preg_match(USER_RE, $u)) fail('bad username');
  if (strlen($p) < 8) fail('PASSWORD_TOO_SHORT');
  if (!in_array($role, ['admin', 'member'], true)) fail('bad role');
  $q = db()->prepare("INSERT IGNORE INTO inf_fin_users (username, role, pass_hash, added_by) VALUES (?, ?, ?, ?)");
  $q->execute([$u, $role, hashPass($p), $m['username']]);
  if (!$q->rowCount()) fail('duplicate', 409, 'dup');
  out(['ok' => true]);
}

case 'fin_user_del': {
  $m = finNeed('admin');
  $u = strtolower(str(body()['user'] ?? '', 40));
  if ($u === $m['username']) fail('NOT_SELF');
  $q = db()->prepare("DELETE FROM inf_fin_users WHERE username = ?"); $q->execute([$u]);
  if (!$q->rowCount()) fail('NO_USER', 404);
  db()->prepare("DELETE FROM inf_fin_sessions WHERE username = ?")->execute([$u]);
  out(['ok' => true]);
}

case 'fin_user_pw': {
  finNeed('admin');
  $b = body(); $u = strtolower(str($b['user'] ?? '', 40)); $p = str($b['pass'] ?? '', 200);
  if (strlen($p) < 8) fail('PASSWORD_TOO_SHORT');
  $q = db()->prepare("UPDATE inf_fin_users SET pass_hash = ? WHERE username = ?"); $q->execute([hashPass($p), $u]);
  if (!$q->rowCount()) fail('NO_LOGIN', 404);
  db()->prepare("DELETE FROM inf_fin_sessions WHERE username = ?")->execute([$u]);
  out(['ok' => true]);
}

// ---------- maintenance, only while config has an import token: full backup, and the fresh start ----------
case 'export': {
  global $CFG;
  $tok = (string)($CFG['import_token'] ?? '');
  if ($tok === '' || !hash_equals($tok, (string)($_SERVER['HTTP_X_IMPORT'] ?? ''))) fail('not found', 404);
  $p = db(); $o = ['exported_at' => date('c')];
  foreach (['inf_users', 'inf_docs', 'inf_links', 'inf_files', 'inf_fin_users', 'inf_fin_docs'] as $t) $o[$t] = $p->query("SELECT * FROM $t")->fetchAll();
  out($o);
}

case 'wipe_campaigns': {
  global $CFG;
  $tok = (string)($CFG['import_token'] ?? '');
  if ($tok === '' || !hash_equals($tok, (string)($_SERVER['HTTP_X_IMPORT'] ?? ''))) fail('not found', 404);
  $p = db();
  $a1 = $p->exec("DELETE FROM inf_docs WHERE collection = 'campaigns'");
  $a2 = $p->exec("DELETE FROM inf_links");
  bump('campaigns');
  out(['deleted' => ['campaigns' => $a1, 'links' => $a2]]);
}

default:
  fail('unknown action', 404);
}

function filesDir(): string {
  $d = __DIR__ . '/files';
  if (!is_dir($d)) { mkdir($d, 0750, true); file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
  return $d;
}
function sign(string $s): string { global $CFG; return hash_hmac('sha256', $s, $CFG['secret']); }

function finMe(): ?array {
  static $me = false; if ($me !== false) return $me;
  $t = $_COOKIE['fin_s'] ?? ''; $me = null;
  if (!preg_match('/^[A-Za-z0-9_-]{40,60}$/', $t)) return null;
  $q = db()->prepare("SELECT u.username, u.role FROM inf_fin_sessions s JOIN inf_fin_users u ON u.username = s.username WHERE s.token_hash = ? AND s.expires_at > NOW() AND u.pass_hash IS NOT NULL");
  $q->execute([hash('sha256', $t)]);
  $me = $q->fetch() ?: null;
  return $me;
}
function finNeed(string ...$roles): array {
  $m = finMe();
  if (!$m) fail('not signed in', 401, 'auth');
  if ($roles && !in_array($m['role'], $roles, true)) fail('not allowed', 403, '42501');
  return $m;
}
function finNeedsSetup(): bool {
  return !(int)db()->query("SELECT COUNT(*) FROM inf_fin_users WHERE role = 'admin' AND pass_hash IS NOT NULL")->fetchColumn();
}
function finSession(string $user): void {
  $t = rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '=');
  db()->prepare("INSERT INTO inf_fin_sessions (token_hash, username, created_at, expires_at) VALUES (?, ?, NOW(), NOW() + INTERVAL " . SESSION_DAYS . " DAY)")
    ->execute([hash('sha256', $t), $user]);
  setcookie('fin_s', $t, ['expires' => time() + SESSION_DAYS * 86400, 'path' => '/influencers-offer/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
}
