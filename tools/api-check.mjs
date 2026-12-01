// Auditoria de la API propia (F7) - Uso: node tools/api-check.mjs
// Comprueba estados HTTP, forma de los JSON, coherencia con la BD y limites de Lima.

const BASE = "http://localhost/GeoMetropolitano/api/?action=";
const LIMA = { minLng: -77.4, maxLng: -76.5, minLat: -12.6, maxLat: -11.4 };

const ok = [];
const fail = [];
const check = (nombre, cond, detalle = "") => (cond ? ok : fail).push(nombre + (detalle ? " -> " + detalle : ""));

async function get(accion) {
  const t0 = Date.now();
  try {
    const r = await fetch(BASE + accion);
    const txt = await r.text();
    let json = null;
    try { json = JSON.parse(txt); } catch { /* no JSON */ }
    return {
      status: r.status, json, txt,
      ms: Date.now() - t0,
      bytes: Buffer.byteLength(txt),
      ctype: r.headers.get("content-type") || "",
      cors: r.headers.get("access-control-allow-origin") || "",
    };
  } catch (e) {
    return { status: 0, json: null, txt: String(e), ms: Date.now() - t0, bytes: 0, ctype: "", cors: "" };
  }
}

function enLima(c) {
  return Array.isArray(c) && c.length >= 2
    && c[0] >= LIMA.minLng && c[0] <= LIMA.maxLng
    && c[1] >= LIMA.minLat && c[1] <= LIMA.maxLat;
}

function todasLasCoords(geo, fn) {
  let dentro = true;
  (function walk(c) {
    if (typeof c[0] === "number") { if (!fn(c)) dentro = false; }
    else c.forEach(walk);
  })(geo.coordinates);
  return dentro;
}

// ---------------------------------------------------------------- salud
const salud = await get("salud");
// Motor de la BD: MariaDB usa el indice espacial en las consultas de punto;
// MySQL 8.0.46 no (possible_keys: NULL en cualquier predicado MBR, hasta el
// ejemplo del manual), asi que ahi el punto barre los 108.602 poligonos.
const esMaria = /mariadb/i.test(salud.json?.mysql || "");
const msPunto = esMaria ? 1500 : 3500;
check("salud responde 200 + JSON", salud.status === 200 && salud.json?.ok === true, `status=${salud.status}`);
check("salud con CORS y content-type", salud.cors === "*" && /application\/json/.test(salud.ctype), `${salud.ctype}`);
const c = salud.json?.conteos || {};
check("conteos de la BD",
  c.distrito === 43 && c.manzana === 92655 && c.via === 1375 && typeof c.empresa === "number" && c.empresa > 0,
  JSON.stringify(c));
check("conteos: ancla con 5.412 puntos de salud y anclas OSM por tipo",
  c.ancla_salud === 5412 && c.ancla_educacion > 0 && c.ancla_transporte > 0 && c.ancla_servicios > 0
    && c.ancla_ocio > 0 && c.ancla_deporte > 0 && c.ancla_turismo > 0
    && c.ancla === c.ancla_salud + c.ancla_educacion + c.ancla_transporte + c.ancla_servicios
                 + c.ancla_ocio + c.ancla_deporte + c.ancla_turismo,
  `salud=${c.ancla_salud} edu=${c.ancla_educacion} transp=${c.ancla_transporte} serv=${c.ancla_servicios} `
    + `ocio=${c.ancla_ocio} dep=${c.ancla_deporte} tur=${c.ancla_turismo} total=${c.ancla}`);
const rubrosSalud = salud.json?.rubros || {};
const sumaRubrosSalud = Object.values(rubrosSalud).reduce((a, b) => a + b, 0);
check("salud.rubros suma el total de empresa",
  Object.keys(rubrosSalud).length === 7 && sumaRubrosSalud === c.empresa,
  `${Object.keys(rubrosSalud).length} rubros suma=${sumaRubrosSalud} vs empresa=${c.empresa}`);
check("salud lista los 6 rubros + otros",
  ["gastronomia","salud","alimentos","cuidado","automotriz","financiero","otros"]
    .every((r) => typeof rubrosSalud[r] === "number" && rubrosSalud[r] > 0),
  JSON.stringify(rubrosSalud));
const pip = salud.json?.manzana_pip || {};
const sumaPip = Object.values(pip).reduce((a, b) => a + b, 0);
check("pip de manzanas suma el total", sumaPip === 92655 && pip.pip1 === 92170, JSON.stringify(pip));

// ---------------------------------------------------------------- ayuda
const ayuda = await get("ayuda");
check("ayuda lista los endpoints", ayuda.status === 200 && (ayuda.json?.endpoints || []).length >= 7,
  (ayuda.json?.endpoints || []).length + " endpoints");

// ---------------------------------------------------------------- distritos
const dis = await get("distritos");
const filas = dis.json?.distritos || [];
check("distritos: 43 filas", dis.status === 200 && filas.length === 43, `status=${dis.status} filas=${filas.length}`);
check("distritos: ubigeos de 6 digitos", filas.every((f) => /^\d{6}$/.test(f.ubigeo)));
check("distritos: centroides dentro de Lima", filas.every((f) => enLima([f.lon, f.lat])));
check("distritos: tipos numericos de verdad",
  filas.every((f) => typeof f.poblacion === "number" && typeof f.manzanas === "number" && typeof f.empresas === "number"));
const sumaMz = filas.reduce((a, f) => a + f.manzanas, 0);
const sumaEm = filas.reduce((a, f) => a + f.empresas, 0);
check("API -> BD: manzanas por distrito suman 92655", sumaMz === 92655, String(sumaMz));
check("API -> BD: empresas por distrito suman el conteo de salud",
  sumaEm === c.empresa, `suma=${sumaEm} salud=${c.empresa}`);
check("API -> BD: al menos 6 distritos con locales", filas.filter((f) => f.empresas > 0).length >= 6,
  filas.filter((f) => f.empresas > 0).length + " distritos");

const dg = await get("distritos_geojson");
check("distritos_geojson: 43 poligonos", dg.status === 200 && (dg.json?.features || []).length === 43,
  (dg.json?.features || []).length + " features");
check("distritos_geojson: geometrias en Lima",
  (dg.json?.features || []).every((f) => ["Polygon", "MultiPolygon"].includes(f.geometry?.type)
    && todasLasCoords(f.geometry, enLima)));

// ---------------------------------------------------------------- manzanas
const mz = await get("manzanas_geojson&ubigeo=150131");
const fmz = mz.json?.features || [];
check("manzanas San Isidro: 640", mz.status === 200 && mz.json?.total === 640 && fmz.length === 640, `total=${mz.json?.total}`);
check("manzanas: por_estrato cuadra con features",
  Object.values(mz.json?.por_estrato || {}).reduce((a, b) => a + b, 0) === fmz.length);
check("manzanas: todas pertenecen al ubigeo pedido", fmz.every((f) => f.properties.ubigeo === "150131"));
check("manzanas: propiedades y tipos",
  fmz.every((f) => typeof f.properties.idmanzana === "string"
    && typeof f.properties.estrato === "number"
    && typeof f.properties.n_pob === "number"
    && typeof f.properties.pip === "number"
    && f.geometry?.type === "Polygon"));
check("manzanas: coordenadas dentro de Lima", fmz.every((f) => todasLasCoords(f.geometry, enLima)));
check("manzanas: 4a dimension en propiedades (accesibilidad + anclas)",
  fmz.length > 0 && fmz.every((f) => typeof f.properties.accesibilidad === "number"
    && f.properties.accesibilidad >= 0 && f.properties.accesibilidad <= 100
    && typeof f.properties.acc === "number"
    && typeof f.properties.n_salud === "number" && f.properties.n_salud >= 0
    && typeof f.properties.n_ocio === "number" && f.properties.n_ocio >= 0
    && typeof f.properties.n_deporte === "number" && f.properties.n_deporte >= 0
    && typeof f.properties.n_turismo === "number" && f.properties.n_turismo >= 0
    && typeof f.properties.n_ancla_radio === "number"
    && f.properties.n_ancla_radio >= f.properties.n_salud),
  fmz.filter((f) => typeof f.properties.accesibilidad !== "number").length + " sin accesibilidad");
check("manzanas: 4c dimension en propiedades (demanda + alumnos en radio)",
  fmz.length > 0 && fmz.every((f) => typeof f.properties.demanda === "number"
    && f.properties.demanda >= 0 && f.properties.demanda <= 100
    && typeof f.properties.alumnos_radio === "number" && f.properties.alumnos_radio >= 0
    && typeof f.properties.docentes_radio === "number" && f.properties.docentes_radio >= 0
    && typeof f.properties.n_educ_radio === "number" && f.properties.n_educ_radio >= 0
    && typeof f.properties.dem === "number"),
  fmz.filter((f) => typeof f.properties.demanda !== "number").length + " sin demanda");
check("manzanas: respuesta rapida y ligera", mz.ms < 3000 && mz.bytes < 5_000_000, `${mz.ms}ms ${(mz.bytes / 1e6).toFixed(2)}MB`);

const mzReal = await get("manzanas_geojson&ubigeo=150131&real=1");
check("manzanas real=1 usa ubigeo_geom", mzReal.json?.criterio === "ubigeo_geom" && mzReal.json?.total > 0,
  `total=${mzReal.json?.total}`);

const mz5 = await get("manzanas_geojson&ubigeo=150131&estrato=5");
check("manzanas &estrato=5 filtra", mz5.json?.total > 0
  && (mz5.json?.features || []).every((f) => f.properties.estrato === 5), `total=${mz5.json?.total}`);

