/**
 * Vista de un tablero (board.html): columnas, tarjetas, objetivos y personas.
 * La interfaz oculta lo que tu rol no permite, pero el servidor vuelve a
 * comprobar cada permiso: no te fíes nunca solo del cliente.
 */

// Id del tablero que viene en la URL (board.html?id=...)
const boardId = new URLSearchParams(location.search).get("id");
const columnsEl = document.getElementById("columns");
const cardModalEl = document.getElementById("card-modal");
const cardModal = new bootstrap.Modal(cardModalEl);

// Todo lo que la página sabe del tablero
const state = { board: null, cards: [], me: null, openCardId: null };

// Textos y colores de cada rol
const ROLE_LABEL = {
  admin: "Admin",
  member: "Miembro",
  observer: "Observador",
};
const ROLE_CLASS = {
  admin: "text-bg-primary",
  member: "text-bg-success",
  observer: "text-bg-secondary",
};
const ROLE_HINT = {
  admin:
    "Gestionas personas, columnas y el tablero, y trabajas con todas las tarjetas.",
  member: "Puedes crear, editar y arrastrar tarjetas y gestionar sus objetivos.",
  observer: "Modo solo lectura.",
};

// Sin id no hay tablero que mostrar
if (!boardId) location.href = "boards.html";

/**
 * Indica si soy el admin del tablero.
 * @returns {boolean} true si mi rol es admin.
 */
const isAdmin = () => state.board.role === "admin";

/**
 * Indica si puedo modificar tarjetas (admin o miembro).
 * @returns {boolean} true si no soy observador.
 */
const canEdit = () => state.board.role !== "observer";

// Carga y pintado

/**
 * Pide el tablero al servidor, lo guarda en state y pinta la página.
 * @returns {Promise<void>}
 */
async function loadBoard() {
  const data = await Api.get(`boards.php?id=${encodeURIComponent(boardId)}`);
  Object.assign(state, data);
  renderHeader();
  render();
  renderMembers();
}

/**
 * Pinta la cabecera: nombre, etiqueta de rol y botones según el rol.
 * @returns {void}
 */
function renderHeader() {
  const { board } = state;
  document.title = `Task'em · ${board.name}`;
  document.getElementById("board-name").textContent = board.name;
  const badge = document.getElementById("role-badge");
  badge.className = `badge ${ROLE_CLASS[board.role]}`;
  badge.textContent = ROLE_LABEL[board.role];
  document.getElementById("role-hint").textContent = ROLE_HINT[board.role];
  document
    .getElementById("rename-board")
    .classList.toggle("d-none", !isAdmin());
  document
    .getElementById("delete-board")
    .classList.toggle("d-none", !isAdmin());
  document.getElementById("leave-board").classList.toggle("d-none", isAdmin());
}

/**
 * Saca las iniciales de un nombre (máximo 2 letras).
 * @param {string} name Nombre completo, por ejemplo "Lucía Pérez".
 * @returns {string} Iniciales en mayúsculas, por ejemplo "LP".
 */
function initials(name) {
  return name
    .split(/\s+/)
    .map((p) => p[0])
    .join("")
    .slice(0, 2)
    .toUpperCase();
}

/**
 * Devuelve el HTML del circulito con las iniciales de un usuario.
 * @param {{name: string}} user Usuario a dibujar.
 * @param {string} [extra=""] Clases CSS extra.
 * @returns {string} HTML del avatar.
 */
function avatar(user, extra = "") {
  return `<span class="avatar ${extra}" title="${esc(user.name)}">${esc(initials(user.name))}</span>`;
}

/**
 * Pinta todas las columnas con sus tarjetas y los formularios de añadir.
 * @returns {void}
 */
