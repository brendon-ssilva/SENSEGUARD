# Importação de leituras — SenseGuard

## Escopo e decisões

A migração 009 já preparava dados.origem, id_importacao, recebido_em, anulada_em e id_usuario. A migração 012 completa o rastreamento com a tabela importacao (metadados do lote, não uma cópia das medições). Reutilizamos ReadingRepository, SensorRepository, SensorStatusRules, Validator, Database::transaction, autenticação, CSRF, roteador e AuditLog. O contrato original é de leituras históricas. A extensão para máquinas e sensores usa as mesmas rotas e está documentada em [IMPORTACAO_CADASTROS.md](IMPORTACAO_CADASTROS.md). Contas, credenciais, organizações e ordens de serviço continuam fora do escopo. Não há alteração na autenticação por token dos dispositivos. Não há filas ou serviços externos. O painel inclui a central Importação e pendências e continua consultando histórico e snapshot operacional.

| Formato | Decisão | Motivo |
|---|---|---|
| CSV | Suportado | Pequeno, interoperável, leitura incremental, PHP nativo |
| XLSX | Suportado se zip e dom ativos | Conveniente para planilhas; parser OOXML restrito, expansão limitada |
| TXT | Não suportado | Delimitadores e contrato ambíguos; use CSV |
| XML externo | Não suportado | Não há contrato de dados hierárquicos; risco e complexidade desnecessários |
| XLS legado | Não suportado | Formato binário antigo; converter para XLSX ou CSV |

Não há dependência Composer nova. PHP precisa de fileinfo; XLSX precisa adicionalmente de zip e dom. O gerador usa openpyxl >=3.1,<4. Formatos disponíveis são informados pelo servidor.

## Fluxo

```mermaid
flowchart TD
  A[Arquivo CSV ou XLSX] --> B[ApiHandler: sessão e CSRF]
  B --> C[ImportController: perfil e upload]
  C --> D[Parser CSV ou XLSX]
  D --> E[Validator: campos e tipos]
  E --> F[ReadingImport: organização e duplicidade]
  F --> G{Pré-validação?}
  G -->|Sim| H[Resultado sem gravação]
  G -->|Não| I{Todos os registros válidos?}
  I -->|Não| J[Metadados de lote rejeitado]
  I -->|Sim| K[Transação: lote, dados e estado do sensor]
  K --> L[Commit e auditoria]
  J --> L
  L --> M[JSON]
```

```mermaid
flowchart LR
  PY[Gerador Python] --> FILE[CSV / XLSX]
  FILE --> HTTP[public/api.php]
  HTTP --> HANDLER[ApiHandler / Router]
  HANDLER --> CTRL[ImportController]
  CTRL --> PARSER[CsvReadingParser / XlsxReadingParser]
  CTRL --> SVC[ReadingImport]
  SVC --> REPO[ReadingRepository / SensorRepository]
  REPO --> DB[(MySQL / MariaDB)]
  SVC --> DB
  CTRL --> AUDIT[AuditLog]
  AUDIT --> DB
```

## Instalação

1. Em banco de homologação, faça backup. Use o instalador existente ou configure config/config.local.php a partir do exemplo. Nunca versione esse arquivo.
2. No diretório SenseGuard_PI, execute php bin/migrate.php --status e php bin/migrate.php. Em instalação limpa por SQL, database/schema.sql já inclui 012.
3. No php.ini, confirme fileinfo e, para XLSX, zip e dom. No Apache/XAMPP reinicie após alterar. Confirme php -m. Ajuste upload_max_filesize e post_max_size (este deve permitir arquivo mais overhead multipart) e timeouts/limites do servidor.
4. Use public/ como raiz pública. Em homologação, pode iniciar php -S 127.0.0.1:8765 -t public.
5. No gerador, instale python -m pip install -r requirements.txt.

Configuração em config/config.local.php, seção import:
- max_bytes: padrão 2097152 (2 MiB), faixa 1024 a 10485760 bytes.
- max_rows: padrão 5000, faixa 1 a 5000.
- Limites adicionais fixos: CSV até 4096 bytes por linha; XLSX até 128 partes, 8 MiB por parte, 16 MiB de tamanho expandido total e razão de expansão 250:1 por parte.
- Não há variáveis de ambiente novas na aplicação; o teste E2E possui variáveis próprias.

## Endpoints

Base: public/api.php. O padrão de rotas por query é o adotado pelo projeto; não há dependência de rewrite.

| Método | Query | Objetivo |
|---|---|---|
| GET | ?entity=imports-formats | Formatos ativos, cabeçalho e limites |
| POST | ?entity=imports-validate | Valida o lote sem gravar |
| POST | ?entity=imports | Importa ou registra lote rejeitado |
| GET | ?entity=imports&id=123 | Resultado do lote da organização |

