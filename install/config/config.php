<?php
	require_once dirname(__DIR__, 2) . '/library/DEEC/Version.php';
	$config['header'] = "DEWAWI Setup Wizard";
	$config['applicationPath'] = "../";
	$config['database_file'] = "configs/database.ini";

	// INTRODUCTION
	$introduction = array();
	$introduction["product"] = "DEWAWI";
	$introduction["productVersion"] = dewawiVersion() ?? installerText('INSTALL_VERSION_UNKNOWN');
	$introduction["company"] = "DEWAWI Open Source";

	// SERVER REQUIREMENTS
	$requirements = array();
	// PHP 8.2 on 64-bit and the extensions required by the application and composer.lock.
	$requirements["phpVersion"] = "8.2";
	$requirements["extensions"] = array("ctype", "curl", "dom", "fileinfo", "filter", "gd", "hash", "iconv", "intl", "json", "libxml", "mbstring", "mysqli", "openssl", "pcre", "pdo_mysql", "simplexml", "xml", "xmlreader", "xmlwriter", "zip", "zlib");
	// Runtime libraries shipped in the release package (vendor/, built with Composer).
	$requirements["libraries"] = "vendor/autoload.php";

	// FILE PERMISSIONS
	// r = readable, w = writable, x = executable
	$filePermissions = array();
	$filePermissions["cache"] = "rw";
	$filePermissions["configs"] = "rw";
	$filePermissions["files"] = "rw";
	$filePermissions["files/library"] = "rw";
	$filePermissions["media"] = "rw";
	$filePermissions["session"] = "rw";
