/**
 * Cliente de la API compartido por todas las páginas, más utilidades comunes.
 */

/**
 * Objeto con los métodos para hablar con el servidor.
 */
const Api = {
  /**
   * Hace una petición a la API y devuelve el JSON de la respuesta.
   * @param {string} path Ruta dentro de api/, por ejemplo "boards.php".
   * @param {{method?: string, body?: object}} options Método HTTP y cuerpo.
   * @returns {Promise<object>} Datos que devuelve el servidor.
   */
  async request(path, { method = "GET", body } = {}) {
    const res = await fetch(`api/${path}`, {
      method,
      credentials: "same-origin",
      headers: body ? { "Content-Type": "application/json" } : {},
      body: body ? JSON.stringify(body) : undefined,
    });
    const data = await res.json().catch(() => ({}));

    // Sin sesión: volver al login salvo que ya estemos en él
    if (
      res.status === 401 &&
      !document.body.classList.contains("auth-page")
    ) {
      location.href = "index.html";
    }
    if (!res.ok) {
      throw new Error(data.error || `Error ${res.status}`);
    }
    return data;
  },
  get: (p) => Api.request(p),
  post: (p, body) => Api.request(p, { method: "POST", body }),
  patch: (p, body) => Api.request(p, { method: "PATCH", body }),
  del: (p) => Api.request(p, { method: "DELETE" }),
};

/**
 * Escapa texto antes de meterlo en innerHTML.
 * @param {string} str Texto que puede traer HTML.
 * @returns {string} Texto seguro para innerHTML.
 */
function esc(str) {
  const d = document.createElement("div");
  d.textContent = str ?? "";
  return d.innerHTML;
}

/**
 * Muestra un aviso flotante con Bootstrap.
 * @param {string} message Texto del aviso.
 * @param {string} type Color de Bootstrap: danger, success, info...
 */
function toast(message, type = "danger") {
  let box = document.getElementById("toast-box");

  // Crear el contenedor de avisos la primera vez
  if (!box) {
    box = document.createElement("div");
    box.id = "toast-box";
    box.className = "toast-container position-fixed bottom-0 end-0 p-3";
    document.body.appendChild(box);
  }

  const el = document.createElement("div");
  el.className = `toast align-items-center text-bg-${type} border-0`;
  el.innerHTML = `
    <div class="d-flex">
      <div class="toast-body">${esc(message)}</div>
      <button
        type="button"
        class="btn-close btn-close-white me-2 m-auto"
        data-bs-dismiss="toast"
      ></button>
    </div>`;
  box.appendChild(el);

  const t = new bootstrap.Toast(el, { delay: 3500 });

  // Al ocultarse, quitarlo del DOM
  el.addEventListener("hidden.bs.toast", () => el.remove());
  t.show();
}

/**
 * Cierra la sesión y vuelve al login.
 * @returns {Promise<void>}
 */
async function logout() {
  await Api.post("auth.php?action=logout");
  location.href = "index.html";
}
