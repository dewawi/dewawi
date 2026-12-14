<?php

	// The configuration activates the installation, so it is written only after a complete import.
	if (empty($_SESSION['installer_imported'])) {
		echo '<div class="error">' . installerText('INSTALL_IMPORT_REQUIRED') . '</div>';
		echo '<p><a href="index.php" class="button">' . installerText('INSTALL_CANCEL') . '</a></p>';
		return;
	}

	$host = $_SESSION['db_host'];
	$username = $_SESSION['db_user'];
	$password = $_SESSION['db_pass'];
	$database = $_SESSION['db_name'];

	// save settings in database config file
	// load template
	$template = file_get_contents("config/database_template.ini");
	$template = str_replace("%%host%%", $host, $template);
	$template = str_replace("%%username%%", $username, $template);
	$template = str_replace("%%password%%", $password, $template);
	$template = str_replace("%%database%%", $database, $template);
	
	// write config file; the session then no longer keeps the database password
	$dbFile = dirname(getenv('SCRIPT_FILENAME'))."/".$config['applicationPath'].$config['database_file'];
	if (file_put_contents($dbFile, $template) !== false) unset($_SESSION['db_host'], $_SESSION['db_user'], $_SESSION['db_pass'], $_SESSION['db_name'], $_SESSION['installer_imported']);

	include("templates/done.php");