function render() {
  const { board, cards } = state;
  const last = board.columns.length - 1;
  const columnsHtml = board.columns
    .map((col, i) => {
      const colCards = cards.filter((c) => c.columnId === col.id);
      // Botones de columna, solo para el admin
      const tools = isAdmin()
        ? `
      <div class="btn-group btn-group-sm column-tools" data-column-id="${col.id}">
        <button class="btn btn-link px-1" data-col-action="left" title="Mover a la izquierda" ${i === 0 ? "disabled" : ""}><i class="bi bi-chevron-left"></i></button>
        <button class="btn btn-link px-1" data-col-action="right" title="Mover a la derecha" ${i === last ? "disabled" : ""}><i class="bi bi-chevron-right"></i></button>
        <button class="btn btn-link px-1" data-col-action="rename" title="Renombrar"><i class="bi bi-pencil"></i></button>
        <button class="btn btn-link px-1 text-danger" data-col-action="delete" title="Borrar"><i class="bi bi-trash"></i></button>
      </div>`
        : "";
      return `
      <section class="board-column" data-column-id="${col.id}">
        <header class="d-flex justify-content-between align-items-center gap-1 mb-2">
          <h2 class="h6 mb-0 text-truncate">${esc(col.name)}</h2>
          <div class="d-flex align-items-center">
            ${tools}
            <span class="badge rounded-pill text-bg-light">${colCards.length}</span>
          </div>
        </header>
        <div class="card-list" data-column-id="${col.id}">
          ${colCards.map(cardHtml).join("")}
        </div>
        ${
          canEdit()
            ? `
        <form class="new-card-form mt-2" data-column-id="${col.id}">
          <input class="form-control form-control-sm" name="title" placeholder="+ Añadir tarjeta" required>
        </form>`
            : ""
        }
      </section>`;
    })
    .join("");

  // Hueco para crear columnas, solo para el admin
  const addColumnHtml = isAdmin()
    ? `
    <section class="board-column add-column">
      <form id="new-column-form">
        <input class="form-control form-control-sm" name="name" placeholder="+ Añadir columna" required>
      </form>
    </section>`
    : "";

  columnsEl.innerHTML = columnsHtml + addColumnHtml;
}

/**
 * Devuelve el HTML de una tarjeta: título, progreso de objetivos y asignados.
 * @param {Object} card Tarjeta tal como la devuelve el servidor.
 * @returns {string} HTML de la tarjeta.
 */
function cardHtml(card) {
  const done = card.objectives.filter((o) => o.done).length;
  const total = card.objectives.length;
  const progress = total ? Math.round((done / total) * 100) : 0;
  return `
    <article class="task-card card shadow-sm mb-2 ${canEdit() ? "movable" : ""}"
             data-card-id="${card.id}" draggable="${canEdit()}">
      <div class="card-body p-2">
        <h3 class="h6 mb-1">${esc(card.title)}</h3>
        ${
          total
            ? `
          <div class="d-flex align-items-center gap-2 small text-muted">
            <i class="bi bi-check2-square"></i> ${done}/${total}
            <div class="progress flex-grow-1" style="height:4px">
              <div class="progress-bar ${done === total ? "bg-success" : ""}" style="width:${progress}%"></div>
            </div>
          </div>`
            : ""
        }
        <div class="d-flex mt-2 avatars">
          ${card.assignees.map((u) => avatar(u)).join("")}
        </div>
      </div>
    </article>`;
}

/**
 * Pinta la lista de personas del tablero y el formulario de añadir.
 * @returns {void}
 */
function renderMembers() {
  const { board, me } = state;
  document.getElementById("members-list").innerHTML = board.members
    .map((m) => {
      // El admin puede cambiar el rol y quitar a los demás
      const controls =
        isAdmin() && m.id !== me
          ? `
      <select class="form-select form-select-sm w-auto member-role" data-user-id="${m.id}">
        <option value="member" ${m.role === "member" ? "selected" : ""}>Miembro</option>
        <option value="observer" ${m.role === "observer" ? "selected" : ""}>Observador</option>
      </select>
      <button class="btn btn-sm btn-link text-danger member-remove" data-user-id="${m.id}" title="Quitar del tablero"><i class="bi bi-x-lg"></i></button>`
          : `<span class="badge ${ROLE_CLASS[m.role]}">${ROLE_LABEL[m.role]}</span>`;
      return `
      <li class="list-group-item d-flex align-items-center gap-2">
        ${avatar(m)}
        <div class="me-auto text-truncate">${esc(m.name)}<div class="text-muted small text-truncate">${esc(m.email)}</div></div>
        ${controls}
      </li>`;
    })
    .join("");
  document.getElementById("member-form").classList.toggle("d-none", !isAdmin());
  document.getElementById("member-hint").classList.toggle("d-none", isAdmin());
}

// Modal de tarjeta

/**
 * Abre el modal de una tarjeta.
 * @param {string} cardId Id de la tarjeta.
 * @returns {void}
 */
function openCard(cardId) {
  state.openCardId = cardId;
  renderCardModal();
  cardModal.show();
}

/**
 * Pinta el contenido del modal de la tarjeta abierta según mi rol.
 * @returns {void}
 */
