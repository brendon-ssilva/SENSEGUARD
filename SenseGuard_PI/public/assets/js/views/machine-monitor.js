/* Monitoramento individual: histórico autenticado, limites atuais, seleção e atualização. */
import { fetchJson, apiFetch } from "../api.js";
import { state } from "../state.js";
import { h } from "../utils/dom.js";
import { openModal } from "../ui/modal.js";
import { MACHINE_STATUS } from "../constants.js";

export function chartHtml(rows, sensor) {
  const points = rows.filter(row => Number.isFinite(Number(row.value))).slice().reverse();
  if (!points.length) return '<p class="table-empty-state">Nenhuma leitura no período selecionado.</p>';
  const min = Number(sensor.minThreshold), max = Number(sensor.maxThreshold);
  const valid = Number.isFinite(min) && Number.isFinite(max) && sensor.minThreshold != null && sensor.maxThreshold != null && min <= max;
  const vals = points.map(p => Number(p.value));
  const lo = Math.min(...vals, ...(valid ? [min] : []));
  const hi = Math.max(...vals, ...(valid ? [max] : []));
  const pad = (hi - lo || Math.max(Math.abs(hi), 1)) * 0.1;
  const low = lo - pad, high = hi + pad;
  const x = i => 64 + i * 590 / Math.max(1, points.length - 1);
  const y = v => 180 - (v - low) / (high - low) * 155;
  const coords = vals.map((v, i) => x(i) + "," + y(v)).join(" ");
  const band = valid ? `<rect x="64" y="${y(max)}" width="590" height="${Math.max(1, y(min) - y(max))}" class="monitor-band"/><line x1="64" x2="654" y1="${y(max)}" y2="${y(max)}" class="monitor-limit"/><line x1="64" x2="654" y1="${y(min)}" y2="${y(min)}" class="monitor-limit"/>` : "";
  const dots = points.map((p, i) => `<circle cx="${x(i)}" cy="${y(vals[i])}" r="3" class="${valid && (vals[i] < min || vals[i] > max) ? "monitor-outlier" : "monitor-point"}"><title>${h(p.at)} · ${h(p.value)} ${h(sensor.unit)}</title></circle>`).join("");
  return `<div class="chart-scroll" tabindex="0" role="region" aria-label="Gráfico de histórico"><svg class="monitor-chart" viewBox="0 0 680 208" role="img" aria-label="Histórico de ${h(sensor.name)}"><title>Leituras de ${h(sensor.name)}</title><text x="2" y="25">${h(high.toPrecision(4))}</text><text x="2" y="180">${h(low.toPrecision(4))}</text>${band}<polyline points="${coords}" class="monitor-line"/>${dots}</svg></div><div class="monitor-axis"><span>${h(points[0].at)}</span><span>${h(points.at(-1).at)}</span></div><p class="text-muted">Linha azul: leituras · faixa verde: limites atuais · pontos vermelhos: fora da faixa. Escala horizontal por ordem de coleta, não por tempo decorrido.</p><details><summary>Consultar valores em tabela</summary><div class="table-responsive-wrapper" tabindex="0" role="region" aria-label="Valores de leituras"><table><thead><tr><th>Coleta</th><th>Valor (${h(sensor.unit)})</th></tr></thead><tbody>${points.slice().reverse().map(p => `<tr><td>${h(p.at)}</td><td>${h(p.value)}</td></tr>`).join("")}</tbody></table></div></details>`;
}

