<?php

// Mailbox setup, rights, credential reuse authorization, audit trail and membership administration.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/imap_helpers.php';
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e instanceof DomainException ? $e->getMessage() : $e->getMessage() . '/' . $e->getCode(); } }
$db = Mail_Model_Database::adapter();
$ports = $fixture['ports'];
$accounts = $fixture['accounts'];
$marker = $fixture['marker'];
$state = static fn() => imapControl(['op' => 'state']);
$service = static function (int $user, int $client = 1) { mailActor($user, $client, $user === 4 ? 1 : 0); return new Mail_Service_Mailbox(); };
$log = static fn(int $id) => $db->fetchCol('SELECT action FROM mailboxlog WHERE mailboxid = ? ORDER BY id', [$id]);
$last = static fn(int $id) => $db->fetchOne('SELECT action FROM mailboxlog WHERE mailboxid = ? ORDER BY id DESC LIMIT 1', [$id]);
$clean = static fn($value) => !str_contains(json_encode($value), $marker) && !array_filter($accounts, static fn($a) => str_contains(json_encode($value, JSON_UNESCAPED_UNICODE), $a['password']));
// User 2 may set up a personal mailbox; user 7 is reserved for the HTTP checks. Defaults grant nothing.
$db->insert('user', ['id' => 8, 'name' => 'Outsider', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('user', ['id' => 7, 'name' => 'Setup user', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0, 'email' => 'setup@mail.test']);
foreach ([2, 7] as $user) $db->insert('permission', ['userid' => $user, 'clientid' => 1, 'mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])]);
$db->update('user', ['email' => 'member2@mail.test', 'smtphost' => 'mail.test', 'smtpuser' => 'smtp-owner@mail.test'], ['id = ?' => 2]);
// Saving a sending password encrypts it for its owner, server and account, as the profile and the tenant settings do.
$sealUser = static fn(int $id) => $db->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $db->fetchRow('SELECT * FROM user WHERE id = ?', [$id]), $marker)], ['id = ?' => $id]);
$sealClient = static fn(int $client) => $db->update('config', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'client', $db->fetchRow('SELECT * FROM config WHERE clientid = ?', [$client]), $marker)], ['clientid = ?' => $client]);
$sealUser(2);
$db->update('mailbox', ['syncenabled' => 0], ['id > ?' => 0]);

// --- Rights: setup needs the explicit permission; administration alone grants no reading ---
$member = $service(1);
check($member->available() && !$member->canCreatePersonal(), 'Member without setup permission');
check(fails(fn() => $member->defaults('personal')) === 'MAIL_DENIED/403' && fails(fn() => $member->defaults('shared')) === 'MAIL_DENIED/403', 'No setup without permission');
check(!array_filter($member->overview(), static fn($row) => $row['role'] !== 'member') && !array_filter($member->overview(), static fn($row) => array_key_exists('credential', $row) || array_key_exists('authfingerprint', $row)), 'Members see their mailboxes without secrets');
$outsider = $service(8);
check(!$outsider->available(), 'No mailbox, no permission: page unavailable');
check(fails(fn() => $service(4, 2)) === 'MAIL_DENIED/403', 'Administrator switched into another tenant administers nothing there');
$db->insert('permission', ['userid' => 1, 'clientid' => 1, 'mail' => json_encode(['mailbox' => ['add', 'edit']])]);
check(fails(fn() => $service(1, 2)) === 'MAIL_DENIED/403' && $service(1)->canCreatePersonal(), 'Setup permission applies only in the own tenant');
$db->delete('permission', ['userid = ?' => 1]);

// --- Prefill and discovery without credentials ---
$owner = $service(2);
$defaults = $owner->defaults('personal');
check($defaults['address'] === 'smtp-owner@mail.test' && $defaults['imapuser'] === 'smtp-owner@mail.test' && $defaults['name'] === 'Member 2' && $defaults['reuse'] === true && $clean($defaults), 'Prefill from the own sending account');
imapControl(['op' => 'reset']);
$found = $owner->discover('personal', 'someone@srv.test', microtime(true) + 20);
check($found !== null && $found['imaphost'] === 'mail.test' && $found['imapport'] === $ports['main'] && $found['imapsecurity'] === 'tls' && $found['reuse'] === false && $found['oauth'] === false, 'RFC 6186 discovery: ' . json_encode($found));
check($owner->discover('personal', 'nobody@unknown.test', microtime(true) + 20) === null && $owner->discover('personal', 'not an address', microtime(true) + 5) === null, 'No endpoint guessed');
$commands = array_column($state()['log'], 'command');
check(!preg_grep('/^(LOGIN|AUTHENTICATE)/', $commands) && array_sum($state()['marker']) === 0, 'Discovery never logs in');
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => ['capabilities' => ['IMAP4rev1', 'LOGINDISABLED', 'AUTH=XOAUTH2']]]);
check($owner->discover('personal', 'someone@srv.test', microtime(true) + 20)['oauth'] === true, 'Password login not offered is reported');
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => []]);

