// Verificacion integral de la interfaz GeoMetropolitano (CDP)
// Uso: node tools/verify.mjs     -> 68 checks + capturas en /tmp/opencode/v-*.png
import { spawn } from "node:child_process";
import { writeFile } from "node:fs/promises";

const PORT = 9345;
const SHOT = (n) => `/tmp/opencode/v-${n}.png`;
const PROFILE = `/tmp/opencode/cdp-profile-${process.pid}`;

const chrome = spawn("google-chrome", [
  "--headless=new", "--no-sandbox", "--disable-dev-shm-usage",
  "--use-angle=swiftshader", "--enable-unsafe-swiftshader",
  "--window-size=1440,900", "--hide-scrollbars",
  "--no-first-run", "--disable-extensions",
  `--user-data-dir=${PROFILE}`,
  `--remote-debugging-port=${PORT}`, "about:blank",
], { stdio: "ignore" });
process.on("exit", () => { try { chrome.kill("SIGKILL"); } catch {} });

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
for (let i = 0; i < 60; i++) { try { if ((await fetch(`http://127.0.0.1:${PORT}/json/version`)).ok) break; } catch {} await sleep(300); }

const t = await (await fetch(`http://127.0.0.1:${PORT}/json/new?about%3Ablank`, { method: "PUT" })).json();
const ws = new WebSocket(t.webSocketDebuggerUrl);
await new Promise((r, j) => { ws.onopen = r; ws.onerror = j; });

let id = 0;
const pending = new Map();
const logs = [];
const exceptions = [];

ws.onmessage = (ev) => {
  const msg = JSON.parse(ev.data);
  if (msg.id && pending.has(msg.id)) {
    const { res, rej } = pending.get(msg.id);
    pending.delete(msg.id);
    msg.error ? rej(new Error(JSON.stringify(msg.error))) : res(msg.result);
    return;
  }
  if (msg.method === "Runtime.consoleAPICalled") {
    logs.push(`[${msg.params.type}] ` + (msg.params.args || []).map((a) => a.value ?? a.description ?? a.type).join(" "));
  }
  if (msg.method === "Runtime.exceptionThrown") {
    exceptions.push(msg.params.exceptionDetails.exception?.description || msg.params.exceptionDetails.text);
  }
};

const send = (method, params = {}) => {
  const mid = ++id;
  ws.send(JSON.stringify({ id: mid, method, params }));
  return new Promise((res, rej) => pending.set(mid, { res, rej }));
};

async function ev(expr) {
  const r = await send("Runtime.evaluate", { expression: expr, returnByValue: true, awaitPromise: true });
  if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description || "eval error");
  return r.result.value;
}

async function shot(name) {
  const r = await send("Page.captureScreenshot", { format: "png" });
  await writeFile(SHOT(name), Buffer.from(r.data, "base64"));
  console.log("captura:", SHOT(name));
}

async function clickEn(x, y) {
  await send("Input.dispatchMouseEvent", { type: "mouseMoved", x, y });
  await send("Input.dispatchMouseEvent", { type: "mousePressed", x, y, button: "left", clickCount: 1 });
  await send("Input.dispatchMouseEvent", { type: "mouseReleased", x, y, button: "left", clickCount: 1 });
}

await send("Runtime.enable");
await send("Page.enable");
await send("Page.addScriptToEvaluateOnNewDocument", { source: `
  window.__errores = [];
  window.addEventListener('load', function(){});
` });
const nav = await send("Page.navigate", { url: "http://localhost/GeoMetropolitano/" });
if (nav.errorText) throw new Error("navegacion fallida: " + nav.errorText);

const ok = [];
const fail = [];
const check = (nombre, cond, detalle) => (cond ? ok : fail).push(nombre + (detalle ? " -> " + detalle : ""));

