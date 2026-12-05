<?php
declare(strict_types=1);

try {
	require __DIR__ . "/koneksi.php";
	$result = $conn->query("SELECT DATABASE() AS database_name");
	$row = $result->fetch_assoc();
	$databaseName = htmlspecialchars(
		(string) ($row["database_name"] ?? ""),
		ENT_QUOTES | ENT_SUBSTITUTE,
		"UTF-8"
	);
	echo "Koneksi berhasil ke database " . $databaseName . ".";
} catch (mysqli_sql_exception $exception) {
	error_log($exception->getMessage());
	http_response_code(500);
	echo "Koneksi gagal. Pastikan MySQL XAMPP aktif dan database.sql sudah diimpor ke phpMyAdmin.";
}
?>
