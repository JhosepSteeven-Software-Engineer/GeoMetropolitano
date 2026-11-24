<?php
declare(strict_types=1);

/*
 * GeoMetropolitano · importador limpio (F2)
 *
 * Uso:
 *   /opt/lampp/bin/php tools/importar.php <paso> [--recrear] [--aceptar-descartes]
 *
 * Pasos:
 *   esquema     crea la BD geometropolitano y sus tablas (idempotente)
 *   distritos   43 distritos desde data/lima.geojson + demo geobusiness + INEI 2023
 *   manzanas    stratos/*.json -> manzana (IDMANZANA como texto, check leidos==insertados)
 *   vias        lima_vias.geojson -> via (1.375 tramos) + enriquecido SVM
 *               (vias/*.json: long_km, cod_secc, tramo_vial, dist_via, tipo_via)
 *   negocio     copia tablas de negocio desde geobusiness (giro/zona/empresa/precios...)
 *   rubros      G2: giro.rubro (6 grupos del selector) + giros OSM + indices de empresa
 *   osm         G3: POIs de OpenStreetMap -> empresa (fuente overpass, margen MARGEN_M)
 *   ubicacion   punto-en-poligono manzana<->distrito (columna pip)
 *   empresa     F4: ubigeo_geom + precision_coord + en_limite por geometria
 *   auditoria   conteos + punto-en-poligono manzana<->distrito + duplicados
 *   todo        esquema + distritos + manzanas + ubicacion + vias + negocio
 *               + rubros + osm + empresa + auditoria
 *
 * Reglas:
 *   - Geometria a 6 decimales (si un anillo colapsa, se reintenta a precision completa)
 *   - Anillos degenerados (<3 puntos distintos) se descartan y se reportan, nunca en silencio
 *   - Si leidos != insertados en un archivo: ROLLBACK del archivo y se aborta
 *   - Nada se ejecuta sobre geobusiness (solo lectura)
 */

const BD        = 'geometropolitano';
const BD_ORIGEN = 'geobusiness';
const RAIZ      = __DIR__ . '/..';
const STRATOS   = RAIZ . '/stratos';
const LIMA_GJ   = RAIZ . '/data/lima.geojson';
const ESQUEMA   = RAIZ . '/db/schema.sql';
const MYSQL_BIN = '/opt/lampp/bin/mysql';
const INEI      = '/opt/lampp/htdocs/Geografia/Distrital INEI 2023 geogpsperu SuyoPomalia.json';
const VIAS_GJ   = '/opt/lampp/htdocs/Geografia/assets/geo/lima_vias.geojson';
const VIAS_SVM_GJ = RAIZ . '/vias/Sistema Vial Metropolitano_SuyoPomalia_GEOGPSPERU.json';
const CENSO_JSON = RAIZ . '/censo/Manzanas referenciales 2017 inei cenepred GEOGPSPERU SuyoPomalia.json';
const ANCLAS_DIR = RAIZ . '/anclas';
const RENIPRESS_CSV = ANCLAS_DIR . '/RENIPRESS_30-09-2026.csv';
// Capa de PERMISOS / USO DE SUELO: zonificacion vigente de Lima Metropolitana
// publicada por la OGIT (ArcGIS, sin autenticacion). 108.602 poligonos con la
// clase de zona oficial (sclas_zoni) y su etiqueta (CZ, CV, RDM, VT, I2...).
const USO_DIR   = RAIZ . '/uso';
const USO_SVC   = 'https://services5.arcgis.com/bHvzrGGxW8wP6Utm/arcgis/rest/services'
                . '/Zonficacion_Urbana_Vigente_LM_03022026/FeatureServer/0';
const USO_PAG   = 2000;
const USO_CLAVE = 'ogit-zonificacion-2026';
// Radio de influencia de una ancla (4a dimension): se cuentan las anclas
// ACTIVAS a <=500 m del centroide de la manzana, y de ahi sale el percentil
// `accesibilidad`. La contencion puntual (n_salud) sigue guardandose aparte.
const RADIO_ANCLA_M = 500;
// Radio de demanda cautiva (4c dimension): 300 m ~ 5 min a pie. Es mas corto
// que el de accesibilidad porque captura a quien realmente puede consumir al
// lado de un colegio, no solo a quien tiene un servicio a media cuadra.
const RADIO_DEMANDA_M = 300;

/**
 * Rubros que expone el selector de comercios del Top-Bar (G2/G5).
 * El slug es la clave que la API `empresas_geojson&rubro=` valida.
 */
const RUBROS = [
    'cuidado'     => 'Cuidado personal',
    'gastronomia' => 'Gastronomía',
    'alimentos'   => 'Alimentos',
    'salud'       => 'Salud',
    'financiero'  => 'Financiero',
    'automotriz'  => 'Automotriz',
];
// 4c · Afinidad de la demanda cautiva por rubro (0..1). Un colegio genera
// consumo frecuente de comida y cuidado personal, y muy poco de automotriz.
// No es un peso del ioc_base: es un ajuste explicito por rubro para que el
// ranking diga algo accionable, no solo donde hay mas gente.
const AFINIDAD_DEMANDA = [
    'gastronomia' => 1.00,
    'cuidado'     => 0.60,
    'alimentos'   => 0.50,
    'salud'       => 0.35,
    'financiero'  => 0.20,
    'automotriz'  => 0.05,
];
// Bono maximo (puntos sobre 100) cuando la demanda es el percentil 100 y la
// afinidad del rubro es 1. Conservador: no desplaza rankings por si solo.
const BONO_DEMANDA_MAX = 12;

/** Giros heredados de geobusiness: slug => rubro. Los demas quedan en 'otros'. */
const GIROS_HEREDADOS = [
    'barberia'  => 'cuidado',
    'panaderia' => 'alimentos',
    'polleria'  => 'gastronomia',
    // lavanderia (8) queda en 'otros': ningun rubro del selector la cubre
];

/**
 * Giros nuevos para los POIs de OpenStreetMap (paso osm): slug => [nombre, rubro].
 * El nombre es lo que se muestra en el popup del local.
 */
const GIROS_OSM = [
    'restaurante'   => ['Restaurante / Menú del día', 'gastronomia'],
    'cafe'          => ['Cafetería', 'gastronomia'],
    'comida-rapida' => ['Comida rápida', 'gastronomia'],
    'bar'           => ['Bar / Cantina', 'gastronomia'],
    'supermercado'  => ['Supermercado', 'alimentos'],
    'minimarket'    => ['Minimarket / Bodega', 'alimentos'],
    'verduleria'    => ['Verdulería / Frutería', 'alimentos'],
    'farmacia'      => ['Farmacia', 'salud'],
    'dentista'      => ['Consultorio dental', 'salud'],
    'clinica'       => ['Clínica / Centro médico', 'salud'],
    'consultorio'   => ['Consultorio médico', 'salud'],
    'banco'         => ['Banco', 'financiero'],
    'cajero'        => ['Cajero automático', 'financiero'],
    'taller'        => ['Taller mecánico', 'automotriz'],
    'repuestos'     => ['Repuestos de autos', 'automotriz'],
    'grifo'         => ['Grifo / Gasolinera', 'automotriz'],
    'belleza'       => ['Salón de belleza', 'cuidado'],
    'cosmeticos'    => ['Perfumería / Cosméticos', 'cuidado'],
];

// ---------------------------------------------------------------- utilidades

function echo_ln(string $s = ''): void { echo $s, "\n"; }

function fallo(string $msg, int $cod = 1): void
{
    fwrite(STDERR, "ERROR: $msg\n");
    exit($cod);
}

function db(): mysqli
{
    static $d = null;
    if ($d === null) {
        $d = new mysqli('localhost', 'root', '');
        if ($d->connect_error) {
            fallo('conexion MySQL: ' . $d->connect_error);
        }
        $d->set_charset('utf8mb4');
    }
    return $d;
}

function usar_bd(mysqli $d): void
{
    if (!$d->select_db(BD)) {
        fallo('no existe la BD "' . BD . '". Ejecuta primero el paso: esquema');
    }
}

function ok_ln(string $s): void { echo "  [ok]   $s\n"; }

/**
 * Aviso: calidad de la fuente, no un fallo del import. Cuenta en
 * $GLOBALS['n_avisos'] para el resumen final de la auditoria.
 */
function aviso(string $s): void
{
    $GLOBALS['n_avisos'] = ($GLOBALS['n_avisos'] ?? 0) + 1;
    echo "  [!]    $s\n";
}

/**
 * Repara las idmanzana con doble conversion de codificacion.
 *
 * La fuente stratos/ trae 81 manzanas cuya "Ñ" final se interpreto como CP1252
 * y se volvio a guardar en UTF-8: "15010103000027Ã'" en vez de
 * "15010103000027Ñ" (CHAR_LENGTH 16 en vez de 15). Con eso el Censo 2017 no
 * cruza esas manzanas.
 *
 * Se revierte con UN iconv (UTF-8 -> CP1252): los caracteres U+00C3 y U+2018
 * vuelven a ser los bytes C3 y 91, que ya son la "Ñ" en UTF-8. No hace falta
 * un segundo iconv (CP1252 -> UTF-8).
 *
 * Solo se repara cuando el idmanzana bien escrito NO existe todavia: la
 * comparacion se hace en PHP (binary exacta), NO en SQL, porque la collation
 * general_ci iguala "Ñ" con "N" y una manzana con sufijo N es una manzana
 * distinta de la del sufijo Ñ (el propio censo las trae por separado).
 *
 * @return array{reparadas:int, duplicadas:int} filas reparadas y duplicados
 *         conservados tal cual (con su copia binaria identica en la BD).
 */
function normalizar_mojibake_idmanzana(mysqli $d): array
{
    $r = $d->query('SELECT id, idmanzana FROM manzana');
    if ($r === false) {
        fallo('no se pueden leer las idmanzana: ' . $d->error);
    }
    $existe     = [];   // idmanzana tal cual estan en la BD (binary exacta)
    $mojibake   = [];
    while ($f = $r->fetch_row()) {
        $existe[$f[1]] = (int)$f[0];
        if (mb_strlen($f[1]) !== 15) {   // caracteres, no bytes: la Ñ ocupa 2
            $mojibake[] = ['id' => (int)$f[0], 'orig' => $f[1]];
        }
    }
    $reparadas  = 0;
    $duplicadas = 0;
    foreach ($mojibake as $f) {
        $buen = @iconv('UTF-8', 'CP1252//IGNORE', $f['orig']);
        if ($buen === false || mb_strlen($buen) !== 15 || !ctype_digit(substr($buen, 0, 14))) {
            fallo("idmanzana irreparable #{$f['id']}: {$f['orig']}");
        }
        if (isset($existe[$buen])) {
            $duplicadas++;      // hay otra fila con exactamente ese idmanzana
            continue;
        }
        if ($d->query('UPDATE manzana SET idmanzana = "'
            . $d->real_escape_string($buen) . '" WHERE id = ' . $f['id']) === false) {
            fallo("idmanzana UPDATE #{$f['id']}: " . $d->error);
        }
        $existe[$buen] = $f['id'];
        $reparadas++;
    }
    return ['reparadas' => $reparadas, 'duplicadas' => $duplicadas];
}

function log_import(mysqli $d, string $paso, ?string $archivo, ?string $ubigeo,
                    int $leidos, int $insertados, int $descartados,
                    string $detalle, bool $ok): void
{
    $st = $d->prepare(
        'INSERT INTO importacion_log (paso, archivo, ubigeo, leidos, insertados, descartados, detalle, ok)
         VALUES (?,?,?,?,?,?,?,?)'
    );
    $iok = $ok ? 1 : 0;
    $st->bind_param('sssiiisi', $paso, $archivo, $ubigeo, $leidos, $insertados, $descartados, $detalle, $iok);
    $st->execute();
    $st->close();
}

// ---------------------------------------------------------------- geometria

/** Redondea a 6 decimales (0.1 m) y normaliza "-0". */
function f6(float $v): string
{
    $s = sprintf('%.6F', $v);
    if (str_contains($s, '.')) {
        $s = rtrim(rtrim($s, '0'), '.');
    }
    return $s === '-0' ? '0' : $s;
}

/**
 * Normaliza un anillo: quita puntos consecutivos repetidos y lo cierra.
 * @return array<int, array{0:string,1:string}>
 */
function anillo_pts(array $ring, bool $crudo = false): array
{
    $pts = [];
    foreach ($ring as $p) {
        $x = $crudo ? rtrim(rtrim(sprintf('%.12F', (float)$p[0]), '0'), '.') : f6((float)$p[0]);
        $y = $crudo ? rtrim(rtrim(sprintf('%.12F', (float)$p[1]), '0'), '.') : f6((float)$p[1]);
        $x = $x === '-0' ? '0' : $x;
        $y = $y === '-0' ? '0' : $y;
        $n = count($pts);
        if ($n > 0 && $pts[$n - 1][0] === $x && $pts[$n - 1][1] === $y) {
            continue;
        }
        $pts[] = [$x, $y];
    }
    if ($pts !== [] && ($pts[count($pts) - 1][0] !== $pts[0][0] || $pts[count($pts) - 1][1] !== $pts[0][1])) {
        $pts[] = $pts[0];
    }
    return $pts;
}

/** Un anillo es valido si tiene >= 3 puntos distintos (sin contar el cierre). */
function anillo_valido(array $pts): bool
{
    $set = [];
    $lim = count($pts) - 1;
    for ($i = 0; $i < $lim; $i++) {
        $set[$pts[$i][0] . ' ' . $pts[$i][1]] = true;
    }
    return count($set) >= 3;
}

function pts_a_texto(array $pts): string
{
    $out = [];
    foreach ($pts as $p) {
        $out[] = $p[0] . ' ' . $p[1];
    }
    return implode(',', $out);
}

/** @param array $motivos acumulador de descartes */
function poly_wkt(array $rings, array &$motivos): ?string
{
    $out = [];
    foreach ($rings as $i => $ring) {
        $pts    = anillo_pts($ring);
        $crudo  = false;
        if (!anillo_valido($pts)) {
            $pts   = anillo_pts($ring, true);   // reintento a precision completa
            $crudo = true;
        }
        if (!anillo_valido($pts)) {
            $motivos[] = ($i === 0 ? 'anillo exterior' : 'anillo interior #') . ($i === 0 ? '' : $i) . ' degenerado';
            if ($i === 0) {
                return null;                    // sin anillo exterior no hay poligono
            }
            continue;                           // hueco inutil: se omite, se reporta
        }
        $out[] = '(' . pts_a_texto($pts) . ')';
    }
    if ($out === []) {
        $motivos[] = 'sin anillos validos';
        return null;
    }
    return 'POLYGON(' . implode(',', $out) . ')';
}

/** Linea WKT: quita puntos consecutivos repetidos; exige >= 2 puntos. */
function linea_wkt(array $coords, bool $crudo = false): ?string
{
    $pts = [];
    foreach ($coords as $p) {
        $x = $crudo ? rtrim(rtrim(sprintf('%.12F', (float)$p[0]), '0'), '.') : f6((float)$p[0]);
        $y = $crudo ? rtrim(rtrim(sprintf('%.12F', (float)$p[1]), '0'), '.') : f6((float)$p[1]);
        $x = $x === '-0' ? '0' : $x;
        $y = $y === '-0' ? '0' : $y;
        $n = count($pts);
        if ($n > 0 && $pts[$n - 1][0] === $x && $pts[$n - 1][1] === $y) {
            continue;
        }
        $pts[] = [$x, $y];
    }
    if (count($pts) < 2) {
        return null;
    }
    return pts_a_texto($pts);
}

function geojson_a_wkt(array $g, array &$motivos): ?string
{
    $t = $g['type'] ?? '';
    if ($t === 'LineString') {
        $w = linea_wkt($g['coordinates'] ?? []);
        if ($w === null) {
            $motivos[] = 'LineString degenerada';
            return null;
        }
        return 'LINESTRING(' . $w . ')';
    }
    if ($t === 'MultiLineString') {
        $parts = [];
        foreach ($g['coordinates'] ?? [] as $line) {
            $w = linea_wkt($line);
            if ($w !== null) {
                $parts[] = '(' . $w . ')';
            }
        }
        if ($parts === []) {
            $motivos[] = 'MultiLineString sin lineas validas';
            return null;
        }
        return 'MULTILINESTRING(' . implode(',', $parts) . ')';
    }
    if ($t === 'Polygon') {
        return poly_wkt($g['coordinates'], $motivos);
    }
    if ($t === 'MultiPolygon') {
        $parts = [];
        foreach ($g['coordinates'] as $poly) {
            $w = poly_wkt($poly, $motivos);
            if ($w !== null) {
                // "POLYGON((..),(..))" -> "((..),(..))" para envolver cada parte
                $parts[] = '(' . substr($w, 8, -1) . ')';
            }
        }
        if ($parts === []) {
            $motivos[] = 'MultiPolygon sin poligonos validos';
            return null;
        }
        return 'MULTIPOLYGON(' . implode(',', $parts) . ')';
    }
    $motivos[] = 'tipo de geometria no soportado: ' . ($t === '' ? '(vacío)' : $t);
    return null;
}

/** Area aproximada en km² (plana sobre la latitud media; suficiente para reportes). */
function area_km2(array $g): float
{
    $polys = ($g['type'] ?? '') === 'MultiPolygon' ? $g['coordinates'] : [$g['coordinates']];
    $lats  = [];
    $deg   = 0.0;
    foreach ($polys as $poly) {
        foreach ($poly as $ri => $ring) {
            $a = 0.0;
            $n = count($ring);
            for ($i = 0; $i < $n - 1; $i++) {
                $a += $ring[$i][0] * $ring[$i + 1][1] - $ring[$i + 1][0] * $ring[$i][1];
            }
            $a = abs($a) / 2;
            $deg += ($ri === 0) ? $a : -$a;
            foreach ($ring as $p) {
                $lats[] = (float)$p[1];
            }
        }
    }
    if ($lats === []) {
        return 0.0;
    }
    $lat0 = deg2rad(array_sum($lats) / count($lats));
    return $deg * 110.574 * 111.320 * cos($lat0);
}

function leer_geojson(string $ruta): array
{
    if (!is_file($ruta)) {
        fallo('no existe el archivo: ' . $ruta);
    }
    $j = json_decode((string)file_get_contents($ruta), true);
    if (!is_array($j) || ($j['type'] ?? '') !== 'FeatureCollection' || !isset($j['features'])) {
        fallo('GeoJSON invalido: ' . $ruta);
    }
    return $j['features'];
}

function listar_stratos(): array
{
    if (!is_dir(STRATOS)) {
        fallo('no existe el directorio: ' . STRATOS);
    }
    $f = array_values(array_filter(scandir(STRATOS) ?: [], fn($x) => str_ends_with($x, '.json')));
    sort($f);
    if ($f === []) {
        fallo('no hay *.json en ' . STRATOS);
    }
    return $f;
}

// ---------------------------------------------------------------- pasos

function paso_esquema(bool $recrear): void
{
    if ($recrear) {
        aviso('--recrear: se elimina la BD "' . BD . '" completa');
        shell_exec(MYSQL_BIN . ' -uroot -e ' . escapeshellarg('DROP DATABASE IF EXISTS `' . BD . '`') . ' 2>&1');
    }
    if (!is_file(ESQUEMA)) {
        fallo('no existe ' . ESQUEMA);
    }
    exec(MYSQL_BIN . ' -uroot < ' . escapeshellarg(ESQUEMA) . ' 2>&1', $out, $rc);
    if ($rc !== 0) {
        fallo('schema.sql fallo: ' . implode("\n", $out));
    }
    $d = db();
    usar_bd($d);
    $tablas = [];
    $r = $d->query('SHOW TABLES');
    while ($row = $r->fetch_row()) {
        $tablas[] = $row[0];
    }
    ok_ln('BD "' . BD . '" lista · tablas: ' . implode(', ', $tablas));
}

function paso_distritos(): void
{
    $d = db();
    usar_bd($d);

    $features = leer_geojson(LIMA_GJ);
    if (count($features) !== 43) {
        fallo('se esperaban 43 distritos en lima.geojson y hay ' . count($features));
    }

    // INEI 2023 -> departamento / provincia por ubigeo
    $inei = [];
    foreach (leer_geojson(INEI) as $f) {
        $p = $f['properties'];
        $u = (string)($p['UBIGEO'] ?? '');
        if ($u !== '') {
            $inei[$u] = [
                (string)($p['DEPARTAMEN'] ?? 'LIMA'),
                (string)($p['PROVINCIA'] ?? 'LIMA'),
            ];
        }
    }

    // demo social desde la BD de origen (solo lectura)
    $demo = [];
    $r = $d->query('SELECT ubigeo, poblacion, ing_prom, nse FROM `' . BD_ORIGEN . '`.distrito');
    if ($r) {
        while ($row = $r->fetch_assoc()) {
            $demo[$row['ubigeo']] = $row;
        }
    }

    $st = $d->prepare(
        'INSERT INTO distrito (ubigeo, nombre, departamento, provincia, area_km2, poblacion, ing_prom, nse, geom)
         VALUES (?,?,?,?,?,?,?,?,ST_GeomFromText(?,0))
         ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), departamento=VALUES(departamento),
           provincia=VALUES(provincia), area_km2=VALUES(area_km2), poblacion=VALUES(poblacion),
           ing_prom=VALUES(ing_prom), nse=VALUES(nse), geom=VALUES(geom)'
    );

    $d->begin_transaction();
    $leidos = 0;
    foreach ($features as $f) {
        $p    = $f['properties'];
        $ubi  = (string)($p['ubigeo'] ?? '');
        $nom  = (string)($p['nombre'] ?? '');
        if (!preg_match('/^\d{6}$/', $ubi) || $nom === '') {
            $d->rollback();
            fallo('distrito con datos invalidos: ubigeo=' . var_export($ubi, true) . ' nombre=' . var_export($nom, true));
        }
        $motivos = [];
        $wkt = geojson_a_wkt($f['geometry'] ?? [], $motivos);
        if ($wkt === null) {
            $d->rollback();
            fallo('geometria invalida en distrito ' . $ubi . ': ' . implode(' | ', $motivos));
        }
        [$dep, $prov] = $inei[$ubi] ?? ['LIMA', 'LIMA'];
        $dm = $demo[$ubi] ?? null;
        $pob = $dm ? (int)$dm['poblacion'] : null;
        $ing = $dm ? (float)$dm['ing_prom'] : null;
        $nse = $dm ? $dm['nse'] : null;
        $km2 = area_km2($f['geometry']);

        $st->bind_param('ssssdidss', $ubi, $nom, $dep, $prov, $km2, $pob, $ing, $nse, $wkt);
        if (!$st->execute()) {
            $d->rollback();
            fallo('INSERT distrito ' . $ubi . ': ' . $st->error);
        }
        $leidos++;
    }
    $d->commit();
    $st->close();

    // centroide derivado de la geometria almacenada (misma fuente de verdad)
    $d->query('UPDATE distrito SET centroide_lng = ST_X(ST_Centroid(geom)), centroide_lat = ST_Y(ST_Centroid(geom))');

    $n = (int)$d->query('SELECT COUNT(*) FROM distrito')->fetch_row()[0];
    log_import($d, 'distritos', basename(LIMA_GJ), null, $leidos, $n, 0, 'lima.geojson + INEI 2023 + geobusiness.distrito', $n === 43);
    ok_ln("distritos: $n filas (fuente: $leidos)");
    if ($n !== 43) {
        fallo('distritos: esperaba 43, hay ' . $n);
    }
}

function paso_manzanas(bool $aceptar_descartes): void
{
    $d = db();
    usar_bd($d);

    $archivos = listar_stratos();
    $st = $d->prepare(
        'INSERT INTO manzana (idmanzana, secuencia, ubigeo, distrito, estrato, n_hogar, n_pob, archivo, geom)
         VALUES (?,?,?,?,?,?,?,?,ST_GeomFromText(?,0))'
    );
    $borrar = $d->prepare('DELETE FROM manzana WHERE archivo = ?');

    $T = ['leidos' => 0, 'insertados' => 0, 'descartados' => 0, 'duplicados' => 0];
    $t0 = microtime(true);

    foreach ($archivos as $archivo) {
        $features = leer_geojson(STRATOS . '/' . $archivo);
        $leidos   = count($features);
        $ubi_arch = isset($features[0]['properties']['UBIGEO'])
            ? (string)$features[0]['properties']['UBIGEO'] : null;
        $insert   = 0;
        $desc     = 0;
        $dupes    = 0;
        $motivos  = [];

        $d->begin_transaction();

        // re-ejecutable: este archivo ya importado se reemplaza, no se duplica
        $borrar->bind_param('s', $archivo);
        $borrar->execute();

        $secuencias = [];
        foreach ($features as $i => $f) {
            $p   = $f['properties'] ?? [];
            $idm = trim((string)($p['IDMANZANA'] ?? ''));
            $ubi = (string)($p['UBIGEO'] ?? '');
            $nom = (string)($p['DISTRITO'] ?? '');

            if ($idm === '' || !preg_match('/^\d{6}$/', $ubi)) {
                $d->rollback();
                fallo("$archivo · feature #$i sin IDMANZANA/UBIGEO valido");
            }

            $sec = ($secuencias[$idm] = ($secuencias[$idm] ?? 0) + 1);
            if ($sec > 1) {
                $dupes++;
                aviso("$archivo · IDMANZANA repetido: $idm (ocurrencia $sec)");
            }

            $wkt = geojson_a_wkt($f['geometry'] ?? [], $motivos);
            if ($wkt === null) {
                $desc++;
                $motivos_desc = implode(' | ', $motivos);
                aviso("$archivo · feature #$i ($idm) descartada: $motivos_desc");
                continue;
            }

            $estrato = max(1, min(5, (int)($p['ESTRATO'] ?? 0)));
            $hogar   = isset($p['n_hogar']) ? (int)$p['n_hogar'] : null;
            $pob     = isset($p['n_pob']) ? (int)$p['n_pob'] : null;

            $st->bind_param('sissiiiss', $idm, $sec, $ubi, $nom, $estrato, $hogar, $pob, $archivo, $wkt);
            if (!$st->execute()) {
                $d->rollback();
                fallo("$archivo · INSERT #$i ($idm): " . $st->error);
            }
            $insert++;
        }

        // CHECK OBLIGATORIO: lo que se leyo es lo que quedo en la tabla
        $esperado = $leidos - $desc;
        if ($insert !== $esperado) {
            $det = "leidos=$leidos insertados=$insert descartados=$desc";
            $d->rollback();
            log_import($d, 'manzanas', $archivo, null, $leidos, $insert, $desc, $det, false);
            fallo("$archivo · CUADRE FALLIDO ($det) -> rollback de este archivo");
        }
        $d->commit();

        $T['leidos']      += $leidos;
        $T['insertados']  += $insert;
        $T['descartados'] += $desc;
        $T['duplicados']  += $dupes;
        log_import($d, 'manzanas', $archivo, $ubi_arch,
            $leidos, $insert, $desc, 'IDMANZANA texto plano; ' . ($dupes ? "$dupes repetidos" : 'sin duplicados'), true);
        printf("  %-72s %6d -> %6d\n", $archivo, $leidos, $insert);
    }
    $st->close();
    $borrar->close();

    $seg = microtime(true) - $t0;
    echo_ln();
    printf(
        "manzanas: %d leidos · %d insertados · %d descartados · %d IDMANZANA repetidos  (%.1f s)\n",
        $T['leidos'], $T['insertados'], $T['descartados'], $T['duplicados'], $seg
    );

    if ($T['descartados'] > 0 && !$aceptar_descartes) {
        fallo($T['descartados'] . ' geometrias descartadas. Repite con --aceptar-descartes si es aceptable.');
    }
    if ($T['insertados'] !== $T['leidos'] - $T['descartados']) {
        fallo('el total no cuadra');
    }
    ok_ln('total: leidos == insertados + descartados');

    // La propia fuente trae mojibake en 81 IDMANZANA; se repara al importar
    // para que el cruce con el Censo 2017 (F2) sea exacto.
    $fix = normalizar_mojibake_idmanzana($d);
    if ($fix['reparadas'] > 0) {
        ok_ln("$fix[reparadas] idmanzana con doble codificacion reparadas (Ñ mal pasada a UTF-8)");
    }
    if ($fix['duplicadas'] > 0) {
        aviso("$fix[duplicadas] idmanzana mojibake conservadas: ya existen con la Ñ bien escrita");
    }
}

/** Normaliza un nombre de via para casar las dos ediciones del SVM. */
function normaliza_via(string $s): string
{
    $s = str_replace("\xC2\xA0", ' ', $s);           // espacio duro
    $s = preg_replace('/\s+/u', ' ', trim($s));
    return mb_strtoupper($s, 'UTF-8');
}

/**
 * UTM 18S (WGS84) -> [lng, lat] en grados. Formula inversa de Snyder.
 * El Sistema Vial Metropolitano de GEOGPSPERU viene proyectado en esta zona.
 */
function utm18s_a_lnglat(float $este, float $norte): array
{
    $a  = 6378137.0;
    $f  = 1.0 / 298.257223563;
    $k0 = 0.9996;
    $e2  = $f * (2.0 - $f);
    $ep2 = $e2 / (1.0 - $e2);
    $e1  = (1.0 - sqrt(1.0 - $e2)) / (1.0 + sqrt(1.0 - $e2));

    $x = $este - 500000.0;
    $y = $norte - 10000000.0;
    $M  = $y / $k0;
    $mu = $M / ($a * (1.0 - $e2 / 4.0 - 3.0 * $e2 * $e2 / 64.0 - 5.0 * pow($e2, 3) / 256.0));
    $p1 = $mu
        + (3.0 * $e1 / 2.0 - 27.0 * pow($e1, 3) / 32.0) * sin(2.0 * $mu)
        + (21.0 * $e1 * $e1 / 16.0 - 55.0 * pow($e1, 4) / 32.0) * sin(4.0 * $mu)
        + (151.0 * pow($e1, 3) / 96.0) * sin(6.0 * $mu)
        + (1097.0 * pow($e1, 4) / 512.0) * sin(8.0 * $mu);

    $sinp = sin($p1);
    $cosp = cos($p1);
    $tanp = tan($p1);
    $N1 = $a / sqrt(1.0 - $e2 * $sinp * $sinp);
    $T1 = $tanp * $tanp;
    $C1 = $ep2 * $cosp * $cosp;
    $R1 = $a * (1.0 - $e2) / pow(1.0 - $e2 * $sinp * $sinp, 1.5);
    $D  = $x / ($N1 * $k0);

    $lat = $p1 - ($N1 * $tanp / $R1) * (
        $D * $D / 2.0
        - (5.0 + 3.0 * $T1 + 10.0 * $C1 - 4.0 * $C1 * $C1 - 9.0 * $ep2) * pow($D, 4) / 24.0
        + (61.0 + 90.0 * $T1 + 298.0 * $C1 + 45.0 * $T1 * $T1 - 252.0 * $ep2 - 3.0 * $C1 * $C1) * pow($D, 6) / 720.0
    );
    $lon0 = deg2rad(-75.0); // meridiano central de la zona 18
    $lon = $lon0 + (
        $D
        - (1.0 + 2.0 * $T1 + $C1) * pow($D, 3) / 6.0
        + (5.0 - 2.0 * $C1 + 28.0 * $T1 - 3.0 * $C1 * $C1 + 8.0 * $ep2 + 24.0 * $T1 * $T1) * pow($D, 5) / 120.0
    ) / $cosp;

    return [rad2deg($lon), rad2deg($lat)];
}

/** Convierte recursivamente arreglos de coordenadas UTM a [lng,lat]. */
function coords_utm_a_lnglat(array $c): array
{
    if (isset($c[0]) && is_numeric($c[0])) {
        [$lng, $lat] = utm18s_a_lnglat((float)$c[0], (float)$c[1]);
        return [round($lng, 6), round($lat, 6)];
    }
    return array_map('coords_utm_a_lnglat', $c);
}

/** Detecta si una geometria GeoJSON esta en coordenadas proyectadas (UTM). */
function geom_es_utm(array $g): bool
{
    $c = $g['coordinates'] ?? [];
    while (is_array($c) && isset($c[0]) && is_array($c[0])) {
        $c = $c[0];
    }
    return is_array($c) && isset($c[0], $c[1])
        && (abs((float)$c[0]) > 180.0 || abs((float)$c[1]) > 90.0);
}

/**
 * Enriquece la tabla via (1.375 tramos de lima_vias.geojson) con la version
 * detallada del Sistema Vial Metropolitano (GEOGPSPERU): long_km, cod_secc,
 * tramo_vial, dist_via y tipo_via. Casa por nombre normalizado + geometria
 * mas cercana; nunca borra tramos que no tengan match (quedan con NULL).
 */
