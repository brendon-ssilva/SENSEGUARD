# SenseGuard — adaptação Mobile-First

Base: feat/api-importacao-dados, commit 0c8d402a0403503ed49d31f17aaac81d0dc0ee06. Escopo restrito à interface; API, banco, autenticação, gerador e tokens de identidade não foram modificados.

## Diagnóstico
- Sidebar de 148–224 px comprimia o conteúdo, com overflow ocultado.
- Grids, gráficos de largura intrínseca, filtros e formulários competiam por espaço; tabela de usuários sem contêiner de rolagem.
- Login ocultava a apresentação institucional e usava altura fixa; modais e ações de segurança precisavam de contenção.

## Implementação
- Menu expansível não modal, com as ações existentes, teclado/ESC, aria-expanded e restauração de foco. Sidebar de 224 px a partir de 901 px.
- Grids minmax(0, 1fr), progressão em 480, 521, 701, 801, 901 e 1101 px. Tabelas e gráficos densos têm rolagem local identificada, acessível por teclado.
- Login prioriza formulário e mantém conteúdo institucional abaixo; apenas a marca repetida é alternada. Duas colunas no desktop; paralaxe limitada ao mouse.
- Modais com altura dinâmica, corpo rolável, áreas de toque, importação e configurações adaptadas. Preservados tokens, fontes, ícones, gradientes e temas.

## Validação e limitações
Inspeção estática do código e teste isolado com Playwright/Chromium 144 em 12 larguras (320, 360, 375, 425, 768, 900, 901, 1024, 1280, 1440, 1920, 2560 px): abertura, fechamento, Escape, foco, transição de breakpoint e largura da fixture aprovados. O módulo local usado tinha o mesmo hash Git da versão publicada (04697a8676406b4c53a54d6e79affa3c8851104a). O teste reproduz apenas a estrutura e regras do menu, sem dados ou CSS completo. Para reprodução, veja tests/browser/responsive_navigation.py (Playwright opcional). O clone remoto não pôde ser executado no ambiente local por falha de DNS; não há capturas comparativas nem aprovação de testes de integração do sistema completo.
Validar em XAMPP com base de demonstração, temas claro/escuro/sistema e perfis admin/supervisor/técnico:
- Viewports: 320, 360, 375, 425, 768, 1024, 1280, 1440, 1920, 2560 px; intermediárias 390, 600, 900, 901, 1100, 1101 e paisagem de baixa altura.
- Login, recuperação, 2FA, navegação, filtros, CRUD, importação CSV/XLSX (seleção, validação, confirmação), histórico, gráficos, auditoria, configurações e logout.
- Checar acesso a todas as colunas (rolagem interna), ausência de overflow de página, nomes extensos, estados vazios, erros, teclado, foco, zoom 200%, modais com teclado virtual.
- Comparar capturas desktop com mesmos dados, tema, usuário e viewport.
- Executar npm test, npm run lint, php tests/run.php e testes HTTP de importação existentes. Não desabilitar segurança para facilitar testes.