check("manzanas sin ubigeo -> 400", (await get("manzanas_geojson")).status === 400);
check("manzanas ubigeo corto -> 400", (await get("manzanas_geojson&ubigeo=123")).status === 400);
check("manzanas ubigeo inexistente -> 404", (await get("manzanas_geojson&ubigeo=999999")).status === 404);
check("manzanas &estrato invalido -> 400", (await get("manzanas_geojson&ubigeo=150131&estrato=9")).status === 400);

// distrito mas pesado de la BD (SJL = 150132, 14379 manzanas): el cuello de botella real del modulo IA
const sjl = await get("manzanas_geojson&ubigeo=150132");
check("SJL 150132: 200 y todas las manzanas", sjl.status === 200 && sjl.json?.total === 14379, `total=${sjl.json?.total}`);
check("SJL 150132: payload < 40 MB y < 15 s", sjl.bytes < 40_000_000 && sjl.ms < 15000,
  `${(sjl.bytes / 1e6).toFixed(1)}MB ${sjl.ms}ms`);

// ---------------------------------------------------------------- empresas / locales
const sisEsperado = (filas.find((f) => f.ubigeo === "150131") || {}).empresas || 0;
const em = await get("empresas_geojson&ubigeo=150131");
const fem = em.json?.features || [];
check("empresas San Isidro = valor del listado distritos",
  em.status === 200 && sisEsperado > 0 && em.json?.total === sisEsperado && fem.length === sisEsperado,
  `total=${em.json?.total} distrito=${sisEsperado}`);
check("empresas: Point dentro de Lima", fem.every((f) => f.geometry?.type === "Point" && enLima(f.geometry.coordinates)));
check("empresas: precision + en_limite + giro",
  fem.every((f) => ["exacta", "zona", "distrito"].includes(f.properties.precision_coord)
    && typeof f.properties.en_limite === "boolean"
    && typeof f.properties.giro === "string"
    && f.properties.giro_nombre !== undefined));
check("empresas: precision declarada cuadra con features",
  Object.values(em.json?.precision || {}).reduce((a, b) => a + b, 0) === fem.length,
  JSON.stringify(em.json?.precision));
check("empresas: al menos una en limite", fem.some((f) => f.properties.en_limite === true)
  && fem.some((f) => f.properties.en_limite === false));

const emReal = await get("empresas_geojson&ubigeo=150131&real=1");
check("empresas real=1 usa ubigeo_geom", emReal.json?.criterio === "ubigeo_geom");

const emGiro = await get("empresas_geojson&ubigeo=150131&giro=barberia");
check("empresas &giro=barberia filtra", emGiro.status === 200 && emGiro.json?.total > 0
  && (emGiro.json?.features || []).every((f) => f.properties.giro === "barberia"), `total=${emGiro.json?.total}`);
check("empresas giro inexistente -> 200 vacio", (await get("empresas_geojson&ubigeo=150131&giro=xyz")).json?.total === 0);
check("empresas ubigeo inexistente -> 404", (await get("empresas_geojson&ubigeo=999999")).status === 404);

// ---------------------------------------------------------------- rubros (G4/G5)
const RUBROS = ["gastronomia", "salud", "alimentos", "cuidado", "automotriz", "financiero", "otros"];
const cj = await get("empresas_geojson&ubigeo=150131&rubro=gastronomia");
const fcj = cj.json?.features || [];
check("empresas &rubro=gastronomia filtra",
  cj.status === 200 && cj.json?.total > 0 && fcj.length === cj.json?.total
  && fcj.every((f) => f.properties.rubro === "gastronomia"),
  `total=${cj.json?.total}`);
check("empresas &rubro: criterio poligono+100m y margen 100",
  cj.json?.criterio === "poligono+100m" && cj.json?.margen_m === 100,
  `criterio=${cj.json?.criterio} margen=${cj.json?.margen_m}`);
check("empresas sin rubro conserva criterio ubigeo (legacy)",
  em.json?.criterio === "ubigeo" && em.json?.rubro === undefined,
  `criterio=${em.json?.criterio} rubro=${JSON.stringify(em.json?.rubro)}`);
check("empresas rubro inexistente -> 400",
  (await get("empresas_geojson&ubigeo=150131&rubro=zzz")).status === 400);

let sumaRubrosSIS = 0;
let rubrosOk = true;
for (const r of RUBROS) {
  const j = (await get(`empresas_geojson&ubigeo=150131&rubro=${r}`)).json;
  if (!j || j.total === undefined || !(j.features || []).every((f) => f.properties.rubro === r)) rubrosOk = false;
  sumaRubrosSIS += j?.total || 0;
}
check("los 7 rubros devuelven solo su rubro", rubrosOk, RUBROS.join(","));
// poligono+100m no es lo mismo que ubigeo declarado: puede sumar vecinos del borde
// (SJL ~1.00, San Isidro ~1.24 por ser pequeno y rodeado de distritos densos)
check("suma de rubros coherente con total del distrito",
  sumaRubrosSIS >= Math.floor(em.json?.total * 0.9) && sumaRubrosSIS <= Math.ceil(em.json?.total * 1.5),
  `suma=${sumaRubrosSIS} ubigeo=${em.json?.total} ratio=${(sumaRubrosSIS / (em.json?.total || 1)).toFixed(2)}`);

// ---------------------------------------------------------------- saturacion de manzana (G4/H1)
const mzEjemplo = (fmz[0] || {}).properties || {};
const satM = await get(`saturacion&idmanzana=${encodeURIComponent(mzEjemplo.idmanzana || "")}&secuencia=${mzEjemplo.secuencia || 1}`);
const eM = satM.json?.entorno || {};
const rM = satM.json?.ratio || {};
check("saturacion &idmanzana: entorno de 400 m (defecto)",
  satM.status === 200 && satM.json?.ok === true && satM.json?.modo === "manzana"
  && satM.json?.radio_m === 400 && satM.json?.radio_origen === "defecto" && eM.manzanas > 0 && typeof eM.poblacion === "number",
  `manzanas=${eM.manzanas} pob=${eM.poblacion} ms=${satM.ms}`);
check("saturacion &idmanzana: ratio y oportunidad validos",
  typeof rM.locales_cada_1000 === "number" && typeof rM.media_lima_1000 === "number"
  && ["alta", "media", "baja"].includes(rM.oportunidad),
  JSON.stringify(rM));
const satR = await get(`saturacion&idmanzana=${encodeURIComponent(mzEjemplo.idmanzana || "")}&rubro=gastronomia`);
check("saturacion &idmanzana &rubro: base=rubro y locales_rubro",
  satR.status === 200 && satR.json?.ratio?.base === "rubro"
  && typeof satR.json?.competencia?.locales_rubro === "number"
  && satR.json?.ratio?.locales_cada_1000 <= rM.locales_cada_1000,
  JSON.stringify({ base: satR.json?.ratio?.base, rubro: satR.json?.competencia?.locales_rubro }));
check("saturacion manzana inexistente -> 404",
  (await get("saturacion&idmanzana=ZZZZZZ")).status === 404);
check("saturacion manzana responde rapido", satM.ms < 2000, `${satM.ms}ms`);

// ------------------------------------------------------- radio dinamico por rubro (H1)
// Tabla esperada: es la especificacion; si api/index.php cambia sin avisar, esto revienta.
const RADIOS_ESPERADOS = {
  gastronomia: 600, salud: 500, alimentos: 500, cuidado: 400,
  automotriz: 800, financiero: 1200, otros: 400,
};
const idEj = encodeURIComponent(mzEjemplo.idmanzana || "");
let radiosOk = true, monotonoOk = true, detalleRadios = [];
for (const [rubro, radio] of Object.entries(RADIOS_ESPERADOS)) {
  const s = await get(`saturacion&idmanzana=${idEj}&rubro=${rubro}`);
  const e = s.json?.entorno || {};
  if (s.json?.radio_m !== radio || s.json?.radio_origen !== "rubro" || s.json?.ratio?.base !== "rubro") radiosOk = false;
  // el radio no puede dar menos poblacion ni menos manzanas que el de 400 m
  if (!(e.manzanas >= eM.manzanas && e.poblacion >= eM.poblacion)) monotonoOk = false;
  detalleRadios.push(`${rubro}=${s.json?.radio_m}`);
}
check("radios por rubro = tabla de la especificacion", radiosOk, detalleRadios.join(" "));
check("radio mayor no reduce el entorno", monotonoOk,
  `base 400 m: ${eM.manzanas} mz / ${eM.poblacion} hab`);
check("saturacion &rubro: ninguno/invalido -> 400",
  (await get("saturacion&idmanzana=" + idEj + "&rubro=ninguno")).status === 400
  && (await get("saturacion&idmanzana=" + idEj + "&rubro=zzz")).status === 400);
const satFina = await get(`saturacion&idmanzana=${idEj}&rubro=financiero`);
check("radio maximo (1200 m) responde rapido", satFina.status === 200 && satFina.ms < 2000,
  `${satFina.json?.radio_m}m ${satFina.ms}ms`);
const ayudaTxt = (ayuda.json?.notas || []).join(" | ");
check("ayuda documenta los radios por rubro",
  Object.entries(RADIOS_ESPERADOS).every(([r, v]) => new RegExp(r + " " + v + " m").test(ayudaTxt))
  && new RegExp("sin rubro 400 m").test(ayudaTxt),
  ayudaTxt.slice(0, 160));
check("ayuda publica la tabla radios_m",
  Object.entries(RADIOS_ESPERADOS).every(([r, v]) => ayuda.json?.radios_m?.[r] === v)
  && ayuda.json?.radios_m?.defecto === 400,
  JSON.stringify(ayuda.json?.radios_m));

