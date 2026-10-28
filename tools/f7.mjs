// F7 - Auditoria final integral GeoMetropolitano
// Uso: node tools/f7.mjs      (sale con codigo != 0 si algo falla)
//
// Ordena las 5 verificaciones en un solo comando:
//   1. sintaxis de PHP y JS
//   2. recursos locales referenciados por index.html (sin 404)
//   3. auditoria de la base de datos (importar.php auditoria)
//   4. auditoria de la API (api-check.mjs)
//   5. auditoria de la interfaz (verify.mjs)

import { spawnSync } from "node:child_process";
import { readFile } from "node:fs/promises";

const PHP = "/opt/lampp/bin/php";
const RAIZ = new URL("..", import.meta.url).pathname.replace(/\/$/, "");

function correr(cmd, args, timeout = 600000) {
  const t0 = Date.now();
  const r = spawnSync(cmd, args, {
    cwd: RAIZ, encoding: "utf8", timeout,
    maxBuffer: 64 * 1024 * 1024,
  });
  return {
    code: r.status ?? 1,
    out: (r.stdout || "") + (r.stderr || ""),
    ms: Date.now() - t0,
  };
}

function extraer(txt, re) {
  const m = txt.match(re);
  return m ? Number(m[1]) : null;
}

const resultados = [];
function registrar(nombre, ok, detalle, salidaFallida = "") {
  resultados.push({ nombre, ok, detalle });
  console.log(`  ${ok ? "✔" : "✘"} ${nombre}${detalle ? " -> " + detalle : ""}`);
  if (!ok && salidaFallida) {
    const lineas = salidaFallida.trim().split("\n");
    const criticas = lineas.filter((l) => /^\s*(✘|FALLO GRAVE)/.test(l));
    (criticas.length ? criticas : lineas.slice(0, 20)).forEach((l) => console.log("      | " + l));
  }
}

console.log("=== F7: AUDITORIA FINAL ===");
console.log(`raiz: ${RAIZ}\n`);

/* 1 ---------------------------------------------------------------- sintaxis */
{
  const a = correr(PHP, ["-l", "api/index.php"]);
  const b = correr(PHP, ["-l", "tools/importar.php"]);
  const c = correr("node", ["--check", "js/app.js"]);
  const d = correr("node", ["--check", "js/config.js"]);
  const fallos = [a, b, c, d].filter((r) => r.code !== 0);
  registrar("1. sintaxis PHP + JS", fallos.length === 0,
    fallos.length ? fallos.length + " archivos con error" : "php -l x2 + node --check x2",
    fallos.map((f) => f.out).join("\n"));
}

/* 2 ------------------------------------------------------------ recursos */
try {
  const html = await readFile(`${RAIZ}/index.html`, "utf8");
  const cfg = await readFile(`${RAIZ}/js/config.js`, "utf8");
  const recursos = [];
  for (const m of html.matchAll(/(?:src|href)="([^"]+)"/g)) recursos.push(m[1]);
  for (const m of cfg.matchAll(/distritosGeoJSON:\s*"([^"]+)"/g)) recursos.push(m[1]);
  const locales = [...new Set(recursos)]
    .filter((u) => !/^(https?:|#|data:|mailto:)/.test(u))
    .map((u) => u.split("?")[0]);
  const rotos = [];
  for (const u of locales) {
    const r = await fetch(`http://localhost/GeoMetropolitano/${u}`).catch(() => null);
    if (!r || r.status !== 200) rotos.push(`${u} (${r ? r.status : "sin respuesta"})`);
  }
  registrar("2. recursos locales sin 404", rotos.length === 0,
    `${locales.length} recursos probados`, rotos.join("\n"));
} catch (e) {
  registrar("2. recursos locales sin 404", false, e.message);
}

/* 3 --------------------------------------------------------- base de datos */
{
  const r = correr(PHP, ["tools/importar.php", "auditoria"]);
  const limpia = /AUDITORIA 100% limpia/.test(r.out);
  const avisos = (r.out.match(/\[!\]/g) || []).length;
  registrar("3. auditoria de la BD (importar.php)", r.code === 0 && limpia,
    limpia ? `${avisos} avisos informativos` : "sin 100% limpio", r.out);
}

/* 4 ------------------------------------------------------------------ API */
{
  const r = correr("node", ["tools/api-check.mjs"], 120000);
  const totalOk = extraer(r.out, /=== API OK \((\d+)\)/);
  const totalFail = extraer(r.out, /=== API FALLOS \((\d+)\)/) ?? 0;
  registrar("4. auditoria de la API (api-check)", r.code === 0 && totalFail === 0,
    totalOk !== null ? `${totalOk} checks OK, ${totalFail} fallos` : "no corrio", r.out);
}

/* 5 ------------------------------------------------------------- interfaz */
{
  const r = correr("node", ["tools/verify.mjs"], 600000);
  const totalOk = extraer(r.out, /=== OK \((\d+)\)/);
  const totalFail = extraer(r.out, /=== FALLOS \((\d+)\)/);
  const grave = /FALLO GRAVE/.test(r.out);
  registrar("5. auditoria de la interfaz (verify)", r.code === 0 && !grave && (totalFail ?? 0) === 0,
    totalOk !== null ? `${totalOk} checks OK, ${totalFail ?? 0} fallos` : "no corrio", r.out);
}

/* ---------------------------------------------------------------- veredicto */
const pasados = resultados.filter((r) => r.ok).length;
console.log("\n=== RESULTADO: " + pasados + "/" + resultados.length + " ===");
if (pasados !== resultados.length) {
  console.log("F7 INCOMPLETO - revisa los puntos marcados con ✘");
  process.exitCode = 1;
} else {
  console.log("F7 COMPLETO - BD, API e interfaz verificadas de punta a punta.");
}