function enriquecer_vias(mysqli $d): void
{
    if (!is_file(VIAS_SVM_GJ)) {
        aviso('sin fichero SVM detallado (' . basename(VIAS_SVM_GJ) . '); via queda como estaba');
        return;
    }
    $features = leer_geojson(VIAS_SVM_GJ);

    $d->query('DROP TEMPORARY TABLE IF EXISTS via_svm_tmp');
    $d->query('CREATE TEMPORARY TABLE via_svm_tmp (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        svm_oid BIGINT UNSIGNED NULL,
        nombre VARCHAR(255) NULL,
        nombre_norm VARCHAR(255) NULL,
        clasif VARCHAR(80) NULL,
        tipo_via VARCHAR(30) NULL,
        long_km DECIMAL(8,4) NULL,
        cod_secc VARCHAR(20) NULL,
        tramo_vial VARCHAR(255) NULL,
        dist_via VARCHAR(255) NULL,
        geom GEOMETRY NOT NULL,
        PRIMARY KEY (id),
        KEY k_nombre_norm (nombre_norm)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    $st = $d->prepare(
        'INSERT INTO via_svm_tmp
           (svm_oid, nombre, nombre_norm, clasif, tipo_via, long_km, cod_secc, tramo_vial, dist_via, geom)
         VALUES (?,?,?,?,?,?,?,?,?,ST_GeomFromText(?,0))'
    );
    $d->begin_transaction();
    $cargados = 0;
    foreach ($features as $i => $f) {
        $p = $f['properties'] ?? [];
        $motivos = [];
        $geom = $f['geometry'] ?? [];
        if (geom_es_utm($geom)) {
            $geom['coordinates'] = $geom['coordinates'] ?? [];
            $geom['coordinates'] = coords_utm_a_lnglat($geom['coordinates']);
        }
        $wkt = geojson_a_wkt($geom, $motivos);
        if ($wkt === null) {
            aviso("SVM #$i descartada: " . implode(' | ', $motivos));
            continue;
        }
        $svmOid = (int)($p['objectid_1'] ?? $p['objectid'] ?? 0);
        $nombre = (string)($p['nombre'] ?? '');
        $norm   = normaliza_via($nombre);
        $clasif = (string)($p['clasif'] ?? '');
        $tipoV  = (string)($p['tipo_via'] ?? '');
        $longKm = isset($p['long_km']) && $p['long_km'] !== '' ? (float)$p['long_km'] : null;
        $codSec = (string)($p['cod_secc'] ?? '');
        $tramo  = (string)($p['tramo_vial'] ?? '');
        $distV  = (string)($p['dist_via'] ?? '');
        try {
            $st->bind_param('sssssdssss', $svmOid, $nombre, $norm, $clasif, $tipoV,
                $longKm, $codSec, $tramo, $distV, $wkt);
            $st->execute();
        } catch (\Throwable $e) {
            fallo("SVM indice=$i nombre=" . $nombre . " wkt=" . substr($wkt, 0, 60) . " | " . $e->getMessage());
        }
        $cargados++;
    }
    $d->commit();
    $st->close();

    $sel = $d->prepare(
        'SELECT svm_oid, long_km, cod_secc, tramo_vial, dist_via, tipo_via
         FROM via_svm_tmp
         WHERE nombre_norm = ?
         ORDER BY ST_Distance(geom, ST_GeomFromText(?,0)) ASC
         LIMIT 1'
    );
    $up = $d->prepare(
        'UPDATE via SET svm_oid=?, long_km=?, cod_secc=?, tramo_vial=?, dist_via=?, tipo_via=?
         WHERE id=?'
    );
    $r = $d->query('SELECT id, nombre, ST_AsText(geom) wkt FROM via ORDER BY id');
    $ok = 0;
    $sin = 0;
    while ($row = $r->fetch_assoc()) {
        $norm = normaliza_via((string)$row['nombre']);
        if ($norm === '') {
            $sin++;
            continue;
        }
        $wkt = $row['wkt'];
        $sel->bind_param('ss', $norm, $wkt);
        $sel->execute();
        $m = $sel->get_result()->fetch_assoc();
        if (!$m) {
            $sin++;
            continue;
        }
        $vid    = (int)$row['id'];
        $svmOid = $m['svm_oid'] !== null ? (int)$m['svm_oid'] : null;
        $longKm = $m['long_km'] !== null ? (float)$m['long_km'] : null;
        $codSec = $m['cod_secc'];
        $tramo  = $m['tramo_vial'];
        $distV  = $m['dist_via'];
        $tipoV  = $m['tipo_via'];
        $up->bind_param('ssssssi', $svmOid, $longKm, $codSec, $tramo, $distV, $tipoV, $vid);
        if (!$up->execute()) {
            fallo('via UPDATE id=' . $vid . ': ' . $up->error);
        }
        $ok++;
    }
    $sel->close();
    $up->close();
    $d->query('DROP TEMPORARY TABLE IF EXISTS via_svm_tmp');

    log_import($d, 'vias-svm', basename(VIAS_SVM_GJ), null, count($features), $ok, 0,
        'enriquecido: ' . $ok . ' de ' . count($features) . ' tramos SVM; ' . $sin . ' vias sin match', true);
    ok_ln("vias SVM: $cargados tramos leidos -> $ok enriquecidos, $sin sin match");
    if ($ok === 0) {
        fallo('ninguna via se pudo enriquecer con el SVM detallado');
    }
}

function paso_vias(): void
{
    $d = db();
    usar_bd($d);

    $features = leer_geojson(VIAS_GJ);
    $st = $d->prepare(
        'INSERT INTO via (oid, nombre, clasif, tipo, geom) VALUES (?,?,?,?,ST_GeomFromText(?,0))'
    );
    $d->query('DELETE FROM via');   // tabla de 1.375 filas, copia pura de la fuente

    $d->begin_transaction();
    $ins = 0;
    $desc = 0;
    $motivos = [];
    $oids = [];
    foreach ($features as $i => $f) {
        $p   = $f['properties'];
        $oid = (int)($p['oid'] ?? 0);
        if ($oid <= 0 || isset($oids[$oid])) {
            $d->rollback();
            fallo("via #$i con oid invalido/duplicado: $oid");
        }
        $oids[$oid] = true;
        $wkt = geojson_a_wkt($f['geometry'] ?? [], $motivos);
        if ($wkt === null) {
            $desc++;
            aviso("via #$i (oid $oid) descartada: " . implode(' | ', $motivos));
            continue;
        }
        $nombre = (string)($p['nombre'] ?? '');
        $clasif = (string)($p['clasif'] ?? '');
        $tipo   = (string)($p['tipo'] ?? '');
        $st->bind_param('issss', $oid, $nombre, $clasif, $tipo, $wkt);
        if (!$st->execute()) {
            $d->rollback();
            fallo("via #$i INSERT: " . $st->error);
        }
        $ins++;
    }
    if ($ins + $desc !== count($features)) {
        $d->rollback();
        fallo("vias CUADRE FALLIDO: leidos=" . count($features) . " insertados=$ins descartados=$desc");
    }
    $d->commit();
    $st->close();

    log_import($d, 'vias', basename(VIAS_GJ), null, count($features), $ins, $desc, 'lima_vias.geojson', true);
    ok_ln('vias: ' . count($features) . ' leidas -> ' . $ins . ' insertadas, ' . $desc . ' descartadas');
    if ($desc > 0) {
        fallo($desc . ' vias descartadas (revisa los avisos de arriba)');
    }

    enriquecer_vias($d);
}

function paso_negocio(): void
{
    $d = db();
    usar_bd($d);

    $tablas = ['giro_config', 'giro', 'zona', 'zona_estrato', 'servicio', 'precio',
               'alquiler_distrito', 'empresa', 'geo_cache'];

    foreach ($tablas as $t) {
        $existe = $d->query("SHOW TABLES LIKE '" . $d->real_escape_string($t) . "'")->num_rows > 0;
        if ($existe) {
            $d->query("DROP TABLE `$t`");
        }
        if ($d->query("CREATE TABLE `$t` LIKE `" . BD_ORIGEN . "`.`$t`") === false) {
            fallo("CREATE TABLE $t: " . $d->error);
        }
        if ($d->query("INSERT INTO `$t` SELECT * FROM `" . BD_ORIGEN . "`.`$t`") === false) {
            fallo("INSERT $t: " . $d->error);
        }
        $n = (int)$d->query("SELECT COUNT(*) FROM `$t`")->fetch_row()[0];
        printf("  %-22s %6d filas (copia desde %s)\n", $t, $n, BD_ORIGEN);
        log_import($d, 'negocio', BD_ORIGEN . '.' . $t, null, $n, $n, 0, 'copia estructura+datos', true);
    }
    aviso('re-ejecutar este paso sobrescribe la tabla empresa (la curaduria F4 se aplica despues)');
}

/**
 * DDL idempotente de la capa de locales (lo comparten 'rubros', 'osm' y
 * 'empresa', porque 'negocio' recrea la tabla empresa y borra estas claves).
 * Incluye el backfill de osm_id de los 'overpass' heredados sin id.
 */
function asegurar_ddl_empresa(mysqli $d): void
{
    $ddl = [
        'ALTER TABLE empresa ADD COLUMN IF NOT EXISTS osm_id VARCHAR(20) NULL',
        'ALTER TABLE empresa MODIFY COLUMN osm_id VARCHAR(20) NULL',
        'ALTER TABLE empresa ADD UNIQUE INDEX IF NOT EXISTS u_osm (osm_id)',
        'ALTER TABLE empresa ADD KEY IF NOT EXISTS k_lnglat (lng, lat)',
    ];
    foreach ($ddl as $q) {
        if ($d->query($q) === false) {
            fallo('empresa DDL: ' . $d->error . "\n  " . $q);
        }
    }
    // Los 1.947 'overpass' heredados de geobusiness no guardaron el id OSM:
    // se marcan como 'legacy:<id>' (unica, trazable y sin fingir un id real).
    if ($d->query(
        'UPDATE empresa SET osm_id = CONCAT("legacy:", id)
         WHERE fuente = "overpass" AND osm_id IS NULL'
    ) === false) {
        fallo('osm_id legacy: ' . $d->error);
    }
}

/**
 * G2 · Rubros de negocio e indices de la capa de locales.
 *
 *   giro.rubro    agrupa los 6 rubros del selector (los heredados se siembran;
 *                 los giros de OpenStreetMap se crean aqui)
 *   empresa       + osm_id (id OSM, clave unica -> import idempotente)
 *                 + k_lnglat (prefiltro espacial por caja de lat/lng)
 *
 * NOTA: no existe indice espacial en empresa.geom porque MariaDB exige NOT NULL
 * ("All parts of a SPATIAL index must be NOT NULL") y F4 deja geom = NULL sin
 * coordenada. El preiltro se hace con el b-tree (lng,lat) y la metrica exacta
 * con ST_Distance/ST_Distance_Sphere como segundo filtro.
 *
 * Idempotente: 'negocio' recrea las tablas, asi que este paso corre siempre
 * despues de el (orden de 'todo': negocio -> rubros -> osm -> empresa).
 */
function paso_rubros(): void
{
    $d = db();
    usar_bd($d);
    $t0 = microtime(true);

    $ddl = [
        'ALTER TABLE giro ADD COLUMN IF NOT EXISTS rubro VARCHAR(30) NOT NULL DEFAULT "otros"',
        'ALTER TABLE giro ADD INDEX IF NOT EXISTS k_rubro (rubro)',
    ];
    foreach ($ddl as $q) {
        if ($d->query($q) === false) {
            fallo('rubros DDL: ' . $d->error . "\n  " . $q);
        }
    }
    asegurar_ddl_empresa($d);

    // 1) rubro de los giros heredados de geobusiness
    $caso = [];
    foreach (GIROS_HEREDADOS as $slug => $rubro) {
        if (!isset(RUBROS[$rubro])) {
            fallo("GIROS_HEREDADOS[$slug] -> rubro '$rubro' no esta en RUBROS");
        }
        $caso[] = "WHEN '$slug' THEN '$rubro'";
    }
    $q = 'UPDATE giro SET rubro = CASE slug ' . implode(' ', $caso) . ' ELSE rubro END
          WHERE slug IN (' . implode(',', array_map(fn($s) => "'" . $d->real_escape_string($s) . "'", array_keys(GIROS_HEREDADOS))) . ')';
    if ($d->query($q) === false) {
        fallo('giro.rubro (heredados): ' . $d->error);
    }

    // 2) giros nuevos de OpenStreetMap
    $nuevos = 0;
    $st = $d->prepare('INSERT IGNORE INTO giro (slug, nombre, rubro) VALUES (?,?,?)');
    foreach (GIROS_OSM as $slug => [$nombre, $rubro]) {
        if (!isset(RUBROS[$rubro])) {
            fallo("GIROS_OSM[$slug] -> rubro '$rubro' no esta en RUBROS");
        }
        $st->bind_param('sss', $slug, $nombre, $rubro);
        if (!$st->execute()) {
            fallo("giro '$slug': " . $st->error);
        }
        $nuevos += $st->affected_rows > 0 ? 1 : 0;
    }
    $st->close();

    // 3) informe
    $total = (int)$d->query('SELECT COUNT(*) FROM giro')->fetch_row()[0];
    $porRubro = [];
    $r = $d->query('SELECT rubro, COUNT(*) FROM giro GROUP BY rubro ORDER BY rubro');
    while ($row = $r->fetch_row()) {
        $porRubro[$row[0]] = (int)$row[1];
    }
    $sinRubro = (int)$d->query('SELECT COUNT(*) FROM empresa e JOIN giro g ON g.id = e.giro_id
                                WHERE g.rubro IS NULL OR g.rubro = ""')->fetch_row()[0];
    $osm = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE osm_id IS NOT NULL')->fetch_row()[0];

    log_import($d, 'rubros', null, null, $total, $total, 0, json_encode($porRubro, JSON_UNESCAPED_UNICODE), $sinRubro === 0);

    printf("  giros: %d (%d nuevos de OSM)  (%.1fs)\n", $total, $nuevos, microtime(true) - $t0);
    ok_ln('rubros: ' . implode(' · ', array_map(fn($k, $v) => "$k=$v", array_keys($porRubro), $porRubro)));
    ok_ln('indices: giro.k_rubro · empresa.u_osm · empresa.k_lnglat  (sin indice espacial por geom NULL)');
    printf("  empresa: %d con osm_id (0 hasta ejecutar el paso: osm)\n", $osm);
    $check = fn(bool $c, string $n, string $det) => $c ? ok_ln("$n -> $det") : fallo("$n -> $det");
    $check($sinRubro === 0, 'empresa con giro con rubro', "$sinRubro sin rubro");
    foreach (array_keys(RUBROS) as $r0) {
        $check(isset($porRubro[$r0]) && $porRubro[$r0] > 0, "rubro '$r0'", $porRubro[$r0] . ' giros');
    }
}

/**
 * Verifica con geometria donde cae realmente cada manzana y llena:
 *   ubigeo_geom : distrito que contiene al centroide (NULL si no cae en ninguno)
 *   pip         : 1 dentro · 2 borde · 3 otro distrito · 4 fuera de Lima
 * El ubigeo declarado por la fuente NUNCA se modifica.
 */
function paso_ubicacion(): void
{
    $d = db();
    usar_bd($d);
    $t0 = microtime(true);

    // 1) centroide dentro del distrito declarado?
    if ($d->query(
        'UPDATE manzana m JOIN distrito d ON d.ubigeo = m.ubigeo
         SET m.pip = CASE WHEN ST_Contains(d.geom, ST_Centroid(m.geom)) THEN 1 ELSE 0 END'
    ) === false) {
        fallo('clasificacion base: ' . $d->error);
    }

    // 2) distrito que contiene realmente al centroide (solo los que fallaron)
    if ($d->query(
        'UPDATE manzana m JOIN distrito d2 ON ST_Contains(d2.geom, ST_Centroid(m.geom))
         SET m.ubigeo_geom = d2.ubigeo WHERE m.pip = 0'
    ) === false) {
        fallo('ubigeo_geom: ' . $d->error);
    }
    if ($d->query('UPDATE manzana SET ubigeo_geom = ubigeo WHERE pip = 1') === false) {
        fallo('ubigeo_geom (pip=1): ' . $d->error);
    }

    // 3) sin distrito real: el poligono toca al menos su distrito declarado?
    if ($d->query(
        'UPDATE manzana m JOIN distrito d ON d.ubigeo = m.ubigeo
         SET m.pip = CASE WHEN ST_Intersects(m.geom, d.geom) THEN 2 ELSE 4 END
         WHERE m.pip = 0 AND m.ubigeo_geom IS NULL'
    ) === false) {
        fallo('borde/fuera: ' . $d->error);
    }

    // 4) caen dentro de otro distrito de Lima
    if ($d->query('UPDATE manzana SET pip = 3 WHERE pip = 0 AND ubigeo_geom IS NOT NULL') === false) {
        fallo('otro distrito: ' . $d->error);
    }

    $sin = (int)$d->query('SELECT COUNT(*) FROM manzana WHERE pip = 0')->fetch_row()[0];
    $tot = (int)$d->query('SELECT COUNT(*) FROM manzana')->fetch_row()[0];
    $r   = $d->query('SELECT pip, COUNT(*) FROM manzana GROUP BY pip ORDER BY pip');
    $desglose = [];
    while ($row = $r->fetch_row()) {
        $desglose[] = "pip{$row[0]}={$row[1]}";
    }
    log_import($d, 'ubicacion', null, null, $tot, $tot - $sin, $sin, implode(' ', $desglose), $sin === 0);
    printf("  clasificadas: %d/%d  (%s)  %.1fs\n", $tot - $sin, $tot, implode(' · ', $desglose), microtime(true) - $t0);
    if ($sin > 0) {
        fallo("$sin manzanas sin clasificar");
    }
    ok_ln('ubigeo declarado intacto; ubigeo_geom = distrito real por centroide');
}

/**
 * F4 · Geocodificacion de empresa por geometria.
 * Reglas (el ubigeo declarado NUNCA se modifica):
 *   geom           = POINT(lng,lat); NULL si no hay coordenada
 *   ubigeo_geom    = distrito que contiene al punto (NULL si cae fuera de los 43)
 *   dist_borde_m   = distancia al borde del distrito DECLARADO (aprox. planar)
 *   en_limite      = 1 si dist_borde_m <= 25 m (caso limite de frontera)
 *   precision_coord
 *     'exacta'   dentro del distrito declarado y a mas de 25 m del borde
 *     'zona'     dentro del distrito pero pegado al borde, o dentro de OTRO distrito
 *     'distrito' sin coordenada o fuera de Lima: solo sirve el ubigeo declarado
 */
// ---------------------------------------------------------------- G3 · OSM

/** UA propia: Overpass devuelve 406 con UA "Mozilla" o con la por defecto. */
const OVERPASS_UA = 'GeoMetropolitano/1.0 (importador local de Lima)';
const OVERPASS_URLS = [
    'https://overpass-api.de/api/interpreter',
    'https://z.overpass-api.de/api/interpreter',
    'https://overpass.kumi.systems/api/interpreter',
];

/** Margen territorial hacia fuera del poligono distrital (m). */
const MARGEN_M = 100;
/** Umbral de duplicado por proximidad (m) dentro del mismo rubro. */
const DUP_M = 15;

/** Tags OSM que alimentan cada rubro: rubro => [[etiqueta, valor, giro], ...] */
const TAGS_OSM = [
    'cuidado' => [
        ['shop',    'hairdresser', 'barberia'],
        ['shop',    'beauty',      'belleza'],
        ['shop',    'cosmetics',   'cosmeticos'],
    ],
    'gastronomia' => [
        ['amenity', 'restaurant', 'restaurante'],
        ['amenity', 'cafe',       'cafe'],
        ['amenity', 'fast_food',  'comida-rapida'],
        ['amenity', 'bar',        'bar'],
    ],
    'alimentos' => [
        ['shop',    'bakery',      'panaderia'],
        ['shop',    'supermarket', 'supermercado'],
        ['shop',    'convenience', 'minimarket'],
        ['shop',    'greengrocer', 'verduleria'],
    ],
    'salud' => [
        ['amenity', 'pharmacy', 'farmacia'],
        ['amenity', 'dentist',  'dentista'],
        ['amenity', 'clinic',   'clinica'],
        ['amenity', 'doctors',  'consultorio'],
    ],
    'financiero' => [
        ['amenity', 'bank', 'banco'],
        ['amenity', 'atm',  'cajero'],
    ],
    'automotriz' => [
        ['shop',    'car_repair', 'taller'],
        ['shop',    'car_parts',  'repuestos'],
        ['amenity', 'fuel',       'grifo'],
    ],
];

/** Tags OSM que alimentan las anclas de la 4a dimension: tipo => [[etiqueta, valor], ...] */
const TAGS_ANCLA_OSM = [
    'educacion' => [
        ['amenity', 'school'],
        ['amenity', 'college'],
        ['amenity', 'university'],
        ['amenity', 'kindergarten'],
    ],
    'transporte' => [
        ['highway', 'bus_stop'],
        ['railway', 'station'],
        ['railway', 'tram_stop'],
        ['amenity', 'bus_station'],
        ['amenity', 'parking'],
    ],
    // Servicios publicos y de proximidad que NO son locales comerciales (eso
    // ya lo mide el Ecosistema con `empresa`): farmacias, mercados, parques,
    // jardines, plazas, bomberos, comisarias, bibliotecas, correos,
    // municipalidades y templos.
    'servicios' => [
        ['amenity', 'pharmacy'],
        ['amenity', 'marketplace'],
        ['amenity', 'fire_station'],
        ['amenity', 'police'],
        ['amenity', 'library'],
        ['amenity', 'post_office'],
        ['amenity', 'townhall'],
        ['amenity', 'place_of_worship'],
        ['leisure', 'park'],
        ['leisure', 'garden'],
        ['place', 'square'],
    ],
    // Ocio y vida cultural/nocturna: atrae flujo de personas en horario no
    // laboral y marca zonas de actividad (los centros comerciales cuentan
    // como polos de atraccion, no como locales del Ecosistema).
    'ocio' => [
        ['amenity', 'cinema'],
        ['amenity', 'theatre'],
        ['amenity', 'arts_centre'],
        ['amenity', 'music_venue'],
        ['amenity', 'nightclub'],
        ['amenity', 'casino'],
        ['amenity', 'bowling_alley'],
        ['tourism', 'museum'],
        ['tourism', 'art_gallery'],
        ['shop', 'mall'],
    ],
    // Deporte y actividad fisica (sin piscinas: leisure=swimming_pool en Lima
    // son sobre todo piscinas privadas de vivienda, 2.563, que no son anclas).
    'deporte' => [
        ['leisure', 'pitch'],
        ['leisure', 'fitness_centre'],
        ['leisure', 'sports_centre'],
        ['leisure', 'stadium'],
        ['leisure', 'track'],
    ],
    // Turismo y alojamiento: flujo visitante y estancia.
    'turismo' => [
        ['tourism', 'hotel'],
        ['tourism', 'hostel'],
        ['tourism', 'guest_house'],
        ['tourism', 'attraction'],
        ['tourism', 'viewpoint'],
    ],
];

/** Vida del caché de Overpass en disco (anclas/.cache-osm-*.json). */
const OSM_ANCLA_CACHE_DIAS = 7;

/** Vida del caché del padrón MINEDU (anclas/.cache-minedu-padron.json). */
const MINEDU_CACHE_DIAS = 7;

/**
 * Versión del caché MINEDU. La v1 solo guardaba campos de identificación; la
 * v2 añade alumnos/docentes/secciones/imputado. Si el fichero en disco no
 * declara esta versión se descarga de nuevo (una sola vez, reanudable).
 */
const MINEDU_CACHE_VERSION = 2;

/**
 * Radio de cobertura OSM para deduplicar un local MINEDU: si a menos de esta
 * distancia ya hay una ancla de educacion (OSM o un local MINEDU previo del
 * mismo grupo), el local se considera ya mapeado y no se inserta.
 */
const MINEDU_COBERTURA_M = 100;

/** API XML paginada del padrón de IIEE (ESCALE / MINEDU). */
const MINEDU_API = 'https://escale.minedu.gob.pe/padron/rest/instituciones';

/**
 * Elements de un tipo desde Overpass, con caché en disco: la consulta tarda
 * ~1 minuto por tipo y es el cuello de botella de re-ejecutar `anclas`. El
 * JSON crudo se guarda en anclas/.cache-osm-<tipo>.json y se reusa durante
 * OSM_ANCLA_CACHE_DIAS dias; para forzar una consulta nueva, borrar el fichero.
 *
 * @return array<int, array> elements de Overpass (nodos y ways con center)
 */
function anclas_osm_elements(string $tipo, array $tags, float $s, float $w, float $n, float $e): array
{
    $fich = ANCLAS_DIR . '/.cache-osm-' . $tipo . '.json';
    if (is_file($fich) && (time() - (int)filemtime($fich)) < OSM_ANCLA_CACHE_DIAS * 86400) {
        $j = json_decode((string)file_get_contents($fich), true);
        if (is_array($j) && isset($j['elements']) && is_array($j['elements'])) {
            printf("  overpass %s: %d elements desde caché (%s)\n",
                $tipo, count($j['elements']), (string)($j['consultado'] ?? '?'));
            return $j['elements'];
        }
    }
    $elems = overpass(overpass_query($tags, $s, $w, $n, $e), 'ancla-' . $tipo);
    file_put_contents($fich, json_encode(
        ['consultado' => date('c'), 'elements' => $elems],
        JSON_UNESCAPED_UNICODE
    ));
    return $elems;
}

/**
 * Anclas de la 4a dimension desde OpenStreetMap: educacion, transporte,
 * servicios, ocio, deporte y turismo. RENIPRESS solo cubre salud; con esto
 * `n_*` dejan de estar a 0 y el radio de RADIO_ANCLA_M cuenta los seis tipos.
 * Usa el mismo cliente Overpass (mirrors + reintentos) y la misma caja de
 * distritos que los POIs de G3. Idempotente: cada tipo se borra y se vuelve
 * a cargar en una sola transaccion (INSERT IGNORE sobre la clave unica
 * tipo+codigo).
 *
 * @return array{educacion:int, transporte:int, servicios:int, ocio:int, deporte:int, turismo:int} insertados por tipo
 */
function anclas_osm(): array
{
    $d = db();
    usar_bd($d);
    [$s, $w, $n, $e] = bbox_distritos(0.01);

    $rf = $d->query("SELECT id FROM fuente WHERE clave = 'osm-anclas'");
    if (!$rf || !($fr = $rf->fetch_row())) {
        fallo('anclas_osm: falta la fuente osm-anclas -> ejecuta: importar.php anclas');
    }
    $fid = (int)$fr[0];

    $res = ['educacion' => 0, 'transporte' => 0, 'servicios' => 0,
            'ocio' => 0, 'deporte' => 0, 'turismo' => 0];
    foreach (TAGS_ANCLA_OSM as $tipo => $tags) {
        $elems = anclas_osm_elements($tipo, $tags, $s, $w, $n, $e);

        // DELETE + ~15 mil INSERT en una sola transaccion: sin ella el paso
        // se come un commit por fila y tarda minutos de mas.
        $d->query('START TRANSACTION');
        if ($d->query("DELETE FROM ancla WHERE tipo = '$tipo'") === false) {
            fallo("anclas_osm DELETE $tipo: " . $d->error);
        }
        // indice etiqueta => valores aceptados, para decir cual caso cada elemento
        $porClave = [];
        foreach ($tags as [$k, $v]) {
            $porClave[$k][$v] = true;
        }
        $st = $d->prepare(
            'INSERT IGNORE INTO ancla (tipo, subtipo, codigo, nombre, ubigeo, categoria, estado, fuente_id, geom)
             VALUES (?,?,?,?,?,?,?,?,ST_GeomFromText(?,0))'
        );
        if (!$st) {
            fallo('anclas_osm PREPARE: ' . $d->error);
        }
        foreach ($elems as $el) {
            $lat = isset($el['lat']) ? (float)$el['lat'] : (float)($el['center']['lat'] ?? NAN);
            $lng = isset($el['lon']) ? (float)$el['lon'] : (float)($el['center']['lon'] ?? NAN);
            if (!is_finite($lat) || !is_finite($lng)) {
                continue;
            }
            $tg  = $el['tags'] ?? [];
            $sub = null;
            foreach ($porClave as $k => $vals) {
                if (isset($tg[$k]) && isset($vals[$tg[$k]])) {
                    $sub = $tg[$k];
                    break;
                }
            }
            if ($sub === null) {
                continue;
            }
            $tipoS = $tipo;
            $cod   = 'osm:' . $el['id'];
            $nomA  = isset($tg['name']) ? mb_substr((string)$tg['name'], 0, 200, 'UTF-8') : null;
            $subS  = mb_substr($sub, 0, 60, 'UTF-8');
            $ubi   = null;
            $cat   = null;
            $est   = 'ACTIVO';
            $wkt   = sprintf('POINT(%.7f %.7f)', $lng, $lat);
            $st->bind_param('sssssssis', $tipoS, $subS, $cod, $nomA, $ubi, $cat, $est, $fid, $wkt);
            if (!$st->execute()) {
                $st->close();
                fallo('anclas_osm INSERT ' . $cod . ': ' . $st->error);
            }
            $res[$tipo] += $st->affected_rows === 1 ? 1 : 0;
        }
        $st->close();
        $d->query('COMMIT');
    }
    return $res;
}

/**
 * GET con reintentos y backoff sobre la API del padrón MINEDU (ESCALE).
 * Devuelve el cuerpo XML o aborta con `fallo`: nunca se importa una página
 * a medias.
 */
function minedu_get(string $url): string
{
    $ultimo = 'sin intentos';
    for ($try = 0; $try < 4; $try++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_HTTPHEADER     => ['Accept: application/xml, text/xml, */*', 'User-Agent: ' . OVERPASS_UA],
        ]);
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($raw !== false && $code === 200) {
            return (string) $raw;
        }
        $ultimo = "code=$code err=$err";
        usleep((500 + $try * 1500) * 1000);
    }
    fallo('minedu (' . parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY) . '): ' . $ultimo);
}

/**
 * Un distrito del padrón: cuenta + páginas de 50 instituciones, filtrado a
 * ACTIVOS con coordenadas, agrupado por `codlocal` (varias instituciones
 * pueden compartir local: primaria y secundaria en el mismo edificio).
 *
 * @return array<string, array<string,string>> indexado por codlocal
 */
function minedu_distrito(string $ubi): array
{
    $cuenta = (int) trim(minedu_get(MINEDU_API . '/cuenta?ubigeo=' . $ubi));
    if ($cuenta <= 0) {
        return [];
    }
    $locales = [];
    $leidas  = 0;
    $start   = 0;
    while ($leidas < $cuenta) {
        $raw = minedu_get(MINEDU_API . '?ubigeo=' . $ubi . '&start=' . $start);
        $sx  = @simplexml_load_string($raw);
        if ($sx === false) {
            fallo("minedu $ubi start=$start: XML invalido");
        }
        $items = $sx->items;
        $cnt   = count($items);
        if ($cnt === 0) {
            break;
        }
        foreach ($items as $it) {
            $lat      = trim((string) ($it->nlatIE ?? ''));
            $lng      = trim((string) ($it->nlongIE ?? ''));
            $codlocal = (string) ($it->codlocal ?? '');
            if ($codlocal === '' || $lat === '' || $lng === '') {
                continue;
            }
            if ((string) ($it->estado->valor ?? '') !== 'Activo') {
                continue;
            }
            // estadistica/talumno y hermanos: population cautiva del local.
            // Un codlocal puede agrupar varias IIEE (primaria + secundaria en
            // el mismo edificio), así que se SUMA, nunca se sobrescribe.
            $est = $it->estadistica ?? null;
            $alumnos   = $est !== null ? max(0, (int)(string)($est->talumno  ?? 0)) : 0;
            $docentes  = $est !== null ? max(0, (int)(string)($est->tdocente ?? 0)) : 0;
            $secciones = $est !== null ? max(0, (int)(string)($est->tseccion ?? 0)) : 0;
            $imputado  = $est !== null && isset($est->imputado) ? (int)(string)$est->imputado : null;

            if (!isset($locales[$codlocal])) {
                $niveles = [];
                foreach (($it->nivelModalidad ?? []) as $nm) {
                    $v = trim((string) ($nm->valor ?? ''));
                    if ($v !== '') {
                        $niveles[$v] = true;
                    }
                }
                $locales[$codlocal] = [
                    'ubigeo'    => $ubi,
                    'codlocal'  => $codlocal,
                    'nombre'    => trim((string) ($it->cenEdu ?? '')),
                    'direccion' => trim((string) ($it->dirCen ?? '')),
                    'area'      => trim((string) ($it->area->valor ?? '')),
                    'lat'       => $lat,
                    'lng'       => $lng,
                    'niveles'   => implode('|', array_keys($niveles)),
                    'instituciones' => 1,
                    'alumnos'   => $alumnos,
                    'docentes'  => $docentes,
                    'secciones' => $secciones,
                    'imputado'  => $imputado,
                ];
            } else {
                $locales[$codlocal]['instituciones']++;
                $locales[$codlocal]['alumnos']   += $alumnos;
                $locales[$codlocal]['docentes']  += $docentes;
                $locales[$codlocal]['secciones'] += $secciones;
                if ($imputado !== null && ($locales[$codlocal]['imputado'] === null
                        || $imputado > $locales[$codlocal]['imputado'])) {
                    $locales[$codlocal]['imputado'] = $imputado;
                }
            }
        }
        $leidas += $cnt;
        $start  += 50;
        if ($cnt < 50) {
            break;
        }
        usleep(120000);
    }
    return $locales;
}

/**
 * Locales educativos ACTIVOS del padrón MINEDU en los 43 distritos.
 *
 * Fuente: API XML paginada de ESCALE (`/padron/rest/instituciones`), con
 * lat/lng en `nlatIE`/`nlongIE`. Caché en `anclas/.cache-minedu-padron.json`
 * durante MINEDU_CACHE_DIAS dias y reanudable por distrito: cada distrito se
 * persiste al completarse, asi un corte de red no obliga a repetir los ya
 * descargados (igual que el caché de Overpass, pero por bloque).
 *
 * @return array<int, array<string,string>> filas con ubigeo, codlocal, nombre, lat, lng, ...
 */
function minedu_locales(): array
{
    $fich   = ANCLAS_DIR . '/.cache-minedu-padron.json';
    $cache  = ['version' => MINEDU_CACHE_VERSION, 'consultado' => null, 'completo' => false, 'ubigeos' => []];
    $fresco = false;
    if (is_file($fich)) {
        $j = json_decode((string) file_get_contents($fich), true);
        if (is_array($j) && isset($j['ubigeos']) && is_array($j['ubigeos'])) {
            // La version se lee del JSON crudo: array_merge con el default v2
            // disfrazaría un caché v1 como vigente y perderíamos la matrícula.
            $version = isset($j['version']) ? (int)$j['version'] : 1;
            $cache  = array_merge($cache, $j);
            $cache['version'] = $version;
            $fresco = $version >= MINEDU_CACHE_VERSION && !empty($cache['completo'])
                && (time() - (int) filemtime($fich)) < MINEDU_CACHE_DIAS * 86400;
        }
    }
    // La v1 no trae estadísticas: se descarta entera y se reanuda desde cero.
    if ((int)($cache['version'] ?? 0) < MINEDU_CACHE_VERSION) {
        aviso('minedu: caché sin alumnos/docentes (v'
            . (int)($cache['version'] ?? 1) . ' -> v' . MINEDU_CACHE_VERSION . '), re-descargando el padrón');
        $cache  = ['version' => MINEDU_CACHE_VERSION, 'consultado' => null,
                   'completo' => false, 'ubigeos' => []];
        $fresco = false;
    }

    $aplanar = function (array $cache): array {
        $out = [];
        foreach ($cache['ubigeos'] as $ubi => $locales) {
            foreach ($locales as $codlocal => $l) {
                $out[$ubi . ':' . $codlocal] = $l;
            }
        }
        return $out;
    };

    if ($fresco) {
        $filas = $aplanar($cache);
        printf("  minedu: %d locales desde caché (%s)\n", count($filas), (string) $cache['consultado']);
        return $filas;
    }

    $d = db();
    usar_bd($d);
    $ru = $d->query('SELECT ubigeo FROM distrito ORDER BY ubigeo');
    if (!$ru) {
        fallo('minedu distritos: ' . $d->error);
    }
    $ubigeos = [];
    while ($f = $ru->fetch_row()) {
        $ubigeos[] = (string) $f[0];
    }
    $pend = array_values(array_diff($ubigeos, array_keys($cache['ubigeos'])));
    if ($pend !== []) {
        printf("  minedu: descargando %d distritos (%d en caché)\n",
            count($pend), count($cache['ubigeos']));
    }

    $t0 = microtime(true);
    foreach ($pend as $ubi) {
        $cache['ubigeos'][$ubi] = minedu_distrito($ubi);
        $cache['consultado']    = date('c');
        $cache['version']       = MINEDU_CACHE_VERSION;
        $cache['completo']      = array_diff($ubigeos, array_keys($cache['ubigeos'])) === [];
        file_put_contents($fich, json_encode($cache, JSON_UNESCAPED_UNICODE));
        printf("  minedu %s: %d locales (%.0f s)\n",
            $ubi, count($cache['ubigeos'][$ubi]), microtime(true) - $t0);
    }
    if (!$cache['completo']) {
        $faltan = implode(',', array_diff($ubigeos, array_keys($cache['ubigeos'])));
        fallo("minedu: descarga incompleta, faltan $faltan -> re-ejecuta 'importar.php anclas'");
    }
    return $aplanar($cache);
}

/**
 * Anclas MINEDU: locales del padrón que OpenStreetMap no cubre a
 * MINEDU_COBERTURA_M. Idempotente: borra `codigo LIKE 'minedu:%'` y recarga
 * en una sola transaccion. La fuente `minedu-padron` debe existir (FK).
 *
 * @param int $fid id de la fuente `minedu-padron`
 * @return array{locales:int, fuera_bbox:int, cubiertos:int, insertados:int}
 */
function minedu_insertar(int $fid): array
{
    $d = db();
    usar_bd($d);

    $locales = minedu_locales();
    [$s, $w, $n, $e] = bbox_distritos();

    $fuera = 0;
    $cand  = [];
    foreach ($locales as $l) {
        $lat = (float) $l['lat'];
        $lng = (float) $l['lng'];
        if ($lng < $w || $lng > $e || $lat < $s || $lat > $n) {
            $fuera++;
            continue;
        }
        $cand[] = [$lng, $lat, $l];
    }

    // Borra la carga anterior (solo las filas MINEDU) antes de medir la
    // cobertura OSM, para no deduplicar contra si misma.
    if ($d->query("DELETE FROM ancla WHERE codigo LIKE 'minedu:%'") === false) {
        fallo('minedu DELETE: ' . $d->error);
    }

    // Rejilla de las anclas de educacion ya en tabla (OSM, porque
    // `anclas_osm` corre antes en este paso): 0.01 deg ≈ 1,1 km de celda.
    $grid = [];
    $rf   = $d->query("SELECT ST_X(geom), ST_Y(geom) FROM ancla WHERE tipo = 'educacion'");
    if (!$rf) {
        fallo('minedu rejilla OSM: ' . $d->error);
    }
    while ($f = $rf->fetch_row()) {
        $grid[sprintf('%.0f,%.0f', floor((float) $f[0] / 0.01), floor((float) $f[1] / 0.01))][] =
            [(float) $f[0], (float) $f[1]];
    }

    $st = $d->prepare(
        'INSERT IGNORE INTO ancla (tipo, subtipo, codigo, nombre, ubigeo, categoria, estado, fuente_id, geom)
         VALUES ("educacion",?,?,?,?,?,?,?,ST_GeomFromText(?,0))'
    );
    if (!$st) {
        fallo('minedu PREPARE: ' . $d->error);
    }

    $cubiertos = 0;
    $insert    = 0;
    $cosLat    = cos(deg2rad(-12.1));

    $d->query('START TRANSACTION');
    foreach ($cand as [$lng, $lat, $l]) {
        $mejor = INF;
        $cx    = (int) floor($lng / 0.01);
        $cy    = (int) floor($lat / 0.01);
        for ($dx = -1; $dx <= 1 && $mejor > MINEDU_COBERTURA_M; $dx++) {
            for ($dy = -1; $dy <= 1 && $mejor > MINEDU_COBERTURA_M; $dy++) {
                $k = ($cx + $dx) . ',' . ($cy + $dy);
                if (!isset($grid[$k])) {
                    continue;
                }
                foreach ($grid[$k] as [$ox, $oy]) {
                    $dlon = ($ox - $lng) * 111320 * $cosLat;
                    $dlat = ($oy - $lat) * 110540;
                    $dd   = sqrt($dlon * $dlon + $dlat * $dlat);
                    if ($dd < $mejor) {
                        $mejor = $dd;
                    }
                }
            }
        }
        if ($mejor <= MINEDU_COBERTURA_M) {
            $cubiertos++;
            continue;
        }

        $sub  = $l['niveles'] !== '' ? mb_substr($l['niveles'], 0, 60, 'UTF-8') : null;
        $cod  = 'minedu:' . $l['codlocal'];
        $nom  = $l['nombre'] !== '' ? mb_substr($l['nombre'], 0, 200, 'UTF-8') : null;
        $ubi  = $l['ubigeo'];
        $cat  = $l['area'] !== '' ? mb_substr($l['area'], 0, 20, 'UTF-8') : null;
        $est  = 'ACTIVO';
        $wkt  = sprintf('POINT(%.7f %.7f)', $lng, $lat);
        $st->bind_param('ssssssis', $sub, $cod, $nom, $ubi, $cat, $est, $fid, $wkt);
        if (!$st->execute()) {
            $st->close();
            $d->query('ROLLBACK');
            fallo('minedu INSERT ' . $cod . ': ' . $st->error);
        }
        $insert += $st->affected_rows === 1 ? 1 : 0;
    }
    $st->close();
    $d->query('COMMIT');

    return [
        'locales'    => count($locales),
        'fuera_bbox' => $fuera,
        'cubiertos'  => $cubiertos,
        'insertados' => $insert,
    ];
}

/**
 * Padrón MINEDU COMPLETO -> `minedu_local` (una fila por codlocal, con
 * alumnos/docentes/secciones). Se guarda aparte de `ancla` porque esa tabla
 * solo conserva los locales no cubiertos por OSM: descartar los otros nos
 * quitaría el 80 % de la población cautiva que queremos medir.
 * Idempotente: borra la tabla y la recarga en una sola transacción.
 *
 * @return array{locales:int, fuera_bbox:int, insertados:int, alumnos:int, docentes:int}
 */
function minedu_local_insertar(int $fid): array
{
    $d = db();
    usar_bd($d);

    $locales = minedu_locales();
    [$s, $w, $n, $e] = bbox_distritos();

    if ($d->query('DELETE FROM minedu_local') === false) {
        fallo('minedu_local DELETE: ' . $d->error);
    }

    $st = $d->prepare(
        'INSERT INTO minedu_local
           (codlocal, ubigeo, nombre, direccion, area, niveles, instituciones,
            alumnos, docentes, secciones, imputado, fuente_id, geom)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,ST_GeomFromText(?,0))'
    );
    if (!$st) {
        fallo('minedu_local PREPARE: ' . $d->error);
    }

    $fuera    = 0;
    $insert   = 0;
    $alumnos  = 0;
    $docentes = 0;

    $d->query('START TRANSACTION');
    foreach ($locales as $l) {
        $lat = (float) $l['lat'];
        $lng = (float) $l['lng'];
        if ($lng < $w || $lng > $e || $lat < $s || $lat > $n) {
            $fuera++;
            continue;
        }
        $cod  = mb_substr((string)$l['codlocal'], 0, 40, 'UTF-8');
        $ubi  = mb_substr((string)$l['ubigeo'], 0, 6, 'UTF-8');
        $nom  = $l['nombre'] !== '' ? mb_substr($l['nombre'], 0, 200, 'UTF-8') : null;
        $dir  = $l['direccion'] !== '' ? mb_substr($l['direccion'], 0, 250, 'UTF-8') : null;
        $are  = $l['area'] !== '' ? mb_substr($l['area'], 0, 20, 'UTF-8') : null;
        $niv  = $l['niveles'] !== '' ? mb_substr($l['niveles'], 0, 120, 'UTF-8') : null;
        $alu  = max(0, (int)($l['alumnos'] ?? 0));
        $doc  = max(0, (int)($l['docentes'] ?? 0));
        $sec  = max(0, (int)($l['secciones'] ?? 0));
        $ins  = max(0, (int)($l['instituciones'] ?? 0));
        $imp  = isset($l['imputado']) && $l['imputado'] !== null ? (string)(int)$l['imputado'] : null;
        $wkt  = sprintf('POINT(%.7f %.7f)', $lng, $lat);

        // 6s (cod..niveles) + 4i + 1s (imputado) + 1i (fuente) + 1s (wkt)
        $st->bind_param('ssssssiiiisis', $cod, $ubi, $nom, $dir, $are, $niv,
            $ins, $alu, $doc, $sec, $imp, $fid, $wkt);
        if (!$st->execute()) {
            $st->close();
            $d->query('ROLLBACK');
            fallo('minedu_local INSERT ' . $cod . ': ' . $st->error);
        }
        $insert  += $st->affected_rows === 1 ? 1 : 0;
        $alumnos += $alu;
        $docentes += $doc;
    }
    $st->close();
    $d->query('COMMIT');

    return [
        'locales'    => count($locales),
        'fuera_bbox' => $fuera,
        'insertados' => $insert,
        'alumnos'    => $alumnos,
        'docentes'   => $docentes,
    ];
}