// ---------------------------------------------------------------- ficha del lugar (H2)
const idFicha = encodeURIComponent(mzEjemplo.idmanzana || "");
const fi = await get(`ficha&idmanzana=${idFicha}&rubro=gastronomia`);
const fObj = fi.json?.ficha || {};
const fRub = fObj.ioc?.por_rubro || {};
const RUBROS_FICHA_ESPERADOS = ["cuidado", "gastronomia", "alimentos", "salud", "financiero", "automotriz"];
check("ficha: payload completo (manzana + ioc + entorno + procedencia)",
  fi.status === 200 && fi.json?.ok === true && fi.json?.idmanzana === mzEjemplo.idmanzana
  && fi.json?.rubro === "gastronomia" && typeof fObj.distrito === "string"
  && typeof fObj.estrato === "number" && fObj.centro?.lat < 0
  && Object.keys(fRub).length === 6 && (fi.json?.procedencia || []).length >= 5
  && (fi.json?.metodo || []).length >= 5,
  `mz=${fi.json?.idmanzana} proc=${(fi.json?.procedencia || []).length} metodo=${(fi.json?.metodo || []).length} ms=${fi.ms}`);
check("ficha: los 6 rubros llevan afinidad, descuento, bono e ioc",
  RUBROS_FICHA_ESPERADOS.every((r) => fRub[r] && typeof fRub[r].afinidad === "number"
    && typeof fRub[r].competidores === "number" && typeof fRub[r].descuento === "number"
    && typeof fRub[r].bono === "number" && typeof fRub[r].ioc === "number"
    && fRub[r].descuento <= 0 && fRub[r].bono >= 0),
  RUBROS_FICHA_ESPERADOS.map((r) => `${r}=${fRub[r]?.ioc}`).join(" "));
check("ficha: el desglose reproduce los ioc_<rubro> de la BD (±0,02)",
  RUBROS_FICHA_ESPERADOS.every((r) => typeof mzEjemplo[`ioc_${r}`] === "number"
    && Math.abs(fRub[r]?.ioc - mzEjemplo[`ioc_${r}`]) <= 0.02)
  && Math.abs(fObj.ioc?.base - mzEjemplo.ioc_base) <= 0.02
  && Math.abs(fObj.ioc?.dem - mzEjemplo.dem) <= 0.02,
  RUBROS_FICHA_ESPERADOS.map((r) => `${r}:${fRub[r]?.ioc}/${mzEjemplo[`ioc_${r}`]}`).join(" "));
check("ficha: entorno del rubro y comparadores distrito/Lima",
  fi.json?.entorno?.radio_m === 600 && fi.json?.entorno?.modo === "manzana"
  && fi.json?.comparacion?.distrito?.manzanas > 0
  && fi.json?.comparacion?.lima?.manzanas === 92652
  && typeof fi.json?.comparacion?.distrito?.ioc_r === "number"
  && fi.json?.comparacion?.lima?.acc > 0,
  `radio=${fi.json?.entorno?.radio_m} dist=${fi.json?.comparacion?.distrito?.manzanas} lima=${fi.json?.comparacion?.lima?.manzanas}`);
const fiBase = await get(`ficha&idmanzana=${idFicha}`);
check("ficha: sin rubro usa el entorno de 400 m y no expone ioc_r",
  fiBase.status === 200 && fiBase.json?.rubro === null
  && fiBase.json?.entorno?.radio_m === 400
  && fiBase.json?.comparacion?.lima?.ioc_r === undefined,
  `rubro=${fiBase.json?.rubro} radio=${fiBase.json?.entorno?.radio_m}`);
// pip e ioc_base son campos derivados: el diccionario no les asigna fuente externa.
check("ficha: procedencia nombra demanda, zonificacion e indice",
  ["manzana_indicador.alumnos_radio", "manzana_indicador.uso_zona", "manzana_score.ioc_base"]
    .every((k) => (fi.json?.procedencia || []).some((p) => p.clave === k))
  && (fi.json?.procedencia || []).some((p) => p.clave === "manzana_indicador.alumnos_radio"
       && p.fuente === "minedu-escala")
  && (fi.json?.procedencia || []).some((p) => p.clave === "manzana_indicador.uso_zona"
       && p.fuente === "ogit-zonificacion-2026"),
  (fi.json?.procedencia || []).map((p) => p.clave + "=" + (p.fuente || "derivado")).join(" "));
check("ficha: parametros invalidos -> 400/404",
  (await get("ficha")).status === 400
  && (await get(`ficha&idmanzana=${idFicha}&rubro=zzz`)).status === 400
  && (await get("ficha&idmanzana=ZZZZZZ")).status === 404);
const rel = fi.json?.relato || {};
const relatoTexto = [rel.veredicto, rel.ubicacion, rel.recomendacion, rel.comparacion, rel.fuentes]
  .filter(Boolean).join(" ");
check("ficha: relato de negocio sin cifras ni formulas",
  typeof rel.titulo === "string" && rel.titulo.length > 3
  && typeof rel.veredicto === "string" && rel.veredicto.length > 30
  && Array.isArray(rel.senales) && rel.senales.length === 4
  && Array.isArray(rel.riesgos) && rel.riesgos.length >= 1
  && !/(ioc|percentil|afinidad|descuento|bono|\d+[.,]\d+|\d+\/100)/i.test(relatoTexto),
  `titulo="${rel.titulo || ""}" senales=${(rel.senales || []).length}`);
check("ficha: nombre del lugar y via de referencia",
  typeof fi.json?.lugar?.nombre === "string" && fi.json.lugar.nombre.length > 3
  && typeof fi.json?.vial?.nombre === "string" && fi.json.vial.nombre.length > 3
  && /^(a pocos pasos|a una cuadra|a dos cuadras|a varias cuadras|en el entorno cercano)$/
       .test(fi.json?.lugar?.distancia_txt || ""),
  `lugar="${fi.json?.lugar?.nombre || ""}" via="${fi.json?.vial?.nombre || ""}"`);
const criticos = fi.json?.puntos_criticos || [];
check("ficha: cinco puntos criticos con nombre, ubicacion y motivo",
  criticos.length === 5 && criticos.every((p, i) => p.puesto === i + 1
    && typeof p.nombre === "string" && p.nombre.length > 2
    && typeof p.ubicacion === "string" && p.ubicacion.length > 2
    && typeof p.porque === "string" && p.porque.length > 10
    && typeof p.etiqueta === "string" && p.etiqueta.length > 2),
  criticos.map((p) => p.orden + ":" + p.nombre).join(" | "));
const panelTop5 = [...fmz]
  .filter((f) => typeof f.properties.ioc_gastronomia === "number")
  .sort((a, b) => b.properties.ioc_gastronomia - a.properties.ioc_gastronomia
                  || String(a.properties.idmanzana).localeCompare(String(b.properties.idmanzana)))
  .slice(0, 5)
  .map((f) => f.properties.idmanzana);
check("ficha: los criticos son el Top 5 del panel del distrito",
  panelTop5.length === 5 && criticos.length === 5
  && panelTop5.every((id, i) => id === criticos[i]?.idmanzana),
  `panel=${panelTop5.join(",")} ficha=${criticos.map((p) => p.idmanzana).join(",")}`);
check("ficha responde rapido", fi.ms < 3000, `${fi.ms}ms`);

// ---------------------------------------------------------------- resumen / saturacion
const res = await get("resumen&ubigeo=150131");
check("resumen: distrito + manzanas + empresas",
  res.status === 200 && res.json?.distrito?.ubigeo === "150131"
  && res.json?.manzanas?.total === 640 && res.json?.empresas?.total === em.json?.total
  && res.json?.empresas?.total > 0,
  `mz=${res.json?.manzanas?.total} em=${res.json?.empresas?.total}`);
check("resumen: indicadores numericos",
  typeof res.json?.manzanas?.estrato_prom === "number"
  && typeof res.json?.manzanas?.pip_ok === "number"
  && Object.keys(res.json?.empresas?.por_giro || {}).length > 0);
check("resumen ubigeo inexistente -> 404", (await get("resumen&ubigeo=999999")).status === 404);

const sat = await get("saturacion&ubigeo=150131");
check("saturacion: 200 con densidades", sat.status === 200 && sat.json?.ok === true
  && typeof sat.json?.densidad?.pob_km2 === "number", JSON.stringify(sat.json?.densidad || {}));
check("saturacion ubigeo inexistente -> 404", (await get("saturacion&ubigeo=999999")).status === 404);

// ------------------------------------------------- fronteras distritales (400 m)
// Manzana que toca el borde Surco/Miraflores (pip=3): el entorno de 400 m debe
// incluir al distrito vecino. Si alguna consulta llega a filtrar por ubigeo,
// estos checks revientan (hoy 36 > 28 manzanas y 41 > 22 locales).
const satF = await get("saturacion&idmanzana=150140017000180");
check("saturacion manzana fronteriza responde 200",
  satF.status === 200 && satF.json?.ok === true && satF.json?.modo === "manzana"
  && satF.json?.manzana?.pip > 1,
  `pip=${satF.json?.manzana?.pip} manzana=${satF.json?.idmanzana}`);
check("saturacion publica la regla del centroide",
  /centroide/i.test(satF.json?.entorno?.regla || ""), satF.json?.entorno?.regla || "sin regla");
check("saturacion fronteriza rapida", satF.ms < 2000, `${satF.ms}ms`);
const satGF = await get("saturacion&idmanzana=150140017000180&rubro=gastronomia");
check("saturacion fronteriza con radio 600 responde 200",
  satGF.status === 200 && satGF.json?.radio_m === 600 && satGF.json?.entorno?.manzanas > satF.json?.entorno?.manzanas,
  `radio=${satGF.json?.radio_m} mz=${satGF.json?.entorno?.manzanas} vs ${satF.json?.entorno?.manzanas}`);