try {
  // 1. Carga
  const estado = await (async () => {
    for (let i = 0; i < 90; i++) {
      const s = JSON.parse(await ev(`JSON.stringify({
        url: location.href,
        ready: document.readyState,
        tieneNodo: !!document.getElementById('mapStatus'),
        oculto: (document.getElementById('mapStatus')||{}).hidden,
        error: !!document.getElementById('mapStatus') && document.getElementById('mapStatus').classList.contains('error'),
        api: !!window.GeoMetropolitano,
        lista: !!(window.GeoMetropolitano && window.GeoMetropolitano.map.isStyleLoaded())
      })`));
      if (s.error) throw new Error("overlay en estado error");
      if (s.oculto && s.api && s.lista) return s;
      await sleep(400);
    }
    throw new Error("timeout de carga");
  })();
  check("mapa base cargado", true);
  await sleep(2500);
  await shot("1-inicial");

  const info0 = JSON.parse(await ev(`JSON.stringify({
    zoom: +GeoMetropolitano.map.getZoom().toFixed(2),
    pitch: +GeoMetropolitano.map.getPitch().toFixed(1),
    bounds: (function(){var b=GeoMetropolitano.map.getMaxBounds();return [b.getWest(),b.getSouth(),b.getEast(),b.getNorth()];})(),
    opciones: document.querySelectorAll('#distritoSelector option').length,
    capas: GeoMetropolitano.map.getStyle().layers.filter(l=>l.id.indexOf('distrito')===0||l.id==='edificios-3d').map(l=>l.id),
    vis3d: GeoMetropolitano.map.getLayer('edificios-3d') ? GeoMetropolitano.map.getLayoutProperty('edificios-3d','visibility') : null
  })`));
  check("43 distritos + placeholder", info0.opciones === 44, info0.opciones + " opciones");
  check("limites de Lima", JSON.stringify(info0.bounds) === "[-77.3,-12.55,-76.6,-11.5]", JSON.stringify(info0.bounds));
  check("capas de distritos", ["distritos-relleno","distritos-linea","distritos-seleccion"].every(c=>info0.capas.includes(c)), info0.capas.join(","));
  check("3D oculto al inicio", info0.vis3d === "none", info0.vis3d);
  check("vista plana al inicio", info0.pitch === 0 && info0.zoom === 11, `zoom=${info0.zoom} pitch=${info0.pitch}`);

  // 1c. G7: edificios 2D translucidos (dejan ver el coropleta de estratos)
  const est2d = JSON.parse(await ev(`JSON.stringify({
    hay: !!GeoMetropolitano.map.getLayer('building'),
    op: GeoMetropolitano.map.getLayer('building') ? GeoMetropolitano.map.getPaintProperty('building','fill-opacity') : null,
    color: GeoMetropolitano.map.getLayer('building') ? GeoMetropolitano.map.getPaintProperty('building','fill-color') : null,
    colorTop: GeoMetropolitano.map.getLayer('building-top') ? GeoMetropolitano.map.getPaintProperty('building-top','fill-color') : null,
    sombraVis: GeoMetropolitano.map.getLayer('edificios-sombra') ? GeoMetropolitano.map.getLayoutProperty('edificios-sombra','visibility') : null
  })`));
  const opMax = Array.isArray(est2d.op) && typeof est2d.op[est2d.op.length - 1] === "number"
    ? est2d.op[est2d.op.length - 1] : est2d.op;
  check("G7: edificios 2D translucidos",
    est2d.hay && typeof opMax === "number" && opMax > 0 && opMax <= 0.8 && typeof est2d.color === "string"
    && est2d.sombraVis === "none",
    `opacidad=${opMax} color=${est2d.color} sombra=${est2d.sombraVis}`);

  // 1b. F6: clic en el mapa -> PIP de distrito en cliente
  const puntoDz = await ev(`(function(){
    var mapa = GeoMetropolitano.map;
    var src = mapa.getSource('distritos-fc');
    if (!src) return 'SIN-FUENTE';
    var data = src._data || src.serialize();
    for (var i = 0; i < data.features.length; i++) {
      var g = data.features[i].geometry; if (!g) continue;
      var anillos = g.type === 'Polygon' ? [g.coordinates[0]] : g.coordinates.map(function(p){return p[0];});
      var anillo = anillos[0];
      var c = [0,0];
      for (var j = 0; j < anillo.length; j++) { c[0]+=anillo[j][0]; c[1]+=anillo[j][1]; }
      c[0]/=anillo.length; c[1]/=anillo.length;
      var p = mapa.project(c);
      if (p.x < 300 || p.x > 1140 || p.y < 140 || p.y > 780) continue;
      var hit = mapa.queryRenderedFeatures(p, {layers:['distritos-relleno']});
      if (hit.length) {
        window.__puntoDz = p;
        return 'ok:' + hit[0].properties.ubigeo;
      }
    }
    return 'SIN-PUNTO';
  })()`);
  if (puntoDz.startsWith("ok:")) {
    const esperado = puntoDz.slice(3);
    const q = JSON.parse(await ev(`JSON.stringify({x: Math.round(window.__puntoDz.x), y: Math.round(window.__puntoDz.y)})`));
    await clickEn(q.x, q.y);
    await sleep(2500);
    const trasClic = JSON.parse(await ev(`JSON.stringify({
      sel: GeoMetropolitano.getSeleccion(),
      select: document.getElementById('distritoSelector').value
    })`));
    check("F6: clic en mapa selecciona distrito (PIP)",
      trasClic.sel === esperado && trasClic.select === esperado,
      `esperado=${esperado} sel=${trasClic.sel}`);
    await shot("2b-clic-distrito");
  } else {
    check("F6: clic en mapa selecciona distrito (PIP)", false, puntoDz);
  }

  // 2. Seleccion de distrito
  const sel = await ev(`GeoMetropolitano.setDistrito('150122')`);
  await sleep(2800);
  await shot("2-distrito");
  const infoSel = JSON.parse(await ev(`JSON.stringify({
    res: ${JSON.stringify(sel)},
    ubigeo: GeoMetropolitano.getSeleccion(),
    select: document.getElementById('distritoSelector').value,
    filtro: JSON.stringify(GeoMetropolitano.map.getFilter('distritos-seleccion')),
    zoom: +GeoMetropolitano.map.getZoom().toFixed(2)
  })`));
  check("setDistrito(150122)", infoSel.res === true);
  check("selector sincronizado", infoSel.select === "150122" && infoSel.ubigeo === "150122");
  check("filtro de seleccion", JSON.stringify(infoSel.filtro).includes("150122"), infoSel.filtro);
  check("zoom a escala distrital", infoSel.zoom >= 13, "zoom=" + infoSel.zoom);

  // 2c. F5: el mapa arranca limpio (sin pintados analiticos)
  const f5 = JSON.parse(await ev(`JSON.stringify({
    relleno: GeoMetropolitano.map.getLayer('manzanas-relleno') ? +GeoMetropolitano.map.getPaintProperty('manzanas-relleno','fill-opacity') : null,
    borde: GeoMetropolitano.map.getLayer('manzanas-borde') ? +GeoMetropolitano.map.getPaintProperty('manzanas-borde','line-opacity') : null,
    visEmp: GeoMetropolitano.map.getLayer('empresas-punto') ? GeoMetropolitano.map.getLayoutProperty('empresas-punto','visibility') : null,
    visDist: GeoMetropolitano.map.getLayoutProperty('distritos-linea','visibility'),
    btnMz: document.querySelector('.layer-row[data-layer="manzanas"]').getAttribute('aria-pressed'),
    btnEmp: document.querySelector('.layer-row[data-layer="empresas"]').getAttribute('aria-pressed')
  })`));
  check("F5: manzanas sin pintar por defecto", f5.relleno === 0 && f5.borde === 0.25 && f5.btnMz === "false",
    `relleno=${f5.relleno} borde=${f5.borde} btn=${f5.btnMz}`);
  check("F5: locales ocultos y distritos visibles por defecto", f5.visEmp === "none" && f5.visDist === "visible" && f5.btnEmp === "false",
    `emp=${f5.visEmp} dist=${f5.visDist} btn=${f5.btnEmp}`);

  // 3. Rangos: propiedad numerica -> coropleta
  const antes = logs.length + exceptions.length;
  await ev(`(function(){
    var src = GeoMetropolitano.map.getSource('distritos-fc');
    var fc = JSON.parse(JSON.stringify(src._data));
    fc.features.forEach(function(f,i){ f.properties.valor = (i * 11) % 101; });
    src.setData(fc);
    return 'ok';
  })()`);
  await sleep(1800);
  await shot("3-rangos");
  const erroresRango = (logs.length + exceptions.length) - antes;
  check("coropleta sin errores de expresion", erroresRango === 0, erroresRango + " mensajes");

  // 4. 3D
  const antes3d = logs.length + exceptions.length;
  await ev(`GeoMetropolitano.toggle3D(true)`);
  await sleep(2800);
  await shot("4-3d");
  const info3d = JSON.parse(await ev(`JSON.stringify({
    threeD: GeoMetropolitano.is3D(),
    zoom: +GeoMetropolitano.map.getZoom().toFixed(2),
    pitch: +GeoMetropolitano.map.getPitch().toFixed(1),
    bearing: Math.round(GeoMetropolitano.map.getBearing()),
    vis3d: GeoMetropolitano.map.getLayoutProperty('edificios-3d','visibility'),
    vis2d: GeoMetropolitano.map.getLayoutProperty('building','visibility'),
    pressed: document.getElementById('btn-3d').getAttribute('aria-pressed')
  })`));
  const errores3d = (logs.length + exceptions.length) - antes3d;
  check("3D activado", info3d.threeD && info3d.pressed === "true");
  check("pitch inclinado", info3d.pitch >= 50, "pitch=" + info3d.pitch);
  check("extrusion visible", info3d.vis3d === "visible");
  check("edificios 2D ocultos en 3D", info3d.vis2d === "none");
  check("sin errores al activar 3D", errores3d === 0, errores3d + " mensajes");

  // 4c. G7: acabado 3D (gris neutro por altura, degradado y sombra al suelo)
  const est3d = JSON.parse(await ev(`JSON.stringify({
    grad: GeoMetropolitano.map.getLayer('edificios-3d') ? GeoMetropolitano.map.getPaintProperty('edificios-3d','fill-extrusion-vertical-gradient') : null,
    opa: GeoMetropolitano.map.getLayer('edificios-3d') ? GeoMetropolitano.map.getPaintProperty('edificios-3d','fill-extrusion-opacity') : null,
    color: GeoMetropolitano.map.getLayer('edificios-3d') ? GeoMetropolitano.map.getPaintProperty('edificios-3d','fill-extrusion-color') : null,
    luz: GeoMetropolitano.map.getLight ? GeoMetropolitano.map.getLight() : null,
    sombra: GeoMetropolitano.map.getLayer('edificios-sombra') ? {
      vis: GeoMetropolitano.map.getLayoutProperty('edificios-sombra','visibility'),
      op: GeoMetropolitano.map.getPaintProperty('edificios-sombra','fill-opacity'),
      color: GeoMetropolitano.map.getPaintProperty('edificios-sombra','fill-color')
    } : null
  })`));
  check("G7: 3D gris neutro con sombra suave",
    est3d.grad === true && est3d.opa === 1 && Array.isArray(est3d.color) && est3d.color.length >= 4
    && est3d.sombra && est3d.sombra.vis === "visible"
    && est3d.sombra.op > 0 && est3d.sombra.op <= 0.3
    && typeof est3d.luz?.intensity === "number" && est3d.luz.intensity <= 0.6,
    `color=${est3d.color ? JSON.stringify(est3d.color.slice(-2)) : "null"} sombra=${est3d.sombra && est3d.sombra.op} luz=${est3d.luz && est3d.luz.intensity}`);

  // 4b. G1: el check "Edificios" debe apagar tambien la extrusion 3D
  await ev(`GeoMetropolitano.setCapa('edificios', false)`);
  await sleep(500);
  const visOff = JSON.parse(await ev(`JSON.stringify({
    e3d: GeoMetropolitano.map.getLayoutProperty('edificios-3d','visibility'),
    e2d: GeoMetropolitano.map.getLayoutProperty('building','visibility')
  })`));
  check("G1: Edificios apaga 2D y extrusion 3D", visOff.e3d === "none" && visOff.e2d === "none",
    JSON.stringify(visOff));
  await ev(`GeoMetropolitano.setCapa('edificios', true)`);
  await sleep(500);
  const visOn = JSON.parse(await ev(`JSON.stringify({
    e3d: GeoMetropolitano.map.getLayoutProperty('edificios-3d','visibility'),
    e2d: GeoMetropolitano.map.getLayoutProperty('building','visibility')
  })`));
  check("G1: Edificios restaura 2D y extrusion 3D", visOn.e3d === "visible" && visOn.e2d === "none",
    JSON.stringify(visOn));

  // 5. Toggles de capas
  const etiquetasOn = JSON.parse(await ev(`(function(){
    var vis = GeoMetropolitano.map.getStyle().layers.filter(x=>x.type==='symbol'
      && (GeoMetropolitano.map.getLayoutProperty(x.id,'visibility')||'visible')==='visible')
      .map(x=>x.id);
    var f = GeoMetropolitano.map.queryRenderedFeatures(undefined, {layers: vis});
    var porCapa = {}; f.forEach(function(x){ porCapa[x.layer.id]=(porCapa[x.layer.id]||0)+1; });
    return JSON.stringify({n: f.length, porCapa: porCapa});
  })()`));
  await ev(`GeoMetropolitano.setCapa('etiquetas', false)`);
  await sleep(1500);
  await shot("5-sin-etiquetas");
  const etiquetasOff = JSON.parse(await ev(`(function(){
    var vis = GeoMetropolitano.map.getStyle().layers.filter(x=>x.type==='symbol'
      && (GeoMetropolitano.map.getLayoutProperty(x.id,'visibility')||'visible')==='visible')
      .map(x=>x.id);
    var f = vis.length ? GeoMetropolitano.map.queryRenderedFeatures(undefined, {layers: vis}) : [];
    return JSON.stringify({n: f.length});
  })()`));
  check("etiquetas renderizadas antes", etiquetasOn.n > 0, etiquetasOn.n + " (" + JSON.stringify(etiquetasOn.porCapa) + ")");
  check("etiquetas sin renderizar al ocultar", etiquetasOff.n === 0, etiquetasOff.n + " visibles de " + etiquetasOn.n);
  await ev(`GeoMetropolitano.setCapa('etiquetas', true)`);
  await ev(`GeoMetropolitano.setCapa('distritos', false)`);
  await sleep(500);
  const distOff = await ev(`GeoMetropolitano.map.getLayoutProperty('distritos-linea','visibility')`);
  check("toggle distritos", distOff === "none", distOff);
  await ev(`GeoMetropolitano.setCapa('distritos', true)`);

  // 6. Vuelta a 2D
  await ev(`GeoMetropolitano.toggle3D(false)`);
  await sleep(2200);
  await shot("6-2d");
  const info2d = JSON.parse(await ev(`JSON.stringify({
    threeD: GeoMetropolitano.is3D(),
    pitch: +GeoMetropolitano.map.getPitch().toFixed(1),
    vis2d: GeoMetropolitano.map.getLayoutProperty('building','visibility')
  })`));
  check("vuelta a vista plana", info2d.threeD === false && info2d.pitch === 0, JSON.stringify(info2d));
  check("edificios 2D restaurados", info2d.vis2d === "visible");

  // 7. Stub de viewport (futuras consultas por bbox)
  const vp = await ev(`new Promise(function(res){
      var off = GeoMetropolitano.onViewportChange(function(p){ off(); res(JSON.stringify(p)); });
      GeoMetropolitano.map.jumpTo({center:[-77.06,-12.05], zoom:13});
      setTimeout(function(){ res('SIN-EVENTO'); }, 4000);
    })`);
  const obj = JSON.parse(vp);
  check("evento de viewport (bbox)", Array.isArray(obj.bbox) && obj.bbox.length === 4, vp);

  // 8. Stub de consulta analitica (ahora consume la API propia)
  const cons = await ev(`new Promise(function(res){
      var off = GeoMetropolitano.onConsulta(function(p){ off(); res(JSON.stringify(p)); });
      GeoMetropolitano.setDistrito('150131');
      setTimeout(function(){ res('SIN-EVENTO'); }, 4000);
    })`);
  check("evento de consulta por ubigeo", JSON.parse(cons).ubigeo === "150131", cons.slice(0, 220));

  // 9. F6: capas de datos del distrito (manzanas por estrato + empresas)
  const totalBase = logs.length + exceptions.length;
  const f6 = JSON.parse(await ev(`JSON.stringify({
    capas: ['manzanas-relleno','manzanas-borde','empresas-punto'].filter(c=>!!GeoMetropolitano.map.getLayer(c)),
    mz: GeoMetropolitano.getManzanas() ? GeoMetropolitano.getManzanas().total : 0,
    em: GeoMetropolitano.getEmpresas() ? GeoMetropolitano.getEmpresas().total : 0,
    leyendaOculta: document.getElementById('panelDatos').hidden,
    cifraMz: document.getElementById('datosManzanas').textContent,
    cifraEm: document.getElementById('datosEmpresas').textContent,
    nombre: document.getElementById('datosNombre').textContent,
    swatches: document.querySelectorAll('#leyendaEstratos li').length,
    titulo: document.getElementById('leyendaTitulo').textContent,
    top: document.querySelectorAll('#topOportunidades .top-lista li').length,
    botones: document.querySelectorAll('.layer-row[data-layer="manzanas"],.layer-row[data-layer="empresas"]').length
  })`));
  await sleep(1500);
  await shot("7-datos-distrito");
  check("F6: capas de datos creadas", f6.capas.length === 3, f6.capas.join(","));
  check("F6: manzanas en el mapa", f6.mz > 0, "total=" + f6.mz);
  check("F6/G5: rubro Ninguno por defecto -> 0 locales", f6.em === 0 && f6.cifraEm === "0", "total=" + f6.em);
  check("F5: leyenda de oportunidad (5 tramos 0-100)",
    !f6.leyendaOculta && f6.cifraMz === String(f6.mz) && f6.cifraEm === String(f6.em)
    && f6.swatches === 5 && /Oportunidad/i.test(f6.titulo),
    `nombre=${f6.nombre} mz=${f6.cifraMz} swatches=${f6.swatches} titulo="${f6.titulo}"`);
  check("F5: panel Top oportunidades con 5 manzanas", f6.top === 5, f6.top + " filas");
  check("F6: botones de capa nuevos", f6.botones === 2, f6.botones + " botones");

  // 9a. F5: pintado de manzanas por ioc_base (color segun el GeoJSON)
  const f5c = JSON.parse(await ev(`(function(){
    const src = GeoMetropolitano.map.getSource('manzanas-fc');
    const d = src && src._data;
    const props = (d && d.features) || [];
    let conNum = 0, conIoc = 0, conAcc = 0, conSalud = 0, conRadio = 0;
    props.forEach(function(f){
      const v=f.properties.ioc_base; if(typeof v==='number') conNum++; if(v!=null) conIoc++;
      if (typeof f.properties.accesibilidad === 'number') conAcc++;
      if (typeof f.properties.n_salud === 'number') conSalud++;
      if (typeof f.properties.n_ancla_radio === 'number') conRadio++;
    });
    return JSON.stringify({
      color: GeoMetropolitano.map.getLayer('manzanas-relleno') ? GeoMetropolitano.map.getPaintProperty('manzanas-relleno','fill-color') : null,
      total: props.length, conNum: conNum, conIoc: conIoc, conAcc: conAcc, conSalud: conSalud, conRadio: conRadio,
      conf: (d && d.por_confianza) || null
    });
  })()`));
  check("F5: manzanas traen ioc_base numerico desde la API",
    f5c.total > 0 && f5c.conNum === f5c.total && !!f5c.conf,
    `total=${f5c.total} conIoc=${f5c.conIoc} conf=${JSON.stringify(f5c.conf)}`);
  check("4a: manzanas traen accesibilidad, anclas y radio",
    f5c.total > 0 && f5c.conAcc === f5c.total && f5c.conSalud === f5c.total && f5c.conRadio === f5c.total,
    `total=${f5c.total} acc=${f5c.conAcc} n_salud=${f5c.conSalud} radio=${f5c.conRadio}`);
  check("F5: relleno pintado por expresion ioc_base",
    Array.isArray(f5c.color) && f5c.color[0] === "case"
    && JSON.stringify(f5c.color).indexOf("ioc_base") !== -1,
    JSON.stringify(f5c.color).slice(0, 90));

  // 9b. G5: selector de rubro (7 opciones, "Ninguno" por defecto)
  const g5a = JSON.parse(await ev(`JSON.stringify({
    opciones: Array.from(document.querySelectorAll('#rubroSelector option')).map(function(o){return o.value;}),
    valor: document.getElementById('rubroSelector') ? document.getElementById('rubroSelector').value : null,
    rubro: GeoMetropolitano.getRubro(),
    em: GeoMetropolitano.getEmpresas() ? GeoMetropolitano.getEmpresas().total : null,
    criterio: GeoMetropolitano.getEmpresas() ? GeoMetropolitano.getEmpresas().criterio : null,
    capaEmp: GeoMetropolitano.map.getLayer('empresas-punto') ? GeoMetropolitano.map.queryRenderedFeatures({layers:['empresas-punto']}).length : -1
  })`));
  check("G5: selector con 7 rubros y valor Ninguno",
    g5a.opciones.length === 7 && g5a.valor === "ninguno" && g5a.rubro === "ninguno",
    JSON.stringify(g5a.opciones));
  check("G5: Ninguno -> 0 locales y 0 puntos en la fuente",
    g5a.em === 0 && g5a.criterio === "ninguno" && g5a.capaEmp === 0,
    `em=${g5a.em} criterio=${g5a.criterio} pts=${g5a.capaEmp}`);

  await ev(`GeoMetropolitano.setRubro('gastronomia')`);
  await sleep(3500);
  const g5b = JSON.parse(await ev(`JSON.stringify({
    rubro: GeoMetropolitano.getRubro(),
    selector: document.getElementById('rubroSelector') ? document.getElementById('rubroSelector').value : null,
    em: GeoMetropolitano.getEmpresas() ? GeoMetropolitano.getEmpresas().total : 0,
    criterio: GeoMetropolitano.getEmpresas() ? GeoMetropolitano.getEmpresas().criterio : null,
    cifra: document.getElementById('datosEmpresas').textContent,
    notas: document.getElementById('datosNotas').innerText,
    pts: -1,
    rubroProp: (GeoMetropolitano.getEmpresas().features || []).every(function(f){ return f.properties.rubro === 'gastronomia'; }),
    btnEmp: document.querySelector('.layer-row[data-layer="empresas"]').getAttribute('aria-pressed'),
    visEmp: GeoMetropolitano.map.getLayoutProperty('empresas-punto','visibility')
  })`));
  await shot("7b-rubro-gastronomia");
  check("G5: rubro gastronomia carga locales en el mapa",
    g5b.rubro === "gastronomia" && g5b.selector === "gastronomia" && g5b.em > 0 && g5b.cifra === String(g5b.em)
    && g5b.criterio === "poligono+100m" && g5b.rubroProp,
    `em=${g5b.em} cifra=${g5b.cifra} criterio=${g5b.criterio} pts=${g5b.pts}`);
  check("F5: elegir rubro enciende la capa de locales", g5b.btnEmp === "true" && g5b.visEmp === "visible",
    `btn=${g5b.btnEmp} vis=${g5b.visEmp}`);

  // 9c. F5: el rubro cambia el pintado a ioc_<rubro>
  const f5d = JSON.parse(await ev(`JSON.stringify({
    color: GeoMetropolitano.map.getLayer('manzanas-relleno') ? GeoMetropolitano.map.getPaintProperty('manzanas-relleno','fill-color') : null,
    titulo: document.getElementById('leyendaTitulo').textContent
  })`));
  check("F5: con rubro el color usa ioc_gastronomia",
    JSON.stringify(f5d.color).indexOf("ioc_gastronomia") !== -1 && /Gastronom/i.test(f5d.titulo),
    `titulo="${f5d.titulo}"`);
  check("G5: leyenda anota el rubro activo", /gastronom/i.test(g5b.notas),
    g5b.notas.replace(/\s+/g, " ").slice(0, 160));

  // 10. F6: clic en manzana -> popup
  const popMz = await ev(`(function(){
    var mz = GeoMetropolitano.getManzanas();
    if (!mz || !mz.features || !mz.features.length) return 'SIN-DATOS';
    var mapa = GeoMetropolitano.map;
    var mejor = null;
    for (var i = 0; i < mz.features.length; i++) {
      var g = mz.features[i].geometry; if (!g) continue;
      var anillo = g.type === 'Polygon' ? g.coordinates[0] : g.coordinates[0][0];
      if (!anillo || anillo.length < 2) continue;
      var c = [0,0];
      for (var j = 0; j < anillo.length; j++) { c[0]+=anillo[j][0]; c[1]+=anillo[j][1]; }
      c[0]/=anillo.length; c[1]/=anillo.length;
      var p = mapa.project(c);
      if (p.x > 260 && p.x < 1140 && p.y > 130 && p.y < 800) { mejor = p; break; }
    }
    if (!mejor) return 'SIN-PUNTO';
    window.__puntoMz = mejor;
    return 'ok';
  })()`);
  let idUsoMz = "";
  if (popMz === "ok") {
    const p = await ev(`JSON.stringify({x: Math.round(window.__puntoMz.x), y: Math.round(window.__puntoMz.y)})`);
    const { x, y } = JSON.parse(p);
    await clickEn(x, y);
    await sleep(700);
    const txt = await ev(`(function(){var el=document.querySelector('.maplibregl-popup');return el?el.innerText.slice(0,200):'SIN-POPUP';})()`);
    check("F6: clic en manzana abre popup", txt !== "SIN-POPUP" && /Manzana/.test(txt), txt.replace(/\n/g, " | "));
    await shot("8-popup-manzana");
    // 4a dimension: el popup muestra la accesibilidad (percentil de anclas) de la manzana
    const txtAcc = await ev(`(function(){var el=document.querySelector('.maplibregl-popup');return el?el.innerText.slice(0,700):'SIN-POPUP';})()`);
    check("4a: popup de manzana con accesibilidad 0-100",
      /accesibilidad/i.test(txtAcc) && /\/100/.test(txtAcc) && /densidad/i.test(txtAcc),
      txtAcc.replace(/\n/g, " | ").slice(0, 180));
    // F5 · capa de permisos: la manzana clicada trae su zonificacion vigente (OGIT)
    idUsoMz = ((/Manzana ([^\s]+)/.exec(txt) || [])[1]) || "";
    const usoApi = idUsoMz
      ? await fetch("http://localhost/GeoMetropolitano/api/?action=uso&idmanzana=" + encodeURIComponent(idUsoMz))
          .then((r) => r.json()).catch(() => null)
      : null;
    const txtUso = await ev(`(function(){var el=document.querySelector('.maplibregl-popup');return el?el.innerText.slice(0,900):'SIN-POPUP';})()`);
    check("F5: popup de manzana con zonificacion y permiso de comercio",
      usoApi?.ok === true && usoApi?.modo === "manzana" && usoApi?.manzana?.idmanzana === idUsoMz
        && (usoApi?.manzana?.uso == null
          || (/zonificacion/i.test(txtUso) && /comercio/i.test(txtUso)
            && /permitido/.test(txtUso))),
      `id=${idUsoMz} uso=${usoApi?.manzana?.uso} zona=${usoApi?.zona?.clase} `
        + `permiso=${usoApi?.permiso_comercio} popup=${/zonificacion/i.test(txtUso)}`);
    // G5/H1: el titulo del entorno usa el radio del rubro activo (600 m en gastronomia)
    await sleep(2500);
    const satTxt = await ev(`(function(){var el=document.getElementById('popSat');return el?el.innerText.replace(/\\s+/g,' ').trim().slice(0,300):'SIN-BLOQUE';})()`);
    const satApi = JSON.parse(await ev(`(function(){
      var el = document.getElementById('popSat');
      var mz = el && el.getAttribute('data-mz') ? el.getAttribute('data-mz').split('/') : null;
      if (!mz) return JSON.stringify({radio_m:null});
      return fetch('api/?action=saturacion&idmanzana=' + encodeURIComponent(mz[0]) +
                   '&secuencia=' + encodeURIComponent(mz[1]) + '&rubro=' + GeoMetropolitano.getRubro())
        .then(function(r){return r.json();})
        .then(function(j){return JSON.stringify({radio_m:j.radio_m, origen:j.radio_origen, entorno:j.entorno});})
        .catch(function(){return JSON.stringify({radio_m:null});});
    })()`));
    const satNum = /entorno de (\d+) m/i.exec(satTxt);
    check("H1: popup con el radio del rubro activo (600 m)",
      satNum !== null && Number(satNum[1]) === satApi.radio_m && satApi.radio_m === 600
      && satApi.origen === "rubro"
      && /poblaci/i.test(satTxt) && /competidores/i.test(satTxt)
      && /(Oportunidad (alta|media|baja)|Sin datos|no disponible)/i.test(satTxt),
      `popup=${satNum ? satNum[1] : "s/n"} api=${satApi.radio_m} origen=${satApi.origen} | ${satTxt.replace(/\n/g, " | ").slice(0, 140)}`);
    await shot("9-popup-manzana-radio-rubro");
    // H2 · la ficha del lugar se abre desde el propio popup y usa el mismo rubro
    const fBoton = await ev(`(function(){
      var b=document.querySelector('.pop-ficha-btn');
      return b?JSON.stringify({mz:b.getAttribute('data-mz'),rubro:b.getAttribute('data-rubro')}):'SIN-BOTON';
    })()`);
    const fBotonOk = fBoton !== "SIN-BOTON" && JSON.parse(fBoton).mz === idUsoMz;
    check("H2: popup ofrece abrir la ficha del lugar", fBotonOk, fBoton);
    if (fBotonOk) {
      await ev(`document.querySelector('.pop-ficha-btn').click()`);
      for (let i = 0; i < 30; i++) {
        const listo = await ev(`!!(window.GeoFicha && GeoFicha.ultima()
          && GeoFicha.ultima().idmanzana === ${JSON.stringify(idUsoMz)})`);
        if (listo) break;
        await sleep(200);
      }
      const f = JSON.parse(await ev(`JSON.stringify({
        hidden: document.getElementById('fichaLugar').hidden,
        titulo: document.getElementById('fichaTitulo').textContent,
        secciones: document.querySelectorAll('#fichaContenido .ficha-secc').length,
        puntos: document.querySelectorAll('#fichaContenido .ficha-top-item').length,
        lead: document.querySelectorAll('#fichaContenido .ficha-lead').length,
        lugar: document.querySelectorAll('#fichaContenido .ficha-lugar h4').length,
        cifras: (function(){
          var t = [].slice.call(document.querySelectorAll('#fichaContenido .ficha-secc'))
            .filter(function(s){return !s.classList.contains('ficha-s-fuentes');})
            .map(function(s){return s.textContent;}).join(' ');
          return /(ioc|percentil|afinidad|descuento|bono|\\d+[.,]\\d+|\\d+\\/100)/i.test(t);
        })(),
        botonPdf: !!document.getElementById('btnFichaImprimir'),
        enlace: document.getElementById('btnFichaCompleta').getAttribute('href'),
        rubro: window.GeoFicha.ultima() ? window.GeoFicha.ultima().rubro : null
      })`));
      check("H2: modal con informe de negocio (6 secciones y 5 criticos)",
        !f.hidden && f.secciones === 6 && f.puntos === 5 && f.lead === 1 && f.lugar === 1
        && !/Manzana/.test(f.titulo) && /·/.test(f.titulo),
        `secciones=${f.secciones} puntos=${f.puntos} titulo="${f.titulo}"`);
      check("H2: relato del modal sin indices ni decimales",
        f.cifras === false, `cifrasEnRelato=${f.cifras}`);
      check("H2: boton PDF y enlace a la ficha completa",
        f.botonPdf && /ficha\.html\?idmanzana=/.test(f.enlace || ""),
        `pdf=${f.botonPdf} enlace=${f.enlace}`);
      check("H2: la ficha usa el rubro activo del mapa",
        f.rubro === (await ev(`GeoMetropolitano.getRubro()`)),
        `ficha=${f.rubro} mapa=${await ev(`GeoMetropolitano.getRubro()`)}`);
      await shot("13-ficha-modal");
      await ev(`document.getElementById('btnFichaCerrar').click()`);
      check("H2: cierre del modal",
        (await ev(`document.getElementById('fichaLugar').hidden`)) === true);
    }
    await ev(`document.querySelector('.maplibregl-popup-close-button') && document.querySelector('.maplibregl-popup-close-button').click()`);
    await sleep(300);
  } else {
    check("F6: clic en manzana abre popup", false, popMz);
  }

  // 11. F6: clic en empresa -> popup con precision + badge en limite
  const popEm = await ev(`(function(){
    var em = GeoMetropolitano.getEmpresas();
    if (!em || !em.features || !em.features.length) return 'SIN-DATOS';
    var mapa = GeoMetropolitano.map;
    var mejor = null, cerca = null;
    for (var i = 0; i < em.features.length; i++) {
      var g = em.features[i].geometry; if (!g || g.type !== 'Point') continue;
      var p = mapa.project(g.coordinates);
      if (p.x > 300 && p.x < 1100 && p.y > 150 && p.y < 780) {
        var d = Math.hypot(p.x-720, p.y-450);
        if (!mejor || d < mejor.d) mejor = {p:p, d:d};
      }
    }
    if (!mejor) return 'SIN-PUNTO';
    window.__puntoEm = mejor.p;
    return 'ok';
  })()`);
  if (popEm === "ok") {
    const p = await ev(`JSON.stringify({x: Math.round(window.__puntoEm.x), y: Math.round(window.__puntoEm.y)})`);
    const { x, y } = JSON.parse(p);
    await clickEn(x, y);
    await sleep(700);
    const txt = await ev(`(function(){var el=document.querySelector('.maplibregl-popup');return el?el.innerText.slice(0,200):'SIN-POPUP';})()`);
    check("F6: clic en empresa abre popup con precision",
      txt !== "SIN-POPUP" && /(exacta|zona|distrito)/.test(txt), txt.replace(/\n/g, " | "));
    await shot("9-popup-empresa");
    await ev(`document.querySelector('.maplibregl-popup-close-button') && document.querySelector('.maplibregl-popup-close-button').click()`);
    await sleep(300);
  } else {
    check("F6: clic en empresa abre popup con precision", false, popEm);
  }

  // 11a. H1: el rubro de ambito mayor ensancha el entorno (financiero = 1200 m)
  await ev(`GeoMetropolitano.setRubro('financiero')`);
  await sleep(2500);
  const pFin = JSON.parse(await ev(`JSON.stringify(window.__puntoMz ? {x: Math.round(window.__puntoMz.x), y: Math.round(window.__puntoMz.y)} : null)`));
  if (!pFin) {
    check("H1: rubro financiero ensancha el entorno a 1200 m", false, "SIN-PUNTO");
  } else {
    await clickEn(pFin.x, pFin.y);
    await sleep(3000);
    const finTxt = await ev(`(function(){var el=document.getElementById('popSat');return el?el.innerText.replace(/\\s+/g,' ').trim().slice(0,300):'SIN-BLOQUE';})()`);
    const finNotas = await ev(`(function(){var el=document.getElementById('datosNotas');return el?el.innerText.replace(/\\s+/g,' ').trim():'';})()`);
    const finNum = /entorno de (\d+) m/i.exec(finTxt);
    check("H1: rubro financiero ensancha el entorno a 1200 m",
      finNum !== null && Number(finNum[1]) === 1200 && /radio del entorno 1200 m/i.test(finNotas),
      `popup=${finNum ? finNum[1] : "s/n"} notas=${finNotas.slice(0, 100)} | ${finTxt.slice(0, 100)}`);
    await shot("10-popup-radio-1200m");
    await ev(`document.querySelector('.maplibregl-popup-close-button') && document.querySelector('.maplibregl-popup-close-button').click()`);
    await sleep(300);
  }

  // 11b. G5: volver a Ninguno limpia la capa de locales
  await ev(`GeoMetropolitano.setRubro('ninguno')`);
  await sleep(2500);
  const g5c = JSON.parse(await ev(`JSON.stringify({
    rubro: GeoMetropolitano.getRubro(),
    em: GeoMetropolitano.getEmpresas() ? GeoMetropolitano.getEmpresas().total : -1,
    criterio: GeoMetropolitano.getEmpresas() ? GeoMetropolitano.getEmpresas().criterio : null,
    pts: GeoMetropolitano.map.getLayer('empresas-punto') ? GeoMetropolitano.map.queryRenderedFeatures({layers:['empresas-punto']}).length : -1,
    cifra: document.getElementById('datosEmpresas').textContent
  })`));
  check("G5: volver a Ninguno deja 0 locales",
    g5c.rubro === "ninguno" && g5c.em === 0 && g5c.pts === 0 && g5c.cifra === "0",
    JSON.stringify(g5c));

  // 11c. H1: sin rubro activo el entorno vuelve al radio por defecto (400 m)
  const pDef = JSON.parse(await ev(`JSON.stringify(window.__puntoMz ? {x: Math.round(window.__puntoMz.x), y: Math.round(window.__puntoMz.y)} : null)`));
  if (!pDef) {
    check("H1: sin rubro el popup vuelve a 400 m", false, "SIN-PUNTO");
  } else {
    await clickEn(pDef.x, pDef.y);
    await sleep(3000);
    const defTxt = await ev(`(function(){var el=document.getElementById('popSat');return el?el.innerText.replace(/\\s+/g,' ').trim().slice(0,300):'SIN-BLOQUE';})()`);
    const defNum = /entorno de (\d+) m/i.exec(defTxt);
    check("H1: sin rubro el popup vuelve a 400 m",
      defNum !== null && Number(defNum[1]) === 400,
      `popup=${defNum ? defNum[1] : "s/n"} | ${defTxt.slice(0, 120)}`);
    await shot("11-popup-radio-400m");
    await ev(`document.querySelector('.maplibregl-popup-close-button') && document.querySelector('.maplibregl-popup-close-button').click()`);
    await sleep(300);
  }

  // 12. F6: toggles de las capas nuevas
  await ev(`GeoMetropolitano.setCapa('empresas', false)`);
  await sleep(400);
  const visEmp = await ev(`GeoMetropolitano.map.getLayoutProperty('empresas-punto','visibility')`);
  check("F6: toggle empresas", visEmp === "none", visEmp);
  await ev(`GeoMetropolitano.setCapa('empresas', true)`);
  // 12. H2: apagar "Manzanas por estrato" apaga el color y deja el clic vivo
  await ev(`GeoMetropolitano.setCapa('manzanas', false)`);
  await sleep(500);
  const offMz = JSON.parse(await ev(`(function(){ return JSON.stringify({
    fill: GeoMetropolitano.map.getLayer('manzanas-relleno') ? GeoMetropolitano.map.getPaintProperty('manzanas-relleno','fill-opacity') : null,
    visFill: GeoMetropolitano.map.getLayer('manzanas-relleno') ? GeoMetropolitano.map.getLayoutProperty('manzanas-relleno','visibility') : null,
    line: GeoMetropolitano.map.getLayer('manzanas-borde') ? GeoMetropolitano.map.getPaintProperty('manzanas-borde','line-opacity') : null,
    visLine: GeoMetropolitano.map.getLayer('manzanas-borde') ? GeoMetropolitano.map.getLayoutProperty('manzanas-borde','visibility') : null
  }); })()`));
  check("H2: switch apagado -> relleno transparente y capas vivas",
    offMz.fill === 0 && offMz.visFill === "visible" && offMz.line === 0.25 && offMz.visLine === "visible",
    JSON.stringify(offMz));

  const pMzOff = JSON.parse(await ev(`JSON.stringify(window.__puntoMz ? {x: Math.round(window.__puntoMz.x), y: Math.round(window.__puntoMz.y)} : null)`));
  if (!pMzOff) {
    check("H2: el clic en la manzana sigue funcionando sin color", false, "SIN-PUNTO");
  } else {
    await clickEn(pMzOff.x, pMzOff.y);
    await sleep(900);
    const txtOff = await ev(`(function(){var el=document.querySelector('.maplibregl-popup');return el?el.innerText.slice(0,200):'SIN-POPUP';})()`);
    check("H2: el clic en la manzana sigue funcionando sin color",
      txtOff !== "SIN-POPUP" && /Manzana/.test(txtOff), txtOff.replace(/\n/g, " | ").slice(0, 140));
    await shot("12-manzanas-sin-color");
    await ev(`document.querySelector('.maplibregl-popup-close-button') && document.querySelector('.maplibregl-popup-close-button').click()`);
    await sleep(300);
  }

  await ev(`GeoMetropolitano.setCapa('manzanas', true)`);
  await sleep(400);
  const onMz = JSON.parse(await ev(`(function(){ return JSON.stringify({
    fill: GeoMetropolitano.map.getLayer('manzanas-relleno') ? GeoMetropolitano.map.getPaintProperty('manzanas-relleno','fill-opacity') : null,
    line: GeoMetropolitano.map.getLayer('manzanas-borde') ? GeoMetropolitano.map.getPaintProperty('manzanas-borde','line-opacity') : null
  }); })()`));
  check("H2: reencendido -> color y borde restaurados",
    onMz.fill > 0.5 && onMz.line === 1, JSON.stringify(onMz));

  const erroresF6 = (logs.length + exceptions.length) - totalBase;
  check("F6: sin errores de consola", erroresF6 === 0, erroresF6 + " mensajes");

  // 13. H2 · pagina autonoma de la ficha (la que se imprime / guarda como PDF)
  const idFichaUi = idUsoMz || "150131001000010";
  await send("Page.navigate", { url: "http://localhost/GeoMetropolitano/ficha.html?idmanzana="
    + encodeURIComponent(idFichaUi) + "&rubro=gastronomia" });
  await sleep(1200);
  for (let i = 0; i < 30; i++) {
    const n = await ev(`document.querySelectorAll('#fichaRoot .ficha-secc').length`);
    if (n >= 6) break;
    await sleep(200);
  }
  const fPag = JSON.parse(await ev(`JSON.stringify({
    titulo: document.title,
    secciones: document.querySelectorAll('#fichaRoot .ficha-secc').length,
    h1: (document.querySelector('#fichaRoot h1') || {}).textContent || '',
    puntos: document.querySelectorAll('#fichaRoot .ficha-top-item').length,
    lead: document.querySelectorAll('#fichaRoot .ficha-lead').length,
    lugar: document.querySelectorAll('#fichaRoot .ficha-lugar h4').length,
    cifras: (function(){
      var t = [].slice.call(document.querySelectorAll('#fichaRoot .ficha-secc'))
        .filter(function(s){return !s.classList.contains('ficha-s-fuentes');})
        .map(function(s){return s.textContent;}).join(' ');
      return /(ioc|percentil|afinidad|descuento|bono|\\d+[.,]\\d+|\\d+\\/100)/i.test(t);
    })(),
    boton: !!document.getElementById('btnFichaImprimir'),
    procCols: document.querySelectorAll('#fichaRoot .ficha-proc thead th').length,
    procDesborde: (function(){
      var t = document.querySelector('#fichaRoot .ficha-proc');
      return t ? t.scrollWidth - t.clientWidth : 999;
    })(),
    error: !!document.querySelector('#fichaRoot .ficha-error'),
    hoja: [].slice.call(document.styleSheets).some(function(s){return (s.href||'').indexOf('ficha.css')>=0;})
  })`));
  check("H2: ficha.html informe de negocio (6 secciones, 5 criticos, sin cifras)",
    fPag.secciones === 6 && fPag.puntos === 5 && fPag.lead === 1 && fPag.lugar === 1
    && fPag.cifras === false && !fPag.error
    && /·/.test(fPag.h1) && !/Manzana/.test(fPag.h1) && /GeoMetropolitano/.test(fPag.titulo),
    `secciones=${fPag.secciones} puntos=${fPag.puntos} cifras=${fPag.cifras} h1="${fPag.h1}"`);
  check("H2: ficha.html lista para imprimir / guardar PDF",
    fPag.boton && fPag.hoja, `boton=${fPag.boton} css=${fPag.hoja}`);
  check("H2: procedencia con 5 columnas y sin desbordar el papel",
    fPag.procCols === 5 && fPag.procDesborde <= 2,
    `columnas=${fPag.procCols} desborde=${fPag.procDesborde}px`);
  const reglasPrint = await ev(`(function(){var n=0;
    [].slice.call(document.styleSheets).forEach(function(s){
      try{ [].slice.call(s.cssRules).forEach(function(r){
        if(r.media && r.media.mediaText.indexOf('print')>=0) n++;
      }); }catch(e){}
    }); return n;})()`);
  check("H2: hoja de impresion A4 declarada", reglasPrint >= 1, reglasPrint + " reglas @media print");
  await shot("14-ficha-pdf");

  console.log("\n=== OK (" + ok.length + ") ===");
  ok.forEach((l) => console.log("  ✔ " + l));
  if (fail.length) {
    console.log("\n=== FALLOS (" + fail.length + ") ===");
    fail.forEach((l) => console.log("  ✘ " + l));
  }
  console.log("\nCONSOLE (" + logs.length + "):");
  logs.slice(0, 25).forEach((l) => console.log("  " + l));
  console.log("EXCEPCIONES (" + exceptions.length + "):");
  exceptions.slice(0, 15).forEach((l) => console.log("  " + l));
  if (fail.length || exceptions.length) process.exitCode = 1;
} catch (e) {
  console.log("FALLO GRAVE:", e.message);
  console.log("CONSOLE:"); logs.slice(0, 30).forEach((l) => console.log("  " + l));
  console.log("EXCEPCIONES:"); exceptions.slice(0, 20).forEach((l) => console.log("  " + l));
  process.exitCode = 1;
} finally {
  ws.close();
  chrome.kill("SIGKILL");
}
