<?php
declare(strict_types=1);

session_start();

if (!isset($_SESSION["user_id"], $_SESSION["user_email"])) {
    header("Location: masuk.html", true, 303);
    exit;
}

$roomCode = strtoupper(trim((string) ($_GET["code"] ?? "")));
if (preg_match('/^[A-F0-9]{10}$/', $roomCode) !== 1) {
    if (!empty($_SESSION["is_guest"])) {
        unset($_SESSION["user_id"], $_SESSION["user_email"], $_SESSION["is_guest"], $_SESSION["guest_room_code"]);
        header("Location: guest-meeting.php?ended=1", true, 303);
        exit;
    }
    header("Location: dashboard.php?page=meetings", true, 303);
    exit;
}

require __DIR__ . "/koneksi/koneksi.php";
require __DIR__ . "/profile-completion.php";
$userId = (int) $_SESSION["user_id"];
if (empty($_SESSION["is_guest"]) && !isUserProfileComplete($conn, $userId)) {
    header("Location: dashboard.php?page=profile", true, 303);
    exit;
}
$statement = $conn->prepare(
    "SELECT m.title, m.status,
            COALESCE(NULLIF(u.display_name, ''), NULLIF(student.full_name, ''), SUBSTRING_INDEX(u.email, '@', 1)) AS display_name,
            u.avatar_path
     FROM meetings m
     INNER JOIN meeting_participants p
        ON p.meeting_id = m.id AND p.user_id = ? AND p.left_at IS NULL
     INNER JOIN users u ON u.id = p.user_id
     LEFT JOIN mahasiswa student ON student.nim = u.nim
     WHERE m.room_code = ?
     LIMIT 1"
);
$statement->bind_param("is", $userId, $roomCode);
$statement->execute();
$statement->bind_result($meetingTitle, $meetingStatus, $displayName, $avatarPath);
$found = $statement->fetch();
$statement->close();

if (!$found || $meetingStatus !== "active") {
    if (!empty($_SESSION["is_guest"])) {
        unset($_SESSION["user_id"], $_SESSION["user_email"], $_SESSION["is_guest"], $_SESSION["guest_room_code"]);
        header("Location: guest-meeting.php?ended=1", true, 303);
        exit;
    }
    header("Location: dashboard.php?page=meetings", true, 303);
    exit;
}

$preferenceStatement = $conn->prepare(
    "SELECT default_camera_enabled, default_mic_muted
     FROM user_meeting_preferences WHERE user_id = ? LIMIT 1"
);
$preferenceStatement->bind_param("i", $userId);
$preferenceStatement->execute();
$preferenceStatement->bind_result($defaultCamera, $defaultMicMuted);
$hasPreferences = $preferenceStatement->fetch();
$preferenceStatement->close();
if (!$hasPreferences) {
    $defaultCamera = 1;
    $defaultMicMuted = 1;
}