/**
 * Consulta Overpass (mirrors + reintentos con backoff) -> elements.
 * Aborta con el detalle del ultimo error: nunca se importa a medias en silencio.
 */
function overpass(string $q, string $rubro): array
{
    $ultimo = 'sin intentos';
    foreach (OVERPASS_URLS as $url) {
        for ($try = 0; $try < 2; $try++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query(['data' => $q]),
                CURLOPT_HTTPHEADER     => ['User-Agent: ' . OVERPASS_UA, 'Accept: application/json'],
                CURLOPT_TIMEOUT        => 120,
            ]);
            $raw  = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            if ($raw !== false && $code === 200) {
                $j = json_decode($raw, true);
                if (is_array($j) && isset($j['elements']) && is_array($j['elements'])) {
                    return $j['elements'];
                }
                $ultimo = "$url -> JSON invalido: " . substr((string) $raw, 0, 160);
            } else {
                $ultimo = "$url -> code=$code err=$err body=" . substr((string) $raw, 0, 160);
            }
            sleep($try + 1);
        }
    }
    fallo("overpass ($rubro): $ultimo");
}

/**
 * Caja geografica de los 43 distritos (+/- margen), leida de distrito.geom.
 * @return array{0:float,1:float,2:float,3:float} [s, w, n, e]
 */
function bbox_distritos(float $margen = 0.01): array
{
    $d = db();
    usar_bd($d);
    $s = 90.0;
    $w = 180.0;
    $n = -90.0;
    $e = -180.0;
    $r = $d->query('SELECT ST_AsText(ST_Envelope(geom)) FROM distrito');
    if ($r === false) {
        fallo('bbox distritos: ' . $d->error);
    }
    while ($row = $r->fetch_row()) {
        preg_match_all('/-?\d+(?:\.\d+)?/', (string) $row[0], $m);
        $nums = array_map('floatval', $m[0]);
        for ($i = 0; $i + 1 < count($nums); $i += 2) {
            $lng = $nums[$i];
            $lat = $nums[$i + 1];
            if ($lng < $w) { $w = $lng; }
            if ($lng > $e) { $e = $lng; }
            if ($lat < $s) { $s = $lat; }
            if ($lat > $n) { $n = $lat; }
        }
    }
    if ($w > $e) {
        fallo('bbox distritos: no se pudieron leer las envolventes');
    }
    return [$s - $margen, $w - $margen, $n + $margen, $e + $margen];
}

/** Arma la consulta Overpass de un rubro (nodos + vías con centro). */
function overpass_query(array $tags, float $s, float $w, float $n, float $e): string
{
    $porClave = [];
    foreach ($tags as [$k, $v]) {
        $porClave[$k][] = $v;
    }
    $partes = [];
    foreach ($porClave as $k => $vals) {
        $re = '^(' . implode('|', array_map(fn($v) => preg_quote($v, '/'), $vals)) . ')$';
        foreach (['node', 'way'] as $tipo) {
            $partes[] = sprintf('[out:json][timeout:120];%s["%s"~"%s"](%F,%F,%F,%F);',
                $tipo, $k, $re, $s, $w, $n, $e);
        }
    }
    // una sola peticion por rubro: ( nodo...; via...; ) out center;
    $union = array_map(fn($p) => substr($p, strlen('[out:json][timeout:120];')), $partes);
    return '[out:json][timeout:120];(' . implode('', $union) . ');out center;';
}

/**
 * G3 · Importa los POIs de OpenStreetMap a la tabla empresa (fuente 'overpass').
 *
 * Por rubro:
 *   1) Overpass (mirrors + reintentos) -> elementos con centro
 *   2) staging poi_stg (osm_id unico, geom NOT NULL calculado desde lat/lng)
 *   3) territorial: dentro de los 43 distritos, o <= MARGEN_M del borde -> ubigeo
 *   4) duplicados: mismo osm_id, o <= DUP_M del mismo giro (empresa + batching)
 *   5) INSERT en empresa y cuadre duro: leidos == insertados+fuera+dup+dup_resp+sin_coord
 *
 * La geometria, ubigeo_geom, precision_coord y en_limite los calcula el paso
 * 'empresa' (F4) que corre despues en el orden de 'todo'.
 * Re-ejecutar es idempotente: los osm_id ya importados cuentan como duplicados.
 */
function paso_osm(): void
{
    $d = db();
    usar_bd($d);
    $t0 = microtime(true);

    if (!array_key_exists('cuidado', RUBROS)) {
        fallo('RUBROS vacio');
    }
    asegurar_ddl_empresa($d);

    if ($d->query(
        'CREATE TABLE IF NOT EXISTS poi_stg (
             id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
             osm_id     VARCHAR(20)  NOT NULL,
             giro_id    INT UNSIGNED NOT NULL,
             nombre     VARCHAR(150) NOT NULL,
             direccion  VARCHAR(255) NULL,
             lat        DOUBLE NOT NULL,
             lng        DOUBLE NOT NULL,
             geom       POINT NOT NULL,
             ubigeo     CHAR(6) NULL,
             estado     ENUM("ok","dup") NOT NULL DEFAULT "ok",
             PRIMARY KEY (id),
             UNIQUE KEY u_osm (osm_id),
             KEY k_giro_ll (giro_id, lng, lat)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    ) === false) {
        fallo('poi_stg: ' . $d->error);
    }

    [$s, $w, $n, $e] = bbox_distritos();
    printf("  Overpass bbox: (%.4f, %.4f) - (%.4f, %.4f)\n", $s, $w, $n, $e);

    // giro slug -> [id, nombre] (los crea el paso 'rubros')
    $giros = [];
    $r = $d->query('SELECT id, slug, nombre FROM giro');
    while ($row = $r->fetch_row()) {
        $giros[$row[1]] = [(int) $row[0], $row[2]];
    }

    $st = $d->prepare(
        'INSERT INTO poi_stg (osm_id, giro_id, nombre, direccion, lat, lng, geom)
         VALUES (?,?,?,?,?,?,ST_GeomFromText(?))'
    );
    if ($st === false) {
        fallo('poi_stg INSERT: ' . $d->error);
    }

    $tot = ['leidos' => 0, 'insertados' => 0, 'fuera' => 0, 'dup' => 0, 'dup_resp' => 0,
            'sin_coord' => 0, 'sin_giro' => 0];

    foreach (TAGS_OSM as $rubro => $tags) {
        $els = overpass(overpass_query($tags, $s, $w, $n, $e), $rubro);
        $leidos = count($els);

        if ($d->query('TRUNCATE TABLE poi_stg') === false) {
            fallo('poi_stg TRUNCATE: ' . $d->error);
        }

        // 1) parseo: centro, giro, nombre y direccion
        $vistos = [];
        $sinCoord = 0;
        $sinGiro = 0;
        $dupResp = 0;
        $ins = 0;
        foreach ($els as $el) {
            $tipo = $el['type'] ?? '';
            $id   = $el['id'] ?? null;
            $lat  = $el['lat'] ?? $el['center']['lat'] ?? null;
            $lng  = $el['lon'] ?? $el['center']['lon'] ?? null;
            if ($id === null || $lat === null || $lng === null || !is_numeric($lat) || !is_numeric($lng)) {
                $sinCoord++;
                continue;
            }
            $prefijo = $tipo === 'node' ? 'n' : ($tipo === 'way' ? 'w' : 'r');
            $osmId = $prefijo . $id;
            if (isset($vistos[$osmId])) {
                $dupResp++;
                continue;
            }
            $vistos[$osmId] = true;

            $tagsEl = is_array($el['tags'] ?? null) ? $el['tags'] : [];
            $giroSlug = null;
            foreach ($tags as [$k, $valorTag, $slug]) {
                if (($tagsEl[$k] ?? null) === $valorTag) {
                    $giroSlug = $slug;
                    break;
                }
            }
            if ($giroSlug === null || !isset($giros[$giroSlug])) {
                $sinGiro++;   // tag sin giro resoluble: descartado con su propio motivo
                continue;
            }
            [$giroId, $giroNombre] = $giros[$giroSlug];

            $nombre = trim((string) ($tagsEl['name'] ?? $tagsEl['name:es'] ?? ''));
            $nombre = $nombre === '' ? $giroNombre : $nombre;
            $nombre = mb_substr($nombre, 0, 150, 'UTF-8');

            $dir = trim(($tagsEl['addr:street'] ?? '') . ' ' . ($tagsEl['addr:housenumber'] ?? ''));
            $dir = $dir === '' ? null : mb_substr($dir, 0, 255, 'UTF-8');

            $la = round((float) $lat, 6);
            $ln = round((float) $lng, 6);
            $wkt = 'POINT(' . f6($ln) . ' ' . f6($la) . ')';

            $st->bind_param('sissdds', $osmId, $giroId, $nombre, $dir, $la, $ln, $wkt);
            // ^ tipos: osm_id s · giro_id i · nombre s · direccion s · lat d · lng d · wkt s
            if (!$st->execute()) {
                fallo("poi_stg [$rubro/$osmId]: " . $st->error);
            }
            $ins++;
        }

        $staged = (int) $d->query('SELECT COUNT(*) FROM poi_stg')->fetch_row()[0];
        if ($staged !== $ins) {
            fallo("poi_stg [$rubro]: insertadas $ins != filas $staged");
        }

        // 2) territorial: dentro de un distrito (MBR como prefiltro barato)
        if ($d->query(
            'UPDATE poi_stg s JOIN distrito d
                ON MBRWithin(s.geom, ST_Envelope(d.geom)) AND ST_Contains(d.geom, s.geom)
             SET s.ubigeo = d.ubigeo WHERE s.ubigeo IS NULL'
        ) === false) {
            fallo("territorial [$rubro]: " . $d->error);
        }
        // 2b) margen hacia fuera del poligono (la acera de enfrente)
        if ($d->query(
            'UPDATE poi_stg s JOIN distrito d
                ON MBRWithin(s.geom, ST_Buffer(ST_Envelope(d.geom), ' . f6(MARGEN_M / 111000) . '))
               AND ST_Distance(s.geom, ST_Boundary(d.geom)) * 111000 <= ' . MARGEN_M . '
             SET s.ubigeo = d.ubigeo WHERE s.ubigeo IS NULL'
        ) === false) {
            fallo("margen " . MARGEN_M . " m [$rubro]: " . $d->error);
        }
        $fuera = (int) $d->query('SELECT COUNT(*) FROM poi_stg WHERE ubigeo IS NULL')->fetch_row()[0];

        // 3) duplicados (solo los que si van a entrar)
        $pad = f6(2 * DUP_M / (111000 * cos(deg2rad(-12.05))));
        $dups = [];
        $dups['osm'] = $d->query(
            'UPDATE poi_stg s JOIN empresa e ON e.osm_id = s.osm_id
             SET s.estado = "dup" WHERE s.estado = "ok" AND s.ubigeo IS NOT NULL'
        );
        $dups['cerca_emp'] = $d->query(
            'UPDATE poi_stg s JOIN empresa e
                ON e.giro_id = s.giro_id
               AND e.lat IS NOT NULL AND e.lng IS NOT NULL
               AND e.lng BETWEEN s.lng - ' . $pad . ' AND s.lng + ' . $pad . '
               AND e.lat BETWEEN s.lat - ' . $pad . ' AND s.lat + ' . $pad . '
               AND ST_Distance_Sphere(ST_GeomFromText(CONCAT("POINT(", e.lng, " ", e.lat, ")")), s.geom)
                   <= ' . DUP_M . '
             SET s.estado = "dup" WHERE s.estado = "ok" AND s.ubigeo IS NOT NULL'
        );
        $dups['cerca_lote'] = $d->query(
            'UPDATE poi_stg s JOIN poi_stg t
                ON t.id < s.id AND t.giro_id = s.giro_id AND t.estado = "ok" AND t.ubigeo IS NOT NULL
               AND t.lng BETWEEN s.lng - ' . $pad . ' AND s.lng + ' . $pad . '
               AND t.lat BETWEEN s.lat - ' . $pad . ' AND s.lat + ' . $pad . '
               AND ST_Distance_Sphere(t.geom, s.geom) <= ' . DUP_M . '
             SET s.estado = "dup" WHERE s.estado = "ok" AND s.ubigeo IS NOT NULL'
        );
        foreach ($dups as $que => $ok) {
            if ($ok === false) {
                fallo("duplicados $que [$rubro]: " . $d->error);
            }
        }
        $dup = (int) $d->query(
            'SELECT COUNT(*) FROM poi_stg WHERE ubigeo IS NOT NULL AND estado = "dup"'
        )->fetch_row()[0];

        // 4) alta en empresa
        if ($d->query(
            'INSERT INTO empresa (giro_id, nombre, ubigeo, direccion, lat, lng, fuente, osm_id, activa)
             SELECT giro_id, nombre, ubigeo, direccion, lat, lng, "overpass", osm_id, 1
             FROM poi_stg WHERE ubigeo IS NOT NULL AND estado = "ok"'
        ) === false) {
            fallo("empresa INSERT [$rubro]: " . $d->error);
        }
        $insertados = $d->affected_rows;

        // 5) cuadre duro del rubro
        $suma = $insertados + $fuera + $dup + $dupResp + $sinCoord + $sinGiro;
        if ($suma !== $leidos) {
            fallo("OSM [$rubro] CUADRE FALLIDO: leidos=$leidos != insertados($insertados) + fuera($fuera)"
                . " + dup($dup) + dup_resp($dupResp) + sin_coord($sinCoord) + sin_giro($sinGiro) = $suma");
        }

    // el diccionario de manzana_censo se carga EN este mismo paso: en la primera
    // corrida tras F2 su estado se calcula con el diccionario todavia vacio, asi
    // que lo reevaluamos aqui para que una sola ejecucion ya deje todo en ok
    $nDicCenso = (int)$d->query(
        "SELECT COUNT(*) FROM diccionario WHERE tabla = 'manzana_censo'"
    )->fetch_row()[0];
    if ($nDicCenso > 0) {
        $d->query(
            "UPDATE fuente SET estado = 'ok',
                    fecha_ingesta = COALESCE(fecha_ingesta, '" . date('Y-m-d') . "')
             WHERE clave = 'diccionario-cpv-2017'"
        );
        ok_ln("diccionario-cpv-2017 catalogada como ingerida ($nDicCenso columnas)");
    }

    $detalle = json_encode([
            'rubro' => $rubro, 'fuera' => $fuera, 'duplicados' => $dup,
            'dup_respuesta' => $dupResp, 'sin_coordenada' => $sinCoord, 'sin_giro' => $sinGiro,
            'margen_m' => MARGEN_M, 'dup_m' => DUP_M,
        ], JSON_UNESCAPED_UNICODE);
        log_import($d, 'osm', 'overpass:' . $rubro, null, $leidos, $insertados,
            $leidos - $insertados, $detalle, true);

        printf("  %-11s leidos %5d -> insertados %5d · fuera %4d · dup %4d · sin %3d\n",
            $rubro, $leidos, $insertados, $fuera, $dup, $sinCoord + $sinGiro);

        $tot['leidos']      += $leidos;
        $tot['insertados']  += $insertados;
        $tot['fuera']       += $fuera;
        $tot['dup']         += $dup;
        $tot['dup_resp']    += $dupResp;
        $tot['sin_coord']   += $sinCoord;
        $tot['sin_giro']    += $sinGiro;
    }
    $st->close();

    if ($d->query('DROP TABLE IF EXISTS poi_stg') === false) {
        fallo('poi_stg DROP: ' . $d->error);
    }

    $enBd = (int) $d->query('SELECT COUNT(*) FROM empresa WHERE fuente = "overpass"')->fetch_row()[0];
    $total = (int) $d->query('SELECT COUNT(*) FROM empresa')->fetch_row()[0];

    printf("\n  OSM: %d leidos -> %d insertados · %d fuera · %d duplicados · %d sin coord · %d sin giro (%.1fs)\n",
        $tot['leidos'], $tot['insertados'], $tot['fuera'], $tot['dup'] + $tot['dup_resp'],
        $tot['sin_coord'], $tot['sin_giro'], microtime(true) - $t0);
    printf("  empresa: %d filas (%d de OSM)\n", $total, $enBd);
    if ($enBd < 1000) {
        fallo("solo $enBd filas de OSM: algo fallo");
    }
    ok_ln('siguiente paso: empresa (geom + ubigeo_geom + precision + en_limite)');
}

function paso_empresa(): void
{
    $d = db();
    usar_bd($d);
    $t0 = microtime(true);

    $altas = [
        "geom POINT NULL",
        "ubigeo_geom CHAR(6) NULL",
        "precision_coord ENUM('exacta','zona','distrito') NULL",
        "en_limite TINYINT(1) NOT NULL DEFAULT 0",
        "dist_borde_m DOUBLE NULL",
    ];
    foreach ($altas as $col) {
        if ($d->query("ALTER TABLE empresa ADD COLUMN IF NOT EXISTS $col") === false) {
            fallo('ALTER empresa (' . $col . '): ' . $d->error);
        }
    }
    asegurar_ddl_empresa($d);

    // 1) geometria desde lat/lng
    if ($d->query(
        'UPDATE empresa SET geom = CASE WHEN lat IS NULL OR lng IS NULL THEN NULL
              ELSE ST_GeomFromText(CONCAT("POINT(", lng, " ", lat, ")")) END'
    ) === false) {
        fallo('empresa.geom: ' . $d->error);
    }

    // 2) distrito real que contiene al punto
    if ($d->query('UPDATE empresa SET ubigeo_geom = NULL, dist_borde_m = NULL, en_limite = 0') === false) {
        fallo('empresa.reset: ' . $d->error);
    }
    if ($d->query(
        'UPDATE empresa e JOIN distrito d ON e.geom IS NOT NULL AND ST_Contains(d.geom, e.geom)
         SET e.ubigeo_geom = d.ubigeo'
    ) === false) {
        fallo('empresa.ubigeo_geom: ' . $d->error);
    }

    // 3) distancia al borde del distrito declarado
    if ($d->query(
        'UPDATE empresa e JOIN distrito d ON d.ubigeo = e.ubigeo
         SET e.dist_borde_m = ROUND(ST_Distance(e.geom, ST_Boundary(d.geom)) * 111000, 1)
         WHERE e.geom IS NOT NULL'
    ) === false) {
        fallo('empresa.dist_borde_m: ' . $d->error);
    }
    if ($d->query('UPDATE empresa SET en_limite = IF(dist_borde_m IS NOT NULL AND dist_borde_m <= 25, 1, 0)') === false) {
        fallo('empresa.en_limite: ' . $d->error);
    }

    // 4) precision de la coordenada
    //    'distrito' = sin geometria o fuera del margen aceptado;
    //    'zona'     = pegado al borde (<=25 m), en OTRO distrito, o dentro del
    //                 margen de MARGEN_M m hacia fuera del poligono
    if ($d->query(
        "UPDATE empresa SET precision_coord = CASE
             WHEN geom IS NULL THEN 'distrito'
             WHEN ubigeo_geom IS NULL AND (dist_borde_m IS NULL OR dist_borde_m > " . MARGEN_M . ") THEN 'distrito'
             WHEN ubigeo_geom IS NULL THEN 'zona'
             WHEN ubigeo_geom <> ubigeo THEN 'zona'
             WHEN dist_borde_m <= 25 THEN 'zona'
             ELSE 'exacta'
         END"
    ) === false) {
        fallo('empresa.precision_coord: ' . $d->error);
    }

    $sin = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE precision_coord IS NULL')->fetch_row()[0];
    $tot = (int)$d->query('SELECT COUNT(*) FROM empresa')->fetch_row()[0];
    $sinCoord = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE geom IS NULL')->fetch_row()[0];

    $porPrecision = [];
    $r = $d->query('SELECT precision_coord, COUNT(*) FROM empresa GROUP BY precision_coord ORDER BY precision_coord');
    while ($row = $r->fetch_row()) {
        $porPrecision[$row[0]] = (int)$row[1];
    }

    $dentro = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE ubigeo_geom = ubigeo')->fetch_row()[0];
    $otro   = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE ubigeo_geom IS NOT NULL AND ubigeo_geom <> ubigeo')->fetch_row()[0];
    $fuera  = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE ubigeo_geom IS NULL AND geom IS NOT NULL')->fetch_row()[0];
    $limite = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE en_limite = 1')->fetch_row()[0];

    log_import($d, 'empresa', 'geobusiness.empresa', null, $tot, $tot - $sin, $sin,
        json_encode($porPrecision, JSON_UNESCAPED_UNICODE), $sin === 0);

    printf("  empresas: %d  (%.1fs)\n", $tot, microtime(true) - $t0);
    ok_ln('precision: ' . implode(' · ', array_map(fn($k, $v) => "$k=$v", array_keys($porPrecision), $porPrecision)));
    printf("  geometria: %d dentro del declarado · %d en OTRO distrito · %d fuera de Lima · %d sin coordenada\n",
        $dentro, $otro, $fuera, $sinCoord);
    aviso("reubicadas (ubigeo_geom != ubigeo): " . ($otro + $fuera) . " · en_limite (<=25 m): $limite");
    if ($sin > 0) {
        fallo("$sin empresas sin precision_coord");
    }
    ok_ln('ubigeo declarado intacto; precision_coord + en_limite calculados por geometria');
}

// ------------------------------------------------------------- F2 · censo CPV 2017

/**
 * Columnas de manzana_censo (sin `id`) en el orden del INSERT: 4 textos y 53
 * enteros. Tienen que cuadrar EXACTAMENTE con el esquema, si no el paso de
 * catalogo falla al detectar una columna sin documentar o documentada de mas.
 */
function columnas_censo(): array
{
    static $c = null;
    if ($c === null) {
        $c = ['idmanzana', 'manzana_id', 'departamen', 'provincia', 'distrito', 'nomccpp'];
        foreach (['num_viv_pa', 'c5_p2_1', 'c5_p2_2', 'pob_total',
                  'grupos_eda', 'grupos_e_1', 'grupos_e_2', 'grupos_e_3', 'grupos_e_4'] as $x) {
            $c[] = $x;
        }
        foreach ([['c2_p1_', 8], ['c2_p3_', 9], ['c2_p5_', 7], ['c2_p6_', 8], ['c2_p10_', 8], ['c2_p11_', 2]] as [$p, $n]) {
            for ($i = 1; $i <= $n; $i++) {
                $c[] = $p . $i;
            }
        }
        $c[] = 'objectid_1';
    }
    return $c;
}

/**
 * F2 · Ingesta del Censo de Poblacion y Vivienda 2017 (71.270 manzanas
 * referenciales) en la tabla manzana_censo.
 *
 * Llave de cruce: **igualdad exacta de idmanzana** (15 caracteres). El cruce
 * por prefijo de 14 digitos NO se usa: colapsa 5.394 grupos de manzanas
 * distintas (…270, …27A, …27B…) y daria una cobertura falsa del 87,7 %.
 *
 *   php tools/importar.php censo
 */
function paso_censo(): void
{
    $d = db();
    usar_bd($d);

    if (!is_file(CENSO_JSON)) {
        fallo('no existe ' . CENSO_JSON);
    }
    if ($d->query("SHOW TABLES LIKE 'manzana_censo'")->num_rows === 0) {
        fallo('falta la tabla manzana_censo -> ejecuta: importar.php esquema');
    }

    // 1) la fuente stratos/ trae 81 idmanzana con mojibake (Ñ -> "Ã'"): sin
    //    reparar, las 37 "Ñ" del censo no cruzan.
    $fix = normalizar_mojibake_idmanzana($d);
    if ($fix['reparadas'] > 0) {
        aviso("$fix[reparadas] idmanzana con doble codificacion reparadas antes del cruce");
    }
    if ($fix['duplicadas'] > 0) {
        aviso("$fix[duplicadas] idmanzana mojibake conservadas (duplicado con la Ñ bien escrita)");
    }

    // 2) mapa idmanzana -> manzana.id (secuencia=1: hay 3 IDMANZANA repetidos)
    $mapa = [];
    $r = $d->query('SELECT id, idmanzana FROM manzana WHERE secuencia = 1');
    while ($row = $r->fetch_row()) {
        $mapa[$row[1]] = (int)$row[0];
    }
    if (count($mapa) === 0) {
        fallo('la tabla manzana esta vacia -> ejecuta: importar.php manzanas');
    }

    // 3) INSERT: una sola sentencia preparada, re-ejecutada por feature
    $cols  = columnas_censo();
    $texto = ['idmanzana' => 1, 'departamen' => 1, 'provincia' => 1, 'distrito' => 1, 'nomccpp' => 1];
    $tipos = implode('', array_map(static fn($c) => isset($texto[$c]) ? 's' : 'i', $cols));
    $sql   = 'INSERT INTO manzana_censo (' . implode(',', $cols) . ') VALUES ('
           . implode(',', array_fill(0, count($cols), '?')) . ')';
    $st = $d->prepare($sql);
    if ($st === false) {
        fallo('manzana_censo PREPARE: ' . $d->error);
    }
    $fila = array_fill_keys($cols, null);
    $refs = [];
    foreach ($cols as $i => $col) {
        $refs[$i] = &$fila[$col];
    }
    if (!$st->bind_param($tipos, ...$refs)) {
        fallo('manzana_censo BIND: ' . $st->error);
    }

    if ($d->query('DELETE FROM manzana_censo') === false) {
        fallo('manzana_censo DELETE: ' . $d->error);
    }

    $h       = fopen(CENSO_JSON, 'rb');
    if ($h === false) {
        fallo('no se puede leer ' . CENSO_JSON);
    }
    $t0 = microtime(true);

    $leidos     = 0;
    $insertados = 0;
    $sinCruce   = [];
    $sumaPob    = 0;
    $d->query('START TRANSACTION');
    while (($linea = fgets($h)) !== false) {
        $s = trim($linea);
        if ($s !== '' && substr($s, -1) === ',') {
            $s = substr($s, 0, -1);
        }
        if ($s === '' || $s[0] !== '{' || strncmp($s, '{"type":"Feature"', 17) !== 0) {
            continue;   // cabecera del FeatureCollection y cierre "]}"
        }
        $feat = json_decode($s, true);
        if (!is_array($feat) || !isset($feat['properties']) || !is_array($feat['properties'])) {
            $d->query('ROLLBACK');
            fallo('feature ilegible tras ' . $leidos . ' filas leidas');
        }
        $p = $feat['properties'];
        $leidos++;

        $idm = $p['idmanzana'] ?? null;
        if (!is_string($idm) || mb_strlen($idm) !== 15 || !ctype_digit(substr($idm, 0, 14))) {
            $d->query('ROLLBACK');
            fallo('idmanzana invalida en el censo: ' . json_encode($idm, JSON_UNESCAPED_UNICODE));
        }
        if (!isset($mapa[$idm])) {
            $sinCruce[] = $idm;
            continue;
        }
        $fila['idmanzana']  = $idm;
        $fila['manzana_id'] = $mapa[$idm];
        foreach ($cols as $c) {
            if ($c === 'idmanzana' || $c === 'manzana_id') {
                continue;
            }
            $v = $p[$c] ?? null;
            if (isset($texto[$c])) {
                if (!is_string($v)) {
                    $d->query('ROLLBACK');
                    fallo("campo $c ausente o no textual en $idm: " . json_encode($v));
                }
            } elseif (!is_int($v) || $v < 0) {
                $d->query('ROLLBACK');
                fallo("campo $c ausente o no entero en $idm: " . json_encode($v, JSON_UNESCAPED_UNICODE));
            }
            $fila[$c] = $v;
        }
        $sumaPob += (int)$fila['pob_total'];
        if (!$st->execute()) {
            $d->query('ROLLBACK');
            fallo("manzana_censo INSERT $idm: " . $st->error);
        }
        $insertados++;
    }
    fclose($h);
    $d->query('COMMIT');
    $st->close();

    // 4) cuadre duro
    if ($leidos === 0) {
        fallo('el fichero del censo no contiene features');
    }
    if ($sinCruce !== []) {
        fallo(count($sinCruce) . ' features del censo sin manzana destino (llave exacta): '
            . implode(', ', array_slice($sinCruce, 0, 8)));
    }
    if ($insertados !== $leidos) {
        fallo("CUADRE FALLIDO: leidos=$leidos insertados=$insertados");
    }

    // 5) el catalogo refleja que ya esta ingerido
    $hoy = date('Y-m-d');
    $stF = $d->prepare(
        "UPDATE fuente SET estado = 'ok', fecha_ingesta = ?
         WHERE clave IN ('censo-cpv-2017', 'diccionario-cpv-2017')"
    );
    $stF->bind_param('s', $hoy);
    $stF->execute();
    $stF->close();

    $seg  = microtime(true) - $t0;
    $det  = json_encode(['cruce' => 'idmanzana exacto', 'sum_pob_total' => $sumaPob,
                         'sin_cruce' => count($sinCruce), 'mojibake_reparados' => $fix['reparadas'],
                         'mojibake_duplicados' => $fix['duplicadas'],
                         'geometria' => 'no guardada (usa manzana.geom)'],
        JSON_UNESCAPED_UNICODE);
    log_import($d, 'censo', 'censo/CPV2017', null, $leidos, $insertados, count($sinCruce), $det, true);

    printf(
        "censo: %d leidos -> %d insertados · %d manzana.sin_cruce · pob_total %s  (%.1f s)\n",
        $leidos, $insertados, count($sinCruce), number_format($sumaPob, 0, ',', '.'), $seg
    );
    ok_ln('manzana_censo completa, cruzada 1:1 con manzana.idmanzana');
}

// -------------------------------------------------- 4a dimension · anclas

/**
 * 4a dimension · Anclas de accesibilidad. Un punto por establecimiento
 *   georreferenciado que actua como ancla de proximidad. Se ingieren tres
 *   fuentes: RENIPRESS (SUSALUD, salud), OpenStreetMap (6 tipos de
 *   proximidad) y el padrón MINEDU/ESCALE (locales educativos que OSM no
 *   cubre a MINEDU_COBERTURA_M). La contencion por manzana se hace con
 *   MBRContains punto-a-punto (igual que empresa/locales) y alimenta
 *   manzana_indicador (n_*) y manzana_score (componente Accesibilidad).
 *
 *   php tools/importar.php anclas
 */