// --- Reuse of the sending password only for the same host and account ---
$input = ['name' => 'Mein Postfach', 'address' => 'smtp-owner@mail.test', 'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => 'smtp-owner@mail.test'];
imapControl(['op' => 'reset']);
check(fails(fn() => $owner->save(null, 'personal', ['reuse' => '1', 'imaphost' => 'attacker.test', 'imapport' => $ports['attacker']] + $input, '127.0.0.1')) === 'MAIL_SETUP_PASSWORD_REQUIRED', 'Reuse for another host refused');
check(fails(fn() => $owner->save(null, 'personal', ['reuse' => '1', 'imapuser' => 'smtp-shared@mail.test'] + $input, '127.0.0.1')) === 'MAIL_SETUP_PASSWORD_REQUIRED', 'Reuse for another account refused');
check(fails(fn() => $owner->save(null, 'personal', ['reuse' => '1', 'imaphost' => 'localhost'] + $input, '127.0.0.1')) === 'MAIL_SETUP_PASSWORD_REQUIRED', 'Reuse decided by host name, not by a shared address');
check(array_sum($state()['marker']) === 0 && $state()['log'] === [] && !$db->fetchOne('SELECT COUNT(*) FROM mailbox WHERE address = ?', ['smtp-owner@mail.test']), 'Refused reuse contacted no server: ' . json_encode($state()['log']));
// Review finding A: a sending host changed without entering the password again never makes a server trusted, even when it
// equals the IMAP host. The same holds for an account name that differs only in case (users always send over 465/TLS,
// so their unused transport field does not count; the tenant port and transport are checked below).
$attackerInput = ['reuse' => '1', 'imaphost' => 'attacker.test', 'imapport' => $ports['attacker']] + $input;
foreach (['host' => ['smtphost' => 'attacker.test'], 'account case' => ['smtpuser' => 'SMTP-Owner@mail.test']] as $label => $change) {
	$before = $db->fetchRow('SELECT smtphost, smtpsecure, smtpuser FROM user WHERE id = 2');
	$db->update('user', $change, ['id = ?' => 2]);
	imapControl(['op' => 'reset']);
	$target = $label === 'host' ? $attackerInput : ['reuse' => '1'] + $input;
	check(fails(fn() => $owner->save(null, 'personal', $target + ['credentialsource' => 'user_smtp', 'smtpcredential' => 'forged'], '127.0.0.1')) === 'MAIL_SETUP_PASSWORD_REQUIRED'
		&& array_sum($state()['marker']) === 0 && $state()['log'] === [] && !$owner->defaults('personal')['reuse'], 'Unbound sending password after a changed ' . $label . ' is not reused and contacts no server');
	$db->update('user', $before, ['id = ?' => 2]);
}
check(fails(fn() => $owner->save(null, 'personal', ['reuse' => '1', 'imapuser' => 'SMTP-OWNER@mail.test'] + $input, '127.0.0.1')) === 'MAIL_SETUP_PASSWORD_REQUIRED' && $state()['log'] === [], 'Account names are compared exactly');
$db->update('user', ['smtpcredential' => null, 'smtppass' => $marker, 'smtpbinding' => DEEC_Mail_Credentials::smtpBinding('user', 2, ['smtpport' => 0] + $db->fetchRow('SELECT * FROM user WHERE id = 2'))], ['id = ?' => 2]);
check(!$owner->defaults('personal')['reuse'] && Mail_Service_Account::smtp($db, ['type' => 'personal', 'owneruserid' => 2, 'clientid' => 1], 'user_smtp') === null, 'A plaintext sending password is never offered, even with a valid unencrypted binding');
$db->update('user', ['smtppass' => null, 'smtpbinding' => null, 'smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', ['id' => 7] + $db->fetchRow('SELECT * FROM user WHERE id = 2'), $marker)], ['id = ?' => 2]);
check(!$owner->defaults('personal')['reuse'], 'A ciphertext copied from another user does not count');
$sealUser(2);
$created = $owner->save(null, 'personal', ['reuse' => '1', 'credentialsource' => 'client_smtp', 'credential' => 'x'] + $input, '127.0.0.1');
$personal = $created['id'];
$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$personal]);
check($created['tested'] && $state()['marker']['main'] === 1 && $state()['marker']['attacker'] === 0, 'Connection test with the authorized sending password');
check($row['type'] === 'personal' && (int)$row['owneruserid'] === 2 && $row['credentialsource'] === 'user_smtp' && $row['credential'] === null && (int)$row['authorizedby'] === 2 && $row['syncenabled'] === '1' && $row['syncrequested'] !== null && $row['verified'] !== null, 'Personal mailbox stored; submitted source ignored');
check($db->fetchCol('SELECT userid FROM mailboxuser WHERE mailboxid = ?', [$personal]) === ['2'] && $log($personal) === ['created', 'credential_authorized'], 'Owner is the only member; setup logged');
check($owner->find($personal)['role'] === 'owner' && $owner->find($personal)['manage'] && $clean($owner->find($personal)) && !array_key_exists('authfingerprint', $owner->find($personal)), 'Owner view without secrets');

