/**
 * Página de login y registro (index.html).
 */

// Si ya hay sesión, ir directamente a los tableros
(async () => {
  try {
    await Api.get("auth.php?action=me");
    location.href = "boards.html";
  } catch {
    // Sin sesión: se queda en el formulario
  }
})();

// Enviar el login
document.getElementById("tab-login").addEventListener("submit", async (e) => {
  e.preventDefault();
  try {
    await Api.post("auth.php?action=login", {
      email: document.getElementById("login-email").value,
      password: document.getElementById("login-password").value,
    });
    location.href = "boards.html";
  } catch (err) {
    toast(err.message);
  }
});

// Enviar el registro
document
  .getElementById("tab-register")
  .addEventListener("submit", async (e) => {
    e.preventDefault();
    try {
      await Api.post("auth.php?action=register", {
        name: document.getElementById("reg-name").value,
        email: document.getElementById("reg-email").value,
        password: document.getElementById("reg-password").value,
      });
      location.href = "boards.html";
    } catch (err) {
      toast(err.message);
    }
  });