try {
  const { execFileSync } = await import("node:child_process");
  const SQL = [
    "SET @lng=(SELECT ST_X(ST_Centroid(geom)) FROM manzana WHERE idmanzana='150140017000180' AND secuencia=1);",
    "SET @lat=(SELECT ST_Y(ST_Centroid(geom)) FROM manzana WHERE idmanzana='150140017000180' AND secuencia=1);",
    "SET @dl=400/111000, @dg=400/(111000*COS(RADIANS(@lat)));",
    "SET @c=ST_GeomFromText(CONCAT('POINT(',@lng,' ',@lat,')'));",
    "SET @caja=ST_GeomFromText(CONCAT('POLYGON((',@lng-@dg,' ',@lat-@dl,',',@lng+@dg,' ',@lat-@dl,',',@lng+@dg,' ',@lat+@dl,',',@lng-@dg,' ',@lat+@dl,',',@lng-@dg,' ',@lat-@dl,'))'));",
    // sin filtro ubigeo (como debe ser) vs. con filtro (lo que crearia puntos ciegos)
    "SELECT",
    " (SELECT COUNT(*) FROM manzana m WHERE MBRIntersects(m.geom,@caja) AND ST_Distance_Sphere(ST_Centroid(m.geom),@c)<=400),",
    " (SELECT COUNT(*) FROM manzana m WHERE m.ubigeo='150140' AND MBRIntersects(m.geom,@caja) AND ST_Distance_Sphere(ST_Centroid(m.geom),@c)<=400),",
    " (SELECT COALESCE(SUM(n_pob),0) FROM manzana m WHERE MBRIntersects(m.geom,@caja) AND ST_Distance_Sphere(ST_Centroid(m.geom),@c)<=400),",
    " (SELECT COALESCE(SUM(n_pob),0) FROM manzana m WHERE m.ubigeo='150140' AND MBRIntersects(m.geom,@caja) AND ST_Distance_Sphere(ST_Centroid(m.geom),@c)<=400),",
    " (SELECT COUNT(*) FROM empresa e WHERE e.geom IS NOT NULL AND e.lng BETWEEN @lng-@dg AND @lng+@dg AND e.lat BETWEEN @lat-@dl AND @lat+@dl AND ST_Distance_Sphere(e.geom,@c)<=400),",
    " (SELECT COUNT(*) FROM empresa e WHERE e.ubigeo='150140' AND e.geom IS NOT NULL AND e.lng BETWEEN @lng-@dg AND @lng+@dg AND e.lat BETWEEN @lat-@dl AND @lat+@dl AND ST_Distance_Sphere(e.geom,@c)<=400);",
  ].join("\n");
  const nums = execFileSync("/opt/lampp/bin/mysql", ["-uroot", "geometropolitano", "-B", "-N", "-e", SQL],
    { encoding: "utf8", timeout: 20000 }).trim().split(/\s+/).map(Number);
  const [mzSin, mzCon, pobSin, pobCon, locSin, locCon] = nums;

  const eF = satF.json?.entorno || {};
  const cF = satF.json?.competencia || {};
  check("saturacion 400 m = calculo sin filtro ubigeo",
    eF.manzanas === mzSin && eF.poblacion === pobSin && cF.locales === locSin,
    `api=${eF.manzanas}/${eF.poblacion}/${cF.locales} bd=${mzSin}/${pobSin}/${locSin}`);

  check("400 m sin puntos ciegos en la frontera",
    mzSin > mzCon && pobSin > pobCon && locSin > locCon,
    `manzanas ${mzSin}>${mzCon}, pob ${pobSin}>${pobCon}, locales ${locSin}>${locCon}`);

  // mismo blindaje con el radio del rubro (gastronomia = 600 m): la BD sin filtro
  // tiene que seguir cuadrando con la API cuando el radio crece.
  const SQL600 = [
    "SET @lng=(SELECT ST_X(ST_Centroid(geom)) FROM manzana WHERE idmanzana='150140017000180' AND secuencia=1);",
    "SET @lat=(SELECT ST_Y(ST_Centroid(geom)) FROM manzana WHERE idmanzana='150140017000180' AND secuencia=1);",
    "SET @dl=600/111000, @dg=600/(111000*COS(RADIANS(@lat)));",
    "SET @c=ST_GeomFromText(CONCAT('POINT(',@lng,' ',@lat,')'));",
    "SET @caja=ST_GeomFromText(CONCAT('POLYGON((',@lng-@dg,' ',@lat-@dl,',',@lng+@dg,' ',@lat-@dl,',',@lng+@dg,' ',@lat+@dl,',',@lng-@dg,' ',@lat+@dl,',',@lng-@dg,' ',@lat-@dl,'))'));",
    "SELECT",
    " (SELECT COUNT(*) FROM manzana m WHERE MBRIntersects(m.geom,@caja) AND ST_Distance_Sphere(ST_Centroid(m.geom),@c)<=600),",
    " (SELECT COALESCE(SUM(n_pob),0) FROM manzana m WHERE MBRIntersects(m.geom,@caja) AND ST_Distance_Sphere(ST_Centroid(m.geom),@c)<=600),",
    " (SELECT COUNT(*) FROM empresa e WHERE e.geom IS NOT NULL AND e.lng BETWEEN @lng-@dg AND @lng+@dg AND e.lat BETWEEN @lat-@dl AND @lat+@dl AND ST_Distance_Sphere(e.geom,@c)<=600),",
    " (SELECT COUNT(*) FROM empresa e JOIN giro g ON g.id=e.giro_id WHERE e.geom IS NOT NULL AND g.rubro='gastronomia' AND e.lng BETWEEN @lng-@dg AND @lng+@dg AND e.lat BETWEEN @lat-@dl AND @lat+@dl AND ST_Distance_Sphere(e.geom,@c)<=600);",
  ].join("\n");
  const nums600 = execFileSync("/opt/lampp/bin/mysql", ["-uroot", "geometropolitano", "-B", "-N", "-e", SQL600],
    { encoding: "utf8", timeout: 20000 }).trim().split(/\s+/).map(Number);
  const [mz600, pob600, loc600, gas600] = nums600;
  const eG = satGF.json?.entorno || {};
  const cG = satGF.json?.competencia || {};
  check("saturacion 600 m (gastronomia) = calculo sin filtro ubigeo",
    eG.manzanas === mz600 && eG.poblacion === pob600 && cG.locales === loc600 && cG.locales_rubro === gas600,
    `api=${eG.manzanas}/${eG.poblacion}/${cG.locales}/${cG.locales_rubro} bd=${mz600}/${pob600}/${loc600}/${gas600}`);
  check("600 m tampoco tiene puntos ciegos en la frontera",
    mz600 > mzSin && pob600 > pobSin && loc600 > locSin,
    `manzanas ${mz600}>${mzSin}, pob ${pob600}>${pobSin}, locales ${loc600}>${locSin}`);
} catch (e) {
  check("saturacion 400 m = calculo sin filtro ubigeo", false, "no verificable: " + String(e.message).slice(0, 80));
  check("400 m sin puntos ciegos en la frontera", false, "no verificable");
  check("saturacion 600 m (gastronomia) = calculo sin filtro ubigeo", false, "no verificable");
  check("600 m tampoco tiene puntos ciegos en la frontera", false, "no verificable");
}

// ------------------------------------------------------- catalogo de fuentes (F1)
const fuentes = await get("fuentes");
const fs = fuentes.json?.fuentes || [];
check("fuentes responde 200 + JSON",
  fuentes.status === 200 && fuentes.json?.ok === true, `status=${fuentes.status}`);
check("fuentes: 9 datasets con metadatos completos",
  fs.length >= 9 && fs.every((f) => f.clave && f.nombre && f.organizacion && f.licencia
    && ["pendiente", "en_ingesta", "ok", "descartado"].includes(f.estado)),
  `${fs.length} fuentes`);
const censoF = fs.find((f) => f.clave === "censo-cpv-2017");
check("fuentes: censo-cpv-2017 ingerida con 71.270 features",
  !!censoF && censoF.estado === "ok" && censoF.filas === 71270
    && typeof censoF.fecha_ingesta === "string",
  censoF ? `${censoF.estado} · filas=${censoF.filas} · ${censoF.fecha_ingesta}` : "no catalogada");
const dicF = fs.find((f) => f.clave === "diccionario-cpv-2017");
check("fuentes: diccionario-cpv-2017 ingerido",
  !!dicF && dicF.estado === "ok" && dicF.filas === 67 && typeof dicF.fecha_ingesta === "string",
  dicF ? `${dicF.estado} · filas=${dicF.filas}` : "no catalogada");
const estratosF = fs.find((f) => f.clave === "estratos-inei-2020");
check("fuentes: estratos-inei-2020 ok con 92.655 filas",
  !!estratosF && estratosF.estado === "ok" && estratosF.filas === 92655
    && typeof estratosF.fecha_ingesta === "string",
  estratosF ? `${estratosF.estado} · filas=${estratosF.filas} · ${estratosF.fecha_ingesta}` : "no catalogada");
const anclaF = fs.find((f) => f.clave === "renipress-susalud");
check("fuentes: renipress-susalud ingerida con las anclas de la tabla",
  !!anclaF && anclaF.estado === "ok" && anclaF.filas === c.ancla_salud && anclaF.filas > 0
    && typeof anclaF.fecha_ingesta === "string",
  anclaF ? `${anclaF.estado} · filas=${anclaF.filas} · ${anclaF.fecha_ingesta}` : "no catalogada");
const osmAnclas = fs.find((f) => f.clave === "osm-anclas");
const mineduPadron = fs.find((f) => f.clave === "minedu-padron");
check("fuentes: osm-anclas catalogada con los 6 tipos OSM",
  !!osmAnclas && osmAnclas.estado === "ok"
    && osmAnclas.filas + (mineduPadron?.filas ?? 0)
         === c.ancla_educacion + c.ancla_transporte + c.ancla_servicios
                                 + c.ancla_ocio + c.ancla_deporte + c.ancla_turismo
    && osmAnclas.filas > 0 && typeof osmAnclas.fecha_ingesta === "string",
  osmAnclas ? `${osmAnclas.estado} · filas=${osmAnclas.filas} · ${osmAnclas.fecha_ingesta}` : "no catalogada");
