<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Run with: php tests/security/login-security.php (no database; throttling state in a temporary directory, injected time).
error_reporting(E_ALL);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require_once 'DEEC/Password.php';
require_once 'DEEC/LoginThrottle.php';

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

// Modern and legacy hashes: only exact matches, legacy MD5 only in its exact format and with a rehash.
$hash = password_hash('Sommer Regen 2026', PASSWORD_DEFAULT);
check(DEEC_Password::verify('Sommer Regen 2026', $hash) === ['valid' => true, 'rehash' => false], 'Modern password rejected');
check(!DEEC_Password::verify('Sommer Regen 2026 ', $hash)['valid'] && !DEEC_Password::verify('sommer regen 2026', $hash)['valid'], 'Modified password accepted');
$cheap = password_hash('Sommer Regen 2026', PASSWORD_BCRYPT, ['cost' => 4]);
check(DEEC_Password::verify('Sommer Regen 2026', $cheap) === ['valid' => true, 'rehash' => true], 'Outdated hash parameters not marked for rehash');
check(DEEC_Password::verify('legacy-pass', md5('legacy-pass')) === ['valid' => true, 'rehash' => true], 'Legacy MD5 password rejected');
check(!DEEC_Password::verify('wrong', md5('legacy-pass'))['valid'], 'Wrong legacy password accepted');
// The former loose comparison accepted any password whose MD5 is a "0e…" number for a stored "0e…" hash.
check(md5('240610708') == md5('QNKCDZO'), 'Magic hash premise');
check(!DEEC_Password::verify('240610708', md5('QNKCDZO'))['valid'], 'Magic MD5 hash accepted by loose comparison');
check(!DEEC_Password::verify('legacy-pass', strtoupper(md5('legacy-pass')))['valid'] && !DEEC_Password::verify('legacy-pass', ' ' . md5('legacy-pass'))['valid'], 'Inexact legacy format accepted');
foreach ([null, '', 'plain-text', '*', '!locked'] as $stored) check(DEEC_Password::verify('plain-text', $stored) === ['valid' => false, 'rehash' => false], 'Unusable stored value accepted: ' . var_export($stored, true));

// Unknown accounts and wrong legacy passwords cost as much as a wrong modern password.
function median(callable $call): float {
    $times = [];
    for ($i = 0; $i < 5; $i++) {
        $start = hrtime(true);
        $call();
        $times[] = hrtime(true) - $start;
    }
    sort($times);
    return $times[2];
}
$modern = median(fn() => DEEC_Password::verify('wrong password', $hash));
$unknown = median(fn() => DEEC_Password::verify('wrong password', null));
$legacy = median(fn() => DEEC_Password::verify('wrong password', md5('legacy-pass')));
check($unknown > $modern * 0.5 && $legacy > $modern * 0.5, sprintf('Timing differs: modern %.1f ms, unknown %.1f ms, legacy %.1f ms', $modern / 1e6, $unknown / 1e6, $legacy / 1e6));