if (!isset($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}
$returnToMeeting = ($_GET["return"] ?? "") === "meeting";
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
  <meta name="theme-color" content="#172b43">
  <link rel="icon" type="image/png" sizes="64x64" href="favicon.png?v=1">
  <meta name="csrf-token" content="<?= $escape((string) $_SESSION["csrf_token"]) ?>">
  <title>Perangkat meeting | EduStream</title>
  <script src="theme.js?v=1"></script>
  <link rel="stylesheet" href="taufik.css?v=<?= (int) filemtime(__DIR__ . "/taufik.css") ?>">
</head>
<body
  class="meeting-setup-body"
  data-room-code="<?= $escape($roomCode) ?>"
  data-display-name="<?= $escape((string) $displayName) ?>"
  data-default-camera="<?= (int) $defaultCamera ?>"
  data-default-mic-muted="<?= (int) $defaultMicMuted ?>"
  data-return-to-meeting="<?= $returnToMeeting ? "1" : "0" ?>"
>
  <header class="meeting-setup-header">
    <a class="meeting-room-brand" href="dashboard.php?page=meetings" aria-label="Kembali ke EduStream">
      <img src="edustream-logo.png" alt="EduStream">
      <span>Meet</span>
    </a>
    <span class="meeting-setup-code">Kode meeting <strong><?= $escape($roomCode) ?></strong></span>
  </header>

  <main class="meeting-setup-layout">
    <section class="meeting-setup-preview-panel">
      <div class="meeting-setup-preview">
        <video data-device-preview autoplay muted playsinline></video>
        <div class="meeting-setup-placeholder" data-device-placeholder>
          <?php if (!empty($avatarPath)): ?>
            <img class="meeting-profile-avatar" src="<?= $escape((string) $avatarPath) ?>" alt="">
          <?php else: ?>
            <span><?= $escape(strtoupper(substr((string) $displayName, 0, 1))) ?></span>
          <?php endif; ?>
          <strong>Pratinjau kamera belum dimulai</strong>
          <small>Kamera dan mikrofon baru diakses setelah kamu memilih “Tes perangkat”.</small>
        </div>
        <span class="meeting-setup-preview-name"><?= $escape((string) $displayName) ?></span>
      </div>
      <div class="meeting-setup-preview-actions">
        <button type="button" class="meeting-action-button" data-start-preview>Tes perangkat</button>
        <button type="button" class="meeting-device-toggle" data-toggle-preview-mic aria-pressed="<?= (int) $defaultMicMuted === 1 ? "false" : "true" ?>">
          <img data-preview-mic-icon src="<?= (int) $defaultMicMuted === 1 ? "mic-off.png?v=transparent-1" : "mic-on.png?v=transparent-1" ?>" alt="">
          <span>Mikrofon <?= (int) $defaultMicMuted === 1 ? "mati" : "aktif" ?></span>
        </button>
        <button type="button" class="meeting-device-toggle" data-toggle-preview-camera aria-pressed="<?= (int) $defaultCamera === 1 ? "true" : "false" ?>">
          <img data-preview-camera-icon src="<?= (int) $defaultCamera === 1 ? "camera-on.png?v=transparent-1" : "camera-off.png?v=transparent-1" ?>" alt="">
          <span>Kamera <?= (int) $defaultCamera === 1 ? "aktif" : "mati" ?></span>
        </button>
      </div>
      <p class="meeting-setup-feedback" data-device-feedback role="status">Pastikan perangkat sudah benar sebelum masuk ke ruang meeting.</p>
    </section>

    <section class="meeting-setup-settings" aria-labelledby="device-title">
      <p class="dashboard-eyebrow">PERSIAPAN MEETING</p>
      <h1 id="device-title">Periksa perangkat</h1>
      <p class="meeting-setup-intro">Pilih kamera, mikrofon, dan speaker yang ingin kamu gunakan. Kamu bisa mengubahnya lagi saat meeting.</p>

      <label class="meeting-device-field" for="camera-device">
        <span>Kamera</span>
        <select id="camera-device" data-camera-device disabled>
          <option value="">Default kamera</option>
        </select>
      </label>

      <label class="meeting-device-field" for="microphone-device">
        <span>Mikrofon</span>
        <select id="microphone-device" data-microphone-device disabled>
          <option value="">Default mikrofon</option>
        </select>
      </label>
      <div class="meeting-microphone-level" aria-label="Level suara mikrofon">
        <span data-microphone-level></span>
      </div>
      <p class="meeting-device-hint" data-microphone-hint>Tes perangkat untuk melihat level mikrofon.</p>
      <label class="meeting-device-field" for="noise-mode">
        <span>Pengurangan suara bising</span>
        <select id="noise-mode" data-noise-mode>
          <option value="normal">Normal</option>
          <option value="ai">AI Krisp (DeepFilterNet)</option>
        </select>
      </label>

      <label class="meeting-device-field" for="speaker-device">
        <span>Speaker</span>
        <select id="speaker-device" data-speaker-device disabled>
          <option value="">Speaker bawaan</option>
        </select>
      </label>
      <button type="button" class="meeting-device-test" data-test-speaker disabled>Uji speaker</button>

      <div class="meeting-setup-footer">
        <a href="dashboard.php?page=meetings">Kembali</a>
        <button type="button" class="meeting-action-button" data-join-room>Gabung meeting</button>
      </div>
      <p class="meeting-device-privacy">Izin kamera dan mikrofon hanya diminta setelah kamu menekan “Tes perangkat”. Video pratinjau tidak dikirim ke peserta lain.</p>
    </section>
  </main>
  <script src="meeting-setup.js?v=7" defer></script>
</body>
</html>
