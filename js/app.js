/* =========================================================
   GeoMetropolitano - logica del mapa
   - MapLibre GL (WebGL), base unica Voyager (CARTO)
   - Edificios 3D con sombreado (minzoom 15)
   - Capa de distritos lista para analisis por rangos
   ========================================================= */
(function () {
  "use strict";

  var C = window.GEOMETRO_CONFIG || {};
  var DISTRITOS = window.GEOMETRO_DISTRITOS || [];

  var COL = {
    acento: "#e43540",
    tinta: "#2c313f",
  };

  // Afinidad de la demanda cautiva por rubro (mismo valor que el ETL F4).
  var AFIN_DEMANDA = {
    gastronomia: 1.0, cuidado: 0.6, alimentos: 0.5,
    salud: 0.35, financiero: 0.2, automotriz: 0.05,
  };

  /* ---------------- Estado ---------------- */
  var state = {
    threeD: false,
    capas: { etiquetas: true, edificios: true, distritos: true, manzanas: false, empresas: false },
    simbolos: [],
    ubigeo: null,
    nombre: null,
    rubro: "ninguno",
    geojson: null,
    manzanas: null,
    empresas: null,
    satRadio: null,
    carga: 0,
    cargaEmpresas: 0,
    evtClick: false,
    evtHover: false,
    listo: false,
  };

  var cbViewport = [];
  var cbConsulta = [];
  var styleReady = false;
  var usedFallback = false;

  /* ---------------- Utilidades ---------------- */
  function $(sel, root) { return (root || document).querySelector(sel); }
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  function debounce(fn, ms) {
    var t;
    return function () {
      var a = arguments, self = this;
      clearTimeout(t);
      t = setTimeout(function () { fn.apply(self, a); }, ms);
    };
  }

  function emit(list, payload) {
    list.forEach(function (cb) {
      try { cb(payload); } catch (e) { console.warn("[GeoMetropolitano] callback:", e); }
    });
  }

  function ordenar(list) {
    return list.slice().sort(function (a, b) { return a.n.localeCompare(b.n, "es"); });
  }

  /** Minusculas, sin tildes y sin espacios sobrantes: "Rímac" -> "rimac". */
  function normalizar(s) {
    return String(s == null ? "" : s)
      .toLowerCase()
      .normalize("NFD")
      .replace(/[\u0300-\u036f]/g, "")
      .trim();
  }

  /** Distancia de Levenshtein para tolerar errores de tipeo. */
  function distancia(a, b) {
    if (!a.length) return b.length;
    if (!b.length) return a.length;
    var prev = [], cur = [], i, j;
    for (j = 0; j <= b.length; j++) prev[j] = j;
    for (i = 1; i <= a.length; i++) {
      cur[0] = i;
      for (j = 1; j <= b.length; j++) {
        cur[j] = Math.min(
          prev[j] + 1,
          cur[j - 1] + 1,
          prev[j - 1] + (a.charAt(i - 1) === b.charAt(j - 1) ? 0 : 1)
        );
      }
      var tmp = prev; prev = cur; cur = tmp;
    }
    return prev[b.length];
  }

  function bboxDeFeature(feature) {
    var b = [Infinity, Infinity, -Infinity, -Infinity];
    function walk(c) {
      if (typeof c[0] === "number") {
        if (c[0] < b[0]) b[0] = c[0];
        if (c[1] < b[1]) b[1] = c[1];
        if (c[0] > b[2]) b[2] = c[0];
        if (c[1] > b[3]) b[3] = c[1];
      } else {
        c.forEach(walk);
      }
    }
    if (feature && feature.geometry) walk(feature.geometry.coordinates);
    return b;
  }

  /* ---------------- Identidad visual ---------------- */
  function aplicarMarca() {
    document.title = C.appName || "GeoMetropolitano";
    if (C.appName) $("#appName").textContent = C.appName;
    if (C.appSubtitle) $(".brand-text small").textContent = C.appSubtitle;
    if (C.brandMark) $("#brandMark").textContent = C.brandMark;
    var sn = $("#panelStyleName");
    if (sn) sn.textContent = C.styleName || "Vectorial";
    var sel = $("#distritoSelector");
    if (sel) sel.setAttribute("aria-label", "Selecciona un Distrito de " + (C.appSubtitle || "Lima Metropolitana"));
  }

  /* ---------------- Selector de distritos ---------------- */
  function poblarSelector() {
    var sel = $("#distritoSelector");
    if (!sel) return;
    ordenar(DISTRITOS).forEach(function (d) {
      var opt = document.createElement("option");
      opt.value = d.u;
      opt.textContent = d.n;
      sel.appendChild(opt);
    });
    sel.addEventListener("change", function () {
      if (sel.value) setDistrito(sel.value);
    });

    // Selector de rubros (G5): opciones desde config, "ninguno" por defecto
    var rs = $("#rubroSelector");
    if (rs) {
      (C.rubros || []).forEach(function (r) {
        if (rs.querySelector('option[value="' + r.slug + '"]')) return;
        var o = document.createElement("option");
        o.value = r.slug;
        o.textContent = r.nombre;
        rs.appendChild(o);
      });
      rs.value = state.rubro;
      rs.addEventListener("change", function () { setRubro(rs.value); });
    }
  }

  /* ---------------- Buscador de distritos (autocompletado) ---------------- */
  var ALIAS_DISTRITO = {
    "cercado": "150101", "cercado de lima": "150101", "lima cercado": "150101",
    "sjl": "150132", "sjm": "150133", "vmt": "150143",
    "surco": "150140", "magdalena": "150120",
  };

  /** Puntua una coincidencia: exacta > alias > prefijo > palabra > contiene > typo. */
  function puntajeDistrito(d, q) {
    var n = normalizar(d.n);
    if (q === d.u) return 1200;
    if (ALIAS_DISTRITO[q] === d.u) return 1100;
    if (n === q) return 1000;
    if (n.indexOf(q) === 0) return 900 - Math.min(60, n.length - q.length);

    var palabras = n.split(/\s+/);
    for (var i = 0; i < palabras.length; i++) {
      if (palabras[i].indexOf(q) === 0) {
        return 820 - Math.min(60, n.length - q.length);
      }
    }

    var pos = n.indexOf(q);
    if (pos > -1) return 700 - Math.min(60, pos);

    if (q.length >= 3) {
      var mejor = distancia(q, n);
      if (q.indexOf(" ") === -1) {
        for (var j = 0; j < palabras.length; j++) {
          mejor = Math.min(mejor, distancia(q, palabras[j]));
        }
      }
      var tolerancia = Math.min(3, Math.max(1, Math.floor(q.length / 3)));
      if (mejor <= tolerancia) return 500 - mejor * 40;
    }
    return 0;
  }

  /** Devuelve hasta 8 coincidencias; sin texto, todos los distritos ordenados. */
  function sugerirDistritos(q) {
    var nq = normalizar(q);
    var lista = DISTRITOS.map(function (d) {
      return { d: d, p: nq ? puntajeDistrito(d, nq) : 1 };
    }).filter(function (x) { return x.p > 0; });

    lista.sort(function (a, b) {
      if (nq && b.p !== a.p) return b.p - a.p;
      return a.d.n.localeCompare(b.d.n, "es");
    });

    return lista.slice(0, nq ? 8 : DISTRITOS.length).map(function (x) { return x.d; });
  }

  function montarBuscador() {
    var input = $("#buscador");
    var caja = $("#buscadorSugerencias");
    if (!input || !caja) return;

    var campo = input.parentNode;
    var abierto = false;
    var activo = -1;
    var sugerencias = [];

    function marcarActivo(i) {
      activo = i;
      var items = caja.querySelectorAll(".search-suggest-item");
      for (var k = 0; k < items.length; k++) {
        var on = k === i;
        items[k].classList.toggle("is-active", on);
        items[k].setAttribute("aria-selected", on ? "true" : "false");
      }
      if (i >= 0 && items[i]) {
        input.setAttribute("aria-activedescendant", items[i].id);
        if (items[i].scrollIntoView) items[i].scrollIntoView({ block: "nearest" });
      } else {
        input.removeAttribute("aria-activedescendant");
      }
    }

    function pintar() {
      if (!sugerencias.length) {
        caja.innerHTML = '<div class="search-suggest-empty">Sin coincidencias para «' +
          esc(input.value.trim()) + '». Prueba con «San Isidro» o «Miraflores».</div>';
        caja.hidden = false;
        input.setAttribute("aria-expanded", "true");
        input.removeAttribute("aria-activedescendant");
        return;
      }

      var html = sugerencias.map(function (d, i) {
        return '<div class="search-suggest-item' + (i === activo ? " is-active" : "") +
          '" id="buscadorSug-' + esc(d.u) + '" role="option" data-index="' + i +
          '" aria-selected="' + (i === activo) + '">' +
          '<span class="search-suggest-name">' + esc(d.n) + "</span>" +
          '<span class="search-suggest-meta">Distrito</span></div>';
      }).join("");

      html += '<div class="search-suggest-foot">' +
        "<span><b>↑ ↓</b> navegar</span>" +
        "<span><b>Tab</b> completar</span>" +
        "<span><b>Enter</b> abrir</span></div>";

      caja.innerHTML = html;
      caja.hidden = false;
      input.setAttribute("aria-expanded", "true");
      marcarActivo(activo);
    }

    function actualizar() {
      sugerencias = sugerirDistritos(input.value);
      activo = (input.value.trim() && sugerencias.length) ? 0 : -1;
      pintar();
    }

    function abrir() {
      abierto = true;
      actualizar();
    }

    function cerrar() {
      abierto = false;
      activo = -1;
      caja.hidden = true;
      input.setAttribute("aria-expanded", "false");
      input.removeAttribute("aria-activedescendant");
    }

    function elegir(d) {
      if (!d) return false;
      input.value = d.n;
      cerrar();
      setDistrito(d.u);
      input.blur();
      return true;
    }

    campo.addEventListener("click", function (e) {
      if (e.target !== input && !caja.contains(e.target)) input.focus();
    });

    input.addEventListener("focus", function () {
      if (!abierto) abrir();
    });

    input.addEventListener("input", function () {
      abierto = true;
      actualizar();
    });

    input.addEventListener("keydown", function (e) {
      var k = e.key;
      if (k === "ArrowDown") {
        e.preventDefault();
        if (!abierto) { abrir(); return; }
        if (sugerencias.length) marcarActivo(Math.min(activo + 1, sugerencias.length - 1));
        return;
      }
      if (k === "ArrowUp") {
        e.preventDefault();
        if (!abierto) { abrir(); return; }
        if (sugerencias.length) marcarActivo(Math.max(activo - 1, 0));
        return;
      }
      if (k === "Enter") {
        if (!abierto) return;
        e.preventDefault();
        if (!input.value.trim() || !sugerencias.length) { cerrar(); return; }
        elegir(sugerencias[activo >= 0 ? activo : 0]);
        return;
      }
      if (k === "Tab") {
        if (!abierto || !sugerencias.length || !input.value.trim()) return;
        var d = sugerencias[activo >= 0 ? activo : 0];
        if (d) {
          e.preventDefault();
          input.value = d.n;
          cerrar();
        }
        return;
      }
      if (k === "Escape" && abierto) {
        e.preventDefault();
        cerrar();
      }
    });

    caja.addEventListener("mousedown", function (e) {
      if (e.target.closest("[data-index]")) e.preventDefault();
    });

    caja.addEventListener("click", function (e) {
      var item = e.target.closest("[data-index]");
      if (!item) return;
      elegir(sugerencias[Number(item.getAttribute("data-index"))]);
    });

    caja.addEventListener("mouseover", function (e) {
      var item = e.target.closest("[data-index]");
      if (!item) return;
      var i = Number(item.getAttribute("data-index"));
      if (i >= 0 && i !== activo) marcarActivo(i);
    });

    document.addEventListener("pointerdown", function (e) {
      if (!campo.contains(e.target)) cerrar();
    });

    input.addEventListener("blur", function () {
      setTimeout(function () {
        if (!campo.contains(document.activeElement)) cerrar();
      }, 0);
    });
  }

  /* ---------------- Selector de rubros (G5) ---------------- */
  function rubroNombre(slug) {
    var lista = C.rubros || [];
    for (var i = 0; i < lista.length; i++) {
      if (lista[i].slug === slug) return lista[i].nombre;
    }
    return slug;
  }

  function setRubro(slug) {
    var nuevo = slug || "ninguno";
    state.rubro = nuevo;
    state.satRadio = null;
    var rs = $("#rubroSelector");
    if (rs && rs.value !== nuevo) rs.value = nuevo;
    // F5: elegir un rubro es un filtro: enciende la capa de locales.
    // "ninguno" no la enciende (el mapa arranca limpio).
    if (nuevo !== "ninguno" && !state.capas.empresas) {
      state.capas.empresas = true;
      aplicarVisibilidad();
      sincronizarUI();
    }
    // F5: el rubro tambien cambia el color de las manzanas (ioc_<rubro>).
    if (state.listo) pintarCapaManzanas();
    actualizarLeyenda();
    if (!state.ubigeo) return;
    cargarEmpresas(state.ubigeo, ++state.cargaEmpresas);
  }

  /**
   * Carga (o limpia) la capa de locales segun el rubro activo.
   * "ninguno" -> 0 puntos en pantalla y sin peticion a la API.
   */
  function cargarEmpresas(ubigeo, token) {
    if (!(C.api && C.api.habilitada && C.api.empresas)) return;

    if (!ubigeo || state.rubro === "ninguno") {
      aplicarEmpresas({
        type: "FeatureCollection",
        features: [],
        ubigeo: ubigeo || null,
        rubro: state.rubro,
        criterio: "ninguno",
        total: 0,
      });
      return;
    }

    fetch(C.api.empresas(ubigeo, state.rubro))
      .then(function (r) { if (!r.ok) throw new Error("HTTP " + r.status); return r.json(); })
      .then(function (json) {
        if (token !== state.cargaEmpresas) return; // otra carga mas reciente
        aplicarEmpresas(json);
      })
      .catch(function (e) {
        if (token !== state.cargaEmpresas) return;
        console.warn("[GeoMetropolitano] locales no disponibles:", e.message);
      });
  }

  function buscarDistrito(q) {
    if (!q) return null;
    var s = String(q).toLowerCase().trim();
    for (var i = 0; i < DISTRITOS.length; i++) {
      var d = DISTRITOS[i];
      if (d.u === s || d.n.toLowerCase() === s) return d;
    }
    for (var j = 0; j < DISTRITOS.length; j++) {
      if (DISTRITOS[j].n.toLowerCase().indexOf(s) === 0) return DISTRITOS[j];
    }
    return null;
  }

  function setDistrito(ubic) {
    var d = buscarDistrito(ubic);
    if (!d) { console.warn("[GeoMetropolitano] distrito no encontrado:", ubic); return false; }

    state.ubigeo = d.u;
    state.nombre = d.n;
    var sel = $("#distritoSelector");
    if (sel && sel.value !== d.u) sel.value = d.u;
    var buscador = $("#buscador");
    if (buscador && buscador.value !== d.n) buscador.value = d.n;

    if (map.getLayer("distritos-seleccion")) {
      map.setFilter("distritos-seleccion", ["==", ["get", "ubigeo"], d.u]);
    }

    var feature = null;
    if (state.geojson && state.geojson.features) {
      for (var i = 0; i < state.geojson.features.length; i++) {
        if (state.geojson.features[i].properties.ubigeo === d.u) { feature = state.geojson.features[i]; break; }
      }
    }

    if (feature && feature.geometry) {
      var b = bboxDeFeature(feature);
      map.fitBounds([[b[0], b[1]], [b[2], b[3]]], {
        padding: { top: 90, bottom: 90, left: 90, right: 90 },
        duration: 1600,
        maxZoom: 15.4,
        essential: true,
      });
    } else {
      map.flyTo({ center: [d.lon, d.lat], zoom: 15.2, duration: 1600, essential: true });
    }

    consultarDatos(d);
    return true;
  }

  /* ---------------- Consulta de datos (F6: capas del distrito) ---------------- */
  var ESTRATOS = (C.estratos && C.estratos.colores) || ["#d73027", "#fc8d59", "#fee08b", "#91cf60", "#1a9850"];
  var PREC = (C.empresas && C.empresas.coloresPrecision) || { exacta: "#1a9850", zona: "#f0a30a", distrito: "#8a93a3" };
  var PIP_TXT = { 1: "dentro del distrito declarado", 2: "sobre el borde", 3: "en otro distrito", 4: "fuera de Lima Metropolitana" };
  // Capa de permisos (OGIT): uso general + nivel de comercio de la zonificacion.
  var USO_TXT = {
    residencial: "residencial", comercial: "comercial", industrial: "industrial",
    equipamiento: "equipamiento", recreacion: "recreacion", agricola: "agricola",
    proteccion: "proteccion", especial: "uso especial"
  };
  var PERMISO_TXT = { 0: "no permitido (uso incompatible)", 1: "permitido condicionado", 2: "permitido pleno" };

  var pop = null;

  function fc(features) {
    return { type: "FeatureCollection", features: features || [] };
  }

  function esc(s) {
    return String(s == null ? "" : s)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function emitirConsulta(payload) {
    emit(cbConsulta, payload);
    document.dispatchEvent(new CustomEvent("geometro:consulta", { detail: payload }));
  }

  function encimaDe(id) {
    var ls = map.getStyle().layers || [];
    for (var i = 0; i < ls.length; i++) {
      if (ls[i].id === id) return ls[i + 1] ? ls[i + 1].id : null;
    }
    return null;
  }

  function refDatos() {
    if (map.getLayer("distritos-seleccion")) return encimaDe("distritos-seleccion");
    return primerSimbolo() || null;
  }

  function agregar(def, ref) {
    if (ref && map.getLayer(ref)) map.addLayer(def, ref);
    else map.addLayer(def);
  }

  function limpiarPopups() {
    if (pop) { pop.remove(); pop = null; }
  }

  function abrirPopup(html, lngLat) {
    limpiarPopups();
    pop = new maplibregl.Popup({ offset: 12, maxWidth: "300px", closeOnClick: true })
      .setLngLat(lngLat)
      .setHTML(html)
      .addTo(map);
  }

  function popupEmpresa(f, lngLat) {
    var p = f.properties || {};
    var cercaLimite = p.en_limite === true || p.en_limite === 1 || p.en_limite === "1" || p.en_limite === "true";
    var badges = '<span class="badge badge-' + esc(p.precision_coord || "nd") + '">' + esc(p.precision_coord || "sin precision") + "</span>";
    if (cercaLimite) badges += '<span class="badge badge-limite">en limite (<=25 m)</span>';
    if (p.zona) badges += '<span class="badge badge-zona">' + esc(p.zona) + "</span>";
    if (p.ubigeo_geom && p.ubigeo !== p.ubigeo_geom) badges += '<span class="badge badge-otro">real: ' + esc(p.ubigeo_geom) + "</span>";
    if (p.osm_id) badges += '<span class="badge badge-osm">OSM ' + esc(p.osm_id) + "</span>";

    abrirPopup(
      '<div class="pop">' +
        "<h4>" + esc(p.nombre || "Local sin nombre") + "</h4>" +
        (p.giro_nombre ? '<div class="pop-sub">' + esc(p.giro_nombre) + "</div>" : "") +
        (p.direccion ? "<p>" + esc(p.direccion) + "</p>" : "") +
        '<div class="pop-badges">' + badges + "</div>" +
      "</div>",
      [lngLat.lng, lngLat.lat]
    );
  }

  function popupManzana(f, lngLat) {
    var p = f.properties || {};
    var pip = p.pip != null ? Number(p.pip) : 1;
    var fila = function (k, v) { return '<div class="pop-kv"><span>' + esc(k) + "</span><b>" + esc(v) + "</b></div>"; };

    var filas =
      fila("estrato", p.estrato != null ? p.estrato : "-") +
      fila("poblacion", p.n_pob != null ? p.n_pob : "-") +
      fila("hogares", p.n_hogar != null ? p.n_hogar : "-") +
      fila("ubicacion", PIP_TXT[pip] || ("pip " + pip)) +
      (p.uso_zona
        ? fila("zonificacion", p.uso_zona + (p.uso ? " (" + (USO_TXT[p.uso] || p.uso) + ")" : ""))
        : "") +
      (p.uso_comercio != null ? fila("comercio", PERMISO_TXT[p.uso_comercio] || p.uso_comercio) : "");

    var extra = "";
    if (pip > 1) extra += '<span class="badge badge-limite">pip ' + pip + "</span>";
    if (p.ubigeo && p.ubigeo_geom && p.ubigeo !== p.ubigeo_geom) {
      extra += '<span class="badge badge-otro">real: ' + esc(p.ubigeo_geom) + "</span>";
    }

    // B3 · desglose del indice de oportunidad (F4) y sus insumos (F3).
    var campo = campoOportunidad();
    var val = p[campo];
    var scoreHtml = "";
    if (typeof val === "number" && isFinite(val)) {
      var col = colorOportunidad(val);
      var etq = state.rubro !== "ninguno" ? rubroNombre(state.rubro) : "oportunidad base";
      scoreHtml = '<div class="pop-score">' +
        '<div class="pop-score-top"><span>' + esc(etq) + "</span>" +
        '<b style="color:' + col + '">' + (Math.round(val * 10) / 10) + "/100</b></div>" +
        '<div class="pop-bar"><i style="width:' + Math.max(0, Math.min(100, val)) +
        "%;background:" + col + '"></i></div>' +
        (p.confianza ? '<div class="pop-badges"><span class="badge badge-conf-' +
          esc(p.confianza) + '">confianza ' + esc(p.confianza) + "</span></div>" : "") +
        "</div>";
    }

    var drivers =
      (p.pob_densidad_km2 != null ? fila("densidad hab/km2", Math.round(p.pob_densidad_km2)) : "") +
      (p.locales_por_km2 != null ? fila("locales/km2", Math.round(p.locales_por_km2)) : "") +
      (p.idx_calidad_vivienda != null ? fila("calidad vivienda", Math.round(p.idx_calidad_vivienda)) : "") +
      (p.accesibilidad != null ? fila("accesibilidad", Math.round(p.accesibilidad) + "/100") : "") +
      (p.n_ancla_radio > 0 ? fila("anclas en 500 m", p.n_ancla_radio) : "") +
      (p.demanda != null ? fila("demanda cautiva", Math.round(p.demanda) + "/100") : "") +
      (p.alumnos_radio > 0
        ? fila("alumnos en 300 m", p.alumnos_radio + (p.n_educ_radio > 0 ? " (" + p.n_educ_radio + " cole)" : ""))
        : "") +
      (p.docentes_radio > 0 ? fila("docentes en 300 m", p.docentes_radio) : "") +
      (p.n_salud > 0 ? fila("anclas de salud", p.n_salud) : "") +
      (p.n_educacion > 0 ? fila("anclas de educacion", p.n_educacion) : "") +
      (p.n_transporte > 0 ? fila("anclas de transporte", p.n_transporte) : "") +
      (p.n_servicios > 0 ? fila("anclas de servicios", p.n_servicios) : "") +
      (p.n_ocio > 0 ? fila("anclas de ocio", p.n_ocio) : "") +
      (p.n_deporte > 0 ? fila("anclas de deporte", p.n_deporte) : "") +
      (p.n_turismo > 0 ? fila("anclas de turismo", p.n_turismo) : "") +
      (state.rubro !== "ninguno" && p["sat_" + state.rubro] != null
        ? fila("saturacion " + rubroNombre(state.rubro), Math.round(p["sat_" + state.rubro] * 100) + "%") +
          fila("descuento competencia", "-" + (Math.round(p["sat_" + state.rubro] * 300) / 10) + " pts")
        : "") +
      (state.rubro !== "ninguno" && p.dem != null && AFIN_DEMANDA[state.rubro] != null
        ? fila("bono demanda " + rubroNombre(state.rubro),
            "+" + (Math.round(12 * AFIN_DEMANDA[state.rubro] * p.dem / 10) / 10) + " pts")
        : "");

    abrirPopup(
      '<div class="pop">' +
        "<h4>Manzana " + esc(p.idmanzana || "") + "</h4>" +
        '<div class="pop-badges">' + (extra || '<span class="badge badge-exacta">pip 1</span>') + "</div>" +
        '<div style="margin-top:7px">' + filas + "</div>" +
        scoreHtml +
        (drivers ? '<div style="margin-top:7px">' + drivers + "</div>" : "") +
        '<div class="pop-sat" id="popSat"><em>Calculando entorno…</em></div>' +
        '<button type="button" class="pop-ficha-btn" data-mz="' + esc(p.idmanzana || "") +
          '" data-sec="' + esc(p.secuencia || 1) + '" data-rubro="' + esc(state.rubro) +
          '">Ver ficha completa →</button>' +
      "</div>",
      [lngLat.lng, lngLat.lat]
    );

    cargarSaturacion(p);
  }

  /** H2: el popup se inyecta dinamicamente, por eso la delegacion en document. */
  function montarBotonFicha() {
    document.addEventListener("click", function (e) {
      var b = e.target && e.target.closest ? e.target.closest(".pop-ficha-btn") : null;
      if (!b || !window.GeoFicha) return;
      var id = b.getAttribute("data-mz");
      if (!id) return;
      var rubro = b.getAttribute("data-rubro") || "ninguno";
      window.GeoFicha.abrir(id, b.getAttribute("data-sec") || 1,
        rubro === "ninguno" ? "" : rubro);
    });
  }

  /** G4/G5/H1: entorno con radio por rubro (poblacion, competidores y oportunidad). */
  function cargarSaturacion(p) {
    var id = p.idmanzana;
    if (!id || !(C.api && C.api.saturacion)) return;
    var sec = p.secuencia != null ? p.secuencia : 1;
    var marca = id + "/" + sec;
    var token = state.carga;
    var celda = document.getElementById("popSat");
    if (celda) celda.setAttribute("data-mz", marca);

    fetch(C.api.saturacion(id, sec, state.rubro))
      .then(function (r) { if (!r.ok) throw new Error("HTTP " + r.status); return r.json(); })
      .then(function (sat) {
        if (token !== state.carga) return;
        state.satRadio = sat && sat.ok && sat.radio_origen === "rubro"
          ? { m: sat.radio_m, rubro: state.rubro }
          : null;
        actualizarLeyenda();
        var el = document.getElementById("popSat");
        if (!el || !el.isConnected || el.getAttribute("data-mz") !== marca) return;
        el.innerHTML = htmlSaturacion(sat);
      })
      .catch(function () {
        var el = document.getElementById("popSat");
        if (el && el.isConnected && el.getAttribute("data-mz") === marca) {
          el.innerHTML = '<span class="nota">Entorno no disponible</span>';
        }
      });
  }

  function htmlSaturacion(sat) {
    if (!sat || !sat.ok || !sat.entorno) return '<span class="nota">Sin datos del entorno</span>';
    var e = sat.entorno;
    var c = sat.competencia || {};
    var r = sat.ratio || {};
    var fila = function (k, v) { return '<div class="pop-kv"><span>' + esc(k) + "</span><b>" + esc(v) + "</b></div>"; };

    var comp = c.locales != null ? c.locales : "-";
    if (c.locales_rubro != null) comp += " (" + c.locales_rubro + " del rubro)";

    var html =
      '<div class="pop-tit">Entorno de ' + esc(sat.radio_m) + " m</div>" +
      fila("poblacion", e.poblacion) +
      fila("manzanas", e.manzanas) +
      fila("hogares", e.hogares) +
      fila("competidores", comp);

    if (r.locales_cada_1000 != null) {
      html += fila("locales / 1000 hab", r.locales_cada_1000 + " (Lima " + r.media_lima_1000 + ")");
    }
    if (r.oportunidad) {
      html += '<div class="pop-badges"><span class="badge badge-opp-' + esc(r.oportunidad) +
        '">Oportunidad ' + esc(r.oportunidad) + "</span></div>";
    }
    return html;
  }

  function alClickMapa(e) {
    if (map.getLayer("empresas-punto")) {
      var emp = map.queryRenderedFeatures(e.point, { layers: ["empresas-punto"] });
      if (emp.length) { popupEmpresa(emp[0], e.lngLat); return; }
    }
    if (map.getLayer("manzanas-relleno")) {
      var mz = map.queryRenderedFeatures(e.point, { layers: ["manzanas-relleno"] });
      if (mz.length) { popupManzana(mz[0], e.lngLat); return; }
    }
    if (map.getLayer("distritos-relleno")) {
      var dz = map.queryRenderedFeatures(e.point, { layers: ["distritos-relleno"] });
      if (dz.length) {
        var u = dz[0].properties && dz[0].properties.ubigeo;
        if (u && u !== state.ubigeo) setDistrito(u);
      }
    }
  }

  function montarEventosDatos() {
    if (!state.evtClick) {
      state.evtClick = true;
      map.on("click", alClickMapa);
    }
    if (state.evtHover) return;
    var hay = ["empresas-punto", "manzanas-relleno"].some(function (id) { return map.getLayer(id); });
    if (!hay) return;
    state.evtHover = true;
    ["empresas-punto", "manzanas-relleno"].forEach(function (id) {
      if (!map.getLayer(id)) return;
      map.on("mouseenter", id, function () { map.getCanvas().style.cursor = "pointer"; });
      map.on("mouseleave", id, function () { map.getCanvas().style.cursor = ""; });
    });
  }

  /* ---------------- Oportunidad comercial (F4/F5) ---------------- */
  /** Propiedad que se pinta: ioc_<rubro> si hay filtro, si no ioc_base. */
  function campoOportunidad() {
    return state.rubro && state.rubro !== "ninguno" ? "ioc_" + state.rubro : "ioc_base";
  }

  function escalaOportunidad() {
    return (C.ioc && C.ioc.escala) || [[0, "#d73027"], [100, "#1a9850"]];
  }

  /** Color de un valor 0-100 (tramo superior de la escala). */
  function colorOportunidad(v) {
    var es = escalaOportunidad();
    for (var i = es.length - 1; i >= 0; i--) {
      if (v >= es[i][0]) return es[i][1];
    }
    return es[0][1];
  }

  /** Expresion MapLibre: color por valor numerico; gris si no hay dato. */
  function expresionColorManzanas() {
    var campo = campoOportunidad();
    var es = escalaOportunidad();
    var stops = [];
    for (var i = 0; i < es.length; i++) { stops.push(es[i][0]); stops.push(es[i][1]); }
    return [
      "case",
      ["==", ["typeof", ["get", campo]], "number"],
      ["interpolate", ["linear"], ["get", campo]].concat(stops),
      (C.ioc && C.ioc.colorBase) || "#c9ccd3",
    ];
  }

  /**
   * H2 · El switch "Manzanas por oportunidad" apaga el COLOR, no la capa.
   * Con visibility:none la manzana deja de ser consultable y no se podria
   * clicar (medido: queryRenderedFeatures devuelve 0). Con fill-opacity:0 la
   * geometria sigue en el indice de hit-testing (devuelve 1), asi que el mapa
   * queda limpio y el clic sigue abriendo el popup. El borde se queda sutil.
   */
  function pintarCapaManzanas() {
    var encendido = !!state.capas.manzanas;
    if (map.getLayer("manzanas-relleno")) {
      var op = encendido ? ((C.ioc && C.ioc.opacidad) || (C.estratos && C.estratos.opacidad) || 0.68) : 0;
      if (map.getPaintProperty("manzanas-relleno", "fill-opacity") !== op) {
        map.setPaintProperty("manzanas-relleno", "fill-opacity", op);
      }
      map.setPaintProperty("manzanas-relleno", "fill-color", expresionColorManzanas());
      if (map.getLayoutProperty("manzanas-relleno", "visibility") !== "visible") {
        map.setLayoutProperty("manzanas-relleno", "visibility", "visible");
      }
    }
    if (map.getLayer("manzanas-borde")) {
      var ln = encendido ? 1 : 0.25;
      if (map.getPaintProperty("manzanas-borde", "line-opacity") !== ln) {
        map.setPaintProperty("manzanas-borde", "line-opacity", ln);
      }
      if (map.getLayoutProperty("manzanas-borde", "visibility") !== "visible") {
        map.setLayoutProperty("manzanas-borde", "visibility", "visible");
      }
    }
  }

  function asegurarCapasDatos() {
    if (!map.getSource("manzanas-fc")) map.addSource("manzanas-fc", { type: "geojson", data: fc() });
    if (!map.getSource("empresas-fc")) map.addSource("empresas-fc", { type: "geojson", data: fc() });

    if (!map.getLayer("manzanas-relleno")) {
      agregar({
        id: "manzanas-relleno",
        type: "fill",
        source: "manzanas-fc",
        paint: {
          "fill-color": expresionColorManzanas(),
          "fill-opacity": (C.ioc && C.ioc.opacidad) || (C.estratos && C.estratos.opacidad) || 0.68,
        },
      }, refDatos());
    }

    if (!map.getLayer("manzanas-borde")) {
      agregar({
        id: "manzanas-borde",
        type: "line",
        source: "manzanas-fc",
        paint: {
          "line-color": "rgba(44,49,63,0.45)",
          "line-width": ["interpolate", ["linear"], ["zoom"], 12, 0.4, 16, 1],
        },
      }, map.getLayer("manzanas-relleno") ? encimaDe("manzanas-relleno") : refDatos());
    }

    if (!map.getLayer("empresas-punto")) {
      var r = (C.empresas && C.empresas.radio) || [3, 6.5];
      agregar({
        id: "empresas-punto",
        type: "circle",
        source: "empresas-fc",
        paint: {
          "circle-radius": ["interpolate", ["linear"], ["zoom"], 11, r[0], 16, r[1]],
          "circle-color": [
            "match", ["get", "precision_coord"],
            "exacta", PREC.exacta, "zona", PREC.zona, "distrito", PREC.distrito,
            "#8a93a3",
          ],
          "circle-stroke-width": 1.1,
          "circle-stroke-color": "#ffffff",
          "circle-opacity": 0.92,
        },
      }, map.getLayer("manzanas-borde") ? encimaDe("manzanas-borde") : refDatos());
    }

    pintarCapaManzanas();
    if (map.getLayer("empresas-punto")) {
      map.setLayoutProperty("empresas-punto", "visibility", state.capas.empresas ? "visible" : "none");
    }

    montarEventosDatos();
  }

  function actualizarLeyenda() {
    var el = $("#panelDatos");
    if (!el) return;
    var mz = state.manzanas;
    var em = state.empresas;
    if (!mz && !em) { el.hidden = true; return; }

    el.hidden = false;
    if ($("#datosNombre")) $("#datosNombre").textContent = state.nombre || "—";
    if ($("#datosManzanas")) $("#datosManzanas").textContent = mz && mz.total != null ? mz.total : "—";
    if ($("#datosEmpresas")) $("#datosEmpresas").textContent = em && em.total != null ? em.total : "—";

    var ul = $("#leyendaEstratos");
    if (ul) {
      var es = escalaOportunidad();
      var campo = campoOportunidad();
      var conteo = es.map(function () { return 0; });
      var feats = (mz && mz.features) || [];
      for (var i = 0; i < feats.length; i++) {
        var v = feats[i].properties ? feats[i].properties[campo] : null;
        if (typeof v === "number" && isFinite(v)) {
          var idx = 0;
          for (var k = es.length - 1; k >= 0; k--) { if (v >= es[k][0]) { idx = k; break; } }
          conteo[idx]++;
        }
      }
      var html = "";
      for (var j = 0; j < es.length; j++) {
        var etiqueta = j < es.length - 1 ? es[j][0] + "-" + (es[j + 1][0] - 1) : es[j][0] + "+";
        html += "<li><i style=\"background:" + es[j][1] + "\"></i>" +
          "<span>" + etiqueta + "</span><b>" + conteo[j] + "</b></li>";
      }
      ul.innerHTML = html;
    }
    if ($("#leyendaTitulo")) {
      $("#leyendaTitulo").textContent = state.rubro !== "ninguno"
        ? "Oportunidad · " + rubroNombre(state.rubro)
        : "Oportunidad comercial (0-100)";
    }
    renderTopOportunidades();

    var notas = [];
    if (em && em.rubro && em.rubro !== "ninguno") {
      notas.push("rubro " + rubroNombre(em.rubro) + (em.criterio ? " · " + em.criterio : ""));
    }
    if (em && em.criterio === "ninguno") {
      notas.push("sin rubro seleccionado: 0 locales en pantalla");
    }
    if (state.satRadio && state.satRadio.m !== 400) {
      notas.push("radio del entorno " + state.satRadio.m + " m (" + rubroNombre(state.satRadio.rubro) + ")");
    }
    if (mz && mz.features) {
      var fuera = 0;
      for (var j = 0; j < mz.features.length; j++) {
        var mp = mz.features[j].properties || {};
        if (mp.pip != null && Number(mp.pip) > 1) fuera++;
      }
      if (fuera) notas.push(fuera + " manzana" + (fuera === 1 ? "" : "s") + " en el borde o fuera del distrito declarado");
    }
    if (em && em.features) {
      var lim = 0;
      for (var k = 0; k < em.features.length; k++) {
        var ep = em.features[k].properties || {};
        if (ep.en_limite === true || ep.en_limite === 1 || ep.en_limite === "1" || ep.en_limite === "true") lim++;
      }
      if (lim) notas.push(lim + " local" + (lim === 1 ? "" : "es") + " a 25 m o menos del limite");
    }
    if ($("#datosNotas")) {
      $("#datosNotas").innerHTML = notas.map(function (t) {
        return '<span class="nota">' + esc(t) + "</span>";
      }).join("");
    }
  }

  /** B4 · Ranking de oportunidades del distrito para el rubro activo. */
  function renderTopOportunidades() {
    var el = $("#topOportunidades");
    if (!el) return;
    var mz = state.manzanas;
    var feats = (mz && mz.features) || [];
    var campo = campoOportunidad();
    var top = [];
    for (var i = 0; i < feats.length; i++) {
      var p = feats[i].properties || {};
      var v = p[campo];
      if (typeof v === "number" && isFinite(v)) top.push({ f: feats[i], v: v, p: p });
    }
    if (!top.length) { el.innerHTML = ""; return; }
    top.sort(function (a, b) { return b.v - a.v; });
    top = top.slice(0, 5);

    var titulo = state.rubro !== "ninguno"
      ? "Top 5 · " + rubroNombre(state.rubro)
      : "Top 5 oportunidades";
    var html = '<div class="top-tit">' + esc(titulo) + '</div><ol class="top-lista">';
    for (var j = 0; j < top.length; j++) {
      var t = top[j];
      html += '<li><button type="button" data-i="' + j + '">' +
        '<span class="top-id">Mzna ' + esc(t.p.idmanzana || "—") + "</span>" +
        '<span class="top-e">E' + esc(t.p.estrato != null ? t.p.estrato : "—") + "</span>" +
        '<b style="color:' + colorOportunidad(t.v) + '">' +
        (Math.round(t.v * 10) / 10) + "</b>" +
        "</button></li>";
    }
    html += "</ol>";
    el.innerHTML = html;

    Array.prototype.forEach.call(el.querySelectorAll("button[data-i]"), function (b) {
      b.onclick = function () {
        var t = top[+b.getAttribute("data-i")];
        if (!t) return;
        var bb = bboxDeFeature(t.f);
        if (bb[0] !== Infinity) {
          map.fitBounds([[bb[0], bb[1]], [bb[2], bb[3]]],
            { padding: 80, maxZoom: 17, duration: 600 });
        }
      };
    });
  }

  function aplicarManzanas(json) {
    if (!state.listo) return;
    asegurarCapasDatos();
    if (!map.getSource("manzanas-fc")) return;
    state.manzanas = json && json.features ? json : null;
    map.getSource("manzanas-fc").setData(state.manzanas || fc());
    actualizarLeyenda();
  }

  function aplicarEmpresas(json) {
    if (!state.listo) return;
    asegurarCapasDatos();
    if (!map.getSource("empresas-fc")) return;
    state.empresas = json && json.features ? json : null;
    map.getSource("empresas-fc").setData(state.empresas || fc());
    actualizarLeyenda();
  }

  function limpiarDatos() {
    state.manzanas = null;
    state.empresas = null;
    if (map.getSource("manzanas-fc")) map.getSource("manzanas-fc").setData(fc());
    if (map.getSource("empresas-fc")) map.getSource("empresas-fc").setData(fc());
    actualizarLeyenda();
  }

  function consultarDatos(distrito) {
    var payload = { ubigeo: distrito.u, nombre: distrito.n };
    var token = ++state.carga;
    limpiarPopups();

    if (!(C.api && C.api.habilitada && C.api.manzanas)) {
      limpiarDatos();
      emitirConsulta(payload);
      return;
    }

    fetch(C.api.manzanas(distrito.u))
      .then(function (r) { if (!r.ok) throw new Error("HTTP " + r.status); return r.json(); })
      .then(function (json) {
        if (token !== state.carga) return; // respuesta de un distrito anterior
        payload.datos = json;
        aplicarManzanas(json);
        emitirConsulta(payload);
      })
      .catch(function (e) {
        if (token !== state.carga) return;
        console.warn("[GeoMetropolitano] endpoint no disponible:", e.message);
        emitirConsulta(payload);
      });

    if (C.api.empresas) {
      cargarEmpresas(distrito.u, ++state.cargaEmpresas);
    }
  }

  /* ---------------- Capa de distritos ---------------- */
  function expRangos() {
    var r = C.rangos || {};
    var prop = r.propiedad || "valor";
    var escala = r.escala || [];
    if (escala.length < 2) return r.colorBase || "rgba(44,49,63,0.06)";
    var rampa = ["interpolate", ["linear"], ["get", prop]];
    escala.forEach(function (p) { rampa.push(p[0], p[1]); });
    // "has" es booleano valido: la capa se colorea sola cuando tu backend
    // entregue la propiedad numerica en cada feature.
    return ["case", ["has", prop], rampa, r.colorBase || "rgba(44,49,63,0.06)"];
  }

  function expOpacidadRangos() {
    var r = C.rangos || {};
    var prop = r.propiedad || "valor";
    return ["case", ["has", prop], (r.opacidadRangos || 0.55), 1];
  }

  function cargarDistritos() {
    fetch(C.distritosGeoJSON)
      .then(function (r) { if (!r.ok) throw new Error("HTTP " + r.status); return r.json(); })
      .then(function (geojson) {
        if (!geojson || !geojson.features || !geojson.features.length) return;
        state.geojson = geojson;

        if (!map.getSource("distritos-fc")) {
          map.addSource("distritos-fc", { type: "geojson", data: geojson });
        }
        // Los distritos van bajo los edificios y bajo las etiquetas
        var before = map.getLayer("building")
          ? "building"
          : (map.getLayer("edificios-3d") ? "edificios-3d" : primerSimbolo());

        if (!map.getLayer("distritos-relleno")) {
          map.addLayer({
            id: "distritos-relleno",
            type: "fill",
            source: "distritos-fc",
            paint: {
              "fill-color": expRangos(),
              "fill-opacity": expOpacidadRangos(),
            },
          }, before);
        }

        if (!map.getLayer("distritos-linea")) {
          map.addLayer({
            id: "distritos-linea",
            type: "line",
            source: "distritos-fc",
            paint: {
              "line-color": COL.tinta,
              "line-width": ["interpolate", ["linear"], ["zoom"], 9, 0.6, 13, 1.2],
              "line-opacity": 0.55,
              "line-dasharray": [3, 2],
            },
          }, before);
        }

        if (!map.getLayer("distritos-seleccion")) {
          map.addLayer({
            id: "distritos-seleccion",
            type: "fill",
            source: "distritos-fc",
            filter: ["==", ["get", "ubigeo"], "__ninguno__"],
            paint: {
              "fill-color": COL.acento,
              "fill-opacity": 0.08,
              "fill-outline-color": COL.acento,
            },
          }, before);
        }

        // Verificacion: MapLibre puede rechazar una capa sin lanzar excepcion
        var faltan = ["distritos-relleno", "distritos-linea", "distritos-seleccion"]
          .filter(function (id) { return !map.getLayer(id); });
        if (faltan.length) throw new Error("capas rechazadas: " + faltan.join(", "));

        if (state.ubigeo) {
          map.setFilter("distritos-seleccion", ["==", ["get", "ubigeo"], state.ubigeo]);
        }
        aplicarVisibilidad();
      })
      .catch(function (e) {
        // Sin archivo de limites: la capa queda desactivada sin romper nada
        state.capas.distritos = false;
        var btn = document.querySelector('.layer-row[data-layer="distritos"]');
        if (btn) { btn.disabled = true; btn.setAttribute("aria-pressed", "false"); btn.title = "Sin archivo de limites (data/lima.geojson)"; }
        console.info("[GeoMetropolitano] capa de distritos no disponible:", e.message);
      });
  }

  /* ---------------- Edificios 3D ---------------- */
  /**
   * Detecta la fuente vectorial base y su capa de edificios. Los estilos
   * openmaptiles la exponen como "openmaptiles"/"carto" con source-layer
   * "building"; el Voyager actual de CARTO usa el source "protomaps" y
   * source-layer "buildings". Se resuelve por el nombre de la capa base.
   */
  function fuenteEdificios() {
    var style = map.getStyle();
    var sources = (style && style.sources) || {};
    var layers = (style && style.layers) || [];
    var candidatos = ["carto", "openmaptiles", "protomaps"];
    for (var i = 0; i < candidatos.length; i++) {
      if (sources[candidatos[i]]) {
        return { source: candidatos[i], capa: capaEdificios(layers, candidatos[i]) };
      }
    }
    var id = Object.keys(sources).filter(function (k) {
      return sources[k] && sources[k].type === "vector";
    })[0];
    return id ? { source: id, capa: capaEdificios(layers, id) } : null;
  }

  function capaEdificios(layers, source) {
    for (var i = 0; i < layers.length; i++) {
      var l = layers[i];
      if (l.source === source && l["source-layer"] && /building/i.test(l["source-layer"])) {
        return l["source-layer"];
      }
    }
    return "building";
  }

  function primerSimbolo() {
    var layers = map.getStyle().layers || [];
    for (var i = 0; i < layers.length; i++) {
      var l = layers[i];
      if (l.type === "symbol" && l.layout && l.layout["text-field"]) return l.id;
    }
    return undefined;
  }

  function addEdificios3D() {
    var fte = fuenteEdificios();
    if (!fte) { console.warn("[GeoMetropolitano] fuente vectorial de edificios no encontrada"); return; }
    var src = fte.source;
    var capaFuente = fte.capa;
    if (map.getLayer("edificios-3d")) return;

    var t = (C.edificios && C.edificios.tresD) || {};
    var sombraCfg = (C.edificios && C.edificios.sombra) || {};
    var escala = ["interpolate", ["linear"], ["coalesce", ["get", "render_height"], 0]];
    var puntos = (t.escala && t.escala.length >= 2)
      ? t.escala
      : [[0, "#f1f1f0"], [15, "#e3e3e2"], [40, "#d1d1d0"], [80, "#bebebd"]];
    puntos.forEach(function (p) { escala.push(p[0], p[1]); });

    // Sombra al suelo: va primero para quedar por debajo de la extrusion
    if (!map.getLayer("edificios-sombra")) {
      map.addLayer({
        id: "edificios-sombra",
        type: "fill",
        source: src,
        "source-layer": capaFuente,
        minzoom: C.buildingsMinZoom || 15,
        filter: ["!=", ["get", "hide_3d"], true],
        paint: {
          "fill-color": sombraCfg.color || "#2f3642",
          "fill-opacity": typeof sombraCfg.opacidad === "number" ? sombraCfg.opacidad : 0.16,
          "fill-translate": sombraCfg.desplazamiento || [7, 7],
          "fill-translate-anchor": "viewport",
        },
      }, primerSimbolo());
    }

    map.addLayer({
      id: "edificios-3d",
      type: "fill-extrusion",
      source: src,
      "source-layer": capaFuente,
      minzoom: C.buildingsMinZoom || 15,
      filter: ["!=", ["get", "hide_3d"], true],
      paint: {
        "fill-extrusion-color": escala,
        "fill-extrusion-height": [
          "interpolate", ["linear"], ["zoom"],
          15, 0,
          15.6, ["coalesce", ["get", "render_height"], 8],
        ],
        "fill-extrusion-base": [
          "interpolate", ["linear"], ["zoom"],
          15, 0,
          15.6, ["coalesce", ["get", "render_min_height"], 0],
        ],
        "fill-extrusion-opacity": typeof t.opacidad === "number" ? t.opacidad : 1,
        "fill-extrusion-vertical-gradient": true,
      },
    }, primerSimbolo());
  }

  /* ---- 2D: gris neutro translucido para que no tape los estratos ---- */
  function pintar(id, prop, valor) {
    if (!map.getLayer(id)) return;
    var actual;
    try { actual = map.getPaintProperty(id, prop); } catch (e) { return; }
    // Sin esta comparacion setPaintProperty -> styledata -> pintar en bucle
    if (JSON.stringify(actual) === JSON.stringify(valor)) return;
    try { map.setPaintProperty(id, prop, valor); } catch (e) { /* propiedad no soportada */ }
  }

  function pintarEdificios2D() {
    var d = (C.edificios && C.edificios.dosD) || {};
    var ini = typeof d.transparenteEn === "number" ? d.transparenteEn : 13;
    var fin = typeof d.opacoEn === "number" ? d.opacoEn : 16;
    var rampa = function (max) { return ["interpolate", ["linear"], ["zoom"], ini, 0, fin, max]; };

    pintar("building", "fill-color", d.color || "#e9e7e1");
    pintar("building", "fill-opacity", rampa(typeof d.opacidad === "number" ? d.opacidad : 0.55));
    pintar("building-top", "fill-color", d.colorTop || "#f5f3ef");
    pintar("building-top", "fill-opacity", rampa(typeof d.opacidadTop === "number" ? d.opacidadTop : 0.72));
    pintar("building-top", "fill-outline-color", d.borde || "#cfcbc6");
  }

  function aplicarEdificios() {
    // "Edificios" manda sobre ambas capas: el 2D plana y la extrusion 3D
    var ver3D = state.threeD && state.capas.edificios;
    var ver2D = !state.threeD && state.capas.edificios;

    ["building", "building-top"].forEach(function (id) {
      if (map.getLayer(id)) map.setLayoutProperty(id, "visibility", ver2D ? "visible" : "none");
    });
    ["edificios-3d", "edificios-sombra"].forEach(function (id) {
      if (map.getLayer(id)) map.setLayoutProperty(id, "visibility", ver3D ? "visible" : "none");
    });
  }

  function toggle3D(on, opts) {
    var activar = typeof on === "boolean" ? on : !state.threeD;
    state.threeD = activar;
    opts = opts || {};

    var destino = activar
      ? {
          pitch: C.pitch3D || 55,
          bearing: C.bearing3D || -18,
          zoom: map.getZoom() < (C.buildingsMinZoom || 15) ? (C.buildingsMinZoom || 15) + 0.3 : map.getZoom(),
        }
      : { pitch: 0, bearing: 0 };

    if (opts.inmediato) {
      map.jumpTo(destino);
    } else {
      map.easeTo(Object.assign(destino, { duration: 900, essential: true }));
    }

    try {
      map.setLight(activar ? (C.light3D || {}) : (C.lightDefault || { intensity: 0.35 }));
    } catch (e) { /* versiones sin setLight */ }

    aplicarEdificios();
    sincronizarUI();
  }

  /* ---------------- Visibilidad general ---------------- */
  function aplicarVisibilidad() {
    if (!state.listo) return;

    // Etiquetas de la base
    state.simbolos.forEach(function (id) {
      if (map.getLayer(id)) map.setLayoutProperty(id, "visibility", state.capas.etiquetas ? "visible" : "none");
    });

    // Distritos
    ["distritos-relleno", "distritos-linea", "distritos-seleccion"].forEach(function (id) {
      if (map.getLayer(id)) map.setLayoutProperty(id, "visibility", state.capas.distritos ? "visible" : "none");
    });

    // Datos del distrito (F6/H2): el switch apaga el color, no la capa
    pintarCapaManzanas();
    if (map.getLayer("empresas-punto")) {
      map.setLayoutProperty("empresas-punto", "visibility", state.capas.empresas ? "visible" : "none");
    }

    aplicarEdificios();
  }

  function setCapa(nombre, visible) {
    if (!(nombre in state.capas)) return false;
    state.capas[nombre] = !!visible;
    aplicarVisibilidad();
    sincronizarUI();
    return true;
  }

  /* ---------------- UI ---------------- */
  function sincronizarUI() {
    $all(".layer-row").forEach(function (btn) {
      if (btn.disabled) return;
      var n = btn.getAttribute("data-layer");
      btn.setAttribute("aria-pressed", state.capas[n] ? "true" : "false");
    });
    var b3 = $("#btn-3d");
    if (b3) {
      b3.setAttribute("aria-pressed", state.threeD ? "true" : "false");
      b3.title = state.threeD
        ? "Vista 3D activada: volver a vista plana"
        : "Activar vista 3D (edificios con volumen)";
    }
  }

  function montarControles() {
    map.addControl(new maplibregl.NavigationControl({ visualizePitch: true, showCompass: true }), "top-right");
    map.addControl(new maplibregl.ScaleControl({ maxWidth: 110, unit: "metric" }), "bottom-left");
    map.addControl(new maplibregl.AttributionControl({
      compact: true,
      customAttribution: "Analisis territorial de Lima Metropolitana",
    }), "bottom-right");
  }

  // Paneles propios (no usan el layout de controles de MapLibre)
  function montarPaneles() {
    $all(".layer-row").forEach(function (btn) {
      btn.addEventListener("click", function () {
        if (btn.disabled) return;
        var n = btn.getAttribute("data-layer");
        setCapa(n, !state.capas[n]);
      });
    });

    var b3 = $("#btn-3d");
    if (b3) b3.addEventListener("click", function () { toggle3D(); });
  }

  /* ---------------- Estado de carga ---------------- */
  function mostrarEstado(modo, texto) {
    var el = $("#mapStatus");
    if (!el) return;
    if (modo === "oculto") {
      el.classList.add("fadeout");
      setTimeout(function () { el.hidden = true; el.classList.remove("fadeout", "error"); }, 380);
      return;
    }
    el.hidden = false;
    el.classList.toggle("error", modo === "error");
    if (texto) $("#mapStatusText").textContent = texto;
  }

  /* ---------------- Mapa ---------------- */
  if (!window.maplibregl) {
    mostrarEstado("error", "No se pudo cargar MapLibre GL. Verifica tu conexion a internet.");
    return;
  }

  var map = new maplibregl.Map({
    container: "map",
    style: usedFallback ? C.styleFallback : C.style,
    center: C.center || [-77.0428, -12.0464],
    zoom: typeof C.zoom === "number" ? C.zoom : 11,
    minZoom: C.minZoom || 10,
    maxZoom: C.maxZoom || 18,
    maxPitch: C.maxPitch || 60,
    maxBounds: C.maxBounds || undefined,
    pitch: 0,
    bearing: 0,
    antialias: true,
    attributionControl: false,
    renderWorldCopies: false,
  });

  function listo() {
    if (state.listo) return;
    styleReady = true;
    state.listo = true;

    state.simbolos = (map.getStyle().layers || [])
      .filter(function (l) { return l.type === "symbol"; })
      .map(function (l) { return l.id; });

    cargarDistritos();
    addEdificios3D();
    pintarEdificios2D();
    montarEventosDatos();
    aplicarVisibilidad();
    sincronizarUI();
    mostrarEstado("oculto");
  }

  map.on("load", listo);
  // Tras un cambio de estilo se re-aplican las capas propias
  map.on("styledata", function () {
    if (styleReady && !state.listo) listo();
    else if (state.listo) pintarEdificios2D(); // si no cambia nada, no dispara de nuevo
  });

  map.on("error", function (e) {
    var msg = (e && e.error && e.error.message) || "";
    var esDeEstilo = !e.sourceId && !e.tile && /style|fetch|network|json|parse|unexpected/i.test(msg);
    if (!styleReady && esDeEstilo && !usedFallback) {
      usedFallback = true;
      console.warn("[GeoMetropolitano] estilo principal no disponible, usando respaldo:", msg);
      mostrarEstado("cargando", "Cargando mapa (respaldo)...");
      map.setStyle(C.styleFallback);
      return;
    }
    if (!styleReady && esDeEstilo) {
      mostrarEstado("error", "No se pudo cargar el mapa base. Revisa tu conexion e intenta de nuevo.");
      return;
    }
    if (msg) console.warn("[GeoMetropolitano] error del mapa:", msg);
  });

  setTimeout(function () {
    if (!styleReady) {
      mostrarEstado("error", "El mapa base tarda demasiado en responder. Revisa tu conexion.");
    }
  }, 15000);

  /* ---------------- Eventos de camara (stub analitico) ---------------- */
  map.on("moveend", debounce(function () {
    var b = map.getBounds();
    var payload = {
      bbox: [b.getWest(), b.getSouth(), b.getEast(), b.getNorth()],
      zoom: Math.round(map.getZoom() * 100) / 100,
      center: [map.getCenter().lng, map.getCenter().lat],
    };
    emit(cbViewport, payload);
    document.dispatchEvent(new CustomEvent("geometro:viewport", { detail: payload }));
  }, 250));

  /* ---------------- Arranque ---------------- */
  aplicarMarca();
  poblarSelector();
  montarBuscador();
  montarControles();
  montarPaneles();
  montarBotonFicha();
  mostrarEstado("cargando", "Cargando mapa...");

  /* ---------------- API publica ---------------- */
  window.GeoMetropolitano = {
    version: "1.0.0",
    map: map,
    config: C,
    setDistrito: setDistrito,
    toggle3D: toggle3D,
    is3D: function () { return state.threeD; },
    setCapa: setCapa,
    getCapa: function (n) { return state.capas[n]; },
    getSeleccion: function () { return state.ubigeo; },
    getManzanas: function () { return state.manzanas; },
    getEmpresas: function () { return state.empresas; },
    getCapas: function () { return state.capas; },
    setRubro: setRubro,
    getRubro: function () { return state.rubro; },
    getNombreRubro: function () { return rubroNombre(state.rubro); },
    abrirFicha: function (id, sec, rubro) {
      return window.GeoFicha
        ? window.GeoFicha.abrir(id, sec || 1, rubro || "")
        : Promise.reject(new Error("GeoFicha no cargado"));
    },
    onViewportChange: function (cb) {
      cbViewport.push(cb);
      return function () { var i = cbViewport.indexOf(cb); if (i > -1) cbViewport.splice(i, 1); };
    },
    onConsulta: function (cb) {
      cbConsulta.push(cb);
      return function () { var i = cbConsulta.indexOf(cb); if (i > -1) cbConsulta.splice(i, 1); };
    },
  };
})();