// New passwords: at least 15 characters; known, expected and personal values; no trimming, no composition rules.
$policy = [
    ['abc1234', 'MESSAGES_PASSWORD_TOO_SHORT'], ['admin', 'MESSAGES_PASSWORD_TOO_SHORT'], ['abcdefghxyz1234', null], ['Sommer Regen 26', null],
    ['äöüßäöüßäöüßäö', 'MESSAGES_PASSWORD_TOO_SHORT'], ['äöüß Grüße Tür x', null], ['😀😀😀 Emoji Satz 🌧', null], ['  leerzeichen  !', null],
    ['Sommer Regen 2026', null], ['max.mustermann', 'MESSAGES_PASSWORD_TOO_SHORT'], ['max.mustermann.x', null],
    ['Max@Example.invalid', 'MESSAGES_PASSWORD_PERSONAL'], ['Maximilian Mustermann', 'MESSAGES_PASSWORD_PERSONAL'],
    ['administrator123', 'MESSAGES_PASSWORD_COMMON'], ['Passwort1234567', 'MESSAGES_PASSWORD_COMMON'], ['aaaaaaaaaaaaaaa', 'MESSAGES_PASSWORD_COMMON'],
    ['abcabcabcabcabc', 'MESSAGES_PASSWORD_COMMON'], ['adminadminadmin', 'MESSAGES_PASSWORD_COMMON'], ['PasswortPasswort', 'MESSAGES_PASSWORD_COMMON'],
    ['dewawi dewawi dewawi', 'MESSAGES_PASSWORD_COMMON'], ['123456789012345', 'MESSAGES_PASSWORD_COMMON'], ['abcdefghijklmnop', 'MESSAGES_PASSWORD_COMMON'],
    ['ponmlkjihgfedcba', 'MESSAGES_PASSWORD_COMMON'], ['qwertzuiopasdfgh', 'MESSAGES_PASSWORD_COMMON'], ['QWERTYUIOPASDFGH', 'MESSAGES_PASSWORD_COMMON'],
    ['1qay2wsx3edc4rfv', 'MESSAGES_PASSWORD_COMMON'], ['               ', 'MESSAGES_PASSWORD_COMMON'], ['mustermannmustermann', 'MESSAGES_PASSWORD_COMMON'],
    ['Kaffeetasse Kaffeetasse', null], ['Regenschirm123456', null],
    [str_repeat('Lange Passphrase ', 60), null], [str_repeat('x', 1025), 'MESSAGES_PASSWORD_TOO_LONG'], ["abcdefghijklmno\0", 'MESSAGES_PASSWORD_INVALID'], ["abcdefghijklmno\xff", 'MESSAGES_PASSWORD_INVALID'],
];
foreach ($policy as [$password, $expected]) {
    $result = DEEC_Password::policyError($password, ['max.mustermann', 'max@example.invalid', 'Maximilian Mustermann', 'mustermann', '']);
    check($result === $expected, 'Policy result for ' . json_encode(mb_substr($password, 0, 20)) . ': ' . var_export($result, true));
}
check(DEEC_Password::policyError(str_repeat('x', 15), [null, 5, '']) === 'MESSAGES_PASSWORD_COMMON', 'Non-string personal values break the policy');
check(DEEC_Password::verify('  leerzeichen  !', DEEC_Password::hash('  leerzeichen  !'))['valid'] && !DEEC_Password::verify('leerzeichen  !', DEEC_Password::hash('  leerzeichen  !'))['valid'], 'Password was trimmed');
check(DEEC_Password::isDefault('admin') && !DEEC_Password::isDefault('Admin') && !DEEC_Password::isDefault('admin '), 'Default password detection');