function renderCardModal() {
  const card = state.cards.find((c) => c.id === state.openCardId);
  if (!card) return;
  const { board } = state;
  const edit = canEdit();
  const el = document.getElementById("card-modal-content");
  // Para no perder el foco al repintar
  const focusedId = document.activeElement?.id;

  // Se puede asignar al admin y a los miembros que aún no están asignados
  const candidates = board.members.filter(
    (m) => m.role !== "observer" && !card.assignees.some((a) => a.id === m.id),
  );

  el.innerHTML = `
    <div class="modal-header">
      <div>
        <h2 class="modal-title h5">${esc(card.title)}</h2>
        <span class="small text-muted">Creada por ${card.creator ? esc(card.creator.name) : "alguien que ya no está"}</span>
      </div>
      <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
    </div>
    <div class="modal-body">
      ${
        edit
          ? `
        <form id="edit-card-form" class="mb-4">
          <input class="form-control mb-2" name="title" value="${esc(card.title)}" required>
          <textarea class="form-control mb-2" name="description" rows="3" placeholder="Descripción">${esc(card.description)}</textarea>
          <button class="btn btn-sm btn-outline-primary" type="submit">Guardar cambios</button>
        </form>`
          : `
        <p class="mb-4">${card.description ? esc(card.description) : '<span class="text-muted">Sin descripción</span>'}</p>`
      }

      <h3 class="h6">Objetivos</h3>
      <ul class="list-group mb-2">
        ${
          card.objectives
            .map(
              (o) => `
          <li class="list-group-item d-flex align-items-center gap-2">
            <input class="form-check-input mt-0 objective-toggle" type="checkbox" data-objective-id="${o.id}"
                   ${o.done ? "checked" : ""} ${edit ? "" : "disabled"} id="obj-${o.id}">
            <label class="flex-grow-1 ${o.done ? "text-decoration-line-through text-muted" : ""}" for="obj-${o.id}">${esc(o.text)}</label>
            ${edit ? `<button class="btn btn-sm btn-link text-danger objective-delete" data-objective-id="${o.id}" title="Borrar"><i class="bi bi-trash"></i></button>` : ""}
          </li>`,
            )
            .join("") ||
          '<li class="list-group-item text-muted small">Sin objetivos todavía.</li>'
        }
      </ul>
      ${
        edit
          ? `
        <form id="new-objective-form" class="input-group input-group-sm mb-4">
          <input class="form-control" name="text" placeholder="Nuevo objetivo" required>
          <button class="btn btn-outline-secondary" type="submit">Añadir</button>
        </form>`
          : '<div class="mb-4"></div>'
      }

      <h3 class="h6">Asignados</h3>
      <ul class="list-group mb-2">
        ${
          card.assignees
            .map(
              (u) => `
          <li class="list-group-item d-flex align-items-center gap-2">${avatar(u)} ${esc(u.name)}
            ${edit ? `<button class="btn btn-sm btn-link text-danger ms-auto assignee-remove" data-user-id="${u.id}" title="Quitar"><i class="bi bi-x-lg"></i></button>` : ""}
          </li>`,
            )
            .join("") ||
          '<li class="list-group-item text-muted small">Nadie asignado.</li>'
        }
      </ul>
      ${
        edit && candidates.length
          ? `
        <form id="add-assignee-form" class="input-group input-group-sm">
          <select class="form-select" name="userId">
            ${candidates.map((m) => `<option value="${m.id}">${esc(m.name)} (${esc(m.email)})</option>`).join("")}
          </select>
          <button class="btn btn-outline-success" type="submit">Asignar</button>
        </form>`
          : ""
      }
    </div>
    ${
      edit
        ? `
      <div class="modal-footer justify-content-between">
        <div class="input-group input-group-sm w-auto">
          <label class="input-group-text" for="move-select">Mover a</label>
          <select class="form-select" id="move-select">
            ${board.columns.map((c) => `<option value="${c.id}" ${c.id === card.columnId ? "selected" : ""}>${esc(c.name)}</option>`).join("")}
          </select>
        </div>
        ${card.canDelete ? '<button class="btn btn-sm btn-outline-danger" id="delete-card">Borrar tarjeta</button>' : ""}
      </div>`
        : ""
    }`;

  // Devolver el foco a donde estaba
  const toFocus = focusedId && document.getElementById(focusedId);
  if (toFocus) {
    toFocus.focus();
  } else if (!cardModalEl.contains(document.activeElement)) {
    cardModalEl.focus();
  }
}

