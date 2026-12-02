import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const monitor = readFileSync(new URL("../../public/assets/js/views/machine-monitor.js", import.meta.url), "utf8");
const dom = readFileSync(new URL("../../public/assets/js/utils/dom.js", import.meta.url), "utf8");
// Extrai apenas as funções puras: os módulos completos dependem do navegador.
const h = dom.match(/export function h\([^]*?\n\}/)[0].replace("export ", "");
const chartSource = monitor.slice(monitor.indexOf("export function chartHtml"), monitor.indexOf("export function openMachineMonitor")).replace("export ", "");
const chart = new Function(h + "\n" + chartSource + "\nreturn chartHtml;")();
const sensor = { name: "Temperatura", unit: "°C", minThreshold: 10, maxThreshold: 20 };
const rows = [21, 20, 10, 9].map((value, i) => ({ value, at: "2026-12-02 01:0" + (4 - i) + ":00" }));

test("estado vazio", () => assert.match(chart([], sensor), /Nenhuma leitura/));
test("somente pontos fora dos limites inclusivos", () => assert.equal((chart(rows, sensor).match(/class="monitor-outlier"/g) || []).length, 2));
test("faixa cadastrada", () => assert.match(chart(rows, sensor), /monitor-band/));
test("escape de conteúdo", () => assert.doesNotMatch(chart([{ value: 12, at: "<script>alert(1)</script>" }], { ...sensor, name: "<img>" }), /<script>|<img>/));
