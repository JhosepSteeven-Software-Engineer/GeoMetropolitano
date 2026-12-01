# GeoMetropolitano

[![CI](https://github.com/JhosepSteeven-Software-Engineer/GeoMetropolitano/actions/workflows/ci.yml/badge.svg)](https://github.com/JhosepSteeven-Software-Engineer/GeoMetropolitano/actions/workflows/ci.yml)

Mapa de oportunidad comercial de Lima Metropolitana: 43 distritos, 92.652
manzanas y un índice que combina **Mercado, Nivel Socioeconómico, Ecosistema y
Accesibilidad** en una sola nota de 0 a 100 (`ioc_base`).

```
ioc_base = 0,35·Mercado + 0,25·NSE + 0,20·Ecosistema + 0,20·Accesibilidad
```

Cada componente es un percentil 0–100 calculado por manzana. La **Accesibilidad**
mide servicios de proximidad: cuántas anclas (salud, educación, transporte,
servicios, ocio, deporte y turismo)
hay a menos de 500 m del centroide, en percentil.

## Cómo se usa

1. Abrir `index.html` (XAMPP/LAMPP en `http://localhost/GeoMetropolitano/`).
2. Elegir distrito en el mapa, encender la capa de manzanas o locales.
3. Clic en una manzana: popup con población, locales del entorno, calidad de
   vivienda, accesibilidad, anclas cercanas y la **zonificación vigente** de la
   manzana (clase oficial + si el comercio está permitido). Clic en un local:
   dirección y precisión de la coordenada.
4. Selector de rubro en la barra superior: colorea el mapa por oportunidad del
   rubro (`ioc_<rubro>`), ajustando por saturación de competidores.

## Repositorio

`https://github.com/JhosepSteeven-Software-Engineer/GeoMetropolitano`

Se versiona el **código, el esquema y la documentación** (16 ficheros, ~444 KB).
Los **datos en crudo no se versionan** (530 MB: `censo/`, `stratos/`, `uso/`,
`vias/`, `anclas/`) porque son re-descargables y pesan más de lo que permite
GitHub: su origen, filas, fecha y licencia viven en el catálogo
`api/?action=fuentes` y en `MAÑANA.md`.

En cada push, GitHub Actions ejecuta `.github/workflows/ci.yml`:
`php -l`, `node --check`, arranque del CLI y **carga de `db/schema.sql` en
MariaDB 10.4** (13 tablas, 41 columnas en `manzana_indicador`, índice espacial
de `uso_suelo`). La puerta completa (`node tools/f7.mjs`: BD + API + interfaz)
se corre en local porque necesita los datos crudos y Chrome headless.

Para clonar en otra máquina: XAMPP/LAMPP (PHP 8.2 + MySQL), `git clone`, copiar
los datos fuente a sus carpetas y seguir la secuencia de `## Comandos`.

## Arquitectura

| Capa | Archivos | Rol |
| --- | --- | --- |
| Datos | `stratos/`, `censo/`, `vias/`, `anclas/`, `uso/` | Fuentes en crudo (INEI, CENEPRED, RENIPRESS, OSM, MINEDU, zonificacion OGIT) |
| ETL | `tools/importar.php` | 15 pasos: esquema → distritos → manzanas → vias → negocio → rubros → osm → empresa → censo → anclas → uso → indicadores → scoring → catalogo → auditoria |
| BD | `db/schema.sql`, MySQL `geometropolitano` | 22 tablas; `manzana_indicador` (41 col) y `manzana_score` (26 col) son el feature store; `minedu_local` guarda la matrícula por local y alimenta la demanda a 300 m |
| API | `api/index.php` | JSON con CORS abierto; gzip automático y caché de 600 s |
| UI | `index.html`, `js/app.js`, `css/app.css` | MapLibre GL; mapa limpio por defecto, capas encendidas por filtro |
| Bitácora | `MAÑANA.md` | Diario completo de decisiones, bugs y números de cada etapa |

## Comandos

```bash
php tools/importar.php esquema      # crear tablas ( --recrear para limpiar )
php tools/importar.php anclas       # RENIPRESS + OpenStreetMap (6 tipos) + padron MINEDU
php tools/importar.php uso          # zonificacion OGIT (108.602 poligonos) -> uso por manzana
php tools/importar.php indicadores  # feature store por manzana + demanda MINEDU a 300 m
php tools/importar.php scoring      # ioc_base 4D + ajuste por rubro (competencia activa y demanda)
php tools/importar.php catalogo     # fuentes + diccionario de datos
php tools/importar.php auditoria    # 71 comprobaciones, 8 avisos conocidos

node tools/api-check.mjs   # 154 comprobaciones de la API
node tools/verify.mjs      # 68 comprobaciones de la interfaz
node tools/f7.mjs          # las anteriores + PDF, de punta a punta
php tools/robustez.php     # sensibilidad de pesos, TOP-N y demanda por rubro (solo lectura)
node tools/reporte_pdf.mjs 150131001000010 gastronomia ficha.pdf  # informe A4
```

Estado actual: **`f7` → 6/6**, auditoría de BD limpia, 0 fallos en API e
interfaz, informe PDF interpretativo generado y validado.

## Fuentes

| Fuente | Qué aporta | Licencia |
| --- | --- | --- |
| Estratos INEI 2020 (geogpsperu) | 92.655 manzanas con estrato | Uso informativo |
| CPV 2017 (CENEPRED/INEI) | Censo en 71.270 manzanas | Uso informativo |
| RENIPRESS (SUSALUD/MINSA) | 5.412 anclas de salud con coordenadas | ODC-By |
| OpenStreetMap | 46.326 anclas de proximidad (educación, transporte, servicios, ocio, deporte, turismo), locales, vías | ODbL |
| MINEDU / ESCALE (PADRON IIEE) | 10.007 locales activos con matrícula/docentes (`minedu_local`); 2.021 que OSM no cubría a 100 m pasan además a `ancla` | Uso libre citando MINEDU (Ley 27806) |
| ATU (transporte formal) | Descartado: portales de datos abiertos caídos, sin GTFS de Lima y sin API pública (detalle en `MAÑANA.md`); `transporte` sale de OSM | — |
| Urbania.pe / demo geobusiness | Alquiler de locales y precios (datos de demostración) | Demo |
| OGIT / MML · zonificación vigente 03-2026 | 108.602 polígonos de uso de suelo: `uso`, clase oficial y nivel de comercio permitido (0/1/2) en 89.189 manzanas (96,3 %) | Uso público citando la fuente |

El catálogo completo (estado, filas y fecha de ingesta de cada fuente) está en
`api/?action=fuentes`; el diccionario de las 291 columnas del modelo, en la misma
respuesta. La matrícula y docentes por local se consultan en
`api/?action=minedu[&ubigeo=150122]`; la demanda cautiva ya integrada por manzana
(alumnos de colegios a ≤300 m, percentil 0..100) está en `manzanas_geojson` y en
`api/?action=indicadores|scoring`.

## Índice de oportunidad (F4)

`ioc_base` (0..100) = **0,35 Mercado + 0,25 NSE + 0,20 Ecosistema +
0,20 Accesibilidad**, cada componente en percentil. La Demanda no es un quinto
peso genérico: entra como **ajuste explicable por rubro**:

```
ioc_<rubro> = clamp(0..100, ioc_base - 30*sat_<rubro> + 12*afin_<rubro>*dem/100)
```

- `sat_<rubro>`: percentil de competidores del rubro **activos**
  (`empresa.activa = 1`) dentro de la manzana; descuenta hasta 30 puntos.
- `dem`: percentil de alumnos de colegios MINEDU a ≤300 m (población cautiva
  en horario escolar, no residentes ni flujo peatonal).
- `afin_<rubro>`: gastronomía 1,00 · cuidado 0,60 · alimentos 0,50 · salud
  0,35 · financiero 0,20 · automotriz 0,05. El bono máximo es 12 puntos y se
  escala por afinidad: un colegio favorece la comida, no la venta de autos.

Validación (datos reales, 92.652 manzanas):

- Auditoría de BD: **0 violaciones** de la fórmula en los 6 rubros; robustez:
  la reproduce en **6/6 rubros** (tolerancia 0,015 por redondeo).
- Frente al ranking anterior sin bono, el TOP-1000 comparte **89,7 %**
  (cuidado), **86,9 %** (gastronomía), **92,2 %** (alimentos), **93,9 %**
  (salud), **96,6 %** (financiero) y **99,0 %** (automotriz): el cambio es
  proporcional a la afinidad, no un vuelco arbitrario.
- Al quitar el bono (`K=0`) el solapamiento del TOP-1000 es 86,9–99,0 % y la
  concentración espacial (mayor bloque de ~1 km) varía ≤0,1 pp; con `K=18`
  el TOP-100 de gastronomía coincide solo 34 %: el bono de 12 es deliberadamente
  conservador.
- La ficha del popup desglosa `descuento competencia` y `bono demanda` para
  que cada recomendación pueda auditarse, no solo mostrarse.

## Informe interpretativo del lugar (H2)

La ficha ya no habla en índices: es un informe para decidir. El botón **«Ver
ficha completa →»** del popup llama a
`api/?action=ficha&idmanzana=<id>[&secuencia=1][&rubro=gastronomia]` y recibe
un solo payload con dos capas:

- **Lectura de negocio**: `lugar` (nombre real tomado del padrón MINEDU o de
  las anclas RENIPRESS/OpenStreetMap), `vial` (vía de referencia),
  `puntos_criticos` (los mismos cinco del *Top 5* del panel) y `relato`
  (veredicto, ubicación, cuatro señales, recomendación y riesgos).
- **Auditoría**: `ficha`, `comparacion`, `entorno`, `procedencia` y `metodo`
  conservan todos los números, fórmulas y fuentes. No se muestran en el relato
  principal.

El informe tiene seis secciones: veredicto; dónde está el punto seleccionado;
por qué conviene o no; qué hacer ahora; puntos críticos del distrito; y
procedencia de los datos. Las distancias se dicen con palabras («a pocos
pasos», «a una cuadra») y no hay decimales ni fórmulas en el cuerpo.

La misma respuesta alimenta dos vistas con un único renderizador (`js/ficha.js`):

- `#fichaLugar` en `index.html`: modal de seis secciones, cerrable con Esc, que
  enlaza al informe autónomo y ofrece **Imprimir / guardar PDF**.
- `ficha.html?idmanzana=<id>&rubro=<rubro>`: página imprimible con `@media
  print` en A4 (`css/ficha.css`), sin dependencias del mapa.
- `node tools/reporte_pdf.mjs <id> [rubro] [salida.pdf]`: genera el PDF con
  Chrome headless vía CDP (`Page.printToPDF`), sin librerías externas. La salida
  de prueba para San Isidro es un PDF 1.4 de **3 páginas A4** (~131 KB) con las
  seis secciones, los cinco puntos críticos y la procedencia completa.

Los 12 checks de contrato del endpoint (incluye relato sin cifras, nombre/vía y
coincidencia con el *Top 5* del panel) y los 10 checks de interfaz (modal,
relato sin índices, cinco críticos, enlace, rubro activo, cierre, página, hoja
de impresión y procedencia sin desbordar) están incluidos en los totales de
**154 API + 68 interfaz**. La tabla de procedencia usa `table-layout: fixed`,
anchos 23/37/13/17/10 % y ajuste de palabras para que las 5 columnas quepan en
A4; `reporte_pdf.mjs` y `f7` verifican que no se recorte y que el relato no
tenga cifras.

## Rendimiento

- **API**: respuestas > 1 KB se sirven con gzip (el geojson de un distrito baja
  de 1,9 MB a 274 KB) y con `Cache-Control: public, max-age=600`.
- **Importación**: los pasos que insertan en masa (`anclas`, `osm`) usan
  transacciones; `anclas` tarda 8 s en vez de 130 s.
- **Overpass**: las respuestas se cachean 7 días en `anclas/.cache-osm-*.json`;
  para forzar datos frescos, borrar esos ficheros y re-ejecutar `anclas`.
- **MINEDU**: el padrón de IIEE se cachea 7 días en
  `anclas/.cache-minedu-padron.json` y es reanudable por distrito (un corte de
  red no obliga a repetir los distritos ya descargados).
- **Zonificación**: la descarga paginada (55 páginas, 240 MB) vive en
  `uso/pagina_*.json` y es fast-path si los polígonos ya están en la BD; la
  consulta de una zona a un punto (`api/?action=uso&lat=&lng=`) tarda ~6 ms
  porque el `MBRContains` va solo en la subconsulta (MariaDB no usa el índice
  espacial si se le añade `ST_Contains` en el mismo nivel).