// --- Own password: wrong ones are not stored; stored ones never go to a new endpoint ---
imapControl(['op' => 'reset']);
check(fails(fn() => $owner->save($personal, 'personal', ['password' => 'wrong'] + $input, '127.0.0.1')) === 'MAIL_STATUS_AUTH', 'Rejected login reported, nothing changed');
check($db->fetchOne('SELECT credentialsource FROM mailbox WHERE id = ?', [$personal]) === 'user_smtp', 'Failed test leaves the mailbox unchanged');
$owner->save($personal, 'personal', ['password' => $accounts['owner']['password'], 'imapuser' => 'owner@mail.test'] + $input, '127.0.0.1');
$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$personal]);
check($row['credentialsource'] === 'imap' && str_starts_with($row['credential'], 'v1:') && !str_contains($row['credential'], $accounts['owner']['password']) && Mail_Service_Account::password($db, $row) === $accounts['owner']['password'], 'Mailbox password stored encrypted');
$saved = $owner->save($personal, 'personal', ['name' => 'Renamed', 'imapuser' => 'owner@mail.test'] + $input, '127.0.0.1');
check($saved['tested'] === false && $db->fetchOne('SELECT name FROM mailbox WHERE id = ?', [$personal]) === 'Renamed', 'Name change keeps the stored password without a new test');
imapControl(['op' => 'reset']);
check(fails(fn() => $owner->save($personal, 'personal', ['imaphost' => 'attacker.test', 'imapport' => $ports['attacker'], 'imapuser' => 'owner@mail.test'] + $input, '127.0.0.1')) === 'MAIL_SETUP_PASSWORD_REQUIRED' && $state()['log'] === [], 'Stored password never sent to a changed endpoint');
check($log($personal) === ['created', 'credential_authorized', 'updated', 'credential_changed', 'updated'], 'Changes logged: ' . json_encode($log($personal)));
check(!$db->fetchOne('SELECT COUNT(*) FROM mailboxlog WHERE action LIKE ?', ['%' . $marker . '%']), 'Log holds codes only');

// --- Other users and administrators ---
check(fails(fn() => $service(1)->find($personal)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $service(1)->act($personal, 'pause')) === 'MAIL_NOT_FOUND/404', 'Personal mailbox invisible to others');
check(fails(fn() => $service(7)->save($personal, 'personal', $input, '127.0.0.1')) === 'MAIL_DENIED/403', 'Another user with setup permission cannot change it');
$admin = $service(4);
$adminView = $admin->find($personal);
check($adminView['role'] === 'admin' && !$adminView['manage'] && !$adminView['member'] && $adminView['ownername'] === 'Member 2', 'Administrator sees owner and status');
check(fails(fn() => $admin->save($personal, 'personal', $input, '127.0.0.1')) === 'MAIL_DENIED/403' && fails(fn() => $admin->remove($personal)) === 'MAIL_DENIED/403' && fails(fn() => $admin->act($personal, 'resume')) === 'MAIL_DENIED/403', 'Administrator cannot change a personal mailbox');
$admin->act($personal, 'pause');
check($db->fetchOne('SELECT syncenabled FROM mailbox WHERE id = ?', [$personal]) === '0' && $last($personal) === 'paused', 'Administrator can pause');
mailActor(4, 1, 1);
check(!in_array($personal, array_column((new Mail_Model_Inbox())->mailboxes(), 'id'), true) && fails(fn() => (new Mail_Model_Inbox())->messages($personal, 1)) === 'MAIL_NOT_FOUND/404', 'Administration grants no reading');
$owner = $service(2);
$owner->act($personal, 'resume');
check($db->fetchOne('SELECT syncenabled FROM mailbox WHERE id = ?', [$personal]) === '1', 'Owner resumes');

