# Evidências dos testes da importação

Execução GitHub Actions [47995304617](https://github.com/brendon-ssilva/SENSEGUARD/actions/runs/47995304617), commit `84a7d9fbb039977041a050a7ef64964830974237` (08/12/2026): 72 testes PHP, 13 JS e 97 Python aprovados; lint de sintaxe PHP e E2E em MariaDB aprovados. O job de qualidade acusou 83 diagnósticos PHPStan (incluindo tipos novos), PHP CS Fixer não executou a análise por regra risky sem autorização, e ESLint apresentou 3 erros e 8 avisos em JS existente, não modificado. Este registro descreve a execução daquele commit; consulte Actions para o resultado da revisão posterior. Não houve execução de produção.

## Extensão de cadastros

Execução [47998829748](https://github.com/brendon-ssilva/SENSEGUARD/actions/runs/47998829748), commit `43151f9dae36f8cee3eee1cae748345fab31c92f`: job funcional completo aprovado, inclusive fluxo CSV/XLSX de máquinas e sensores, criação mínima, vínculo por série, isolamento, duplicidade e regularização. PHPStan apontou 62 diagnósticos, dois novos de PHPDoc em CatalogFields corrigidos na revisão seguinte; ESLint e PHP CS Fixer mantiveram as pendências anteriores. Consulte a execução do commit mais recente em Actions para a revalidação.
