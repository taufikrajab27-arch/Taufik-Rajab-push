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

if (!$isLocalRequest && is_file($configPath)) {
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

$host = (string) ($config["DB_HOST"] ?? "localhost");
$username = (string) ($config["DB_USERNAME"] ?? "root");
$password = (string) ($config["DB_PASSWORD"] ?? "");
$database = (string) ($config["DB_NAME"] ?? "edustream");

$conn = new mysqli($host, $username, $password, $database);
$conn->set_charset("utf8mb4");
?>