check("fuentes: minedu-padron ingerida (locales no mapeados por OSM)",
  !!mineduPadron && mineduPadron.estado === "ok" && mineduPadron.filas > 0
    && typeof mineduPadron.fecha_ingesta === "string",
  mineduPadron ? `${mineduPadron.estado} · filas=${mineduPadron.filas} · ${mineduPadron.fecha_ingesta}` : "no catalogada");
const mineduEsc = fs.find((f) => f.clave === "minedu-escala");
check("fuentes: minedu-escala ingerida (padron completo con matricula)",
  !!mineduEsc && mineduEsc.estado === "ok" && mineduEsc.filas > (mineduPadron?.filas ?? 0)
    && typeof mineduEsc.fecha_ingesta === "string",
  mineduEsc ? `${mineduEsc.estado} · filas=${mineduEsc.filas} · ${mineduEsc.fecha_ingesta}` : "no catalogada");
check("salud: conteo de minedu_local cuadra con la fuente",
  c.minedu_local === mineduEsc?.filas && c.minedu_local > 0,
  `salud=${c.minedu_local} · fuente=${mineduEsc?.filas}`);

const dic = fuentes.json?.diccionario || {};
const flat = Object.values(dic).flat();
const TABLAS_MODELO = ["alquiler_distrito","ancla","diccionario","distrito","empresa","fuente","geo_cache",
  "giro","giro_config","importacion_log","manzana","manzana_censo","manzana_indicador","manzana_score",
  "minedu_local","precio","servicio","uso_suelo","uso_zona","via","zona","zona_estrato"];
check("diccionario: cubre 291 columnas de 22 tablas",
  fuentes.json?.total_columnas === 291 && flat.length === 291
    && Object.keys(dic).length === 22
    && Object.keys(dic).every((t) => TABLAS_MODELO.includes(t)),
  `${flat.length} columnas en ${Object.keys(dic).length} tablas`);
check("diccionario: ninguna descripcion ni tipo vacio",
  flat.every((c) => typeof c.descripcion === "string" && c.descripcion.trim() !== ""
    && typeof c.tipo === "string" && c.tipo !== ""
    && ["demografia","socioecon","geografia","negocio","sistema"].includes(c.categoria)),
  `${flat.length} columnas`);
const anclaCols = dic.ancla || [];
const anclaRenipress = anclaCols.filter((c) => c.fuente === "renipress-susalud").map((c) => c.columna);
check("diccionario: ancla documentada (10 columnas) con su fuente",
  anclaCols.length === 10
    && ["tipo","subtipo","codigo","nombre","ubigeo","categoria","estado"]
      .every((col) => anclaRenipress.includes(col)),
  `${anclaCols.length} columnas · ${anclaRenipress.length} ligadas a renipress-susalud`);
const mineduCols = dic.minedu_local || [];
check("diccionario: minedu_local documentada (13 columnas, 4 de demanda)",
  mineduCols.length === 13
    && ["alumnos","docentes","secciones","instituciones"]
         .every((col) => !!mineduCols.find((x) => x.columna === col && x.fuente === "minedu-escala"))
    && !!mineduCols.find((x) => x.columna === "geom"),
  `${mineduCols.length} columnas`);
const estratoCol = (dic.manzana || []).find((c) => c.columna === "estrato");
check("diccionario: manzana.estrato documentado con su fuente",
  !!estratoCol && estratoCol.categoria === "socioecon" && estratoCol.fuente === "estratos-inei-2020"
    && /estrato/i.test(estratoCol.descripcion),
  estratoCol ? `${estratoCol.categoria} <- ${estratoCol.fuente}` : "sin documentar");
const indCols = dic.manzana_indicador || [];
const idxCal = indCols.find((c) => c.columna === "idx_calidad_vivienda");
const accCol = indCols.find((c) => c.columna === "accesibilidad");
check("diccionario: manzana_indicador documentada (41 columnas, 3 de uso, 4 de demanda)",
  indCols.length === 41 && !!idxCal && idxCal.categoria === "socioecon"
    && !!accCol && /anclas/i.test(accCol.descripcion)
    && !!indCols.find((c) => c.columna === "n_ancla_radio")
    && !!indCols.find((c) => c.columna === "n_ocio")
    && !!indCols.find((c) => c.columna === "n_deporte")
    && !!indCols.find((c) => c.columna === "n_turismo")
    && ["n_educ_radio","alumnos_radio","docentes_radio","demanda"]
         .every((c) => !!indCols.find((x) => x.columna === c && x.fuente === "minedu-escala"))
    && ["uso","uso_zona","uso_comercio"].every((c) => !!indCols.find((x) => x.columna === c)
      && indCols.find((x) => x.columna === c).fuente === "ogit-zonificacion-2026"),
  `${indCols.length} columnas en manzana_indicador`);
const scCols = dic.manzana_score || [];
const iocBase = scCols.find((c) => c.columna === "ioc_base");
check("diccionario: manzana_score documentada (26 columnas)",
  scCols.length === 26 && !!iocBase && iocBase.categoria === "negocio"
    && !!scCols.find((c) => c.columna === "dem" && c.categoria === "demografia")
    && /35% Mercado/.test(iocBase.descripcion) && /20% Accesibilidad/.test(iocBase.descripcion),
  `${scCols.length} columnas en manzana_score`);

// ------------------------------------------- padron MINEDU con matricula (4b)
const minedu = await get("minedu");
check("minedu responde 200 con el resumen del padron",
  minedu.status === 200 && minedu.json?.ok === true
    && minedu.json.resumen?.locales === mineduEsc?.filas
    && minedu.json.resumen?.alumnos > 0
    && minedu.json.resumen?.docentes > 0
    && minedu.json.resumen?.con_matricula > 0,
  `${minedu.status} · ${JSON.stringify(minedu.json?.resumen || {})}`);
check("minedu: top_locales y por_distrito coherentes",
  Array.isArray(minedu.json?.top_locales) && minedu.json.top_locales.length === 10
    && minedu.json.top_locales.every((x) => Number.isInteger(x.alumnos) && x.alumnos >= 0
      && enLima([x.lng, x.lat]))
    && Array.isArray(minedu.json?.por_distrito) && minedu.json.por_distrito.length >= 40
    && minedu.json.por_distrito.reduce((a, b) => a + b.locales, 0) === minedu.json.resumen?.locales,
  `top=${minedu.json?.top_locales?.length} · distritos=${minedu.json?.por_distrito?.length}`);
const mineduUbi = await get("minedu&ubigeo=150101");
check("minedu&ubigeo filtra por distrito",
  mineduUbi.status === 200 && mineduUbi.json?.ambito === "150101"
    && mineduUbi.json.por_distrito?.length === 1
    && mineduUbi.json.por_distrito[0].ubigeo === "150101"
    && mineduUbi.json.resumen?.locales > 0
    && mineduUbi.json.resumen.locales < minedu.json.resumen?.locales,
  `150101=${mineduUbi.json?.resumen?.locales} locales`);

// ------------------------------------------------------- red vial detallada (A)
try {
  const { execFileSync } = await import("node:child_process");
  const SQL = "SELECT COUNT(*), COUNT(long_km), COUNT(DISTINCT cod_secc) FROM via;";
  const n = execFileSync("/opt/lampp/bin/mysql",
    ["-uroot", "geometropolitano", "-B", "-N", "-e", SQL],
    { encoding: "utf8" }).trim().split(/\s+/).map(Number);
  check("A: via enriquecida (long_km + corredores)",
    n[0] === 1375 && n[1] >= 1000 && n[2] > 100,
    `${n[0]} tramos · ${n[1]} con long_km · ${n[2]} corredores`);
} catch (e) {
  check("A: via enriquecida (long_km + corredores)", false, e.message);
}

// ------------------------------------------------------- ingesta del censo (F2)
try {
  const { execFileSync } = await import("node:child_process");
  const SQL = [
    "SELECT COUNT(*), COUNT(DISTINCT idmanzana),",
    "       SUM(CASE WHEN CHAR_LENGTH(idmanzana)<>15 THEN 1 ELSE 0 END),",
    "       COALESCE(SUM(pob_total),0),",
    "       (SELECT COUNT(*) FROM manzana_censo c LEFT JOIN manzana m ON m.id=c.manzana_id WHERE m.id IS NULL),",
    "       (SELECT COUNT(*) FROM (SELECT manzana_id FROM manzana_censo GROUP BY manzana_id HAVING COUNT(*)>1) x),",
    "       (SELECT COUNT(*) FROM manzana_censo WHERE c5_p2_1+c5_p2_2<>pob_total),",
    "       (SELECT COUNT(*) FROM manzana_censo WHERE grupos_eda+grupos_e_1+grupos_e_2+grupos_e_3+grupos_e_4<>pob_total),",
    "       (SELECT COUNT(*) FROM manzana WHERE CHAR_LENGTH(idmanzana)<>15),",
    "       (SELECT COUNT(*) FROM manzana WHERE secuencia=1)",
    "  FROM manzana_censo;",
  ].join("\n");
  const n = execFileSync("/opt/lampp/bin/mysql", ["-uroot", "geometropolitano", "-B", "-N", "-e", SQL],
    { encoding: "utf8", timeout: 20000 }).trim().split(/\s+/).map(Number);
  const [filas, unicas, malas, pob, sinDestino, repetidas, descSexo, descEdad, mojibake, manzanas] = n;
  check("censo: 71.270 filas, idmanzana unicas y de 15 caracteres",
    filas === 71270 && unicas === 71270 && malas === 0 && mojibake === 0,
    `${filas} filas · ${unicas} unicas · ${malas} malas · ${mojibake} mojibake en manzana`);
  check("censo: pob_total = 8.325.097", pob === 8325097, `${pob} habitantes`);
  check("censo: cruce 1:1 con manzana",
    sinDestino === 0 && repetidas === 0,
    `${sinDestino} sin destino · ${repetidas} manzanas repetidas`);
  check("censo: poblacion coherente por sexo y grupos etarios",
    descSexo === 0 && descEdad === 0, `${descSexo} + ${descEdad} descuadres`);
  check("censo: cobertura >= 76 % de manzanas con secuencia=1",
    manzanas > 0 && filas / manzanas >= 0.76 && manzanas - filas > 0,
    `${filas}/${manzanas} (${(filas / manzanas * 100).toFixed(1)} %)`);
  const coll = execFileSync("/opt/lampp/bin/mysql", ["-uroot", "geometropolitano", "-N", "-e",
    "SELECT GROUP_CONCAT(DISTINCT COLLATION_NAME ORDER BY COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='geometropolitano' AND COLUMN_NAME='idmanzana';"],
    { encoding: "utf8", timeout: 8000 }).trim();
  check("idmanzana en utf8mb4_bin (Ñ y N son llaves distintas)", coll === "utf8mb4_bin", coll);
} catch (e) {
  const msg = "no verificable: " + String(e.message).slice(0, 80);
  check("censo: 71.270 filas, idmanzana unicas y de 15 caracteres", false, msg);
  check("censo: pob_total = 8.325.097", false, msg);
  check("censo: cruce 1:1 con manzana", false, msg);
  check("censo: poblacion coherente por sexo y grupos etarios", false, msg);
  check("censo: cobertura >= 76 % de manzanas con secuencia=1", false, msg);
  check("idmanzana en utf8mb4_bin (Ñ y N son llaves distintas)", false, msg);
}

