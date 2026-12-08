/* Disclosure não modal: preserva os links, permissões e ações existentes. */
export function initMobileNavigation() {
  const sidebar = document.getElementById("sidebar_container");
  const toggle = document.getElementById("mobile_nav_toggle");
  const content = document.getElementById("sidebar_content");
  if (!sidebar || !toggle || !content) return;
  const desktop = window.matchMedia("(min-width: 901px)");
  function setOpen(open, restoreFocus = false) {
    sidebar.classList.toggle("is-open", open);
    toggle.setAttribute("aria-expanded", String(open));
    if (restoreFocus && !desktop.matches) toggle.focus();
  }
  toggle.addEventListener("click", () => setOpen(!sidebar.classList.contains("is-open")));
  sidebar.addEventListener("click", (event) => {
    const target = event.target instanceof Element ? event.target.closest('[data-action="nav.go"]') : null;
    if (target && !desktop.matches) setOpen(false, true);
  });
  sidebar.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && !desktop.matches && sidebar.classList.contains("is-open")) {
      event.preventDefault();
      setOpen(false, true);
    }
  });
  desktop.addEventListener("change", () => {
    const wasInMenu = content.contains(document.activeElement);
    setOpen(false, wasInMenu);
  });
}