function paso_anclas(): void
{
    $d = db();
    usar_bd($d);

    if (!is_file(RENIPRESS_CSV)) {
        fallo('no existe ' . RENIPRESS_CSV . ' -> copiar a anclas/RENIPRESS_30-09-2026.csv');
    }
    if ($d->query("SHOW TABLES LIKE 'ancla'")->num_rows === 0) {
        fallo('falta la tabla ancla -> ejecuta: importar.php esquema');
    }
    if ($d->query("SHOW TABLES LIKE 'fuente'")->num_rows === 0) {
        fallo('falta la tabla fuente -> ejecuta: importar.php esquema');
    }

    // ancla.tipo es un ENUM: si un valor nuevo no esta, INSERT IGNORE lo guarda
    // como '' en silencio y la auditoria lo atrapa tarde. Ampliar siempre aqui.
    if (!$d->query("ALTER TABLE ancla MODIFY tipo ENUM('salud','educacion','transporte','servicios','ocio','deporte','turismo') NOT NULL")) {
        fallo('ALTER ancla.tipo ENUM: ' . $d->error);
    }

    $t0 = microtime(true);

    // Catalogar fuente RENIPRESS si no existe
    $hoy = date('Y-m-d');
    $clave = 'renipress-susalud';
    $nom   = 'Registro Nacional de Entidades Prestadoras de Servicios de Salud - RENIPRESS';
    $org   = 'SUSALUD / MINSA';
    $lic   = 'ODC-By';
    $ref   = '2026-09';
    $fich  = 'anclas/' . basename(RENIPRESS_CSV);
    $tam   = is_file(RENIPRESS_CSV) ? (int)filesize(RENIPRESS_CSV) : null;

    $stF = $d->prepare(
        'INSERT INTO fuente (clave, nombre, organizacion, licencia, referencia, fichero, tamano_bytes, filas, estado, fecha_ingesta, notas)
         VALUES (?,?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), organizacion=VALUES(organizacion), licencia=VALUES(licencia),
           referencia=VALUES(referencia), fichero=VALUES(fichero), tamano_bytes=VALUES(tamano_bytes),
           filas=VALUES(filas), estado="ok", fecha_ingesta=VALUES(fecha_ingesta), notas=VALUES(notas)'
    );
    $filasCsv = (int)shell_exec('wc -l < ' . escapeshellarg(RENIPRESS_CSV));
    if ($filasCsv > 0) {
        $filasCsv--; // cabecera
    }
    $notas = 'IPRESS activas con coordenadas georreferenciadas (lat/lng WGS84). Coordenadas usadas: NORTE/ESTE como lat/lng.';
    $estOk = 'ok';
    $stF->bind_param('ssssssiisss', $clave, $nom, $org, $lic, $ref, $fich, $tam, $filasCsv, $estOk, $hoy, $notas);
    $stF->execute();
    $stF->close();

    $fid = null;
    $rf  = $d->query("SELECT id FROM fuente WHERE clave = '$clave'");
    if ($rf && ($fr = $rf->fetch_row())) {
        $fid = (int)$fr[0];
    }

    // Leer y cargar
    $d->query("DELETE FROM ancla WHERE tipo = 'salud'");
    $h = fopen(RENIPRESS_CSV, 'r');
    if ($h === false) {
        fallo('no se puede leer ' . RENIPRESS_CSV);
    }
    $enc = fgetcsv($h, 0, ';');
    if ($enc === false) {
        fclose($h);
        fallo('cabecera ilegible en RENIPRESS');
    }
    // normalizar BOM
    if (isset($enc[0]) && str_starts_with($enc[0], "\xEF\xBB\xBF")) {
        $enc[0] = substr($enc[0], 3);
    }
    $idx = array_flip($enc);

    $st = $d->prepare(
        'INSERT IGNORE INTO ancla (tipo, subtipo, codigo, nombre, ubigeo, categoria, estado, fuente_id, geom)
         VALUES ("salud",?,?,?,?,?,?,?,ST_GeomFromText(?))'
    );
    if ($st === false) {
        fclose($h);
        fallo('ancla PREPARE: ' . $d->error);
    }

    $leidos = 0;
    $lima   = 0;
    $act    = 0;
    $bbox   = 0;
    $ins    = 0;
    $dup    = 0;

    // Una sola transaccion para las ~5.412 filas: sin ella cada INSERT
    // confirma por separado y el paso tarda ~130 s en vez de ~2 s.
    $d->query('START TRANSACTION');

    while (($r = fgetcsv($h, 0, ';')) !== false) {
        if (count($r) < 31) {
            continue;
        }
        $leidos++;

        $dep = trim($r[$idx['DEPARTAMENTO']] ?? '');
        if ($dep !== 'LIMA') {
            continue;
        }
        $lima++;

        $est = trim($r[$idx['ESTADO']] ?? '');
        if ($est !== 'ACTIVO') {
            continue;
        }
        $act++;

        $lat = (float)($r[$idx['NORTE']] ?? 'nan');
        $lng = (float)($r[$idx['ESTE']] ?? 'nan');
        if (!is_finite($lat) || !is_finite($lng)) {
            continue;
        }
        if ($lat < -12.6 || $lat > -11.0 || $lng < -77.4 || $lng > -76.6) {
            continue;
        }
        $bbox++;

        $cod = trim($r[$idx['COD_IPRESS']] ?? '');
        if ($cod === '') {
            continue;
        }
        $nomAncla = trim($r[$idx['NOMBRE']] ?? '');
        $cat = trim($r[$idx['CATEGORIA']] ?? '');
        $sub = trim($r[$idx['TIPO_ESTABLECIMIENTO']] ?? '');
        $ubi = trim($r[$idx['UBIGEO']] ?? '');
        if ($ubi === '') {
            $ubi = null;
        }

        $wkt = sprintf('POINT(%.7f %.7f)', $lng, $lat);
        $nomS = mb_substr($nomAncla, 0, 200, 'UTF-8');
        $subS = $sub === '' ? null : mb_substr($sub, 0, 60, 'UTF-8');
        $catS = $cat === '' ? null : mb_substr($cat, 0, 20, 'UTF-8');
        $estS = $est === '' ? null : mb_substr($est, 0, 40, 'UTF-8');
        $ubiS = $ubi;

        $st->bind_param('ssssssis', $subS, $cod, $nomS, $ubiS, $catS, $estS, $fid, $wkt);
        if (!$st->execute()) {
            fclose($h);
            $st->close();
            fallo('ancla INSERT ' . $cod . ': ' . $st->error);
        }
        $aff = $st->affected_rows;
        if ($aff === 1) {
            $ins++;
        } else {
            $dup++;
        }
    }
    fclose($h);
    $st->close();
    $d->query('COMMIT');

    // Actualizar conteo en fuente
    $stF2 = $d->prepare('UPDATE fuente SET filas = ? WHERE clave = ?');
    $stF2->bind_param('is', $ins, $clave);
    $stF2->execute();
    $stF2->close();

    // Cuadre
    $nAncla = (int)$d->query("SELECT COUNT(*) FROM ancla WHERE tipo = 'salud'")->fetch_row()[0];
    if ($nAncla !== $ins) {
        aviso("ancla cuadre: insertados=$ins vs tabla=$nAncla");
    }

    // 4a · anclas de OpenStreetMap (6 tipos). La fuente se
    // cataloga aqui con estado calculado, igual que renipress, para que
    // `catalogo` no pise la ingesta al re-ejecutarse.
    $claveOsm = 'osm-anclas';
    $stF3 = $d->prepare(
        'INSERT INTO fuente (clave, nombre, organizacion, licencia, referencia, fichero, tamano_bytes,
                             filas, estado, fecha_ingesta, notas)
         VALUES (?,?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), organizacion=VALUES(organizacion),
           licencia=VALUES(licencia), referencia=VALUES(referencia), filas=VALUES(filas),
           estado=VALUES(estado), fecha_ingesta=VALUES(fecha_ingesta), notas=VALUES(notas)'
    );
    $nomOsm = 'Anclas de proximidad de OpenStreetMap (consulta Overpass)';
    $orgOsm = 'Comunidad OpenStreetMap / Overpass API';
    $licOsm = 'ODbL';
    $refOsm = date('Y-m-d');
    $fichOsm = null;
    $tamOsm  = null;
    $filasOsm = 0;
    $estOsm  = 'pendiente';
    $fecOsm  = null;
    $notasOsm = 'Anclas OSM 4a dimension: educacion, transporte, servicios, ocio, deporte '
              . 'y turismo (Overpass, bbox Lima).';
    $stF3->bind_param('sssssiissss', $claveOsm, $nomOsm, $orgOsm, $licOsm, $refOsm,
        $fichOsm, $tamOsm, $filasOsm, $estOsm, $fecOsm, $notasOsm);
    $stF3->execute();
    $stF3->close();

    $tOsm = microtime(true);
    $osm  = anclas_osm();
    $segOsm = microtime(true) - $tOsm;
    $filasOsm = 0;
    foreach (['educacion', 'transporte', 'servicios', 'ocio', 'deporte', 'turismo'] as $tOsm) {
        $filasOsm += (int)($osm[$tOsm] ?? 0);
    }
    $estOsm = $filasOsm > 0 ? 'ok' : 'pendiente';
    $fecOsm = date('Y-m-d');
    $stF4 = $d->prepare('UPDATE fuente SET filas = ?, estado = ?, fecha_ingesta = ? WHERE clave = ?');
    $stF4->bind_param('isss', $filasOsm, $estOsm, $fecOsm, $claveOsm);
    $stF4->execute();
    $stF4->close();

    // 4a · anclas MINEDU (padrón ESCALE): locales educativos ACTIVOS de los 43
    // distritos que OSM no cubre a MINEDU_COBERTURA_M. Se cataloga la fuente
    // antes de insertar (FK) y se actualiza con el recuento al terminar, igual
    // que osm-anclas, para que `catalogo` no pise la ingesta.
    $claveMin = 'minedu-padron';
    $stF5 = $d->prepare(
        'INSERT INTO fuente (clave, nombre, organizacion, licencia, referencia, fichero, tamano_bytes,
                             filas, estado, fecha_ingesta, notas)
         VALUES (?,?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), organizacion=VALUES(organizacion),
           licencia=VALUES(licencia), referencia=VALUES(referencia), notas=VALUES(notas)'
    );
    $nomMin = 'Padrón de Instituciones Educativas del Estado (PADRON IIEE - ESCALE)';
    $orgMin = 'MINEDU / ESCALE';
    $licMin = 'Uso libre citando MINEDU (Ley 27806)';
    $refMin = date('Y-m-d');
    $fichMin = 'anclas/.cache-minedu-padron.json';
    $tamMin  = is_file($fichMin) ? (int)filesize($fichMin) : null;
    $notasMin = 'API XML paginada de escale.minedu.gob.pe/padron/rest (43 distritos, '
              . 'solo ACTIVOS, agrupados por codlocal, lat/lng de nlatIE/nlongIE). Solo se '
              . 'insertan los locales a más de ' . MINEDU_COBERTURA_M
              . ' m de una ancla de educacion ya existente.';
    $filasMin = 0;
    $estMin   = 'pendiente';
    $fecMin   = null;
    $stF5->bind_param('ssssssiisss', $claveMin, $nomMin, $orgMin, $licMin, $refMin,
        $fichMin, $tamMin, $filasMin, $estMin, $fecMin, $notasMin);
    $stF5->execute();
    $stF5->close();

    $fidMin = null;
    $rfMin  = $d->query("SELECT id FROM fuente WHERE clave = '$claveMin'");
    if ($rfMin && ($frMin = $rfMin->fetch_row())) {
        $fidMin = (int)$frMin[0];
    }

    // 4b · padrón COMPLETO con estadísticas -> minedu_local. Fuente propia:
    // `minedu-padron` sigue midiendo solo las anclas que OSM no cubría (2.018),
    // mientras que aquí se conservan los 10.009 locales con su matrícula.
    $claveEst = 'minedu-escala';
    $stF7 = $d->prepare(
        'INSERT INTO fuente (clave, nombre, organizacion, licencia, referencia, fichero, tamano_bytes,
                             filas, estado, fecha_ingesta, notas)
         VALUES (?,?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), organizacion=VALUES(organizacion),
           licencia=VALUES(licencia), referencia=VALUES(referencia), notas=VALUES(notas)'
    );
    $nomEst = 'Padrón IIEE ESCALE — estadísticas por local (alumnos y docentes)';
    $orgEst = 'MINEDU / ESCALE';
    $licEst = 'Uso libre citando MINEDU (Ley 27806)';
    $refEst = date('Y-m-d');
    $fichEst = 'anclas/.cache-minedu-padron.json';
    $tamEst  = is_file($fichEst) ? (int)filesize($fichEst) : null;
    $notasEst = 'ESCALE: estadistica/talumno, tdocente, tseccion e imputado sumados por codlocal. '
              . 'minedu_local = todos los locales activos con coords (no solo los que faltan en OSM).';
    $filasEst = 0;
    $estEst   = 'pendiente';
    $fecEst   = null;
    $stF7->bind_param('ssssssiisss', $claveEst, $nomEst, $orgEst, $licEst, $refEst,
        $fichEst, $tamEst, $filasEst, $estEst, $fecEst, $notasEst);
    $stF7->execute();
    $stF7->close();

    $fidEst = null;
    $rfEst  = $d->query("SELECT id FROM fuente WHERE clave = '$claveEst'");
    if ($rfEst && ($frEst = $rfEst->fetch_row())) {
        $fidEst = (int)$frEst[0];
    }

    $tMin   = microtime(true);
    $min    = minedu_insertar((int)$fidMin);
    $segMin = microtime(true) - $tMin;

    $tEst   = microtime(true);
    $estad  = minedu_local_insertar((int)$fidEst);
    $segEst = microtime(true) - $tEst;
    $filasEst = $estad['insertados'];
    $estEst   = $filasEst > 0 ? 'ok' : 'pendiente';
    $fecEst   = date('Y-m-d');
    $stF8 = $d->prepare('UPDATE fuente SET filas = ?, estado = ?, fecha_ingesta = ?, tamano_bytes = ? WHERE clave = ?');
    $stF8->bind_param('issis', $filasEst, $estEst, $fecEst, $tamEst, $claveEst);
    $stF8->execute();
    $stF8->close();
    $filasMin = $min['insertados'];
    $estMin   = $filasMin > 0 ? 'ok' : 'pendiente';
    $fecMin   = date('Y-m-d');
    $stF6 = $d->prepare('UPDATE fuente SET filas = ?, estado = ?, fecha_ingesta = ?, tamano_bytes = ? WHERE clave = ?');
    $stF6->bind_param('issis', $filasMin, $estMin, $fecMin, $tamMin, $claveMin);
    $stF6->execute();
    $stF6->close();

    $seg = microtime(true) - $t0;
    $det = json_encode([
        'csv_leidos' => $leidos,
        'lima' => $lima,
        'activo' => $act,
        'bbox_lima' => $bbox,
        'insertados' => $ins,
        'duplicados_ignorados' => $dup,
        'tipo' => 'salud',
        'fuente' => 'RENIPRESS 2026-09',
        'osm_educacion' => $osm['educacion'],
        'osm_transporte' => $osm['transporte'],
        'osm_servicios' => $osm['servicios'] ?? 0,
        'osm_total' => $filasOsm,
        'osm_fuente' => $claveOsm,
        'minedu_locales' => $min['locales'],
        'minedu_fuera_bbox' => $min['fuera_bbox'],
        'minedu_cubiertos_osm' => $min['cubiertos'],
        'minedu_insertados' => $filasMin,
        'minedu_fuente' => $claveMin,
        'minedu_estadisticas_locales' => $estad['locales'],
        'minedu_estadisticas_insertados' => $filasEst,
        'minedu_estadisticas_alumnos' => $estad['alumnos'],
        'minedu_estadisticas_docentes' => $estad['docentes'],
        'minedu_estadisticas_fuente' => $claveEst,
    ], JSON_UNESCAPED_UNICODE);
    log_import($d, 'anclas', $fich, null, $bbox, $ins, $dup, $det, true);

    printf("anclas: %d leidos · Lima %d · ACTIVO %d · bbox %d -> %d insertados (dup ignorados %d)  (%.1f s)\n",
        $leidos, $lima, $act, $bbox, $ins, $dup, $seg);
    printf("anclas osm: %d educacion · %d transporte · %d servicios · %d ocio · %d deporte · %d turismo (%d total)  (%.1f s)\n",
        $osm['educacion'], $osm['transporte'], $osm['servicios'], $osm['ocio'],
        $osm['deporte'], $osm['turismo'], $filasOsm, $segOsm);
    printf("anclas minedu: %d locales · %d fuera de bbox · %d ya cubiertos por OSM -> %d insertados  (%.1f s)\n",
        $min['locales'], $min['fuera_bbox'], $min['cubiertos'], $filasMin, $segMin);
    printf("minedu estadisticas: %d locales · %d insertados · %d alumnos · %d docentes  (%.1f s)\n",
        $estad['locales'], $filasEst, $estad['alumnos'], $estad['docentes'], $segEst);
    ok_ln('ancla: puntos de salud + anclas OSM (6 tipos) + locales MINEDU + estadisticas listos');
}

// ------------------------------------------------------------- F3 · capa analitica

/**
 * F3 · Capa analitica (feature store): una fila por manzana con secuencia=1
 * que integra las fuentes ya ingeridas en indicadores listos para consumir.
 *
 *   php tools/importar.php indicadores
 *
 * Fuentes: manzana + manzana_censo (CPV 2017) + empresa (contencion espacial) +
 * ancla (4a dimension). Las anclas se cuentan dos veces: `n_salud` es la
 * contencion puntual (ancla dentro del poligono) y `n_ancla_radio` cuenta las
 * anclas ACTIVAS a <= RADIO_ANCLA_M (500 m) del centroide de la manzana;
 * `accesibilidad` es el percentil 0..100 de `n_ancla_radio`, que da un
 * gradiente (la contencion puntual dejaria el 89% de las manzanas en 0).
 * Calidad explicita: `tiene_censo` distingue las 71.270 con censo de las
 * 21.382 sin censo; estas ultimas dejan los indicadores de poblacion en NULL
 * (no en 0), para no inventar habitantes.
 */
