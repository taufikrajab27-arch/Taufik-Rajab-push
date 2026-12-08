<?php
declare(strict_types=1);

$form = [
    "nim" => "",
    "full_name" => "",
    "study_program" => "",
    "semester" => "",
    "email" => "",
    "province_code" => "",
    "province_name" => "",
    "regency_code" => "",
    "regency_name" => "",
    "district_code" => "",
    "district_name" => "",
    "village_code" => "",
    "village_name" => "",
];
$error = "";
$registered = false;

if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
    foreach ($form as $field => $value) {
        $form[$field] = trim((string) ($_POST[$field] ?? ""));
    }
    $form["nim"] = strtoupper($form["nim"]);
    $password = (string) ($_POST["password"] ?? "");
    $passwordConfirmation = (string) ($_POST["password_confirmation"] ?? "");

    $provinceCode = $form["province_code"];
    $regencyCode = $form["regency_code"];
    $districtCode = $form["district_code"];
    $villageCode = $form["village_code"];

    if (preg_match('/^[A-Z0-9.-]{5,20}$/', $form["nim"]) !== 1) {
        $error = "Masukkan NIM dengan format 5–20 huruf atau angka.";
    } elseif ($form["full_name"] === "" || mb_strlen($form["full_name"]) > 100) {
        $error = "Nama mahasiswa wajib diisi (maksimal 100 karakter).";
    } elseif ($form["study_program"] === "" || mb_strlen($form["study_program"]) > 100) {
        $error = "Program studi wajib diisi (maksimal 100 karakter).";
    } elseif (preg_match('/^[1-8]$/', $form["semester"]) !== 1) {
        $error = "Pilih semester yang valid.";
    } elseif (!filter_var($form["email"], FILTER_VALIDATE_EMAIL)) {
        $error = "Masukkan alamat email yang valid.";
    } elseif (
        preg_match('/^\d{2}$/', $provinceCode) !== 1
        || $form["province_name"] === ""
        || preg_match('/^\d{2}\.\d{2}$/', $regencyCode) !== 1
        || !str_starts_with($regencyCode, $provinceCode . ".")
        || $form["regency_name"] === ""
        || preg_match('/^\d{2}\.\d{2}\.\d{2}$/', $districtCode) !== 1
        || !str_starts_with($districtCode, $regencyCode . ".")
        || $form["district_name"] === ""
        || preg_match('/^\d{2}\.\d{2}\.\d{2}\.\d{4}$/', $villageCode) !== 1
        || !str_starts_with($villageCode, $districtCode . ".")
        || $form["village_name"] === ""
    ) {
        $error = "Pilih provinsi, kabupaten/kota, kecamatan, dan desa/kelurahan yang valid.";
    } elseif (strlen($password) < 8) {
        $error = "Kata sandi harus terdiri dari minimal 8 karakter.";
    } elseif ($password !== $passwordConfirmation) {
        $error = "Konfirmasi kata sandi tidak cocok.";
    } else {
        $transactionStarted = false;
        try {
            require __DIR__ . "/koneksi/koneksi.php";
            $conn->begin_transaction();
            $transactionStarted = true;
            $semester = (int) $form["semester"];
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);

            $studentStatement = $conn->prepare(
                "INSERT INTO mahasiswa (nim, full_name, study_program, semester, semester_started_at) VALUES (?, ?, ?, ?, CURRENT_DATE)"
            );
            $studentStatement->bind_param(
                "sssi",
                $form["nim"],
                $form["full_name"],
                $form["study_program"],
                $semester
            );
            $studentStatement->execute();
            $studentStatement->close();

            $userStatement = $conn->prepare(
                "INSERT INTO users (
                    nim, email, province_code, province_name, regency_code, regency_name,
                    district_code, district_name, village_code, village_name, password_hash
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $userStatement->bind_param(
                "sssssssssss",
                $form["nim"],
                $form["email"],
                $form["province_code"],
                $form["province_name"],
                $form["regency_code"],
                $form["regency_name"],
                $form["district_code"],
                $form["district_name"],
                $form["village_code"],
                $form["village_name"],
                $passwordHash
            );
            $userStatement->execute();
            $userStatement->close();
            $conn->commit();
            $transactionStarted = false;
            $registered = true;
        } catch (mysqli_sql_exception $exception) {
            if ($transactionStarted) {
                $conn->rollback();
            }
            error_log($exception->getMessage());
            $error = $exception->getCode() === 1062
                ? "NIM atau email tersebut sudah terdaftar."
                : "Pendaftaran belum berhasil. Periksa koneksi database lalu coba lagi.";
        }
    }
}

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
  <title>Daftar mahasiswa | EduStream</title>
  <script src="theme.js?v=1"></script>
  <link rel="stylesheet" href="taufik.css?v=<?= (int) filemtime(__DIR__ . "/taufik.css") ?>">
