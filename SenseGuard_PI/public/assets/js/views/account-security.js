import { apiFetch } from "../api.js";
import { h } from "../utils/dom.js";

const call = (action, body) => apiFetch("security.php?action=" + action, body === undefined ? {} : { method: "POST", body });

export async function bindAccountSecurity() {
  const host = document.getElementById("account-security");
  if (!host) return;
  let status;
  const connected = () => host.isConnected;
  async function reload() {
    try { status = await call("status"); if (connected()) paint(); }
    catch (error) { if (connected()) host.textContent = error.message; }
  }
  function paint(codes = []) {
    host.innerHTML = '<p class="settings-helper">' + (status.emailVerified ? "E-mail verificado." : "E-mail ainda não verificado.") + '</p>' +
      '<p class="settings-helper">2FA: ' + (status.mfaEnabled ? "Ativo · " + h(status.phoneMasked) : "Desativado") + '</p>' +
      '<div class="settings-modal-actions">' +
      (!status.emailVerified ? '<button class="settings-button secondary" data-operation="verify-email">Verificar e-mail</button>' : "") +
      (status.mfaEnabled ? '<button class="settings-button secondary" data-operation="phone">Alterar celular</button><button class="settings-button secondary" data-operation="disable">Desativar 2FA</button><button class="settings-button secondary" data-operation="backup">Novos códigos de recuperação</button>'
        : '<button class="settings-button primary" data-operation="enable"' + (status.emailVerified ? "" : " disabled") + '>Ativar 2FA</button>') +
      '</div><p class="settings-helper" role="status"></p>';
    host.querySelectorAll("[data-operation]").forEach(b => b.addEventListener("click", () => begin(b.dataset.operation)));
    if (codes.length) {
      const section = document.createElement("section");
      section.className = "settings-security-note";
      const note = document.createElement("p");
      note.textContent = "Guarde estes códigos de uso único em local seguro. Não serão exibidos novamente.";
      const pre = document.createElement("pre");
      pre.textContent = codes.join("\n");
      const hide = document.createElement("button");
      hide.className = "settings-button secondary"; hide.type = "button"; hide.textContent = "Já guardei os códigos";
      hide.addEventListener("click", () => section.remove());
      section.append(note, pre, hide); host.append(section);
    }
  }
  function begin(operation) {
    if (!status || !connected()) return;
    const label = { "verify-email": "Verificar e-mail", "change-email": "Alterar e-mail", enable: "Ativar 2FA", phone: "Alterar celular", disable: "Desativar 2FA", backup: "Gerar novos códigos", password: "Alterar senha" }[operation];
    if (!label) return;
    const overlay = document.createElement("div");
    overlay.className = "settings-modal-backdrop";
    overlay.innerHTML = '<section class="settings-security-modal" role="dialog" aria-modal="true" aria-labelledby="security-modal-title"><h3 id="security-modal-title">' + h(label) + '</h3><form class="settings-form"></form><p role="status" aria-live="polite"></p><button type="button" class="settings-button secondary" data-cancel>Cancelar</button></section>';
    document.body.append(overlay);
    const form = overlay.querySelector("form"), feedback = overlay.querySelector("p");
    const previous = document.activeElement;
    let stage = "start", channel = "", busy = false;
    function close(force = false) { if (busy && force !== true) return; overlay.remove(); document.removeEventListener("keydown", key); previous?.focus(); }
    function key(e) {
      if (e.key === "Escape") close();
      if (e.key === "Tab") {
        const nodes = [...overlay.querySelectorAll("input, button:not(:disabled)")];
        if (e.shiftKey && document.activeElement === nodes[0]) { e.preventDefault(); nodes.at(-1)?.focus(); }
        else if (!e.shiftKey && document.activeElement === nodes.at(-1)) { e.preventDefault(); nodes[0]?.focus(); }
      }
    }
    document.addEventListener("keydown", key);
    overlay.querySelector("[data-cancel]").addEventListener("click", close);
    function field(label, name, type, auto) {
      const l = document.createElement("label"); l.className = "settings-label"; l.textContent = label;
      const input = document.createElement("input"); input.className = "settings-input"; input.name = name; input.type = type; input.autocomplete = auto; input.required = true;
      if (name === "newPassword") { input.minLength = 12; input.maxLength = 72; }
      if (name === "newEmail") input.maxLength = 100;
      if (name === "code") input.maxLength = 32;
      l.append(input); form.append(l);
    }
    function step() {
      form.replaceChildren();
      if (stage === "start") {
        field("Senha atual", "password", "password", "current-password");
        if (operation === "change-email") field("Novo e-mail", "newEmail", "email", "email");
        if (operation === "phone" || operation === "enable") field("Celular com DDI (+55...)", "phone", "tel", "tel");
      } else if (stage === "ready") field("Nova senha (12 a 72 bytes)", "newPassword", "password", "new-password");
      else field(stage === "old" ? "Código SMS do celular atual ou código de recuperação" : channel === "sms" ? "Código enviado ao novo celular" : "Código enviado ao e-mail", "code", "text", "one-time-code");
      const button = document.createElement("button"); button.className = "settings-button primary"; button.type = "submit"; button.textContent = "Confirmar"; form.append(button);
      if (stage !== "start" && stage !== "ready") {
        const resend = document.createElement("button"); resend.className = "settings-button secondary"; resend.type = "button"; resend.textContent = "Reenviar (intervalo de 60 s)";
        resend.addEventListener("click", async () => {
          if (busy) return; busy = true; resend.disabled = true;
          try { await call("settings-resend", {}); feedback.textContent = "Código solicitado. Aguarde antes de repetir."; }
          catch (error) { feedback.textContent = error.message; }
          finally { busy = false; resend.disabled = false; }
        }); form.append(resend);
      }
      form.querySelector("input")?.focus();
    }
    form.addEventListener("submit", async event => {
      event.preventDefault(); if (busy) return; busy = true;
      const button = form.querySelector('button[type="submit"]'); button.disabled = true;
      const data = Object.fromEntries(new FormData(form));
      try {
        const result = await call(stage === "start" ? "settings-start" : "settings-confirm", { ...data, operation });
        if (!overlay.isConnected) return;
        if (result.logout) { window.location.assign("index.php?reset=1"); return; }
        if (result.success) {
          status = result.status;
          close(true);
          if (connected()) {
            paint(result.recoveryCodes || []);
            const email = host.closest("section")?.querySelector(".settings-security-info strong");
            if (email) email.textContent = status.email;
            const note = host.querySelector('[role="status"]');
            if (note) note.textContent = "Alteração concluída.";
          }
          return;
        }
        stage = result.stage; channel = result.channel || ""; step(); feedback.textContent = "Confirme a próxima etapa.";
      } catch (error) { feedback.textContent = error.message; }
      finally { busy = false; button.disabled = false; }
    });
    step();
  }
  document.querySelectorAll("[data-security-action]").forEach(button => button.addEventListener("click", () => begin(button.dataset.securityAction === "email" ? "change-email" : "password")));
  await reload();
}
