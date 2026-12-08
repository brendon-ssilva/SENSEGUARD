/* Upload, prévia e central de pendências cadastrais. */
import { apiFetch } from "../api.js";
import { state, canWrite } from "../state.js";
import { h } from "../utils/dom.js";
import { refreshAllData } from "../data.js";
import { renderView } from "../view-host.js";
import { machineActions } from "./machines.js";
import { sensorActions } from "./sensors.js";

const TYPES = { machines: "Máquinas", sensors: "Sensores", readings: "Leituras históricas" };
const model = {
  machines: ["name","serialNumber","model","manufacturer","location","department","status","installDate","lastMaintenance","nextMaintenance"],
  sensors: ["name","type","unit","location","minThreshold","maxThreshold","machineId","machineSerial"],
  readings: ["sensorId","value","readAt"],
};
let kind = "machines";
let file = null;
let result = null;
let validated = false;
let busy = false;
let message = "";
let pendingFilter = "all";

const instructions = {
  machines: "Obrigatório: nome. Demais campos podem ficar vazios. Sem status informado, a máquina entra como inativa até revisão.",
  sensors: "Obrigatórios: nome, tipo, limite mínimo e máximo. Importe máquinas primeiro para vincular por ID ou série. Sem vínculo, unidade ou localização, haverá pendência. Sensores novos começam offline.",
  readings: "Obrigatórios: sensorId, value e readAt. Importe somente leituras de sensores já cadastrados.",
};

function pendingRows() {
  return ["machines","sensors"].flatMap((type) => state[type]
    .filter((r) => Array.isArray(r.missingFields) && r.missingFields.length)
    .map((r) => ({ ...r, kind: type })));
}

function resultHtml(r) {
  if (!r) return "";
  const stats = [["Registros",r.total_registros],["Válidos",r.registros_validos],
    ["Importados",r.registros_importados],["Rejeitados",r.registros_rejeitados],
    ["Duplicados",r.registros_duplicados],["Com pendências",r.registros_com_pendencias ?? 0]];
  const errors = (r.erros || []).map((e) => '<li>Linha '+h(e.linha)+' · '+h(e.campo)+': '+h(e.mensagem)+'</li>').join("");
  const warnings = (r.pendencias || []).map((p) => '<li>Linha '+h(p.linha)+': '+h(p.campos.join(", "))+'</li>').join("");
  return '<div class="catalog-import-summary">'+stats.map(([label,n])=>'<span>'+h(label)+': <strong>'+h(n ?? 0)+'</strong></span>').join("")+'</div>'
    +(r.importacao_id ? '<p>Lote #'+h(r.importacao_id)+'</p>' : "")
    +(errors ? '<strong>Erros impeditivos</strong><ul class="catalog-import-list">'+errors+'</ul>' : "")
    +(warnings ? '<strong>Pendências não impeditivas</strong><ul class="catalog-import-list">'+warnings+'</ul>' : "")
    +(r.erros_truncados || r.pendencias_truncadas ? '<p>Exibidos até 100 detalhes de cada categoria. As contagens são completas.</p>' : "");
}