function paso_indicadores(): void
{
    $d = db();
    usar_bd($d);

    if ($d->query("SHOW TABLES LIKE 'manzana_indicador'")->num_rows === 0) {
        fallo('falta la tabla manzana_indicador -> ejecuta: importar.php esquema');
    }
    if ((int)$d->query('SELECT COUNT(*) FROM manzana')->fetch_row()[0] === 0) {
        fallo('la tabla manzana esta vacia -> ejecuta: importar.php manzanas');
    }

    // columnas de la 4a dimension: el esquema fresco las trae desde
    // db/schema.sql; las bases ya instaladas las reciben aqui (idempotente).
    if ($d->query('ALTER TABLE manzana_indicador ADD COLUMN IF NOT EXISTS
        n_servicios INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_transporte') === false) {
        fallo('indicadores ALTER n_servicios: ' . $d->error);
    }
    if ($d->query('ALTER TABLE manzana_indicador ADD COLUMN IF NOT EXISTS
        n_ocio INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_servicios') === false) {
        fallo('indicadores ALTER n_ocio: ' . $d->error);
    }
    if ($d->query('ALTER TABLE manzana_indicador ADD COLUMN IF NOT EXISTS
        n_deporte INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_ocio') === false) {
        fallo('indicadores ALTER n_deporte: ' . $d->error);
    }
    if ($d->query('ALTER TABLE manzana_indicador ADD COLUMN IF NOT EXISTS
        n_turismo INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_deporte') === false) {
        fallo('indicadores ALTER n_turismo: ' . $d->error);
    }
    if ($d->query('ALTER TABLE manzana_indicador ADD COLUMN IF NOT EXISTS
        n_ancla_radio INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_turismo') === false) {
        fallo('indicadores ALTER n_ancla_radio: ' . $d->error);
    }
    // columnas de la 4c dimension (demanda cautiva MINEDU), idempotentes.
    foreach ([
        'n_educ_radio  INT UNSIGNED NOT NULL DEFAULT 0 AFTER accesibilidad',
        'alumnos_radio INT UNSIGNED NOT NULL DEFAULT 0 AFTER n_educ_radio',
        'docentes_radio INT UNSIGNED NOT NULL DEFAULT 0 AFTER alumnos_radio',
        'demanda DOUBLE NULL AFTER docentes_radio',
    ] as $colDem) {
        if ($d->query('ALTER TABLE manzana_indicador ADD COLUMN IF NOT EXISTS ' . $colDem) === false) {
            fallo('indicadores ALTER demanda: ' . $d->error);
        }
    }

    $t0 = microtime(true);

    // 1) base: demografia y vivienda del censo + area de la manzana.
    //    Se recorre manzana (secuencia=1) con LEFT JOIN al censo: las 21.382
    //    sin censo entran con tiene_censo=0 y los indicadores de poblacion NULL.
    $d->query('DELETE FROM manzana_indicador');
    $sql = <<<SQL
INSERT INTO manzana_indicador (
  manzana_id, idmanzana, ubigeo, estrato, tiene_censo, area_km2,
  pob_total, pob_densidad_km2, ratio_h_m,
  pct_0_14, pct_15_29, pct_30_44, pct_45_64, pct_65_mas,
  viviendas, tam_hogar_prom,
  pct_agua_red, pct_desague_red, pct_electricidad, idx_calidad_vivienda,
  n_salud, n_educacion, n_transporte, n_ancla_radio, accesibilidad,
  n_educ_radio, alumnos_radio, docentes_radio, demanda
)
SELECT
  m.id, m.idmanzana, m.ubigeo, m.estrato,
  IF(c.id IS NULL, 0, 1),
  ROUND(ST_Area(m.geom)*110.574*111.320*COS(RADIANS(ST_Y(ST_Centroid(m.geom)))), 6),
  c.pob_total,
  IF(c.pob_total > 0, ROUND(c.pob_total / NULLIF(ST_Area(m.geom)*110.574*111.320*COS(RADIANS(ST_Y(ST_Centroid(m.geom)))),0), 1), NULL),
  IF(c.c5_p2_2 > 0, ROUND(c.c5_p2_1 / c.c5_p2_2, 3), NULL),
  IF(c.pob_total > 0, ROUND(c.grupos_eda / c.pob_total * 100, 2), NULL),
  IF(c.pob_total > 0, ROUND(c.grupos_e_1 / c.pob_total * 100, 2), NULL),
  IF(c.pob_total > 0, ROUND(c.grupos_e_2 / c.pob_total * 100, 2), NULL),
  IF(c.pob_total > 0, ROUND(c.grupos_e_3 / c.pob_total * 100, 2), NULL),
  IF(c.pob_total > 0, ROUND(c.grupos_e_4 / c.pob_total * 100, 2), NULL),
  c.num_viv_pa,
  IF(c.num_viv_pa > 0, ROUND(c.pob_total / c.num_viv_pa, 2), NULL),
  IF(c.id IS NULL, NULL, ROUND((c.c2_p6_1 + c.c2_p6_2) / NULLIF(c.c2_p6_1+c.c2_p6_2+c.c2_p6_3+c.c2_p6_4+c.c2_p6_5+c.c2_p6_6+c.c2_p6_7+c.c2_p6_8, 0) * 100, 2)),
  IF(c.id IS NULL, NULL, ROUND((c.c2_p10_1 + c.c2_p10_2) / NULLIF(c.c2_p10_1+c.c2_p10_2+c.c2_p10_3+c.c2_p10_4+c.c2_p10_5+c.c2_p10_6+c.c2_p10_7+c.c2_p10_8, 0) * 100, 2)),
  IF(c.id IS NULL, NULL, ROUND(c.c2_p11_1 / NULLIF(c.c2_p11_1 + c.c2_p11_2, 0) * 100, 2)),
  IF(c.id IS NULL, NULL, ROUND(
    100 * (
        0.25 * COALESCE((c.c2_p3_1 + c.c2_p3_2) / NULLIF(c.c2_p3_1+c.c2_p3_2+c.c2_p3_3+c.c2_p3_4+c.c2_p3_5+c.c2_p3_6+c.c2_p3_7+c.c2_p3_8+c.c2_p3_9, 0), 0)
      + 0.20 * COALESCE((c.c2_p5_1 + c.c2_p5_2 + c.c2_p5_3) / NULLIF(c.c2_p5_1+c.c2_p5_2+c.c2_p5_3+c.c2_p5_4+c.c2_p5_5+c.c2_p5_6+c.c2_p5_7, 0), 0)
      + 0.20 * COALESCE((c.c2_p6_1 + c.c2_p6_2) / NULLIF(c.c2_p6_1+c.c2_p6_2+c.c2_p6_3+c.c2_p6_4+c.c2_p6_5+c.c2_p6_6+c.c2_p6_7+c.c2_p6_8, 0), 0)
      + 0.20 * COALESCE((c.c2_p10_1 + c.c2_p10_2) / NULLIF(c.c2_p10_1+c.c2_p10_2+c.c2_p10_3+c.c2_p10_4+c.c2_p10_5+c.c2_p10_6+c.c2_p10_7+c.c2_p10_8, 0), 0)
      + 0.15 * COALESCE(c.c2_p11_1 / NULLIF(c.c2_p11_1 + c.c2_p11_2, 0), 0)
    ), 2)),
  0, 0, 0, 0, NULL, 0, 0, 0, NULL
FROM manzana m
LEFT JOIN manzana_censo c ON c.manzana_id = m.id
WHERE m.secuencia = 1
SQL;
    if ($d->query($sql) === false) {
        fallo('indicadores INSERT/SELECT: ' . $d->error);
    }

    // 2b) accesibilidad: anclas ACTIVAS por contencion puntual (MBRContains).
    //    Lookup punto a punto con el indice espacial: ~0,75 ms/ancla.
    //    El join espacial completo no usa el indice y tarda >5 min.
    $d->query("DROP TEMPORARY TABLE IF EXISTS _ancla_tmp");
    $d->query("CREATE TEMPORARY TABLE _ancla_tmp (manzana_id INT UNSIGNED, tipo VARCHAR(12)) ENGINE=MEMORY");
    $rAn = $d->query("SELECT tipo, ST_AsText(geom) wkt FROM ancla WHERE geom IS NOT NULL AND (estado IS NULL OR estado = 'ACTIVO')");
    $anclaPts = 0;
    if ($rAn) {
        while ($row = $rAn->fetch_row()) {
            $anclaPts++;
            $wkt = $row[1];
            $tipoA = $row[0];
            // buscar manzana
            $rm = $d->query(
                "SELECT id FROM manzana WHERE secuencia = 1 AND MBRContains(geom, ST_GeomFromText('" . $d->real_escape_string($wkt) . "')) LIMIT 1"
            );
            if ($rm && ($mm = $rm->fetch_row())) {
                $mid = (int)$mm[0];
                $d->query(
                    "INSERT INTO _ancla_tmp (manzana_id, tipo) VALUES ($mid, '" . $d->real_escape_string($tipoA) . "')"
                );
            }
        }
    }
    $d->query(
        "INSERT INTO manzana_indicador (manzana_id, idmanzana, ubigeo, estrato, tiene_censo, area_km2, pob_total, pob_densidad_km2, ratio_h_m, pct_0_14, pct_15_29, pct_30_44, pct_45_64, pct_65_mas, viviendas, tam_hogar_prom, pct_agua_red, pct_desague_red, pct_electricidad, idx_calidad_vivienda, n_salud, n_educacion, n_transporte, n_servicios, n_ocio, n_deporte, n_turismo, n_ancla_radio, accesibilidad, n_educ_radio, alumnos_radio, docentes_radio, demanda)
         SELECT manzana_id, '' , '', 1, 0, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
                SUM(IF(tipo='salud',1,0)), SUM(IF(tipo='educacion',1,0)), SUM(IF(tipo='transporte',1,0)), SUM(IF(tipo='servicios',1,0)),
                SUM(IF(tipo='ocio',1,0)), SUM(IF(tipo='deporte',1,0)), SUM(IF(tipo='turismo',1,0)), 0, 0, 0, 0, 0, NULL
         FROM _ancla_tmp GROUP BY manzana_id
         ON DUPLICATE KEY UPDATE n_salud=VALUES(n_salud), n_educacion=VALUES(n_educacion), n_transporte=VALUES(n_transporte),
                                 n_servicios=VALUES(n_servicios), n_ocio=VALUES(n_ocio), n_deporte=VALUES(n_deporte), n_turismo=VALUES(n_turismo)"
    );
    $d->query("DROP TEMPORARY TABLE _ancla_tmp");

    // 2b3) radio de influencia: anclas ACTIVAS a <= RADIO_ANCLA_M del centroide
    //      de la manzana (n_ancla_radio). Es la variable que alimenta
    //      `accesibilidad`: la contencion puntual (2b) deja ~el 89% de las
    //      manzanas en 0 y el percentil sale binario. Cada ancla consulta el
    //      indice espacial (MBRIntersects con un buffer de ~500 m en grados) y
    //      ST_Distance_Sphere(ST_Centroid(m.geom), ancla) decide en metros;
    //      sin ese filtro el join espacial no usa el indice y tarda >5 min.
    $d->query('DROP TEMPORARY TABLE IF EXISTS _radio');
    $d->query('CREATE TEMPORARY TABLE _radio (
        manzana_id INT UNSIGNED NOT NULL PRIMARY KEY,
        n          INT UNSIGNED NOT NULL
    ) ENGINE=InnoDB');
    $bufRad = sprintf('%.6f', RADIO_ANCLA_M / 111320);
    $rRad = $d->query("SELECT ST_X(geom) lng, ST_Y(geom) lat FROM ancla
                         WHERE geom IS NOT NULL AND (estado IS NULL OR estado = 'ACTIVO')");
    $anclasRadio = 0;
    if ($rRad) {
        while ($a = $rRad->fetch_row()) {
            $anclasRadio++;
            $pt = $d->real_escape_string(sprintf('POINT(%.7f %.7f)', (float)$a[0], (float)$a[1]));
            $okRad = $d->query(
                "INSERT INTO _radio (manzana_id, n)
                 SELECT m.id, 1 FROM manzana m WHERE m.secuencia = 1
                   AND MBRIntersects(m.geom, ST_Buffer(ST_GeomFromText('$pt'), $bufRad))
                   AND ST_Distance_Sphere(ST_Centroid(m.geom), ST_GeomFromText('$pt')) <= " . RADIO_ANCLA_M . "
                 ON DUPLICATE KEY UPDATE n = n + 1"
            );
            if ($okRad === false) {
                fallo('indicadores radio de ancla: ' . $d->error);
            }
        }
    }
    $d->query(
        'UPDATE manzana_indicador i JOIN _radio r ON r.manzana_id = i.manzana_id
         SET i.n_ancla_radio = r.n'
    );
    $d->query('DROP TEMPORARY TABLE _radio');
    // Las anclas CONTENIDAS en la manzana (2b) se cuentan siempre: el centroide
    // puede quedar a >500 m de una ancla que si esta dentro del poligono
    // (manzanas alargadas, o el MBRContains+LIMIT 1 de 2b asigna fuera del
    // radio). Sin este piso, n_ancla_radio quedaria por debajo de n_salud.

    // 2b4) demanda cautiva (4c): locales educativos del padrón MINEDU completo
    //      a <= RADIO_DEMANDA_M (300 m) del centroide. No se usan las anclas:
    //      `ancla` solo guarda los 2.021 locales que OSM no cubría y nos
    //      quitaría el 80 % de la matrícula. Mismo patrón indexado que 2b3:
    //      MBRIntersects usa el índice espacial y ST_Distance_Sphere decide
    //      en metros. Se suman alumnos/docentes por local (varios códigos de
    //      institución pueden compartir edificio, ya agregados en minedu_local).
    $d->query('DROP TEMPORARY TABLE IF EXISTS _demanda');
    $d->query('CREATE TEMPORARY TABLE _demanda (
        manzana_id INT UNSIGNED NOT NULL PRIMARY KEY,
        n_locales  INT UNSIGNED NOT NULL,
        alumnos    INT UNSIGNED NOT NULL,
        docentes   INT UNSIGNED NOT NULL
    ) ENGINE=InnoDB');
    $bufDem = sprintf('%.6f', RADIO_DEMANDA_M / 111320);
    $stContDem = $d->prepare(
        'SELECT id FROM manzana WHERE secuencia = 1 AND MBRContains(geom, ST_GeomFromText(?)) LIMIT 1'
    );
    $rDem = $d->query('SELECT ST_X(geom) lng, ST_Y(geom) lat, alumnos, docentes FROM minedu_local WHERE geom IS NOT NULL');
    $localesDem = 0;
    $contenidosDem = [];   // manzana_id => [n, alumnos, docentes]
    if ($rDem) {
        while ($l = $rDem->fetch_row()) {
            $localesDem++;
            $pt = $d->real_escape_string(sprintf('POINT(%.7f %.7f)', (float)$l[0], (float)$l[1]));
            $alu = max(0, (int)$l[2]);
            $doc = max(0, (int)$l[3]);

            // piso de contención: si el local cae dentro de una manzana cuyo
            // centroide esta lejos (poligono alargado), se cuenta igual.
            $stContDem->bind_param('s', $pt);
            $stContDem->execute();
            $mc = $stContDem->get_result()->fetch_row();
            if ($mc) {
                $mid = (int)$mc[0];
                if (!isset($contenidosDem[$mid])) {
                    $contenidosDem[$mid] = [0, 0, 0];
                }
                $contenidosDem[$mid][0]++;
                $contenidosDem[$mid][1] += $alu;
                $contenidosDem[$mid][2] += $doc;
            }

            $okDem = $d->query(
                "INSERT INTO _demanda (manzana_id, n_locales, alumnos, docentes)
                 SELECT m.id, 1, $alu, $doc FROM manzana m WHERE m.secuencia = 1
                   AND MBRIntersects(m.geom, ST_Buffer(ST_GeomFromText('$pt'), $bufDem))
                   AND ST_Distance_Sphere(ST_Centroid(m.geom), ST_GeomFromText('$pt')) <= " . RADIO_DEMANDA_M . "
                 ON DUPLICATE KEY UPDATE n_locales = n_locales + 1,
                     alumnos = alumnos + VALUES(alumnos), docentes = docentes + VALUES(docentes)"
            );
            if ($okDem === false) {
                fallo('indicadores demanda radio: ' . $d->error);
            }
        }
    }
    $stContDem->close();

    $d->query(
        'UPDATE manzana_indicador i JOIN _demanda x ON x.manzana_id = i.manzana_id
         SET i.n_educ_radio = x.n_locales, i.alumnos_radio = x.alumnos, i.docentes_radio = x.docentes'
    );
    if ($contenidosDem !== []) {
        $d->query('CREATE TEMPORARY TABLE _dem_con (
            manzana_id INT UNSIGNED NOT NULL PRIMARY KEY,
            n_locales  INT UNSIGNED NOT NULL,
            alumnos    INT UNSIGNED NOT NULL,
            docentes   INT UNSIGNED NOT NULL
        ) ENGINE=MEMORY');
        $insDem = $d->prepare('INSERT INTO _dem_con (manzana_id, n_locales, alumnos, docentes) VALUES (?,?,?,?)');
        foreach ($contenidosDem as $mid => $v) {
            $insDem->bind_param('iiii', $mid, $v[0], $v[1], $v[2]);
            $insDem->execute();
        }
        $insDem->close();
        // El piso va DESPUES del radio: si el local esta contenido en la
        // manzana pero su centroide quedo a >300 m, se cuenta igual sin
        // duplicar (GREATEST, no suma).
        $d->query(
            'UPDATE manzana_indicador i JOIN _dem_con c ON c.manzana_id = i.manzana_id
             SET i.n_educ_radio   = GREATEST(i.n_educ_radio,   c.n_locales),
                 i.alumnos_radio  = GREATEST(i.alumnos_radio,  c.alumnos),
                 i.docentes_radio = GREATEST(i.docentes_radio, c.docentes)'
        );
        $d->query('DROP TEMPORARY TABLE _dem_con');
    }
    // Totales leidos de la tabla YA con el piso de contencion aplicado. Si se
    // leen de _demanda (pre-piso), la auditoria 4c no cuadra: el piso anade
    // alumnos/docentes de locales contenidos cuyo centroide quedo a >300 m.
    $d->query('DROP TEMPORARY TABLE _demanda');
    $paresDem   = (int)$d->query('SELECT COALESCE(SUM(n_educ_radio),0) FROM manzana_indicador')->fetch_row()[0];
    $sumaAluDem = (int)$d->query('SELECT COALESCE(SUM(alumnos_radio),0) FROM manzana_indicador')->fetch_row()[0];
    $sumaDocDem = (int)$d->query('SELECT COALESCE(SUM(docentes_radio),0) FROM manzana_indicador')->fetch_row()[0];
    // percentil de demanda: alumnos en radio (0 para las que no tienen local
    // cerca). Igual que accesibilidad, da gradiente y permite ponderar.
    $d->query(
        "UPDATE manzana_indicador i JOIN (
           SELECT manzana_id, PERCENT_RANK() OVER (ORDER BY alumnos_radio) * 100 AS p
           FROM manzana_indicador
         ) t ON t.manzana_id = i.manzana_id
         SET i.demanda = ROUND(t.p, 2)"
    );
    $d->query(
        'UPDATE manzana_indicador
         SET n_ancla_radio = GREATEST(n_ancla_radio, n_salud + n_educacion + n_transporte + n_servicios
                                                + n_ocio + n_deporte + n_turismo)'
    );
    //    El lookup punto-a-punto usa el indice espacial (range sobre sp_geom):
    //    ~0,75 ms/local. El join espacial completo no usa el indice y tarda >5 min.
    $stBusca = $d->prepare(
        'SELECT id FROM manzana WHERE secuencia = 1 AND MBRContains(geom, ST_GeomFromText(?)) LIMIT 1'
    );
    $r   = $d->query('SELECT id, giro_id, lng, lat FROM empresa
                      WHERE geom IS NOT NULL AND lng IS NOT NULL AND lat IS NOT NULL');
    $loc = [];   // manzana_id => [n_locales, [giro_id => true]]
    $totalPts  = 0;
    $asignados = 0;
    while ($row = $r->fetch_row()) {
        $totalPts++;
        $wkt = sprintf('POINT(%.7f %.7f)', (float)$row[2], (float)$row[3]);
        $stBusca->bind_param('s', $wkt);
        $stBusca->execute();
        $m = $stBusca->get_result()->fetch_row();
        if (!$m) {
            continue;   // el punto cae fuera de toda manzana (calle, parque...)
        }
        $mid = (int)$m[0];
        if (!isset($loc[$mid])) {
            $loc[$mid] = [0, []];
        }
        $loc[$mid][0]++;
        if ($row[1] !== null) {
            $loc[$mid][1][(int)$row[1]] = true;
        }
        $asignados++;
    }
    $stBusca->close();

    if ($loc !== []) {
        $d->query('CREATE TEMPORARY TABLE _loc (
            manzana_id INT UNSIGNED NOT NULL PRIMARY KEY,
            n_locales  INT UNSIGNED NOT NULL,
            n_giros    INT UNSIGNED NOT NULL
        )');
        $ins = $d->prepare('INSERT INTO _loc (manzana_id, n_locales, n_giros) VALUES (?,?,?)');
        foreach ($loc as $mid => $v) {
            $nl = $v[0];
            $ng = count($v[1]);
            $ins->bind_param('iii', $mid, $nl, $ng);
            $ins->execute();
        }
        $ins->close();
        $d->query('UPDATE manzana_indicador i JOIN _loc l ON l.manzana_id = i.manzana_id
                   SET i.n_locales = l.n_locales, i.n_giros = l.n_giros');
        $d->query('DROP TEMPORARY TABLE _loc');
    }

    // 2b2) accesibilidad 0..100 por percentil del radio de influencia
    //      (n_ancla_radio, anclas ACTIVAS a <=500 m del centroide). No se usa
    //      la contencion puntual: quedaria binaria (89.820 manzanas en 0).
    $d->query(
        "UPDATE manzana_indicador i JOIN (
           SELECT manzana_id, PERCENT_RANK() OVER (ORDER BY n_ancla_radio) * 100 AS p
           FROM manzana_indicador
         ) t ON t.manzana_id = i.manzana_id
         SET i.accesibilidad = ROUND(t.p, 2)"
    );

    // 2) actividad economica: se asigna cada local a la manzana que lo contiene.
    $d->query('UPDATE manzana_indicador SET
        locales_por_1000hab = IF(pob_total > 0, ROUND(n_locales / pob_total * 1000, 2), NULL),
        locales_por_km2     = IF(area_km2 > 0, ROUND(n_locales / area_km2, 1), NULL)');

    // 2c) uso de suelo (capa de permisos): se reaplica aqui porque el
    //     INSERT/SELECT del paso 1 reconstruye la fila y deja esto en NULL.
    $uso = aplicar_uso_suelo($d);

    // 4) cuadre duro
    $n       = (int)$d->query('SELECT COUNT(*) FROM manzana_indicador')->fetch_row()[0];
    $nManz   = (int)$d->query('SELECT COUNT(*) FROM manzana WHERE secuencia = 1')->fetch_row()[0];
    $nCon    = (int)$d->query('SELECT COUNT(*) FROM manzana_indicador WHERE tiene_censo = 1')->fetch_row()[0];
    $nCenso  = (int)$d->query('SELECT COUNT(*) FROM manzana_censo')->fetch_row()[0];
    $sumaLoc = (int)$d->query('SELECT COALESCE(SUM(n_locales),0) FROM manzana_indicador')->fetch_row()[0];
    $nSalud  = (int)$d->query('SELECT COALESCE(SUM(n_salud),0) FROM manzana_indicador')->fetch_row()[0];
    $nEdu    = (int)$d->query('SELECT COALESCE(SUM(n_educacion),0) FROM manzana_indicador')->fetch_row()[0];
    $nTra    = (int)$d->query('SELECT COALESCE(SUM(n_transporte),0) FROM manzana_indicador')->fetch_row()[0];
    $nServ   = (int)$d->query('SELECT COALESCE(SUM(n_servicios),0) FROM manzana_indicador')->fetch_row()[0];
    $nOcio   = (int)$d->query('SELECT COALESCE(SUM(n_ocio),0) FROM manzana_indicador')->fetch_row()[0];
    $nDep    = (int)$d->query('SELECT COALESCE(SUM(n_deporte),0) FROM manzana_indicador')->fetch_row()[0];
    $nTur    = (int)$d->query('SELECT COALESCE(SUM(n_turismo),0) FROM manzana_indicador')->fetch_row()[0];
    $nAncla  = (int)$d->query("SELECT COUNT(*) FROM ancla WHERE tipo = 'salud' AND estado = 'ACTIVO'")->fetch_row()[0];
    $nRadio  = (int)$d->query('SELECT COALESCE(SUM(n_ancla_radio),0) FROM manzana_indicador')->fetch_row()[0];
    $sinRadio = (int)$d->query('SELECT COUNT(*) FROM manzana_indicador WHERE n_ancla_radio = 0')->fetch_row()[0];
    $nEduRad  = (int)$d->query('SELECT COALESCE(SUM(n_educ_radio),0) FROM manzana_indicador')->fetch_row()[0];
    $conDem   = (int)$d->query('SELECT COUNT(*) FROM manzana_indicador WHERE alumnos_radio > 0')->fetch_row()[0];
    $maxAluDem = (int)$d->query('SELECT COALESCE(MAX(alumnos_radio),0) FROM manzana_indicador')->fetch_row()[0];
    $aluTotDem = (int)$d->query('SELECT COALESCE(SUM(alumnos),0) FROM minedu_local')->fetch_row()[0];
    if ($n !== $nManz) {
        fallo("CUADRE FALLIDO: indicadores=$n manzanas(secuencia=1)=$nManz");
    }
    if ($nCon !== $nCenso) {
        fallo("CUADRE FALLIDO: tiene_censo=$nCon manzana_censo=$nCenso");
    }
    if ($nRadio < $nSalud + $nEdu + $nTra + $nServ + $nOcio + $nDep + $nTur) {
        fallo("CUADRE FALLIDO: anclas en radio de " . RADIO_ANCLA_M . " m ($nRadio) < anclas contenidas ("
            . $nSalud . " salud + $nEdu educacion + $nTra transporte + $nServ servicios + "
            . "$nOcio ocio + $nDep deporte + $nTur turismo)");
    }
    if ($nAncla > 0 && $nRadio === 0) {
        fallo("CUADRE FALLIDO: hay $nAncla anclas activas pero ninguna manzana dentro del radio");
    }
    if ($localesDem > 0 && ($nEduRad === 0 || $conDem === 0)) {
        fallo("CUADRE FALLIDO: hay $localesDem locales MINEDU pero sin demanda en radio");
    }
    if ($maxAluDem > $aluTotDem) {
        fallo("CUADRE FALLIDO: maximo de alumnos en radio ($maxAluDem) > total del padron ($aluTotDem)");
    }

    $seg = microtime(true) - $t0;
    $det = json_encode([
        'filas'              => $n,
        'con_censo'          => $nCon,
        'sin_censo'          => $n - $nCon,
        'locales_asignados'  => $asignados,
        'locales_sin_manzana' => $totalPts - $asignados,
        'metodo_locales'     => 'contencion espacial indexada (MBRContains punto-a-punto)',
        'anclas_salud_asignadas' => $nSalud,
        'anclas_educacion_asignadas' => $nEdu,
        'anclas_transporte_asignadas' => $nTra,
        'anclas_servicios_asignadas' => $nServ,
        'anclas_ocio_asignadas' => $nOcio,
        'anclas_deporte_asignadas' => $nDep,
        'anclas_turismo_asignadas' => $nTur,
        'anclas_salud_activas'   => $nAncla,
        'metodo_accesibilidad' => 'radio de ' . RADIO_ANCLA_M . ' m sobre el centroide (percentil de n_ancla_radio)',
        'anclas_procesadas_radio' => $anclasRadio,
        'anclas_en_radio'     => $nRadio,
        'manzanas_sin_ancla_radio' => $sinRadio,
        'demanda_radio_m'       => RADIO_DEMANDA_M,
        'metodo_demanda'        => 'locales MINEDU completos a <=300 m del centroide (percentil de alumnos_radio)',
        'locales_educativos_procesados' => $localesDem,
        'locales_educ_en_radio' => $nEduRad,
        'alumnos_en_radio'      => $sumaAluDem,
        'docentes_en_radio'     => $sumaDocDem,
        'manzanas_con_demanda'  => $conDem,
        'manzanas_con_uso_suelo' => $uso['con_uso'] ?? 0,
        'uso_suelo_por_tipo'    => $uso['por_uso'] ?? new stdClass(),
        'metodo_uso_suelo'      => 'centroide en el poligono de zonificacion mas grande (OGIT)',
    ], JSON_UNESCAPED_UNICODE);
    log_import($d, 'indicadores', 'manzana+censo+empresa+ancla', null, $nManz, $n, 0, $det, true);

    printf(
        "indicadores: %d filas (%d con censo, %d sin censo) · %d locales asignados (%d sin manzana) · "
        . "%d anclas salud + %d educacion + %d transporte + %d servicios + %d ocio + %d deporte + %d turismo asignadas · "
        . "%d anclas en radio %d m (%d manzanas sin ancla) · demanda: %d locales en radio %d m "
        . "(%d alumnos, %d docentes, %d manzanas) · %d con zona de uso de suelo  (%.1f s)\n",
        $n, $nCon, $n - $nCon, $asignados, $totalPts - $asignados, $nSalud, $nEdu, $nTra, $nServ,
        $nOcio, $nDep, $nTur,
        $nRadio, RADIO_ANCLA_M, $sinRadio,
        $nEduRad, RADIO_DEMANDA_M, $sumaAluDem, $sumaDocDem, $conDem, $uso['con_uso'] ?? 0, $seg
    );
    ok_ln('manzana_indicador: feature store listo por manzana');
}

// --------------------------------------------- uso de suelo · capa de permisos
/*
 * Capa de PERMISOS / USO DE SUELO (OGIT, ArcGIS sin autenticacion):
 *   Zonficacion_Urbana_Vigente_LM_03022026 (feb-2026), 108.602 poligonos.
 *
 * Es la capa que responde "aqui PUEDO poner un negocio?" antes de mirar
 * competencia ni saturacion: suelo comercial (CZ/CV/CM), vivienda-taller,
 * equipamiento (educacion/salud), industria, recreacion, agricola, proteccion
 * y zonas de regulacion especial.
 *
 * Reglas del paso:
 *   - descarga paginada (USO_PAG por pagina) cacheada en uso/pagina_*.json;
 *     se reutiliza lo ya bajado, asi que re-ejecutar es barato.
 *   - cada clase de zona pasa por USO_REGLAS: si ninguna regla aplica, el paso
 *     se detiene. No existen zonas "sin clasificar" silenciosas.
 *   - la manzana toma el poligono mas grande que contiene su centroide
 *     (busqueda punto a punto con el indice espacial, igual que F3/anclas).
 */

/**
 * Clase de zonificacion (sclas_zoni en mayusculas) -> uso general, nivel de
 * comercio permitido y nombre de la regla aplicada.
 *
 * `comercio`: 0 = incompatible (agro, industria, equipamiento, reserva natural),
 * 1 = permitido condicionado (residencial, recreacion, ordenanzas que
 * condicionan el uso sin prohibirlo), 2 = permitido pleno (zona comercial).
 *
 * Ordenado: manda la PRIMERA regla que matchea, asi que las especificas van
 * antes que las genericas (COMERCIO INDUSTRIAL antes que INDUSTRI, y
 * REGLAMENTACION antes que DENSIDAD, porque hay "densidad media - riesgo").
 */
const USO_REGLAS = [
    // Proteccion y tratamiento (PTP/PTS): 76 poligonos gigantes (535 km2) que
    // tapan lomas y cerros urbanizados; la ordenanza acondiciona el uso, no lo
    // prohibe -> comercio 1. Las reservas naturales siguen en 0 (regla abajo).
    ['/PROTECCI[ÓO]N Y TRATAMIENTO/u', 'proteccion', 1, 'paisajistico'],
    ['/COMERCIO INDUSTRIAL/u', 'industrial',    2, 'comercio-industrial'],
    ['/COMERCIO/u',            'comercial',     2, 'comercio'],
    ['/INDUSTRI/u',            'industrial',    0, 'industria'],
    ['/EDUCACI/u',             'equipamiento',  0, 'educacion'],
    ['/SALUD|HOSPITAL|POSTA|M[ÉE]DIC/u', 'equipamiento', 0, 'salud'],
    ['/RECREACI|PARQUE/u',     'recreacion',    1, 'recreacion'],
    ['/AGR[ÍI]COL|AGROPECUARI|AGRARIA|CASA HUERTA/u', 'agricola', 0, 'agricola'],
    ['/PROTECCI[ÓO]N|RESERVA NATURAL|RESERVA URBANA|NATURAL|ECOL[ÓO]GICA'
        . '|FAJA MARGINAL|PAISAJ[ÍI]STIC/u', 'proteccion', 0, 'proteccion'],
    // Reglamentacion especial: el uso lo fija caso por caso la ordenanza (riesgo,
    // arqueologia, sentencia) -> no lo prohibe, lo condiciona -> comercio 1.
    ['/REGLAMENTACI[ÓO]N|TRATAMIENTO|RIESGO|PELIGROS|GEOT[ÉE]CNIC|EXPANSI[ÓO]N URBANA'
        . '|EXPUESTA|HUAYCO|INTERCAMBIO VIAL|SENTENCIA|PENDIENTE|RECUPERACI[ÓO]N DE'
        . '|RESIDUOS S[ÓO]LIDOS|ARQUEOL[ÓO]GIC/u', 'especial', 1, 'regulacion'],
    ['/RESIDENCIAL|DENSIDAD|VIVIENDA-TALLER/u', 'residencial', 1, 'residencial'],
    ['/INTENSIDAD/u',          'residencial',   1, 'intensidad'],
    ['/OTROS USOS|USOS ESPECIALES|CENTRALIDAD|FRENTE URBANO|DERECHO VIAL|SEMIR[ÚU]STIC'
        . '|MONUMENTAL|INTER[ÉE]S SOCIAL|CONDICIONAD|CENTRO POBLADO RURAL|RECUPERACI/u',
        'especial', 1, 'usos-especiales'],
];

/** Usos generales admitidos en uso_zona.uso / manzana_indicador.uso. */
const USO_TIPOS = ['residencial', 'comercial', 'industrial', 'equipamiento',
                   'recreacion', 'agricola', 'proteccion', 'especial'];

/**
 * Aplica USO_REGLAS a un listado de clases distintas.
 *
 * @param array<string> $clases
 * @return array<string, array{0:string,1:int,2:string}> clase => [uso, comercio, regla]
 */
function uso_reglas(array $clases): array
{
    $mapa = [];
    $sin  = [];
    foreach ($clases as $clase) {
        $c = mb_strtoupper(trim((string) $clase), 'UTF-8');
        foreach (USO_REGLAS as [$patron, $uso, $comercio, $regla]) {
            if (preg_match($patron, $c) === 1) {
                $mapa[$clase] = [$uso, $comercio, $regla];
                continue 2;
            }
        }
        $sin[] = $clase;
    }
    if ($sin !== []) {
        fallo('zonificacion: ' . count($sin) . ' clases de zona sin regla en USO_REGLAS -> '
            . implode(' | ', array_slice($sin, 0, 15)));
    }
    return $mapa;
}

/** GET JSON al FeatureServer con reintentos (mismo patron que minedu_get). */
function uso_query(array $params): array
{
    $url    = USO_SVC . '/query?' . http_build_query($params);
    $ultimo = 'sin intentos';
    for ($try = 0; $try < 4; $try++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'User-Agent: ' . OVERPASS_UA],
        ]);
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($raw !== false && $code === 200) {
            $j = json_decode((string) $raw, true);
            if (!is_array($j)) {
                fallo('zonificacion: respuesta que no es JSON: ' . substr((string) $raw, 0, 200));
            }
            if (isset($j['error'])) {
                fallo('zonificacion: error del servicio: ' . json_encode($j['error']));
            }
            return $j;
        }
        $ultimo = "code=$code err=$err";
        usleep((600 + $try * 1500) * 1000);
    }
    fallo('zonificacion: ' . $ultimo . ' :: ' . $url);
    return [];
}

/** Tablas nuevas + columnas de manzana_indicador (idempotente). */
function uso_ddl(mysqli $d): void
{
    $ddl = [
        'CREATE TABLE IF NOT EXISTS uso_suelo (
             id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
             objeto_id INT UNSIGNED  NOT NULL,
             codigo    VARCHAR(30)   NOT NULL DEFAULT "",
             clase     VARCHAR(160)  NOT NULL,
             etiqueta  VARCHAR(200)  NOT NULL DEFAULT "",
             geom      GEOMETRY      NOT NULL,
             PRIMARY KEY (id),
             UNIQUE KEY u_uso_objeto (objeto_id),
             KEY k_uso_clase (clase),
             SPATIAL KEY s_uso_geom (geom)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS uso_zona (
             zona     VARCHAR(160)   NOT NULL,
             uso      VARCHAR(16)    NOT NULL,
             comercio TINYINT UNSIGNED NOT NULL,
             regla    VARCHAR(40)    NOT NULL,
             PRIMARY KEY (zona),
             KEY k_uso_zona_uso (uso)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ];
    foreach ($ddl as $sql) {
        if ($d->query($sql) === false) {
            fallo('uso DDL: ' . $d->error);
        }
    }
    if ($d->query("SHOW TABLES LIKE 'manzana_indicador'")->num_rows === 0) {
        return; // sin feature store todavia: las columnas las trae 'esquema'
    }
    $cols = [
        'ADD COLUMN IF NOT EXISTS uso VARCHAR(16) NULL AFTER accesibilidad',
        'ADD COLUMN IF NOT EXISTS uso_zona VARCHAR(160) NULL AFTER uso',
        'ADD COLUMN IF NOT EXISTS uso_comercio TINYINT UNSIGNED NULL AFTER uso_zona',
    ];
    foreach ($cols as $c) {
        if ($d->query('ALTER TABLE manzana_indicador ' . $c) === false) {
            fallo('uso ALTER manzana_indicador: ' . $d->error);
        }
    }
}

/**
 * Descarga las paginas de zonificacion (cache en uso/) y las carga en
 * uso_suelo. Cuadre duro: filas + descartadas = poligonos del servicio.
 *
 * @return array{leidos:int, insertados:int, descartados:int, total:int, bytes:int, paginas:int}
 */
function uso_descargar(mysqli $d): array
{
    if (!is_dir(USO_DIR) && !mkdir(USO_DIR, 0775, true)) {
        fallo('no se pudo crear el directorio ' . USO_DIR);
    }
    $remoto = uso_query(['f' => 'json', 'where' => '1=1', 'returnCountOnly' => 'true']);
    $total  = (int) ($remoto['count'] ?? 0);
    if ($total <= 0) {
        fallo('zonificacion: el servicio no devuelve el conteo de poligonos');
    }

    // Ya ingerido: no se vuelve a descargar ni a insertar (re-ejecuciones baratas).
    $enBd0 = (int) $d->query('SELECT COUNT(*) FROM uso_suelo')->fetch_row()[0];
    if ($enBd0 === $total) {
        $bytes0 = 0;
        foreach ((array) glob(USO_DIR . '/pagina_*.json') as $f) {
            $bytes0 += (int) filesize($f);
        }
        return ['leidos' => $total, 'insertados' => $total, 'descartados' => 0,
                'total' => $total, 'bytes' => $bytes0,
                'paginas' => (int) ceil($total / USO_PAG), 'nuevas' => 0];
    }

    $st = $d->prepare(
        'INSERT INTO uso_suelo (objeto_id, codigo, clase, etiqueta, geom)
         VALUES (?,?,?,?,ST_GeomFromText(?))
         ON DUPLICATE KEY UPDATE objeto_id = VALUES(objeto_id)'
    );
    if ($st === false) {
        fallo('uso_suelo INSERT: ' . $d->error);
    }

    $leidos = 0;
    $nuevo  = 0;
    $bytes  = 0;
    $motivos = [];

    for ($off = 0; $off < $total; $off += USO_PAG) {
        $ruta = USO_DIR . '/pagina_' . str_pad((string) $off, 7, '0', STR_PAD_LEFT) . '.json';
        if (!is_file($ruta)) {
            $j = uso_query([
                'f'                 => 'geojson',
                'where'             => '1=1',
                'outFields'         => 'OBJECTID,simb_zoni,sclas_zoni,etiqueta',
                'outSR'             => '4326',
                'geometryPrecision' => '6',
                'orderByFields'     => 'OBJECTID',
                'resultOffset'      => (string) $off,
                'resultRecordCount' => (string) USO_PAG,
                'returnGeometry'    => 'true',
            ]);
            if (($j['type'] ?? '') !== 'FeatureCollection' || !isset($j['features'])) {
                fallo('zonificacion: pagina invalida en offset ' . $off);
            }
            $raw = json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($raw === false || file_put_contents($ruta, $raw) === false) {
                fallo('zonificacion: no se pudo escribir ' . $ruta);
            }
            $nuevo++;
        }
        $bytes += (int) filesize($ruta);

        $gj = json_decode((string) file_get_contents($ruta), true);
        if (!is_array($gj) || ($gj['type'] ?? '') !== 'FeatureCollection' || !isset($gj['features'])) {
            fallo('zonificacion: pagina corrupta: ' . $ruta);
        }
        foreach ($gj['features'] as $f) {
            // f=geojson trae los atributos en "properties"; f=json los trae en "attributes"
            $a     = $f['attributes'] ?? $f['properties'] ?? [];
            $clase = mb_substr(trim((string) ($a['sclas_zoni'] ?? '')), 0, 160, 'UTF-8');
            if ($clase === '') {
                $motivos['sin clase de zona'] = ($motivos['sin clase de zona'] ?? 0) + 1;
                continue;
            }
            $motivosGeom = [];
            $wkt = geojson_a_wkt(is_array($f['geometry'] ?? null) ? $f['geometry'] : [], $motivosGeom);
            if ($wkt === null) {
                foreach ($motivosGeom as $m) {
                    $motivos[$m] = ($motivos[$m] ?? 0) + 1;
                }
                continue;
            }
            $oid    = (int) ($a['OBJECTID'] ?? $f['id'] ?? 0);
            if ($oid === 0) {
                fallo('zonificacion: poligono sin OBJECTID (offset ' . $off . '); '
                    . 'revisa outFields en la descarga');
            }
            $codigo = mb_substr(trim((string) ($a['simb_zoni'] ?? '')), 0, 30, 'UTF-8');
            $etiq   = mb_substr(trim((string) ($a['etiqueta'] ?? '')), 0, 200, 'UTF-8');
            $st->bind_param('issss', $oid, $codigo, $clase, $etiq, $wkt);
            if (!$st->execute()) {
                fallo('uso_suelo INSERT (offset ' . $off . ', objeto ' . $oid . '): ' . $st->error);
            }
            $leidos++;
        }
        printf("\r  paginas %2d/%2d · poligonos leidos %d", intdiv($off, USO_PAG) + 1,
            (int) ceil($total / USO_PAG), $leidos);
    }
    $st->close();
    echo "\n";

    $descartados = $total - $leidos;
    $enBd        = (int) $d->query('SELECT COUNT(*) FROM uso_suelo')->fetch_row()[0];
    if ($enBd + $descartados !== $total) {
        fallo("zonificacion CUADRE FALLIDO: servicio=$total = bd($enBd) + descartados($descartados)");
    }
    if ($enBd === 0) {
        fallo('zonificacion: uso_suelo quedo vacia');
    }
    if ($motivos !== []) {
        aviso('zonificacion: ' . $descartados . ' poligonos descartados -> '
            . json_encode($motivos, JSON_UNESCAPED_UNICODE));
    }

    return [
        'leidos'      => $leidos,
        'insertados'  => $enBd,
        'descartados' => $descartados,
        'total'       => $total,
        'bytes'       => $bytes,
        'paginas'     => (int) ceil($total / USO_PAG),
        'nuevas'      => $nuevo,
    ];
}

/**
 * Carga uso_zona con el mapa completo de las clases presentes en uso_suelo.
 * Si una clase no tiene regla, uso_reglas() aborta el paso.
 */
function uso_mapa(mysqli $d): array
{
    $clases = [];
    $r = $d->query('SELECT DISTINCT clase FROM uso_suelo ORDER BY clase');
    if ($r === false) {
        fallo('uso DISTINCT clase: ' . $d->error);
    }
    while ($row = $r->fetch_row()) {
        $clases[] = $row[0];
    }
    if ($clases === []) {
        fallo('uso_suelo sin clases de zona');
    }
    $mapa = uso_reglas($clases);

    if ($d->query('DELETE FROM uso_zona') === false) {
        fallo('uso_zona DELETE: ' . $d->error);
    }
    $st = $d->prepare('INSERT INTO uso_zona (zona, uso, comercio, regla) VALUES (?,?,?,?)');
    if ($st === false) {
        fallo('uso_zona INSERT: ' . $d->error);
    }
    foreach ($mapa as $clase => [$uso, $comercio, $regla]) {
        $st->bind_param('ssis', $clase, $uso, $comercio, $regla);
        if (!$st->execute()) {
            fallo('uso_zona INSERT [' . $clase . ']: ' . $st->error);
        }
    }
    $st->close();
    return $mapa;
}

/**
 * Asigna a cada manzana (secuencia=1) la zona de su centroide: se buscan los
 * poligonos que lo contienen con el indice espacial y se queda el mas grande.
 * Escribe uso/uso_zona/uso_comercio en manzana_indicador.
 *
 * @return array{estado:string, manzanas:int, con_uso:int, por_uso:array<string,int>,
 *               por_comercio:array<int,int>, seg:float}
 */
function aplicar_uso_suelo(mysqli $d): array
{
    $vacia = $d->query("SHOW TABLES LIKE 'uso_suelo'")->num_rows === 0
        || (int) $d->query('SELECT COUNT(*) FROM uso_suelo')->fetch_row()[0] === 0;
    $sinInd = $d->query("SHOW TABLES LIKE 'manzana_indicador'")->num_rows === 0
        || (int) $d->query('SELECT COUNT(*) FROM manzana_indicador')->fetch_row()[0] === 0;
    if ($vacia || $sinInd) {
        aviso('uso de suelo no aplicado (' . ($vacia ? 'uso_suelo vacia' : 'manzana_indicador vacia')
            . ') -> ejecuta: importar.php uso');
        return ['estado' => 'pendiente', 'manzanas' => 0, 'con_uso' => 0,
                'por_uso' => [], 'por_comercio' => [], 'seg' => 0.0];
    }

    $t0 = microtime(true);
    if ($d->query('DROP TABLE IF EXISTS uso_stg') === false
        || $d->query(
            'CREATE TABLE uso_stg (
                 manzana_id  INT UNSIGNED NOT NULL,
                 uso         VARCHAR(16)  NOT NULL,
                 uso_zona    VARCHAR(160) NOT NULL,
                 uso_comercio TINYINT UNSIGNED NOT NULL,
                 PRIMARY KEY (manzana_id)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        ) === false) {
        fallo('uso_stg: ' . $d->error);
    }

    // mapa clase -> uso/comercio en memoria: la busqueda no puede unir uso_zona
    // dentro del SQL, porque el optimizador dejaria de usar el indice espacial.
    $mapa = [];
    $r = $d->query('SELECT zona, uso, comercio FROM uso_zona');
    if ($r === false) {
        fallo('uso_zona READ: ' . $d->error);
    }
    while ($row = $r->fetch_row()) {
        $mapa[$row[0]] = [$row[1], (int) $row[2]];
    }
    if ($mapa === []) {
        fallo('uso_zona vacia -> ejecuta: importar.php uso');
    }

    $rMz = $d->query('SELECT id, ST_AsText(ST_Centroid(geom)) FROM manzana WHERE secuencia = 1');
    if ($rMz === false) {
        fallo('uso centroides: ' . $d->error);
    }
    $nMz = $rMz->num_rows;
    $stIns = $d->prepare('INSERT INTO uso_stg (manzana_id, uso, uso_zona, uso_comercio) VALUES (?,?,?,?)');
    if ($stIns === false) {
        fallo('uso_stg INSERT: ' . $d->error);
    }

    $procesadas = 0;
    $conUs      = 0;
    while ($mz = $rMz->fetch_row()) {
        $mid = (int) $mz[0];
        $wkt = $mz[1];
        $procesadas++;
        if ($wkt === null || $wkt === '') {
            continue;
        }
        // MBR en la subconsulta (aqui si usa s_uso_geom) y ST_Contains fuera:
        // el optimizador de MariaDB solo recurre al indice espacial cuando la
        // funcion MBR va sola; con ST_Contains en el mismo nivel escanea las
        // 110.699 filas (0,3 s por manzana = 8 horas de import).
        $q = 'SELECT clase FROM (
                  SELECT clase, geom FROM uso_suelo
                   WHERE MBRContains(geom, ST_GeomFromText(\'' . $d->real_escape_string($wkt) . '\'))
              ) t
               WHERE ST_Contains(t.geom, ST_GeomFromText(\'' . $d->real_escape_string($wkt) . '\'))
               ORDER BY ST_Area(t.geom) DESC
               LIMIT 1';
        $r = $d->query($q);
        if ($r === false) {
            fallo('uso lookup manzana ' . $mid . ': ' . $d->error);
        }
        if (($row = $r->fetch_row()) && isset($mapa[$row[0]])) {
            $clase    = $row[0];
            [$uso, $comercio] = $mapa[$clase];
            $stIns->bind_param('issi', $mid, $uso, $clase, $comercio);
            if (!$stIns->execute()) {
                fallo('uso_stg INSERT manzana ' . $mid . ': ' . $stIns->error);
            }
            $conUs++;
        }
        if ($procesadas % 20000 === 0) {
            printf("\r  manzanas %6d/%d · con zona %d", $procesadas, $nMz, $conUs);
        }
    }
    $rMz->free();
    $stIns->close();
    printf("\r  manzanas %6d/%d · con zona %d\n", $nMz, $nMz, $conUs);

    if ($d->query(
        'UPDATE manzana_indicador i
            LEFT JOIN uso_stg s ON s.manzana_id = i.manzana_id
           SET i.uso = s.uso, i.uso_zona = s.uso_zona, i.uso_comercio = s.uso_comercio'
    ) === false) {
        fallo('uso UPDATE manzana_indicador: ' . $d->error);
    }

    $nTotal = (int) $d->query('SELECT COUNT(*) FROM manzana_indicador')->fetch_row()[0];
    $con    = (int) $d->query(
        'SELECT COUNT(*) FROM manzana_indicador WHERE uso IS NOT NULL'
    )->fetch_row()[0];

    $porUso = [];
    $r = $d->query(
        'SELECT COALESCE(uso, "sin zona"), COUNT(*) FROM manzana_indicador
         GROUP BY uso ORDER BY COUNT(*) DESC'
    );
    while ($row = $r->fetch_row()) {
        $porUso[$row[0]] = (int) $row[1];
    }
    $porComercio = [];
    $r = $d->query(
        'SELECT COALESCE(uso_comercio, -1), COUNT(*) FROM manzana_indicador
         GROUP BY uso_comercio ORDER BY uso_comercio'
    );
    while ($row = $r->fetch_row()) {
        $porComercio[(int) $row[0]] = (int) $row[1];
    }
    $d->query('DROP TABLE IF EXISTS uso_stg');

    return [
        'estado'      => 'ok',
        'manzanas'    => $nTotal,
        'con_uso'     => $con,
        'por_uso'     => $porUso,
        'por_comercio' => $porComercio,
        'seg'         => microtime(true) - $t0,
    ];
}

function paso_uso(): void
{
    $d = db();
    usar_bd($d);
    $t0 = microtime(true);

    uso_ddl($d);

    $dl = uso_descargar($d);
    printf("  %d poligonos (%d paginas, %.1f MB en uso/; %d nuevas)\n",
        $dl['total'], $dl['paginas'], $dl['bytes'] / 1048576, $dl['nuevas']);

    $mapa = uso_mapa($d);
    $porRegla = [];
    foreach ($mapa as [$uso, $comercio, $regla]) {
        $porRegla[$regla] = ($porRegla[$regla] ?? 0) + 1;
    }
    printf("  mapa de zonas: %d clases -> %d usos (%s)\n",
        count($mapa), count(array_unique(array_column($mapa, 0))),
        implode(', ', array_map(static fn($k, $v) => "$k=$v", array_keys($porRegla), $porRegla)));

    $ap = aplicar_uso_suelo($d);
    if ($ap['estado'] !== 'ok') {
        fallo('uso: la capa no se pudo aplicar a manzana_indicador');
    }
    $cob = $ap['manzanas'] > 0 ? $ap['con_uso'] / $ap['manzanas'] : 0.0;
    printf("  manzana_indicador: %d/%d con zona de uso (%.1f%%) en %.1f s\n",
        $ap['con_uso'], $ap['manzanas'], $cob * 100, $ap['seg']);
    foreach ($ap['por_uso'] as $uso => $n) {
        printf("    %-11s %6d manzanas\n", $uso, $n);
    }
    if ($cob < 0.50) {
        fallo(sprintf('uso: solo %.1f%% de las manzanas quedo con zona de uso', $cob * 100));
    }
    if ($cob < 0.90) {
        aviso(sprintf('uso: %.1f%% de cobertura (zonas rurales/expansinas fuera del poligono urbano)',
            $cob * 100));
    }

    $hoy = date('Y-m-d');
    $clave = USO_CLAVE;
    $nom   = 'Zonificación urbana vigente de Lima Metropolitana (OGIT)';
    $org   = 'OGIT / Municipalidad de Lima Metropolitana';
    $lic   = 'Uso publico citando la fuente (OGIT)';
    $ref   = '2026-02';
    $fich  = 'uso/*.json (' . $dl['paginas'] . ' paginas)';
    $tam   = $dl['bytes'];
    $filas = $dl['insertados'];
    $estOk = 'ok';
    $notas = 'Suelo con permisos: ' . number_format($filas, 0, ',', '.')
           . ' poligonos con la clase de zona oficial (CZ, CV, RDM, VT, I2...). '
           . 'Mapa clase->uso en uso_zona; la manzana toma el poligono mas grande '
           . 'que contiene su centroide.';
    $stF = $d->prepare(
        'INSERT INTO fuente (clave, nombre, organizacion, licencia, referencia, fichero, tamano_bytes, filas, estado, fecha_ingesta, notas)
         VALUES (?,?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), organizacion=VALUES(organizacion),
           licencia=VALUES(licencia), referencia=VALUES(referencia), fichero=VALUES(fichero),
           tamano_bytes=VALUES(tamano_bytes), filas=VALUES(filas), estado="ok",
           fecha_ingesta=VALUES(fecha_ingesta), notas=VALUES(notas)'
    );
    if ($stF === false) {
        fallo('fuente INSERT: ' . $d->error);
    }
    $stF->bind_param('ssssssiisss', $clave, $nom, $org, $lic, $ref, $fich, $tam, $filas, $estOk, $hoy, $notas);
    if (!$stF->execute()) {
        fallo('fuente INSERT: ' . $stF->error);
    }
    $stF->close();

    $det = json_encode([
        'poligonos_servicio' => $dl['total'],
        'poligonos_bd'       => $dl['insertados'],
        'descartados'        => $dl['descartados'],
        'paginas'            => $dl['paginas'],
        'bytes'              => $dl['bytes'],
        'clases'             => count($mapa),
        'manzanas'           => $ap['manzanas'],
        'manzanas_con_uso'   => $ap['con_uso'],
        'por_uso'            => $ap['por_uso'],
        'por_comercio'       => $ap['por_comercio'],
        'metodo'             => 'centroide de la manzana en el poligono mas grande (MBRContains + ST_Contains)',
    ], JSON_UNESCAPED_UNICODE);
    log_import($d, 'uso', USO_CLAVE, null, $dl['leidos'], $dl['insertados'], $dl['descartados'], $det, true);

    printf("\nuso: %d poligonos -> %d clases mapeadas · %d/%d manzanas con zona (%.1f%%)  (%.1f s)\n",
        $dl['insertados'], count($mapa), $ap['con_uso'], $ap['manzanas'], $cob * 100,
        microtime(true) - $t0);
    ok_ln('uso_suelo + uso_zona listas; manzana_indicador.uso actualizado');
}

// ------------------------------------------------------------- F4 · scoring

/**
 * F4 · Indice de oportunidad comercial (scoring geobusiness). Una fila por
 * manzana con:
 *
 *   php tools/importar.php scoring
 *
 *   ioc_base (0-100) = 0,35*Mercado + 0,25*NivelSocioeconomico
 *                    + 0,20*Ecosistema + 0,20*Accesibilidad
 *   - cada componente en rango PERCENTIL 0-100 (robusto a los extremos);
 *   - Mercado     = 0,7*P(densidad) + 0,3*P(poblacion)
 *   - NSE         = 0,6*P(calidad vivienda) + 0,4*estrato (lineal 1..5 -> 0..100)
 *   - Ecosistema  = P(locales_por_km2)
 *   - Accesibilidad = P(anclas activas a <=500 m), ver F3;
 *   - sin censo se re-normaliza por las dimensiones disponibles y se marca
 *     confianza='baja' (no se inventa el resto).
 *
 *   Por rubro (los 6 del selector): competencia = locales ACTIVOS del mismo
 *   rubro en la manzana (contencion punto-a-punto, igual que F3), sat =
 *   percentil 0..1, y
 *     ioc_<r> = clamp(0..100, ioc_base - 30*sat_<r> + 12*afin_<r>*dem/100)
 *   donde dem es la 4c dimension (percentil de alumnos de colegios a <=300 m)
 *   y afin_<r> es la afinidad del rubro con esa demanda cautiva. La
 *   competencia baja hasta 30 puntos; la demanda suma hasta 12 (menos segun
 *   el rubro), siempre explicable por separado en la ficha.
 */
function paso_scoring(): void
{
    $d = db();
    usar_bd($d);

    if ($d->query("SHOW TABLES LIKE 'manzana_score'")->num_rows === 0) {
        fallo('falta la tabla manzana_score -> ejecuta: importar.php esquema');
    }
    if ((int)$d->query('SELECT COUNT(*) FROM manzana_indicador')->fetch_row()[0] === 0) {
        fallo('falta manzana_indicador -> ejecuta: importar.php indicadores');
    }

    $t0 = microtime(true);
    $d->query('DELETE FROM manzana_score');

    // 1) ioc_base: percentiles por variable (NULL conservado) y re-normalizacion.
    //    Pesos 4 dimensiones: 0,35 Mercado + 0,25 NSE + 0,20 Ecosistema + 0,20 Accesibilidad.
    //    Accesibilidad (manzana_indicador.accesibilidad = percentil de
    //    n_ancla_radio, anclas a <=500 m del centroide) para todas las manzanas.
    $sql = <<<SQL
INSERT INTO manzana_score (manzana_id, ubigeo, estrato, confianza, ioc_base, acc, dem)
SELECT
  i.manzana_id, i.ubigeo, i.estrato,
  IF(i.tiene_censo = 1, 'alta', 'baja'),
  ROUND(
    (0.35*COALESCE(m.mercado,0) + 0.25*COALESCE(n.nse,0) + 0.20*COALESCE(e.eco,0) + 0.20*COALESCE(a.acc,0))
    / (IF(m.mercado IS NULL,0,0.35) + IF(n.nse IS NULL,0,0.25) + IF(e.eco IS NULL,0,0.20) + IF(a.acc IS NULL,0,0.20)),
  2),
  ROUND(COALESCE(a.acc,0), 2),
  ROUND(COALESCE(i.demanda,0), 2)
FROM manzana_indicador i
LEFT JOIN (
  SELECT manzana_id, 0.7*pctl_dens + 0.3*pctl_pob AS mercado
  FROM (
    SELECT manzana_id,
      CASE WHEN pob_densidad_km2 IS NULL THEN NULL
           ELSE PERCENT_RANK() OVER (PARTITION BY (pob_densidad_km2 IS NULL) ORDER BY pob_densidad_km2) * 100 END AS pctl_dens,
      CASE WHEN pob_total IS NULL THEN NULL
           ELSE PERCENT_RANK() OVER (PARTITION BY (pob_total IS NULL) ORDER BY pob_total) * 100 END AS pctl_pob
    FROM manzana_indicador
  ) md
) m ON m.manzana_id = i.manzana_id
LEFT JOIN (
  SELECT manzana_id, 0.6*pctl_cal + 0.4*((estrato-1)*25) AS nse
  FROM (
    SELECT manzana_id, estrato,
      CASE WHEN idx_calidad_vivienda IS NULL THEN NULL
           ELSE PERCENT_RANK() OVER (PARTITION BY (idx_calidad_vivienda IS NULL) ORDER BY idx_calidad_vivienda) * 100 END AS pctl_cal
    FROM manzana_indicador
  ) ns
) n ON n.manzana_id = i.manzana_id
LEFT JOIN (
  SELECT manzana_id, PERCENT_RANK() OVER (ORDER BY locales_por_km2) * 100 AS eco
  FROM manzana_indicador
) e ON e.manzana_id = i.manzana_id
LEFT JOIN (
  SELECT manzana_id, COALESCE(accesibilidad, 0) AS acc
  FROM manzana_indicador
) a ON a.manzana_id = i.manzana_id
SQL;
    if ($d->query($sql) === false) {
        fallo('scoring ioc_base: ' . $d->error);
    }

    // 2) competencia por rubro: locales del mismo rubro dentro de la manzana.
    $stBusca = $d->prepare(
        'SELECT id FROM manzana WHERE secuencia = 1 AND MBRContains(geom, ST_GeomFromText(?)) LIMIT 1'
    );
    $r = $d->query(
        'SELECT e.lng, e.lat, g.rubro
         FROM empresa e LEFT JOIN giro g ON g.id = e.giro_id
         WHERE e.activa = 1 AND e.geom IS NOT NULL
           AND e.lng IS NOT NULL AND e.lat IS NOT NULL'
    );
    $comp = [];   // rubro => manzana_id => contador
    $totalPts = 0;
    while ($row = $r->fetch_row()) {
        $totalPts++;
        $rubro = $row[2] ?? 'otros';
        if (!isset(RUBROS[$rubro])) {
            continue;
        }
        $wkt = sprintf('POINT(%.7f %.7f)', (float)$row[0], (float)$row[1]);
        $stBusca->bind_param('s', $wkt);
        $stBusca->execute();
        $m = $stBusca->get_result()->fetch_row();
        if (!$m) {
            continue;
        }
        $mid = (int)$m[0];
        $comp[$rubro][$mid] = ($comp[$rubro][$mid] ?? 0) + 1;
    }
    $stBusca->close();

    foreach (array_keys(RUBROS) as $rubro) {
        $colComp = "comp_{$rubro}";
        if (isset($comp[$rubro])) {
            $d->query('CREATE TEMPORARY TABLE _c (manzana_id INT UNSIGNED NOT NULL PRIMARY KEY, n INT UNSIGNED NOT NULL)');
            $ins = $d->prepare('INSERT INTO _c (manzana_id, n) VALUES (?,?)');
            foreach ($comp[$rubro] as $mid => $n) {
                $ins->bind_param('ii', $mid, $n);
                $ins->execute();
            }
            $ins->close();
            $d->query("UPDATE manzana_score s JOIN _c ON _c.manzana_id = s.manzana_id SET s.{$colComp} = _c.n");
            $d->query('DROP TEMPORARY TABLE _c');
        }
    }

    // 3) sat_<r> = percentil de competidores (0..1) y ioc_<r> recortado.
    foreach (array_keys(RUBROS) as $rubro) {
        $colComp = "comp_{$rubro}";
        $colSat  = "sat_{$rubro}";
        $colIoc  = "ioc_{$rubro}";
        $ok = $d->query(
            "UPDATE manzana_score s JOIN (
               SELECT manzana_id, PERCENT_RANK() OVER (ORDER BY {$colComp}) AS p
               FROM manzana_score
             ) t ON t.manzana_id = s.manzana_id
             SET s.{$colSat} = t.p"
        );
        if ($ok === false) {
            fallo("scoring sat_{$rubro}: " . $d->error);
        }
        // 4c ·bono de demanda segun afinidad del rubro: 12*afin*dem/100, con
        // dem en percentil 0..100. Se acota el resultado a [0,100] porque el
        // bono puede empujar por encima del tope del indice.
        $porPunto = sprintf('%.4f', BONO_DEMANDA_MAX * (AFINIDAD_DEMANDA[$rubro] ?? 0.0) / 100);
        $ok = $d->query(
            "UPDATE manzana_score
             SET {$colIoc} = LEAST(100, GREATEST(0,
                   ROUND(ioc_base - 30 * {$colSat} + {$porPunto} * COALESCE(dem, 0), 2)))"
        );
        if ($ok === false) {
            fallo("scoring ioc_{$rubro}: " . $d->error);
        }
    }

    // 4) cuadre duro
    $n      = (int)$d->query('SELECT COUNT(*) FROM manzana_score')->fetch_row()[0];
    $nManz  = (int)$d->query('SELECT COUNT(*) FROM manzana WHERE secuencia = 1')->fetch_row()[0];
    $nCon   = (int)$d->query("SELECT COUNT(*) FROM manzana_score WHERE confianza = 'alta'")->fetch_row()[0];
    $nCenso = (int)$d->query('SELECT COUNT(*) FROM manzana_censo')->fetch_row()[0];
    if ($n !== $nManz) {
        fallo("CUADRE FALLIDO: score=$n manzanas(secuencia=1)=$nManz");
    }
    if ($nCon !== $nCenso) {
        fallo("CUADRE FALLIDO: confianza alta=$nCon manzana_censo=$nCenso");
    }

    $seg = microtime(true) - $t0;
    log_import($d, 'scoring', 'manzana_indicador+empresa', null, $nManz, $n, 0,
        json_encode([
            'filas'      => $n,
            'conf_alta'  => $nCon,
            'conf_baja'  => $n - $nCon,
            'metodo'     => 'percentiles + pesos (ver diccionario / MAÑANA.md F4)',
            'competencia_solo_activos' => true,
            'bono_demanda_max' => BONO_DEMANDA_MAX,
            'afinidades_demanda' => AFINIDAD_DEMANDA,
            'formula_rubro'  => 'clamp(0..100, ioc_base - 30*sat_r + 12*afin_r*dem/100)',
        ], JSON_UNESCAPED_UNICODE), true);

    printf("scoring: %d filas (%d confianza alta, %d baja)  (%.1f s)\n", $n, $nCon, $n - $nCon, $seg);
    ok_ln('manzana_score: indice de oportunidad comercial listo');
}

// ---------------------------------------------------------------- F1 · catalogo

/** Tablas del modelo: todas las que documenta el diccionario. */
const TABLAS_MODELO = [
    'alquiler_distrito', 'ancla', 'diccionario', 'distrito', 'empresa', 'fuente', 'geo_cache',
    'giro', 'giro_config', 'importacion_log', 'manzana', 'manzana_censo',
    'manzana_indicador', 'manzana_score', 'minedu_local', 'precio',
    'servicio', 'uso_suelo', 'uso_zona', 'via', 'zona', 'zona_estrato',
];

/**
 * Cuenta features de un GeoJSON sin decodificarlo (135 MB de censo + 119 MB de
 * estratos). El token "type":"Feature" mide 16 bytes: si en la cola del trozo
 * anterior solo guardamos 15, un token completo nunca cabe ahi, asi que no se
 * cuenta dos veces ni se corta en la frontera. "FeatureCollection" no matchea
 * porque tras "Feature" viene una C, no una comilla.
 */
function contar_features(string $ruta): int
{
    $h = @fopen($ruta, 'rb');
    if ($h === false) {
        fallo("no se puede leer el fichero fuente: $ruta");
    }
    $n    = 0;
    $cola = '';
    while (!feof($h)) {
        $buf = fread($h, 1 << 20);
        if ($buf === false) {
            break;
        }
        $s    = $cola . $buf;
        $n   += substr_count($s, '"type":"Feature"');
        $cola = substr($s, -15);
    }
    fclose($h);
    return $n;
}

/** Filas de datos de la primera hoja de un xlsx (menos la fila de cabecera). */
function contar_filas_xlsx(string $ruta): int
{
    $z = new ZipArchive();
    if ($z->open($ruta) !== true) {
        fallo("no se puede abrir $ruta");
    }
    $xml = $z->getFromName('xl/worksheets/sheet1.xml');
    $z->close();
    if ($xml === false || $xml === null) {
        fallo("no hay hoja sheet1.xml en $ruta");
    }
    return max(0, substr_count($xml, '<row') - 1);
}

/** Columnas reales del modelo: [tabla][columna] => tipo de MySQL. */
function columnas_modelo(mysqli $d): array
{
    $q = implode(',', array_map(static fn($t) => "'" . $t . "'", TABLAS_MODELO));
    $cols = [];
    $r = $d->query(
        "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = '" . BD . "' AND TABLE_NAME IN ($q)
         ORDER BY TABLE_NAME, ORDINAL_POSITION"
    );
    while ($row = $r->fetch_row()) {
        $cols[$row[0]][$row[1]] = $row[2];
    }
    return $cols;
}

/** Tipo logico (lo que se guarda en diccionario.tipo) a partir del tipo real. */
function tipo_logico(string $mysql): string
{
    $t = strtolower($mysql);
    if (preg_match('/geometry|point|polygon|linestring|multipolygon/', $t)) {
        return 'geometria';
    }
    if (str_contains($t, 'enum')) {
        return 'enumerado';
    }
    if (str_contains($t, 'date')) {
        return 'fecha';
    }
    if (str_contains($t, 'tinyint(1)')) {
        return 'booleano';
    }
    if (str_contains($t, 'int')) {
        return 'entero';
    }
    if (preg_match('/double|decimal|float|numeric/', $t)) {
        return 'decimal';
    }
    return 'texto';
}

/**
 * Datos del catalogo: un registro por dataset que entra (o entrara) al sistema.
 * `filas` y `tamano_bytes` se calculan leyendo el fichero o la tabla de origen,
 * nunca se declaran a mano. `fecha_ingesta` sale del importacion_log del paso
 * que lo trajo; los datasets todavia no ingeridos la dejan NULL.
 */
function catalogo_fuentes(mysqli $d): array
{
    $fecha = static function (mysqli $d, string $paso): ?string {
        $st = $d->prepare('SELECT MIN(DATE(creado)) FROM importacion_log WHERE paso = ? AND ok = 1');
        $st->bind_param('s', $paso);
        $st->execute();
        $v = $st->get_result()->fetch_row()[0];
        $st->close();
        return ($v === null || $v === '') ? null : (string)$v;
    };

    // -- estratos (manzana) -------------------------------------------------
    $nEstratos = 0;
    $bytesEstratos = 0;
    foreach (listar_stratos() as $f) {
        $ruta = STRATOS . '/' . $f;
        $nEstratos += contar_features($ruta);
        $bytesEstratos += (int)filesize($ruta);
    }

    // -- demas ficheros -----------------------------------------------------
    $fCenso  = RAIZ . '/censo/Manzanas referenciales 2017 inei cenepred GEOGPSPERU SuyoPomalia.json';
    $fDicXls = RAIZ . '/censo/Diccionaro CPV 2017 INEI cenepred GEOGPSPERU SuyoPomalia.xls.xlsx';
    $nCenso  = is_file($fCenso) ? contar_features($fCenso) : null;

    // -- origen geobusiness (copia de las tablas de negocio) ----------------
    $nDemo = null;
    try {
        $nDemo = 0;
        foreach (['giro_config', 'giro', 'zona', 'zona_estrato', 'servicio', 'precio', 'empresa', 'geo_cache'] as $t) {
            $nDemo += (int)$d->query('SELECT COUNT(*) FROM `' . BD_ORIGEN . '`.`' . $t . '`')->fetch_row()[0];
        }
    } catch (Throwable $e) {
        $nDemo = null;
        aviso('sin BD de origen "' . BD_ORIGEN . '" para contar filas: ' . $e->getMessage());
    }
    if ($nDemo === null) {
        $nDemo = (int)$d->query(
            'SELECT (SELECT COUNT(*) FROM giro_config) + (SELECT COUNT(*) FROM giro)
             + (SELECT COUNT(*) FROM zona) + (SELECT COUNT(*) FROM zona_estrato)
             + (SELECT COUNT(*) FROM servicio) + (SELECT COUNT(*) FROM precio)
             + (SELECT COUNT(*) FROM geo_cache)'
        )->fetch_row()[0];
    }

    $nOsm     = (int)$d->query("SELECT COUNT(*) FROM empresa WHERE fuente = 'overpass'")->fetch_row()[0];
    $nUrbania = (int)$d->query('SELECT COUNT(*) FROM alquiler_distrito')->fetch_row()[0];

    // Zonificacion / uso de suelo (capa de permisos): estado real, igual que el
    // censo y las anclas, para que `catalogo` no pise la ingesta de `uso`.
    $hayUso   = $d->query("SHOW TABLES LIKE 'uso_suelo'")->num_rows > 0;
    $nUso     = $hayUso ? (int)$d->query('SELECT COUNT(*) FROM uso_suelo')->fetch_row()[0] : 0;
    $bytesUso = 0;
    foreach ((array) glob(USO_DIR . '/pagina_*.json') as $f) {
        $bytesUso += (int) filesize($f);
    }
    $nUsoZ = $d->query("SHOW TABLES LIKE 'uso_zona'")->num_rows > 0
        ? (int)$d->query('SELECT COUNT(*) FROM uso_zona')->fetch_row()[0] : 0;
    $hayIndUso = $d->query("SHOW TABLES LIKE 'manzana_indicador'")->num_rows > 0;
    $nMzUso = $hayIndUso
        ? (int)$d->query('SELECT COUNT(*) FROM manzana_indicador WHERE uso IS NOT NULL')->fetch_row()[0]
        : 0;
    $nMzInd = $hayIndUso
        ? (int)$d->query('SELECT COUNT(*) FROM manzana_indicador')->fetch_row()[0] : 0;

    // Estado real del censo (F2): ingerido si manzana_censo tiene filas y su
    // diccionario ya esta cargado. Se calcula aqui y no se declara a mano, para
    // que `catalogo` no pise la ingesta al re-ejecutarse.
    $hayCenso  = $d->query("SHOW TABLES LIKE 'manzana_censo'")->num_rows > 0;
    $nCensoBd  = $hayCenso ? (int)$d->query('SELECT COUNT(*) FROM manzana_censo')->fetch_row()[0] : 0;
    $nDicCenso = (int)$d->query("SELECT COUNT(*) FROM diccionario WHERE tabla = 'manzana_censo'")->fetch_row()[0];
    $stCenso   = $nCensoBd > 0 ? 'ok' : 'pendiente';
    $stDic     = ($nCensoBd > 0 && $nDicCenso > 0) ? 'ok' : 'pendiente';
    $fecCenso  = $nCensoBd > 0 ? ($fecha($d, 'censo') ?? date('Y-m-d')) : null;

    // Estado real de las anclas (4a dimension): salud viene de RENIPRESS y
    // los 6 tipos OSM de Overpass. Se calcula aqui y no se declara a mano,
    // igual que el censo, para que `catalogo` no pise la ingesta de `anclas`.
    $hayAncla     = $d->query("SHOW TABLES LIKE 'ancla'")->num_rows > 0;
    $nAnclaSalud  = $hayAncla ? (int)$d->query("SELECT COUNT(*) FROM ancla WHERE tipo = 'salud'")->fetch_row()[0] : 0;
    // El recuento es por fuente, no por tipo: `educacion` mezcla OSM y
    // MINEDU, y cada fuente debe declarar exactamente sus propias filas.
    $nAnclaOsm    = $hayAncla ? (int)$d->query(
        "SELECT COUNT(*) FROM ancla a JOIN fuente f ON f.id = a.fuente_id WHERE f.clave = 'osm-anclas'"
    )->fetch_row()[0] : 0;
    $nAnclaMin    = $hayAncla ? (int)$d->query(
        "SELECT COUNT(*) FROM ancla a JOIN fuente f ON f.id = a.fuente_id WHERE f.clave = 'minedu-padron'"
    )->fetch_row()[0] : 0;
    $hayMineduLocal = $d->query("SHOW TABLES LIKE 'minedu_local'")->num_rows > 0;
    $nMineduLocal   = $hayMineduLocal ? (int)$d->query('SELECT COUNT(*) FROM minedu_local')->fetch_row()[0] : 0;
    $nAnclaBd     = $nAnclaSalud + $nAnclaOsm + $nAnclaMin;
    $stAncla      = $nAnclaSalud > 0 ? 'ok' : 'pendiente';
    $fecAncla     = $nAnclaSalud > 0 ? ($fecha($d, 'anclas') ?? date('Y-m-d')) : null;

    return [
        [
            'clave' => 'estratos-inei-2020',
            'nombre' => 'Estratos socioeconomicos INEI 2020 (manzanas de Lima Metropolitana)',
            'organizacion' => 'INEI / GEOGPSPERU',
            'licencia' => 'Uso libre citando INEI',
            'referencia' => '2020-12',
            'fichero' => 'stratos/*.json (' . count(listar_stratos()) . ' ficheros)',
            'tamano' => $bytesEstratos,
            'filas' => $nEstratos,
            'estado' => 'ok',
            'fecha' => $fecha($d, 'manzanas'),
            'notas' => 'Origen de manzana.geom, manzana.estrato (1..5) y n_hogar/n_pob. Validado '
                     . 'contra el CPV 2017: gradientes monotonos de E1 a E5 (Pearson 0,389).',
        ],
        [
            'clave' => 'censo-cpv-2017',
            'nombre' => 'Censo de Población y Vivienda 2017 · manzanas referenciales',
            'organizacion' => 'INEI / CENEPRED / GEOGPSPERU',
            'licencia' => 'Uso libre citando INEI',
            'referencia' => '2017-10',
            'fichero' => 'censo/' . basename($fCenso),
            'tamano' => is_file($fCenso) ? (int)filesize($fCenso) : null,
            'filas' => $nCenso,
            'estado' => $stCenso,
            'fecha' => $fecCenso,
            'notas' => 'Cruzado con manzana por igualdad EXACTA de idmanzana (15 caracteres); '
                     . 'el cruce por prefijo de 14 colisiona 5.394 grupos y no se usa. '
                     . '4 campos constantes (fuente, obs, descargar, contacto) no se duplican aqui.',
        ],
        [
            'clave' => 'diccionario-cpv-2017',
            'nombre' => 'Diccionario de datos del CPV 2017 (hoja 2017_CODIFICACION)',
            'organizacion' => 'INEI / CENEPRED',
            'licencia' => 'Uso libre citando INEI',
            'referencia' => '2017-10',
            'fichero' => 'censo/' . basename($fDicXls),
            'tamano' => is_file($fDicXls) ? (int)filesize($fDicXls) : null,
            'filas' => is_file($fDicXls) ? contar_filas_xlsx($fDicXls) : null,
            'estado' => $stDic,
            'fecha' => $stDic === 'ok' ? $fecCenso : null,
            'notas' => 'SIGNIFICADO/CAMPO/valor de los campos del censo; ya trasladado a la tabla '
                     . 'diccionario con tabla = manzana_censo.',
        ],
        [
            'clave' => 'lima-distritos',
            'nombre' => 'Limite distrital de Lima Metropolitana (43 distritos)',
            'organizacion' => 'Curaduria propia del proyecto',
            'licencia' => 'Datos propios del proyecto',
            'referencia' => '2026-09',
            'fichero' => 'data/lima.geojson',
            'tamano' => is_file(LIMA_GJ) ? (int)filesize(LIMA_GJ) : null,
            'filas' => is_file(LIMA_GJ) ? contar_features(LIMA_GJ) : null,
            'estado' => 'ok',
            'fecha' => $fecha($d, 'distritos'),
            'notas' => 'Origen de distrito.geom, area_km2 y centroide; base de los calculos punto-en-poligono.',
        ],
        [
            'clave' => 'inei-distrital-2023',
            'nombre' => 'Marco de distritos INEI 2023 (departamento y provincia)',
            'organizacion' => 'INEI / GEOGPSPERU',
            'licencia' => 'Uso libre citando INEI',
            'referencia' => '2023',
            'fichero' => INEI,
            'tamano' => is_file(INEI) ? (int)filesize(INEI) : null,
            'filas' => is_file(INEI) ? contar_features(INEI) : null,
            'estado' => 'ok',
            'fecha' => $fecha($d, 'distritos'),
            'notas' => 'Origen de distrito.departamento y distrito.provincia.',
        ],
        [
            'clave' => 'vias-lima',
            'nombre' => 'Sistema Vial Metropolitano de Lima (avenidas y tramos)',
            'organizacion' => 'Municipalidad de Lima / FeatureServer ArcGIS',
            'licencia' => 'Uso publico de la capa vial del IMP',
            'referencia' => '2026-09',
            'fichero' => VIAS_GJ,
            'tamano' => is_file(VIAS_GJ) ? (int)filesize(VIAS_GJ) : null,
            'filas' => is_file(VIAS_GJ) ? contar_features(VIAS_GJ) : null,
            'estado' => 'ok',
            'fecha' => $fecha($d, 'vias'),
            'notas' => 'Copia local del GeoJSON descargado por el proyecto Geografia desde el '
                     . 'FeatureServer publico de ArcGIS (Sistema_Vial_Metropolitano_A78).',
        ],
        [
            'clave' => 'geobusiness-demo',
            'nombre' => 'Base de datos de demostracion geobusiness (giros, zonas, precios, locales)',
            'organizacion' => 'Proyecto geobusiness (local)',
            'licencia' => 'Datos propios de demostracion',
            'referencia' => '2026-09',
            'fichero' => 'BD ' . BD_ORIGEN,
            'tamano' => null,
            'filas' => $nDemo,
            'estado' => 'ok',
            'fecha' => $fecha($d, 'negocio'),
            'notas' => 'Copia de giro_config, giro, zona, zona_estrato, servicio, precio, '
                     . 'alquiler_distrito, empresa y geo_cache. Incluye distrito.poblacion, '
                     . 'ing_prom y nse, que son demo, no dato oficial.',
        ],
        [
            'clave' => 'osm-overpass',
            'nombre' => 'Puntos de interes de OpenStreetMap (consulta Overpass por rubro)',
            'organizacion' => 'OpenStreetMap / Overpass API',
            'licencia' => 'ODbL (OpenStreetMap)',
            'referencia' => '2026-09',
            'fichero' => null,
            'tamano' => null,
            'filas' => $nOsm,
            'estado' => 'ok',
            'fecha' => $fecha($d, 'osm'),
            'notas' => 'Locales con fuente=overpass en empresa; los heredados de la BD demo se '
                     . 'contaron tambien en geobusiness-demo.',
        ],
        [
            'clave' => 'renipress-susalud',
            'nombre' => 'Registro Nacional de Entidades Prestadoras de Servicios de Salud - RENIPRESS',
            'organizacion' => 'SUSALUD / MINSA',
            'licencia' => 'ODC-By',
            'referencia' => '2026-09',
            'fichero' => 'anclas/' . basename(RENIPRESS_CSV),
            'tamano' => is_file(RENIPRESS_CSV) ? (int)filesize(RENIPRESS_CSV) : null,
            'filas' => $nAnclaSalud > 0 ? $nAnclaSalud : null,
            'estado' => $stAncla,
            'fecha' => $fecAncla,
            'notas' => 'IPRESS con coordenadas (NORTE/ESTE como lat/lng WGS84). Solo filas ACTIVO '
                     . 'dentro de Lima Metropolitana y el bbox del mapa; filas = filas de la tabla '
                     . 'ancla con tipo=salud. Licencia Open Data Commons Attribution.',
        ],
        [
            'clave' => 'osm-anclas',
            'nombre' => 'Anclas de proximidad de OpenStreetMap (consulta Overpass)',
            'organizacion' => 'Comunidad OpenStreetMap / Overpass API',
            'licencia' => 'ODbL',
            'referencia' => date('Y-m-d'),
            'fichero' => null,
            'tamano' => null,
            'filas' => $nAnclaOsm > 0 ? $nAnclaOsm : null,
            'estado' => $nAnclaOsm > 0 ? 'ok' : 'pendiente',
            'fecha' => $nAnclaOsm > 0 ? ($fecha($d, 'anclas') ?? date('Y-m-d')) : null,
            'notas' => '6 tipos OSM: educacion, transporte, servicios (farmacias, mercados, '
                     . 'parques, jardines, plazas, bomberos, comisarias, bibliotecas, correos, '
                     . 'municipalidades, templos), ocio, deporte y turismo. '
                     . 'filas = filas de la tabla ancla con fuente osm-anclas.',
        ],
        [
            'clave' => 'minedu-padron',
            'nombre' => 'Padrón de Instituciones Educativas del Estado (PADRON IIEE - ESCALE)',
            'organizacion' => 'MINEDU / ESCALE',
            'licencia' => 'Uso libre citando MINEDU (Ley 27806)',
            'referencia' => date('Y-m-d'),
            'fichero' => 'anclas/.cache-minedu-padron.json',
            'tamano' => is_file(ANCLAS_DIR . '/.cache-minedu-padron.json')
                ? (int)filesize(ANCLAS_DIR . '/.cache-minedu-padron.json') : null,
            'filas' => $nAnclaMin > 0 ? $nAnclaMin : null,
            'estado' => $nAnclaMin > 0 ? 'ok' : 'pendiente',
            'fecha' => $nAnclaMin > 0 ? ($fecha($d, 'anclas') ?? date('Y-m-d')) : null,
            'notas' => 'Locales educativos ACTIVOS de los 43 distritos (API XML de '
                     . 'escale.minedu.gob.pe, agrupados por codlocal) que no estaban a más de '
                     . MINEDU_COBERTURA_M . ' m de una ancla de educacion ya mapeada por OSM. '
                     . 'filas = filas de la tabla ancla con fuente minedu-padron.',
        ],
        [
            'clave' => 'minedu-escala',
            'nombre' => 'Padrón IIEE ESCALE — estadísticas por local (alumnos y docentes)',
            'organizacion' => 'MINEDU / ESCALE',
            'licencia' => 'Uso libre citando MINEDU (Ley 27806)',
            'referencia' => date('Y-m-d'),
            'fichero' => 'anclas/.cache-minedu-padron.json',
            'tamano' => is_file(ANCLAS_DIR . '/.cache-minedu-padron.json')
                ? (int)filesize(ANCLAS_DIR . '/.cache-minedu-padron.json') : null,
            'filas' => $nMineduLocal > 0 ? $nMineduLocal : null,
            'estado' => $nMineduLocal > 0 ? 'ok' : 'pendiente',
            'fecha' => $nMineduLocal > 0 ? ($fecha($d, 'anclas') ?? date('Y-m-d')) : null,
            'notas' => 'Padrón completo de locales ACTIVOS con coordenadas (una fila por codlocal). '
                      . 'Aporta estadistica/talumno, tdocente, tseccion e imputado para medir la '
                      . 'poblacion cautiva alrededor de cada manzana. filas = filas de minedu_local.',
        ],
        [
            'clave' => 'alquiler-urbania',
            'nombre' => 'Alquiler de locales comerciales por distrito',
            'organizacion' => 'Urbania.pe',
            'licencia' => 'Uso informativo (dato de demostracion)',
            'referencia' => '2025-11',
            'fichero' => null,
            'tamano' => null,
            'filas' => $nUrbania,
            'estado' => 'ok',
            'fecha' => $fecha($d, 'negocio'),
            'notas' => 'Serie de renta_100m2 y soles_m2. Cobertura parcial: ' . $nUrbania
                     . ' de 43 distritos.',
        ],
        [
            'clave' => 'ogit-zonificacion-2026',
            'nombre' => 'Zonificacion urbana vigente de Lima Metropolitana (uso de suelo / permisos)',
            'organizacion' => 'OGIT / Municipalidad de Lima Metropolitana',
            'licencia' => 'Uso publico citando la fuente (OGIT)',
            'referencia' => '2026-02',
            'fichero' => 'uso/*.json (' . count((array) glob(USO_DIR . '/pagina_*.json')) . ' ficheros)',
            'tamano' => $bytesUso > 0 ? $bytesUso : null,
            'filas' => $nUso > 0 ? $nUso : null,
            'estado' => $nUso > 0 ? 'ok' : 'pendiente',
            'fecha' => $nUso > 0 ? ($fecha($d, 'uso') ?? date('Y-m-d')) : null,
            // fuente.notas es varchar(255): medir antes de escribir.
            'notas' => 'Capa de permisos: ' . ($nUso > 0 ? number_format($nUso, 0, ',', '.') : 'sin ingerir')
                     . ' poligonos de zonificacion vigente (OGIT, 03-2026); ' . $nUsoZ . ' clases -> 8 usos '
                     . 'en uso_zona; ' . $nMzUso . '/' . $nMzInd . ' manzanas con zona.',
        ],
    ];
}

/**
 * F1 · Catalogo de fuentes + diccionario de columnas.
 *
 * Idempotente (UPSERT por clave) y estricto: si el esquema tiene una columna
 * sin descripcion, o si el catalogo apunta a una columna que no existe, el paso
 * falla en lugar de dejar el diccionario a medias. El tipo no se declara a
 * mano: se lee de information_schema para que nunca se desincronice.
 *
 *   php tools/importar.php catalogo
 */
function paso_catalogo(): void
{
    $d = db();
    usar_bd($d);

    // ---------------------------------------------------------- fuentes
    $fuentes = catalogo_fuentes($d);
    $st = $d->prepare(
        'INSERT INTO fuente (clave, nombre, organizacion, licencia, referencia, fichero,
                             tamano_bytes, filas, estado, fecha_ingesta, notas)
         VALUES (?,?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE nombre=VALUES(nombre), organizacion=VALUES(organizacion),
           licencia=VALUES(licencia), referencia=VALUES(referencia), fichero=VALUES(fichero),
           tamano_bytes=VALUES(tamano_bytes), filas=VALUES(filas), estado=VALUES(estado),
           fecha_ingesta=VALUES(fecha_ingesta), notas=VALUES(notas)'
    );
    $porEstado = [];
    foreach ($fuentes as $f) {
        $tam = $f['tamano'];
        $fil = $f['filas'];
        $fec = $f['fecha'];
        $st->bind_param(
            'ssssssiisss',
            $f['clave'], $f['nombre'], $f['organizacion'], $f['licencia'], $f['referencia'],
            $f['fichero'], $tam, $fil, $f['estado'], $fec, $f['notas']
        );
        $st->execute();
        $porEstado[$f['estado']] = ($porEstado[$f['estado']] ?? 0) + 1;
    }
    $st->close();

    $ids = [];
    $r = $d->query('SELECT id, clave FROM fuente');
    while ($row = $r->fetch_row()) {
        $ids[$row[1]] = (int)$row[0];
    }
    ok_ln('fuentes catalogadas: ' . count($fuentes) . ' (' . implode(', ', array_map(
        static fn($k, $v) => "$v $k", array_keys($porEstado), $porEstado
    )) . ')');

    // ------------------------------------------------------ diccionario
    $defs = catalogo_diccionario();
    $cols = columnas_modelo($d);

    $faltan    = [];
    $fantasmas = [];
    foreach ($defs as $k => $_) {
        [$t, $c] = explode('.', $k, 2);
        if (!isset($cols[$t][$c])) {
            $fantasmas[] = $k;
        }
    }

    $ins = $d->prepare(
        'INSERT INTO diccionario (tabla, columna, tipo, descripcion, unidad, categoria, fuente_id, visible_ui)
         VALUES (?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE tipo=VALUES(tipo), descripcion=VALUES(descripcion),
           unidad=VALUES(unidad), categoria=VALUES(categoria), fuente_id=VALUES(fuente_id),
           visible_ui=VALUES(visible_ui)'
    );
    $nDic = 0;
    foreach ($cols as $tabla => $cs) {
        foreach ($cs as $col => $tipoMysql) {
            $k = "$tabla.$col";
            if (!isset($defs[$k])) {
                $faltan[] = $k;
                continue;
            }
            $d0    = $defs[$k];
            $desc  = $d0[0];
            $unid  = $d0[1];
            $cat   = $d0[2];
            $fcla  = $d0[3];
            $vis   = $d0[4] ?? 1;
            $fid   = $fcla === null ? null : ($ids[$fcla] ?? null);
            $tipo  = tipo_logico($tipoMysql);
            $ins->bind_param('ssssssii', $tabla, $col, $tipo, $desc, $unid, $cat, $fid, $vis);
            $ins->execute();
            $nDic++;
        }
    }
    $ins->close();

    if ($fantasmas !== []) {
        fallo('el catalogo documenta columnas que no existen: ' . implode(', ', array_slice($fantasmas, 0, 10))
            . (count($fantasmas) > 10 ? ' …' : ''));
    }
    if ($faltan !== []) {
        fallo('columnas del modelo sin descripcion en el diccionario: '
            . implode(', ', array_slice($faltan, 0, 10)) . (count($faltan) > 10 ? ' …' : ''));
    }

    $nTablas = count($cols);
    ok_ln("diccionario: $nDic columnas documentadas en $nTablas tablas");

    // huérfanas: filas de diccionario de tablas fuera del modelo
    $q = implode(',', array_map(static fn($t) => "'" . $t . "'", TABLAS_MODELO));
    $orfanas = (int)$d->query(
        "SELECT COUNT(*) FROM diccionario WHERE tabla NOT IN ($q)"
    )->fetch_row()[0];
    if ($orfanas > 0) {
        fallo("$orfanas filas de diccionario apuntan a tablas que no estan en el modelo");
    }

    $detalle = json_encode([
        'fuentes' => count($fuentes),
        'columnas' => $nDic,
        'tablas' => $nTablas,
        'pendientes' => array_values(array_map(
            static fn($f) => $f['clave'],
            array_filter($fuentes, static fn($f) => $f['estado'] !== 'ok')
        )),
    ], JSON_UNESCAPED_UNICODE);
    log_import($d, 'catalogo', 'fuente+diccionario', null, count($fuentes), $nDic, 0, $detalle, true);
}

/**
 * Descripciones de las 185 columnas del modelo (126 + 59 de manzana_censo):
 *   'tabla.columna' => [descripcion, unidad, categoria, fuente_clave, visible_ui]
 * `fuente_clave` enlaza con fuente.clave; null = dato calculado por nosotros.
 */
function catalogo_diccionario(): array
{
    return [
        // ------------------------------------------------------------ ancla
        'ancla.id' => ['Clave interna de la ancla', null, 'sistema', null, 0],
        'ancla.tipo' => ['Tipo de ancla: salud, educacion o transporte', null, 'negocio', 'renipress-susalud', 1],
        'ancla.subtipo' => ['Subtipo de la fuente (p.ej. TIPO_ESTABLECIMIENTO)', null, 'negocio', 'renipress-susalud', 1],
        'ancla.codigo' => ['Clave de la fuente (COD_IPRESS)', null, 'sistema', 'renipress-susalud', 1],
        'ancla.nombre' => ['Nombre del establecimiento', null, 'negocio', 'renipress-susalud', 1],
        'ancla.ubigeo' => ['Ubigeo declarado por la fuente', null, 'geografia', 'renipress-susalud', 1],
        'ancla.categoria' => ['Categoria de la fuente (I-1, I-2, ...)', null, 'negocio', 'renipress-susalud', 1],
        'ancla.estado' => ['Estado en la fuente (ACTIVO/BAJA...)', null, 'sistema', 'renipress-susalud', 1],
        'ancla.fuente_id' => ['Dataset origen (FK a fuente)', null, 'sistema', null, 1],
        'ancla.geom' => ['Punto georreferenciado (WGS84)', null, 'geografia', null, 0],

        // -------------------------------------------------------- minedu_local
        'minedu_local.codlocal' => ['Codigo de local del padron ESCALE (unico por edificio)', null, 'sistema', 'minedu-escala', 1],
        'minedu_local.ubigeo' => ['Distrito declarado por el padron', null, 'geografia', 'minedu-escala', 1],
        'minedu_local.nombre' => ['Nombre del local educativo', null, 'negocio', 'minedu-escala', 1],
        'minedu_local.direccion' => ['Direccion declarada por ESCALE', null, 'geografia', 'minedu-escala', 1],
        'minedu_local.area' => ['Area del local (Urbana/Rural)', null, 'geografia', 'minedu-escala', 1],
        'minedu_local.niveles' => ['Niveles modalidad del local (Inicial/Primaria/Secundaria)', null, 'negocio', 'minedu-escala', 1],
        'minedu_local.instituciones' => ['Instituciones que comparten el local', 'instituciones', 'negocio', 'minedu-escala', 1],
        'minedu_local.alumnos' => ['Matricula total del local (estadistica/talumno, sumada por codlocal)', 'alumnos', 'demografia', 'minedu-escala', 1],
        'minedu_local.docentes' => ['Docentes del local (estadistica/tdocente)', 'docentes', 'demografia', 'minedu-escala', 1],
        'minedu_local.secciones' => ['Secciones del local (estadistica/tseccion)', 'secciones', 'demografia', 'minedu-escala', 1],
        'minedu_local.imputado' => ['Codigo ESCALE de imputacion del dato estadistico (2 cuando hay matricula; 0/NULL sin estadistica)', null, 'sistema', 'minedu-escala', 0],
        'minedu_local.fuente_id' => ['Dataset origen (FK a fuente)', null, 'sistema', null, 1],
        'minedu_local.geom' => ['Punto del local (nlatIE/nlongIE, WGS84)', null, 'geografia', null, 0],

        // ---------------------------------------------------- alquiler_distrito
        'alquiler_distrito.ubigeo' => ['Codigo del distrito (6 digitos)', null, 'geografia', 'alquiler-urbania', 1],
        'alquiler_distrito.renta_100m2' => ['Alquiler mensual de un local de 100 m2', 'soles/mes', 'socioecon', 'alquiler-urbania', 1],
        'alquiler_distrito.soles_m2' => ['Alquiler por metro cuadrado y mes', 'soles/m2/mes', 'socioecon', 'alquiler-urbania', 1],
        'alquiler_distrito.fuente' => ['Portal del que sale el dato (urbania)', null, 'sistema', 'alquiler-urbania', 0],
        'alquiler_distrito.periodo' => ['Periodo del dato en formato AAAA-MM', null, 'sistema', 'alquiler-urbania', 1],

        // ------------------------------------------------------- diccionario
        'diccionario.id' => ['Clave interna de la fila', null, 'sistema', null, 0],
        'diccionario.tabla' => ['Tabla del modelo a la que pertenece la columna', null, 'sistema', null, 1],
        'diccionario.columna' => ['Nombre de la columna documentada', null, 'sistema', null, 1],
        'diccionario.tipo' => ['Tipo logico derivado del esquema real (entero, texto, geometria...)', null, 'sistema', null, 1],
        'diccionario.descripcion' => ['Que significa la columna, en castellano', null, 'sistema', null, 1],
        'diccionario.unidad' => ['Unidad de medida cuando aplica (soles, personas, m2...)', null, 'sistema', null, 1],
        'diccionario.categoria' => ['Agrupacion para la interfaz: demografia, socioecon, geografia, negocio o sistema', null, 'sistema', null, 1],
        'diccionario.fuente_id' => ['Dataset del que sale la columna (FK a fuente)', null, 'sistema', null, 1],
        'diccionario.visible_ui' => ['0 = columna interna, no se muestra en la interfaz', null, 'sistema', null, 0],

        // ---------------------------------------------------------- distrito
        'distrito.ubigeo' => ['Codigo INEI del distrito (6 digitos)', null, 'geografia', 'lima-distritos', 1],
        'distrito.nombre' => ['Nombre del distrito', null, 'geografia', 'lima-distritos', 1],
        'distrito.departamento' => ['Departamento (marco distrital INEI 2023)', null, 'geografia', 'inei-distrital-2023', 1],
        'distrito.provincia' => ['Provincia (marco distrital INEI 2023)', null, 'geografia', 'inei-distrital-2023', 1],
        'distrito.centroide_lng' => ['Longitud del centroide del distrito', 'grados', 'geografia', 'lima-distritos', 1],
        'distrito.centroide_lat' => ['Latitud del centroide del distrito', 'grados', 'geografia', 'lima-distritos', 1],
        'distrito.area_km2' => ['Superficie del distrito', 'km2', 'geografia', 'lima-distritos', 1],
        'distrito.poblacion' => ['Poblacion del distrito (dato de demostracion, no oficial)', 'personas', 'demografia', 'geobusiness-demo', 1],
        'distrito.ing_prom' => ['Ingreso promedio mensual declarado (demo, no oficial)', 'soles/mes', 'socioecon', 'geobusiness-demo', 1],
        'distrito.nse' => ['Nivel socioeconomico distrital A..E (demo, no oficial)', null, 'socioecon', 'geobusiness-demo', 1],
        'distrito.geom' => ['Poligono del distrito (WGS84)', null, 'geografia', 'lima-distritos', 0],

        // ---------------------------------------------------------- empresa
        'empresa.id' => ['Clave interna del local', null, 'sistema', null, 0],
        'empresa.giro_id' => ['GIRO del local (FK a giro)', null, 'negocio', 'geobusiness-demo', 1],
        'empresa.nombre' => ['Nombre comercial del local', null, 'negocio', 'geobusiness-demo', 1],
        'empresa.ubigeo' => ['Distrito declarado por la fuente (6 digitos)', null, 'geografia', 'geobusiness-demo', 1],
        'empresa.zona_id' => ['Zona o via de referencia (FK a zona)', null, 'negocio', 'geobusiness-demo', 1],
        'empresa.direccion' => ['Direccion declarada', null, 'negocio', 'geobusiness-demo', 1],
        'empresa.lat' => ['Latitud del punto (WGS84)', 'grados', 'geografia', 'geobusiness-demo', 1],
        'empresa.lng' => ['Longitud del punto (WGS84)', 'grados', 'geografia', 'geobusiness-demo', 1],
        'empresa.rating' => ['Valoracion media del local (0..5)', 'estrellas', 'negocio', 'geobusiness-demo', 1],
        'empresa.activa' => ['1 = el local se muestra en el mapa', null, 'sistema', 'geobusiness-demo', 0],
        'empresa.fuente' => ['Origen del registro: curaduria, scrape, usuario, web, redes u overpass', null, 'sistema', null, 0],
        'empresa.geom' => ['Punto del local (NULL si no tiene coordenada)', null, 'geografia', 'geobusiness-demo', 0],
        'empresa.ubigeo_geom' => ['Distrito en el que cae realmente el punto (calculado)', null, 'geografia', null, 1],
        'empresa.precision_coord' => ['exacta, zona o distrito: como de fino es el geocodigo', null, 'geografia', 'geobusiness-demo', 1],
        'empresa.en_limite' => ['1 si el local esta a 25 m o menos del borde de su distrito', null, 'geografia', null, 0],
        'empresa.dist_borde_m' => ['Distancia al borde del distrito declarado', 'metros', 'geografia', null, 1],
        'empresa.osm_id' => ['Identificador del elemento en OpenStreetMap', null, 'negocio', 'osm-overpass', 1],

        // ----------------------------------------------------------- fuente
        'fuente.id' => ['Clave interna del dataset', null, 'sistema', null, 0],
        'fuente.clave' => ['Clave tecnica unica del dataset', null, 'sistema', null, 1],
        'fuente.nombre' => ['Nombre completo del dataset', null, 'sistema', null, 1],
        'fuente.organizacion' => ['Organismo u origen del dataset', null, 'sistema', null, 1],
        'fuente.licencia' => ['Licencia o condiciones de uso', null, 'sistema', null, 1],
        'fuente.referencia' => ['Periodo al que se refieren los datos (2017, 2020-12...)', null, 'sistema', null, 1],
        'fuente.fichero' => ['Ruta del fichero fuente (relativa al proyecto si vive en el)', null, 'sistema', null, 0],
        'fuente.tamano_bytes' => ['Tamano en disco del fichero fuente', 'bytes', 'sistema', null, 0],
        'fuente.filas' => ['Features o filas que trae el dataset', null, 'sistema', null, 1],
        'fuente.estado' => ['pendiente, en_ingesta, ok o descartado', null, 'sistema', null, 1],
        'fuente.fecha_ingesta' => ['Fecha de la ultima ingesta en la BD', 'fecha', 'sistema', null, 1],
        'fuente.notas' => ['Observaciones del dataset (cobertura, avisos)', null, 'sistema', null, 1],

        // -------------------------------------------------------- geo_cache
        'geo_cache.id' => ['Clave interna de la cache', null, 'sistema', null, 0],
        'geo_cache.q' => ['Consulta geocodificada tal y como se envio', null, 'geografia', null, 0],
        'geo_cache.lat' => ['Latitud devuelta por el geocodigo', 'grados', 'geografia', null, 1],
        'geo_cache.lng' => ['Longitud devuelta por el geocodigo', 'grados', 'geografia', null, 1],
        'geo_cache.ts' => ['Momento en que se guardo la cache', 'fecha', 'geografia', null, 0],

        // ------------------------------------------------------------- giro
        'giro.id' => ['Clave interna del giro', null, 'sistema', null, 0],
        'giro.slug' => ['Clave corta del giro que usa la API (?giro=...)', null, 'negocio', 'geobusiness-demo', 1],
        'giro.nombre' => ['Nombre del giro', null, 'negocio', 'geobusiness-demo', 1],
        'giro.rubro' => ['Rubro del selector: gastronomia, salud, alimentos, cuidado, automotriz, financiero u otros', null, 'negocio', null, 1],

        // ------------------------------------------------------- giro_config
        'giro_config.giro_id' => ['GIRO al que se aplica la ficha (FK a giro)', null, 'negocio', 'geobusiness-demo', 1],
        'giro_config.servicio_ref' => ['Servicio de referencia con el que se calcula el ticket', null, 'negocio', 'geobusiness-demo', 1],
        'giro_config.area_local' => ['Superficie tipica del local del giro', 'm2', 'negocio', 'geobusiness-demo', 1],
        'giro_config.margen' => ['Margen bruto sobre el coste del servicio', '%', 'negocio', 'geobusiness-demo', 1],
        'giro_config.otros' => ['Costes adicionales asumidos', '%', 'negocio', 'geobusiness-demo', 1],
        'giro_config.radio_km' => ['Radio de mercado tipico del giro', 'km', 'negocio', 'geobusiness-demo', 1],
        'giro_config.ticket_def' => ['Ticket medio por defecto', 'soles', 'negocio', 'geobusiness-demo', 1],
        'giro_config.pob_pct' => ['Percentil de poblacion al que se aplica el ticket', '%', 'negocio', 'geobusiness-demo', 1],
        'giro_config.capacidad_mes' => ['Clientes que el local puede atender al mes', 'clientes/mes', 'negocio', 'geobusiness-demo', 1],
        'giro_config.rotacion' => ['Rotacion anual del inventario', 'veces/año', 'negocio', 'geobusiness-demo', 1],
        'giro_config.costo_fijo' => ['Coste fijo mensual del local', 'soles/mes', 'negocio', 'geobusiness-demo', 1],
        'giro_config.descripcion' => ['Descripcion del giro', null, 'negocio', 'geobusiness-demo', 1],

        // ---------------------------------------------------- importacion_log
        'importacion_log.id' => ['Clave interna de la traza', null, 'sistema', null, 0],
        'importacion_log.paso' => ['Paso del importador que dejo esta traza', null, 'sistema', null, 0],
        'importacion_log.archivo' => ['Fichero o tabla de origen procesada', null, 'sistema', null, 0],
        'importacion_log.ubigeo' => ['Distrito relacionado, si aplica', null, 'sistema', null, 0],
        'importacion_log.leidos' => ['Filas leidas de la fuente', null, 'sistema', null, 0],
        'importacion_log.insertados' => ['Filas escritas en la BD', null, 'sistema', null, 0],
        'importacion_log.descartados' => ['Filas descartadas por geometria invalida', null, 'sistema', null, 0],
        'importacion_log.detalle' => ['Detalle en JSON o texto del resultado', null, 'sistema', null, 0],
        'importacion_log.ok' => ['1 = el paso termino sin fallos', null, 'sistema', null, 0],
        'importacion_log.creado' => ['Momento en que se registro la traza', 'fecha', 'sistema', null, 0],

        // ---------------------------------------------------------- manzana
        'manzana.id' => ['Clave interna de la fila', null, 'sistema', null, 0],
        'manzana.idmanzana' => ['Codigo INEI de la manzana (15 digitos: ubigeo+centro poblado+zona+manzana)', null, 'geografia', 'estratos-inei-2020', 1],
        'manzana.secuencia' => ['1 = manzana principal; >1 = duplicado declarado en la fuente', null, 'sistema', 'estratos-inei-2020', 0],
        'manzana.ubigeo' => ['Distrito declarado por la fuente (6 digitos)', null, 'geografia', 'estratos-inei-2020', 1],
        'manzana.ubigeo_geom' => ['Distrito en el que cae realmente el centroide (calculado)', null, 'geografia', null, 1],
        'manzana.pip' => ['1 dentro · 2 borde · 3 otro distrito · 4 fuera de Lima', null, 'geografia', null, 1],
        'manzana.distrito' => ['Nombre del distrito declarado por la fuente', null, 'geografia', 'estratos-inei-2020', 1],
        'manzana.estrato' => ['Estrato socioeconomico INEI 1..5 (1 = menor nivel socioeconomico)', null, 'socioecon', 'estratos-inei-2020', 1],
        'manzana.n_hogar' => ['Hogares de la manzana', 'hogares', 'demografia', 'estratos-inei-2020', 1],
        'manzana.n_pob' => ['Poblacion de la manzana', 'personas', 'demografia', 'estratos-inei-2020', 1],
        'manzana.archivo' => ['Fichero de stratos/ del que vino esta manzana', null, 'sistema', 'estratos-inei-2020', 0],
        'manzana.geom' => ['Poligono de la manzana (WGS84)', null, 'geografia', 'estratos-inei-2020', 0],

        // ------------------------------------------------------------ precio
        'precio.id' => ['Clave interna del precio', null, 'sistema', null, 0],
        'precio.empresa_id' => ['Local al que pertenece el precio (FK a empresa)', null, 'negocio', 'geobusiness-demo', 1],
        'precio.servicio_id' => ['Servicio valorado (FK a servicio)', null, 'negocio', 'geobusiness-demo', 1],
        'precio.monto' => ['Precio observado', 'soles', 'negocio', 'geobusiness-demo', 1],
        'precio.fecha' => ['Fecha de la observacion', 'fecha', 'negocio', 'geobusiness-demo', 1],
        'precio.confianza' => ['Confianza de la observacion (0..100)', '%', 'negocio', 'geobusiness-demo', 1],

        // --------------------------------------------------------- servicio
        'servicio.id' => ['Clave interna del servicio', null, 'sistema', null, 0],
        'servicio.giro_id' => ['GIRO que ofrece el servicio (FK a giro)', null, 'negocio', 'geobusiness-demo', 1],
        'servicio.nombre' => ['Nombre del servicio prestado', null, 'negocio', 'geobusiness-demo', 1],

        // ---------------------------------------------------------- uso_suelo
        'uso_suelo.id' => ['Clave interna del poligono de zonificacion', null, 'sistema', null, 0],
        'uso_suelo.objeto_id' => ['OBJECTID del poligono en el FeatureServer de origen', null, 'sistema', 'ogit-zonificacion-2026', 0],
        'uso_suelo.codigo' => ['Codigo corto de la zona (CZ, CV, RDM, VT, I2...) segun la etiqueta de la fuente', null, 'geografia', 'ogit-zonificacion-2026', 1],
        'uso_suelo.clase' => ['Clase de zonificacion oficial de la fuente (sclas_zoni)', null, 'geografia', 'ogit-zonificacion-2026', 1],
        'uso_suelo.etiqueta' => ['Etiqueta completa de la zona (codigo + nombre)', null, 'geografia', 'ogit-zonificacion-2026', 1],
        'uso_suelo.geom' => ['Poligono de la zona de uso de suelo (WGS84)', null, 'geografia', 'ogit-zonificacion-2026', 0],

        // ----------------------------------------------------------- uso_zona
        'uso_zona.zona' => ['Clase de zonificacion de origen (FK logica a uso_suelo.clase)', null, 'geografia', 'ogit-zonificacion-2026', 1],
        'uso_zona.uso' => ['Uso general: residencial, comercial, industrial, equipamiento, recreacion, agricola, proteccion o especial', null, 'geografia', 'ogit-zonificacion-2026', 1],
        'uso_zona.comercio' => ['0 = incompatible (agro, industria, equipamiento, reserva) · 1 = permitido condicionado · 2 = permitido pleno', null, 'geografia', 'ogit-zonificacion-2026', 1],
        'uso_zona.regla' => ['Regla de la taxonomia propia que asigno uso y nivel de comercio a la clase', null, 'sistema', null, 0],

        // -------------------------------------------------------------- via
        'via.id' => ['Clave interna del tramo', null, 'sistema', null, 0],
        'via.oid' => ['Identificador del tramo en la fuente del Sistema Vial', null, 'sistema', 'vias-lima', 0],
        'via.nombre' => ['Nombre de la via (avenida, jiron...)', null, 'geografia', 'vias-lima', 1],
        'via.clasif' => ['Clasificacion de la via en la fuente', null, 'geografia', 'vias-lima', 1],
        'via.tipo' => ['Tipo de via', null, 'geografia', 'vias-lima', 1],
        'via.svm_oid' => ['Identificador del tramo en la edicion detallada del Sistema Vial', null, 'sistema', 'vias-lima', 0],
        'via.long_km' => ['Longitud del tramo vial', 'km', 'geografia', 'vias-lima', 1],
        'via.cod_secc' => ['Codigo de seccion/corredor vial (ej. A-35, C-163)', null, 'geografia', 'vias-lima', 1],
        'via.tramo_vial' => ['Nombre del tramo entre vias', null, 'geografia', 'vias-lima', 1],
        'via.dist_via' => ['Distritos que atraviesa el tramo', null, 'geografia', 'vias-lima', 1],
        'via.tipo_via' => ['Tipo detallado de via: avenida, calle, jiron, carretera...', null, 'geografia', 'vias-lima', 1],
        'via.geom' => ['Linea del tramo (WGS84)', null, 'geografia', 'vias-lima', 0],

        // -------------------------------------------------------------- zona
        'zona.id' => ['Clave interna de la zona', null, 'sistema', null, 0],
        'zona.ubigeo' => ['Distrito al que pertenece la zona (6 digitos)', null, 'geografia', 'geobusiness-demo', 1],
        'zona.nombre' => ['Nombre de la zona o de la via', null, 'negocio', 'geobusiness-demo', 1],
        'zona.etiqueta' => ['Tipo de zona: avenida, centro, zona...', null, 'negocio', 'geobusiness-demo', 1],
        'zona.lat' => ['Latitud de referencia', 'grados', 'geografia', 'geobusiness-demo', 1],
        'zona.lng' => ['Longitud de referencia', 'grados', 'geografia', 'geobusiness-demo', 1],
        'zona.via_id' => ['Via asociada (FK a via)', null, 'geografia', 'geobusiness-demo', 0],

        // ------------------------------------------------------- zona_estrato
        'zona_estrato.zona_id' => ['Zona (FK a zona)', null, 'negocio', 'geobusiness-demo', 1],
        'zona_estrato.giro_id' => ['GIRO (FK a giro)', null, 'negocio', 'geobusiness-demo', 1],
        'zona_estrato.estrato' => ['Franja comercial del giro en la zona (premium, medio, economico); NO es el estrato INEI 1..5', null, 'negocio', 'geobusiness-demo', 1],
        'zona_estrato.nivel' => ['Nivel 1..3 de la franja, 1 = la mas alta', null, 'negocio', 'geobusiness-demo', 1],
        'zona_estrato.prom_ref' => ['Precio de referencia de la franja', 'soles', 'negocio', 'geobusiness-demo', 1],
        'zona_estrato.n' => ['Numero de locales usados en el promedio', null, 'negocio', 'geobusiness-demo', 1],
        'zona_estrato.fecha' => ['Fecha en que se calculo el promedio', 'fecha', 'negocio', 'geobusiness-demo', 1],

        // ---------------------------------------------------- manzana_censo (F2)
        'manzana_censo.id' => ['Clave interna de la fila', null, 'sistema', null, 0],
        'manzana_censo.idmanzana' => ['Llave INEI del CPV 2017 (15 caracteres; puede terminar en letra)', null, 'geografia', 'censo-cpv-2017', 1],
        'manzana_censo.manzana_id' => ['Manzana a la que pertenece este censo (FK a manzana.id)', null, 'sistema', null, 1],
        'manzana_censo.departamen' => ['Departamento', null, 'geografia', 'censo-cpv-2017', 1],
        'manzana_censo.provincia' => ['Provincia', null, 'geografia', 'censo-cpv-2017', 1],
        'manzana_censo.distrito' => ['Distrito', null, 'geografia', 'censo-cpv-2017', 1],
        'manzana_censo.nomccpp' => ['Centro poblado', null, 'geografia', 'censo-cpv-2017', 1],
        'manzana_censo.num_viv_pa' => ['Número de viviendas particulares', 'viviendas', 'demografia', 'censo-cpv-2017', 1],
        'manzana_censo.c5_p2_1' => ['Población Hombre', 'personas', 'demografia', 'censo-cpv-2017', 1],
        'manzana_censo.c5_p2_2' => ['Población Mujer', 'personas', 'demografia', 'censo-cpv-2017', 1],
        'manzana_censo.pob_total' => ['Población Total', 'personas', 'demografia', 'censo-cpv-2017', 1],
        'manzana_censo.grupos_eda' => ['Población de 0 a 14 años', 'personas', 'demografia', 'censo-cpv-2017', 1],
        'manzana_censo.grupos_e_1' => ['Población de 15 a 29 años', 'personas', 'demografia', 'censo-cpv-2017', 1],
        'manzana_censo.grupos_e_2' => ['Población de 30 a 44 años', 'personas', 'demografia', 'censo-cpv-2017', 1],
        'manzana_censo.grupos_e_3' => ['Población de 45 a 64 años', 'personas', 'demografia', 'censo-cpv-2017', 1],
        'manzana_censo.grupos_e_4' => ['Población de 65 a más años', 'personas', 'demografia', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p1_1' => ['Casa independiente', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p1_2' => ['Departamento en edificio', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p1_3' => ['Vivienda en quinta', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p1_4' => ['Vivienda en casa de vecindad (Callejón, solar o corralón)', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p1_5' => ['Choza o cabaña', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p1_6' => ['Vivienda improvisada', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p1_7' => ['Local no destinado para habitación humana', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p1_8' => ['Otro tipo de vivienda', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p3_1' => ['Ladrillo o bloque de cemento', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p3_2' => ['Piedra o sillar con cal o cemento', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p3_3' => ['Adobe', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p3_4' => ['Tapia', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p3_5' => ['Quincha (caña con barro)', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p3_6' => ['Piedra con barro', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p3_7' => ['Madera (poma, tornillo, etc.)', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p3_8' => ['Triplay / calamina / estera', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p3_9' => ['Otro material', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p5_1' => ['Parquet o madera pulida', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p5_2' => ['Láminas asfálticas, vinílicos o similares', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p5_3' => ['Losetas, terrazos, cerámicos o similares', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p5_4' => ['Madera (poma, tornillo, etc.)', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p5_5' => ['Cemento', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p5_6' => ['Tierra', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p5_7' => ['Otro material', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p6_1' => ['Red pública dentro de la vivienda', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p6_2' => ['Red pública fuera de la vivienda, pero dentro de la edificación', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p6_3' => ['Pilón o pileta de uso público', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p6_4' => ['Camión-cisterna u otro similar', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p6_5' => ['Pozo (agua subterránea)', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p6_6' => ['Manantial o puquio', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p6_7' => ['Río, acequia, lago, laguna', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p6_8' => ['Otro tipo de abastecimiento de agua', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p10_1' => ['Red pública de desagüe dentro de la vivienda', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p10_2' => ['Red pública de desagüe fuera de la vivienda, pero dentro de la edificación', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p10_3' => ['Pozo séptico, tanque séptico o biodigestor', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p10_4' => ['Letrina (con tratamiento)', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p10_5' => ['Pozo ciego o negro', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p10_6' => ['Río, acequia, canal o similar', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p10_7' => ['Campo abierto o al aire libre', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p10_8' => ['Otro', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p11_1' => ['Si dispone de alumbrado electrico por red publica', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.c2_p11_2' => ['No dispone de alumbrado electrico por red publica', 'viviendas', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_censo.objectid_1' => ['Identificador de la entidad grafica en el shapefile de origen', null, 'sistema', 'censo-cpv-2017', 0],

        // ------------------------------------------ manzana_indicador (F3)
        'manzana_indicador.manzana_id' => ['Manzana a la que pertenece el indicador (FK a manzana.id)', null, 'sistema', null, 0],
        'manzana_indicador.idmanzana' => ['Llave INEI de la manzana (15 caracteres)', null, 'geografia', 'estratos-inei-2020', 1],
        'manzana_indicador.ubigeo' => ['Distrito de la manzana (6 digitos)', null, 'geografia', 'estratos-inei-2020', 1],
        'manzana_indicador.estrato' => ['Estrato socioeconomico INEI 1..5 (1 = menor)', null, 'socioecon', 'estratos-inei-2020', 1],
        'manzana_indicador.tiene_censo' => ['1 = la manzana tiene datos del CPV 2017; 0 = no (indicadores de poblacion en NULL)', null, 'sistema', null, 1],
        'manzana_indicador.area_km2' => ['Superficie de la manzana', 'km2', 'geografia', null, 1],
        'manzana_indicador.pob_total' => ['Poblacion total de la manzana (CPV 2017; NULL si no tiene censo)', 'personas', 'demografia', 'censo-cpv-2017', 1],
        'manzana_indicador.pob_densidad_km2' => ['Poblacion por km2 de la manzana', 'personas/km2', 'demografia', null, 1],
        'manzana_indicador.ratio_h_m' => ['Hombres por cada mujer (CPV 2017)', null, 'demografia', 'censo-cpv-2017', 1],
        'manzana_indicador.pct_0_14' => ['Porcentaje de poblacion de 0 a 14 anos', '%', 'demografia', 'censo-cpv-2017', 1],
        'manzana_indicador.pct_15_29' => ['Porcentaje de poblacion de 15 a 29 anos', '%', 'demografia', 'censo-cpv-2017', 1],
        'manzana_indicador.pct_30_44' => ['Porcentaje de poblacion de 30 a 44 anos', '%', 'demografia', 'censo-cpv-2017', 1],
        'manzana_indicador.pct_45_64' => ['Porcentaje de poblacion de 45 a 64 anos', '%', 'demografia', 'censo-cpv-2017', 1],
        'manzana_indicador.pct_65_mas' => ['Porcentaje de poblacion de 65 a mas anos', '%', 'demografia', 'censo-cpv-2017', 1],
        'manzana_indicador.viviendas' => ['Viviendas particulares de la manzana (CPV 2017)', 'viviendas', 'demografia', 'censo-cpv-2017', 1],
        'manzana_indicador.tam_hogar_prom' => ['Personas por vivienda en la manzana', 'personas/vivienda', 'demografia', 'censo-cpv-2017', 1],
        'manzana_indicador.pct_agua_red' => ['Porcentaje de viviendas con agua de red publica (dentro o fuera de la vivienda)', '%', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_indicador.pct_desague_red' => ['Porcentaje de viviendas con desague de red publica', '%', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_indicador.pct_electricidad' => ['Porcentaje de viviendas con alumbrado electrico por red publica', '%', 'socioecon', 'censo-cpv-2017', 1],
        'manzana_indicador.idx_calidad_vivienda' => ['Indice 0..100 de calidad de vivienda: 25% pared (ladrillo/cemento), 20% piso (parquet/laminas/losetas), 20% agua de red, 20% desague de red, 15% electricidad', null, 'socioecon', 'censo-cpv-2017', 1],
        'manzana_indicador.n_locales' => ['Locales (empresas) dentro de la manzana', 'locales', 'negocio', null, 1],
        'manzana_indicador.n_giros' => ['Giros distintos presentes en la manzana', 'giros', 'negocio', null, 1],
        'manzana_indicador.locales_por_1000hab' => ['Locales por cada 1000 habitantes (NULL si no hay censo)', 'locales/1000 personas', 'negocio', null, 1],
        'manzana_indicador.locales_por_km2' => ['Locales por km2 de la manzana', 'locales/km2', 'negocio', null, 1],
        'manzana_indicador.n_salud' => ['Anclas de salud ACTIVAS contenidas en la manzana (RENIPRESS)', 'puntos', 'negocio', 'renipress-susalud', 1],
        'manzana_indicador.n_educacion' => ['Anclas de educacion (escuelas, colegios, universidades, jardines de OpenStreetMap) contenidas en la manzana', 'puntos', 'negocio', 'osm-anclas', 1],
        'manzana_indicador.n_transporte' => ['Anclas de transporte (paraderos, estaciones, trenes y terminales de OpenStreetMap) contenidas en la manzana', 'puntos', 'negocio', 'osm-anclas', 1],
        'manzana_indicador.n_servicios' => ['Anclas de servicios publicos de proximidad (farmacias, mercados, parques, jardines, plazas, bomberos, comisarias, bibliotecas, correos, municipalidades y templos de OpenStreetMap) contenidas en la manzana', 'puntos', 'negocio', 'osm-anclas', 1],
        'manzana_indicador.n_ocio' => ['Anclas de ocio (cines, teatros, museos, boliches, casinos y centros comerciales de OpenStreetMap) contenidas en la manzana', 'puntos', 'negocio', 'osm-anclas', 1],
        'manzana_indicador.n_deporte' => ['Anclas de deporte (canchas, gimnasios, estadios y pistas de OpenStreetMap) contenidas en la manzana', 'puntos', 'negocio', 'osm-anclas', 1],
        'manzana_indicador.n_turismo' => ['Anclas de turismo (hoteles, hostales, atracciones y miradores de OpenStreetMap) contenidas en la manzana', 'puntos', 'negocio', 'osm-anclas', 1],
        'manzana_indicador.n_ancla_radio' => ['Anclas ACTIVAS (salud, educacion, transporte, servicios, ocio, deporte y turismo) a <=500 m del centroide (como minimo las contenidas en la manzana)', 'puntos', 'negocio', 'osm-anclas', 1],
        'manzana_indicador.accesibilidad' => ['Accesibilidad 0..100 por percentil de las anclas en radio de 500 m (n_ancla_radio)', '0..100', 'negocio', 'osm-anclas', 1],
        'manzana_indicador.n_educ_radio' => ['Locales educativos MINEDU activos a <=300 m del centroide (como minimo los contenidos)', 'locales', 'demografia', 'minedu-escala', 1],
        'manzana_indicador.alumnos_radio' => ['Matricula de los locales educativos a <=300 m (poblacion cautiva en horario escolar)', 'alumnos', 'demografia', 'minedu-escala', 1],
        'manzana_indicador.docentes_radio' => ['Docentes de los locales educativos a <=300 m', 'docentes', 'demografia', 'minedu-escala', 1],
        'manzana_indicador.demanda' => ['Demanda cautiva 0..100 por percentil de alumnos_radio (300 m)', '0..100', 'demografia', 'minedu-escala', 1],
        'manzana_indicador.uso' => ['Uso de suelo general del poligono de zonificacion que contiene el centroide (NULL = sin zona)', null, 'geografia', 'ogit-zonificacion-2026', 1],
        'manzana_indicador.uso_zona' => ['Clase de zonificacion oficial aplicada (sclas_zoni, p.ej. COMERCIO VECINAL)', null, 'geografia', 'ogit-zonificacion-2026', 1],
        'manzana_indicador.uso_comercio' => ['0 = incompatible · 1 = permitido condicionado · 2 = permitido pleno (NULL = sin zona)', null, 'geografia', 'ogit-zonificacion-2026', 1],
        'manzana_indicador.actualizado' => ['Momento en que se recalculo el indicador', 'fecha', 'sistema', null, 0],

        // ---------------------------------------------- manzana_score (F4)
        'manzana_score.manzana_id' => ['Manzana a la que pertenece el score (FK a manzana.id)', null, 'sistema', null, 0],
        'manzana_score.ubigeo' => ['Distrito de la manzana (6 digitos)', null, 'geografia', 'estratos-inei-2020', 1],
        'manzana_score.estrato' => ['Estrato socioeconomico INEI 1..5 (1 = menor)', null, 'socioecon', 'estratos-inei-2020', 1],
        'manzana_score.confianza' => ['alta = censo completo (3 dimensiones); baja = manzana sin censo, solo Ecosistema', null, 'sistema', null, 1],
        'manzana_score.ioc_base' => ['Indice de Oportunidad Comercial 0..100 (sin competencia): 35% Mercado + 25% NSE + 20% Ecosistema + 20% Accesibilidad; percentiles re-normalizados por dimensiones disponibles', '0..100', 'negocio', null, 1],
        'manzana_score.acc' => ['Componente accesibilidad 0..100 (percentil de las anclas en radio de 500 m)', '0..100', 'negocio', null, 1],
        'manzana_score.dem' => ['Componente demanda cautiva 0..100 (percentil de alumnos de colegios a <=300 m); se usa en el ajuste por rubro', '0..100', 'demografia', null, 1],
        'manzana_score.comp_cuidado' => ['Locales activos de Cuidado personal dentro de la manzana', 'locales', 'negocio', null, 1],
        'manzana_score.comp_gastronomia' => ['Locales activos de Gastronomia dentro de la manzana', 'locales', 'negocio', null, 1],
        'manzana_score.comp_alimentos' => ['Locales activos de Alimentos dentro de la manzana', 'locales', 'negocio', null, 1],
        'manzana_score.comp_salud' => ['Locales activos de Salud dentro de la manzana', 'locales', 'negocio', null, 1],
        'manzana_score.comp_financiero' => ['Locales activos de Financiero dentro de la manzana', 'locales', 'negocio', null, 1],
        'manzana_score.comp_automotriz' => ['Locales activos de Automotriz dentro de la manzana', 'locales', 'negocio', null, 1],
        'manzana_score.sat_cuidado' => ['Percentil 0..1 de competidores de Cuidado personal (saturacion)', null, 'negocio', null, 1],
        'manzana_score.sat_gastronomia' => ['Percentil 0..1 de competidores de Gastronomia (saturacion)', null, 'negocio', null, 1],
        'manzana_score.sat_alimentos' => ['Percentil 0..1 de competidores de Alimentos (saturacion)', null, 'negocio', null, 1],
        'manzana_score.sat_salud' => ['Percentil 0..1 de competidores de Salud (saturacion)', null, 'negocio', null, 1],
        'manzana_score.sat_financiero' => ['Percentil 0..1 de competidores de Financiero (saturacion)', null, 'negocio', null, 1],
        'manzana_score.sat_automotriz' => ['Percentil 0..1 de competidores de Automotriz (saturacion)', null, 'negocio', null, 1],
        'manzana_score.ioc_cuidado' => ['clamp(0..100, ioc_base - 30*sat_cuidado + 7.2*dem/100); afinidad de demanda 0,60', '0..100', 'negocio', null, 1],
        'manzana_score.ioc_gastronomia' => ['clamp(0..100, ioc_base - 30*sat_gastronomia + 12*dem/100); afinidad de demanda 1,00', '0..100', 'negocio', null, 1],
        'manzana_score.ioc_alimentos' => ['clamp(0..100, ioc_base - 30*sat_alimentos + 6*dem/100); afinidad de demanda 0,50', '0..100', 'negocio', null, 1],
        'manzana_score.ioc_salud' => ['clamp(0..100, ioc_base - 30*sat_salud + 4.2*dem/100); afinidad de demanda 0,35', '0..100', 'negocio', null, 1],
        'manzana_score.ioc_financiero' => ['clamp(0..100, ioc_base - 30*sat_financiero + 2.4*dem/100); afinidad de demanda 0,20', '0..100', 'negocio', null, 1],
        'manzana_score.ioc_automotriz' => ['clamp(0..100, ioc_base - 30*sat_automotriz + 0.6*dem/100); afinidad de demanda 0,05', '0..100', 'negocio', null, 1],
        'manzana_score.actualizado' => ['Momento en que se recalculo el score', 'fecha', 'sistema', null, 0],
    ];
}

function paso_auditoria(): void
{
    $d = db();
    usar_bd($d);
    $fallos = 0;
    $check = function (string $nombre, bool $cond, string $detalle) use (&$fallos) {
        if ($cond) {
            ok_ln("$nombre -> $detalle");
        } else {
            $fallos++;
            echo "  [FALLO] $nombre -> $detalle\n";
        }
    };

    echo_ln("\n--- fuentes ---");
    $fuente = [];
    $total_fuente = 0;
    foreach (listar_stratos() as $archivo) {
        $n = count(leer_geojson(STRATOS . '/' . $archivo));
        $fuente[$archivo] = $n;
        $total_fuente += $n;
    }

    echo_ln("\n--- conteos ---");
    $en_bd = (int)$d->query('SELECT COUNT(*) FROM manzana')->fetch_row()[0];
    $check('manzana: fuente == tabla', $total_fuente === $en_bd,
        "$total_fuente features en stratos/ vs $en_bd filas");

    $r = $d->query('SELECT archivo, COUNT(*) n FROM manzana GROUP BY archivo');
    $por_archivo = [];
    while ($row = $r->fetch_row()) {
        $por_archivo[$row[0]] = (int)$row[1];
    }
    $descuadres = [];
    foreach ($fuente as $a => $n) {
        $en = $por_archivo[$a] ?? 0;
        if ($en !== $n) {
            $descuadres[] = "$a: $n -> $en";
        }
    }
    $check('manzana: cuadre por archivo', $descuadres === [],
        $descuadres === [] ? count($fuente) . ' archivos' : implode(' | ', $descuadres));

    $nd = (int)$d->query('SELECT COUNT(*) FROM distrito')->fetch_row()[0];
    $check('distrito: 43 distritos', $nd === 43, "$nd filas");

    $nv = (int)$d->query('SELECT COUNT(*) FROM via')->fetch_row()[0];
    $check('via: 1.375 tramos', $nv === 1375, "$nv filas");

    echo_ln("\n--- integridad referencial ---");
    $orf = (int)$d->query('SELECT COUNT(*) FROM manzana m LEFT JOIN distrito d ON d.ubigeo=m.ubigeo WHERE d.ubigeo IS NULL')->fetch_row()[0];
    $check('manzanas con ubigeo sin distrito', $orf === 0, "$orf filas");

    $dup = (int)$d->query('SELECT COUNT(*) FROM manzana WHERE secuencia > 1')->fetch_row()[0];
    ok_ln("IDMANZANA repetidos marcados (secuencia>1): $dup");

    echo_ln("\n--- punto-en-poligono (columna pip) ---");
    $t0 = microtime(true);
    $sin = (int)$d->query('SELECT COUNT(*) FROM manzana WHERE pip = 0')->fetch_row()[0];
    $check('manzanas clasificadas', $sin === 0,
        $sin === 0
            ? $en_bd . '/' . $en_bd . sprintf(' (%.1fs)', microtime(true) - $t0)
            : "$sin sin clasificar -> ejecuta: importar.php ubicacion");

    $leyenda = [
        1 => '1  dentro del distrito declarado',
        2 => '2  borde: centroide fuera pero el poligono toca su distrito',
        3 => '3  centroide cae en OTRO distrito de Lima',
        4 => '4  fuera de Lima (no cae en ninguno de los 43)',
    ];
    $fuera = 0;
    $r = $d->query('SELECT pip, COUNT(*) n FROM manzana GROUP BY pip ORDER BY pip');
    while ($row = $r->fetch_row()) {
        $pip = (int)$row[0];
        $n   = (int)$row[1];
        $txt = $leyenda[$pip] ?? "pip=$pip";
        if ($pip === 1) {
            ok_ln("$txt -> $n");
        } else {
            $fuera += $n;
            aviso("$txt -> $n");
        }
    }
    if ($fuera > 0) {
        aviso("$fuera manzanas cuyo ubigeo declarado no coincide con su geometria (dato de la fuente INEI, no del import)");
        $r = $d->query('SELECT m.ubigeo, d.nombre, COUNT(*) n FROM manzana m
                        JOIN distrito d ON d.ubigeo = m.ubigeo
                        WHERE m.pip > 1 GROUP BY m.ubigeo, d.nombre ORDER BY n DESC LIMIT 8');
        while ($row = $r->fetch_row()) {
            echo "           $row[1] ($row[0]): $row[2]\n";
        }
    }

    echo_ln("\n--- empresa (F4) ---");
    $tieneGeo = (int)$d->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = '" . BD . "' AND TABLE_NAME = 'empresa' AND COLUMN_NAME = 'precision_coord'"
    )->fetch_row()[0];
    $totEmp = (int)$d->query('SELECT COUNT(*) FROM empresa')->fetch_row()[0];
    if (!$tieneGeo) {
        $check('empresa geocodificada', false, "falta precision_coord -> ejecuta: importar.php empresa");
    } else {
        $sinPrec = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE precision_coord IS NULL')->fetch_row()[0];
        $check('empresa con precision_coord', $sinPrec === 0, ($totEmp - $sinPrec) . '/' . $totEmp);

        $inco = (int)$d->query(
            'SELECT COUNT(*) FROM empresa WHERE (geom IS NULL) <> (lat IS NULL OR lng IS NULL)'
        )->fetch_row()[0];
        $check('empresa.geom coherente con lat/lng', $inco === 0, "$inco filas incoherentes");

        $sinUbigeo = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE ubigeo IS NULL OR ubigeo = ""')->fetch_row()[0];
        $check('empresa con ubigeo declarado', $sinUbigeo === 0, "$sinUbigeo sin ubigeo");

        $desg = [];
        $r = $d->query('SELECT precision_coord, COUNT(*) FROM empresa GROUP BY precision_coord ORDER BY precision_coord');
        while ($row = $r->fetch_row()) {
            $desg[] = "$row[0]=$row[1]";
        }
        $dentro = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE ubigeo_geom = ubigeo')->fetch_row()[0];
        $otro   = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE ubigeo_geom IS NOT NULL AND ubigeo_geom <> ubigeo')->fetch_row()[0];
        $fuera  = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE ubigeo_geom IS NULL AND geom IS NOT NULL')->fetch_row()[0];
        $limite = (int)$d->query('SELECT COUNT(*) FROM empresa WHERE en_limite = 1')->fetch_row()[0];
        aviso('precision: ' . implode(' · ', $desg));
        aviso("ubicacion real: $dentro coincide · $otro en otro distrito · $fuera fuera de Lima · $limite en limite (<=25 m)");
    }

    echo_ln("\n--- rubros y OSM (G2/G3) ---");
    $tieneRubro = (int) $d->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = '" . BD . "' AND TABLE_NAME = 'giro' AND COLUMN_NAME = 'rubro'"
    )->fetch_row()[0];
    if (!$tieneRubro) {
        $check('giro.rubro', false, 'falta la columna -> ejecuta: importar.php rubros');
    } else {
        $sinRubro = (int) $d->query(
            'SELECT COUNT(*) FROM empresa e JOIN giro g ON g.id = e.giro_id
             WHERE g.rubro IS NULL OR g.rubro = ""'
        )->fetch_row()[0];
        $check('empresa con rubro', $sinRubro === 0, ($totEmp - $sinRubro) . '/' . $totEmp);

        $porRubro = [];
        $r = $d->query('SELECT rubro, COUNT(*) FROM giro GROUP BY rubro');
        while ($row = $r->fetch_row()) {
            $porRubro[$row[0]] = (int) $row[1];
        }
        foreach (array_keys(RUBROS) as $rubro) {
            $n = $porRubro[$rubro] ?? 0;
            $check("rubro '$rubro'", $n > 0, "$n giros");
        }

        $faltan = [];
        $esperados = ['empresa' => ['k_lnglat', 'u_osm'], 'giro' => ['k_rubro']];
        foreach ($esperados as $tabla => $idxs) {
            foreach ($idxs as $idx) {
                $hay = (int) $d->query(
                    "SELECT COUNT(*) FROM information_schema.STATISTICS
                     WHERE TABLE_SCHEMA = '" . BD . "' AND TABLE_NAME = '$tabla' AND INDEX_NAME = '$idx'"
                )->fetch_row()[0];
                if ($hay === 0) {
                    $faltan[] = "$tabla.$idx";
                }
            }
        }
        $check('indices de la capa de locales', $faltan === [],
            $faltan === [] ? 'empresa.k_lnglat · empresa.u_osm · giro.k_rubro' : 'faltan ' . implode(', ', $faltan));

        $dupOsm = (int) $d->query(
            'SELECT COUNT(*) FROM (SELECT osm_id FROM empresa WHERE osm_id IS NOT NULL
             GROUP BY osm_id HAVING COUNT(*) > 1) x'
        )->fetch_row()[0];
        $check('osm_id unicos', $dupOsm === 0, "$dupOsm repetidos");

        $osm = (int) $d->query('SELECT COUNT(*) FROM empresa WHERE fuente = "overpass"')->fetch_row()[0];
        $osmSinId = (int) $d->query(
            'SELECT COUNT(*) FROM empresa WHERE fuente = "overpass" AND (osm_id IS NULL OR osm_id = "")'
        )->fetch_row()[0];
        $check('overpass con osm_id', $osmSinId === 0, "$osmSinId sin id de OSM");

        $fueraMargen = (int) $d->query(
            'SELECT COUNT(*) FROM empresa WHERE geom IS NOT NULL AND ubigeo_geom IS NULL
             AND dist_borde_m IS NOT NULL AND dist_borde_m > ' . MARGEN_M
        )->fetch_row()[0];
        if ($osm > 0 && $fueraMargen > 0) {
            aviso("$fueraMargen locales fuera del margen de " . MARGEN_M . ' m (heredados de geobusiness)');
        }
        $desg = [];
        $r = $d->query(
            'SELECT g.rubro, COUNT(*) FROM empresa e JOIN giro g ON g.id = e.giro_id
             GROUP BY g.rubro ORDER BY 2 DESC'
        );
        while ($row = $r->fetch_row()) {
            $desg[] = "$row[0]=$row[1]";
        }
        ok_ln('locales por rubro: ' . implode(' · ', $desg));
    }

    echo_ln("\n--- catalogo de fuentes y diccionario (F1) ---");
    $nFuentes = (int)$d->query('SELECT COUNT(*) FROM fuente')->fetch_row()[0];
    $check('catalogo: 10 o mas fuentes', $nFuentes >= 10, "$nFuentes fuentes");

    $incompletas = [];
    $ficherosMalos = [];
    $sinIngesta = [];
    $pendientesMalos = [];
    $r = $d->query('SELECT clave, nombre, organizacion, licencia, estado, fichero, filas, fecha_ingesta
                    FROM fuente ORDER BY id');
    while ($row = $r->fetch_assoc()) {
        foreach (['clave', 'nombre', 'organizacion', 'licencia', 'estado'] as $k) {
            if ($row[$k] === null || trim((string)$row[$k]) === '') {
                $incompletas[] = $row['clave'] . '.' . $k;
            }
        }
        $f = $row['fichero'];
        if ($f !== null && !str_starts_with((string)$f, 'BD ')) {
            $pat = preg_replace('/ \(\d+ ficheros\)$/', '', (string)$f);
            $ruta = str_starts_with($pat, '/') ? $pat : RAIZ . '/' . $pat;
            $hay = str_contains($pat, '*')
                ? count(glob($ruta) ?: []) > 0
                : file_exists($ruta);
            if (!$hay) {
                $ficherosMalos[] = $row['clave'] . ': ' . $f;
            }
        }
        if ($row['estado'] === 'ok' && ((int)$row['filas'] <= 0 || $row['fecha_ingesta'] === null)) {
            $sinIngesta[] = $row['clave'];
        }
        if ($row['estado'] === 'pendiente' && $row['fecha_ingesta'] !== null) {
            $pendientesMalos[] = $row['clave'];
        }
    }
    $check('fuentes: metadatos obligatorios', $incompletas === [],
        $incompletas === [] ? "$nFuentes completas" : implode(', ', $incompletas));
    $check('fuentes: los ficheros declarados existen', $ficherosMalos === [],
        $ficherosMalos === [] ? 'todos en disco' : implode(' | ', $ficherosMalos));
    $nOk = (int)$d->query("SELECT COUNT(*) FROM fuente WHERE estado = 'ok'")->fetch_row()[0];
    $nPend = (int)$d->query("SELECT COUNT(*) FROM fuente WHERE estado = 'pendiente'")->fetch_row()[0];
    $check('fuentes ok: tienen filas y fecha de ingesta', $sinIngesta === [],
        $sinIngesta === [] ? "$nOk fuentes ingeridas" : implode(', ', $sinIngesta));
    $check('fuentes pendientes: sin fecha de ingesta', $pendientesMalos === [],
        $pendientesMalos === [] ? ($nPend === 0 ? 'ninguna pendiente' : "$nPend pendientes") : implode(', ', $pendientesMalos));

    $colsModelo = columnas_modelo($d);
    $nCols = 0;
    foreach ($colsModelo as $cs) {
        $nCols += count($cs);
    }
    $nDic = (int)$d->query('SELECT COUNT(*) FROM diccionario')->fetch_row()[0];
    $check('diccionario: cubre todas las columnas', $nDic === $nCols, "$nDic/$nCols columnas");

    $q = implode(',', array_map(static fn($t) => "'" . $t . "'", TABLAS_MODELO));
    $fantasma = (int)$d->query(
        "SELECT COUNT(*) FROM diccionario d LEFT JOIN information_schema.COLUMNS c
           ON c.TABLE_SCHEMA = '" . BD . "' AND c.TABLE_NAME = d.tabla AND c.COLUMN_NAME = d.columna
         WHERE c.COLUMN_NAME IS NULL OR d.tabla NOT IN ($q)"
    )->fetch_row()[0];
    $check('diccionario: sin columnas fantasma', $fantasma === 0, "$fantasma filas huerfanas");

    $vacias = (int)$d->query(
        "SELECT COUNT(*) FROM diccionario
         WHERE TRIM(descripcion) = '' OR TRIM(tipo) = '' OR categoria = ''"
    )->fetch_row()[0];
    $check('diccionario: sin descripciones vacias', $vacias === 0, "$vacias filas vacias");

    $sinFuente = (int)$d->query(
        "SELECT COUNT(*) FROM diccionario d LEFT JOIN fuente f ON f.id = d.fuente_id
         WHERE d.fuente_id IS NOT NULL AND f.id IS NULL"
    )->fetch_row()[0];
    $check('diccionario: fuente_id validos', $sinFuente === 0, "$sinFuente referencias rotas");

    $hayCenso = $d->query("SHOW TABLES LIKE 'manzana_censo'")->num_rows > 0;
    $censo = $d->query(
        "SELECT estado, filas, fecha_ingesta FROM fuente WHERE clave = 'censo-cpv-2017'"
    )->fetch_assoc();
    $nCensoFuente = $hayCenso ? (int)$d->query('SELECT COUNT(*) FROM manzana_censo')->fetch_row()[0] : 0;
    $check('censo-cpv-2017 catalogada como ingerida',
        $censo !== null && $censo['estado'] === 'ok' && (int)$censo['filas'] === 71270
            && $censo['fecha_ingesta'] !== null && (int)$censo['filas'] === $nCensoFuente,
        $censo === null ? 'no catalogada'
            : $censo['estado'] . ' · filas=' . $censo['filas'] . ' · ' . $censo['fecha_ingesta']);

    $estrato = $d->query(
        "SELECT d.categoria, f.clave FROM diccionario d LEFT JOIN fuente f ON f.id = d.fuente_id
         WHERE d.tabla = 'manzana' AND d.columna = 'estrato'"
    )->fetch_assoc();
    $check('manzana.estrato documentado con su fuente',
        $estrato !== null && $estrato['categoria'] === 'socioecon'
            && $estrato['clave'] === 'estratos-inei-2020',
        $estrato === null ? 'sin documentar' : $estrato['categoria'] . ' <- ' . $estrato['clave']);

    echo_ln("\n--- censo CPV 2017 (F2) ---");
    if (!$hayCenso) {
        $check('manzana_censo existe', false, 'falta la tabla -> ejecuta: importar.php esquema');
    } else {
        $nCenso = (int)$d->query('SELECT COUNT(*) FROM manzana_censo')->fetch_row()[0];
        $check('censo: 71.270 features ingeridas', $nCenso === 71270, "$nCenso filas");

        $unicas = (int)$d->query('SELECT COUNT(DISTINCT idmanzana) FROM manzana_censo')->fetch_row()[0];
        $check('censo: idmanzana unicas', $unicas === $nCenso, "$unicas distintas de $nCenso");

        $sinDestino = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_censo c LEFT JOIN manzana m ON m.id = c.manzana_id
             WHERE m.id IS NULL'
        )->fetch_row()[0];
        $check('censo: todas con manzana destino', $sinDestino === 0, "$sinDestino sin destino");

        $dupDestino = (int)$d->query(
            'SELECT COUNT(*) FROM (SELECT manzana_id FROM manzana_censo
             GROUP BY manzana_id HAVING COUNT(*) > 1) x'
        )->fetch_row()[0];
        $check('censo: cruce 1:1 (una manzana, una fila)', $dupDestino === 0, "$dupDestino manzanas repetidas");

        $malaLlave = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_censo WHERE CHAR_LENGTH(idmanzana) <> 15'
        )->fetch_row()[0];
        $mojibake = (int)$d->query(
            'SELECT COUNT(*) FROM (SELECT id FROM manzana WHERE CHAR_LENGTH(idmanzana) <> 15) y'
        )->fetch_row()[0];
        // los mojibake que quedan en manzana tienen que ser SOLO duplicados de
        // una fila con exactamente ese idmanzana (comparacion binaria, no por
        // collation: general_ci iguala "Ñ" con "N" y son manzanas distintas)
        $existeId = [];
        $mojibake = [];
        $rMo = $d->query('SELECT idmanzana FROM manzana');
        while ($filaMo = $rMo->fetch_row()) {
            $existeId[$filaMo[0]] = true;
            if (mb_strlen($filaMo[0]) !== 15) {
                $mojibake[] = $filaMo[0];
            }
        }
        $huerafas = 0;
        foreach ($mojibake as $orig) {
            $bueno = @iconv('UTF-8', 'CP1252//IGNORE', $orig);
            if ($bueno === false || !isset($existeId[$bueno])) {
                $huerafas++;
            }
        }
        $check('llaves sin doble codificacion',
            $malaLlave === 0 && $huerafas === 0,
            "$malaLlave en manzana_censo · " . count($mojibake)
            . ' mojibake en manzana (' . $huerafas . ' sin copia exacta)');

        $descuadreSexo = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_censo WHERE c5_p2_1 + c5_p2_2 <> pob_total'
        )->fetch_row()[0];
        $descuadreEdad = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_censo
             WHERE grupos_eda + grupos_e_1 + grupos_e_2 + grupos_e_3 + grupos_e_4 <> pob_total'
        )->fetch_row()[0];
        $check('censo: poblacion internamente coherente',
            $descuadreSexo === 0 && $descuadreEdad === 0,
            "$descuadreSexo por sexo · $descuadreEdad por grupos etarios");

        // la suma del fichero se recalcula aqui (streaming, solo el campo) y
        // tiene que cuadrar con lo que quedo en la tabla
        $sumaFichero = 0;
        $nFichero    = 0;
        if (($h = @fopen(CENSO_JSON, 'rb')) !== false) {
            while (($linea = fgets($h)) !== false) {
                if (preg_match('/"pob_total":(\d+)/', $linea, $m)) {
                    $sumaFichero += (int)$m[1];
                    $nFichero++;
                }
            }
            fclose($h);
        }
        $sumaBd = (int)$d->query('SELECT COALESCE(SUM(pob_total),0) FROM manzana_censo')->fetch_row()[0];
        $check('censo: pob_total cuadra con el fichero',
            $nFichero === $nCenso && $sumaBd === $sumaFichero,
            "fichero $nFichero features / $sumaFichero hab · tabla $nCenso filas / $sumaBd hab");

        $nSin = (int)$d->query(
            'SELECT COUNT(*) FROM manzana m WHERE m.secuencia = 1
             AND NOT EXISTS (SELECT 1 FROM manzana_censo c WHERE c.manzana_id = m.id)'
        )->fetch_row()[0];
        $nManzanas = (int)$d->query('SELECT COUNT(*) FROM manzana WHERE secuencia = 1')->fetch_row()[0];
        $pobSin = (int)$d->query(
            'SELECT COALESCE(SUM(m.n_pob),0) FROM manzana m WHERE m.secuencia = 1
             AND NOT EXISTS (SELECT 1 FROM manzana_censo c WHERE c.manzana_id = m.id)'
        )->fetch_row()[0];
        $check('censo: cobertura >= 76 % de manzanas',
            $nSin > 0 && ($nManzanas - $nSin) / $nManzanas >= 0.76,
            ($nManzanas - $nSin) . '/' . $nManzanas . ' manzanas con censo ('
            . sprintf('%.1f', ($nManzanas - $nSin) / $nManzanas * 100) . ' %) · sin censo '
            . $nSin . ' manzanas / ' . $pobSin . ' hab');

        $porEstrato = [];
        $r = $d->query(
            'SELECT m.estrato, COUNT(*) FROM manzana m WHERE m.secuencia = 1
             AND NOT EXISTS (SELECT 1 FROM manzana_censo c WHERE c.manzana_id = m.id)
             GROUP BY m.estrato ORDER BY m.estrato'
        );
        while ($row = $r->fetch_row()) {
            $porEstrato[] = 'E' . $row[0] . '=' . $row[1];
        }
        if ($porEstrato !== []) {
            aviso('manzanas sin censo por estrato (sesgo hacia el estrato bajo): ' . implode(' · ', $porEstrato));
        }
    }

    echo_ln("\n--- capa analitica (F3) ---");
    $hayInd = $d->query("SHOW TABLES LIKE 'manzana_indicador'")->num_rows > 0;
    if (!$hayInd) {
        $check('manzana_indicador existe', false, 'falta la tabla -> ejecuta: importar.php esquema');
    } else {
        $nInd  = (int)$d->query('SELECT COUNT(*) FROM manzana_indicador')->fetch_row()[0];
        $nManz = (int)$d->query('SELECT COUNT(*) FROM manzana WHERE secuencia = 1')->fetch_row()[0];
        $check('F3: una fila por manzana (secuencia=1)', $nInd === $nManz, "$nInd filas / $nManz manzanas");

        $huerfanas = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_indicador i LEFT JOIN manzana m ON m.id = i.manzana_id
             WHERE m.id IS NULL'
        )->fetch_row()[0];
        $check('F3: 0 indicadores huerfanos', $huerfanas === 0, "$huerfanas sin manzana");

        $conCenso = (int)$d->query('SELECT COUNT(*) FROM manzana_indicador WHERE tiene_censo = 1')->fetch_row()[0];
        $nCenso   = (int)$d->query('SELECT COUNT(*) FROM manzana_censo')->fetch_row()[0];
        $check('F3: tiene_censo cuadra con manzana_censo', $conCenso === $nCenso, "$conCenso con censo / $nCenso en manzana_censo");

        $malNull = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_indicador
             WHERE (tiene_censo = 1 AND pob_total IS NULL) OR (tiene_censo = 0 AND pob_total IS NOT NULL)'
        )->fetch_row()[0];
        $check('F3: poblacion NULL solo donde no hay censo', $malNull === 0, "$malNull filas incoherentes");

        $fueraRango = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_indicador
             WHERE (pct_0_14 IS NOT NULL AND (pct_0_14 < 0 OR pct_0_14 > 100))
                OR (pct_agua_red IS NOT NULL AND (pct_agua_red < 0 OR pct_agua_red > 100))
                OR (idx_calidad_vivienda IS NOT NULL AND (idx_calidad_vivienda < 0 OR idx_calidad_vivienda > 100))'
        )->fetch_row()[0];
        $check('F3: porcentajes e indice en 0..100', $fueraRango === 0, "$fueraRango fuera de rango");

        $locAsig = (int)$d->query('SELECT COALESCE(SUM(n_locales),0) FROM manzana_indicador')->fetch_row()[0];
        $locPunto = (int)$d->query(
            'SELECT COUNT(*) FROM empresa WHERE geom IS NOT NULL AND lng IS NOT NULL AND lat IS NOT NULL'
        )->fetch_row()[0];
        $check('F3: locales asignados a manzanas',
            $locAsig > 0 && $locAsig <= $locPunto,
            "$locAsig de $locPunto locales con punto (" . ($locPunto - $locAsig) . ' caen fuera de manzana)');

        $sinDens = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_indicador
             WHERE tiene_censo = 1 AND (pob_densidad_km2 IS NULL OR area_km2 IS NULL OR area_km2 <= 0)'
        )->fetch_row()[0];
        $check('F3: densidad calculada donde hay censo', $sinDens === 0, "$sinDens sin densidad");
    }

    echo_ln("\n--- anclas y accesibilidad (4a dimension) ---");
    $faltanT = [];
    foreach (['ancla', 'manzana_indicador', 'manzana_score'] as $t) {
        if ($d->query("SHOW TABLES LIKE '$t'")->num_rows === 0) {
            $faltanT[] = $t;
        }
    }
    if ($faltanT !== []) {
        $check('4a: tablas de anclas y accesibilidad', false,
            'faltan ' . implode(', ', $faltanT) . ' -> ejecuta: importar.php esquema');
    } else {
        $nAnclaAll = (int)$d->query('SELECT COUNT(*) FROM ancla')->fetch_row()[0];
        $nAnclaAct = (int)$d->query(
            "SELECT COUNT(*) FROM ancla WHERE tipo = 'salud' AND estado = 'ACTIVO' AND geom IS NOT NULL"
        )->fetch_row()[0];
        $check('4a: anclas ACTIVAS con geometria', $nAnclaAct > 0 && $nAnclaAct <= $nAnclaAll,
            "$nAnclaAct de $nAnclaAll con geom y estado ACTIVO");

        $fuAn = $d->query(
            "SELECT estado, filas, fecha_ingesta FROM fuente WHERE clave = 'renipress-susalud'"
        )->fetch_assoc();
        $nSaludAn = (int)$d->query("SELECT COUNT(*) FROM ancla WHERE tipo = 'salud'")->fetch_row()[0];
        $check('4a: renipress-susalud catalogada como ingerida',
            $fuAn !== null && $fuAn['estado'] === 'ok' && (int)$fuAn['filas'] === $nSaludAn
                && $fuAn['fecha_ingesta'] !== null,
            $fuAn === null ? 'no catalogada'
                : $fuAn['estado'] . ' · filas=' . $fuAn['filas'] . ' · ' . $fuAn['fecha_ingesta']);

        $nEduAn = (int)$d->query(
            "SELECT COUNT(*) FROM ancla WHERE tipo = 'educacion' AND estado = 'ACTIVO' AND geom IS NOT NULL"
        )->fetch_row()[0];
        $nTraAn = (int)$d->query(
            "SELECT COUNT(*) FROM ancla WHERE tipo = 'transporte' AND estado = 'ACTIVO' AND geom IS NOT NULL"
        )->fetch_row()[0];
        $nServAn = (int)$d->query(
            "SELECT COUNT(*) FROM ancla WHERE tipo = 'servicios' AND estado = 'ACTIVO' AND geom IS NOT NULL"
        )->fetch_row()[0];
        $nOcioAn = (int)$d->query(
            "SELECT COUNT(*) FROM ancla WHERE tipo = 'ocio' AND estado = 'ACTIVO' AND geom IS NOT NULL"
        )->fetch_row()[0];
        $nDepAn = (int)$d->query(
            "SELECT COUNT(*) FROM ancla WHERE tipo = 'deporte' AND estado = 'ACTIVO' AND geom IS NOT NULL"
        )->fetch_row()[0];
        $nTurAn = (int)$d->query(
            "SELECT COUNT(*) FROM ancla WHERE tipo = 'turismo' AND estado = 'ACTIVO' AND geom IS NOT NULL"
        )->fetch_row()[0];
        $fuOsm = $d->query(
            "SELECT estado, filas, fecha_ingesta FROM fuente WHERE clave = 'osm-anclas'"
        )->fetch_assoc();
        $fuMin = $d->query(
            "SELECT estado, filas, fecha_ingesta FROM fuente WHERE clave = 'minedu-padron'"
        )->fetch_assoc();
        // `educacion` mezcla OSM y MINEDU: el cuadre de filas es por fuente,
        // mientras que los `<=` de abajo siguen contra el total por tipo.
        $nEduAnOsm = (int)$d->query(
            "SELECT COUNT(*) FROM ancla a JOIN fuente f ON f.id = a.fuente_id
             WHERE f.clave = 'osm-anclas' AND a.tipo = 'educacion'
               AND a.estado = 'ACTIVO' AND a.geom IS NOT NULL"
        )->fetch_row()[0];
        $nMinAn = (int)$d->query(
            "SELECT COUNT(*) FROM ancla a JOIN fuente f ON f.id = a.fuente_id
             WHERE f.clave = 'minedu-padron' AND a.geom IS NOT NULL"
        )->fetch_row()[0];
        $check('4a: anclas OSM (6 tipos) ingeridas',
            $nEduAnOsm > 0 && $nTraAn > 0 && $nServAn > 0 && $nOcioAn > 0 && $nDepAn > 0 && $nTurAn > 0
                && $fuOsm !== null && $fuOsm['estado'] === 'ok'
                && (int)$fuOsm['filas'] === $nEduAnOsm + $nTraAn + $nServAn + $nOcioAn + $nDepAn + $nTurAn
                && $fuOsm['fecha_ingesta'] !== null,
            "$nEduAnOsm edu · $nTraAn transp · $nServAn serv · $nOcioAn ocio · $nDepAn dep · $nTurAn turiz · "
                . ($fuOsm === null ? 'sin catalogar' : $fuOsm['estado'] . ' · filas=' . $fuOsm['filas']));
        $check('4a: minedu-padron catalogada (locales no mapeados por OSM)',
            $nMinAn > 0 && $fuMin !== null && $fuMin['estado'] === 'ok'
                && (int)$fuMin['filas'] === $nMinAn
                && $fuMin['fecha_ingesta'] !== null,
            $fuMin === null ? 'no catalogada'
                : "$nMinAn locales · " . $fuMin['estado'] . ' · filas=' . $fuMin['filas']);

        // 4b · padrón completo con estadísticas (población cautiva).
        $hayML   = $d->query("SHOW TABLES LIKE 'minedu_local'")->num_rows > 0;
        $nML     = $hayML ? (int)$d->query('SELECT COUNT(*) FROM minedu_local')->fetch_row()[0] : 0;
        $nMLGeo  = $hayML ? (int)$d->query('SELECT COUNT(*) FROM minedu_local WHERE geom IS NULL')->fetch_row()[0] : 0;
        $sumAlu  = $hayML ? (int)$d->query('SELECT COALESCE(SUM(alumnos),0) FROM minedu_local')->fetch_row()[0] : 0;
        $sumDoc  = $hayML ? (int)$d->query('SELECT COALESCE(SUM(docentes),0) FROM minedu_local')->fetch_row()[0] : 0;
        $conAlu  = $hayML ? (int)$d->query('SELECT COUNT(*) FROM minedu_local WHERE alumnos > 0')->fetch_row()[0] : 0;
        $fuEst   = $d->query("SELECT estado, filas, fecha_ingesta FROM fuente WHERE clave = 'minedu-escala'")->fetch_assoc();
        $check('4b: minedu-escala: padron completo con matricula',
            $nML > 0 && $nML > $nMinAn && $nMLGeo === 0 && $sumAlu > 0 && $sumDoc > 0
                && $conAlu > 0 && $fuEst !== null && $fuEst['estado'] === 'ok'
                && (int)$fuEst['filas'] === $nML && $fuEst['fecha_ingesta'] !== null,
            $fuEst === null ? 'no catalogada'
                : "$nML locales · $conAlu con matricula · $sumAlu alumnos · $sumDoc docentes · "
                  . $fuEst['estado'] . ' · filas=' . $fuEst['filas']);

        // 4c · demanda cautiva (MINEDU a <=300 m) ya integrada en F3/F4.
        $colDem = (int)$d->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'manzana_indicador'
               AND COLUMN_NAME IN ('n_educ_radio','alumnos_radio','docentes_radio','demanda')"
        )->fetch_row()[0];
        $sinDem  = (int)$d->query('SELECT COUNT(*) FROM manzana_indicador WHERE demanda IS NULL')->fetch_row()[0];
        $rangoDem = (int)$d->query('SELECT COUNT(*) FROM manzana_indicador WHERE demanda < 0 OR demanda > 100')->fetch_row()[0];
        $conDem  = (int)$d->query('SELECT COUNT(*) FROM manzana_indicador WHERE alumnos_radio > 0')->fetch_row()[0];
        $maxDem  = (int)$d->query('SELECT COALESCE(MAX(alumnos_radio),0) FROM manzana_indicador')->fetch_row()[0];
        $distDem = (int)$d->query('SELECT COUNT(DISTINCT demanda) FROM manzana_indicador')->fetch_row()[0];
        $demLog  = null;
        $rl = $d->query("SELECT detalle FROM importacion_log WHERE paso = 'indicadores' AND ok = 1 ORDER BY id DESC LIMIT 1");
        if ($rl && ($fl = $rl->fetch_row())) {
            $tmp = json_decode((string)$fl[0], true);
            $demLog = is_array($tmp) ? $tmp : null;
        }
        $cuadreDem = $demLog !== null
            && (int)($demLog['alumnos_en_radio'] ?? -1) === (int)$d->query('SELECT COALESCE(SUM(alumnos_radio),0) FROM manzana_indicador')->fetch_row()[0]
            && (int)($demLog['locales_educ_en_radio'] ?? -1) === (int)$d->query('SELECT COALESCE(SUM(n_educ_radio),0) FROM manzana_indicador')->fetch_row()[0];
        $desfaseDem = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_indicador i JOIN manzana_score s ON s.manzana_id = i.manzana_id
             WHERE ABS(COALESCE(s.dem,-1) - COALESCE(i.demanda,-1)) > 0.01'
        )->fetch_row()[0];
        $check('4c: demanda cautiva integrada en manzana_indicador',
            $colDem === 4 && $sinDem === 0 && $rangoDem === 0 && $conDem > 0
                && $distDem >= 50 && $maxDem <= $sumAlu && $cuadreDem && $desfaseDem === 0,
            "$colDem/4 columnas · $sinDem sin demanda · $rangoDem fuera de rango · "
                . "$conDem manzanas con alumnos · $distDem valores · max=$maxDem<=$sumAlu · "
                . 'cuadre=' . ($cuadreDem ? 'ok' : 'fallo') . " · desfase score=$desfaseDem");

        $sinAcc = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_indicador WHERE accesibilidad IS NULL'
        )->fetch_row()[0];
        $accRango = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_indicador WHERE accesibilidad < 0 OR accesibilidad > 100'
        )->fetch_row()[0];
        $check('4a: accesibilidad 0..100 en todas las manzanas',
            $sinAcc === 0 && $accRango === 0, "$sinAcc sin valor · $accRango fuera de rango");

        $saludAsig = (int)$d->query('SELECT COALESCE(SUM(n_salud),0) FROM manzana_indicador')->fetch_row()[0];
        $eduAsig   = (int)$d->query('SELECT COALESCE(SUM(n_educacion),0) FROM manzana_indicador')->fetch_row()[0];
        $traAsig   = (int)$d->query('SELECT COALESCE(SUM(n_transporte),0) FROM manzana_indicador')->fetch_row()[0];
        $servAsig  = (int)$d->query('SELECT COALESCE(SUM(n_servicios),0) FROM manzana_indicador')->fetch_row()[0];
        $ocioAsig  = (int)$d->query('SELECT COALESCE(SUM(n_ocio),0) FROM manzana_indicador')->fetch_row()[0];
        $depAsig   = (int)$d->query('SELECT COALESCE(SUM(n_deporte),0) FROM manzana_indicador')->fetch_row()[0];
        $turAsig   = (int)$d->query('SELECT COALESCE(SUM(n_turismo),0) FROM manzana_indicador')->fetch_row()[0];
        $logInd = $d->query(
            "SELECT detalle FROM importacion_log
             WHERE paso = 'indicadores' AND ok = 1 ORDER BY id DESC LIMIT 1"
        )->fetch_assoc();
        $esperado = $esperadoEdu = $esperadoTra = $esperadoServ = null;
        $esperadoOcio = $esperadoDep = $esperadoTur = null;
        if ($logInd !== null) {
            $j = json_decode((string)$logInd['detalle'], true);
            if (is_array($j)) {
                $esperado    = $j['anclas_salud_asignadas']    ?? null;
                $esperadoEdu = $j['anclas_educacion_asignadas'] ?? null;
                $esperadoTra = $j['anclas_transporte_asignadas'] ?? null;
                $esperadoServ = $j['anclas_servicios_asignadas'] ?? null;
                $esperadoOcio = $j['anclas_ocio_asignadas']      ?? null;
                $esperadoDep  = $j['anclas_deporte_asignadas']   ?? null;
                $esperadoTur  = $j['anclas_turismo_asignadas']   ?? null;
            }
        }
        $check('4a: n_salud cuadra con la ingesta de indicadores',
            $esperado !== null && $saludAsig === (int)$esperado && $saludAsig <= $nAnclaAct,
            "$saludAsig asignadas · ingesta=" . ($esperado ?? 'sin log') . " · $nAnclaAct activas");
        $check('4a: anclas por tipo cuadran con la ingesta de indicadores',
            $esperadoEdu !== null && $eduAsig === (int)$esperadoEdu
                && $esperadoTra !== null && $traAsig === (int)$esperadoTra
                && $esperadoServ !== null && $servAsig === (int)$esperadoServ
                && $esperadoOcio !== null && $ocioAsig === (int)$esperadoOcio
                && $esperadoDep !== null && $depAsig === (int)$esperadoDep
                && $esperadoTur !== null && $turAsig === (int)$esperadoTur
                && $eduAsig > 0 && $traAsig > 0 && $servAsig > 0
                && $ocioAsig > 0 && $depAsig > 0 && $turAsig > 0
                && $eduAsig <= $nEduAn && $traAsig <= $nTraAn && $servAsig <= $nServAn
                && $ocioAsig <= $nOcioAn && $depAsig <= $nDepAn && $turAsig <= $nTurAn,
            "edu $eduAsig/" . ($esperadoEdu ?? '?') . " de $nEduAn · "
                . "transp $traAsig/" . ($esperadoTra ?? '?') . " de $nTraAn · "
                . "serv $servAsig/" . ($esperadoServ ?? '?') . " de $nServAn · "
                . "ocio $ocioAsig/" . ($esperadoOcio ?? '?') . " de $nOcioAn · "
                . "dep $depAsig/" . ($esperadoDep ?? '?') . " de $nDepAn · "
                . "turiz $turAsig/" . ($esperadoTur ?? '?') . " de $nTurAn");

        $nRadioAud = (int)$d->query('SELECT COALESCE(SUM(n_ancla_radio),0) FROM manzana_indicador')->fetch_row()[0];
        $radioDesc = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_indicador
             WHERE n_ancla_radio < n_salud + n_educacion + n_transporte + n_servicios
                                + n_ocio + n_deporte + n_turismo'
        )->fetch_row()[0];
        $sinRadioAud = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_indicador WHERE n_ancla_radio = 0'
        )->fetch_row()[0];
        $check('4a: radio de ' . RADIO_ANCLA_M . ' m cubre las anclas contenidas',
            $nRadioAud > 0 && $radioDesc === 0,
            "$radioDesc manzanas con radio < contenidas · $nRadioAud anclas en radio · $sinRadioAud manzanas sin ancla en radio");

        $gradAcc = (int)$d->query(
            'SELECT COUNT(DISTINCT accesibilidad) FROM manzana_indicador'
        )->fetch_row()[0];
        $check('4a: accesibilidad con gradiente (no binaria)',
            $gradAcc >= 50, "$gradAcc valores distintos de accesibilidad");

        $nSc = (int)$d->query('SELECT COUNT(*) FROM manzana_score')->fetch_row()[0];
        $descAcc = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_score s
             JOIN manzana_indicador i ON i.manzana_id = s.manzana_id
             WHERE s.acc IS NULL OR ABS(s.acc - ROUND(COALESCE(i.accesibilidad, 0), 2)) > 0.01'
        )->fetch_row()[0];
        $check('4a: score.acc refleja la accesibilidad del indicador',
            $nSc > 0 && $descAcc === 0, "$descAcc descuadres de $nSc filas");
    }

    echo_ln("\n--- scoring geobusiness (F4) ---");
    $hayScore = $d->query("SHOW TABLES LIKE 'manzana_score'")->num_rows > 0;
    if (!$hayScore) {
        $check('manzana_score existe', false, 'falta la tabla -> ejecuta: importar.php esquema');
    } else {
        $nSc  = (int)$d->query('SELECT COUNT(*) FROM manzana_score')->fetch_row()[0];
        $nManz = (int)$d->query('SELECT COUNT(*) FROM manzana WHERE secuencia = 1')->fetch_row()[0];
        $check('F4: una fila por manzana (secuencia=1)', $nSc === $nManz, "$nSc filas / $nManz manzanas");

        $huerfanas = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_score s LEFT JOIN manzana m ON m.id = s.manzana_id WHERE m.id IS NULL'
        )->fetch_row()[0];
        $check('F4: 0 scores huerfanos', $huerfanas === 0, "$huerfanas sin manzana");

        $alta = (int)$d->query("SELECT COUNT(*) FROM manzana_score WHERE confianza = 'alta'")->fetch_row()[0];
        $nCenso = (int)$d->query('SELECT COUNT(*) FROM manzana_censo')->fetch_row()[0];
        $check('F4: confianza alta = 71.270 (censo) y baja el resto',
            $alta === $nCenso && $alta === 71270, "$alta alta / $nCenso censo");

        $malRango = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_score WHERE ioc_base < 0 OR ioc_base > 100'
        )->fetch_row()[0];
        $sinIoc   = (int)$d->query(
            'SELECT COUNT(*) FROM manzana_score WHERE ioc_base IS NULL'
        )->fetch_row()[0];
        $check('F4: ioc_base en 0..100 (y casi sin NULL)',
            $malRango === 0 && $sinIoc <= 5, "$malRango fuera de rango · $sinIoc sin ioc_base");

        $malR = 0;
        $malFormula = 0;   // filas que no reproducen la formula con bono de demanda
        foreach (array_keys(RUBROS) as $rubro) {
            $sat = (int)$d->query("SELECT COUNT(*) FROM manzana_score WHERE sat_{$rubro} < 0 OR sat_{$rubro} > 1")->fetch_row()[0];
            $malR += $sat;
            $porPunto = sprintf('%.4f', BONO_DEMANDA_MAX * (AFINIDAD_DEMANDA[$rubro] ?? 0.0) / 100);
            $q = $d->query(
                "SELECT COUNT(*) FROM manzana_score
                 WHERE ioc_{$rubro} IS NULL OR ioc_{$rubro} < 0 OR ioc_{$rubro} > 100
                    OR ABS(ioc_{$rubro} - LEAST(100, GREATEST(0,
                          ROUND(ioc_base - 30 * sat_{$rubro}
                                + {$porPunto} * COALESCE(dem, 0), 2)))) > 0.01"
            );
            if ($q === false) {
                fallo("auditoria formula ioc_{$rubro}: " . $d->error);
            }
            $malFormula += (int)$q->fetch_row()[0];
        }
        $check('F4: sat en 0..1 (todos los rubros)', $malR === 0, "$malR fuera de rango");
        $check('F4: ioc por rubro = base - 30*sat + bono de demanda (0..100)',
            $malFormula === 0, "$malFormula violaciones");

        $compOk = 0;
        $compTotal = 0;
        foreach (array_keys(RUBROS) as $rubro) {
            $localesRubro = (int)$d->query(
                "SELECT COUNT(*) FROM empresa e JOIN giro g ON g.id = e.giro_id
                 WHERE e.activa = 1 AND g.rubro = '{$rubro}' AND e.geom IS NOT NULL"
            )->fetch_row()[0];
            $asignadosRubro = (int)$d->query(
                "SELECT COALESCE(SUM(comp_{$rubro}),0) FROM manzana_score"
            )->fetch_row()[0];
            $compTotal += $asignadosRubro;
            if ($localesRubro > 0 && $asignadosRubro <= $localesRubro) {
                $compOk++;
            }
        }
        $check('F4: competidores por rubro cuadran con los locales ingeridos',
            $compOk === count(RUBROS) && $compTotal > 0,
            "$compOk/" . count(RUBROS) . " rubros · $compTotal competidores asignados");

        $mono = $d->query(
            'SELECT estrato, ROUND(AVG(ioc_base),1) FROM manzana_score WHERE ioc_base IS NOT NULL
             GROUP BY estrato ORDER BY estrato'
        );
        $medias = [];
        while ($row = $mono->fetch_row()) {
            $medias[(int)$row[0]] = (float)$row[1];
        }
        $creciente = isset($medias[1], $medias[5]) && $medias[5] > $medias[1];
        $check('F4: el promedio de ioc_base crece de E1 a E5',
            $creciente, implode(' ', array_map(static fn($k, $v) => "E$k=$v", array_keys($medias), $medias)));
    }

    echo_ln("\n--- red vial detallada (A) ---");
    $tieneViaLarga = $d->query("SHOW COLUMNS FROM via LIKE 'long_km'")->num_rows > 0;
    if (!$tieneViaLarga) {
        $check('A: via con columnas detalladas', false, 'falta long_km -> ejecuta: importar.php esquema');
    } else {
        $nVia    = (int)$d->query('SELECT COUNT(*) FROM via')->fetch_row()[0];
        $conLong = (int)$d->query('SELECT COUNT(*) FROM via WHERE long_km IS NOT NULL')->fetch_row()[0];
        $malLong = (int)$d->query('SELECT COUNT(*) FROM via WHERE long_km IS NOT NULL AND long_km <= 0')->fetch_row()[0];
        $nCorr   = (int)$d->query(
            "SELECT COUNT(DISTINCT cod_secc) FROM via WHERE cod_secc IS NOT NULL AND cod_secc <> ''"
        )->fetch_row()[0];
        $check('A: via enriquecida con longitud (>= 1.000 tramos)',
            $conLong >= 1000, "$conLong/$nVia con long_km");
        $check('A: longitudes validas y corredores SVM',
            $malLong === 0 && $nCorr > 0, "$malLong longitudes invalidas · $nCorr corredores");
    }

    echo_ln("\n--- duplicados de la fuente ---");
    // La fuente INEI declara 3 idmanzana con dos secciones (sec1/sec2). El
    // import la marca con secuencia>1 y solo analiza secuencia=1: aqui se
    // comprueba que el duplicado este bien marcado y que no se cuele en la
    // capa analitica, en vez de emitir un aviso por cada id.
    $r = $d->query('SELECT idmanzana, COUNT(*) n, GROUP_CONCAT(CONCAT(archivo,"#sec",secuencia) SEPARATOR ", ") d
                    FROM manzana GROUP BY idmanzana HAVING n > 1');
    $dups = [];
    while ($row = $r->fetch_assoc()) {
        $dups[] = $row;
    }
    $sinPrincipal = [];
    $filtrados = 0;
    foreach ($dups as $row) {
        $prin = (int)$d->query(
            "SELECT COUNT(*) FROM manzana WHERE idmanzana = '" . $d->real_escape_string($row['idmanzana'])
            . "' AND secuencia = 1"
        )->fetch_row()[0];
        if ($prin !== 1) {
            $sinPrincipal[] = $row['idmanzana'] . " (secuencia=1: $prin)";
        }
        $filtrados += (int)$d->query(
            'SELECT COUNT(*) FROM manzana m JOIN manzana_indicador i ON i.manzana_id = m.id
             WHERE m.secuencia > 1'
        )->fetch_row()[0];
    }
    $check('duplicados de la fuente marcados y fuera del analisis',
        $sinPrincipal === [] && $filtrados === 0,
        count($dups) . ' idmanzana con >1 fila: '
            . ($dups !== []
                ? implode(' · ', array_map(static fn($x) => $x['idmanzana'] . ' x' . $x['n'] . ' [' . $x['d'] . ']', $dups))
                : 'ninguno')
            . ' · 0 usados en la capa analitica'
            . ($sinPrincipal !== [] ? ' · sin principal: ' . implode(', ', $sinPrincipal) : ''));

    echo_ln();
    if ($fallos === 0) {
        ok_ln('AUDITORIA 100% limpia');
        // Los [!] no son fallos: son calidad de la fuente (INEI/OSM/geobusiness)
        // que el import no corrige a proposito. Cada uno esta documentado en
        // MAÑANA.md, seccion "Los avisos [!] de la auditoria (conocidos)".
        $av = (int)($GLOBALS['n_avisos'] ?? 0);
        echo_ln("  $av aviso(s) = calidad de la fuente, documentados en MAÑANA.md "
            . '(seccion "Los avisos de la auditoria (conocidos)"); ninguno es fallo del import');
    } else {
        fallo("auditoria con $fallos fallo(s)");
    }
}

function ayuda(): void
{
    echo_ln('GeoMetropolitano · importador');
    echo_ln('');
    echo_ln('  php tools/importar.php esquema    [--recrear]');
    echo_ln('  php tools/importar.php distritos');
    echo_ln('  php tools/importar.php manzanas   [--aceptar-descartes]');
    echo_ln('  php tools/importar.php ubicacion');
    echo_ln('  php tools/importar.php vias');
    echo_ln('  php tools/importar.php negocio');
    echo_ln('  php tools/importar.php rubros    (G2: giro.rubro + giros OSM + indices de empresa)');
    echo_ln('  php tools/importar.php osm       (G3: POIs de OpenStreetMap -> empresa, margen ' . MARGEN_M . ' m)');
    echo_ln('  php tools/importar.php empresa     (F4: ubigeo_geom + precision + en_limite)');
    echo_ln('  php tools/importar.php censo      (F2: CPV 2017 -> manzana_censo, llave exacta)');
    echo_ln('  php tools/importar.php anclas     (4a dimension: anclas RENIPRESS + OSM (6 tipos) + padron MINEDU)');
    echo_ln('  php tools/importar.php uso        (capa de permisos: zonificacion OGIT -> uso de suelo por manzana)');
    echo_ln('  php tools/importar.php indicadores (F3: feature store por manzana)');
    echo_ln('  php tools/importar.php scoring   (F4: indice de oportunidad comercial por manzana)');
    echo_ln('  php tools/importar.php catalogo   (F1: catálogo de fuentes + diccionario de columnas)');
    echo_ln('  php tools/importar.php auditoria');
    echo_ln('  php tools/importar.php todo');
}

// ---------------------------------------------------------------- CLI

$paso = null;
$recrear = false;
$aceptar = false;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--recrear') {
        $recrear = true;
    } elseif ($a === '--aceptar-descartes') {
        $aceptar = true;
    } elseif ($a === '-h' || $a === '--help') {
        ayuda();
        exit(0);
    } elseif ($paso === null && $a !== '' && $a[0] !== '-') {
        $paso = $a;
    } else {
        fallo("argumento desconocido: $a (usa --help)");
    }
}
if ($paso === null) {
    ayuda();
    exit(1);
}

$pasos = $paso === 'todo'
    ? ['esquema', 'distritos', 'manzanas', 'ubicacion', 'vias', 'negocio', 'rubros', 'osm', 'empresa', 'censo', 'anclas', 'uso', 'indicadores', 'scoring', 'catalogo', 'auditoria']
    : [$paso];

foreach ($pasos as $p) {
    echo_ln("\n=== paso: $p ===");
    try {
        switch ($p) {
            case 'esquema':
                paso_esquema($recrear);
                break;
            case 'distritos':
                paso_distritos();
                break;
            case 'manzanas':
                paso_manzanas($aceptar);
                break;
            case 'ubicacion':
                paso_ubicacion();
                break;
            case 'vias':
                paso_vias();
                break;
            case 'negocio':
                paso_negocio();
                break;
            case 'rubros':
                paso_rubros();
                break;
            case 'osm':
                paso_osm();
                break;
            case 'empresa':
                paso_empresa();
                break;
            case 'censo':
                paso_censo();
                break;
            case 'anclas':
                paso_anclas();
                break;
            case 'uso':
                paso_uso();
                break;
            case 'indicadores':
                paso_indicadores();
                break;
            case 'scoring':
                paso_scoring();
                break;
            case 'catalogo':
                paso_catalogo();
                break;
            case 'auditoria':
                paso_auditoria();
                break;
            default:
                fallo("paso desconocido: $p (usa --help)");
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "\nERROR en el paso '$p': " . $e->getMessage() . "\n");
        exit(1);
    }
}
echo_ln("\nListo: $paso");
