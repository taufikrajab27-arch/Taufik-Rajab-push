<?php
declare(strict_types=1);

session_start();
require __DIR__ . "/totp.php";

if (
    !in_array(($_SERVER["REQUEST_METHOD"] ?? "GET"), ["GET", "POST"], true)
    || (($_SERVER["REQUEST_METHOD"] ?? "GET") === "GET" && ($_GET["step"] ?? "") !== "authenticator")
) {
    header("Location: masuk.html", true, 303);
    exit;
}

$message = "Email atau kata sandi tidak valid.";
$success = false;
$showAuthenticatorForm = false;
$isAuthenticatorRequest = (string) ($_GET["step"] ?? "") === "authenticator"
    || (string) ($_POST["step"] ?? "") === "authenticator";

if ($isAuthenticatorRequest) {
    $pending = $_SESSION["pending_totp_login"] ?? null;
    if (
        !is_array($pending)
        || (int) ($pending["expires_at"] ?? 0) < time()
        || (int) ($pending["user_id"] ?? 0) < 1
    ) {
        unset($_SESSION["pending_totp_login"]);
        unset($_SESSION["totp_login_attempts"]);
        $message = "Sesi verifikasi kedaluwarsa. Silakan masuk kembali.";
    } elseif ((int) ($_SESSION["totp_login_attempts"] ?? 0) >= 5) {
        unset($_SESSION["pending_totp_login"], $_SESSION["totp_login_attempts"]);
        $message = "Batas percobaan kode tercapai. Silakan masuk kembali.";
    } elseif (($_SERVER["REQUEST_METHOD"] ?? "GET") !== "POST") {
        $showAuthenticatorForm = true;
        $message = "Masukkan kode 6 digit dari Google Authenticator.";
    } else {
        if (
            !isset($_SESSION["csrf_token"])
            || !hash_equals((string) $_SESSION["csrf_token"], (string) ($_POST["csrf_token"] ?? ""))
        ) {
            $showAuthenticatorForm = true;
            $message = "Permintaan tidak valid. Muat ulang halaman lalu coba lagi.";
        } else try {
            require __DIR__ . "/koneksi/koneksi.php";
            $userId = (int) $pending["user_id"];
            $statement = $conn->prepare(
                "SELECT email, nim, totp_secret_ciphertext, totp_last_counter
                 FROM users WHERE id = ? AND is_guest = 0 AND totp_enabled = 1 LIMIT 1"
            );
            $statement->bind_param("i", $userId);
            $statement->execute();
            $statement->bind_result($storedEmail, $storedNim, $encryptedSecret, $lastCounter);
            $found = $statement->fetch();
            $statement->close();

            if ($found && is_string($encryptedSecret) && $encryptedSecret !== "") {
                $secret = totpDecryptSecret($encryptedSecret);
                $counter = totpMatchingCounter(
                    $secret,
                    (string) ($_POST["authenticator_code"] ?? ""),
                    $lastCounter === null ? null : (int) $lastCounter
                );
                if ($counter !== null) {
                    $updateStatement = $conn->prepare(
                        "UPDATE users SET totp_last_counter = ?
                         WHERE id = ? AND totp_enabled = 1
                           AND (totp_last_counter IS NULL OR totp_last_counter < ?)"
                    );
                    $updateStatement->bind_param("iii", $counter, $userId, $counter);
                    $updateStatement->execute();
                    $accepted = $updateStatement->affected_rows === 1;
                    $updateStatement->close();
                    if ($accepted) {
                        unset($_SESSION["pending_totp_login"]);
                        unset($_SESSION["totp_login_attempts"]);
                        session_regenerate_id(true);
                        $_SESSION["user_id"] = $userId;
                        $_SESSION["user_email"] = (string) $storedEmail;
                        $_SESSION["user_nim"] = $storedNim;
                        unset($_SESSION["is_guest"], $_SESSION["guest_room_code"]);
                        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
                        $success = true;
                        $message = "Verifikasi berhasil. Kamu sudah masuk.";
                    }
                }
            }
            if (!$success) {
                $_SESSION["totp_login_attempts"] = (int) ($_SESSION["totp_login_attempts"] ?? 0) + 1;
                $showAuthenticatorForm = true;
                $message = "Kode authenticator tidak valid atau sudah pernah digunakan.";
            }
        } catch (Throwable $exception) {
            error_log("Authenticator login verification failed: " . $exception->getMessage());
            $showAuthenticatorForm = true;
            $message = "Verifikasi authenticator sedang tidak tersedia. Coba lagi nanti.";
        }
    }
} else {
    $email = trim((string) ($_POST["email"] ?? ""));
    $password = (string) ($_POST["password"] ?? "");

    if (
        ($email !== "" && (filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/^[A-Z0-9.-]{5,20}$/i', $email) === 1))
        && $password !== ""
    ) {
        try {
            require __DIR__ . "/koneksi/koneksi.php";
            $statement = $conn->prepare(
                "SELECT u.id, u.email, u.nim, u.password_hash,
                        u.totp_enabled, u.totp_secret_ciphertext
                 FROM users u
                 WHERE (u.email = ? OR u.nim = ?) AND u.is_guest = 0
                 LIMIT 1"
            );
            $statement->bind_param("ss", $email, $email);
            $statement->execute();
            $statement->bind_result(
                $userId,
                $storedEmail,
                $storedNim,
                $passwordHash,
                $totpEnabled,
                $encryptedSecret
            );

            if ($statement->fetch() && password_verify($password, $passwordHash)) {
                if ((int) $totpEnabled === 1 && is_string($encryptedSecret) && $encryptedSecret !== "") {
                    unset(
                        $_SESSION["user_id"],
                        $_SESSION["user_email"],
                        $_SESSION["user_nim"],
                        $_SESSION["is_guest"],
                        $_SESSION["guest_room_code"]
                    );
                    session_regenerate_id(true);
                    $_SESSION["pending_totp_login"] = [
                        "user_id" => (int) $userId,
                        "expires_at" => time() + 300,
                    ];
                    $_SESSION["totp_login_attempts"] = 0;
                    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
                    header("Location: login.php?step=authenticator", true, 303);
                    exit;
                } elseif ((int) $totpEnabled === 1) {
                    $message = "Konfigurasi authenticator tidak lengkap. Hubungi administrator.";
                } else {
                    session_regenerate_id(true);
                    unset($_SESSION["is_guest"], $_SESSION["guest_room_code"]);
                    $_SESSION["user_id"] = (int) $userId;
                    $_SESSION["user_email"] = (string) $storedEmail;
                    $_SESSION["user_nim"] = $storedNim;
                    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
                    $success = true;
                    $message = "Kamu berhasil masuk sebagai " . htmlspecialchars(
                        (string) $storedEmail,
                        ENT_QUOTES | ENT_SUBSTITUTE,
                        "UTF-8"
                    ) . ".";
                }
            }
            $statement->close();
        } catch (mysqli_sql_exception $exception) {
            error_log("Password login failed: " . $exception->getMessage());
            $message = "Layanan login sedang tidak tersedia. Pastikan migrasi database sudah diterapkan.";
        }
    } else {
        $message = "Masukkan email dan kata sandi yang valid.";
    }
}

$heading = $success ? "Login berhasil" : "Verifikasi masuk";
$statusClass = $success ? "auth-success" : "auth-error";
$escape = static fn (string $value): string => htmlspecialchars(
    $value,
    ENT_QUOTES | ENT_SUBSTITUTE,
    "UTF-8"
);
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#344a5f">
  <link rel="icon" type="image/png" sizes="64x64" href="favicon.png?v=1">
  <title><?= $escape($heading) ?> | EduStream</title>
  <script src="theme.js?v=1"></script>
  <link rel="stylesheet" href="taufik.css?v=<?= (int) filemtime(__DIR__ . "/taufik.css") ?>">
</head>
<body>
  <main class="login-page">
    <section class="login-card auth-result" aria-labelledby="result-title">
      <div class="card-mark"><img class="brand-logo-image" src="edustream-logo.png" alt="EduStream"></div>
      <h1 id="result-title"><?= $escape($heading) ?></h1>
      <p class="intro <?= $statusClass ?>"><?= $message ?></p>
      <?php if ($showAuthenticatorForm): ?>
        <form class="login-form" action="login.php" method="post">
          <input type="hidden" name="step" value="authenticator">
          <input type="hidden" name="csrf_token" value="<?= $escape((string) ($_SESSION["csrf_token"] ?? "")) ?>">
          <label for="authenticator-code">Kode Google Authenticator</label>
          <input id="authenticator-code" name="authenticator_code" type="text" inputmode="numeric" pattern="[0-9 ]{6,8}" maxlength="8" autocomplete="one-time-code" required autofocus>
          <button class="submit-button" type="submit">Verifikasi dan masuk</button>
        </form>
      <?php elseif ($success): ?>
        <a class="submit-button auth-link-button" href="dashboard.php">Buka dashboard</a>
      <?php else: ?>
        <a class="submit-button auth-link-button" href="masuk.html">Coba lagi</a>
      <?php endif; ?>
    </section>
  </main>
</body>
</html>
