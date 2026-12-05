<?php
declare(strict_types=1);

session_start();

if (!isset($_SESSION["user_id"], $_SESSION["user_email"])) {
    header("Location: masuk.html", true, 303);
    exit;
}
if (!isset($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$roomCode = strtoupper(trim((string) ($_GET["code"] ?? "")));
if (preg_match('/^[A-F0-9]{10}$/', $roomCode) !== 1) {
    header("Location: dashboard.php?page=meetings", true, 303);
    exit;
}

require __DIR__ . "/koneksi/koneksi.php";
$userId = (int) $_SESSION["user_id"];
$statement = $conn->prepare(
    "SELECT m.id, m.room_code, m.title, m.status, m.host_user_id,
            COALESCE(NULLIF(host.display_name, ''), NULLIF(host_student.full_name, ''), SUBSTRING_INDEX(host.email, '@', 1)) AS host_name,
            COALESCE(NULLIF(me.display_name, ''), NULLIF(my_student.full_name, ''), SUBSTRING_INDEX(me.email, '@', 1)) AS display_name,
            me.avatar_path
     FROM meetings m
     INNER JOIN users host ON host.id = m.host_user_id
     LEFT JOIN mahasiswa host_student ON host_student.nim = host.nim
     INNER JOIN meeting_participants member
        ON member.meeting_id = m.id AND member.user_id = ? AND member.left_at IS NULL
     INNER JOIN users me ON me.id = member.user_id
     LEFT JOIN mahasiswa my_student ON my_student.nim = me.nim
     WHERE m.room_code = ?
     LIMIT 1"
);
$statement->bind_param("is", $userId, $roomCode);
$statement->execute();
$result = $statement->get_result();
$meeting = $result->fetch_assoc();
$statement->close();

if (!$meeting || $meeting["status"] !== "active") {
    header("Location: dashboard.php?page=meetings", true, 303);
    exit;
}

$meetingId = (int) $meeting["id"];
$hostUserId = (int) $meeting["host_user_id"];
$isHost = $hostUserId === $userId;
$preferenceStatement = $conn->prepare(
    "SELECT default_camera_enabled, default_mic_muted
     FROM user_meeting_preferences WHERE user_id = ? LIMIT 1"
);
$preferenceStatement->bind_param("i", $userId);
$preferenceStatement->execute();
$preferenceResult = $preferenceStatement->get_result();
$preferences = $preferenceResult->fetch_assoc() ?: [
    "default_camera_enabled" => 1,
    "default_mic_muted" => 1,
];
$preferenceStatement->close();

$presenceStatement = $conn->prepare(
    "UPDATE meeting_participants SET last_seen_at = CURRENT_TIMESTAMP
     WHERE meeting_id = ? AND user_id = ?"
);
$presenceStatement->bind_param("ii", $meetingId, $userId);
$presenceStatement->execute();
$presenceStatement->close();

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
  <meta name="csrf-token" content="<?= $escape((string) $_SESSION["csrf_token"]) ?>">
  <title><?= $escape((string) $meeting["title"]) ?> | EduStream Meet</title>
  <script src="theme.js?v=1"></script>
  <link rel="stylesheet" href="taufik.css?v=<?= (int) filemtime(__DIR__ . "/taufik.css") ?>">
</head>
<body
  class="meeting-room-body"
  data-room-code="<?= $escape((string) $meeting["room_code"]) ?>"
  data-user-id="<?= $userId ?>"
  data-user-name="<?= $escape((string) $meeting["display_name"]) ?>"
  data-is-host="<?= $isHost ? "1" : "0" ?>"
  data-default-camera="<?= (int) $preferences["default_camera_enabled"] ?>"
  data-default-mic-muted="<?= (int) $preferences["default_mic_muted"] ?>"
>
  <header class="meeting-room-header">
    <a class="meeting-room-brand" href="dashboard.php" aria-label="Kembali ke EduStream">
      <img src="edustream-logo.png" alt="EduStream">
      <span>Meet</span>
    </a>
    <div class="meeting-room-title">
      <strong><?= $escape((string) $meeting["title"]) ?></strong>
      <span><i></i> Kode: <?= $escape((string) $meeting["room_code"]) ?></span>
    </div>
    <button class="meeting-copy-invite" type="button" data-copy-invite>Salin kode undangan</button>
  </header>

  <main class="meeting-room-layout">
    <section class="meeting-stage-panel" aria-label="Panggung video meeting">
      <div class="meeting-stage-heading">
        <div>
          <p>RUANG MEETING</p>
          <h1><?= $escape((string) $meeting["title"]) ?></h1>
        </div>
        <span class="meeting-live-pill"><i></i> Langsung</span>
      </div>
      <div class="meeting-video-grid" id="meeting-video-grid">
        <article class="meeting-video-tile local-video-tile">
          <video data-local-video autoplay muted playsinline></video>
          <div class="video-placeholder" data-local-placeholder>
            <?php if (!empty($meeting["avatar_path"])): ?>
              <img class="meeting-profile-avatar" src="<?= $escape((string) $meeting["avatar_path"]) ?>" alt="">
            <?php else: ?>
              <span><?= $escape(strtoupper(substr((string) $meeting["display_name"], 0, 1))) ?></span>
            <?php endif; ?>
            <strong>Kamera belum dimulai</strong>
          </div>
          <span class="meeting-video-name">Kamu · <?= $escape((string) $meeting["display_name"]) ?></span>
          <img class="meeting-video-mic" data-local-mic-state src="mic-off.png" alt="" aria-label="Mikrofon dibisukan">
        </article>
        <canvas class="meeting-whiteboard" data-whiteboard aria-label="Papan gambar bersama"></canvas>
        <div class="meeting-drawing-cursors" data-drawing-cursors aria-hidden="true"></div>
      </div>
      <p class="meeting-room-feedback" data-room-feedback role="status">Periksa kamera, mikrofon, dan speaker sebelum berbagi dengan peserta meeting.</p>
      <div class="meeting-control-bar">
        <button type="button" class="meeting-start-media" data-start-media>Mulai perangkat</button>
        <button type="button" data-toggle-mic disabled aria-pressed="true"><img data-mic-icon src="mic-off.png" alt=""><span>Aktifkan mic</span></button>
        <button type="button" data-toggle-camera disabled aria-pressed="false"><img data-camera-icon src="camera-off.png" alt=""><span>Nyalakan kamera</span></button>
        <button type="button" data-toggle-screen-share disabled aria-pressed="false"><span aria-hidden="true">▣</span><span>Bagikan layar</span></button>
        <button type="button" data-toggle-drawing disabled aria-pressed="false"><span aria-hidden="true">✎</span><span>Mulai menggambar</span></button>
        <button type="button" data-clear-drawing disabled><span aria-hidden="true">⌫</span><span>Hapus gambar</span></button>
        <label class="meeting-noise-mode" aria-label="Mode pengurangan suara bising">
          <span>Noise</span>
          <select data-noise-mode disabled>
            <option value="normal">Normal</option>
            <option value="ai">AI Krisp</option>
          </select>
        </label>
        <a class="meeting-control-settings" href="meeting-setup.php?code=<?= rawurlencode((string) $meeting["room_code"]) ?>&amp;return=meeting" aria-label="Pengaturan kamera, mikrofon, dan speaker">⚙ Perangkat</a>
        <button type="button" class="meeting-leave-control" data-leave-meeting><?= $isHost ? "Akhiri meeting" : "Keluar" ?></button>
      </div>
    </section>

    <aside class="meeting-participants-panel" aria-label="Peserta meeting">
      <div class="meeting-participants-heading">
        <div>
          <p>PESERTA</p>
          <h2>Di dalam ruang</h2>
        </div>
        <span data-participant-count>1</span>
      </div>
      <div class="meeting-participant-list" data-participant-list>
        <div class="meeting-participant-item" data-self-participant>
          <span class="meeting-participant-avatar">
            <?php if (!empty($meeting["avatar_path"])): ?>
              <img src="<?= $escape((string) $meeting["avatar_path"]) ?>" alt="">
            <?php else: ?>
              <?= $escape(strtoupper(substr((string) $meeting["display_name"], 0, 1))) ?>
            <?php endif; ?>
          </span>
          <span class="meeting-participant-name"><?= $escape((string) $meeting["display_name"]) ?> (Kamu)</span>
          <span class="meeting-participant-role"><?= $isHost ? "Host" : "Kamu" ?></span>
        </div>
      </div>
      <div class="meeting-invite-card">
        <span aria-hidden="true">✉</span>
        <strong>Undang teman</strong>
        <p>Bagikan kode agar mereka bisa bergabung ke ruang ini.</p>
        <button type="button" data-copy-invite>Salin kode meeting</button>
      </div>
      <p class="meeting-connection-note">Video dikirim langsung antarperangkat. Koneksi dapat bergantung pada jaringan dan izin browser.</p>
    </aside>
  </main>
  <script src="https://cdn.jsdelivr.net/npm/onnxruntime-web/dist/ort.min.js" defer></script>
  <script src="deepfilter-ai.js?v=1" defer></script>
  <script src="meeting.js?v=14" defer></script>
</body>
</html>
