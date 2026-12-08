# Importação de cadastros e pendências

## Fluxo de trabalho

Admin e supervisor acessam Importação e pendências no painel. Selecione Máquinas, Sensores ou Leituras históricas, baixe o modelo CSV, selecione CSV/XLSX, valide, confira erros e pendências e confirme. A validação não grava dados; a confirmação revalida. O lote é atômico: dados inválidos/duplicados impedem gravação, mas campos complementares ausentes não. A tela exibe informações faltantes, contador no menu e barra superior, filtros nas telas de máquinas/sensores e a ação Completar cadastro que abre o formulário existente. Avisos são calculados a cada consulta, inclusive para cadastros manuais, e desaparecem quando o campo é preenchido. Não são alarmes operacionais nem mensagens SMS/e-mail. Não há nova migração: a tabela importacao da 012 registra resultados, IDs criados e autor, sem arquivo original.

## Contrato e campos

Uma planilha por entidade; cabeçalhos da API ou rótulos em português (sem distinção de maiúsculas, acentos conforme rótulo). Ordem livre, colunas opcionais podem ser omitidas; não aceite colunas desconhecidas, duplicadas, IDs de organização ou campos de auditoria. CSV UTF-8 com ou sem BOM, separador ; ou vírgula, aspas para delimitadores no conteúdo. XLSX com uma aba, datas AAAA-MM-DD ou células de data sem hora. Números de série com zeros à esquerda devem ser texto no Excel.

| Máquinas | Rótulo | Regra |
|---|---|---|
| name | Nome | Obrigatório, até 100 caracteres |
| serialNumber | Número de série | Até 50; único na organização, pendência |
| model | Modelo | Até 100, pendência |
| manufacturer | Fabricante | Até 100, pendência |
| location | Localização | Até 100, pendência |
| department | Departamento | Até 100, pendência |
| status | Status | operando, alerta, critico, manutencao, inativo. Sem valor: inativo por cautela; confirme no cadastro |
| installDate | Data de instalação | Data ISO, pendência |
| lastMaintenance | Última manutenção | Data ISO, pendência se desconhecida |
| nextMaintenance | Próxima manutenção | Data ISO, pendência |

Datas preenchidas devem estar em ordem cronológica. Ausências são NULL, não datas fictícias. Se nunca houve manutenção, a ausência continua como informação a confirmar. O indicador cadastral não altera status operacional nem cria OS.

| Sensores | Rótulo | Regra |
|---|---|---|
| name | Nome | Obrigatório, até 50 |
| type | Tipo | Obrigatório: temperatura, vibracao, pressao, corrente, umidade, rpm |
| minThreshold | Limite mínimo | Obrigatório; decimal até 4 casas, entre -1e9 e 1e9 |
| maxThreshold | Limite máximo | Obrigatório; maior ou igual ao mínimo |
| unit | Unidade | Até 20, pendência |
| location | Localização | Até 100, pendência |
| machineId | ID da máquina | Opcional, existente na organização |
| machineSerial | Número de série da máquina | Alternativa ao ID; não informe os dois |

Não inventamos tipo ou limites físicos: são essenciais para os alertas. Sensores importados começam offline, valor inicial técnico 0, última leitura NULL, sem gravação em dados. Quando a máquina não é informada, o sensor fica sem vínculo e aparece como pendente; se informado e não encontrado na organização, a linha é inválida. Importe máquinas antes de sensores.

## API

GET api.php?entity=imports-formats&tipo=machines (ou sensors/readings) devolve formatos, colunas, obrigatórios, rótulos e limites.
POST api.php?entity=imports-validate&tipo=machines valida multipart/form-data, campo arquivo.
POST api.php?entity=imports&tipo=sensors importa. GET api.php?entity=imports&id=123 consulta resultado. Ausência de tipo preserva leituras.
Exemplo Bash com cookie e CSRF obtidos conforme API_IMPORTACAO.md:

```bash
curl -b "$COOKIE_FILE" -H "X-CSRF-Token: $CSRF" -F "arquivo=@maquinas.csv" "$BASE/api.php?entity=imports-validate&tipo=machines"
curl -b "$COOKIE_FILE" -H "X-CSRF-Token: $CSRF" -F "arquivo=@maquinas.csv" "$BASE/api.php?entity=imports&tipo=machines"
curl -b "$COOKIE_FILE" -H "X-CSRF-Token: $CSRF" -F "arquivo=@sensores.xlsx" "$BASE/api.php?entity=imports&tipo=sensors"
```

Resultado inclui entidade, registros_com_pendencias, pendencias (linha e campos), pendencias_truncadas e cadastros (linha e ID criado). Status concluido_com_pendencias ainda é HTTP 201 e success true; erros impeditivos geram 422 e zero cadastros. Até 100 avisos detalhados, contagem completa. GET machines/sensors e snapshots all/monitoring incluem missingFields (rótulos atualmente ausentes).

## Duplicidade e segurança

Criação apenas. Máquina: série repetida ou mesmo nome quando uma das séries está ausente; nomes iguais com séries distintas são permitidos. Sensor: nome repetido na mesma máquina, ou coincidência envolvendo sensor sem vínculo; nomes iguais em máquinas distintas são permitidos. Collation utf8mb4_unicode_ci, locks por organização serializam importações. CRUD manual mantém regras anteriores. Campos vazios não apagam dados existentes. Reutiliza sessão, RBAC, CSRF, MIME, limite de upload, parser XLSX restrito, prepared statements e transações. Textos cadastrais com prefixo de fórmula (=,+,@,-) são rejeitados. Auditoria guarda contagens, tipo e ID do lote; o resultado registra relação linha/ID. Sem nova dependência além das introduzidas para leituras. Sem edição em massa, sem notificação externa e sem importação de usuários/OS.

Use exemplos em exemplos/ ou gere CSV/XLSX pelo gerador. Execute php tests/run.php, npm test e python -m unittest discover -s tests -v. O workflow importacao.yml testa fluxo HTTP em MariaDB descartável. Consulte o resultado real em Actions.