/**
 * Sustituye una tarjeta en el estado (o la añade si es nueva) y repinta
 * el tablero y, si está abierta, el modal.
 * @param {Object} card Tarjeta actualizada que devolvió el servidor.
 * @returns {void}
 */
function updateCard(card) {
  const i = state.cards.findIndex((c) => c.id === card.id);
  if (i >= 0) {
    state.cards[i] = card;
  } else {
    state.cards.push(card);
  }
  render();
  if (state.openCardId === card.id) renderCardModal();
}

// Acciones

/**
 * Ejecuta una petición y, si falla, muestra el error en un aviso.
 * @param {Function} fn Función que hace la petición y devuelve una promesa.
 * @returns {Promise<Object|null>} La respuesta, o null si hubo error.
 */
async function run(fn) {
  try {
    return await fn();
  } catch (err) {
    toast(err.message);
    return null;
  }
}

/**
 * Construye la URL de boards.php para este tablero.
 * @param {string} [action=""] Acción, por ejemplo "column" o "member".
 * @param {string} [extra=""] Parámetros extra, por ejemplo "&userId=...".
 * @returns {string} URL relativa.
 */
const boardUrl = (action = "", extra = "") =>
  `boards.php?id=${encodeURIComponent(boardId)}${action ? `&action=${action}` : ""}${extra}`;

/**
 * Construye la URL de cards.php para una tarjeta.
 * @param {string} id Id de la tarjeta.
 * @param {string} [action=""] Acción, por ejemplo "move" o "toggle".
 * @param {string} [extra=""] Parámetros extra, por ejemplo "&objectiveId=...".
 * @returns {string} URL relativa.
 */
const cardUrl = (id, action = "", extra = "") =>
  `cards.php?id=${encodeURIComponent(id)}${action ? `&action=${action}` : ""}${extra}`;

/**
 * Mueve una tarjeta a otra columna (si no está ya en ella).
 * @param {string} cardId Id de la tarjeta.
 * @param {string} columnId Id de la columna de destino.
 * @returns {Promise<void>}
 */
async function moveCard(cardId, columnId) {
  const card = state.cards.find((c) => c.id === cardId);
  if (!card || card.columnId === columnId) return;
  const res = await run(() => Api.patch(cardUrl(cardId, "move"), { columnId }));
  if (res) updateCard(res.card);
}

// Formularios del tablero (nueva tarjeta y nueva columna)
columnsEl.addEventListener("submit", async (e) => {
  e.preventDefault();
  const form = e.target;
  if (form.classList.contains("new-card-form")) {
    const res = await run(() =>
      Api.post("cards.php", {
        boardId,
        columnId: form.dataset.columnId,
        title: form.elements.title.value,
      }),
    );
    if (res) updateCard(res.card);
  } else if (form.id === "new-column-form") {
    const res = await run(() =>
      Api.post(boardUrl("column"), { name: form.elements.name.value }),
    );
    if (res) {
      state.board.columns.push(res.column);
      render();
    }
  }
});

/**
 * Ejecuta un botón de columna: mover, renombrar o borrar.
 * @param {string} columnId Id de la columna.
 * @param {string} action "left", "right", "rename" o "delete".
 * @returns {Promise<void>}
 */
async function columnAction(columnId, action) {
  const extra = `&columnId=${encodeURIComponent(columnId)}`;
  const col = state.board.columns.find((c) => c.id === columnId);
  if (action === "left" || action === "right") {
    const res = await run(() =>
      Api.patch(boardUrl("column-move", extra), { direction: action }),
    );
    if (res) state.board.columns = res.columns;
  } else if (action === "rename") {
    const name = prompt("Nuevo nombre de la columna", col.name);
    if (!name) return;
    const res = await run(() => Api.patch(boardUrl("column", extra), { name }));
    if (res) col.name = res.column.name;
  } else if (action === "delete") {
    if (!confirm(`¿Borrar la columna «${col.name}»?`)) return;
    const res = await run(() => Api.del(boardUrl("column", extra)));
    if (res) {
      state.board.columns = state.board.columns.filter(
        (c) => c.id !== columnId,
      );
    }
  }
  render();
}

// Clics en el tablero: botones de columna o abrir una tarjeta
columnsEl.addEventListener("click", (e) => {
  const colBtn = e.target.closest("[data-col-action]");
  if (colBtn) {
    columnAction(
      colBtn.closest(".column-tools").dataset.columnId,
      colBtn.dataset.colAction,
    );
    return;
  }
  const cardEl = e.target.closest(".task-card");
  if (cardEl) openCard(cardEl.dataset.cardId);
});

