const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ?? "";

async function submitMeetingRequest(payload) {
  const response = await fetch("meeting-api.php", {
    method: "POST",
    headers: {
      "Content-Type": "application/json",
      "X-CSRF-Token": csrfToken,
    },
    body: JSON.stringify(payload),
  });
  const responseText = await response.text();
  let result;
  try {
    result = JSON.parse(responseText);
  } catch {
    throw new Error("Server mengembalikan respons tidak valid. Muat ulang halaman lalu coba lagi.");
  }

  if (!response.ok) {
    if (result.profile_incomplete && result.redirect) {
      window.location.assign(result.redirect);
    }
    throw new Error(result.error ?? "Permintaan meeting gagal diproses.");
  }

  return result;
}

document.querySelectorAll("[data-create-meeting]").forEach((form) => {
  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const button = form.querySelector('button[type="submit"]');
    const feedback = form.querySelector("[data-meeting-feedback]");
    const formData = new FormData(form);
    const title = formData.get("title")?.toString().trim() ?? "";
    const guestAdmissionMode = formData.get("guest_admission_mode")?.toString() ?? "direct";

    button.disabled = true;
    feedback.hidden = true;
    try {
      const result = await submitMeetingRequest({
        action: "create",
        title,
        guest_admission_mode: guestAdmissionMode,
      });
      window.location.assign(result.redirect);
    } catch (error) {
      feedback.textContent = error.message;
      feedback.hidden = false;
      button.disabled = false;
    }
  });
});

document.querySelectorAll("[data-join-meeting]").forEach((form) => {
  const codeInput = form.elements.namedItem("room_code");
  codeInput.addEventListener("input", () => {
    codeInput.value = codeInput.value.toUpperCase().replace(/[^A-F0-9]/g, "").slice(0, 10);
  });

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const button = form.querySelector('button[type="submit"]');
    const feedback = form.querySelector("[data-meeting-feedback]");
    const roomCode = codeInput.value.trim().toUpperCase();

    button.disabled = true;
    feedback.hidden = true;
    try {
      const result = await submitMeetingRequest({ action: "join", room_code: roomCode });
      window.location.assign(result.redirect);
    } catch (error) {
      feedback.textContent = error.message;
      feedback.hidden = false;
      button.disabled = false;
    }
  });
});

const settingsForm = document.querySelector("[data-meeting-settings]");
settingsForm?.addEventListener("submit", async (event) => {
  event.preventDefault();
  const submitButton = settingsForm.querySelector('button[type="submit"]');
  const feedback = settingsForm.querySelector("[data-settings-feedback]");
  const formData = new FormData(settingsForm);
  const values = {
    action: "settings",
    email_notifications: formData.has("email_notifications") ? 1 : 0,
    default_camera_enabled: formData.has("default_camera_enabled") ? 1 : 0,
    default_mic_muted: formData.has("default_mic_muted") ? 1 : 0,
  };

  submitButton.disabled = true;
  feedback.hidden = true;
  try {
    const result = await submitMeetingRequest(values);
    feedback.textContent = result.message;
    feedback.dataset.status = "success";
    feedback.hidden = false;
    window.setTimeout(() => window.location.reload(), 700);
  } catch (error) {
    feedback.textContent = error.message;
    feedback.dataset.status = "error";
    feedback.hidden = false;
  } finally {
    submitButton.disabled = false;
  }
});

const profileForm = document.querySelector("[data-profile-form]");
profileForm?.addEventListener("submit", async (event) => {
  event.preventDefault();
  const submitButton = profileForm.querySelector('button[type="submit"]');
  const feedback = profileForm.querySelector("[data-profile-feedback]");
  submitButton.disabled = true;
  feedback.hidden = true;

  try {
    const formData = new FormData(profileForm);
    const response = await fetch("meeting-api.php", {
      method: "POST",
      headers: { "X-CSRF-Token": csrfToken },
      body: formData,
    });
    const responseText = await response.text();
    let result;
    try {
      result = JSON.parse(responseText);
    } catch {
      throw new Error("Server mengembalikan respons tidak valid. Muat ulang halaman lalu coba lagi.");
    }
    if (!response.ok) {
      throw new Error(result.error ?? "Profil gagal diperbarui.");
    }
    feedback.textContent = result.message;
    feedback.dataset.status = "success";
    feedback.hidden = false;
    const identityName = profileForm.closest(".dashboard-profile-panel")?.querySelector(".profile-identity strong");
    if (identityName) identityName.textContent = result.display_name;
    window.setTimeout(() => window.location.reload(), 700);
  } catch (error) {
    feedback.textContent = error.message;
    feedback.dataset.status = "error";
    feedback.hidden = false;
  } finally {
    submitButton.disabled = false;
  }
});