// New long passwords are hashed completely: bcrypt alone would ignore everything after 72 bytes.
$long = str_repeat('Lange Passphrase ', 5) . 'mit Ende A';
$other = str_repeat('Lange Passphrase ', 5) . 'mit Ende B';
check(strlen($long) > 72 && substr($long, 0, 72) === substr($other, 0, 72), 'Long password premise');
check(password_verify($other, password_hash($long, PASSWORD_BCRYPT)), 'bcrypt truncation premise');
$longHash = DEEC_Password::hash($long);
// The format is marked, so that the digest check is the only one for such a hash.
check(str_starts_with($longHash, '$dewawi-sha384$') && password_get_info(substr($longHash, 15))['algo'] === PASSWORD_BCRYPT && strlen($longHash) <= 255, 'Long password format not marked');
check(DEEC_Password::verify($long, $longHash) === ['valid' => true, 'rehash' => false], 'Long password rejected');
check(!DEEC_Password::verify($other, $longHash)['valid'], 'Long password truncated: a different ending was accepted');
check(!DEEC_Password::verify(substr($long, 0, 72), $longHash)['valid'], 'Long password truncated: its first 72 bytes were accepted');
$digest = new ReflectionMethod(DEEC_Password::class, 'digest');
$longDigest = $digest->invoke(null, $long);
check(!DEEC_Password::verify($longDigest, $longHash)['valid'] && !DEEC_Password::verify($longDigest . "\0" . str_repeat('x', 10), $longHash)['valid'], 'Digest itself accepted as the long password');
foreach (['$dewawi-sha384$', '$dewawi-sha384$' . md5($long), '$dewawi-sha384$' . md5($longDigest), '$dewawi-sha384$$dewawi-sha384$' . substr($longHash, 15), '$DEWAWI-SHA384$' . substr($longHash, 15)] as $broken) {
    check(DEEC_Password::verify($long, $broken) === ['valid' => false, 'rehash' => false], 'Damaged marked hash accepted: ' . substr($broken, 0, 30));
}
$cheapMarked = '$dewawi-sha384$' . password_hash($longDigest, PASSWORD_BCRYPT, ['cost' => 4]);
check(DEEC_Password::verify($long, $cheapMarked) === ['valid' => true, 'rehash' => true], 'Marked long hash with outdated cost not rehashed');
foreach ([str_repeat('Kurz ', 4), str_repeat('wrong ', 15)] as $wrong) check(!DEEC_Password::verify($wrong, $longHash)['valid'], 'Marked long hash accepts another password');
$umlauts = str_repeat('Größe ', 11) . 'Tür';
check(strlen($umlauts) > 72 && mb_strlen($umlauts) < 72, 'Multibyte passphrase premise');
check(DEEC_Password::verify($umlauts, DEEC_Password::hash($umlauts))['valid'] && !DEEC_Password::verify(substr($umlauts, 0, -1) . 'X', DEEC_Password::hash($umlauts))['valid'], 'Multibyte passphrase not hashed completely');
// Passwords of exactly 72 bytes and shorter keep the plain bcrypt format of all existing hashes.
$exact = str_repeat('a1b2c3d4e', 8);
check(strlen($exact) === 72 && password_verify($exact, DEEC_Password::hash($exact)), 'Passwords up to 72 bytes no longer stored as before');
// Stored before: bcrypt of a long password knows only its first 72 bytes. It stays valid, but is never rehashed,
// because an automatic replacement would bind the account to the variant just entered.
$legacyLong = password_hash($long, PASSWORD_BCRYPT, ['cost' => 4]);
check(DEEC_Password::verify($long, $legacyLong) === ['valid' => true, 'rehash' => false], 'Existing long bcrypt password rejected or rehashed');
check(DEEC_Password::verify($other, $legacyLong) === ['valid' => true, 'rehash' => false], 'Existing long bcrypt password: ambiguous variant rehashed');
check(!DEEC_Password::verify(str_repeat('x', 80), $legacyLong)['valid'], 'Existing long bcrypt password accepts other passwords');
// Unmarked digest hashes of earlier development versions stay valid and are marked at the next login.
$unmarked = password_hash($longDigest, PASSWORD_BCRYPT);
check(DEEC_Password::verify($long, $unmarked) === ['valid' => true, 'rehash' => true] && !DEEC_Password::verify($other, $unmarked)['valid'], 'Unmarked long hash not marked at login');
check(str_starts_with(DEEC_Password::hash($long), '$dewawi-sha384$') && !DEEC_Password::verify($longDigest, DEEC_Password::hash($long))['valid'], 'Rehash of an unmarked long hash stays ambiguous');
check(DEEC_Password::verify($long, md5($long)) === ['valid' => true, 'rehash' => true] && DEEC_Password::verify($long, DEEC_Password::hash($long))['valid'], 'Long legacy MD5 password not modernised');
// Long Unicode passphrases count completely, in every byte, also beyond 72 bytes and close to the limit.
$unicode = str_repeat('Größe 🌧 Tür ', 55) . 'Ende';
check(strlen($unicode) > 900 && strlen($unicode) <= DEEC_Password::MAX_BYTES && DEEC_Password::policyError($unicode) === null, 'Long Unicode passphrase premise');
$unicodeHash = DEEC_Password::hash($unicode);
check(DEEC_Password::verify($unicode, $unicodeHash)['valid'] && !DEEC_Password::verify(substr($unicode, 0, -4) . '🌦', $unicodeHash)['valid']
    && !DEEC_Password::verify(substr($unicode, 0, 512), $unicodeHash)['valid'], 'Long Unicode passphrase not hashed completely');
// User passwords never depend on the mail credential key (configs/mail-credentials.key) or any other installation file.
check(!preg_match('/Credentials|BASE_PATH|file_get_contents|configs/', file_get_contents($root . '/library/DEEC/Password.php')), 'Password hashing depends on an installation key');
$longWrong = median(fn() => DEEC_Password::verify(str_repeat('wrong ', 15), $longHash));
$longUnmarked = median(fn() => DEEC_Password::verify(str_repeat('wrong ', 15), $unmarked));
$longUnknown = median(fn() => DEEC_Password::verify(str_repeat('wrong ', 15), null));
check($longUnknown > $longWrong * 0.6 && $longUnknown > $longUnmarked * 0.6 && $longWrong > $longUnknown * 0.6, sprintf('Timing differs for long passwords: marked %.1f ms, unmarked %.1f ms, unknown %.1f ms', $longWrong / 1e6, $longUnmarked / 1e6, $longUnknown / 1e6));