// Arrastrar y soltar nativo de HTML5 (solo admin y miembros)
columnsEl.addEventListener("dragstart", (e) => {
  const cardEl = e.target.closest(".task-card");
  if (!cardEl || cardEl.getAttribute("draggable") !== "true") return;
  e.dataTransfer.setData("text/plain", cardEl.dataset.cardId);
  cardEl.classList.add("dragging");
});

// Al soltar o cancelar, quitar el efecto de arrastre
columnsEl.addEventListener("dragend", (e) =>
  e.target.closest?.(".task-card")?.classList.remove("dragging"),
);

// Al pasar por encima de una columna, marcarla como destino
columnsEl.addEventListener("dragover", (e) => {
  const col = e.target.closest(".board-column[data-column-id]");
  if (!col || !canEdit()) return;
  e.preventDefault();
  columnsEl
    .querySelectorAll(".drop-target")
    .forEach((c) => c !== col && c.classList.remove("drop-target"));
  col.classList.add("drop-target");
});

// Al salir de la columna, quitar la marca
columnsEl.addEventListener("dragleave", (e) => {
  const col = e.target.closest(".board-column");
  if (col && !col.contains(e.relatedTarget)) {
    col.classList.remove("drop-target");
  }
});

// Al soltar, mover la tarjeta a esa columna
columnsEl.addEventListener("drop", (e) => {
  const col = e.target.closest(".board-column[data-column-id]");
  if (!col) return;
  e.preventDefault();
  col.classList.remove("drop-target");
  moveCard(e.dataTransfer.getData("text/plain"), col.dataset.columnId);
});

// Formularios del modal: editar, nuevo objetivo y asignar
cardModalEl.addEventListener("submit", async (e) => {
  e.preventDefault();
  const form = e.target;
  const id = state.openCardId;
  let res = null;
  if (form.id === "edit-card-form") {
    res = await run(() =>
      Api.patch(cardUrl(id, "edit"), {
        title: form.elements.title.value,
        description: form.elements.description.value,
      }),
    );
    if (res) toast("Tarjeta guardada", "success");
  } else if (form.id === "new-objective-form") {
    res = await run(() =>
      Api.post(cardUrl(id, "objective"), { text: form.elements.text.value }),
    );
  } else if (form.id === "add-assignee-form") {
    res = await run(() =>
      Api.post(cardUrl(id, "assignee"), { userId: form.elements.userId.value }),
    );
  }
  if (res) updateCard(res.card);
});

// Cambios en el modal: tachar objetivo o mover de columna
cardModalEl.addEventListener("change", async (e) => {
  const id = state.openCardId;
  if (e.target.classList.contains("objective-toggle")) {
    const res = await run(() =>
      Api.patch(cardUrl(id, "toggle"), {
        objectiveId: e.target.dataset.objectiveId,
      }),
    );
    if (res) {
      updateCard(res.card);
    } else {
      renderCardModal();
    }
  } else if (e.target.id === "move-select") {
    await moveCard(id, e.target.value);
  }
});

// Clics en el modal: borrar objetivo, quitar asignado o borrar tarjeta
cardModalEl.addEventListener("click", async (e) => {
  const id = state.openCardId;
  const objDel = e.target.closest(".objective-delete");
  const assigneeRemove = e.target.closest(".assignee-remove");
  if (objDel) {
    const res = await run(() =>
      Api.del(
        cardUrl(id, "objective", `&objectiveId=${objDel.dataset.objectiveId}`),
      ),
    );
    if (res) updateCard(res.card);
  } else if (assigneeRemove) {
    const res = await run(() =>
      Api.del(
        cardUrl(id, "assignee", `&userId=${assigneeRemove.dataset.userId}`),
      ),
    );
    if (res) updateCard(res.card);
  } else if (e.target.id === "delete-card") {
    if (!confirm("¿Borrar esta tarjeta?")) return;
    const res = await run(() => Api.del(cardUrl(id)));
    if (res) {
      state.cards = state.cards.filter((c) => c.id !== id);
      cardModal.hide();
      render();
    }
  }
});

// Al cerrar el modal ya no hay tarjeta abierta
cardModalEl.addEventListener("hidden.bs.modal", () => {
  state.openCardId = null;
});