// ------------------------------------------------- capa analitica (F3)
const ind = await get("indicadores");
check("indicadores responde 200 + JSON", ind.status === 200 && ind.json?.ok === true, `status=${ind.status}`);
const rInd = ind.json?.resumen || {};
check("indicadores: resumen integra censo + locales",
  rInd.manzanas === 92652 && rInd.con_censo === 71270 && rInd.pob === 8325097
    && rInd.viviendas === 2456391 && rInd.locales === 16508,
  `mz=${rInd.manzanas} censo=${rInd.con_censo} pob=${rInd.pob} viv=${rInd.viviendas} locales=${rInd.locales}`);
check("indicadores: cobertura de censo 76,9 %",
  Math.abs((rInd.cobertura_censo ?? 0) - 0.769) < 0.002,
  `${rInd.cobertura_censo}`);
check("indicadores: 5 estratos por manzana",
  (ind.json?.por_estrato || []).length === 5
    && (ind.json.por_estrato || []).reduce((a, e) => a + e.manzanas, 0) === 92652,
  `${(ind.json?.por_estrato || []).length} estratos`);
check("indicadores: 4a dimension (anclas por tipo + accesibilidad)",
  rInd.anclas_salud === 4399 && rInd.anclas_educacion > 0 && rInd.anclas_transporte > 0
    && rInd.anclas_servicios > 0
    && rInd.anclas_ocio > 0 && rInd.anclas_deporte > 0 && rInd.anclas_turismo > 0
    && typeof rInd.anclas_en_radio === "number" && rInd.anclas_en_radio > rInd.anclas_salud
    && typeof rInd.accesibilidad_media === "number"
    && rInd.accesibilidad_media >= 0 && rInd.accesibilidad_media <= 100
    && (ind.json?.por_estrato || []).every((e) => typeof e.accesibilidad_media === "number"
      && typeof e.anclas_salud === "number" && typeof e.anclas_en_radio === "number"),
  `anclas=${rInd.anclas_salud} edu=${rInd.anclas_educacion} transp=${rInd.anclas_transporte} serv=${rInd.anclas_servicios} `
    + `ocio=${rInd.anclas_ocio} dep=${rInd.anclas_deporte} tur=${rInd.anclas_turismo} radio=${rInd.anclas_en_radio} acc=${rInd.accesibilidad_media}`);
const indU = await get("indicadores&ubigeo=150122");
check("indicadores por distrito responde 200",
  indU.status === 200 && indU.json?.ambito === "150122" && indU.json?.resumen?.manzanas > 0,
  `manzanas=${indU.json?.resumen?.manzanas}`);

try {
  const { execFileSync } = await import("node:child_process");
  const SQL = [
    "SELECT COUNT(*), COALESCE(SUM(tiene_censo),0), COALESCE(SUM(n_locales),0),",
    "       SUM(CASE WHEN (tiene_censo=1 AND pob_total IS NULL) OR (tiene_censo=0 AND pob_total IS NOT NULL) THEN 1 ELSE 0 END),",
    "       SUM(CASE WHEN idx_calidad_vivienda IS NOT NULL AND (idx_calidad_vivienda<0 OR idx_calidad_vivienda>100) THEN 1 ELSE 0 END),",
    "       (SELECT COUNT(*) FROM manzana_indicador i LEFT JOIN manzana m ON m.id=i.manzana_id WHERE m.id IS NULL),",
    "       (SELECT COUNT(*) FROM manzana WHERE secuencia=1)",
    "  FROM manzana_indicador;",
  ].join("\n");
  const n = execFileSync("/opt/lampp/bin/mysql", ["-uroot", "geometropolitano", "-B", "-N", "-e", SQL],
    { encoding: "utf8", timeout: 20000 }).trim().split(/\s+/).map(Number);
  const [filas, conCenso, locales, malNull, malIdx, huerfanas, manzanas] = n;
  check("F3: una fila por manzana con secuencia=1",
    filas === manzanas && filas === 92652 && huerfanas === 0,
    `${filas} filas / ${manzanas} manzanas · ${huerfanas} huerfanas`);
  check("F3: tiene_censo = 71.270 y poblacion NULL solo sin censo",
    conCenso === 71270 && malNull === 0, `con_censo=${conCenso} · ${malNull} incoherentes`);
  check("F3: locales asignados = 16.508 e indice en rango",
    locales === 16508 && malIdx === 0, `locales=${locales} · ${malIdx} fuera de rango`);
} catch (e) {
  const msg = "no verificable: " + String(e.message).slice(0, 80);
  check("F3: una fila por manzana con secuencia=1", false, msg);
  check("F3: tiene_censo = 71.270 y poblacion NULL solo sin censo", false, msg);
  check("F3: locales asignados = 16.508 e indice en rango", false, msg);
}

// ------------------------------------------- demanda cautiva (4c)
check("indicadores: demanda cautiva en el resumen y por estrato",
  ind.json?.resumen?.alumnos_radio > 0
    && ind.json.resumen.locales_educ_radio > 0
    && typeof ind.json.resumen.demanda_media === "number"
    && ind.json.resumen.demanda_media > 0
    && ind.json.resumen.demanda_media <= 100
    && Array.isArray(ind.json.por_estrato)
    && ind.json.por_estrato.length === 5
    && ind.json.por_estrato.every((e) => typeof e.demanda_media === "number"),
  `alumnos_radio=${ind.json?.resumen?.alumnos_radio} · demanda_media=${ind.json?.resumen?.demanda_media}`);
try {
  const { execFileSync } = await import("node:child_process");
  const SQL4C = [
    "SELECT COUNT(*),",
    "       SUM(CASE WHEN demanda IS NULL OR demanda < 0 OR demanda > 100 THEN 1 ELSE 0 END),",
    "       SUM(alumnos_radio > 0), COUNT(DISTINCT demanda),",
    "       (SELECT COALESCE(SUM(alumnos),0) FROM minedu_local),",
    "       (SELECT COALESCE(MAX(alumnos_radio),0) FROM manzana_indicador),",
    "       (SELECT COUNT(*) FROM manzana_indicador i LEFT JOIN manzana_score s ON s.manzana_id=i.manzana_id",
    "        WHERE ABS(COALESCE(s.dem,-1)-COALESCE(i.demanda,-1)) > 0.01)",
    "  FROM manzana_indicador;",
  ].join("\n");
  const d4 = execFileSync("/opt/lampp/bin/mysql", ["-uroot", "geometropolitano", "-B", "-N", "-e", SQL4C],
    { encoding: "utf8", timeout: 30000 }).trim().split(/\s+/).map(Number);
  const [filas4c, mal4c, conDem, gradientes, totalAlu, maxAlu, desfase] = d4;
  check("4c: demanda en radio cuadra con el padron y el score",
    filas4c === 92652 && mal4c === 0 && conDem > 0 && gradientes >= 50
      && maxAlu > 0 && maxAlu <= totalAlu && desfase === 0,
    `${conDem} mz con demanda · ${gradientes} valores · max=${maxAlu}/${totalAlu} · desfase=${desfase}`);
} catch (e) {
  check("4c: demanda en radio cuadra con el padron y el score", false,
    "no verificable: " + String(e.message).slice(0, 80));
}

// ------------------------------------------------------- scoring (F4)
const sc = await get("scoring");
check("scoring responde 200 + JSON", sc.status === 200 && sc.json?.ok === true, `status=${sc.status}`);
const rSc = sc.json?.resumen || {};
check("scoring: resumen con 92.652 manzanas y 71.270 alta",
  rSc.manzanas === 92652 && rSc.conf_alta === 71270 && rSc.ioc_min === 0
    && rSc.ioc_max <= 100 && rSc.ioc_max >= 90 && rSc.ioc_prom > 0
    && typeof rSc.acc_prom === "number" && rSc.acc_prom >= 0 && rSc.acc_prom <= 100
    && typeof rSc.dem_prom === "number" && rSc.dem_prom > 0 && rSc.dem_prom <= 100,
  `mz=${rSc.manzanas} conf_alta=${rSc.conf_alta} ioc=${rSc.ioc_prom} (${rSc.ioc_min}..${rSc.ioc_max}) acc=${rSc.acc_prom} dem=${rSc.dem_prom}`);