Todos requerem sessão e perfil admin/supervisor; POST requer X-CSRF-Token. Técnico não tem permissão. O token de dispositivo não autoriza esses endpoints. A organização e o autor vêm do contexto autenticado, nunca do arquivo. Consulte os modelos em exemplos/; não criamos um endpoint de download porque os arquivos versionados e o catálogo fornecem o contrato sem duplicar rotas.

### Exemplos cURL (Bash)

Use uma conta de homologação. Obtenha o cookie e o CSRF de index.php, faça login conforme API.md (se houver 2FA, conclua o fluxo existente) e recupere o novo CSRF da tag meta em dashboard.php. Não publique cookies ou tokens nem os envie a terceiros. Os valores COOKIE_FILE e CSRF abaixo representam o arquivo de cookies e token da sua sessão local; BASE pode apontar para a pasta public do XAMPP.

```bash
BASE=http://localhost/SENSEGUARD/public
curl -b "$COOKIE_FILE" "$BASE/api.php?entity=imports-formats"
curl -b "$COOKIE_FILE" -H "X-CSRF-Token: $CSRF" \
  -F "arquivo=@leituras.csv" "$BASE/api.php?entity=imports-validate"
curl -b "$COOKIE_FILE" -H "X-CSRF-Token: $CSRF" \
  -F "arquivo=@leituras.xlsx" "$BASE/api.php?entity=imports"
curl -b "$COOKIE_FILE" "$BASE/api.php?entity=imports&id=123"
```

### Dicionário e formato

Um lote contém somente leituras. Primeira linha exatamente sensorId,value,readAt, nesta ordem; XLSX deve ter uma única planilha e colunas A:C. Não envie id_corporacao, id_usuario, tipo, máquina, origem ou outros campos: o servidor deriva esses dados.

| Campo | Obrigatório | Regra |
|---|---|---|
| sensorId | Sim | ID inteiro positivo até 4294967295, existente na organização atual |
| value | Sim | Decimal finito entre -1000000000 e 1000000000, até 4 casas, sem milhares nem expoentes |
| readAt | Sim | AAAA-MM-DD HH:MM:SS ou AAAA-MM-DDTHH:MM:SS; horário local configurado, até 300 s adiantado |

O valor fora dos limites do sensor é uma leitura válida e gera status alerta (não é erro de importação). CSV aceita UTF-8 com/sem BOM, separador vírgula ou ponto e vírgula, aspas duplas; use ponto decimal ou vírgula em campo delimitado corretamente. Linhas vazias são ignoradas; campos não podem ser multilinha. XLSX aceita texto, números e datas seriais Excel 1900/1904 na coluna readAt; o dia fictício 29/02/1900 não é aceito. Use datas ISO como texto para evitar conversões locais. Fórmulas, células mescladas, macros, arquivos criptografados e vínculos externos são recusados. Exemplo:

```csv
sensorId,value,readAt
1,35.2500,2024-01-02 10:00:00
1,37.1000,2024-01-02 10:01:00
```

O ID 1 deve existir na organização de teste e não possuir essas leituras. Caso contrário, gere um lote usando sensores reais de homologação no gerador.

### Persistência, contagens e respostas

Estratégia atômica: qualquer linha inválida ou duplicada rejeita o lote inteiro. A chave de negócio de duplicidade é (organização, sensor, data_hora), mesmo que os valores sejam diferentes. Inclui registros anulados, pois são parte da trilha histórica. A API serializa importações que compartilham sensores com SELECT FOR UPDATE e revalida no momento da importação. Pré-validação não garante reserva dos horários. Não existe restrição global única sobre dados: a ingestão de dispositivos mantém o contrato anterior; se outros produtores inserirem os mesmos horários posteriormente, a API não elimina essas medições. Em testes, pause produtores externos que não respeitam locks e regras do SenseGuard.

Lotes rejeitados com cabeçalho/arquivo válido geram metadados, sem leituras. Falhas estruturais e uploads inválidos não geram lote. Uma falha SQL causa rollback dos metadados e das medições; o tratamento central devolve erro. Uma desconexão durante COMMIT pode deixar resultado incerto: verifique histórico e lotes antes de repetir. Arquivos não são armazenados, nem seus nomes; id_importacao é string. Auditoria registra apenas contagens e status, usando a política best effort existente. A leitura mais recente válida controla o estado do sensor; histórico antigo não deve sobrescrever leitura mais nova.

```json
{
  "success": false,
  "status": "rejeitado",
  "importacao_id": "123",
  "formato": "csv",
  "total_registros": 3,
  "registros_validos": 1,
  "registros_importados": 0,
  "registros_rejeitados": 1,
  "registros_duplicados": 1,
  "registros_validos_nao_importados": 1,
  "erros": [
    {"linha": 3, "campo": "value", "codigo": "INVALID_VALUE", "mensagem": "Valor decimal com até quatro casas, sem separador de milhares."},
    {"linha": 4, "campo": "readAt", "codigo": "DUPLICATE", "mensagem": "Já existe leitura nesse horário para o sensor."}
  ],
  "erros_truncados": false
}
```