// --- Shared mailbox: administrators only, explicit members ---
check(fails(fn() => $service(7)->defaults('shared')) === 'MAIL_DENIED/403', 'Shared setup needs administration');
$admin = $service(4);
$shared = $admin->save(null, 'shared', ['name' => 'Team', 'address' => 'shared@mail.test', 'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => 'shared@mail.test', 'password' => $accounts['shared']['password']], '127.0.0.1')['id'];
check($db->fetchOne('SELECT COUNT(*) FROM mailboxuser WHERE mailboxid = ?', [$shared]) === '0', 'Creating a shared mailbox grants nobody access');
check(fails(fn() => $admin->member($shared, 3, true, false)) === 'MAIL_MEMBER_INVALID' && fails(fn() => $admin->member($shared, 6, true, false)) === 'MAIL_MEMBER_INVALID' && fails(fn() => $admin->member($shared, 99, true, false)) === 'MAIL_MEMBER_INVALID', 'Only active users of the home tenant');
check(fails(fn() => $admin->member($shared, 4, true, false)) === 'MAIL_MEMBER_SELF_CONFIRM', 'Self-assignment needs confirmation');
$admin->member($shared, 1, true, false);
$admin->member($shared, 4, true, true);
check($log($shared) === ['created', 'credential_changed', 'member_added', 'member_self_added'] && $db->fetchCol('SELECT userid FROM mailboxlog WHERE mailboxid = ? AND userid IS NOT NULL ORDER BY id', [$shared]) === ['1', '4'], 'Membership changes logged');
$members = $admin->members($shared);
check(array_column($members['members'], 'id') === ['1', '4'] && !in_array('3', array_column($members['candidates'], 'id'), true) && !in_array('6', array_column($members['candidates'], 'id'), true), 'Member candidates from the home tenant only');
// Deactivated, deleted and moved accounts stay listed until removed, marked as without access.
check(array_column($members['members'], 'active', 'id') == [1 => 1, 4 => 1], 'Active members marked as such');
foreach ([['activated' => 0], ['deleted' => 1], ['clientid' => 2]] as $change) {
	$db->update('user', $change, ['id = ?' => 1]);
	check(array_column($admin->members($shared)['members'], 'active', 'id') == [1 => 0, 4 => 1], 'Member without access marked: ' . json_encode($change));
	$db->update('user', ['activated' => 1, 'deleted' => 0, 'clientid' => 1], ['id = ?' => 1]);
}
$member = $service(1);
check($member->find($shared)['role'] === 'member' && !$member->find($shared)['manage'] && $member->history($shared) === [], 'Members see status only');
check(fails(fn() => $member->members($shared)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $member->act($shared, 'pause')) === 'MAIL_DENIED/403' && fails(fn() => $member->member($shared, 2, true, false)) === 'MAIL_NOT_FOUND/404', 'Members cannot administer');
$member->act($shared, 'request');
check($db->fetchOne('SELECT syncrequested FROM mailbox WHERE id = ?', [$shared]) !== null, 'Members may request retrieval');
$admin = $service(4);
$admin->member($shared, 1, false, false);
check($last($shared) === 'member_removed' && count($admin->history($shared)) === 5, 'Removal logged and visible to administrators');

// --- Tenant sending password for shared mailboxes, re-authorization after changes ---
$db->insert('config', ['clientid' => 1, 'smtphost' => 'mail.test', 'smtpport' => 587, 'smtpsecure' => 'tls', 'smtpuser' => 'smtp-shared@mail.test']);
$sealClient(1);
imapControl(['op' => 'reset']);
$sharedInput = ['name' => 'Team', 'address' => 'shared@mail.test', 'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => 'smtp-shared@mail.test', 'reuse' => '1'];
$admin->save($shared, 'shared', $sharedInput, '127.0.0.1');
check($db->fetchOne('SELECT credentialsource FROM mailbox WHERE id = ?', [$shared]) === 'client_smtp' && $state()['marker']['main'] === 1, 'Administrator authorizes the tenant sending password');
$db->update('config', ['smtphost' => 'smtp.provider.test'], ['clientid = ?' => 1]);
$db->update('mailbox', ['imaphost' => 'imap.provider.test', 'syncblocked' => 1, 'syncstatus' => 'authorization_required'], ['id = ?' => $shared]);
check(fails(fn() => Mail_Service_Account::password($db, $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$shared]))) === 'authorization_required', 'Changed account needs confirmation');
check(fails(fn() => $service(1)->confirm($shared)) === 'MAIL_DENIED/403', 'Only administrators confirm shared mailboxes');
$admin = $service(4);
imapControl(['op' => 'reset']);
check(fails(fn() => $admin->confirm($shared)) === 'MAIL_SETUP_PASSWORD_REQUIRED' && $state()['log'] === [] && $last($shared) !== 'reauthorized', 'Tenant host changed without the password: not confirmed, even for an operator mapping');
$sealClient(1);
$admin->confirm($shared);
$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$shared]);
check(Mail_Service_Account::password($db, $row) === $marker && $row['syncblocked'] === '0' && $last($shared) === 'reauthorized', 'Confirmed after the password was saved for the operator-mapped host');
$db->update('config', ['smtpport' => 2525], ['clientid = ?' => 1]);
check(fails(fn() => Mail_Service_Account::password($db, $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$shared]))) === 'authorization_required', 'Changed sending port without the password stops the automatic reuse');
$db->update('config', ['smtpport' => 587, 'smtpsecure' => 'ssl'], ['clientid = ?' => 1]);
check(fails(fn() => Mail_Service_Account::password($db, $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$shared]))) === 'authorization_required', 'Changed sending transport without the password stops the automatic reuse');
$db->update('config', ['smtpsecure' => 'tls'], ['clientid = ?' => 1]);
check(Mail_Service_Account::password($db, $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$shared])) === $marker, 'Restored settings make the password usable again');
// The tenant settings encrypt a new password for the saved settings; other fields alone and an empty field keep it.
require_once $root . '/application/modules/admin/controllers/ConfigController.php';
$config = (new ReflectionClass('Admin_ConfigController'))->newInstanceWithoutConstructor();
$save = new ReflectionMethod($config, 'beforeEditSave');
$configRow = $db->fetchRow('SELECT * FROM config WHERE clientid = 1');
$saved = $save->invoke($config, ['smtppass' => 'new-secret', 'smtphost' => 'smtp2.provider.test'], ['smtppass' => ''] + $configRow);
check(str_starts_with($saved['smtpcredential'], 'v2:') && !str_contains($saved['smtpcredential'], 'new-secret') && $saved['smtppass'] === null && $saved['smtpbinding'] === null && !array_key_exists('smtppassremove', $saved)
	&& DEEC_Mail_Smtp::password('client', $saved + $configRow) === 'new-secret' && fails(fn() => DEEC_Mail_Smtp::password('client', ['smtpcredential' => $saved['smtpcredential']] + $configRow)) === DEEC_Mail_Smtp::REAUTHORIZE, 'Tenant settings encrypt a saved password for its server only');
