#!/usr/bin/env node
// Lê o relatório json do Playwright e imprime o resumo, uma chave=valor por linha.
// Uso: node resumo-json.cjs <relatorio.json> [limite de teste lento, em segundos (padrão 60)]
// Chaves: testes, falhas (falhou e não passou), instaveis (passou só na repetição do próprio Playwright),
// maior (o teste mais longo, em segundos), maior_nome, lentos (quantos passaram do limite), arquivos
// (os arquivos .spec com falha ou instabilidade, separados por espaço, caminho como o Playwright os lista).
// Sai com 0 se leu; 1 se o arquivo não existe ou não é json.
const fs = require("fs");
const [arquivo, limite = "60"] = process.argv.slice(2);
let dados;
try {
  dados = JSON.parse(fs.readFileSync(arquivo, "utf8"));
} catch (e) {
  console.error("resumo-json: não li " + arquivo + ": " + e.message);
  process.exit(1);
}
let testes = 0, falhas = 0, instaveis = 0, lentos = 0, maior = 0, maiorNome = "-";
const arquivos = new Set();
function visita(suite, pai) {
  const arq = suite.file || pai;
  for (const spec of suite.specs || []) {
    for (const t of spec.tests || []) {
      if (t.status === "skipped") continue;
      testes++;
      const dur = (t.results || []).reduce((s, r) => s + (r.duration || 0), 0) / 1000;
      if (dur > maior) { maior = dur; maiorNome = (spec.title || "-").replace(/\s+/g, " "); }
      if (dur > Number(limite)) lentos++;
      if (t.status === "unexpected") { falhas++; arquivos.add(spec.file || arq); }
      else if (t.status === "flaky") { instaveis++; arquivos.add(spec.file || arq); }
    }
  }
  for (const s of suite.suites || []) visita(s, arq);
}
for (const s of dados.suites || []) visita(s, s.file);
console.log("testes=" + testes);
console.log("falhas=" + falhas);
console.log("instaveis=" + instaveis);
console.log("maior=" + maior.toFixed(1));
console.log("maior_nome=" + maiorNome);
console.log("lentos=" + lentos);
console.log("arquivos=" + [...arquivos].filter(Boolean).join(" "));