// Personas del tablero: añadir por email con un rol
document.getElementById("member-form").addEventListener("submit", async (e) => {
  e.preventDefault();
  const input = document.getElementById("member-email");
  const role = document.getElementById("member-role").value;
  const res = await run(() =>
    Api.post(boardUrl("member"), { email: input.value, role }),
  );
  if (res) {
    state.board.members.push(res.member);
    input.value = "";
    renderSuggestions([]);
    renderMembers();
    toast(
      `${res.member.name} añadido como ${ROLE_LABEL[res.member.role].toLowerCase()}`,
      "success",
    );
  }
});

// Sugerencias de usuarios mientras se escribe (nombre o email)
const memberInput = document.getElementById("member-email");
const suggestionsEl = document.getElementById("member-suggestions");
let searchTimer = null;

/**
 * Pinta la lista de sugerencias, o la oculta si no hay ninguna.
 * @param {Array<{id: string, name: string, email: string}>} users Usuarios encontrados.
 * @returns {void}
 */
function renderSuggestions(users) {
  suggestionsEl.innerHTML = users
    .map(
      (u) => `
    <button type="button" class="list-group-item list-group-item-action d-flex align-items-center gap-2" data-email="${esc(u.email)}">
      ${avatar(u)} <span>${esc(u.name)}</span> <span class="text-muted small ms-auto">${esc(u.email)}</span>
    </button>`,
    )
    .join("");
  suggestionsEl.classList.toggle("d-none", users.length === 0);
}

// Buscar usuarios al escribir
memberInput.addEventListener("input", () => {
  clearTimeout(searchTimer);
  const q = memberInput.value.trim();
  if (q.length < 2) {
    renderSuggestions([]);
    return;
  }
  // Esperar a que deje de escribir para no hacer una petición por tecla
  searchTimer = setTimeout(async () => {
    const res = await run(() =>
      Api.get(boardUrl("search-users", `&q=${encodeURIComponent(q)}`)),
    );
    // Ignorar respuestas viejas si el texto ya cambió
    if (res && memberInput.value.trim() === q) renderSuggestions(res.users);
  }, 250);
});

// Elegir una sugerencia rellena el email
suggestionsEl.addEventListener("click", (e) => {
  const item = e.target.closest("[data-email]");
  if (!item) return;
  memberInput.value = item.dataset.email;
  renderSuggestions([]);
  memberInput.focus();
});

// Cerrar las sugerencias al hacer clic fuera
document.addEventListener("click", (e) => {
  if (!e.target.closest("#member-form")) renderSuggestions([]);
});

// Cambiar el rol de una persona
document
  .getElementById("members-list")
  .addEventListener("change", async (e) => {
    if (!e.target.classList.contains("member-role")) return;
    const userId = e.target.dataset.userId;
    const res = await run(() =>
      Api.patch(boardUrl("member", `&userId=${userId}`), {
        role: e.target.value,
      }),
    );
    // Recargar: cambiar a observador también lo quita de las tarjetas
    if (res) {
      await loadBoard();
    } else {
      renderMembers();
    }
  });

// Quitar a una persona del tablero
document
  .getElementById("members-list")
  .addEventListener("click", async (e) => {
    const btn = e.target.closest(".member-remove");
    if (!btn) return;
    const member = state.board.members.find(
      (m) => m.id === btn.dataset.userId,
    );
    if (!confirm(`¿Quitar a ${member.name} del tablero?`)) return;
    const res = await run(() =>
      Api.del(boardUrl("member", `&userId=${member.id}`)),
    );
    if (res) await loadBoard();
  });

// Renombrar el tablero (admin)
document.getElementById("rename-board").addEventListener("click", async () => {
  const name = prompt("Nuevo nombre del tablero", state.board.name);
  if (!name) return;
  const res = await run(() => Api.patch(boardUrl("rename"), { name }));
  if (res) {
    state.board.name = res.name;
    renderHeader();
  }
});

// Borrar el tablero (admin)
document.getElementById("delete-board").addEventListener("click", async () => {
  if (
    !confirm(
      `¿Borrar el tablero «${state.board.name}» y todas sus tarjetas? No se puede deshacer.`,
    )
  ) {
    return;
  }
  const res = await run(() => Api.del(boardUrl()));
  if (res) location.href = "boards.html";
});

// Salir del tablero (miembro u observador)
document.getElementById("leave-board").addEventListener("click", async () => {
  if (!confirm(`¿Salir del tablero «${state.board.name}»?`)) return;
  const res = await run(() => Api.post(boardUrl("leave")));
  if (res) location.href = "boards.html";
});

// Arranque: cargar el tablero
loadBoard().catch((err) => {
  toast(err.message);
  document.getElementById("board-name").textContent =
    "No se pudo cargar el tablero";
});
