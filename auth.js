document.querySelectorAll("form[data-auth-form]").forEach((form) => {
  const password = form.elements.namedItem("password");
  const confirmation = form.elements.namedItem("password_confirmation");

  if (!password) {
    return;
  }

  const validatePasswords = () => {
    password.setCustomValidity(
      password.value.length === 0 ? "Kata sandi wajib diisi." : "",
    );

    if (confirmation) {
      confirmation.setCustomValidity(
        confirmation.value.length === 0
          ? "Konfirmasi kata sandi wajib diisi."
          : confirmation.value !== password.value
            ? "Konfirmasi kata sandi tidak cocok."
            : "",
      );
    }
  };

  form.addEventListener("input", validatePasswords);
  form.addEventListener("submit", (event) => {
    validatePasswords();

    if (!form.checkValidity()) {
      event.preventDefault();
      form.reportValidity();
    }
  });
});