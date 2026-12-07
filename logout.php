<?php
declare(strict_types=1);

session_start();

if (($_SERVER["REQUEST_METHOD"] ?? "GET") !== "POST") {
    header("Allow: POST");
    http_response_code(405);
    exit("Metode permintaan tidak diizinkan.");
}

$csrfToken = (string) ($_POST["csrf_token"] ?? "");
if (
    $csrfToken === ""
    || !isset($_SESSION["csrf_token"])
    || !hash_equals((string) $_SESSION["csrf_token"], $csrfToken)
) {
    http_response_code(403);
    exit("Permintaan tidak valid. Muat ulang halaman lalu coba lagi.");
}

$_SESSION = [];
$cookieParameters = session_get_cookie_params();
if (ini_get("session.use_cookies")) {
    setcookie(
        session_name(),
        "",
        time() - 42000,
        $cookieParameters["path"],
        $cookieParameters["domain"],
        $cookieParameters["secure"],
        $cookieParameters["httponly"]
    );
}
session_destroy();

header("Location: masuk.html", true, 303);
exit;
