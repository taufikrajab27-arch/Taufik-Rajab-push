<?php
declare(strict_types=1);

session_start();

if (!isset($_SESSION["user_id"], $_SESSION["user_email"])) {
    header("Location: masuk.html", true, 303);
    exit;
}
if (!empty($_SESSION["is_guest"])) {
    $guestRoomCode = (string) ($_SESSION["guest_room_code"] ?? "");
    if (preg_match('/^[A-F0-9]{10}$/', $guestRoomCode) === 1) {
        header("Location: meeting.php?code=" . rawurlencode($guestRoomCode), true, 303);
    } else {
        http_response_code(403);
        exit("Akun tamu hanya dapat digunakan untuk meeting yang sedang diikuti.");
    }
}
if (!isset($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

require __DIR__ . "/koneksi/koneksi.php";

$userId = (int) $_SESSION["user_id"];
$userEmail = (string) $_SESSION["user_email"];
$error = "";

try {
    $conn->query("ALTER TABLE mahasiswa ADD COLUMN semester_started_at DATE DEFAULT NULL");
} catch (mysqli_sql_exception) {}

try {
    $conn->query("ALTER TABLE users ADD COLUMN display_name VARCHAR(100) DEFAULT NULL");
} catch (mysqli_sql_exception $exception) {
    try {
        $conn->query("ALTER TABLE users ADD COLUMN display_name VARCHAR(100) DEFAULT NULL");
    } catch (mysqli_sql_exception) {}
}
try {
    $conn->query("ALTER TABLE users ADD COLUMN avatar_path VARCHAR(255) DEFAULT NULL");
} catch (mysqli_sql_exception $exception) {
    try {
        $conn->query("ALTER TABLE users ADD COLUMN avatar_path VARCHAR(255) DEFAULT NULL");
    } catch (mysqli_sql_exception) {}
}

$profile = [];
try {
    $statement = $conn->prepare(
        "SELECT u.email, u.display_name, u.avatar_path, u.country,
                u.province_code, u.province_name, u.regency_code, u.regency_name,
                u.district_code, u.district_name, u.village_code, u.village_name,
                u.created_at, u.nim, m.full_name, m.study_program, m.semester,
                m.semester_started_at, m.created_at AS student_created_at
         FROM users u
         LEFT JOIN mahasiswa m ON m.nim = u.nim
         WHERE u.id = ?
         LIMIT 1"
    );
    $statement->bind_param("i", $userId);
    $statement->execute();
    $result = $statement->get_result();
    $profile = $result->fetch_assoc() ?: [];
    $statement->close();
} catch (mysqli_sql_exception $exception) {
    error_log($exception->getMessage());
    $error = $error ?: "Informasi profil belum dapat dimuat.";
}

$displayName = !empty($profile["display_name"])
    ? (string) $profile["display_name"]
    : (!empty($profile["full_name"])
        ? (string) $profile["full_name"]
        : explode("@", $userEmail)[0]);
$baseSemester = (int) ($profile["semester"] ?? 0);
$semesterStartedAt = (string) ($profile["semester_started_at"] ?? "");
if ($semesterStartedAt === "" && !empty($profile["student_created_at"])) {
    $semesterStartedAt = substr((string) $profile["student_created_at"], 0, 10);
}
$currentSemester = $baseSemester;
if ($baseSemester >= 1 && $semesterStartedAt !== "") {
    try {
        $semesterStart = new DateTimeImmutable($semesterStartedAt);
        $today = new DateTimeImmutable("today");
        $elapsedMonths = (int) $semesterStart->diff($today)->y * 12
            + (int) $semesterStart->diff($today)->m;
        $periodsElapsed = max(0, intdiv($elapsedMonths, 6));
        $currentSemester = min(8, $baseSemester + $periodsElapsed);
    } catch (Exception) {
        $currentSemester = $baseSemester;
    }
}
$dailyMeetingCounts = [];
$dayNames = ["Min", "Sen", "Sel", "Rab", "Kam", "Jum", "Sab"];
$dayCursor = new DateTimeImmutable("today");
for ($dayOffset = 6; $dayOffset >= 0; $dayOffset--) {
    $day = $dayCursor->modify("-{$dayOffset} days");
    $dayKey = $day->format("Y-m-d");
    $dailyMeetingCounts[$dayKey] = [
        "label" => $dayNames[(int) $day->format("w")],
        "count" => 0,
    ];
}
try {
    $dailyStatement = $conn->prepare(
        "SELECT DATE(joined_at) AS meeting_day, COUNT(DISTINCT meeting_id) AS meeting_count
         FROM meeting_participants
         WHERE user_id = ? AND joined_at >= CURDATE() - INTERVAL 6 DAY
         GROUP BY DATE(joined_at)"
    );
    $dailyStatement->bind_param("i", $userId);
    $dailyStatement->execute();
    $dailyResult = $dailyStatement->get_result();
    while ($row = $dailyResult->fetch_assoc()) {
        $dayKey = (string) $row["meeting_day"];
        if (isset($dailyMeetingCounts[$dayKey])) {
            $dailyMeetingCounts[$dayKey]["count"] = (int) $row["meeting_count"];
        }
    }
    $dailyStatement->close();
} catch (mysqli_sql_exception $exception) {
    error_log($exception->getMessage());
    $error = $error ?: "Statistik meeting belum dapat dimuat.";
}
$dailyMeetingMax = max(1, ...array_column($dailyMeetingCounts, "count"));
$weeklyMeetingCount = array_sum(array_column($dailyMeetingCounts, "count"));
$meetings = [];
try {
    $meetingStatement = $conn->prepare(
        "SELECT m.id, m.title, m.room_code, m.status, m.created_at,
                (m.host_user_id = ?) AS is_host,
                COUNT(DISTINCT p.user_id) AS participant_count
         FROM meetings m
         LEFT JOIN meeting_participants p ON p.meeting_id = m.id
         WHERE m.host_user_id = ?
            OR EXISTS (
                SELECT 1 FROM meeting_participants own_participation
                WHERE own_participation.meeting_id = m.id AND own_participation.user_id = ?
            )
         GROUP BY m.id
         ORDER BY m.created_at DESC
         LIMIT 8"
    );
    $meetingStatement->bind_param("iii", $userId, $userId, $userId);
    $meetingStatement->execute();
    $meetingResult = $meetingStatement->get_result();
    while ($row = $meetingResult->fetch_assoc()) {
        $meetings[] = $row;
    }
    $meetingStatement->close();
} catch (mysqli_sql_exception $exception) {
    error_log($exception->getMessage());
    $error = $error ?: "Riwayat meeting belum dapat dimuat.";
}
$preferences = [
    "email_notifications" => 1,
    "default_camera_enabled" => 1,
    "default_mic_muted" => 1,
];
try {
    $preferenceStatement = $conn->prepare(
        "SELECT email_notifications, default_camera_enabled, default_mic_muted
         FROM user_meeting_preferences WHERE user_id = ? LIMIT 1"
    );
    $preferenceStatement->bind_param("i", $userId);
    $preferenceStatement->execute();
    $preferenceResult = $preferenceStatement->get_result();
    $storedPreferences = $preferenceResult->fetch_assoc();
    if ($storedPreferences) {
        $preferences = array_map("intval", $storedPreferences);
    }
    $preferenceStatement->close();
} catch (mysqli_sql_exception $exception) {
    error_log($exception->getMessage());
    $error = $error ?: "Pengaturan meeting belum dapat dimuat.";
}
$profileLocation = array_filter([
    $profile["village_name"] ?? "",
    $profile["district_name"] ?? "",
    $profile["regency_name"] ?? "",
    $profile["province_name"] ?? "",
], static fn (string $place): bool => trim($place) !== "");
$missingProfileFields = [];
if (trim((string) ($profile["full_name"] ?? "")) === "") $missingProfileFields[] = "Nama lengkap";
if (preg_match('/^[A-Z0-9.-]{5,20}$/', strtoupper(trim((string) ($profile["nim"] ?? "")))) !== 1) $missingProfileFields[] = "NIM";
if (trim((string) ($profile["study_program"] ?? "")) === "") $missingProfileFields[] = "Program studi";
if ((int) ($profile["semester"] ?? 0) < 1 || (int) ($profile["semester"] ?? 0) > 8) $missingProfileFields[] = "Semester";
if (
    trim((string) ($profile["province_name"] ?? "")) === ""
    || trim((string) ($profile["regency_name"] ?? "")) === ""
    || trim((string) ($profile["district_name"] ?? "")) === ""
    || trim((string) ($profile["village_name"] ?? "")) === ""
) {
    $missingProfileFields[] = "Lokasi";
}
$profileIsComplete = count($missingProfileFields) === 0;
$_SESSION["profile_complete_user_id"] = $userId;
$_SESSION["profile_complete"] = $profileIsComplete;
$allowedPages = ["dashboard", "meetings", "statistics", "profile", "settings"];
$activePage = (string) ($_GET["page"] ?? "dashboard");
if (!in_array($activePage, $allowedPages, true)) {
    $activePage = "dashboard";
}
if (!$profileIsComplete && $activePage !== "profile") {
    header("Location: dashboard.php?page=profile", true, 303);
    exit;
}
$pageTitles = [
    "dashboard" => "Dashboard",
    "meetings" => "Meet",
    "statistics" => "Statistik",
    "profile" => "Profil",
    "settings" => "Pengaturan",
];
$pageDescriptions = [
    "dashboard" => "Buat ruang meeting, bergabung, dan pantau aktivitas harianmu.",
    "meetings" => "Buat ruang baru atau gabung dengan kode meeting.",
    "statistics" => "Lihat jumlah meeting yang kamu ikuti setiap hari.",
    "profile" => "Informasi akun dan identitas mahasiswa kamu.",
    "settings" => "Atur preferensi kamera, mikrofon, dan notifikasi.",
];
$renderMeetingActivity = static function (
    array $dailyCounts,
    int $dailyMax,
    int $weeklyTotal,
    bool $detailed
): string {
    ob_start();
    ?>
    <section class="daily-activity-card <?= $detailed ? "daily-activity-detailed" : "" ?>" aria-label="Statistik meeting harian">
      <div class="daily-activity-heading">
        <div>
          <p class="dashboard-eyebrow">AKTIVITAS MEETING</p>
          <h2>Meeting per hari</h2>
          <p>Jumlah ruang meeting yang kamu ikuti dalam 7 hari terakhir.</p>
        </div>
        <div class="daily-total"><strong><?= $weeklyTotal ?></strong><span>meeting minggu ini</span></div>
      </div>
      <div class="daily-chart" role="list" aria-label="Grafik jumlah meeting selama tujuh hari">
        <?php foreach ($dailyCounts as $dayKey => $dayData): ?>
          <?php $barHeight = max(8, (int) round(($dayData["count"] / max(1, $dailyMax)) * 100)); ?>
          <div class="daily-chart-column" role="listitem" aria-label="<?= htmlspecialchars(date("d M", strtotime($dayKey)), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>: <?= (int) $dayData["count"] ?> meeting">
            <span class="daily-chart-count"><?= (int) $dayData["count"] ?></span>
            <div class="daily-chart-track"><span class="daily-chart-bar" style="height: <?= $barHeight ?>%"></span></div>
            <span class="daily-chart-label"><?= htmlspecialchars($dayData["label"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></span>
            <?php if ($detailed): ?><small><?= htmlspecialchars(date("d M", strtotime($dayKey)), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></small><?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
    <?php
    return (string) ob_get_clean();
};
$renderMeetingHistory = static function (array $meetingRows): string {
    ob_start();
    ?>
    <section class="meeting-history-card" aria-label="Riwayat meeting">
      <div class="meeting-history-heading">
        <div>
          <p class="dashboard-eyebrow">RIWAYAT</p>
          <h2>Meeting terbaru</h2>
        </div>
        <a href="dashboard.php?page=meetings">Lihat semua <span aria-hidden="true">→</span></a>
      </div>
      <?php if ($meetingRows === []): ?>
        <p class="meeting-history-empty">Belum ada aktivitas meeting. Buat ruang baru atau gabung dengan kode undangan.</p>
      <?php else: ?>
        <div class="meeting-history-list">
          <?php foreach ($meetingRows as $meetingRow): ?>
            <?php $isActive = $meetingRow["status"] === "active"; ?>
            <article class="meeting-history-row">
              <span class="meeting-history-icon" aria-hidden="true">◉</span>
              <div class="meeting-history-info">
                <strong><?= htmlspecialchars((string) $meetingRow["title"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></strong>
                <span><?= htmlspecialchars(date("d M Y · H:i", strtotime((string) $meetingRow["created_at"])), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?> · <?= (int) $meetingRow["participant_count"] ?> peserta<?= (int) $meetingRow["is_host"] === 1 ? " · Host" : "" ?></span>
              </div>
              <span class="meeting-status-pill <?= $isActive ? "is-active" : "is-ended" ?>"><?= $isActive ? "Aktif" : "Selesai" ?></span>
              <?php if ($isActive): ?>
                <a class="meeting-history-join" href="meeting-setup.php?code=<?= rawurlencode((string) $meetingRow["room_code"]) ?>">Gabung</a>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
    <?php
    return (string) ob_get_clean();
};
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#eaf1f7">
  <link rel="icon" type="image/png" sizes="64x64" href="favicon.png?v=1">
  <meta name="csrf-token" content="<?= htmlspecialchars((string) $_SESSION["csrf_token"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>">
  <title><?= htmlspecialchars($pageTitles[$activePage], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?> | EduStream</title>
  <script src="theme.js?v=1"></script>
  <link rel="stylesheet" href="taufik.css?v=<?= (int) filemtime(__DIR__ . "/taufik.css") ?>">
</head>
<body class="dashboard-body" data-page="<?= htmlspecialchars($activePage, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>">
  <aside class="dashboard-sidebar" aria-label="Navigasi dashboard">
    <a class="wordmark dashboard-wordmark" href="dashboard.php" aria-label="EduStream, dashboard"><img class="brand-logo-image" src="edustream-logo.png" alt="EduStream"></a>
    <p class="dashboard-nav-label">WORKSPACE</p>
    <nav class="dashboard-nav">
      <?php if ($profileIsComplete): ?>
      <a class="dashboard-nav-link <?= $activePage === "dashboard" ? "active" : "" ?>" href="dashboard.php?page=dashboard" <?= $activePage === "dashboard" ? 'aria-current="page"' : "" ?>>
        <span aria-hidden="true">⌂</span>
        Dashboard
      </a>
      <a class="dashboard-nav-link <?= $activePage === "meetings" ? "active" : "" ?>" href="dashboard.php?page=meetings" <?= $activePage === "meetings" ? 'aria-current="page"' : "" ?>>
        <span aria-hidden="true">◉</span>
        Buat / Join Meet
      </a>
      <a class="dashboard-nav-link <?= $activePage === "statistics" ? "active" : "" ?>" href="dashboard.php?page=statistics" <?= $activePage === "statistics" ? 'aria-current="page"' : "" ?>>
        <span aria-hidden="true">▥</span>
        Statistik harian
      </a>
      <?php endif; ?>
      <a class="dashboard-nav-link <?= $activePage === "profile" ? "active" : "" ?>" href="dashboard.php?page=profile" <?= $activePage === "profile" ? 'aria-current="page"' : "" ?>>
        <span aria-hidden="true">◉</span>
        Profil
      </a>
      <?php if ($profileIsComplete): ?><a class="dashboard-nav-link <?= $activePage === "settings" ? "active" : "" ?>" href="dashboard.php?page=settings" <?= $activePage === "settings" ? 'aria-current="page"' : "" ?>>
        <span aria-hidden="true">⚙</span>
        Pengaturan
      </a><?php endif; ?>
    </nav>
    <?php if ($profileIsComplete): ?>
    <p class="dashboard-nav-label dashboard-nav-label-secondary">MEETING</p>
    <div class="dashboard-sidebar-note">
      <span class="sidebar-note-icon" aria-hidden="true">◉</span>
      <p>Buat ruang belajar atau bergabung dengan kode meeting.</p>
      <a href="dashboard.php?page=meetings">Buka Meet <span aria-hidden="true">→</span></a>
    </div>
    <?php endif; ?>
    <div class="dashboard-account">
      <div class="account-avatar" aria-hidden="true"><?= htmlspecialchars(strtoupper(substr($displayName, 0, 1)), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></div>
      <div class="account-copy">
        <strong><?= htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></strong>
        <span><?= htmlspecialchars($userEmail, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></span>
      </div>
      <form class="dashboard-logout-form" action="logout.php" method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) $_SESSION["csrf_token"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>">
        <button class="dashboard-logout-button" type="submit"><span aria-hidden="true">↪</span> Keluar akun</button>
      </form>
    </div>
  </aside>

  <main class="dashboard-main">
    <header class="dashboard-header" id="overview">
      <div>
        <p class="dashboard-eyebrow">EDUSTREAM · RUANG BELAJAR</p>
        <h1><?= htmlspecialchars($pageTitles[$activePage], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></h1>
        <p class="dashboard-header-description"><?= htmlspecialchars($pageDescriptions[$activePage], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></p>
      </div>
      <div class="dashboard-header-actions">
        <span class="dashboard-welcome">Halo, <?= htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></span>
        <?php if ($profileIsComplete): ?><a class="dashboard-create-button dashboard-meet-link" href="dashboard.php?page=meetings">
          <span aria-hidden="true">＋</span>
          Buat Meet
        </a><?php endif; ?>
      </div>
    </header>

    <?php if ($error !== ""): ?>
      <p class="dashboard-feedback error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></p>
    <?php endif; ?>

    <?php if ($activePage === "dashboard"): ?>
    <section class="meeting-home-panel" aria-label="Workspace EduStream">
      <div class="meeting-home-copy">
        <span class="meeting-home-kicker"><span aria-hidden="true">●</span> RUANG BELAJAR ONLINE</span>
        <h2>Belajar bareng, dari mana saja.</h2>
        <p>Mulai meeting baru untuk kelas dan diskusi, atau gabung ke ruang teman dengan kode undangan.</p>
        <div class="meeting-home-actions">
          <a class="meeting-home-primary" href="dashboard.php?page=meetings"><span aria-hidden="true">＋</span> Buat / Join Meet</a>
          <a class="meeting-home-secondary" href="dashboard.php?page=statistics"><span aria-hidden="true">▥</span> Lihat statistik</a>
        </div>
      </div>
      <div class="meeting-home-stage" aria-label="Ringkasan aktivitas meeting">
        <div class="meeting-stage-topline"><span></span> AKTIVITAS 7 HARI</div>
        <strong class="meeting-stage-total"><?= $weeklyMeetingCount ?></strong>
        <span class="meeting-stage-subtitle">meeting diikuti minggu ini</span>
        <div class="meeting-stage-footer"><span aria-hidden="true">◷</span> Statistik diperbarui dari kehadiran meeting kamu.</div>
      </div>
    </section>
    <section class="meeting-actions-grid" aria-label="Buat atau gabung meeting">
      <article class="meeting-action-card meeting-create-card">
        <span class="meeting-action-icon" aria-hidden="true">＋</span>
        <div>
          <p class="dashboard-eyebrow">MULAI SESI BARU</p>
          <h2>Buat Meet</h2>
          <p>Buat ruang, bagikan kode, lalu mulai video meeting.</p>
        </div>
        <form action="meeting-api.php" method="post" data-create-meeting>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) $_SESSION["csrf_token"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>">
          <input type="hidden" name="action" value="create">
          <label for="meeting-title">Nama meeting <span>(opsional)</span></label>
          <input id="meeting-title" name="title" type="text" maxlength="120" placeholder="Contoh: Diskusi kelompok">
          <fieldset class="meeting-admission-options">
            <legend>Tamu dari link</legend>
            <label class="meeting-admission-option" for="meeting-admission-direct">
              <input id="meeting-admission-direct" name="guest_admission_mode" type="radio" value="direct" checked>
              <span class="meeting-admission-radio" aria-hidden="true"></span>
              <span class="meeting-admission-copy">
                <strong>Langsung masuk</strong>
                <small>Tamu bisa bergabung tanpa menunggu.</small>
              </span>
              <span class="meeting-admission-badge">Cepat</span>
            </label>
            <label class="meeting-admission-option" for="meeting-admission-approval">
              <input id="meeting-admission-approval" name="guest_admission_mode" type="radio" value="approval">
              <span class="meeting-admission-radio" aria-hidden="true"></span>
              <span class="meeting-admission-copy">
                <strong>Minta persetujuan</strong>
                <small>Host menyetujui tamu sebelum masuk.</small>
              </span>
              <span class="meeting-admission-badge is-private">Host</span>
            </label>
          </fieldset>
          <button class="meeting-action-button" type="submit">Buat ruang meeting <span aria-hidden="true">→</span></button>
          <p class="meeting-form-feedback" data-meeting-feedback role="status" hidden></p>
        </form>
      </article>
      <article class="meeting-action-card meeting-join-card">
        <span class="meeting-action-icon" aria-hidden="true">↗</span>
        <div>
          <p class="dashboard-eyebrow">PUNYA KODE UNDANGAN?</p>
          <h2>Join Meet</h2>
          <p>Masukkan kode dari host untuk bergabung ke ruang meeting.</p>
        </div>
        <form action="meeting-api.php" method="post" data-join-meeting>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) $_SESSION["csrf_token"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>">
          <input type="hidden" name="action" value="join">
          <label for="meeting-code">Kode meeting</label>
          <input id="meeting-code" name="room_code" type="text" maxlength="10" pattern="[A-Fa-f0-9]{10}" placeholder="Contoh: A1B2C3D4E5" autocomplete="off" required>
          <button class="meeting-action-button meeting-join-button" type="submit">Gabung ke meeting <span aria-hidden="true">→</span></button>
          <p class="meeting-form-feedback" data-meeting-feedback role="status" hidden></p>
        </form>
      </article>
    </section>
    <?= $renderMeetingActivity($dailyMeetingCounts, $dailyMeetingMax, $weeklyMeetingCount, false) ?>
    <?= $renderMeetingHistory($meetings) ?>
    <?php endif; ?>

    <?php if ($activePage === "meetings"): ?>
    <section class="meeting-actions-grid" aria-label="Buat atau gabung meeting">
      <article class="meeting-action-card meeting-create-card">
        <span class="meeting-action-icon" aria-hidden="true">＋</span>
        <div>
          <p class="dashboard-eyebrow">MULAI SESI BARU</p>
          <h2>Buat Meet</h2>
          <p>Buat ruang, bagikan kode, lalu mulai video meeting.</p>
        </div>
        <form action="meeting-api.php" method="post" data-create-meeting>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) $_SESSION["csrf_token"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>">
          <input type="hidden" name="action" value="create">
          <label for="meeting-title-page">Nama meeting <span>(opsional)</span></label>
          <input id="meeting-title-page" name="title" type="text" maxlength="120" placeholder="Contoh: Diskusi kelompok">
          <fieldset class="meeting-admission-options">
            <legend>Tamu dari link</legend>
            <label class="meeting-admission-option" for="meeting-admission-page-direct">
              <input id="meeting-admission-page-direct" name="guest_admission_mode" type="radio" value="direct" checked>
              <span class="meeting-admission-radio" aria-hidden="true"></span>
              <span class="meeting-admission-copy">
                <strong>Langsung masuk</strong>
                <small>Tamu bisa bergabung tanpa menunggu.</small>
              </span>
              <span class="meeting-admission-badge">Cepat</span>
            </label>
            <label class="meeting-admission-option" for="meeting-admission-page-approval">
              <input id="meeting-admission-page-approval" name="guest_admission_mode" type="radio" value="approval">
              <span class="meeting-admission-radio" aria-hidden="true"></span>
              <span class="meeting-admission-copy">
                <strong>Minta persetujuan</strong>
                <small>Host menyetujui tamu sebelum masuk.</small>
              </span>
              <span class="meeting-admission-badge is-private">Host</span>
            </label>
          </fieldset>
          <button class="meeting-action-button" type="submit">Buat ruang meeting <span aria-hidden="true">→</span></button>
          <p class="meeting-form-feedback" data-meeting-feedback role="status" hidden></p>
        </form>
      </article>
      <article class="meeting-action-card meeting-join-card">
        <span class="meeting-action-icon" aria-hidden="true">↗</span>
        <div>
          <p class="dashboard-eyebrow">PUNYA KODE UNDANGAN?</p>
          <h2>Join Meet</h2>
          <p>Masukkan kode dari host untuk bergabung ke ruang meeting.</p>
        </div>
        <form action="meeting-api.php" method="post" data-join-meeting>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) $_SESSION["csrf_token"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>">
          <input type="hidden" name="action" value="join">
          <label for="meeting-code-page">Kode meeting</label>
          <input id="meeting-code-page" name="room_code" type="text" maxlength="10" pattern="[A-Fa-f0-9]{10}" placeholder="Contoh: A1B2C3D4E5" autocomplete="off" required>
          <button class="meeting-action-button meeting-join-button" type="submit">Gabung ke meeting <span aria-hidden="true">→</span></button>
          <p class="meeting-form-feedback" data-meeting-feedback role="status" hidden></p>
        </form>
      </article>
    </section>
    <?= $renderMeetingHistory($meetings) ?>
    <?php endif; ?>

    <?php if ($activePage === "statistics"): ?>
      <?= $renderMeetingActivity($dailyMeetingCounts, $dailyMeetingMax, $weeklyMeetingCount, true) ?>
    <?php endif; ?>

    <?php if ($activePage === "profile"): ?>
    <section class="profile-page" aria-label="Profil akun" id="profile">
      <article class="dashboard-profile-panel">
        <div class="insights-heading">
          <div>
            <p class="dashboard-eyebrow">Akun kamu</p>
            <h2>Informasi profil</h2>
          </div>
          <div class="profile-avatar-actions">
            <button type="button" class="profile-avatar profile-avatar-button" data-profile-avatar-button aria-label="Ubah atau hapus foto profil" aria-expanded="false">
              <?php if (!empty($profile["avatar_path"])): ?>
                <img src="<?= htmlspecialchars((string) $profile["avatar_path"], ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>" alt="">
              <?php else: ?>
                <?= htmlspecialchars(strtoupper(substr($displayName, 0, 1)), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>
              <?php endif; ?>
            </button>
            <div class="profile-avatar-menu" data-profile-avatar-menu hidden>
              <button type="button" data-profile-avatar-upload>Ganti foto</button>
              <button type="button" data-profile-avatar-delete <?= empty($profile["avatar_path"]) ? "disabled" : "" ?>>Hapus foto</button>
            </div>
            <input type="file" data-profile-avatar-input accept="image/jpeg,image/png,image/webp" hidden>
          </div>
        </div>
        <div class="profile-identity">
          <strong><?= htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></strong>
          <span><?= htmlspecialchars((string) ($profile["email"] ?? $userEmail), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></span>
        </div>
        <?php if ($profileIsComplete): ?><a class="header-link security-back-link" href="account-security.php">Keamanan akun · Google Authenticator</a><?php endif; ?>
        <?php if ($profileIsComplete): ?>
          <div class="profile-complete-badge" role="status">
            <span aria-hidden="true">✓</span>
            <strong>Profil lengkap</strong>
          </div>
        <?php else: ?>
          <div class="profile-completion-card" data-profile-completion>
            <div class="profile-completion-heading">
              <div>
                <p class="dashboard-eyebrow">LENGKAPI PROFIL</p>
                <strong>Lengkapi profil sebelum melanjutkan</strong>
              </div>
              <span><?= count($missingProfileFields) ?> data wajib</span>
            </div>
            <p class="profile-completion-list"><?= htmlspecialchars("Belum tersedia: " . implode(", ", $missingProfileFields), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></p>
            <p class="profile-completion-photo">Nama lengkap, NIM, program studi, semester, dan lokasi wajib diisi. Foto profil boleh ditambahkan nanti.</p>
            <form class="profile-completion-form" data-profile-completion-form data-region-form>
              <input type="hidden" name="action" value="complete_profile">
              <?php if (trim((string) ($profile["full_name"] ?? "")) === ""): ?>
                <label for="completion-full-name"><span>Nama lengkap</span><input id="completion-full-name" name="full_name" type="text" maxlength="100" required value="<?= htmlspecialchars((string) ($profile["display_name"] ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>" placeholder="Nama sesuai identitas"></label>
              <?php endif; ?>
              <?php if (preg_match('/^[A-Z0-9.-]{5,20}$/', strtoupper(trim((string) ($profile["nim"] ?? "")))) !== 1): ?>
                <label for="completion-nim"><span>NIM</span><input id="completion-nim" name="nim" type="text" minlength="5" maxlength="20" pattern="[A-Za-z0-9.-]{5,20}" required placeholder="Contoh: 05202425086"></label>
              <?php endif; ?>
              <?php if (trim((string) ($profile["study_program"] ?? "")) === ""): ?>
                <label for="completion-program"><span>Program studi</span><input id="completion-program" name="study_program" type="text" maxlength="100" required placeholder="Contoh: Informatika"></label>
              <?php endif; ?>
              <?php if ((int) ($profile["semester"] ?? 0) < 1 || (int) ($profile["semester"] ?? 0) > 8): ?>
                <label for="completion-semester"><span>Semester</span><select id="completion-semester" name="semester" required><option value="">Pilih semester</option><?php for ($semester = 1; $semester <= 8; $semester++): ?><option value="<?= $semester ?>">Semester <?= $semester ?></option><?php endfor; ?></select></label>
              <?php endif; ?>
              <?php if (
                trim((string) ($profile["province_code"] ?? "")) === ""
                || trim((string) ($profile["regency_code"] ?? "")) === ""
                || trim((string) ($profile["district_code"] ?? "")) === ""
                || trim((string) ($profile["village_code"] ?? "")) === ""
                || trim((string) ($profile["province_name"] ?? "")) === ""
                || trim((string) ($profile["regency_name"] ?? "")) === ""
                || trim((string) ($profile["district_name"] ?? "")) === ""
                || trim((string) ($profile["village_name"] ?? "")) === ""
              ): ?>
                <label for="completion-province"><span>Provinsi</span><select id="completion-province" name="province_code" data-region-select="province" data-selected="<?= htmlspecialchars((string) ($profile["province_code"] ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>" required disabled><option value="">Memuat provinsi...</option></select><input type="hidden" name="province_name" data-region-name="province"></label>
                <label for="completion-regency"><span>Kabupaten/Kota</span><select id="completion-regency" name="regency_code" data-region-select="regency" data-selected="<?= htmlspecialchars((string) ($profile["regency_code"] ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>" required disabled><option value="">Pilih provinsi terlebih dahulu</option></select><input type="hidden" name="regency_name" data-region-name="regency"></label>
                <label for="completion-district"><span>Kecamatan</span><select id="completion-district" name="district_code" data-region-select="district" data-selected="<?= htmlspecialchars((string) ($profile["district_code"] ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>" required disabled><option value="">Pilih kabupaten/kota dahulu</option></select><input type="hidden" name="district_name" data-region-name="district"></label>
                <label for="completion-village"><span>Desa/Kelurahan</span><select id="completion-village" name="village_code" data-region-select="village" data-selected="<?= htmlspecialchars((string) ($profile["village_code"] ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>" required disabled><option value="">Pilih kecamatan dahulu</option></select><input type="hidden" name="village_name" data-region-name="village"></label>
                <p class="meeting-form-feedback" data-region-error role="alert" hidden></p>
              <?php endif; ?>
              <?php if ($missingProfileFields !== []): ?>
                <button class="meeting-action-button" type="submit">Simpan kelengkapan profil</button>
              <?php endif; ?>
              <p class="meeting-form-feedback" data-profile-completion-feedback role="status" hidden></p>
            </form>
          </div>
        <?php endif; ?>
        <form class="profile-edit-form" data-profile-form enctype="multipart/form-data">
          <input type="hidden" name="action" value="profile">
          <label for="profile-username">
            <span>Nama pengguna</span>
            <input id="profile-username" name="display_name" type="text" maxlength="100" minlength="2" value="<?= htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>" required>
          </label>
          <div class="profile-semester-fields">
            <label for="profile-semester">
              <span>Semester saat ini</span>
              <select id="profile-semester" name="semester" required>
                <?php for ($semester = 1; $semester <= 8; $semester++): ?>
                  <option value="<?= $semester ?>" <?= $semester === $currentSemester ? "selected" : "" ?>>Semester <?= $semester ?></option>
                <?php endfor; ?>
              </select>
            </label>
            <label for="profile-semester-start">
              <span>Tanggal mulai semester ini</span>
              <input id="profile-semester-start" name="semester_started_at" type="date" value="<?= htmlspecialchars($semesterStartedAt, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?>" required>
            </label>
          </div>
          <div class="profile-edit-actions">
            <button class="meeting-action-button" type="submit">Simpan profil</button>
            <p class="meeting-form-feedback" data-profile-feedback role="status" hidden></p>
          </div>
        </form>
        <dl class="profile-details">
          <div>
            <dt>NIM</dt>
            <dd><?= htmlspecialchars((string) ($profile["nim"] ?? "Belum terhubung"), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></dd>
          </div>
          <div>
            <dt>Program studi</dt>
            <dd><?= htmlspecialchars((string) ($profile["study_program"] ?? "Belum diatur"), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?> · Semester <?= $currentSemester > 0 ? $currentSemester : "—" ?></dd>
          </div>
          <div>
            <dt>Lokasi</dt>
            <dd><?= htmlspecialchars($profileLocation ? implode(", ", $profileLocation) : "Belum diatur", ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></dd>
          </div>
          <div>
            <dt>Negara</dt>
            <dd><?= htmlspecialchars(ucfirst((string) ($profile["country"] ?? "indonesia")), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") ?></dd>
          </div>
          <div>
            <dt>Bergabung sejak</dt>
            <dd><?= !empty($profile["created_at"]) ? htmlspecialchars(date("d M Y", strtotime((string) $profile["created_at"])), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8") : "—" ?></dd>
          </div>
        </dl>
      </article>
    </section>
    <?php endif; ?>

    <?php if ($activePage === "settings"): ?>
    <section class="meeting-settings-card theme-settings-card" aria-label="Pengaturan tampilan">
      <div>
        <p class="dashboard-eyebrow">PREFERENSI TAMPILAN</p>
        <h2>Tampilan aplikasi</h2>
        <p class="settings-intro">Pilih mode terang atau gelap. Tampilan glassmorphism diterapkan pada kedua mode.</p>
      </div>
      <label class="theme-setting-field" for="theme-select">
        <span>Tema</span>
        <select id="theme-select" data-theme-select>
          <option value="light">Terang</option>
          <option value="dark">Gelap</option>
        </select>
      </label>
      <p class="meeting-form-feedback" data-theme-feedback role="status" hidden></p>
    </section>
    <section class="meeting-settings-card" aria-label="Pengaturan meeting">
      <div>
        <p class="dashboard-eyebrow">PREFERENSI PERANGKAT</p>
        <h2>Pengaturan meeting</h2>
        <p class="settings-intro">Atur kondisi kamera dan mikrofon saat kamu masuk ke ruang meeting.</p>
      </div>
      <form class="meeting-settings-form" data-meeting-settings>
        <label class="meeting-setting-row" for="setting-camera">
          <span>
            <strong>Nyalakan kamera saat masuk</strong>
            <small>Kamera tetap meminta izin browser sebelum digunakan.</small>
          </span>
          <input id="setting-camera" name="default_camera_enabled" type="checkbox" value="1" <?= (int) $preferences["default_camera_enabled"] === 1 ? "checked" : "" ?>>
        </label>
        <label class="meeting-setting-row" for="setting-mic">
          <span>
            <strong>Bisukan mikrofon saat masuk</strong>
            <small>Kamu dapat mengubahnya kapan saja dari ruang meeting.</small>
          </span>
          <input id="setting-mic" name="default_mic_muted" type="checkbox" value="1" <?= (int) $preferences["default_mic_muted"] === 1 ? "checked" : "" ?>>
        </label>
        <label class="meeting-setting-row" for="setting-notifications">
          <span>
            <strong>Notifikasi aktivitas meeting</strong>
            <small>Preferensi ini disimpan untuk notifikasi di dalam aplikasi.</small>
          </span>
          <input id="setting-notifications" name="email_notifications" type="checkbox" value="1" <?= (int) $preferences["email_notifications"] === 1 ? "checked" : "" ?>>
        </label>
        <div class="settings-actions">
          <button class="meeting-action-button" type="submit">Simpan pengaturan</button>
          <p class="meeting-form-feedback" data-settings-feedback role="status" hidden></p>
        </div>
      </form>
    </section>
    <?php endif; ?>

  </main>

  <script src="register-wilayah.js?v=6" defer></script>
  <script src="dashboard.js?v=11" defer></script>
</body>
</html>