// Plaintext passwords stay out of exception traces in logs, also where arguments are recorded.
foreach ((new ReflectionClass(DEEC_Password::class))->getMethods() as $method) {
    foreach ($method->getParameters() as $parameter) {
        if (in_array($parameter->getName(), ['password', 'lower'], true)) check($parameter->getAttributes(SensitiveParameter::class) !== [], 'Password parameter recorded in traces: ' . $method->getName());
    }
}
$controller = file_get_contents(dirname(__DIR__, 2) . '/application/modules/users/controllers/UserController.php');
check(str_contains($controller, 'function authenticate(string $login, #[\\SensitiveParameter] string $password,'), 'Login password recorded in traces');
ini_set('zend.exception_ignore_args', '0');
$trace = (static fn(#[\SensitiveParameter] string $password): string => (new Exception())->getTraceAsString())('trace-secret');
check(!str_contains($trace, 'trace-secret') && str_contains($trace, 'SensitiveParameterValue'), 'SensitiveParameter not effective');

// Throttling with injected time.
$directory = sys_get_temp_dir() . '/dewawi-login-throttle-' . bin2hex(random_bytes(6));
$throttle = new DEEC_LoginThrottle($directory);
$now = 1800000000;
for ($i = 1; $i <= 5; $i++) check($throttle->attempt('user:1', '198.51.100.7', $now + $i)['wait'] === 0, "Attempt $i limited");
$limited = $throttle->attempt('user:1', '198.51.100.7', $now + 6);
check($limited['wait'] === 29 && $limited['notice'], 'Sixth attempt not limited for 30 seconds: ' . json_encode($limited));
check($throttle->attempt('user:1', '198.51.100.7', $now + 7) === ['wait' => 28, 'notice' => false], 'Repeated refusal noticed again or counted');
check($throttle->attempt('user:2', '198.51.100.7', $now + 7)['wait'] === 0 && $throttle->attempt('user:1', '198.51.100.8', $now + 7)['wait'] === 0, 'Limit not specific to the account and address');
$time = $now + 35;
$waits = [];
for ($i = 0; $i < 8; $i++) {
    check($throttle->attempt('user:1', '198.51.100.7', $time)['wait'] === 0, 'Attempt after waiting refused');
    $waits[] = $throttle->attempt('user:1', '198.51.100.7', $time)['wait'];
    $time += end($waits);
}
check($waits === [60, 120, 240, 480, 900, 900, 900, 900], 'Waiting times do not double up to 15 minutes: ' . json_encode($waits));
check($throttle->attempt('user:1', '198.51.100.7', $time + DEEC_LoginThrottle::WINDOW)['wait'] === 0, 'Counter did not expire after an hour');
for ($i = 0; $i < 5; $i++) $throttle->attempt('user:1', '198.51.100.7', $time + DEEC_LoginThrottle::WINDOW);
$throttle->success('user:1', '198.51.100.7', $time + DEEC_LoginThrottle::WINDOW);
check($throttle->attempt('user:1', '198.51.100.7', $time + DEEC_LoginThrottle::WINDOW)['wait'] === 0, 'Success did not reset the account and address');

// Failures elsewhere limit an account, but not its users at an address they logged in from.
$throttle = new DEEC_LoginThrottle($directory . '-account');
$throttle->attempt('user:5', '203.0.113.10', $now);
$throttle->success('user:5', '203.0.113.10', $now);
for ($i = 0; $i < 20; $i++) $throttle->attempt('user:5', '192.0.2.' . $i, $now + 1);
check($throttle->attempt('user:5', '192.0.2.200', $now + 2)['wait'] > 0, 'Distributed guessing not limited for the account');
check($throttle->attempt('user:5', '203.0.113.10', $now + 2)['wait'] === 0, 'Failures elsewhere locked the user out at a known address');
for ($i = 0; $i < 3000; $i++) $throttle->attempt('user:5', '192.0.2.' . ($i % 250), $now + 3 + $i);
check($throttle->attempt('user:5', '203.0.113.10', $now + 3100)['wait'] === 0, 'Ongoing failures elsewhere locked the user out');
check($throttle->attempt('user:5', '192.0.2.201', $now + 3100)['wait'] <= DEEC_LoginThrottle::MAX_DELAY, 'Account restriction exceeds 15 minutes');

// An address is limited across accounts; one company address is not blocked by single failures.
$throttle = new DEEC_LoginThrottle($directory . '-address');
for ($i = 0; $i < 49; $i++) check($throttle->attempt('login:user' . $i, '198.51.100.20', $now)['wait'] === 0, 'Address limited before 50 failures');
$throttle->attempt('login:user49', '198.51.100.20', $now);
check($throttle->attempt('login:other', '198.51.100.20', $now + 1)['wait'] > 0, 'Address not limited after 50 failures');
check($throttle->attempt('login:other', '198.51.100.21', $now + 1)['wait'] === 0, 'Neighbouring IPv4 address limited');
// IPv6 hosts share their /64 network; IPv4-mapped addresses count as IPv4.
check(DEEC_LoginThrottle::network('2001:db8:1:2:a::1') === DEEC_LoginThrottle::network('2001:db8:1:2:b::9') && DEEC_LoginThrottle::network('2001:db8:1:2:a::1') !== DEEC_LoginThrottle::network('2001:db8:1:3::1'), 'IPv6 networks');
check(DEEC_LoginThrottle::network('::ffff:192.0.2.5') === '192.0.2.5' && DEEC_LoginThrottle::network('not an address') === 'unknown', 'Address normalisation');

// Stored state: keyed hashes only, bounded size, trusted addresses kept before counters.
$throttle = new DEEC_LoginThrottle($directory . '-bounded', 100);
$throttle->success('user:7', '203.0.113.50', $now);
for ($i = 0; $i < 400; $i++) $throttle->attempt('login:spray' . $i . '@example.invalid', '2001:db8:' . dechex($i) . '::1', $now + 1);
$state = file_get_contents($directory . '-bounded/state.json');
$entries = json_decode($state, true)['entries'];
check(count($entries) === 100, 'Stored entries not bounded: ' . count($entries));
check(!str_contains($state, 'spray') && !str_contains($state, '2001:db8') && !str_contains($state, 'user:7') && !str_contains($state, '203.0.113'), 'Login names or addresses stored in plain text');
check(count(array_filter($entries, fn($entry) => !isset($entry['count']))) === 1, 'Trusted address evicted before counters');
check(substr(sprintf('%o', fileperms($directory . '-bounded')), -3) === '700', 'Throttle directory is not private');
// Many attempts with new names from new networks displace each other, not a restriction that already applies.
$throttle = new DEEC_LoginThrottle($directory . '-flood', 100);
for ($i = 0; $i < 20; $i++) $throttle->attempt('user:1', '2001:db8:0:' . dechex($i) . '::1', $now);
check($throttle->attempt('user:1', '2001:db8:ffff::1', $now + 1)['wait'] > 0, 'Flood premise: account not restricted');
for ($i = 0; $i < 1000; $i++) $throttle->attempt('login:flood' . $i, '2001:db8:1:' . dechex($i) . '::1', $now + 2);
check($throttle->attempt('user:1', '2001:db8:fffe::1', $now + 3)['wait'] > 0, 'Attempts with new names and networks lifted an account restriction');
check(count(json_decode(file_get_contents($directory . '-flood/state.json'), true)['entries']) === 100, 'Flooded state not bounded');
// Logins of one account from many networks do not displace a restriction either.
for ($i = 0; $i < 300; $i++) $throttle->success('user:2', '2001:db8:2:' . dechex($i) . '::1', $now + 4);
check($throttle->attempt('user:1', '2001:db8:fffd::1', $now + 5)['wait'] > 0, 'Successful logins from many networks lifted an account restriction');
// Without a writable storage no attempt passes: the caller refuses the login instead of checking the password.
$readonly = $directory . '-readonly';
mkdir($readonly, 0500);
try { (new DEEC_LoginThrottle($readonly . '/login-rate'))->attempt('user:1', '198.51.100.7', $now); $failed = false; }
catch (RuntimeException $exception) { $failed = true; }
check($failed || posix_geteuid() === 0, 'Unusable login rate storage did not fail closed');
chmod($readonly, 0700);

// Parallel requests: exactly the free attempts pass, however many arrive at once.
$parallel = new DEEC_LoginThrottle($directory . '-parallel');
$parallel->attempt('warmup', '127.0.0.1', $now);
$pipes = [];
for ($i = 0; $i < 24; $i++) {
    $pid = pcntl_fork();
    if ($pid === 0) {
        usleep(50000);
        exit($parallel->attempt('user:9', '198.51.100.99', $now)['wait'] === 0 ? 0 : 1);
    }
    $pipes[] = $pid;
}
$accepted = 0;
foreach ($pipes as $pid) {
    pcntl_waitpid($pid, $status);
    if (pcntl_wexitstatus($status) === 0) $accepted++;
}
check($accepted === DEEC_LoginThrottle::LIMITS['pair'], "Parallel attempts accepted: $accepted");

foreach (glob($directory . '*') as $folder) {
    array_map('unlink', glob($folder . '/*'));
    rmdir($folder);
}
echo "PASS: $checks password verification, policy, timing and login throttling checks\n";