export function openMachineMonitor(id) {
  const machine = state.machines.find(m => String(m.id) === String(id));
  if (!machine) return;
  openModal("Monitoramento · " + machine.name, `<section class="machine-monitor"><p id="monitor_machine_status" class="text-muted"></p><div class="monitor-controls"><label>Sensor<select id="monitor_sensor" class="form-input-field"></select></label><label>Período<select id="monitor_period" class="form-input-field"><option value="24">Últimas 24 horas</option><option value="1">Última hora</option><option value="168">Últimos 7 dias</option></select></label></div><p id="monitor_summary" class="monitor-summary"></p><p id="monitor_feedback" role="status" class="text-muted">Carregando leituras...</p><div id="monitor_graph"></div></section>`, '<button class="button-cancel" data-action="modal.close">Fechar</button>', true);
  const context = "monitor:" + id;
  state.modalContext = context;
  const sensorSelect = document.getElementById("monitor_sensor");
  const period = document.getElementById("monitor_period");
  const graph = document.getElementById("monitor_graph");
  const feedback = document.getElementById("monitor_feedback");
  const summary = document.getElementById("monitor_summary");
  const status = document.getElementById("monitor_machine_status");
  const alive = () => state.modalContext === context && graph.isConnected;
  let sensors = state.sensors.filter(s => String(s.machineId) === String(id));
  let version = 0, timer = null, lastHtml = "";
  function options() {
    const selected = sensorSelect.value;
    const values = sensors.map(s => String(s.id));
    if (Array.from(sensorSelect.options).map(o => o.value).join(",") === values.join(",")) return;
    sensorSelect.replaceChildren(...sensors.map(s => new Option(s.name, s.id)));
    if (values.includes(selected)) sensorSelect.value = selected;
  }
  options();
  async function update() {
    if (!alive()) return;
    clearTimeout(timer);
    const seq = ++version;
    try {
      if (document.hidden) return;
      const data = await fetchJson("api.php?entity=monitoring");
      if (!alive() || seq !== version) return;
      const current = data.machines.find(m => String(m.id) === String(id));
      if (!current) { feedback.textContent = "Máquina indisponível."; return; }
      sensors = data.sensors.filter(s => String(s.machineId) === String(id));
      options();
      status.textContent = "Estado cadastrado: " + (MACHINE_STATUS[current.status]?.label || current.status) + " · " + sensors.filter(s => s.status === "alerta" || s.status === "offline").length + " sensores em alerta ou offline";
      const sensor = sensors.find(s => String(s.id) === sensorSelect.value);
      if (!sensor) { graph.textContent = "Nenhum sensor associado."; summary.textContent = ""; feedback.textContent = ""; lastHtml = ""; return; }
      const selected = sensorSelect.value, hours = period.value;
      const rows = await apiFetch("api.php?entity=readings&sensorId=" + encodeURIComponent(selected) + "&machineId=" + encodeURIComponent(id) + "&hours=" + encodeURIComponent(hours) + "&limit=300", { headers: { "X-SenseGuard-Poll": "1" } });
      if (!alive() || seq !== version || selected !== sensorSelect.value || hours !== period.value) return;
      const filtered = rows;
      const latest = sensor.lastReadingAt || "Sem coleta";
      summary.textContent = "Última leitura: " + (sensor.lastReadingAt ? sensor.currentValue + " " + (sensor.unit || "") + " · " + latest : "Sem coleta") + " · Limites atuais: " + sensor.minThreshold + " a " + sensor.maxThreshold;
      const html = chartHtml(filtered, sensor);
      if (html !== lastHtml) {
        const wasOpen = graph.querySelector("details")?.open;
        graph.innerHTML = html;
        if (wasOpen && graph.querySelector("details")) graph.querySelector("details").open = true;
        lastHtml = html;
      }
      feedback.textContent = filtered.length + " leituras exibidas (até 300 mais recentes por sensor) · Atualizado às " + new Date().toLocaleTimeString("pt-BR");
    } catch {
      if (alive() && seq === version) feedback.textContent = "Não foi possível atualizar. Último gráfico preservado.";
    } finally {
      if (alive() && seq === version) timer = window.setTimeout(update, 15000);
    }
  }
  sensorSelect.addEventListener("change", () => { lastHtml = ""; graph.textContent = "Carregando..."; void update(); });
  period.addEventListener("change", () => { lastHtml = ""; graph.textContent = "Carregando..."; void update(); });
  void update();
}
