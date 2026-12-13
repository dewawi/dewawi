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

// New passwords: length, known and personal values; no trimming, no composition rules.
$policy = [
    ['abc1234', 'MESSAGES_PASSWORD_TOO_SHORT'], ['admin', 'MESSAGES_PASSWORD_TOO_SHORT'], ['äöüßäöü', 'MESSAGES_PASSWORD_TOO_SHORT'],
    ['äöüßäöüx', null], ['abcdefgh', null], ['  leerzeichen  ', null], ['Passwort', 'MESSAGES_PASSWORD_COMMON'], ['12345678', 'MESSAGES_PASSWORD_COMMON'],
    ['administrator', 'MESSAGES_PASSWORD_COMMON'], ['max.mustermann', 'MESSAGES_PASSWORD_PERSONAL'], ['Max@Example.invalid', 'MESSAGES_PASSWORD_PERSONAL'],
    [str_repeat('Lange Passphrase ', 60), null], [str_repeat('x', 1025), 'MESSAGES_PASSWORD_TOO_LONG'], ["abcdefgh\0", 'MESSAGES_PASSWORD_INVALID'], ["abcdefgh\xff", 'MESSAGES_PASSWORD_INVALID'],
];
foreach ($policy as [$password, $expected]) {
    check(DEEC_Password::policyError($password, ['max.mustermann', 'max@example.invalid', '']) === $expected, 'Policy result for ' . json_encode(mb_substr($password, 0, 20)));
}
check(DEEC_Password::verify('  leerzeichen  ', DEEC_Password::hash('  leerzeichen  '))['valid'] && !DEEC_Password::verify('leerzeichen', DEEC_Password::hash('  leerzeichen  '))['valid'], 'Password was trimmed');
check(DEEC_Password::isDefault('admin') && !DEEC_Password::isDefault('Admin') && !DEEC_Password::isDefault('admin '), 'Default password detection');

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