const profileCompletionForm = document.querySelector("[data-profile-completion-form]");
profileCompletionForm?.addEventListener("submit", async (event) => {
  event.preventDefault();
  const submitButton = profileCompletionForm.querySelector('button[type="submit"]');
  const feedback = profileCompletionForm.querySelector("[data-profile-completion-feedback]");
  const formData = new FormData(profileCompletionForm);
  const values = { action: "complete_profile" };
  formData.forEach((value, key) => {
    if (key !== "action") values[key] = value.toString().trim();
  });

  submitButton.disabled = true;
  feedback.hidden = true;
  try {
    const result = await submitMeetingRequest(values);
    feedback.textContent = result.message;
    feedback.dataset.status = "success";
    feedback.hidden = false;
    if (result.profile_complete) {
      window.setTimeout(() => window.location.reload(), 700);
    }
  } catch (error) {
    feedback.textContent = error.message;
    feedback.dataset.status = "error";
    feedback.hidden = false;
  } finally {
    submitButton.disabled = false;
  }
});

const avatarButton = document.querySelector("[data-profile-avatar-button]");
const avatarMenu = document.querySelector("[data-profile-avatar-menu]");
const avatarUploadButton = document.querySelector("[data-profile-avatar-upload]");
const avatarDeleteButton = document.querySelector("[data-profile-avatar-delete]");
const avatarInput = document.querySelector("[data-profile-avatar-input]");

function closeAvatarMenu() {
  if (!avatarMenu || !avatarButton) return;
  avatarMenu.hidden = true;
  avatarButton.setAttribute("aria-expanded", "false");
}

function setProfileAvatar(avatarPath) {
  if (!avatarButton) return;
  avatarButton.replaceChildren();
  if (avatarPath) {
    const image = document.createElement("img");
    image.src = avatarPath.startsWith("blob:")
      ? avatarPath
      : `${avatarPath}?v=${Date.now()}`;
    image.alt = "";
    avatarButton.append(image);
  } else {
    const name = document.querySelector(".profile-identity strong")?.textContent?.trim() ?? "?";
    avatarButton.textContent = name.charAt(0).toUpperCase() || "?";
  }
  if (avatarDeleteButton) avatarDeleteButton.disabled = !avatarPath;
}

avatarButton?.addEventListener("click", () => {
  if (!avatarMenu) return;
  const isOpen = !avatarMenu.hidden;
  avatarMenu.hidden = isOpen;
  avatarButton.setAttribute("aria-expanded", String(!isOpen));
});

avatarUploadButton?.addEventListener("click", () => {
  closeAvatarMenu();
  avatarInput?.click();
});

avatarInput?.addEventListener("change", async () => {
  const file = avatarInput.files?.[0];
  if (!file) return;
  if (!["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
    const feedback = document.querySelector("[data-profile-feedback]");
    if (feedback) {
      feedback.textContent = "Foto harus berformat JPG, PNG, atau WebP.";
      feedback.dataset.status = "error";
      feedback.hidden = false;
    }
    avatarInput.value = "";
    return;
  }
  if (file.size > 2 * 1024 * 1024) {
    const feedback = document.querySelector("[data-profile-feedback]");
    if (feedback) {
      feedback.textContent = "Ukuran foto maksimal 2 MB.";
      feedback.dataset.status = "error";
      feedback.hidden = false;
    }
    avatarInput.value = "";
    return;
  }
  const previewUrl = URL.createObjectURL(file);
  setProfileAvatar(previewUrl);
  const feedback = document.querySelector("[data-profile-feedback]");
  const formData = new FormData();
  formData.set("action", "profile_avatar");
  formData.set("avatar", file);

  if (feedback) feedback.hidden = true;
  try {
    const response = await fetch("meeting-api.php", {
      method: "POST",
      headers: { "X-CSRF-Token": csrfToken },
      body: formData,
    });
    const responseText = await response.text();
    let result;
    try {
      result = JSON.parse(responseText);
    } catch {
      throw new Error("Server mengembalikan respons tidak valid. Muat ulang halaman lalu coba lagi.");
    }
    if (!response.ok) throw new Error(result.error ?? "Foto profil gagal diperbarui.");
    if (feedback) {
      feedback.textContent = result.message;
      feedback.dataset.status = "success";
      feedback.hidden = false;
    }
    setProfileAvatar(result.avatar_path);
  } catch (error) {
    if (feedback) {
      feedback.textContent = error.message;
      feedback.dataset.status = "error";
      feedback.hidden = false;
    }
  } finally {
    URL.revokeObjectURL(previewUrl);
    avatarInput.value = "";
  }
});

avatarDeleteButton?.addEventListener("click", async () => {
  closeAvatarMenu();
  if (!window.confirm("Hapus foto profil saat ini?")) return;
  const feedback = document.querySelector("[data-profile-feedback]");
  try {
    const result = await submitMeetingRequest({ action: "delete_avatar" });
    setProfileAvatar(null);
    if (feedback) {
      feedback.textContent = result.message;
      feedback.dataset.status = "success";
      feedback.hidden = false;
    }
  } catch (error) {
    if (feedback) {
      feedback.textContent = error.message;
      feedback.dataset.status = "error";
      feedback.hidden = false;
    }
  }
});

document.addEventListener("click", (event) => {
  if (!avatarMenu || avatarMenu.hidden) return;
  if (!event.target.closest(".profile-avatar-actions")) closeAvatarMenu();
});