const scNotas = (sc.json?.notas || []).join(" | ");
check("scoring: formula de 4 dimensiones documentada",
  /0,35\*Mercado/.test(scNotas) && /0,25\*NivelSocioeconomico/.test(scNotas)
    && /0,20\*Ecosistema/.test(scNotas) && /0,20\*Accesibilidad/.test(scNotas),
  scNotas.slice(0, 170));
check("scoring: ajuste por rubro documentado (competencia activa + bono demanda)",
  /12\*afin_/.test(scNotas) && /competidores ACTIVOS/.test(scNotas)
    && /1,00 gastronomia/.test(scNotas) && /0,05 automotriz/.test(scNotas)
    && /Demanda \(dem\)/.test(scNotas),
  scNotas.slice(-260));
const scEst = sc.json?.por_estrato || [];
check("scoring: 5 estratos y ioc crece de E1 a E5",
  scEst.length === 5 && scEst[0]?.estrato === 1 && scEst[4]?.estrato === 5
    && scEst[4].ioc_prom > scEst[0].ioc_prom,
  scEst.map((e) => `E${e.estrato}=${e.ioc_prom}`).join(" "));
const scU = await get("scoring&ubigeo=150122");
check("scoring por distrito responde 200",
  scU.status === 200 && scU.json?.ambito === "150122" && scU.json?.resumen?.manzanas === 685,
  `manzanas=${scU.json?.resumen?.manzanas}`);
const scR = await get("scoring&rubro=gastronomia");
check("scoring por rubro calcula ioc y saturacion",
  scR.status === 200 && scR.json?.rubro === "gastronomia"
    && Number.isFinite(scR.json?.resumen?.ioc_rubro) && scR.json?.resumen?.ioc_rubro >= 0
    && scR.json?.resumen?.sat_rubro >= 0 && scR.json?.resumen?.sat_rubro <= 1,
  `ioc=${scR.json?.resumen?.ioc_rubro} sat=${scR.json?.resumen?.sat_rubro}`);

try {
  const { execFileSync } = await import("node:child_process");
  const SQL = [
    "SELECT COUNT(*) FILAS,",
    "       (SELECT COUNT(*) FROM manzana_score WHERE ioc_base IS NULL) SIN_IOC,",
    "       (SELECT COUNT(*) FROM manzana_score WHERE ioc_base<0 OR ioc_base>100) FUERA,",
    "       COALESCE(SUM(comp_cuidado),0)+COALESCE(SUM(comp_gastronomia),0)+COALESCE(SUM(comp_alimentos),0)",
    "         +COALESCE(SUM(comp_salud),0)+COALESCE(SUM(comp_financiero),0)+COALESCE(SUM(comp_automotriz),0) COMP,",
    "       (SELECT COUNT(*) FROM manzana_score WHERE ioc_gastronomia IS NULL OR ioc_gastronomia<0 OR ioc_gastronomia>100",
    "        OR ABS(ioc_gastronomia - LEAST(100,GREATEST(0,ROUND(ioc_base-30*sat_gastronomia",
    "          +0.1200*COALESCE(dem,0),2))))>0.01)",
    "       +(SELECT COUNT(*) FROM manzana_score WHERE ioc_financiero IS NULL OR ioc_financiero<0 OR ioc_financiero>100",
    "        OR ABS(ioc_financiero - LEAST(100,GREATEST(0,ROUND(ioc_base-30*sat_financiero",
    "          +0.0240*COALESCE(dem,0),2))))>0.01) MAL",
    "  FROM manzana_score;",
  ].join("\n");
  const n = execFileSync("/opt/lampp/bin/mysql", ["-uroot", "geometropolitano", "-B", "-N", "-e", SQL],
    { encoding: "utf8", timeout: 30000 }).trim().split(/\s+/).map(Number);
  const [filas, sinIoc, fuera, comp, mal] = n;
  check("F4: 92.652 filas, ioc completo y en rango",
    filas === 92652 && sinIoc === 0 && fuera === 0, `${filas} filas · ${sinIoc} NULL · ${fuera} fuera`);
  check("F4: 16.502 competidores y formula ioc_r con bono de demanda",
    comp === 16502 && mal === 0, `comp=${comp} · ${mal} violaciones`);
} catch (e) {
  const msg = "no verificable: " + String(e.message).slice(0, 80);
  check("F4: 92.652 filas, ioc completo y en rango", false, msg);
  check("F4: 16.502 competidores y formula ioc_r con bono de demanda", false, msg);
}

// ---------------------------------------------------------------- 4a dimension (anclas)
try {
  const { execFileSync } = await import("node:child_process");
  const SQL = [
    "SELECT (SELECT COUNT(*) FROM ancla WHERE tipo='salud'),",
    "       (SELECT COUNT(*) FROM ancla WHERE tipo='salud' AND estado='ACTIVO' AND geom IS NOT NULL),",
    "       (SELECT COUNT(*) FROM manzana_indicador WHERE accesibilidad IS NULL OR accesibilidad<0 OR accesibilidad>100),",
    "       (SELECT COUNT(*) FROM manzana_score WHERE acc IS NULL OR acc<0 OR acc>100),",
    "       (SELECT COUNT(*) FROM manzana_score s JOIN manzana_indicador i ON i.manzana_id=s.manzana_id",
    "         WHERE ABS(s.acc - ROUND(COALESCE(i.accesibilidad,0),2)) > 0.01),",
    "       (SELECT COALESCE(SUM(n_salud),0) FROM manzana_indicador),",
    "       (SELECT COALESCE(SUM(n_ancla_radio),0) FROM manzana_indicador),",
    "       (SELECT COUNT(*) FROM manzana_indicador WHERE n_ancla_radio < n_salud + n_educacion + n_transporte + n_servicios + n_ocio + n_deporte + n_turismo),",
    "       (SELECT COUNT(DISTINCT accesibilidad) FROM manzana_indicador),",
    "       (SELECT COALESCE(SUM(n_educacion),0) FROM manzana_indicador),",
    "       (SELECT COALESCE(SUM(n_transporte),0) FROM manzana_indicador),",
    "       (SELECT COALESCE(SUM(n_servicios),0) FROM manzana_indicador),",
    "       (SELECT COALESCE(SUM(n_ocio),0) FROM manzana_indicador),",
    "       (SELECT COALESCE(SUM(n_deporte),0) FROM manzana_indicador),",
    "       (SELECT COALESCE(SUM(n_turismo),0) FROM manzana_indicador),",
    "       (SELECT COUNT(*) FROM ancla WHERE tipo='educacion' AND estado='ACTIVO' AND geom IS NOT NULL),",
    "       (SELECT COUNT(*) FROM ancla WHERE tipo='transporte' AND estado='ACTIVO' AND geom IS NOT NULL),",
    "       (SELECT COUNT(*) FROM ancla WHERE tipo='servicios' AND estado='ACTIVO' AND geom IS NOT NULL),",
    "       (SELECT COUNT(*) FROM ancla WHERE tipo='ocio' AND estado='ACTIVO' AND geom IS NOT NULL),",
    "       (SELECT COUNT(*) FROM ancla WHERE tipo='deporte' AND estado='ACTIVO' AND geom IS NOT NULL),",
    "       (SELECT COUNT(*) FROM ancla WHERE tipo='turismo' AND estado='ACTIVO' AND geom IS NOT NULL);",
  ].join("\n");
  const n = execFileSync("/opt/lampp/bin/mysql", ["-uroot", "geometropolitano", "-B", "-N", "-e", SQL],
    { encoding: "utf8", timeout: 30000 }).trim().split(/\s+/).map(Number);
  const [anclaSalud, activas, accMala, accScore, descuadre, salud, radio, radioMalas, grados,
    eduAsig, traAsig, servAsig, ocioAsig, depAsig, turAsig,
    anclaEdu, anclaTra, anclaServ, anclaOcio, anclaDep, anclaTur] = n;
  check("4a: 5.412 anclas de salud activas con geometria",
    anclaSalud === 5412 && activas === anclaSalud, `${anclaSalud} salud · ${activas} activas`);
  check("4a: accesibilidad y acc en 0..100 y sin NULL",
    accMala === 0 && accScore === 0, `${accMala} indicadores · ${accScore} scores fuera`);
  check("4a: score.acc = indicador.accesibilidad y n_salud cuadra",
    descuadre === 0 && salud === 4399, `${descuadre} descuadres · n_salud=${salud}`);
  check("4a: radio de 500 m cubre las anclas contenidas",
    radio > salud && radioMalas === 0, `radio=${radio} > contenidas=${salud} · ${radioMalas} manzanas mal`);
  check("4a: accesibilidad con gradiente (no binaria)",
    grados >= 50, `${grados} valores distintos de accesibilidad`);
  check("4a: anclas OSM asignadas a manzanas (6 tipos)",
    anclaEdu > 0 && anclaTra > 0 && anclaServ > 0 && anclaOcio > 0 && anclaDep > 0 && anclaTur > 0
      && eduAsig > 0 && traAsig > 0 && servAsig > 0 && ocioAsig > 0 && depAsig > 0 && turAsig > 0
      && eduAsig <= anclaEdu && traAsig <= anclaTra && servAsig <= anclaServ
      && ocioAsig <= anclaOcio && depAsig <= anclaDep && turAsig <= anclaTur,
    `edu ${eduAsig}/${anclaEdu} · transp ${traAsig}/${anclaTra} · serv ${servAsig}/${anclaServ} · `
      + `ocio ${ocioAsig}/${anclaOcio} · dep ${depAsig}/${anclaDep} · turiz ${turAsig}/${anclaTur} contenidas · radio=${radio}`);
} catch (e) {
  const msg = "no verificable: " + String(e.message).slice(0, 80);
  check("4a: 5.412 anclas de salud activas con geometria", false, msg);
  check("4a: accesibilidad y acc en 0..100 y sin NULL", false, msg);
  check("4a: score.acc = indicador.accesibilidad y n_salud cuadra", false, msg);
  check("4a: radio de 500 m cubre las anclas contenidas", false, msg);
  check("4a: accesibilidad con gradiente (no binaria)", false, msg);
  check("4a: anclas OSM asignadas a manzanas (6 tipos)", false, msg);
}

