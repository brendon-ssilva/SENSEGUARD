"""Teste isolado do menu responsivo, sem banco/API; Playwright opcional.
Executar de SenseGuard_PI: python tests/browser/responsive_navigation.py
Requer playwright e Chromium (playwright install chromium ou SG_CHROMIUM_PATH).
A fixture usa apenas a estrutura e regras relevantes do menu, não o CSS completo.
"""
import os
from pathlib import Path

from playwright.sync_api import sync_playwright

root = Path(__file__).resolve().parents[2]
source = (root / "public/assets/js/ui/mobile-navigation.js").read_text(encoding="utf-8")
source = source.replace("export function", "function", 1)
html = """<!doctype html><html lang="pt-BR"><meta name="viewport" content="width=device-width, initial-scale=1"><style>
*{box-sizing:border-box}body{margin:0}
.app-wrapper{display:flex;flex-direction:column;min-height:100dvh}
.sidebar-container{width:100%;min-width:0}
.brand-header{display:flex;align-items:center;padding:14px 16px}
.mobile-nav-toggle{margin-inline-start:auto;display:inline-flex;min-height:44px}
.sidebar-content{display:none}
.sidebar-container.is-open .sidebar-content{display:block}
.navigation-menu{display:flex;flex-direction:column}
.nav-button{min-height:44px}
.main-content-area{min-width:0;flex:1}
@media(min-width:901px){
.app-wrapper{flex-direction:row}
.sidebar-container{width:224px;flex-shrink:0}
.sidebar-content,.sidebar-container.is-open .sidebar-content{display:contents}
.mobile-nav-toggle{display:none}}
</style><div class="app-wrapper"><aside id="sidebar_container" class="sidebar-container">
<header class="brand-header">SenseGuard<button id="mobile_nav_toggle" class="mobile-nav-toggle" aria-controls="sidebar_content" aria-expanded="false">Menu</button></header>
<div class="sidebar-content" id="sidebar_content"><nav class="navigation-menu">
<button class="nav-button" data-action="nav.go">Máquinas</button>
<button class="nav-button" data-action="nav.go">Configurações</button>
<button id="logout">Sair</button>
</nav></div></aside><main class="main-content-area">Conteúdo</main></div></html>"""

with sync_playwright() as p:
    options = {"args": ["--no-sandbox"]}
    if os.environ.get("SG_CHROMIUM_PATH"):
        options["executable_path"] = os.environ["SG_CHROMIUM_PATH"]
    browser = p.chromium.launch(**options)
    for width in [320, 360, 375, 425, 768, 900, 901, 1024, 1280, 1440, 1920, 2560]:
        page = browser.new_page(viewport={"width": width, "height": 650})
        page.set_content(html)
        page.add_script_tag(content=source + "\ninitMobileNavigation();")
        toggle = page.locator("#mobile_nav_toggle")
        nav = page.locator(".navigation-menu")
        link = page.locator('[data-action="nav.go"]').first
        if width < 901:
            assert toggle.is_visible() and not nav.is_visible()
            toggle.click()
            assert nav.is_visible() and toggle.get_attribute("aria-expanded") == "true"
            link.focus()
            page.keyboard.press("Escape")
            assert not nav.is_visible() and toggle.get_attribute("aria-expanded") == "false"
            assert toggle.evaluate("(e)=>e===document.activeElement")
            toggle.click()
            link.click()
            assert not nav.is_visible() and toggle.get_attribute("aria-expanded") == "false"
            toggle.click()
            page.set_viewport_size({"width": 1024, "height": 650})
            page.wait_for_function("!document.querySelector('#sidebar_container').classList.contains('is-open')")
            assert nav.is_visible() and not toggle.is_visible()
            page.set_viewport_size({"width": width, "height": 650})
            assert not nav.is_visible() and toggle.is_visible()
            assert toggle.get_attribute("aria-expanded") == "false"
        else:
            assert nav.is_visible() and not toggle.is_visible()
            link.click()
            assert nav.is_visible()
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
        print(f"{width}px: OK (fixture de navegação)")
        page.close()
    browser.close()