check(!array_key_exists('smtpcredential', $save->invoke($config, ['smtphost' => 'attacker.test'], $configRow)) && !array_key_exists('smtpcredential', $save->invoke($config, ['smtppass' => null], $configRow))
	&& !array_key_exists('smtpcredential', $save->invoke($config, ['smtppass' => ''], $configRow)) && $save->invoke($config, ['smtppassremove' => true], $configRow) === ['smtpcredential' => null, 'smtppass' => null, 'smtpbinding' => null],
	'Other fields and an empty field keep the stored password; only the explicit removal clears it');
$db->update('config', ['smtphost' => 'attacker.test'], ['clientid = ?' => 1]);
check(fails(fn() => $admin->confirm($shared)) === 'MAIL_SETUP_PASSWORD_REQUIRED', 'Confirmation refused for an untrusted host');
$db->update('config', ['smtphost' => 'mail.test'], ['clientid = ?' => 1]);

// --- Remove hides and stops; setting up the same address again restores the mailbox ---
$owner = $service(2);
$owner->remove($personal);
check($db->fetchRow('SELECT deleted, syncenabled FROM mailbox WHERE id = ?', [$personal]) === ['deleted' => '1', 'syncenabled' => '0'] && !in_array($personal, array_column($owner->overview(), 'id'), true), 'Removed mailbox hidden and stopped');
check(fails(fn() => $owner->find($personal)) === 'MAIL_NOT_FOUND/404', 'Removed mailbox not reachable');
$restored = $owner->save(null, 'personal', ['reuse' => '1', 'imapuser' => 'smtp-owner@mail.test'] + $input, '127.0.0.1');
check($restored['id'] === $personal && $db->fetchOne('SELECT deleted FROM mailbox WHERE id = ?', [$personal]) === '0' && in_array('restored', $log($personal), true), 'Same address restores the mailbox');
check(fails(fn() => $service(7)->save(null, 'personal', ['reuse' => '', 'password' => 'x'] + $input, '127.0.0.1')) === 'MAIL_SETUP_ADDRESS_EXISTS', 'An address of another user cannot be taken over');

