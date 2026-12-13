
<?php

require_once __DIR__ . '/helper.php';

$error = false;
$adminError = false;
$goToNextStep = false;

$database = isset($_SESSION['db_name']) ? $_SESSION['db_name'] : '';
$username = isset($_SESSION['db_user']) ? $_SESSION['db_user'] : '';
$password = '';
$host = isset($_SESSION['db_host']) ? $_SESSION['db_host'] : 'localhost';

if (isset($_POST['database'])) {
	// A new connection needs its own import before the installation can be completed.
	unset($_SESSION['installer_imported']);
	$database = trim((string) $_POST['database']);
	$username = trim((string) ($_POST['username'] ?? ''));
	$password = (string) ($_POST['password'] ?? '');
	$host = trim((string) ($_POST['host'] ?? ''));

	// The administrator account "admin" gets its own password here; only its hash is kept until the import.
	require_once dirname(__DIR__) . '/library/DEEC/Password.php';
	$adminPassword = is_string($_POST['admin_password'] ?? null) ? $_POST['admin_password'] : '';
	if ($adminPassword === '') {
		$adminError = installerTranslate('INSTALL_ADMIN_PASSWORD_REQUIRED');
	} elseif ($adminPassword !== ($_POST['admin_password_confirm'] ?? null)) {
		$adminError = installerTranslate('INSTALL_ADMIN_PASSWORD_MISMATCH');
	} elseif ($policy = DEEC_Password::policyError($adminPassword, ['admin'])) {
		$adminError = installerTranslate(str_replace('MESSAGES_', 'INSTALL_', $policy));
	}

	if ($database === '' || $username === '' || $host === '' || $password === '') {
		$error = installerTranslate('INSTALL_CONNECTION_FIELDS');
	} else {
		try {
			mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

			$connection = new mysqli(
				$host,
				$username,
				$password,
				$database
			);

			$tables = installerTableCount($connection);
			$supported = installerPlatformSupported($connection);
			$connection->close();
			if (!$supported) throw new DomainException('unsupported_platform');
			if ($tables > 0) throw new LengthException('not_empty');

			// Save valid connection details
			$_SESSION['db_host'] = $host;
			$_SESSION['db_user'] = $username;
			$_SESSION['db_pass'] = $password;
			$_SESSION['db_name'] = $database;

			if (!$adminError) {
				$_SESSION['installer_admin_hash'] = DEEC_Password::hash($adminPassword);
				$goToNextStep = true;
			}

		} catch (LengthException $e) {
			$error = installerTranslate('INSTALL_DATABASE_NOT_EMPTY');
		} catch (DomainException $e) {
			$error = installerTranslate('INSTALL_DATABASE_PLATFORM');
		} catch (mysqli_sql_exception $e) {
			error_log('DEWAWI installer: ' . (string)$e);

			switch ((int) $e->getCode()) {
				case 1044:
					$error = installerTranslate('INSTALL_ACCESS_DENIED');
					break;

				case 1045:
					$error = installerTranslate('INSTALL_BAD_CREDENTIALS');
					break;

				case 1049:
					$error = installerTranslate('INSTALL_MISSING_DATABASE');
					break;

				case 2002:
				case 2003:
					$error = installerTranslate('INSTALL_SERVER_UNREACHABLE');
					break;

				default:
					$error = installerTranslate('INSTALL_CONNECTION_FAILED');
					break;
			}
		}
	}
}

include __DIR__ . '/templates/database.php';
