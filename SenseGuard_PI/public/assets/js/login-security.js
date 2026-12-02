/* Formulário de confirmação sem alterar a apresentação do login. */
async function request(action, body) {
  const response = await fetch("security.php?action=" + action, {
    method: "POST", credentials: "same-origin", cache: "no-store",
    headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-Token": document.querySelector('meta[name="csrf-token"]')?.content || "" },
    body: JSON.stringify(body),
  });
  const data = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(data.error || "Não foi possível concluir a confirmação.");
  return data;
}

export function showLoginSecurity(mode) {
  const login = document.getElementById("login_form");
  if (!login || document.getElementById("login-security")) return;
  login.hidden = true;
  login.style.display = "none";
  const wrapper = document.createElement("section");
  wrapper.id = "login-security";
  wrapper.className = "login-form";
  wrapper.innerHTML = '<h3></h3><form class="login-form"></form><p role="status" aria-live="polite"></p><button class="forgot-password-button" type="button" data-back>Voltar ao login</button>';
  login.after(wrapper);
  const heading = wrapper.querySelector("h3");
  const form = wrapper.querySelector("form");
  const feedback = wrapper.querySelector("p");
  let stage = mode === "mfa" ? "sms" : "start";
  function field(label, type, name, autocomplete) {
    const group = document.createElement("div");
    group.className = "form-group";
    const id = "security-" + name;
    const l = document.createElement("label");
    l.htmlFor = id;
    l.textContent = label;
    const input = document.createElement("input");
    input.id = id; input.name = name; input.type = type; input.required = true; input.autocomplete = autocomplete;
    if (name === "code") input.maxLength = 32;
    if (name === "newPassword") { input.minLength = 12; input.maxLength = 72; }
    group.append(l, input);
    form.append(group);
  }
  function paint() {
    form.replaceChildren();
    heading.textContent = mode === "mfa" ? "Autenticação em duas etapas" : "Recuperar senha";
    if (stage === "start") field("E-mail cadastrado", "email", "email", "email");
    else if (stage === "ready") field("Nova senha (mínimo de 12 caracteres)", "password", "newPassword", "new-password");
    else field(stage === "sms" ? "Código SMS ou código de recuperação" : "Código enviado ao e-mail", "text", "code", "one-time-code");
    const button = document.createElement("button");
    button.className = "submit-button";
    button.type = "submit"; button.textContent = stage === "ready" ? "Alterar senha" : "Continuar";
    form.append(button);
    if (stage === "email" || stage === "sms") {
      const resend = document.createElement("button");
      resend.type = "button"; resend.className = "forgot-password-button"; resend.textContent = "Reenviar código (aguarde 60 segundos)";
      resend.addEventListener("click", async () => {
        resend.disabled = true;
        try {
          await request(mode === "mfa" ? "login-resend" : "reset-resend", {});
          feedback.textContent = "Se disponível, o código será enviado. Aguarde antes de solicitar novamente.";
        } catch (error) { feedback.textContent = error.message; }
        finally { resend.disabled = false; }
      });
      form.append(resend);
    }
    form.querySelector("input")?.focus();
  }
  form.addEventListener("submit", async event => {
    event.preventDefault();
    const button = form.querySelector('button[type="submit"]');
    if (!button || button.disabled) return;
    button.disabled = true;
    const body = Object.fromEntries(new FormData(form));
    try {
      const action = mode === "mfa" ? "login-confirm" : stage === "start" ? "reset-start" : stage === "ready" ? "reset-finish" : "reset-confirm";
      const data = await request(action, body);
      if (data.success && mode === "mfa") { window.location.assign("dashboard.php"); return; }
      if (data.success) { window.location.assign("index.php?reset=1"); return; }
      stage = data.stage;
      paint();
      feedback.textContent = data.message || (stage === "ready" ? "Identidade confirmada. Informe uma nova senha." : "Informe o código recebido.");
    } catch (error) { feedback.textContent = error.message; }
    finally { button.disabled = false; }
  });
  wrapper.querySelector("[data-back]").addEventListener("click", () => window.location.assign("index.php"));
  paint();
  if (mode === "mfa") feedback.textContent = "Use o código enviado ao telefone verificado ou um código de recuperação.";
}
