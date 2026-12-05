(() => {
  const storageKey = "edustream-theme";
  const root = document.documentElement;
  let initialTheme = "light";
  let storageError = false;
  const lightLogo = "edustream-logo.png";
  const darkLogo = "edustream-logo-dark.png";

  try {
    initialTheme = localStorage.getItem(storageKey) === "dark" ? "dark" : "light";
  } catch (error) {
    storageError = true;
    console.warn("Unable to read the saved theme preference.", error);
  }

  function updateTheme(theme, persist = false) {
    const selectedTheme = theme === "dark" ? "dark" : "light";
    root.dataset.theme = selectedTheme;
    document.querySelectorAll(`img[src="${lightLogo}"], img[src="${darkLogo}"]`).forEach((logo) => {
      logo.src = selectedTheme === "dark" ? darkLogo : lightLogo;
    });
    document.querySelector('meta[name="theme-color"]')?.setAttribute(
      "content",
      selectedTheme === "dark" ? "#101923" : "#eaf1f7",
    );

    const themeSelect = document.querySelector("[data-theme-select]");
    if (themeSelect) themeSelect.value = selectedTheme;

    if (!persist) return true;

    try {
      localStorage.setItem(storageKey, selectedTheme);
      return true;
    } catch (error) {
      console.warn("Unable to save the theme preference.", error);
      return false;
    }
  }

  updateTheme(initialTheme);

  document.addEventListener("DOMContentLoaded", () => {
    updateTheme(root.dataset.theme);

    const button = document.createElement("button");
    button.className = "theme-toggle";
    button.type = "button";
    button.setAttribute("aria-pressed", String(initialTheme === "dark"));

    const icon = document.createElement("span");
    icon.className = "theme-toggle-icon";
    icon.setAttribute("aria-hidden", "true");

    const label = document.createElement("span");
    label.className = "theme-toggle-label";

    button.append(icon, label);

    const themeSelect = document.querySelector("[data-theme-select]");
    const themeFeedback = document.querySelector("[data-theme-feedback]");
    if (themeSelect) themeSelect.value = root.dataset.theme;
    const status = document.createElement("span");
    status.className = "theme-toggle-status";
    status.setAttribute("role", "status");
    status.setAttribute("aria-live", "polite");

    function renderTheme() {
      const isDark = root.dataset.theme === "dark";
      button.setAttribute("aria-pressed", String(isDark));
      button.setAttribute("aria-label", `Aktifkan mode ${isDark ? "terang" : "gelap"}`);
      button.title = `Beralih ke mode ${isDark ? "terang" : "gelap"}`;
      icon.textContent = isDark ? "☀" : "☾";
      label.textContent = isDark ? "Gelap" : "Terang";
    }

    function applyAndReport(theme) {
      const selectedTheme = theme === "dark" ? "dark" : "light";
      const saved = updateTheme(selectedTheme, true);
      renderTheme();

      if (themeFeedback) {
        themeFeedback.textContent = saved
          ? `Mode ${selectedTheme === "dark" ? "gelap" : "terang"} diterapkan.`
          : "Tema diterapkan, tetapi preferensi tidak dapat disimpan di browser ini.";
        themeFeedback.dataset.status = saved ? "success" : "error";
        themeFeedback.hidden = false;
      } else {
        status.textContent = saved
          ? ""
          : "Tema diterapkan, tetapi preferensi tidak dapat disimpan di browser ini.";
      }
    }

    const host = document.querySelector(".dashboard-header-actions, .home-nav, .site-header, .register-header, .meeting-setup-header, .meeting-room-header");
    if (host) {
      host.append(button, status);
    } else {
      button.classList.add("theme-toggle-floating");
      document.body.append(button, status);
    }

    if (storageError) {
      status.textContent = "Preferensi tema tidak dapat dibaca dari browser ini.";
    }

    button.addEventListener("click", () => {
      applyAndReport(root.dataset.theme === "dark" ? "light" : "dark");
    });

    themeSelect?.addEventListener("change", () => {
      applyAndReport(themeSelect.value);
    });

    renderTheme();
  });
})();
