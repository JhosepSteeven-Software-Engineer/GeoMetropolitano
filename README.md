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
MariaDB 10.4** (12 tablas, 37 columnas en `manzana_indicador`, índice espacial
de `uso_suelo`). La puerta completa (`node tools/f7.mjs`: BD + API + interfaz)
se corre en local porque necesita los datos crudos y Chrome headless.

Para clonar en otra máquina: XAMPP/LAMPP (PHP 8.2 + MySQL), `git clone`, copiar
los datos fuente a sus carpetas y seguir la secuencia de `## Comandos`.

## Arquitectura

| Capa | Archivos | Rol |
| --- | --- | --- |
| Datos | `stratos/`, `censo/`, `vias/`, `anclas/`, `uso/` | Fuentes en crudo (INEI, CENEPRED, RENIPRESS, OSM, MINEDU, zonificacion OGIT) |
| ETL | `tools/importar.php` | 15 pasos: esquema → distritos → manzanas → vias → negocio → rubros → osm → empresa → censo → anclas → uso → indicadores → scoring → catalogo → auditoria |
| BD | `db/schema.sql`, MySQL `geometropolitano` | 21 tablas; `manzana_indicador` (37 col) y `manzana_score` (25 col) son el feature store |
| API | `api/index.php` | JSON con CORS abierto; gzip automático y caché de 600 s |
| UI | `index.html`, `js/app.js`, `css/app.css` | MapLibre GL; mapa limpio por defecto, capas encendidas por filtro |
| Bitácora | `MAÑANA.md` | Diario completo de decisiones, bugs y números de cada etapa |

## Comandos

```bash
php tools/importar.php esquema      # crear tablas ( --recrear para limpiar )
php tools/importar.php anclas       # RENIPRESS + OpenStreetMap (6 tipos) + padron MINEDU
php tools/importar.php uso          # zonificacion OGIT (108.602 poligonos) -> uso por manzana
php tools/importar.php indicadores  # feature store por manzana
php tools/importar.php scoring      # índice ioc
php tools/importar.php catalogo     # fuentes + diccionario de datos
php tools/importar.php auditoria    # 70 comprobaciones, 8 avisos conocidos

node tools/api-check.mjs   # 132 comprobaciones de la API
node tools/verify.mjs      # 58 comprobaciones de la interfaz
node tools/f7.mjs          # las tres anteriores de punta a punta
php tools/robustez.php     # sensibilidad del índice a otros pesos (solo lectura)
```

Estado actual: **`f7` → 5/5**, auditoría de BD limpia, 0 fallos en API e
interfaz.

## Fuentes

| Fuente | Qué aporta | Licencia |
| --- | --- | --- |
| Estratos INEI 2020 (geogpsperu) | 92.655 manzanas con estrato | Uso informativo |
| CPV 2017 (CENEPRED/INEI) | Censo en 71.270 manzanas | Uso informativo |
| RENIPRESS (SUSALUD/MINSA) | 5.412 anclas de salud con coordenadas | ODC-By |
| OpenStreetMap | 46.326 anclas de proximidad (educación, transporte, servicios, ocio, deporte, turismo), locales, vías | ODbL |
| MINEDU / ESCALE (PADRON IIEE) | 2.018 locales educativos activos que OSM no cubría a 100 m | Uso libre citando MINEDU (Ley 27806) |
| ATU (transporte formal) | Descartado: portales de datos abiertos caídos, sin GTFS de Lima y sin API pública (detalle en `MAÑANA.md`); `transporte` sale de OSM | — |
| Urbania.pe / demo geobusiness | Alquiler de locales y precios (datos de demostración) | Demo |
| OGIT / MML · zonificación vigente 03-2026 | 108.602 polígonos de uso de suelo: `uso`, clase oficial y nivel de comercio permitido (0/1/2) en 89.189 manzanas (96,3 %) | Uso público citando la fuente |

El catálogo completo (estado, filas y fecha de ingesta de cada fuente) está en
`api/?action=fuentes`; el diccionario de las 273 columnas del modelo, en la misma
respuesta.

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
