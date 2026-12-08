/* Carga e atualização dos dados do painel. */
import { state } from "./state.js";
import { fetchJson } from "./api.js";
import { renderAll, renderView, renderChrome } from "./view-host.js";

let generation = 0;
let started = false;
const keys = ["machines", "sensors", "orders"];

const list = (value) => (Array.isArray(value) ? value : []);

export async function refreshAllData() {
  generation += 1;
  const data = await fetchJson("api.php?entity=all");
  generation += 1;
  if (!data || typeof data !== "object" || Array.isArray(data)) {
    throw new Error("A API retornou uma estrutura de dados inválida.");
  }

  state.users = list(data.users);
  state.machines = list(data.machines);
  state.sensors = list(data.sensors);
  state.orders = list(data.orders);
  state.corporations = list(data.corporations);
  state.meta = data.meta && typeof data.meta === "object" ? data.meta : {};
  state.dataLoaded = true;
  renderAll();
}

/** Insere ou substitui um registro numa lista do estado (usado após salvar ordens e usuários). */
export function upsert(listName, record) {
  generation += 1;
  const id = String(record.id);
  const items = state[listName];
  const index = items.findIndex((item) => String(item.id) === id);
  state[listName] = index === -1 ? [...items, record] : items.map((item, i) => (i === index ? { ...item, ...record } : item));
}

export async function loadAudit() {
  state.audit = list(await fetchJson("api.php?entity=audit&limit=200"));
  renderView();
}


/** Polling sequencial, sem sobreposição; pausa em abas ocultas e durante edição. */
export function startMonitoring() {
  if (started) return;
  started = true;
  let delay = 10000;
  let lastSuccess = null;
  const relevant = new Set(["dashboard", "machines", "sensors", "orders", "imports"]);
  const indicator = document.getElementById("monitoring_status");
  function show(text) {
    if (indicator && indicator.textContent !== text) indicator.textContent = text;
  }
  function busy() {
    return state.modalContext !== null || state.deleteId !== null ||
      document.getElementById("modal_overlay")?.classList.contains("show") ||
      document.activeElement?.matches("input:not([data-input]), textarea, select, [contenteditable=true]");
  }
  async function tick() {
    try {
      if (document.hidden || busy() || !relevant.has(state.view)) return;
      const version = generation;
      const view = state.view;
      const data = await fetchJson("api.php?entity=monitoring");
      if (generation !== version || busy() || state.view !== view || document.hidden) return;
      if (!data || !keys.every((key) => Array.isArray(data[key]))) throw new Error("Resposta inválida");
      const changed = !state.dataLoaded || keys.some((key) => JSON.stringify(state[key]) !== JSON.stringify(data[key]));
      if (changed) {
        for (const key of keys) state[key] = data[key];
        state.dataLoaded = true;
        const container = document.getElementById("view_container");
        const top = container?.scrollTop ?? 0;
        state.livePaint = true;
        try { renderChrome(); await renderView(); } finally { state.livePaint = false; }
        if (container && state.view === view) container.scrollTop = top;
      }
      lastSuccess = new Date();
      show("Sincronizado às " + lastSuccess.toLocaleTimeString("pt-BR"));
      delay = 10000;
    } catch {
      show(lastSuccess ? "Conexão instável · última atualização " + lastSuccess.toLocaleTimeString("pt-BR") : "Conexão instável · tentando novamente");
      delay = Math.min(delay * 2, 60000);
    } finally {
      window.setTimeout(tick, delay);
    }
  }
  show("Atualização automática · a cada 10 s");
  window.setTimeout(tick, delay);
}
