<?php
declare(strict_types=1);

session_start();

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: masuk.html", true, 303);
    exit;
}

$email = trim((string) ($_POST["email"] ?? ""));
$password = (string) ($_POST["password"] ?? "");
$message = "Email atau kata sandi tidak valid.";
$success = false;

if (($email !== "" && (filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/^[A-Z0-9.-]{5,20}$/i', $email) === 1)) && $password !== "") {
    try {
        require __DIR__ . "/koneksi/koneksi.php";
        $statement = $conn->prepare(
            "SELECT u.id, u.email, u.nim, u.password_hash
             FROM users u
             LEFT JOIN mahasiswa m ON m.nim = u.nim
             WHERE u.email = ? OR u.nim = ?
             LIMIT 1"
        );
        $statement->bind_param("ss", $email, $email);
        $statement->execute();
        $statement->bind_result($userId, $storedEmail, $storedNim, $passwordHash);

        if ($statement->fetch() && password_verify($password, $passwordHash)) {
            session_regenerate_id(true);
            $_SESSION["user_id"] = $userId;
            $_SESSION["user_email"] = $storedEmail;
            $_SESSION["user_nim"] = $storedNim;
            $message = "Kamu berhasil masuk sebagai " . htmlspecialchars(
                $storedEmail,
                ENT_QUOTES | ENT_SUBSTITUTE,
                "UTF-8"
            ) . ".";
            $success = true;
        }

        $statement->close();
    } catch (mysqli_sql_exception $exception) {
        error_log($exception->getMessage());
        $message = "Layanan login sedang tidak tersedia. Coba lagi nanti.";
    }
} else {
    $message = "Masukkan email dan kata sandi yang valid.";
}

$heading = $success ? "Login berhasil" : "Belum bisa masuk";
$statusClass = $success ? "auth-success" : "auth-error";
$link = $success
    ? '<a class="submit-button auth-link-button" href="dashboard.php">Buka dashboard</a>'
    : '<a class="submit-button auth-link-button" href="masuk.html">Coba lagi</a>';
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#344a5f">
  <title><?= $heading ?> | EduStream</title>
  <script src="theme.js?v=1"></script>
  <link rel="stylesheet" href="taufik.css?v=theme-1">
</head>
<body>
  <main class="login-page">
    <section class="login-card auth-result" aria-labelledby="result-title">
      <div class="card-mark"><img class="brand-logo-image" src="edustream-logo.png" alt="EduStream"></div>
      <h1 id="result-title"><?= $heading ?></h1>
      <p class="intro <?= $statusClass ?>"><?= $message ?></p>
      <?= $link ?>
    </section>
  </main>
</body>
</html>