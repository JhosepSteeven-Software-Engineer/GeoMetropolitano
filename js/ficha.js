/* =========================================================
   GeoMetropolitano · Ficha del lugar (H2)
   ---------------------------------------------------------
   Un unico payload de `api/?action=ficha` alimenta el modal del mapa
   y la pagina imprimible `ficha.html`. El mismo HTML se usa para
   "Imprimir / guardar PDF" (css/ficha.css trae @media print).
   ========================================================= */
(function (global) {
  "use strict";

  var C = global.GEOMETRO_CONFIG || {};
  var ULTIMA = null;

  function esc(v) {
    return String(v === null || v === undefined ? "" : v)
      .replace(/&/g, "&amp;").replace(/</g, "&lt;")
      .replace(/>/g, "&gt;").replace(/"/g, "&quot;");
  }
  function fmt(v, dec) {
    if (v === null || v === undefined || v === "" || !isFinite(Number(v))) return "—";
    var d = dec || 0;
    return Number(v).toLocaleString("es-PE", {
      minimumFractionDigits: d, maximumFractionDigits: d,
    });
  }
  function fila(k, v) {
    return '<div class="ficha-kv"><span>' + esc(k) + "</span><b>" + esc(v) + "</b></div>";
  }
  function tabla(cols, rows, cls) {
    var h = '<table class="ficha-tabla' + (cls ? " " + cls : "") + '"><thead><tr>';
    cols.forEach(function (c) { h += "<th>" + esc(c) + "</th>"; });
    h += "</tr></thead><tbody>";
    rows.forEach(function (r) {
      h += "<tr" + (r.cls ? ' class="' + esc(r.cls) + '"' : "") + ">";
      r.c.forEach(function (v) { h += "<td>" + esc(v) + "</td>"; });
      h += "</tr>";
    });
    return h + "</tbody></table>";
  }
  function seccion(n, titulo, cuerpo) {
    return '<section class="ficha-secc"><h3><em>' + n + "</em> " + esc(titulo) +
      "</h3>" + cuerpo + "</section>";
  }

  /** Render puro: devuelve HTML, sin depender de donde se monte. */
  function render(d) {
    var f = d.ficha || {};
    var ioc = f.ioc || {};
    var dem = f.demanda || {};
    var acc = f.accesibilidad || {};
    var uso = f.uso || {};
    var ent = d.entorno || {};
    var ratio = ent.ratio || {};
    var comp = ent.competencia || {};
    var entorno = ent.entorno || {};
    var cmp = d.comparacion || {};
    var h = "";

    h += '<div class="ficha-resumen">' +
      '<div class="ficha-go"><span>Oportunidad ' + esc(d.rubro || "base") +
        '</span><b>' + fmt(d.rubro && ioc.por_rubro[d.rubro]
          ? ioc.por_rubro[d.rubro].ioc : ioc.base, 1) + '<small>/100</small></b></div>' +
      '<div><span>Indice base</span><b>' + fmt(ioc.base, 1) + "</b></div>" +
      '<div><span>Demanda cautiva</span><b>' + fmt(dem.percentil, 1) + "</b></div>" +
      '<div><span>Accesibilidad</span><b>' + fmt(acc.percentil, 1) + "</b></div>" +
      "</div>";

    h += seccion("1", "Localización y población",
      '<div class="ficha-cols">' +
      fila("Distrito", f.distrito || "—") +
      fila("Ubigeo declarado / real", (f.ubigeo || "—") + " / " + (f.ubigeo_geom || "—")) +
      fila("Estrato", f.estrato ? "E" + f.estrato : "—") +
      fila("Centroide", f.centro ? fmt(f.centro.lat, 5) + ", " + fmt(f.centro.lng, 5) : "—") +
      fila("Área", fmt(f.area_km2, 4) + " km²") +
      fila("Población (CPV 2017)", fmt(f.poblacion)) +
      fila("Hogares", fmt(f.hogares)) +
      fila("Viviendas", fmt(f.viviendas)) +
      fila("Densidad", fmt(f.pob_densidad_km2) + " hab/km²") +
      fila("Calidad de vivienda", fmt(f.idx_calidad_vivienda, 1) + "/100") +
      fila("PIP (coincidencia distrital)", f.pip != null ? "pip " + f.pip : "—") +
      fila("Confianza del score", f.confianza || "—") +
      "</div>");

    h += seccion("2", "Demanda cautiva: colegios a 300 m",
      '<div class="ficha-cols">' +
      fila("Locales educativos", fmt(dem.locales)) +
      fila("Alumnos en radio", fmt(dem.alumnos)) +
      fila("Docentes en radio", fmt(dem.docentes)) +
      fila("Percentil de demanda", fmt(dem.percentil, 1) + "/100") +
      "</div>" +
      '<p class="ficha-nota">Población cautiva en horario escolar (padrón MINEDU / ESCALE). ' +
      "No son residentes ni flujo peatonal: se usa como capa de demanda, no como reemplazo de las otras.</p>");

    var porTipo = acc.por_tipo || {};
    h += seccion("3", "Accesibilidad: anclas a 500 m",
      '<div class="ficha-cols">' +
      fila("Anclas en radio", fmt(acc.anclas_radio)) +
      fila("Percentil de accesibilidad", fmt(acc.percentil, 1) + "/100") +
      fila("Salud / educación", fmt(porTipo.salud) + " / " + fmt(porTipo.educacion)) +
      fila("Transporte / servicios", fmt(porTipo.transporte) + " / " + fmt(porTipo.servicios)) +
      fila("Ocio / deporte / turismo", fmt(porTipo.ocio) + " / " + fmt(porTipo.deporte) +
        " / " + fmt(porTipo.turismo)) +
      "</div>");

    var filasIoc = [];
    Object.keys(ioc.por_rubro || {}).forEach(function (r) {
      var x = ioc.por_rubro[r];
      filasIoc.push({
        cls: r === d.rubro ? "ficha-sel" : "",
        c: [x.nombre, fmt(x.afinidad, 2), fmt(x.competidores), fmt(x.saturacion * 100, 1) + "%",
            fmt(x.descuento, 2), "+" + fmt(x.bono, 2), fmt(x.ioc, 1)],
      });
    });
    h += seccion("4", "Índice de oportunidad por rubro",
      tabla(["Rubro", "Afinidad", "Rivales", "Saturación", "Descuento", "Bono demanda", "IOC"],
        filasIoc, "ficha-ioc") +
      '<p class="ficha-nota"><b>ioc_base</b> = 0,35 Mercado + 0,25 NSE + 0,20 Ecosistema + ' +
      "0,20 Accesibilidad (percentiles 0..100). <b>ioc_rubro</b> = clamp(0..100, ioc_base − " +
      "30·saturación + 12·afinidad·demanda/100). Competencia = locales activos dentro de la manzana.</p>");

    h += seccion("5", "Entorno competitivo (" + fmt(ent.radio_m || 400) + " m)",
      '<div class="ficha-cols">' +
      fila("Manzanas en radio", fmt(entorno.manzanas)) +
      fila("Población en radio", fmt(entorno.poblacion)) +
      fila("Locales en radio", fmt(comp.locales)) +
      fila("Locales del rubro", comp.locales_rubro === null ? "—" : fmt(comp.locales_rubro)) +
      fila("Locales por 1.000 hab", fmt(ratio.locales_cada_1000, 2)) +
      fila("Media de Lima por 1.000 hab", fmt(ratio.media_lima_1000, 2)) +
      fila("Índice de saturación", ratio.saturacion === null ? "—" : fmt(ratio.saturacion, 2)) +
      fila("Oportunidad del entorno", ratio.oportunidad || "—") +
      "</div>" +
      '<p class="ficha-nota">' + esc(ent.radio_origen === "rubro"
        ? "Radio ampliado según el rubro seleccionado." : "Radio por defecto (sin rubro).") +
      " " + esc(entorno.regla || "") + ".</p>");

    h += seccion("6", "Zonificación y permisos",
      '<div class="ficha-cols">' +
      fila("Clase oficial", uso.zona || "—") +
      fila("Uso general", uso.tipo || "—") +
      fila("Comercio", uso.comercio_txt || "—") +
      fila("Nivel de permiso", uso.comercio_nivel === null ? "—" : uso.comercio_nivel) +
      "</div>");

    var filasCmp = [
      { c: ["Distrito " + (f.distrito || ""), fmt(cmp.distrito ? cmp.distrito.manzanas : 0),
            fmt(cmp.distrito ? cmp.distrito.ioc_base : null, 1),
            fmt(cmp.distrito ? cmp.distrito.acc : null, 1),
            fmt(cmp.distrito ? cmp.distrito.dem : null, 1),
            fmt(cmp.distrito && cmp.distrito.ioc_r ? cmp.distrito.ioc_r : null, 1)] },
      { c: ["Lima Metropolitana", fmt(cmp.lima ? cmp.lima.manzanas : 0),
            fmt(cmp.lima ? cmp.lima.ioc_base : null, 1),
            fmt(cmp.lima ? cmp.lima.acc : null, 1),
            fmt(cmp.lima ? cmp.lima.dem : null, 1),
            fmt(cmp.lima && cmp.lima.ioc_r ? cmp.lima.ioc_r : null, 1)] },
    ];
    h += seccion("7", "Comparación con el distrito y Lima",
      tabla(["Ámbito", "Manzanas", "IOC base", "Accesibilidad", "Demanda",
             d.rubro ? "IOC " + d.rubro : "IOC rubro"], filasCmp));

    var filasProc = (d.procedencia || []).map(function (p) {
      return { c: [p.clave, p.descripcion, p.fuente || "derivado",
                   p.organizacion || "—", p.licencia || "—"] };
    });
    h += seccion("8", "Procedencia y límites",
      tabla(["Campo", "Qué mide", "Fuente", "Organización", "Licencia"], filasProc, "ficha-proc") +
      '<p class="ficha-nota">«derivado» = campo calculado por la app, sin fuente externa; ' +
      "el resto se cita con su organización y licencia.</p>" +
      '<ol class="ficha-notas">' + (d.metodo || []).map(function (n) {
        return "<li>" + esc(n) + "</li>";
      }).join("") + "</ol>");

    h += '<p class="ficha-pie">Generado por GeoMetropolitano · ' +
      esc(new Date().toLocaleString("es-PE")) + " · " + esc(d.idmanzana) +
      " (secuencia " + esc(d.secuencia) + ")</p>";
    return h;
  }

  /** Una sola peticion; valida tanto HTTP como el flag `ok` de la API. */
  function cargar(id, sec, rubro) {
    if (!C.api || !C.api.ficha) {
      return Promise.reject(new Error("falta api.ficha en js/config.js"));
    }
    return fetch(C.api.ficha(id, sec || 1, rubro), { headers: { Accept: "application/json" } })
      .then(function (r) {
        return r.json().then(function (j) {
          if (!r.ok || !j.ok) throw new Error(j.error || "HTTP " + r.status);
          return j;
        });
      });
  }

  function abrir(id, sec, rubro) {
    var modal = document.getElementById("fichaLugar");
    var cuerpo = document.getElementById("fichaContenido");
    if (!modal || !cuerpo) {
      return Promise.reject(new Error("no existe el modal #fichaLugar"));
    }
    modal.hidden = false;
    document.body.classList.add("ficha-abierta");
    cuerpo.innerHTML = '<p class="ficha-cargando">Cargando ficha…</p>';
    return cargar(id, sec, rubro).then(function (d) {
      ULTIMA = d;
      document.getElementById("fichaTitulo").textContent =
        "Manzana " + d.idmanzana + " · " + (d.ficha.distrito || "Lima");
      document.getElementById("fichaSub").textContent =
        "Ubigeo " + d.ficha.ubigeo + " · estrato " + (d.ficha.estrato ? "E" + d.ficha.estrato : "—") +
        " · confianza " + d.ficha.confianza + (d.rubro ? " · rubro " + d.rubro : " · índice base");
      cuerpo.innerHTML = render(d);
      var enlace = document.getElementById("btnFichaCompleta");
      if (enlace) {
        enlace.href = "ficha.html?idmanzana=" + encodeURIComponent(d.idmanzana) +
          "&secuencia=" + encodeURIComponent(d.secuencia) +
          (d.rubro ? "&rubro=" + encodeURIComponent(d.rubro) : "");
      }
      document.dispatchEvent(new CustomEvent("geometro:ficha", { detail: d }));
      return d;
    }).catch(function (e) {
      cuerpo.innerHTML = '<p class="ficha-error">No se pudo cargar la ficha: ' + esc(e.message) + "</p>";
      throw e;
    });
  }

  function cerrar() {
    var modal = document.getElementById("fichaLugar");
    if (modal) modal.hidden = true;
    document.body.classList.remove("ficha-abierta");
  }

  /** Pagina autonoma ficha.html: misma funcion render + barra de impresion. */
  function montarPagina() {
    var root = document.getElementById("fichaRoot");
    if (!root) return;
    var q = new URLSearchParams(location.search);
    var id = q.get("idmanzana") || "";
    var sec = q.get("secuencia") || "1";
    var rubro = q.get("rubro") || "";
    document.title = "Ficha de manzana " + id + " · GeoMetropolitano";
    if (!id) {
      root.innerHTML = '<p class="ficha-error">Falta el parámetro idmanzana.</p>';
      return;
    }
    root.innerHTML = '<p class="ficha-cargando">Cargando ficha…</p>';
    cargar(id, sec, rubro).then(function (d) {
      ULTIMA = d;
      root.innerHTML =
        '<div class="ficha-print-bar"><a href="index.html">← Volver al mapa</a>' +
        '<button type="button" id="btnFichaImprimir">Imprimir / guardar PDF</button></div>' +
        '<header class="ficha-page-head"><div class="ficha-kicker">GeoMetropolitano · ficha del lugar</div>' +
        '<h1>Manzana ' + esc(d.idmanzana) + " · " + esc(d.ficha.distrito || "Lima") + "</h1>" +
        '<div class="ficha-sub">Ubigeo ' + esc(d.ficha.ubigeo) + " · estrato " +
        esc(d.ficha.estrato ? "E" + d.ficha.estrato : "—") + " · confianza " +
        esc(d.ficha.confianza) + (d.rubro ? " · rubro " + esc(d.rubro) : " · índice base") +
        "</div></header>" + render(d);
      var b = document.getElementById("btnFichaImprimir");
      if (b) b.onclick = function () { global.print(); };
      document.dispatchEvent(new CustomEvent("geometro:ficha", { detail: d }));
    }).catch(function (e) {
      root.innerHTML = '<p class="ficha-error">No se pudo cargar la ficha: ' + esc(e.message) + "</p>";
    });
  }

  function arranque() {
    var modal = document.getElementById("fichaLugar");
    if (modal) {
      var cerrarBtn = document.getElementById("btnFichaCerrar");
      if (cerrarBtn) cerrarBtn.onclick = cerrar;
      var backdrop = modal.querySelector("[data-cerrar-ficha]");
      if (backdrop) backdrop.onclick = cerrar;
      var imprimir = document.getElementById("btnFichaImprimir");
      if (imprimir) imprimir.onclick = function () { global.print(); };
      document.addEventListener("keydown", function (e) {
        if (e.key === "Escape" && !modal.hidden) cerrar();
      });
    }
    montarPagina();
  }
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", arranque);
  } else {
    arranque();
  }

  global.GeoFicha = {
    version: "1.0.0",
    abrir: abrir,
    cerrar: cerrar,
    cargar: cargar,
    render: render,
    ultima: function () { return ULTIMA; },
  };
})(window);
