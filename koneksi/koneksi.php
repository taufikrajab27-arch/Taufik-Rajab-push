<?php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$configPath = __DIR__ . "/hosting-config.php";
$config = [];
$requestHost = strtolower((string) parse_url(
	"http://" . (string) ($_SERVER["HTTP_HOST"] ?? ""),
	PHP_URL_HOST
));
$isLocalRequest = PHP_SAPI === "cli"
	|| in_array($requestHost, ["localhost", "127.0.0.1", "::1"], true)
	|| str_ends_with($requestHost, ".localhost");

if (!$isLocalRequest && getenv("MYSQLHOST") === false && is_file($configPath)) {
	$loadedConfig = require $configPath;
	if (!is_array($loadedConfig)) {
		throw new UnexpectedValueException("Hosting configuration must return an array.");
	}

	$hostingDatabaseSettings = [
		$loadedConfig["DB_HOST"] ?? "",
		$loadedConfig["DB_USERNAME"] ?? "",
		$loadedConfig["DB_PASSWORD"] ?? "",
		$loadedConfig["DB_NAME"] ?? "",
	];
	$hasHostingDatabaseSettings = count(array_filter(
		$hostingDatabaseSettings,
		static fn ($value): bool => is_string($value) && trim($value) !== ""
	)) === count($hostingDatabaseSettings)
		&& !str_starts_with((string) $loadedConfig["DB_PASSWORD"], "ISI_");

	if ($hasHostingDatabaseSettings) {
		$config = $loadedConfig;
	} else {
		throw new RuntimeException("Lengkapi DB_HOST, DB_USERNAME, DB_PASSWORD, dan DB_NAME di koneksi/hosting-config.php sebelum menjalankan situs hosting.");
	}
}

$railwayHost = (string) (getenv("MYSQLHOST") ?: "");
if ($railwayHost !== "") {
	// Railway MySQL (reference variables MYSQLHOST, MYSQLPORT, ...)
	$host = $railwayHost;
	$username = (string) getenv("MYSQLUSER");
	$password = (string) getenv("MYSQLPASSWORD");
	$database = (string) getenv("MYSQLDATABASE");
	$port = (int) (getenv("MYSQLPORT") ?: 3306);
} else {
	$host = (string) ($config["DB_HOST"] ?? "localhost");
	$username = (string) ($config["DB_USERNAME"] ?? "root");
	$password = (string) ($config["DB_PASSWORD"] ?? "");
	$database = (string) ($config["DB_NAME"] ?? "edustream");
	$port = 3306;
}

$conn = new mysqli($host, $username, $password, $database, $port);
$conn->set_charset("utf8mb4");

// First run on Railway: import the schema and data if the database is empty.
$importPath = dirname(__DIR__) . "/railway-import.sql";
if ($railwayHost !== "" && is_file($importPath)) {
	$hasUsers = $conn->query("SHOW TABLES LIKE 'users'")->num_rows > 0;
	if (!$hasUsers) {
		$conn->multi_query((string) file_get_contents($importPath));
		do {
			if ($result = $conn->store_result()) {
				$result->free();
			}
		} while ($conn->more_results() && $conn->next_result());
	}
}
?>