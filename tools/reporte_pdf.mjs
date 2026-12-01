// Genera el PDF de una ficha con Chrome headless (CDP), sin librerias externas.
// Uso: node tools/reporte_pdf.mjs <idmanzana> [rubro] [salida.pdf]
// Requiere LAMPP arriba y la misma BD que la API.
import { spawn } from "node:child_process";
import { writeFile } from "node:fs/promises";

const [id, rubro = "", salida = `/tmp/opencode/ficha-${id || "manzana"}.pdf`] = process.argv.slice(2);
if (!id) {
  console.error("Uso: node tools/reporte_pdf.mjs <idmanzana> [rubro] [salida.pdf]");
  process.exit(2);
}

const PORT = 9351;
const PROFILE = `/tmp/opencode/cdp-pdf-${process.pid}`;
const chrome = spawn("google-chrome", [
  "--headless=new", "--no-sandbox", "--disable-dev-shm-usage",
  "--use-angle=swiftshader", "--enable-unsafe-swiftshader",
  "--window-size=1280,900", "--hide-scrollbars", "--no-first-run",
  "--disable-extensions", `--user-data-dir=${PROFILE}`,
  `--remote-debugging-port=${PORT}`, "about:blank",
], { stdio: "ignore" });
process.on("exit", () => { try { chrome.kill("SIGKILL"); } catch {} });

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let listo = false;
for (let i = 0; i < 60; i++) {
  try { if ((await fetch(`http://127.0.0.1:${PORT}/json/version`)).ok) { listo = true; break; } } catch {}
  await sleep(300);
}
if (!listo) { console.error("Chrome headless no respondio"); process.exit(1); }

const t = await (await fetch(`http://127.0.0.1:${PORT}/json/new?about%3Ablank`, { method: "PUT" })).json();
const ws = new WebSocket(t.webSocketDebuggerUrl);
await new Promise((res, rej) => { ws.onopen = res; ws.onerror = rej; });
let seq = 0;
const espera = new Map();
ws.onmessage = (e) => {
  const m = JSON.parse(e.data);
  if (m.id && espera.has(m.id)) {
    const { res, rej } = espera.get(m.id);
    espera.delete(m.id);
    m.error ? rej(new Error(JSON.stringify(m.error))) : res(m.result);
  }
};
const send = (method, params = {}) => {
  const n = ++seq;
  ws.send(JSON.stringify({ id: n, method, params }));
  return new Promise((res, rej) => espera.set(n, { res, rej }));
};
const ev = async (expression) => {
  const r = await send("Runtime.evaluate", { expression, returnByValue: true, awaitPromise: true });
  if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description || "eval error");
  return r.result.value;
};

await send("Runtime.enable");
await send("Page.enable");
const url = "http://localhost/GeoMetropolitano/ficha.html?idmanzana=" + encodeURIComponent(id)
  + (rubro ? "&rubro=" + encodeURIComponent(rubro) : "");
const nav = await send("Page.navigate", { url });
if (nav.errorText) throw new Error("navegacion fallida: " + nav.errorText);

let secciones = 0;
for (let i = 0; i < 50; i++) {
  secciones = await ev(`document.querySelectorAll('#fichaRoot .ficha-secc').length`);
  if (secciones >= 6) break;
  await sleep(250);
}
if (secciones < 6) {
  const error = await ev(`(document.querySelector('#fichaRoot .ficha-error')||{}).textContent || 'sin informe'`);
  throw new Error("el informe no renderizo: " + error);
}

// Relato interpretativo: 5 puntos criticos y ninguna cifra en el texto principal.
const lectura = JSON.parse(await ev(`(function(){
  var principal = [].slice.call(document.querySelectorAll('#fichaRoot .ficha-secc'))
    .filter(function(s){return !s.classList.contains('ficha-s-fuentes');})
    .map(function(s){return s.textContent;}).join(' ');
  return JSON.stringify({
    puntos: document.querySelectorAll('#fichaRoot .ficha-top-item').length,
    lead: document.querySelectorAll('#fichaRoot .ficha-lead').length,
    cifras: /(^|[^A-Za-z])(ioc|percentil|afinidad|descuento|bono|\\d+[.,]\\d+|\\d+\\/100)/i.test(principal)
  });
})()`));
if (lectura.puntos !== 5 || lectura.lead !== 1 || lectura.cifras) {
  throw new Error(`relato no interpretativo: ${JSON.stringify(lectura)}`);
}

// La tabla de procedencia tiene 5 columnas y antes se cortaba en A4.
const proc = JSON.parse(await ev(`(function(){
  var t = document.querySelector('#fichaRoot .ficha-proc');
  if (!t) return JSON.stringify({cols: 0, desborde: 999});
  return JSON.stringify({cols: t.querySelectorAll('thead th').length,
    desborde: t.scrollWidth - t.clientWidth});
})()`));
if (proc.cols !== 5 || proc.desborde > 2) {
  throw new Error(`procedencia descuadrada: ${proc.cols} columnas, desborde ${proc.desborde}px`);
}

const pdf = await send("Page.printToPDF", {
  printBackground: true,
  paperWidth: 8.27, paperHeight: 11.69,       // A4
  marginTop: 0.5, marginBottom: 0.5, marginLeft: 0.45, marginRight: 0.45,
  displayHeaderFooter: true,
  headerTemplate: '<div style="font-size:8px;width:100%;padding:0 8px;color:#6b7684">GeoMetropolitano · informe de oportunidad</div>',
  footerTemplate: '<div style="font-size:8px;width:100%;padding:0 8px;text-align:right;color:#6b7684">Página <span class="pageNumber"></span> / <span class="totalPages"></span></div>',
});
const buf = Buffer.from(pdf.data, "base64");
if (buf.subarray(0, 4).toString() !== "%PDF") throw new Error("Chrome no devolvio un PDF valido");
await writeFile(salida, buf);
console.log(`PDF OK: ${salida} · ${buf.length.toLocaleString("es-PE")} bytes · ${secciones} secciones · `
  + `5 puntos críticos · relato sin cifras · procedencia ${proc.cols} columnas sin desborde · ${url}`);
ws.close();
chrome.kill("SIGKILL");
