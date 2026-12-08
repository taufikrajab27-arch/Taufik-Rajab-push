<?php
declare(strict_types=1);

session_start();
if (isset($_GET["ended"]) || isset($_GET["left"])) {
    unset($_SESSION["user_id"], $_SESSION["user_email"], $_SESSION["user_nim"], $_SESSION["is_guest"], $_SESSION["guest_room_code"]);
    session_regenerate_id(true);
}
if (!isset($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$guestRoomCode = (string) ($_SESSION["guest_room_code"] ?? "");
if (!empty($_SESSION["is_guest"]) && preg_match('/^[A-F0-9]{10}$/', $guestRoomCode) === 1) {
    header("Location: meeting-setup.php?code=" . rawurlencode($guestRoomCode), true, 303);
    exit;
}

$token = strtolower(trim((string) ($_GET["token"] ?? "")));
$validToken = preg_match('/^[a-f0-9]{64}$/', $token) === 1;
$loggedIn = isset($_SESSION["user_id"]) && empty($_SESSION["is_guest"]);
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
  <title>Gabung meeting | EduStream</title>
  <link rel="stylesheet" href="taufik.css?v=<?= (int) filemtime(__DIR__ . "/taufik.css") ?>">
</head>
<body class="guest-meeting-body">
  <main class="guest-meeting-card" data-guest-meeting data-token="<?= $validToken ? $escape($token) : "" ?>">
    <p class="dashboard-eyebrow">EDUSTREAM MEET</p>
    <h1>Gabung meeting</h1>
    <?php if (!$validToken): ?>
      <p class="guest-meeting-feedback" role="status"><?= isset($_GET["ended"]) ? "Meeting sudah berakhir." : (isset($_GET["left"]) ? "Kamu telah keluar dari meeting." : "Tautan undangan tidak valid atau tidak lengkap.") ?></p>
    <?php elseif ($loggedIn): ?>
      <p class="guest-meeting-feedback" role="status">Untuk masuk tanpa akun, buka tautan ini di jendela privat atau keluar dari akun aktif terlebih dahulu.</p>
    <?php else: ?>
      <p class="guest-meeting-intro">Masukkan nama tampilan. Akun tidak diperlukan untuk bergabung.</p>
      <form data-guest-join-form>
        <label for="guest-display-name">Nama tampilan</label>
        <input id="guest-display-name" name="display_name" type="text" minlength="2" maxlength="60" autocomplete="name" spellcheck="false" required>
        <button class="meeting-action-button guest-join-button" type="submit">
          <span class="guest-join-button-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none">
              <path d="M16 20v-1.6a3.4 3.4 0 0 0-3.4-3.4H6.4A3.4 3.4 0 0 0 3 18.4V20" />
              <circle cx="9.5" cy="7.5" r="3.5" />
              <path d="M17 8h4m-2-2v4" />
            </svg>
          </span>
          <span class="guest-join-button-label">Gabung sebagai tamu</span>
          <svg class="guest-join-button-arrow" viewBox="0 0 24 24" fill="none" aria-hidden="true">
            <path d="M5 12h14m-6-6 6 6-6 6" />
          </svg>
        </button>
      </form>
      <p class="guest-meeting-feedback" data-guest-feedback role="status" hidden></p>
      <button class="guest-meeting-cancel" data-guest-cancel type="button" hidden>Batalkan permintaan</button>
    <?php endif; ?>
  </main>
  <script>
    (() => {
      const card = document.querySelector("[data-guest-meeting]");
      const form = document.querySelector("[data-guest-join-form]");
      if (!card || !form) return;
      const feedback = document.querySelector("[data-guest-feedback]");
      const cancelButton = document.querySelector("[data-guest-cancel]");
      let csrfToken = document.querySelector('meta[name="csrf-token"]').content;
      let pollTimer = null;
      let submitting = false;

      async function send(payload) {
        const response = await fetch("meeting-api.php", {
          method: "POST",
          headers: { "Content-Type": "application/json", "X-CSRF-Token": csrfToken },
          body: JSON.stringify(payload),
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || "Permintaan tidak dapat diproses.");
        return result;
      }

      async function checkStatus() {
        try {
          const result = await send({ action: "guest_status" });
          if (result.status === "approved" && result.redirect) {
            window.location.assign(result.redirect);
            return;
          }
          if (result.status === "denied") {
            window.clearInterval(pollTimer);
            feedback.textContent = "Permintaan ditolak atau meeting sudah berakhir.";
            cancelButton.hidden = true;
            form.hidden = false;
            submitting = false;
            return;
          }
        } catch (error) {
          window.clearInterval(pollTimer);
          feedback.textContent = error.message;
          cancelButton.hidden = true;
          form.hidden = false;
          submitting = false;
        }
      }

      form.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (submitting) return;
        submitting = true;
        const button = form.querySelector('button[type="submit"]');
        button.disabled = true;
        button.classList.add("is-loading");
        button.querySelector(".guest-join-button-label").textContent = "Menghubungkan...";
        feedback.hidden = false;
        feedback.textContent = "Menghubungkan ke meeting...";
        try {
          const result = await send({
            action: "guest_join",
            token: card.dataset.token,
            display_name: new FormData(form).get("display_name"),
          });
          csrfToken = result.csrf_token || csrfToken;
          if (result.status === "approved" && result.redirect) {
            window.location.assign(result.redirect);
            return;
          }
          form.hidden = true;
          button.disabled = false;
          button.classList.remove("is-loading");
          feedback.textContent = "Permintaan dikirim. Tunggu persetujuan host...";
          cancelButton.hidden = false;
          pollTimer = window.setInterval(checkStatus, 2000);
        } catch (error) {
          feedback.textContent = error.message;
          button.disabled = false;
          button.classList.remove("is-loading");
          button.querySelector(".guest-join-button-label").textContent = "Gabung sebagai tamu";
          submitting = false;
        }
      });

      cancelButton.addEventListener("click", async () => {
        window.clearInterval(pollTimer);
        try {
          const result = await send({ action: "guest_cancel" });
          csrfToken = result.csrf_token || csrfToken;
          feedback.textContent = "Permintaan dibatalkan.";
          cancelButton.hidden = true;
          form.hidden = false;
          const joinButton = form.querySelector('button[type="submit"]');
          joinButton.disabled = false;
          joinButton.classList.remove("is-loading");
          joinButton.querySelector(".guest-join-button-label").textContent = "Gabung sebagai tamu";
          submitting = false;
        } catch (error) {
          feedback.textContent = error.message;
          pollTimer = window.setInterval(checkStatus, 2000);
        }
      });
    })();
  </script>
</body>
</html>
