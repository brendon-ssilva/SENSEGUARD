# Nomenclaturas naturais para dados sintéticos

O catálogo app/text_catalog.py combina nomes e sobrenomes brasileiros, nomes empresariais sintéticos, modelos e fabricantes ilustrativos, localizações industriais, identificação curta de equipamentos e sensores e 48 pares de títulos/descrições de OS (16 por tipo). Não importa cadastros reais; coincidências com nomes reais são possíveis.

Exemplos: Ana Ribeiro; Bruno Almeida; Vale Norte Componentes; Compressor CP-4821; Temperatura TMP-18421; Casa de compressores; Inspeção de fixações; Análise de vibração; Correção de aquecimento.

Mantidos: CNPJs deliberadamente inválidos, e-mails @example.test com sufixo de lote para unicidade, séries completas, códigos OS, enumerações, limites, distribuição, datas, relacionamentos, validação e transações. Nomes de usuários e empresas não se repetem dentro de um lote, mas podem coincidir entre lotes. Tags curtos de máquinas/sensores podem coincidir em lotes diferentes; séries e IDs continuam sendo identificadores técnicos. Títulos de OS são únicos no lote, com complemento de equipamento apenas quando necessário. Descrições representam atividades a executar, não diagnósticos reais nem procedimentos técnicos validados; adequação ao equipamento deve ser verificada por humanos. Leituras, simulação e logs não geram novos nomes e foram preservados. Não renomeia registros anteriores.
