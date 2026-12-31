<?php
/**
 * Seed a fresh Baikal 0.10.1 container. Run inside the disposable CI container only.
 * Uses Baikal's bundled SQLite schema and real SabreDAV backend.
 */
declare(strict_types=1);

$root = '/var/www/baikal';
$configPath = $root . '/config/baikal.yaml';
$dbPath = $root . '/Specific/db/ea-ci.sqlite';
if (PHP_SAPI !== 'cli' || getenv('EA_BAIKAL_FIXTURE') !== '1' || file_exists($dbPath) || file_exists($configPath)) {
    throw new RuntimeException('Refusing to seed a non-fresh Baikal fixture.');
}

require $root . '/vendor/autoload.php';
if (!is_dir(dirname($dbPath))) {
    mkdir(dirname($dbPath), 0700, true);
}

$db = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec(file_get_contents($root . '/Core/Resources/Db/SQLite/db.sql'));
$username = 'ea-ci';
$password = 'ea-ci-disposable-password';
$realm = 'BaikalDAV';
$authType = getenv('EA_BAIKAL_AUTH_TYPE') ?: 'Basic';
if (!in_array($authType, ['Basic', 'Digest'], true)) {
    throw new RuntimeException('Invalid disposable fixture auth type.');
}
$principal = 'principals/' . $username;

$db->beginTransaction();
$db->prepare('INSERT INTO users (username, digesta1) VALUES (?, ?)')->execute([
    $username, md5($username . ':' . $realm . ':' . $password),
]);
$db->prepare('INSERT INTO principals (uri, email, displayname) VALUES (?, ?, ?)')->execute([
    $principal, 'jane@example.org', 'CI Provider',
]);
$db->prepare('INSERT INTO principals (uri) VALUES (?)')->execute([$principal . '/calendar-proxy-read']);
$db->prepare('INSERT INTO principals (uri) VALUES (?)')->execute([$principal . '/calendar-proxy-write']);

// Let SabreDAV construct the calendar instance rather than writing implementation-specific access flags.
$backend = new Sabre\CalDAV\Backend\PDO($db);
$backend->createCalendar($principal, 'default', [
    '{DAV:}displayname' => 'Disposable EA CI calendar',
    '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' =>
        new Sabre\CalDAV\Xml\Property\SupportedCalendarComponentSet(['VEVENT']),
]);
$db->commit();

$config = [
    'system' => [
        'configured_version' => '0.10.1', 'timezone' => 'Europe/Paris',
        'card_enabled' => false, 'cal_enabled' => true, 'invite_from' => '',
        'dav_auth_type' => $authType, 'admin_passwordhash' => md5(random_bytes(32)),
        'failed_access_message' => '', 'auth_realm' => $realm, 'base_uri' => '',
    ],
    'database' => [
        'encryption_key' => bin2hex(random_bytes(16)), 'backend' => 'sqlite',
        'sqlite_file' => $dbPath,
    ],
];
if (file_put_contents($configPath, Symfony\Component\Yaml\Yaml::dump($config)) === false) {
    throw new RuntimeException('Could not write disposable Baikal config.');
}
echo "Seeded a fresh Baikal SQLite calendar.\n";