// --- Connection tests are rate limited per user ---
$setup = $service(7);
imapControl(['op' => 'reset']);
$attempts = 0;
while (($result = fails(fn() => $setup->save(null, 'personal', ['name' => 'Rate', 'address' => 'rate@mail.test', 'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => 'client@mail.test', 'password' => 'wrong'], '127.0.0.1'))) === 'MAIL_STATUS_AUTH' && $attempts < 20) $attempts++;
check($attempts === Mail_Service_Mailbox::TEST_LIMIT && $result === 'MAIL_SETUP_RATE_LIMITED', 'Connection tests limited: ' . $attempts . ' ' . $result);
check(count(preg_grep('/^AUTHENTICATE/', array_column($state()['log'], 'command'))) === Mail_Service_Mailbox::TEST_LIMIT, 'Limited attempt reached no server');
check($db->fetchOne('SELECT COUNT(*) FROM mailbox WHERE address = ?', ['rate@mail.test']) === '0', 'Failed tests store nothing');
array_map('unlink', glob($work . '/cache/submission-rate/*.json'));

// --- A lost key is never replaced while stored passwords exist, and no password is sent before that is known ---
$keyFile = $work . DEEC_Mail_Credentials::FILE;
check(is_file($keyFile) && (bool)$db->fetchOne('SELECT 1 FROM mailbox WHERE credential IS NOT NULL LIMIT 1') && DEEC_Mail_Credentials::ready($db), 'Fixture holds stored passwords and a usable key');
rename($keyFile, $keyFile . '.lost');
imapControl(['op' => 'reset']);
$lost = fails(fn() => $service(7)->save(null, 'personal', ['name' => 'Lost', 'address' => 'lost@mail.test', 'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls',
	'imapuser' => 'client@mail.test', 'password' => $accounts['client']['password']], '127.0.0.1'));
check($lost === 'MAIL_SETUP_KEY_MISSING' && $state()['log'] === [] && !is_file($keyFile) && !$db->fetchOne('SELECT COUNT(*) FROM mailbox WHERE address = ?', ['lost@mail.test']), 'Missing key: clear refusal, no replacement key, no server contact: ' . $lost);
$sealed = $db->fetchRow('SELECT * FROM mailbox WHERE credentialsource = ? AND credential IS NOT NULL LIMIT 1', ['imap']);
check($sealed && fails(fn() => Mail_Service_Account::password($db, $sealed)) === 'credential_missing', 'Worker reports a missing key as credentials to re-enter, without trying to log in');
rename($keyFile . '.lost', $keyFile);
check(DEEC_Mail_Credentials::ready($db) && file_exists($keyFile), 'Restored key is usable again');

// --- Review finding B: a changed server or user name never mixes the messages of two accounts ---
$unlimit = static fn() => array_map('unlink', glob($work . '/cache/submission-rate/*.json'));
$unlimit();
foreach (['client' => 'Client', 'owner' => 'Owner'] as $name => $label) {
	for ($i = 1; $i <= 3; $i++) imapControl(['op' => 'add', 'mailbox' => $name, 'data' => imapMessage("$label identity $i"), 'internaldate' => sprintf('03-Dec-2026 10:%02d:00 +0000', $i)]);
	// Both accounts report the same UIDVALIDITY and the same UIDs.
	imapControl(['op' => 'uidvalidity', 'mailbox' => $name, 'value' => 777]);
}
$admin = $service(4);
$identityInput = ['name' => 'Identity', 'address' => 'identity@mail.test', 'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => 'client@mail.test'];
$identity = $admin->save(null, 'shared', $identityInput + ['password' => $accounts['client']['password']], '127.0.0.1')['id'];
$admin->member($identity, 1, true, false);
$sync = static fn(int $box) => (new Mail_Service_Sync($db))->run(1, $box, microtime(true) + 60);
$snapshot = static fn(int $box) => $db->fetchAll('SELECT id, sourcekey, folder, uidvalidity, uid, rawsha256, serverremoved FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$box]);
check($sync($identity)['status'] === 'ok', 'Identity mailbox retrieved');
$stored = $snapshot($identity);
$first = (int)$stored[0]['id'];
$db->insert('mailmessageuser', ['clientid' => 1, 'mailmessageid' => $first, 'userid' => 1, 'seen' => 1, 'modified' => gmdate('Y-m-d H:i:s')]);
$keep = static fn() => [$snapshot($identity), $db->fetchCol('SELECT userid FROM mailboxuser WHERE mailboxid = ? ORDER BY userid', [$identity]), $db->fetchOne('SELECT seen FROM mailmessageuser WHERE mailmessageid = ?', [$first])];
$before = $keep();
check(count($stored) >= 6 && $before[1] === ['1'] && $before[2] === '1', 'Retrieved messages, a member and a read state');

$unlimit();
$admin->save($identity, 'shared', $identityInput + ['password' => $accounts['client']['password']], '127.0.0.1');
check($keep() === $before && $sync($identity)['imported'] === 0, 'Password change of the same account keeps identities and read states');
$admin->save($identity, 'shared', ['imapsecurity' => 'starttls', 'imapport' => $ports['starttls'], 'password' => $accounts['client']['password']] + $identityInput, '127.0.0.1');
check($keep() === $before && $sync($identity)['imported'] === 0, 'Changed transport of the same server keeps the mailbox');
$unlimit();
imapControl(['op' => 'reset']);
$admin->save($identity, 'shared', ['imaphost' => 'imap.provider.test', 'password' => $accounts['client']['password']] + $identityInput, '127.0.0.1');
$commands = array_column($state()['log'], 'command');
check($db->fetchOne('SELECT imaphost FROM mailbox WHERE id = ?', [$identity]) === 'imap.provider.test' && preg_grep('/BODY\.PEEK/', $commands) && !preg_grep('/^(SELECT|STORE|EXPUNGE)/', $commands), 'Other host name of the same mailbox proven by identical messages (read-only)');
check($keep() === $before && ($result = $sync($identity))['imported'] === 0 && $result['linked'] === 0, 'Proven host change keeps identities and imports nothing twice');
$unlimit();
// Another account with identical UIDVALIDITY and UIDs, on the same and on another server name.
foreach (['other account' => ['imapuser' => 'owner@mail.test'], 'other account and host' => ['imapuser' => 'owner@mail.test', 'imaphost' => 'mail.test']] as $label => $change) {
	$changed = fails(fn() => $admin->save($identity, 'shared', $change + ['password' => $accounts['owner']['password']] + $identityInput, '127.0.0.1'));
	check($changed === 'MAIL_SETUP_ACCOUNT_CHANGED' && $db->fetchOne('SELECT imapuser FROM mailbox WHERE id = ?', [$identity]) === 'client@mail.test' && $keep() === $before, 'Refused for ' . $label . ': ' . $changed);
}
check($sync($identity)['imported'] === 0 && $keep() === $before, 'Previous account still retrieved unchanged');
// Same address, removed and set up again with another account: not attached to the old messages.
$admin->act($identity, 'pause');
check(fails(fn() => $admin->save($identity, 'shared', ['imapuser' => 'owner@mail.test', 'password' => $accounts['owner']['password']] + $identityInput, '127.0.0.1')) === 'MAIL_SETUP_ACCOUNT_CHANGED', 'Paused mailbox: same rule');
$admin->remove($identity);
$unlimit();
check(fails(fn() => $admin->save(null, 'shared', ['imapuser' => 'owner@mail.test', 'password' => $accounts['owner']['password']] + $identityInput, '127.0.0.1')) === 'MAIL_SETUP_ACCOUNT_CHANGED'
	&& $db->fetchOne('SELECT deleted FROM mailbox WHERE id = ?', [$identity]) === '1' && $keep() === $before, 'Removed mailbox is not restored for another account with the same address');
check($admin->save(null, 'shared', ['imaphost' => 'imap.provider.test', 'password' => $accounts['client']['password']] + $identityInput, '127.0.0.1')['id'] === $identity
	&& $db->fetchOne('SELECT deleted FROM mailbox WHERE id = ?', [$identity]) === '0' && $keep() === $before, 'Restored for the same account with messages, members and read states');
// A running retrieval finishes before the account may change; other changes do not wait.
$other = Zend_Db::factory('Pdo_Mysql', $db->getConfig());
$other->fetchOne('SELECT GET_LOCK(?, 0)', [Mail_Service_Sync::lock(1, $identity)]);
$unlimit();
imapControl(['op' => 'reset']);
check(fails(fn() => $admin->save($identity, 'shared', ['imaphost' => 'mail.test', 'password' => $accounts['client']['password']] + $identityInput, '127.0.0.1')) === 'MAIL_SETUP_BUSY' && $state()['log'] === []
	&& $db->fetchOne('SELECT imaphost FROM mailbox WHERE id = ?', [$identity]) === 'imap.provider.test', 'Account change during a retrieval refused without server contact');
check($admin->save($identity, 'shared', ['name' => 'Identity renamed', 'imaphost' => 'imap.provider.test'] + $identityInput, '127.0.0.1')['tested'] === false, 'Name change does not wait for the retrieval');
$other->fetchOne('SELECT RELEASE_LOCK(?)', [Mail_Service_Sync::lock(1, $identity)]);
// Without retrieved messages another account may take over; skip marks of the previous one are cleared.
$unlimit();
$empty = $admin->save(null, 'shared', ['name' => 'Empty', 'address' => 'empty@mail.test', 'password' => $accounts['client']['password']] + $identityInput, '127.0.0.1')['id'];
(new Mail_Service_Sync($db, ['messages' => 0]))->run(1, $empty, microtime(true) + 60);
$folder = $db->fetchRow('SELECT * FROM mailfolder WHERE mailboxid = ?', [$empty]);
$db->insert('mailskip', ['clientid' => 1, 'mailfolderid' => $folder['id'], 'uidvalidity' => 777, 'uid' => 1, 'reason' => 'invalid', 'created' => gmdate('Y-m-d H:i:s')]);
$admin->save($empty, 'shared', ['name' => 'Empty', 'address' => 'empty@mail.test', 'imapuser' => 'owner@mail.test', 'password' => $accounts['owner']['password']] + $identityInput, '127.0.0.1');
check($folder['uidvalidity'] === '777' && $db->fetchOne('SELECT uidvalidity FROM mailfolder WHERE id = ?', [$folder['id']]) === null && !$db->fetchOne('SELECT COUNT(*) FROM mailskip WHERE mailfolderid = ?', [$folder['id']]), 'Message-free mailbox changes account; previous skip marks cleared');
check(($result = $sync($empty))['imported'] >= 3 && !$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND subject LIKE ?', [$empty, 'Client identity%']), 'New account retrieved completely, nothing of the previous one');
// A mailbox with imported .eml files only (E1A) is connected to IMAP; its files stay.
$db->insert('mailbox', ['clientid' => 1, 'name' => 'E1A', 'address' => 'e1a@mail.test', 'created' => gmdate('Y-m-d H:i:s')]);
$e1a = (int)$db->lastInsertId();
$eml = (new Mail_Service_Import($db, 4))->import(1, $e1a, imapMessage('Uploaded file only'));
$unlimit();
check($admin->save($e1a, 'shared', ['name' => 'E1A', 'address' => 'e1a@mail.test', 'password' => $accounts['client']['password']] + $identityInput, '127.0.0.1')['tested'] && $sync($e1a)['status'] === 'ok'
	&& $db->fetchOne('SELECT source FROM mailmessage WHERE id = ?', [$eml['id']]) === 'import', 'Existing E1A mailbox connected to IMAP, imported files kept');
$unlimit();
$admin->member($identity, 1, false, false);
foreach ([$identity, $empty, $e1a] as $box) $admin->remove($box);

// --- Review finding D: password length matches the encrypted column ---
$column = (int)$db->fetchOne("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailbox' AND COLUMN_NAME = 'credential'");
foreach (['short' => 'a', 'longest single-byte' => str_repeat('x', 725), 'longest multibyte' => str_repeat('🔑', 181) . 'x', 'four-byte only' => str_repeat('🔑', 181)] as $label => $password) {
	$stored = DEEC_Mail_Credentials::encrypt($db, 1, 999, $password);
	check(strlen($stored['credential']) <= $column && DEEC_Mail_Credentials::decrypt(1, 999, $stored['credential'], $stored['credentialkey']) === $password, 'Encrypted and decrypted within the column: ' . $label);
}
check(strlen(DEEC_Mail_Credentials::encrypt($db, 1, 999, str_repeat('x', 726))['credential']) > $column, 'One byte more would not fit the column');
$longInput = ['name' => 'Long', 'address' => 'reconcile@mail.test', 'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => 'reconcile@mail.test'];
$unlimit();
imapControl(['op' => 'reset']);
$long = $admin->save(null, 'shared', $longInput + ['password' => $accounts['reconcile']['password']], '127.0.0.1');
check($long['tested'] && Mail_Service_Account::password($db, $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$long['id']])) === $accounts['reconcile']['password'], 'Longest multibyte password tested by login, stored and decrypted unchanged');
$existing = $db->fetchOne('SELECT credential FROM mailbox WHERE id = ?', [$long['id']]);
imapControl(['op' => 'reset']);
foreach (['one byte more' => $accounts['reconcile']['password'] . 'x', 'multibyte overflow' => str_repeat('ü', 363)] as $label => $password) {
	check(fails(fn() => $admin->save($long['id'], 'shared', $longInput + ['password' => $password], '127.0.0.1')) === 'MAIL_SETUP_PASSWORD_TOO_LONG', 'Refused: ' . $label);
}
check($state()['log'] === [] && $db->fetchOne('SELECT credential FROM mailbox WHERE id = ?', [$long['id']]) === $existing, 'Overlong passwords refused without server contact; stored password unchanged');
$admin->remove($long['id']);

// The HTTP checks expect user 2 without mailbox and permission again.
$service(2)->remove($personal);
$db->delete('permission', ['userid = ?' => 2]);
$db->update('mailbox', ['syncenabled' => 0], ['id > ?' => 0]);
echo "PASS: $checks mailbox setup, rights, credential reuse, audit and membership checks\n";