</head>
<body class="register-body">
  <header class="register-header">
    <a class="wordmark" href="index.html" aria-label="EduStream, halaman utama"><img class="brand-logo-image" src="edustream-logo.png" alt="EduStream"></a>
    <a class="register-login-link" href="masuk.html">Sudah punya akun? <strong>Masuk</strong></a>
  </header>

  <main class="register-layout">
    <aside class="register-intro">
      <p class="register-kicker">Ruang belajar digital</p>
      <h1>Satu akun untuk <span>terhubung.</span></h1>
      <p>Daftar sebagai mahasiswa untuk bergabung ke ruang meeting, kelas, dan diskusi kampus.</p>
      <div class="register-benefits">
        <div><span aria-hidden="true">✓</span><p>Identitas mahasiswa terhubung dengan NIM</p></div>
        <div><span aria-hidden="true">✓</span><p>Informasi akun tersimpan dengan aman</p></div>
        <div><span aria-hidden="true">✓</span><p>Siap bergabung ke ruang belajar bersama</p></div>
      </div>
      <div class="register-meeting-art" aria-hidden="true">
        <div class="art-person art-person-one">TA</div>
        <div class="art-person art-person-two">AN</div>
        <div class="art-person art-person-three">DR</div>
        <div class="art-call-status"><span></span> Ruang belajar siap dimulai</div>
      </div>
    </aside>

    <section class="register-card" aria-labelledby="register-title">
      <?php if ($registered): ?>
        <div class="register-success-icon" aria-hidden="true">✓</div>
        <p class="register-form-kicker">EduStream</p>
        <h2 id="register-title">Akun berhasil dibuat</h2>
        <p class="register-form-intro">Akun mahasiswa dengan NIM <?= $escape($form["nim"]) ?> sudah terdaftar.</p>
        <p class="register-linking-hint">Untuk menyambungkan Google, gunakan akun dengan alamat email terverifikasi yang sama seperti saat mendaftar.</p>
        <div class="social-options register-social-options">
          <a class="social-button" href="oauth.php?provider=google">
            <img class="social-icon" src="google.png" alt="" aria-hidden="true">
            Lanjutkan dengan Google
          </a>
        </div>
        <a class="submit-button auth-link-button register-submit" href="masuk.html">Masuk ke EduStream</a>
      <?php else: ?>
        <p class="register-form-kicker">Mulai bergabung</p>
        <h2 id="register-title">Buat akun mahasiswa</h2>
        <p class="register-form-intro">Isi informasi mahasiswa dan akun kamu.</p>

        <?php if ($error !== ""): ?>
          <p class="register-error" role="alert"><?= $escape($error) ?></p>
        <?php endif; ?>

        <div class="social-options register-social-options">
          <a class="social-button" href="oauth.php?provider=google&amp;flow=register">
            <img class="social-icon" src="google.png" alt="" aria-hidden="true">
            Daftar dengan Google
          </a>
        </div>
        <div class="divider" aria-hidden="true">atau daftar dengan email</div>

        <form class="login-form register-form" action="register.php" method="post" data-auth-form data-region-form>
          <div class="register-fields-grid">
            <div class="register-field register-field-wide">
              <label for="nim">NIM</label>
              <input type="text" id="nim" name="nim" value="<?= $escape($form["nim"]) ?>" maxlength="20" pattern="[A-Za-z0-9.-]{5,20}" autocomplete="username" placeholder="Contoh: 05202425086" required>
            </div>
            <div class="register-field register-field-wide">
              <label for="full-name">Nama lengkap</label>
              <input type="text" id="full-name" name="full_name" value="<?= $escape($form["full_name"]) ?>" maxlength="100" autocomplete="name" placeholder="Nama sesuai identitas" required>
            </div>
            <div class="register-field">
              <label for="study-program">Program studi</label>
              <input type="text" id="study-program" name="study_program" value="<?= $escape($form["study_program"]) ?>" maxlength="100" placeholder="Contoh: Informatika" required>
            </div>
            <div class="register-field">
              <label for="semester">Semester</label>
              <select id="semester" name="semester" required>
                <option value="">Pilih semester</option>
                <?php for ($option = 1; $option <= 8; $option++): ?>
                  <option value="<?= $option ?>" <?= $form["semester"] === (string) $option ? "selected" : "" ?>>Semester <?= $option ?></option>
                <?php endfor; ?>
              </select>
            </div>
            <div class="register-field register-field-wide">
              <label for="email">Email</label>
              <input type="email" id="email" name="email" value="<?= $escape($form["email"]) ?>" autocomplete="email" placeholder="nama@email.com" required>
              <small class="register-email-hint">Gunakan email terverifikasi yang sama dengan akun Google yang akan kamu sambungkan.</small>
            </div>

            <div class="register-field">
              <label for="province">Provinsi</label>
              <select id="province" name="province_code" data-region-select="province" data-selected="<?= $escape($form["province_code"]) ?>" required disabled>
                <option value="">Memuat provinsi...</option>
              </select>
              <input type="hidden" id="province-name" name="province_name" data-region-name="province" value="<?= $escape($form["province_name"]) ?>">
            </div>
            <div class="register-field">
              <label for="regency">Kabupaten/Kota</label>
              <select id="regency" name="regency_code" data-region-select="regency" data-selected="<?= $escape($form["regency_code"]) ?>" required disabled>
                <option value="">Pilih provinsi terlebih dahulu</option>
              </select>
              <input type="hidden" id="regency-name" name="regency_name" data-region-name="regency" value="<?= $escape($form["regency_name"]) ?>">
            </div>
            <div class="register-field">
              <label for="district">Kecamatan</label>
              <select id="district" name="district_code" data-region-select="district" data-selected="<?= $escape($form["district_code"]) ?>" required disabled>
                <option value="">Pilih kabupaten/kota dahulu</option>
              </select>
              <input type="hidden" id="district-name" name="district_name" data-region-name="district" value="<?= $escape($form["district_name"]) ?>">
            </div>
            <div class="register-field">
              <label for="village">Desa/Kelurahan</label>
              <select id="village" name="village_code" data-region-select="village" data-selected="<?= $escape($form["village_code"]) ?>" required disabled>
                <option value="">Pilih kecamatan dahulu</option>
              </select>
              <input type="hidden" id="village-name" name="village_name" data-region-name="village" value="<?= $escape($form["village_name"]) ?>">
            </div>
          </div>

          <p class="register-error" id="location-error" data-region-error role="alert" hidden></p>

          <div class="register-password-grid">
            <div class="register-field">
              <label for="password">Kata sandi</label>
              <input type="password" id="password" name="password" minlength="8" autocomplete="new-password" placeholder="Minimal 8 karakter" required>
            </div>
            <div class="register-field">
              <label for="password-confirmation">Ulangi kata sandi</label>
              <input type="password" id="password-confirmation" name="password_confirmation" minlength="8" autocomplete="new-password" placeholder="Ulangi kata sandi" required>
            </div>
          </div>

          <button class="submit-button register-submit" type="submit">Buat akun</button>
          <p class="register-terms">Dengan mendaftar, kamu membuat akun mahasiswa EduStream.</p>
        </form>
      <?php endif; ?>
    </section>
  </main>
  <script src="register-wilayah.js?v=6" defer></script>
  <script src="auth.js?v=4" defer></script>
</body>
</html>