export function renderImports() {
  if (!canWrite()) return '<div class="panel-card panel-card-padded">Seu perfil não permite importar dados.</div>';
  const all = pendingRows();
  const filtered = all.filter((r) => pendingFilter === "all" || pendingFilter === r.kind);
  const options = Object.entries(TYPES).map(([key,label]) => '<option value="'+h(key)+'" '+(kind===key?"selected":"")+'>'+h(label)+'</option>').join("");
  const filters = [["all","Todos"],["machines","Máquinas"],["sensors","Sensores"]].map(([k,label])=>'<button class="filter-button'+(pendingFilter===k?" active":"")+'" data-action="imports.filter" data-value="'+k+'">'+label+'</button>').join("");
  const rows = filtered.map((r)=>'<tr><td>'+h(r.name)+' <span class="text-muted">#'+h(r.id)+'</span></td><td>'+h(TYPES[r.kind])+'</td><td>'+h(r.missingFields.join(" · "))+'</td><td><button class="action-button-outline" data-action="imports.edit" data-id="'+h(r.id)+'" data-value="'+h(r.kind)+'">Completar cadastro</button></td></tr>').join("");
  const disabled = busy ? " disabled" : "";
  return {
    html: '<div class="view-wrapper"><div class="section-page-header"><div><div class="section-page-title">Importação e pendências</div><div class="section-page-subtitle">Cadastre em lote e regularize informações faltantes.</div></div></div>'
      +'<div class="panel-card panel-card-padded"><h2>Importar arquivo</h2><div class="catalog-import-controls">'
      +'<div class="form-field-group"><label class="form-input-label" for="catalog-kind">Tipo de dados</label><select id="catalog-kind" class="form-input-field"'+disabled+'>'+options+'</select></div>'
      +'<div class="form-field-group"><label class="form-input-label" for="catalog-file">Arquivo CSV ou XLSX</label><input id="catalog-file" type="file" accept=".csv,.xlsx" class="form-input-field"'+disabled+'><span class="form-hint">'+(file?h(file.name):"Nenhum arquivo selecionado")+'</span></div></div>'
      +'<p class="form-hint">'+h(instructions[kind])+'</p><div class="catalog-import-actions">'
      +'<button class="action-button-outline" data-action="imports.template"'+disabled+'>Baixar modelo CSV</button>'
      +'<button class="button-primary" data-action="imports.validate"'+(!file||busy?" disabled":"")+'>Validar arquivo</button>'
      +'<button class="button-save" data-action="imports.commit"'+(!file||!validated||busy?" disabled":"")+'>Confirmar importação</button></div>'
      +'<div class="catalog-import-status" role="status" aria-live="polite">'+h(message)+'</div>'+resultHtml(result)+'</div>'
      +'<div class="panel-card panel-card-padded catalog-pending-table"><div class="section-page-header"><div><h2>Cadastros a completar</h2><p class="form-hint">'+all.length+' registros com pendências atuais, inclusive manuais.</p></div><button class="action-button-outline" data-action="imports.refresh"'+disabled+'>Atualizar</button></div>'
      +'<div class="filter-buttons-group">'+filters+'</div><div class="table-responsive-wrapper"><table><thead><tr><th>Cadastro</th><th>Tipo</th><th>Informações faltantes</th><th>Ação</th></tr></thead><tbody>'
      +(rows || '<tr><td colspan="4">Nenhum cadastro pendente neste filtro.</td></tr>')+'</tbody></table></div></div></div>',
    after(container) {
      container.querySelector("#catalog-kind")?.addEventListener("change", (e) => {
        kind = e.target.value; file = null; result = null; validated = false; message = ""; renderView();
      });
      container.querySelector("#catalog-file")?.addEventListener("change", (e) => {
        file = e.target.files?.[0] ?? null; result = null; validated = false; message = ""; renderView();
      });
    },
  };
}

async function run(validateOnly) {
  if (busy || !canWrite() || !file || (!validateOnly && !validated)) return;
  busy = true; validated = false; message = validateOnly ? "Validando arquivo..." : "Importando cadastro..."; result = null;
  await renderView();
  try {
    const data = new FormData(); data.append("arquivo", file);
    const entity = validateOnly ? "imports-validate" : "imports";
    result = await apiFetch("api.php?entity="+entity+"&tipo="+encodeURIComponent(kind), {method:"POST",body:data});
    validated = validateOnly && result.success === true;
    message = validateOnly ? "Pré-validação concluída. Revise os avisos e confirme para gravar." : "Importação concluída. As pendências podem ser regularizadas abaixo.";
    if (!validateOnly) {
      file = null;
      try { await refreshAllData(); } catch { message += " Não foi possível atualizar a lista. Use Atualizar, sem reenviar o arquivo."; }
    }
  } catch (error) {
    if (error.payload && typeof error.payload.total_registros === "number") result = error.payload;
    message = result ? "Lote rejeitado. Nenhum registro foi importado. Corrija os erros e selecione novamente o arquivo." : (validateOnly ? error.message : "Não foi possível confirmar a importação. Confira os cadastros e o histórico antes de tentar novamente. " + error.message);
  } finally {
    busy = false; await renderView();
  }
}

export const importActions = {
  "imports.validate": () => run(true),
  "imports.commit": () => run(false),
  "imports.refresh": () => refreshAllData(),
  "imports.filter"({value}) { if (["all","machines","sensors"].includes(value)) { pendingFilter = value; renderView(); } },
  "imports.edit"({id,value}) {
    if (!canWrite()) return;
    if (value === "machines" && state.machines.some((m) => m.id === id)) machineActions["machines.openEdit"]({id});
    if (value === "sensors" && state.sensors.some((s) => s.id === id)) sensorActions["sensors.openEdit"]({id});
  },
  "imports.template"() {
    if (!canWrite()) return;
    const url = URL.createObjectURL(new Blob(["\uFEFF" + model[kind].join(";") + "\r\n"], {type:"text/csv;charset=utf-8"}));
    const a = document.createElement("a"); a.href = url; a.download = "senseguard-" + kind + ".csv"; a.click();
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
  },
};
