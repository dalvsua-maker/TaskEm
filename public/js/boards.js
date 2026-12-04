/**
 * Lista de tableros del usuario (boards.html).
 */

const boardsEl = document.getElementById("boards");
const emptyEl = document.getElementById("empty");

// Etiqueta de color para cada rol
const ROLE_BADGE = {
  admin: '<span class="badge text-bg-primary ms-2">Admin</span>',
  member: '<span class="badge text-bg-success ms-2">Miembro</span>',
  observer: '<span class="badge text-bg-secondary ms-2">Observador</span>',
};

/**
 * Pide los tableros al servidor y los dibuja como tarjetas.
 * @returns {Promise<void>}
 */
async function loadBoards() {
  const { boards } = await Api.get("boards.php");
  emptyEl.classList.toggle("d-none", boards.length > 0);
  boardsEl.innerHTML = boards
    .map(
      (b) => `
    <div class="col-12 col-sm-6 col-lg-4">
      <div class="card board-tile h-100 shadow-sm">
        <div class="card-body">
          <h3 class="h5 card-title">
            <a
              class="stretched-link text-decoration-none"
              href="board.html?id=${b.id}"
            >${esc(b.name)}</a>
          </h3>
          <p class="card-text small text-muted mb-0">
            <i class="bi bi-people"></i>
            ${b.memberCount} persona${b.memberCount === 1 ? "" : "s"}
            ${ROLE_BADGE[b.role]}
          </p>
        </div>
      </div>
    </div>`,
    )
    .join("");
}

// Crear un tablero nuevo y abrirlo
document
  .getElementById("new-board-form")
  .addEventListener("submit", async (e) => {
    e.preventDefault();
    const input = document.getElementById("new-board-name");
    try {
      const { id } = await Api.post("boards.php", { name: input.value });
      location.href = `board.html?id=${id}`;
    } catch (err) {
      toast(err.message);
    }
  });

// Arranque: nombre del usuario y lista de tableros
(async () => {
  const { user } = await Api.get("auth.php?action=me");
  document.getElementById("user-name").textContent = user.name;
  await loadBoards();
})().catch((err) => toast(err.message));
