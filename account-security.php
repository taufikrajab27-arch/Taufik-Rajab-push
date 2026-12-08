<?php
declare(strict_types=1);

session_start();
if (!isset($_SESSION["user_id"], $_SESSION["user_email"]) || !empty($_SESSION["is_guest"])) {
    header("Location: masuk.html", true, 303);
    exit;
}
if (!isset($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

require __DIR__ . "/totp.php";
require __DIR__ . "/koneksi/koneksi.php";
require __DIR__ . "/profile-completion.php";
$userId = (int) $_SESSION["user_id"];
if (!isUserProfileComplete($conn, $userId)) {
    header("Location: dashboard.php?page=profile", true, 303);
    exit;
}
$message = "";
$error = "";
$pendingSecret = $_SESSION["pending_totp_setup"]["secret"] ?? null;
$pendingCreatedAt = (int) ($_SESSION["pending_totp_setup"]["created_at"] ?? 0);
if ($pendingCreatedAt < time() - 600) {
    unset($_SESSION["pending_totp_setup"]);
    $pendingSecret = null;
}

$statement = $conn->prepare(
    "SELECT totp_enabled, totp_secret_ciphertext, totp_last_counter
     FROM users WHERE id = ? AND is_guest = 0 LIMIT 1"
);
$statement->bind_param("i", $userId);
$statement->execute();
$statement->bind_result($totpEnabled, $encryptedSecret, $lastCounter);
if (!$statement->fetch()) {
    $statement->close();
    http_response_code(404);
    exit("Akun tidak ditemukan.");
}
$statement->close();

if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
    $csrfToken = (string) ($_POST["csrf_token"] ?? "");
    if (
        $csrfToken === ""
        || !hash_equals((string) $_SESSION["csrf_token"], $csrfToken)
    ) {
        http_response_code(403);
        $error = "Permintaan tidak valid. Muat ulang halaman lalu coba lagi.";
    } else {
        $action = (string) ($_POST["action"] ?? "");
        try {
            if ($action === "begin" && (int) $totpEnabled !== 1) {
                $pendingSecret = totpGenerateSecret();
                $_SESSION["pending_totp_setup"] = [
                    "user_id" => $userId,
                    "secret" => $pendingSecret,
                    "created_at" => time(),
                ];
                $message = "Simpan kunci rahasia ini, lalu masukkan kode dari aplikasi authenticator untuk mengaktifkan 2FA.";
            } elseif ($action === "confirm" && (int) $totpEnabled !== 1) {
                $pending = $_SESSION["pending_totp_setup"] ?? null;
                if (
                    !is_array($pending)
                    || (int) ($pending["user_id"] ?? 0) !== $userId
                    || (int) ($pending["created_at"] ?? 0) < time() - 600
                    || !is_string($pending["secret"] ?? null)
                ) {
                    throw new RuntimeException("Sesi penyiapan kedaluwarsa. Mulai penyiapan lagi.");
                }
                $counter = totpMatchingCounter(
                    $pending["secret"],
                    (string) ($_POST["authenticator_code"] ?? "")
                );
                if ($counter === null) {
                    throw new RuntimeException("Kode authenticator tidak valid. Periksa jam perangkat lalu coba lagi.");
                }

                $encrypted = totpEncryptSecret($pending["secret"]);
                $updateStatement = $conn->prepare(
                    "UPDATE users
                     SET totp_secret_ciphertext = ?, totp_enabled = 1, totp_last_counter = ?
                     WHERE id = ? AND totp_enabled = 0"
                );
                $updateStatement->bind_param("sii", $encrypted, $counter, $userId);
                $updateStatement->execute();
                $enabled = $updateStatement->affected_rows === 1;
                $updateStatement->close();
                if (!$enabled) {
                    throw new RuntimeException("Authenticator tidak dapat diaktifkan. Muat ulang lalu coba lagi.");
                }
                unset($_SESSION["pending_totp_setup"]);
                $pendingSecret = null;
                $totpEnabled = 1;
                $encryptedSecret = $encrypted;
                $lastCounter = $counter;
                $message = "Google Authenticator berhasil diaktifkan.";
            } elseif ($action === "disable" && (int) $totpEnabled === 1) {
                if (!is_string($encryptedSecret) || $encryptedSecret === "") {
                    throw new RuntimeException("Konfigurasi authenticator tidak lengkap. Hubungi administrator.");
                }
                $secret = totpDecryptSecret($encryptedSecret);
                $counter = totpMatchingCounter(
                    $secret,
                    (string) ($_POST["authenticator_code"] ?? ""),
                    $lastCounter === null ? null : (int) $lastCounter
                );
                if ($counter === null) {
                    throw new RuntimeException("Kode authenticator tidak valid atau sudah digunakan.");
                }
                $updateStatement = $conn->prepare(
                    "UPDATE users
                     SET totp_secret_ciphertext = NULL, totp_enabled = 0, totp_last_counter = NULL
                     WHERE id = ? AND totp_enabled = 1
                       AND (totp_last_counter IS NULL OR totp_last_counter < ?)"
                );
                $updateStatement->bind_param("ii", $userId, $counter);
                $updateStatement->execute();
                $disabled = $updateStatement->affected_rows === 1;
                $updateStatement->close();
                if (!$disabled) {
                    throw new RuntimeException("2FA tidak dapat dinonaktifkan. Muat ulang lalu coba lagi.");
                }
                $totpEnabled = 0;
                $encryptedSecret = null;
                $lastCounter = null;
                $message = "Google Authenticator sudah dinonaktifkan.";
            } else {
                $error = "Tindakan authenticator tidak dikenali.";
            }
        } catch (RuntimeException | UnexpectedValueException $exception) {
            $error = $exception->getMessage();
        } catch (mysqli_sql_exception $exception) {
            error_log("Authenticator settings update failed: " . $exception->getMessage());
            $error = "Pengaturan keamanan tidak dapat disimpan. Pastikan migrasi database sudah diterapkan.";
        }
    }
}

$label = rawurlencode("EduStream:" . (string) $_SESSION["user_email"]);
$issuer = rawurlencode("EduStream");
$provisioningUri = is_string($pendingSecret) && $pendingSecret !== ""
    ? "otpauth://totp/{$label}?secret=" . rawurlencode($pendingSecret)
        . "&issuer={$issuer}&algorithm=SHA1&digits=6&period=30"
    : "";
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
  <meta name="csrf-token" content="<?= $escape((string) $_SESSION["csrf_token"]) ?>">
  <meta name="theme-color" content="#344a5f">
  <link rel="icon" type="image/png" sizes="64x64" href="favicon.png?v=1">
  <title>Keamanan akun | EduStream</title>
  <script src="theme.js?v=1"></script>
  <link rel="stylesheet" href="taufik.css?v=<?= (int) filemtime(__DIR__ . "/taufik.css") ?>">
</head>
<body>
  <main class="login-page">
    <section class="login-card account-security-card" aria-labelledby="security-title">
      <div class="card-mark"><img class="brand-logo-image" src="edustream-logo.png" alt="EduStream"></div>
      <h1 id="security-title">Keamanan akun</h1>
      <p class="intro">Google Authenticator menambahkan kode 6 digit setelah kata sandi saat login. Kode berubah setiap 30 detik.</p>
      <?php if ($message !== ""): ?><p class="intro auth-success" role="status"><?= $escape($message) ?></p><?php endif; ?>
      <?php if ($error !== ""): ?><p class="intro auth-error" role="alert"><?= $escape($error) ?></p><?php endif; ?>
      <?php if ((int) $totpEnabled === 1): ?>
        <p class="security-status"><strong>2FA aktif</strong> untuk akun <?= $escape((string) $_SESSION["user_email"]) ?>.</p>
        <form class="login-form" method="post">
          <input type="hidden" name="csrf_token" value="<?= $escape((string) $_SESSION["csrf_token"]) ?>">
          <input type="hidden" name="action" value="disable">
          <label for="authenticator-code">Kode saat ini untuk menonaktifkan</label>
          <input id="authenticator-code" name="authenticator_code" type="text" inputmode="numeric" pattern="[0-9 ]{6,8}" maxlength="8" autocomplete="one-time-code" required>
          <button class="submit-button" type="submit">Nonaktifkan 2FA</button>
        </form>
      <?php elseif (is_string($pendingSecret) && $pendingSecret !== ""): ?>
        <p class="security-secret-label">Masukkan kunci ini secara manual di Google Authenticator:</p>
        <code class="security-secret"><?= $escape($pendingSecret) ?></code>
        <p class="security-provisioning-uri">URI provisioning: <code><?= $escape($provisioningUri) ?></code></p>
        <p class="security-warning">Simpan kunci di tempat aman. Jangan bagikan kepada siapa pun. Jika kehilangan perangkat, kamu perlu meminta bantuan administrator untuk memulihkan akses.</p>
        <form class="login-form" method="post">
          <input type="hidden" name="csrf_token" value="<?= $escape((string) $_SESSION["csrf_token"]) ?>">
          <input type="hidden" name="action" value="confirm">
          <label for="authenticator-code">Kode 6 digit dari aplikasi</label>
          <input id="authenticator-code" name="authenticator_code" type="text" inputmode="numeric" pattern="[0-9 ]{6,8}" maxlength="8" autocomplete="one-time-code" required>
          <button class="submit-button" type="submit">Verifikasi dan aktifkan</button>
        </form>
      <?php else: ?>
        <p class="security-status">2FA saat ini nonaktif. Kamu bisa menggunakan Google Authenticator atau aplikasi TOTP kompatibel.</p>
        <form method="post">
          <input type="hidden" name="csrf_token" value="<?= $escape((string) $_SESSION["csrf_token"]) ?>">
          <input type="hidden" name="action" value="begin">
          <button class="submit-button" type="submit">Siapkan Google Authenticator</button>
        </form>
      <?php endif; ?>
      <a class="header-link security-back-link" href="dashboard.php?page=profile">Kembali ke profil</a>
    </section>
  </main>
</body>
</html>