total = válidos + rejeitados + duplicados; válidos = importados + válidos não importados. Limite de 100 erros detalhados; contagens completas. Pré-validação retorna status validado/invalido e importacao_id null. GET de lote inclui criado_em e id_usuario. Erros de arquivo/requisição seguem o contrato central success/error/field.

| HTTP | Significado |
|---|---|
| 200 | Consulta ou pré-validação válida |
| 201 | Lote totalmente importado |
| 400 | Requisição/ID/upload ausente ou inválido |
| 401 | Sem sessão autenticada |
| 403 | Perfil ou CSRF inválido |
| 404 | Lote inexistente ou de outra organização |
| 405 | Método incompatível |
| 409 | Conflito de integridade detectado pelo banco |
| 413 | Limite de arquivo ou registros |
| 415 | Formato/conteúdo incompatível ou XLSX indisponível |
| 422 | Lote rejeitado, cabeçalho inválido ou arquivo corrompido |
| 500 | Falha inesperada/infraestrutura |

## Segurança e LGPD

- Upload PHP real validado com is_uploaded_file, extensão, MIME real (fileinfo), estrutura e limites. Nenhum caminho do cliente é aberto; não movemos os arquivos de upload, que são removidos pelo PHP ao término da requisição.
- Parsers aceitam somente os três campos previstos. SQL usa prepared statements e escopo por organização; vínculos são derivados do sensor. O identificador de lote não é fornecido pelo cliente. Não foi criada FK dados.id_importacao porque o esquema já admite histórico legado e geradores diretos sem lote; a API mantém o vínculo por transação.
- XLSX não é extraído em disco; recusa partes excessivas, caminhos suspeitos, macros, conexões externas e XML com DTD/entidades; DOM usa LIBXML_NONET sem resolução de entidades. Não executa fórmulas. Limites reduzem riscos de ZIP bomb, não substituem isolamento do processo e limites de memória.
- CSV de entrada aceita apenas números, IDs e datas; exportação contém somente campos tipados, sem textos do usuário nem fórmulas. XLSX gerado escreve células como texto. Não há exportação de erros ou dados pessoais.
- Logs/respostas não incluem bytes enviados, credenciais, stack traces, IDs de terceiros ou nomes de arquivos; o log de auditoria existente inclui autor e IP, sujeito a política de retenção e acesso administrativo. A tabela importacao contém contagens, erros genéricos, autor e organização.
- Em produção use HTTPS, usuário de banco de privilégio mínimo, raiz pública public/, limites de PHP/proxy, monitoramento de abuso e políticas de retenção. Não há antivírus ou rate limiter específico para upload nesta versão.

## Gerador

O gerador preserva a prévia e gravação direta anteriores. A nova exportação opera sobre ReadingPlan validado, usa a mesma organização e sensores, e permite destino, seed, intervalo, quantidade e cenário (valid, duplicate, missing, invalid, mixed). Para até 5000 registros selecione sensores/quantidade suficientes. A seed reproduz valores com o mesmo horário e parâmetros; o binário XLSX pode variar em metadados. Não exporta credenciais. A gravação direta antiga não cria lote da API; para testar rastreabilidade, apenas exporte e envie pela API. Não grave diretamente e importe o mesmo lote.

## Testes e troubleshooting

- PHP: php tests/run.php; lint: find src public bin tests -name '*.php' -print0 | xargs -0 -n1 php -l.
- JS: npm test; lint: npm install e npm run lint.
- Python: python -m unittest discover -s tests -v no diretório do gerador.
- PHPStan/CS Fixer: composer install, composer analyse, composer cs.
- E2E: workflow .github/workflows/importacao.yml provisiona MariaDB descartável senseguard_import_ci, PHP com extensões, gerador, servidor HTTP local e executa tests/integration/import_http.py. O script cria contas e organizações de teste; use exclusivamente um banco descartável. Não execute em produção. Para execução manual, reproduza os passos do workflow e defina SG_IMPORT_TEST_PASSWORD, opcionalmente SG_IMPORT_TEST_PORT, SG_IMPORT_TEST_USER e SG_IMPORT_TEST_URL (loopback).
- 415 para XLSX: confira zip/dom e fileinfo. 413: confira limites do PHP e da aplicação. 422: verifique cabeçalho, formatação, datas e se os sensores pertencem à sua organização. 403: atualize token CSRF e confira perfil. 500 em banco anterior: confira migração 012.
- Os testes são código versionado; resultados devem ser consultados na execução real de CI. Não há evidência automática de aprovação só por existir o workflow.

## Limitações e próximos passos

Sem importação em massa de usuários/ordens, desfazimento de lotes, filtros/listagem de lotes, suporte a XLSX com várias abas ou arquivos além dos limites. A deduplicação é da API; não foi imposta unicidade global que alteraria o protocolo de dispositivos. Teste carga e memória em homologação antes de aumentar os limites. Pode-se adicionar políticas de retenção, e avaliar reversão auditada e idempotência global futuramente.