// ---------------------------------------------- capa de permisos (uso de suelo)
const usoRes = await get("uso");
check("uso: resumen por defecto responde 200 + cobertura",
  usoRes.status === 200 && usoRes.json?.ok === true && usoRes.json?.modo === "resumen"
    && usoRes.json?.resumen?.manzanas === 92652
    && (usoRes.json?.resumen?.cobertura_uso ?? 0) >= 0.9
    && Array.isArray(usoRes.json?.por_uso) && usoRes.json.por_uso.length > 0
    && usoRes.json.por_uso.reduce((a, u) => a + u.manzanas, 0) === 92652,
  `mz=${usoRes.json?.resumen?.manzanas} cob=${usoRes.json?.resumen?.cobertura_uso} `
    + `grupos=${usoRes.json?.por_uso?.length}`);

const usoPunto = await get("uso&lat=-12.1156&lng=-77.0315");
const zPunto = usoPunto.json?.zona || null;
check("uso punto: zona + manzana en un cruce real (Lima)",
  usoPunto.status === 200 && usoPunto.json?.modo === "punto" && !!zPunto
    && enLima([usoPunto.json?.punto?.lng, usoPunto.json?.punto?.lat])
    && typeof zPunto.clase === "string" && zPunto.clase.length > 0
    && ["residencial","comercial","industrial","equipamiento","recreacion","agricola","proteccion","especial"].includes(zPunto.uso)
    && [0,1,2].includes(zPunto.comercio)
    && !!usoPunto.json?.manzana && usoPunto.json.manzana.ubigeo === "150122",
  `zona=${zPunto?.clase} uso=${zPunto?.uso} com=${zPunto?.comercio} mz=${usoPunto.json?.manzana?.idmanzana}`);
check(`uso punto: consulta puntual rapida (< ${msPunto / 1000} s)`,
  usoPunto.ms > 0 && usoPunto.ms < msPunto, `${usoPunto.ms} ms [${salud.json?.mysql}]`);
const usoFuera = await get("uso&lat=-33.45&lng=-70.66");
check("uso punto: punto fuera de Lima -> 200 con zona nula",
  usoFuera.status === 200 && usoFuera.json?.zona === null,
  `zona=${JSON.stringify(usoFuera.json?.zona)}`);

const usoIdMal = await get("uso&idmanzana=NOEXISTE123");
check("uso idmanzana inexistente -> 404", usoIdMal.status === 404, `status=${usoIdMal.status}`);
check("uso sin lat/lng completos -> 400", (await get("uso&lat=-12.1")).status === 400,
  `status=${(await get("uso&lat=-12.1")).status}`);
check("uso ubigeo invalido -> 400 / inexistente -> 404",
  (await get("uso&ubigeo=123")).status === 400 && (await get("uso&ubigeo=999999")).status === 404,
  "");

const usoUbi = await get("uso&ubigeo=150122");
check("uso por distrito responde 200 y suma sus manzanas",
  usoUbi.status === 200 && usoUbi.json?.ambito === "150122"
    && usoUbi.json?.por_uso?.reduce((a, u) => a + u.manzanas, 0) === usoUbi.json?.resumen?.manzanas,
  `mz=${usoUbi.json?.resumen?.manzanas}`);

try {
  const { execFileSync } = await import("node:child_process");
  const SQL = [
    "SELECT (SELECT COUNT(*) FROM uso_suelo),",
    "       (SELECT COUNT(*) FROM uso_zona),",
    "       (SELECT COUNT(DISTINCT uso) FROM uso_zona),",
    "       (SELECT COUNT(*) FROM manzana_indicador WHERE uso IS NOT NULL),",
    "       (SELECT COUNT(*) FROM manzana_indicador WHERE uso_comercio IS NOT NULL AND uso_comercio NOT IN (0,1,2)),",
    "       (SELECT COUNT(*) FROM manzana_indicador i LEFT JOIN uso_zona z ON z.zona=i.uso_zona WHERE i.uso IS NOT NULL AND z.zona IS NULL),",
    "       (SELECT COUNT(*) FROM uso_suelo WHERE geom IS NULL),",
    "       (SELECT COUNT(*) FROM fuente WHERE clave='ogit-zonificacion-2026' AND estado='ok'),",
    "       (SELECT idmanzana FROM manzana_indicador WHERE uso IS NOT NULL ORDER BY idmanzana LIMIT 1),",
    "       (SELECT COUNT(*) FROM manzana_indicador WHERE uso_comercio=2)",
    "  FROM dual;",
  ].join("\n");
  const fila = execFileSync("/opt/lampp/bin/mysql", ["-uroot", "geometropolitano", "-B", "-N", "-e", SQL],
    { encoding: "utf8", timeout: 30000 }).trim().split("\n")[0];
  const [pol, zonas, clases, conUso, malCom, huorfas, sinGeom, fuenteOk, idMz, comPleno] =
    fila.split("\t").map((v, i) => (i === 8 ? v : Number(v)));
  check("F5: 108.602 poligonos de zonificacion y 121 clases con regla",
    pol === 108602 && zonas === 121 && clases === 8 && sinGeom === 0,
    `pol=${pol} zonas=${zonas} clases=${clases} sin_geom=${sinGeom}`);
  check("F5: manzanas con uso > 90 % y uso_comercio solo 0/1/2",
    conUso > 92652 * 0.9 && malCom === 0 && comPleno > 0,
    `con_uso=${conUso} mal=${malCom} pleno=${comPleno}`);
  check("F5: uso de manzana siempre con su clase en uso_zona",
    huorfas === 0, `huerfanas=${huorfas}`);
  check("F5: fuente OGIT ingerida y registrada",
    fuenteOk === 1, `fuenteOk=${fuenteOk}`);

  const usoManz = await get("uso&idmanzana=" + idMz);
  const zm = usoManz.json?.zona;
  check("uso por idmanzana real: uso + zona + permiso",
    usoManz.status === 200 && usoManz.json?.modo === "manzana"
      && usoManz.json?.manzana?.idmanzana === idMz
      && typeof usoManz.json?.manzana?.uso === "string"
      && !!zm && zm.uso === usoManz.json.manzana.uso
      && [0,1,2].includes(usoManz.json?.permiso_comercio),
    `id=${idMz} uso=${usoManz.json?.manzana?.uso} permiso=${usoManz.json?.permiso_comercio}`);

  const ind2 = await get("indicadores");
  const rUso = ind2.json?.resumen || {};
  check("F5: indicadores expone cobertura_uso y por_uso que suma 92.652",
    typeof rUso.cobertura_uso === "number" && rUso.cobertura_uso >= 0.9
      && (ind2.json?.por_uso || []).reduce((a, u) => a + u.manzanas, 0) === 92652
      && rUso.con_uso === conUso,
    `cob=${rUso.cobertura_uso} con_uso=${rUso.con_uso}`);

  const sal = await get("salud");
  check("salud: conteos de uso de suelo",
    sal.json?.conteos?.uso_suelo === 108602 && sal.json?.conteos?.uso_zona === 121
      && sal.json?.conteos?.manzana_uso === conUso,
    `uso_suelo=${sal.json?.conteos?.uso_suelo} manzana_uso=${sal.json?.conteos?.manzana_uso}`);
} catch (e) {
  const msg = "no verificable: " + String(e.message).slice(0, 80);
  check("F5: 108.602 poligonos de zonificacion y 121 clases con regla", false, msg);
  check("F5: manzanas con uso > 90 % y uso_comercio solo 0/1/2", false, msg);
  check("F5: uso de manzana siempre con su clase en uso_zona", false, msg);
  check("F5: fuente OGIT ingerida y registrada", false, msg);
  check("uso por idmanzana real: uso + zona + permiso", false, msg);
  check("F5: indicadores expone cobertura_uso y por_uso que suma 92.652", false, msg);
  check("salud: conteos de uso de suelo", false, msg);
}

// ---------------------------------------------------------------- errores
check("accion desconocida -> 404", (await get("inexistente")).status === 404);

// ---------------------------------------------------------------- indice espacial de prefiltro
// No hay indice espacial (geom es anulable) asi que la API depende del b-tree k_lnglat.
try {
  const { execFileSync } = await import("node:child_process");
  const idx = execFileSync("/opt/lampp/bin/mysql", ["-uroot", "geometropolitano", "-N", "-e",
    "SELECT GROUP_CONCAT(CONCAT(seq_in_index,':',column_name) ORDER BY seq_in_index) FROM information_schema.STATISTICS WHERE table_schema='geometropolitano' AND table_name='empresa' AND index_name='k_lnglat';"],
    { encoding: "utf8", timeout: 8000 }).trim();
  check("indice k_lnglat (lng,lat) en empresa", idx === "1:lng,2:lat", idx);
} catch (e) {
  check("indice k_lnglat (lng,lat) en empresa", false, "no verificable: " + String(e.message).slice(0, 80));
}

// ---------------------------------------------------------------- reporte
console.log("=== API OK (" + ok.length + ") ===");
ok.forEach((l) => console.log("  ✔ " + l));
console.log("=== API FALLOS (" + fail.length + ") ===");
fail.forEach((l) => console.log("  ✘ " + l));
process.exitCode = fail.length ? 1 : 0;
