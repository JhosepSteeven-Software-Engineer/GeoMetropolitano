<?php
declare(strict_types=1);

/*
 * GeoMetropolitano · API JSON (F5)
 * ---------------------------------------------------------------------------
 *  api/?action=ayuda                                 -> lista de endpoints
 *  api/?action=salud                                 -> estado de BD + conteos
 *  api/?action=distritos                             -> 43 distritos (sin geometria)
 *  api/?action=distritos_geojson                     -> FeatureCollection de los 43
 *  api/?action=manzanas_geojson&ubigeo=150122        -> manzanas de un distrito
 *      &real=1     usa ubigeo_geom (distrito real por geometria) en vez del declarado
 *      &estrato=3  filtra por estrato (1..5)
 *  api/?action=empresas_geojson&ubigeo=150122[&giro=barberia][&zona=1][&real=1]
 *      &rubro=gastronomia   locales de un rubro: poligono del distrito + margen
 *                           de 100 m hacia fuera (G4). Sin rubro: criterio declarado.
 *  api/?action=resumen&ubigeo=150122                 -> poblacion, manzanas, empresas
 *  api/?action=fuentes                               -> catalogo de fuentes (F1) + diccionario
 *      agrupado por tabla, con categoria, unidad y fuente de cada columna
 *  api/?action=minedu[&ubigeo=150122]                 -> alumnos/docentes por local y distrito
 *      (padron ESCALE completo; base de la futura dimension Demanda)
 *  api/?action=saturacion&ubigeo=150122              -> indicadores por km2 y estrato
 *      &idmanzana=150131001000010[&secuencia=1][&rubro=salud]
 *                           modo manzana (G4/H1): entorno con radio por rubro
 *                           (400 m sin rubro), poblacion, competidores,
 *                           ratio locales/1000 hab y oportunidad
 *
 * Todo responde JSON con CORS abierto. Parametros validados (whitelist), sin SQL
 * concatenado. Geometrias servidas con ST_AsGeoJSON desde la columna GEOMETRY.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
// Caché por defecto: salida() la afina por endpoint (600 s: la BD solo cambia
// con una importación). gzip se decide en salida() segun Accept-Encoding.
header('Cache-Control: public, max-age=600');

// Este XAMPP trae serialize_precision=100: sin esto cada coordenada se imprime
// con 50 digitos y un distrito grande pasa de 17 MB a 62 MB.
ini_set('serialize_precision', '-1');

/* Conexion a MySQL.
 *
 * config/conexion.php (host, puerto, base, usuario, clave, url) lo escribe
 * instalar.php al montar el proyecto en hosting. Si no existe —desarrollo
 * local— se usan los valores de siempre, asi la app se comporta igual a como
 * ha sido auditada. El fichero nunca se versiona ni se sirve por HTTP. */
function cfg(string $clave, string $def = ''): string
{
    static $c = null;
    if ($c === null) {
        $f = __DIR__ . '/../config/conexion.php';
        $c = is_file($f) ? (array) require $f : [];
    }
    $v = $c[$clave] ?? null;
    return ($v === null || $v === '') ? $def : (string)$v;
}

define('BD', cfg('base', 'geometropolitano'));
/** Margen territorial del selector de rubros: poligono del distrito + N metros. */
const MARGEN_RUBRO_M = 100;
/** Radio por defecto del entorno al clicar una manzana (G4). */
const RADIO_MANZANA_M = 400;
/**
 * Radio del entorno por rubro activo (H1). El 400 m no cambia: solo lo
 * ensanchan los rubros de ambito mayor que un barrio (banco, taller...).
 * Clave desconocida, vacia o "ninguno" -> RADIO_MANZANA_M.
 */
const RADIOS_RUBRO_M = [
    'gastronomia' => 600,
    'salud'       => 500,
    'alimentos'   => 500,
    'cuidado'     => 400,
    'automotriz'  => 800,
    'financiero'  => 1200,
    'otros'       => 400,
];
/** Rubros con ajuste de demanda en la formula F4 (los 6 del selector). */
const RUBROS_FICHA = ['cuidado', 'gastronomia', 'alimentos', 'salud', 'financiero', 'automotriz'];
/** Mismo contrato que el ETL: afinidad de la demanda cautiva por rubro. */
const AFINIDAD_DEMANDA = [
    'gastronomia' => 1.00, 'cuidado' => 0.60, 'alimentos' => 0.50,
    'salud' => 0.35, 'financiero' => 0.20, 'automotriz' => 0.05,
];
const BONO_DEMANDA_MAX = 12;

function db(): mysqli
{
    static $d = null;
    if ($d === null) {
        $puerto = (int)cfg('puerto', '3306');
        $d = new mysqli(cfg('host', 'localhost'), cfg('usuario', 'root'), cfg('clave', ''), '', $puerto);
        if ($d->connect_error) {
            salida(['ok' => false, 'error' => 'sin conexion a MySQL: ' . $d->connect_error], 503);
        }
        $d->set_charset('utf8mb4');
        if (!$d->select_db(BD)) {
            salida(['ok' => false, 'error' => 'no existe la BD "' . BD . '" (paso: esquema)'], 503);
        }
    }
    return $d;
}

/**
 * Salida JSON. Si el cliente acepta gzip y el cuerpo pasa de 1 KB, se comprime
 * (manzanas_geojson baja de ~1,9 MB a ~270 KB). $ttl sube la caché del
 * navegador de los endpoints pesados, que no cambian hasta la siguiente
 * importación.
 */
function salida(array $json, int $code = 200, int $ttl = 600): void
{
    http_response_code($code);
    if ($ttl > 0) {
        header('Cache-Control: public, max-age=' . $ttl);
    } else {
        header('Cache-Control: no-store');
    }
    $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $acepta = (string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '');
    if ($body !== false && strlen($body) > 1024 && str_contains($acepta, 'gzip')) {
        header('Content-Encoding: gzip');
        header('Vary: Accept-Encoding');
        echo gzencode($body, 6);
    } else {
        echo $body;
    }
    exit;
}

function error_api(string $msg, int $code = 400): void
{
    salida(['ok' => false, 'error' => $msg], $code);
}

function param(string $k, string $pat = '/^[A-Za-z0-9_-]+$/'): string
{
    $v = trim((string)($_GET[$k] ?? ''));
    if ($v === '') {
        return '';
    }
    if (!preg_match($pat, $v)) {
        error_api("parametro '$k' invalido");
    }
    return $v;
}

function ubigeo_param(string $k = 'ubigeo', bool $requerido = true): string
{
    $v = param($k, '/^\d{6}$/');
    if ($requerido && $v === '') {
        error_api("falta el parametro $k (6 digitos)");
    }
    return $v;
}

/** 404 si el ubigeo no existe en la BD (consistente en todos los endpoints). */
function existe_distrito(string $ubigeo): bool
{
    $st = db()->prepare('SELECT 1 FROM distrito WHERE ubigeo = ?');
    $st->bind_param('s', $ubigeo);
    $st->execute();
    $existe = (bool)$st->get_result()->fetch_row();
    $st->close();
    if (!$existe) {
        error_api('distrito no encontrado: ' . $ubigeo, 404);
    }
    return true;
}

function fc(array $features): array
{
    return ['type' => 'FeatureCollection', 'features' => $features];
}

/**
 * Envolvente del distrito + margen (m) en grados -> [lngMin, latMin, lngMax, latMax].
 * Sirve de prefiltro por b-tree (lng,lat) antes de la distancia exacta.
 */
function envolvente_distrito(string $ubigeo, float $margenM): array
{
    $st = db()->prepare('SELECT ST_AsText(ST_Envelope(geom)) FROM distrito WHERE ubigeo = ?');
    $st->bind_param('s', $ubigeo);
    $st->execute();
    $wkt = (string)$st->get_result()->fetch_row()[0];
    $st->close();
    if ($wkt === '') {
        error_api('distrito no encontrado: ' . $ubigeo, 404);
    }
    preg_match_all('/-?\d+(?:\.\d+)?/', $wkt, $m);
    $nums = array_map('floatval', $m[0]);
    $lngMin = $lngMax = $nums[0];
    $latMin = $latMax = $nums[1];
    for ($i = 2; $i + 1 < count($nums); $i += 2) {
        $lngMin = min($lngMin, $nums[$i]);
        $lngMax = max($lngMax, $nums[$i]);
        $latMin = min($latMin, $nums[$i + 1]);
        $latMax = max($latMax, $nums[$i + 1]);
    }
    $centroLat = ($latMin + $latMax) / 2;
    $dLat = $margenM / 111000;
    $dLng = $margenM / (111000 * cos(deg2rad($centroLat)));
    return [$lngMin - $dLng, $latMin - $dLat, $lngMax + $dLng, $latMax + $dLat];
}

/** Caja de un radio en metros alrededor de un punto -> WKT de poligono. */
function caja_wkt(float $lng, float $lat, float $radioM): string
{
    $dLat = $radioM / 111000;
    $dLng = $radioM / (111000 * cos(deg2rad($lat)));
    $w = $lng - $dLng;
    $e = $lng + $dLng;
    $s = $lat - $dLat;
    $n = $lat + $dLat;
    return sprintf('POLYGON((%.7f %.7f,%.7f %.7f,%.7f %.7f,%.7f %.7f,%.7f %.7f))',
        $w, $s, $e, $s, $e, $n, $w, $n, $w, $s);
}

/** Rubros existentes en la BD (fuente de verdad del selector de comercios). */
function rubros_validos(): array
{
    $r = db()->query('SELECT DISTINCT rubro FROM giro WHERE rubro <> "" ORDER BY rubro');
    $out = [];
    while ($row = $r->fetch_row()) {
        $out[] = $row[0];
    }
    return $out;
}

/** Valida &rubro= contra la BD y lo devuelve; 400 si no existe. */
function rubro_param(): string
{
    $v = param('rubro', '/^[a-z0-9_-]+$/');
    if ($v === '') {
        return '';
    }
    if (!in_array($v, rubros_validos(), true)) {
        error_api('rubro no valido: ' . $v . ' (usa ?action=ayuda)');
    }
    return $v;
}

/** Radio del entorno para un rubro activo: la tabla o RADIO_MANZANA_M. */
function radio_por_rubro(string $rubro): int
{
    if ($rubro === '' || $rubro === 'ninguno' || !isset(RADIOS_RUBRO_M[$rubro])) {
        return RADIO_MANZANA_M;
    }
    return (int) RADIOS_RUBRO_M[$rubro];
}

/**
 * H1 · Entorno dinamico alrededor de una manzana (radio por rubro, ver
 * RADIOS_RUBRO_M; sin rubro o ninguno -> RADIO_MANZANA_M):
 *   entorno   : manzanas cuyo centroide cae dentro del radio (poblacion, hogares)
 *   competencia: locales del radio (y del rubro activo si se pasa)
 *   ratio     : locales por 1.000 hab vs media de Lima -> oportunidad alta/media/baja
 * Devuelve el arreglo para que `action=ficha` lo reutilice sin duplicar SQL.
 */
function saturacion_manzana(string $idmanzana, string $secuencia, string $rubro): array
{
    $d = db();
    $radio = radio_por_rubro($rubro);

    // 1) manzana objetivo y su centro
    $st = $d->prepare(
        'SELECT idmanzana, secuencia, estrato, n_hogar, n_pob, pip, ubigeo, ubigeo_geom,
                ST_X(ST_Centroid(geom)) AS lng, ST_Y(ST_Centroid(geom)) AS lat
         FROM manzana WHERE idmanzana = ? AND secuencia = ?'
    );
    $sec = (int)$secuencia;
    $st->bind_param('si', $idmanzana, $sec);
    $st->execute();
    $m = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$m) {
        error_api('manzana no encontrada: ' . $idmanzana . ' (secuencia ' . $secuencia . ')', 404);
    }
    $lng = (float)$m['lng'];
    $lat = (float)$m['lat'];
    $centroWkt = sprintf('POINT(%.7f %.7f)', $lng, $lat);
    $cajaWkt = caja_wkt($lng, $lat, $radio);

    // 2) poblacion del entorno (prefiltro espacial + distancia esferica exacta)
    $st = $d->prepare(
        'SELECT COUNT(*) manzanas, COALESCE(SUM(n_pob),0) poblacion, COALESCE(SUM(n_hogar),0) hogares
         FROM manzana m
         WHERE MBRIntersects(m.geom, ST_GeomFromText(?))
           AND ST_Distance_Sphere(ST_Centroid(m.geom), ST_GeomFromText(?)) <= ?'
    );
    $st->bind_param('ssd', $cajaWkt, $centroWkt, $radio);
    $st->execute();
    $entorno = $st->get_result()->fetch_assoc();
    $st->close();

    // 3) competidores dentro del radio (b-tree lng/lat + esfera exacta)
    $dLat = $radio / 111000;
    $dLng = $radio / (111000 * cos(deg2rad($lat)));
    if ($rubro !== '') {
        $sql = 'SELECT COUNT(*) locales, COALESCE(SUM(g.rubro = ?),0) del_rubro
                FROM empresa e JOIN giro g ON g.id = e.giro_id
                WHERE e.activa = 1 AND e.geom IS NOT NULL
                  AND e.lat IS NOT NULL AND e.lng IS NOT NULL
                  AND e.lng BETWEEN ? AND ? AND e.lat BETWEEN ? AND ?
                  AND ST_Distance_Sphere(e.geom, ST_GeomFromText(?)) <= ?';
        $tipos = 'sddddsd';
        $args = [$rubro, $lng - $dLng, $lng + $dLng, $lat - $dLat, $lat + $dLat, $centroWkt, $radio];
    } else {
        $sql = 'SELECT COUNT(*) locales, 0 del_rubro
                FROM empresa e
                WHERE e.activa = 1 AND e.geom IS NOT NULL
                  AND e.lat IS NOT NULL AND e.lng IS NOT NULL
                  AND e.lng BETWEEN ? AND ? AND e.lat BETWEEN ? AND ?
                  AND ST_Distance_Sphere(e.geom, ST_GeomFromText(?)) <= ?';
        $tipos = 'ddddsd';
        $args = [$lng - $dLng, $lng + $dLng, $lat - $dLat, $lat + $dLat, $centroWkt, $radio];
    }
    $st = $d->prepare($sql);
    $bind = [$tipos];
    foreach ($args as $k => $v) {
        $bind[] = &$args[$k];
    }
    call_user_func_array([$st, 'bind_param'], $bind);
    $st->execute();
    $comp = $st->get_result()->fetch_assoc();
    $st->close();

    // 4) media de Lima con la misma base que el entorno (sin rubro = todos)
    $sqlMedia = 'SELECT COUNT(*) locales, (SELECT COALESCE(SUM(n_pob),0) FROM manzana) pob'
        . ($rubro !== '' ? ' FROM empresa e JOIN giro g ON g.id = e.giro_id WHERE e.activa = 1 AND g.rubro = ?'
                         : ' FROM empresa e WHERE e.activa = 1');
    $st = $d->prepare($sqlMedia);
    if ($rubro !== '') {
        $st->bind_param('s', $rubro);
    }
    $st->execute();
    $media = $st->get_result()->fetch_assoc();
    $st->close();

    // 5) ratio de saturacion -> oportunidad
    $base = $rubro !== '' ? (int)$comp['del_rubro'] : (int)$comp['locales'];
    $pobEntorno = (int)$entorno['poblacion'];
    $pobLima = (int)$media['pob'];
    $cada1000 = $pobEntorno > 0 ? round($base / $pobEntorno * 1000, 3) : null;
    $mediaLima = $pobLima > 0 ? round((int)$media['locales'] / $pobLima * 1000, 3) : 0.0;
    $saturacion = ($cada1000 !== null && $mediaLima > 0) ? round($cada1000 / $mediaLima, 3) : null;
    $oportunidad = $saturacion === null ? null
        : ($saturacion < 0.7 ? 'alta' : ($saturacion <= 1.3 ? 'media' : 'baja'));

    return [
        'ok'        => true,
        'modo'      => 'manzana',
        'idmanzana' => $m['idmanzana'],
        'secuencia' => (int)$m['secuencia'],
        'radio_m'   => (int)$radio,
        'radio_origen' => $rubro !== '' ? 'rubro' : 'defecto',
        'centro'    => ['lng' => round($lng, 6), 'lat' => round($lat, 6)],
        'manzana'   => [
            'estrato'    => (int)$m['estrato'],
            'poblacion'  => (int)$m['n_pob'],
            'hogares'    => (int)$m['n_hogar'],
            'pip'        => (int)$m['pip'],
            'ubigeo'     => $m['ubigeo'],
        ],
        'entorno'   => [
            'manzanas'  => (int)$entorno['manzanas'],
            'poblacion' => $pobEntorno,
            'hogares'   => (int)$entorno['hogares'],
            'regla'     => 'manzanas cuyo centroide cae dentro del radio',
        ],
        'competencia' => [
            'locales'        => (int)$comp['locales'],
            'locales_rubro'  => $rubro !== '' ? (int)$comp['del_rubro'] : null,
            'rubro'          => $rubro !== '' ? $rubro : null,
        ],
        'ratio'     => [
            'base'               => $rubro !== '' ? 'rubro' : 'todos',
            'locales_cada_1000'  => $cada1000,
            'media_lima_1000'    => $mediaLima,
            'saturacion'         => $saturacion,
            'oportunidad'        => $oportunidad,
            'umbrales'           => ['alta' => '<0.7', 'media' => '0.7-1.3', 'baja' => '>1.3'],
        ],
    ];
}

/** mysqli devuelve todo como string; aqui se devuelven numeros de verdad. */
function castear(array $f, array $enteros = [], array $reales = []): array
{
    foreach ($enteros as $k) {
        if (array_key_exists($k, $f) && $f[$k] !== null) {
            $f[$k] = (int)$f[$k];
        }
    }
    foreach ($reales as $k) {
        if (array_key_exists($k, $f) && $f[$k] !== null) {
            $f[$k] = round((float)$f[$k], 4);
        }
    }
    return $f;
}

function feature(string $geojson, array $props): array
{
    return ['type' => 'Feature', 'properties' => $props, 'geometry' => json_decode($geojson, true)];
}

function geojson_columna(mysqli $d, string $sql, array $params = [], string $tipos = ''): array
{
    $st = $d->prepare($sql);
    if (!$st) {
        error_api('error de consulta: ' . $d->error, 500);
    }
    if ($params !== []) {
        // bind_param exige referencias: se arma el arreglo con &
        $bind = [$tipos];
        foreach ($params as $k => $v) {
            $bind[] = &$params[$k];
        }
        call_user_func_array([$st, 'bind_param'], $bind);
    }
    if (!$st->execute()) {
        error_api('error de consulta: ' . $st->error, 500);
    }
    return $st->get_result()->fetch_all(MYSQLI_ASSOC);
}

/**
 * Zona de uso de suelo (capa de permisos) que contiene un punto.
 *
 * El MBR va en la subconsulta y ST_Contains fuera: MariaDB solo recurre al
 * indice espacial cuando la funcion MBR va sola, y aqui se buscan 110.699
 * poligonos. Devuelve la zona mas grande que contiene el punto (los poligonos
 * de zonificacion se solapan en los bordes).
 */
function zona_de_punto(mysqli $d, float $lng, float $lat): ?array
{
    $w = sprintf('POINT(%.7f %.7f)', $lng, $lat);
    // Sin subconsulta derivada: MySQL 8 la materializa y multiplica el coste
    // (2,3 s -> 0,27 s). Con ambos predicados en el mismo nivel el resultado
    // es identico y MariaDB sigue usando su indice espacial.
    $r = $d->query(
        "SELECT codigo, clase, etiqueta FROM uso_suelo
          WHERE MBRContains(geom, ST_GeomFromText('$w'))
            AND ST_Contains(geom, ST_GeomFromText('$w'))
          ORDER BY ST_Area(geom) DESC
          LIMIT 1"
    );
    if ($r === false) {
        error_api('error de consulta: ' . $d->error, 500);
    }
    $row = $r->fetch_row();
    if (!$row) {
        return null;
    }
    $st = $d->prepare('SELECT uso, comercio, regla FROM uso_zona WHERE zona = ?');
    $clase = (string)$row[1];
    $st->bind_param('s', $clase);
    $st->execute();
    $z = $st->get_result()->fetch_row();
    $st->close();
    if (!$z) {
        error_api('zona sin regla de uso: ' . $clase, 500);
    }
    return [
        'zona'      => $clase,
        'codigo'    => $row[0] === null ? null : (string)$row[0],
        'clase'     => (string)$row[1],
        'etiqueta'  => $row[2] === null ? null : (string)$row[2],
        'uso'       => (string)$z[0],
        'comercio'  => (int)$z[1],
        'regla'     => (string)$z[2],
    ];
}

/** Manzana (secuencia=1) que contiene un punto; null si cae fuera de toda manzana. */
function manzana_de_punto(mysqli $d, float $lng, float $lat): ?array
{
    $w = sprintf('POINT(%.7f %.7f)', $lng, $lat);
    // Mismo criterio que zona_de_punto: un solo nivel de predicados (ver nota).
    $r = $d->query(
        "SELECT id, idmanzana, ubigeo, estrato FROM manzana
          WHERE secuencia = 1
            AND MBRContains(geom, ST_GeomFromText('$w'))
            AND ST_Contains(geom, ST_GeomFromText('$w'))
          LIMIT 1"
    );
    if ($r === false) {
        error_api('error de consulta: ' . $d->error, 500);
    }
    $row = $r->fetch_row();
    if (!$row) {
        return null;
    }
    return ['id' => (int)$row[0], 'idmanzana' => (string)$row[1],
            'ubigeo' => (string)$row[2], 'estrato' => (int)$row[3]];
}

/* =========================================================================
   Lectura de negocio de la ficha (H2, rediseño interpretativo)
   -------------------------------------------------------------------------
   Los numeros siguen disponibles en `ficha`, `entorno` y `comparacion` para
   auditoria; estas funciones los convierten en frases para una persona de
   negocios. Nada de lo que se muestra en el relato principal usa decimales.
   ========================================================================= */

const NOMBRES_RUBROS_FICHA = [
    'cuidado' => 'Cuidado personal', 'gastronomia' => 'Gastronomía',
    'alimentos' => 'Alimentos', 'salud' => 'Salud',
    'financiero' => 'Financiero', 'automotriz' => 'Automotriz',
];

function nombre_rubro_ficha(string $r): string
{
    return NOMBRES_RUBROS_FICHA[$r] ?? ucfirst($r);
}

/** Distancias en palabras: el usuario no necesita metros con decimales. */
function texto_cercania(float $m): string
{
    if ($m < 90) return 'a pocos pasos';
    if ($m < 200) return 'a una cuadra';
    if ($m < 400) return 'a dos cuadras';
    if ($m < 700) return 'a varias cuadras';
    return 'en el entorno cercano';
}

function nivel_ioc(float $v): string
{
    if ($v >= 70) return 'muy favorable';
    if ($v >= 55) return 'favorable';
    if ($v >= 40) return 'equilibrada';
    if ($v >= 25) return 'con cautela';
    return 'poco favorable';
}

function nivel_demanda(float $v): string
{
    if ($v >= 70) return 'demanda escolar alta';
    if ($v >= 45) return 'demanda escolar moderada';
    if ($v > 0) return 'demanda escolar baja';
    return 'sin demanda escolar medida';
}

function nivel_acceso(float $v): string
{
    if ($v >= 70) return 'bien conectado';
    if ($v >= 45) return 'entorno con servicios';
    if ($v > 0) return 'pocas referencias cercanas';
    return 'sin referencias de acceso medidas';
}

function nivel_competencia(float $sat): string
{
    if ($sat >= 0.70) return 'rubro muy atendido';
    if ($sat >= 0.35) return 'oferta moderada';
    return 'poca competencia';
}

function permiso_txt($n): string
{
    if ((int)$n === 2) return 'comercio permitido';
    if ((int)$n === 1) return 'comercio condicionado';
    if ((int)$n === 0) return 'comercio no permitido';
    return 'sin zonificación declarada';
}

/** Convierte el tipo tecnico del ancla en una palabra de uso corriente. */
function tipo_lugar_txt(string $tipo, ?string $subtipo = null): string
{
    $s = mb_strtolower((string)$subtipo, 'UTF-8');
    if ($tipo === 'salud') return 'centro de salud';
    if ($tipo === 'transporte') return 'paradero o punto de transporte';
    if ($tipo === 'servicios') {
        if (str_contains($s, 'park')) return 'parque';
        if (str_contains($s, 'garden')) return 'área verde';
        return 'servicio cercano';
    }
    if ($tipo === 'ocio') return 'lugar de esparcimiento';
    if ($tipo === 'deporte') return 'espacio deportivo';
    if ($tipo === 'turismo') return 'atractivo turístico';
    if ($tipo === 'educacion') {
        if (str_contains($s, 'university') || str_contains($s, 'universidad')) return 'universidad';
        if (str_contains($s, 'kindergarten') || str_contains($s, 'inicial')) return 'centro de educación inicial';
        return 'colegio';
    }
    return 'lugar de referencia';
}

function titulo_via_txt(string $nombre): string
{
    // Algunos tramos del SVM traen varias avenidas en un solo nombre; para
    // ubicar el punto basta con la primera referencia.
    $nombre = trim(explode(' - ', trim($nombre))[0]);
    return function_exists('mb_convert_case')
        ? mb_convert_case(mb_strtolower($nombre, 'UTF-8'), MB_CASE_TITLE, 'UTF-8')
        : ucwords(strtolower($nombre));
}

/**
 * Lugar con nombre mas cercano al centroide. Une el padron educativo MINEDU
 * con el catalogo de anclas (RENIPRESS + OpenStreetMap) para no inventar un
 * nombre: si no hay nada con nombre cerca, devuelve un arreglo vacio.
 */
function lugar_cercano(mysqli $d, float $lng, float $lat): array
{
    $wkt  = sprintf('POINT(%.7f %.7f)', $lng, $lat);
    $caja = caja_wkt($lng, $lat, 700);
    $sql = "SELECT origen, nombre, tipo, subtipo, direccion, fuente, metro FROM (
              SELECT 'ancla' AS origen, a.nombre, a.tipo, a.subtipo, NULL AS direccion,
                     CASE WHEN a.tipo = 'salud' THEN 'RENIPRESS' ELSE 'OpenStreetMap' END AS fuente,
                     ST_Distance_Sphere(a.geom, ST_GeomFromText(?)) AS metro
                FROM ancla a
               WHERE a.nombre IS NOT NULL AND a.nombre <> ''
                 AND (a.estado IS NULL OR a.estado = 'ACTIVO')
                 AND MBRIntersects(a.geom, ST_GeomFromText(?))
              UNION ALL
              SELECT 'minedu_local' AS origen, m.nombre, 'educacion' AS tipo, m.niveles AS subtipo,
                     m.direccion, 'MINEDU / ESCALE' AS fuente,
                     ST_Distance_Sphere(m.geom, ST_GeomFromText(?)) AS metro
                FROM minedu_local m
               WHERE m.nombre IS NOT NULL AND m.nombre <> ''
                 AND MBRIntersects(m.geom, ST_GeomFromText(?))
            ) q ORDER BY metro ASC LIMIT 1";
    $st = $d->prepare($sql);
    if (!$st) {
        return ['nombre' => '', 'tipo' => '', 'origen' => '', 'fuente' => '',
                'direccion' => '', 'distancia_m' => null, 'distancia_txt' => ''];
    }
    $st->bind_param('ssss', $wkt, $caja, $wkt, $caja);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$r) {
        return ['nombre' => '', 'tipo' => '', 'origen' => '', 'fuente' => '',
                'direccion' => '', 'distancia_m' => null, 'distancia_txt' => ''];
    }
    $m = (float)$r['metro'];
    return [
        'nombre' => trim((string)$r['nombre']),
        'tipo' => tipo_lugar_txt((string)$r['tipo'], $r['subtipo'] ?: null),
        'origen' => (string)$r['origen'],
        'fuente' => (string)$r['fuente'],
        'direccion' => trim((string)($r['direccion'] ?? '')),
        'distancia_m' => (int)round($m),
        'distancia_txt' => texto_cercania($m),
    ];
}

/** Via nombrada mas cercana: da la frase «junto a Avenida ...». */
function via_cercana(mysqli $d, float $lng, float $lat): array
{
    $wkt  = sprintf('POINT(%.7f %.7f)', $lng, $lat);
    $caja = caja_wkt($lng, $lat, 300);
    $sql = "SELECT nombre, tipo, ST_Distance(geom, ST_GeomFromText(?)) * 111000 AS metro
              FROM via
             WHERE nombre IS NOT NULL AND nombre <> ''
               AND MBRIntersects(geom, ST_GeomFromText(?))
             ORDER BY metro ASC LIMIT 1";
    $st = $d->prepare($sql);
    if (!$st) {
        return ['nombre' => '', 'distancia_txt' => '', 'fuente' => 'Base vial metropolitana'];
    }
    $st->bind_param('ss', $wkt, $caja);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$r) {
        return ['nombre' => '', 'distancia_txt' => '', 'fuente' => 'Base vial metropolitana'];
    }
    $nombre = titulo_via_txt((string)$r['nombre']);
    $tipo = strtoupper(trim((string)($r['tipo'] ?? '')));
    $prefijo = '';
    if ($tipo === 'AVENIDA' || str_starts_with($tipo, 'AV')) $prefijo = 'Avenida ';
    elseif ($tipo === 'CALLE') $prefijo = 'Calle ';
    elseif ($tipo === 'PLAZA') $prefijo = 'Plaza ';
    elseif ($tipo === 'PASAJE') $prefijo = 'Pasaje ';
    return [
        'nombre' => $prefijo . $nombre,
        'distancia_txt' => texto_cercania((float)$r['metro']),
        'fuente' => 'Sistema Vial Metropolitano / OpenStreetMap',
    ];
}

/** Motivo en lenguaje de negocio a partir de las señales del punto. */
function motivo_negocio(array $x, string $rubro): array
{
    // Se eligen como maximo DOS senales, las mas fuertes. Así cada punto del
    // ranking se lee rapido y no todos repiten la misma lista de factores.
    $candidatos = [];
    $dem = (float)($x['dem'] ?? 0);
    $acc = (float)($x['acc'] ?? 0);
    $sat = (float)($x['sat'] ?? 0);
    $permiso = (int)($x['uso_comercio'] ?? -1);

    if ($permiso === 0) {
        $candidatos[] = [130, 'la zonificación no facilita comercio', 'Revisar permiso'];
    } elseif ($permiso === 1) {
        $candidatos[] = [40, 'el comercio depende de condiciones municipales', 'Revisar permiso'];
    } elseif ($permiso === 2) {
        $candidatos[] = [20, 'la zonificación permite comercio', 'Permiso listo'];
    }
    if ($sat >= 0.70) {
        $candidatos[] = [120, 'el rubro ya está muy atendido', 'Rubro atendido'];
    } elseif ($sat <= 0.20) {
        $candidatos[] = [100, 'hay poca oferta del rubro compitiendo', 'Poca competencia'];
    }
    if ($dem >= 70) {
        $candidatos[] = [90, 'hay movimiento escolar en horario lectivo', 'Demanda escolar'];
    } elseif ($dem >= 45) {
        $candidatos[] = [55, 'hay algo de movimiento escolar', 'Demanda escolar'];
    }
    if ($acc >= 70) {
        $candidatos[] = [75, 'el entorno reúne servicios y vías de fácil llegada', 'Bien conectado'];
    } elseif ($acc > 0 && $acc < 35) {
        $candidatos[] = [45, 'hay pocas referencias de servicios cerca', 'Pocos servicios'];
    }
    if (!$candidatos) {
        $candidatos[] = [10, 'muestra señales parecidas al resto del distrito', 'Zona equilibrada'];
    }
    usort($candidatos, static function ($a, $b) { return $b[0] <=> $a[0]; });
    $elegidos = array_slice($candidatos, 0, 2);
    $textos = array_map(static function ($c) { return $c[1]; }, $elegidos);
    return [
        'etiqueta' => $elegidos[0][2],
        'texto' => 'Destaca porque ' . implode(' y ', $textos) . '.',
    ];
}

/**
 * Los cinco puntos que ya muestra el panel (Top 5), con nombre y motivo.
 * Usa el MISMO campo de orden que el mapa: ioc_<rubro> o ioc_base.
 */
function puntos_criticos(mysqli $d, string $ubigeo, string $rubro,
                         string $idmanzana, int $secuencia): array
{
    $conRubro = $rubro !== '' && in_array($rubro, RUBROS_FICHA, true);
    $campo = $conRubro ? "s.ioc_{$rubro}" : 's.ioc_base';
    $sat   = $conRubro ? "s.sat_{$rubro}" : '0';
    $comp  = $conRubro ? "s.comp_{$rubro}" : '0';
    $sql = "SELECT m.idmanzana, m.secuencia, m.distrito,
                   ST_X(ST_Centroid(m.geom)) AS lng, ST_Y(ST_Centroid(m.geom)) AS lat,
                   s.ioc_base, s.acc, s.dem, {$campo} AS valor,
                   {$sat} AS sat, {$comp} AS comp,
                   i.alumnos_radio, i.n_ancla_radio, i.uso_comercio
              FROM manzana m
              JOIN manzana_score s ON s.manzana_id = m.id
              LEFT JOIN manzana_indicador i ON i.manzana_id = m.id
             WHERE m.ubigeo = ? AND {$campo} IS NOT NULL
             ORDER BY {$campo} DESC, m.idmanzana ASC
             LIMIT 5";
    $st = $d->prepare($sql);
    if (!$st) {
        return [];
    }
    $st->bind_param('s', $ubigeo);
    $st->execute();
    $filas = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();

    $orden = ['primero', 'segundo', 'tercero', 'cuarto', 'quinto'];
    $salida = [];
    foreach ($filas as $i => $p) {
        $lng = (float)$p['lng'];
        $lat = (float)$p['lat'];
        $lugar = lugar_cercano($d, $lng, $lat);
        $via = via_cercana($d, $lng, $lat);
        $motivo = motivo_negocio($p, $rubro);
        $nombre = $lugar['nombre'] !== '' ? $lugar['nombre']
                : ($via['nombre'] !== '' ? $via['nombre'] : 'Manzana ' . $p['idmanzana']);
        $ubicacion = $via['nombre'] !== ''
            ? 'junto a ' . $via['nombre'] . ' (' . $via['distancia_txt'] . ')'
            : 'en ' . $p['distrito'];
        $salida[] = [
            'puesto' => $i + 1,
            'orden' => $orden[$i] ?? ('puesto ' . ($i + 1)),
            'idmanzana' => (string)$p['idmanzana'],
            'secuencia' => (int)$p['secuencia'],
            'distrito' => (string)$p['distrito'],
            'nombre' => $nombre,
            'tipo' => $lugar['tipo'],
            'ubicacion' => $ubicacion,
            'referencia' => $lugar['nombre'] !== ''
                ? $lugar['nombre'] . ' ' . $lugar['distancia_txt'] : '',
            'porque' => $lugar['nombre'] !== ''
                ? 'Cerca de ' . $lugar['nombre'] . ', ' . lcfirst($motivo['texto'])
                : $motivo['texto'],
            'etiqueta' => $motivo['etiqueta'],
            'seleccionada' => (string)$p['idmanzana'] === $idmanzana
                              && (int)$p['secuencia'] === $secuencia,
        ];
    }
    return $salida;
}

/**
 * Relato principal: veredicto, ubicación, señales, recomendación y riesgos.
 * Solo palabras; las cifras quedan en las claves numéricas del payload.
 */
function relato_ficha(array $f, array $desglose, string $rubro, array $lugar,
                      array $via, array $criticos, array $comparacion): array
{
    $conRubro = $rubro !== '' && isset($desglose[$rubro]);
    $rubroTxt = $conRubro ? nombre_rubro_ficha($rubro) : 'oportunidad comercial';
    $ioc = $conRubro ? (float)$desglose[$rubro]['ioc'] : (float)($f['ioc']['base'] ?? 0);
    $dem = (float)($f['ioc']['dem'] ?? 0);
    $acc = (float)($f['ioc']['acc'] ?? 0);
    $sat = $conRubro ? (float)$desglose[$rubro]['saturacion'] : 0.0;
    $permiso = $f['uso']['comercio_nivel'] ?? null;

    $titulo = ($lugar['nombre'] !== '' ? $lugar['nombre'] : ($via['nombre'] !== '' ? $via['nombre'] : $f['distrito']))
        . ' · ' . $f['distrito'];
    $veredicto = 'Este punto ofrece una oportunidad ' . nivel_ioc($ioc) . ' para '
        . $rubroTxt . ' en ' . $f['distrito'] . '. ';
    if ($sat >= 0.70) {
        $veredicto .= 'El rubro ya tiene mucha oferta en la manzana: conviene entrar solo con una propuesta distinta.';
    } elseif ($dem >= 70) {
        $veredicto .= 'El atractivo principal está en el movimiento escolar cercano durante el horario lectivo.';
    } elseif ($acc >= 70) {
        $veredicto .= 'El atractivo principal está en la buena conexión con servicios y vías cercanas.';
    } else {
        $veredicto .= 'No muestra una señal dominante:comparelo con los puntos críticos antes de decidir.';
    }
    if ((int)$permiso === 0) {
        $veredicto .= ' La zonificación actual no facilita comercio en este punto.';
    }

    $ubicacion = 'Está en el distrito de ' . $f['distrito'] . '. ';
    if ($via['nombre'] !== '') {
        $ubicacion .= 'La vía de referencia es ' . $via['nombre'] . ', ' . $via['distancia_txt'] . '. ';
    }
    if ($lugar['nombre'] !== '') {
        $ubicacion .= 'El lugar con nombre más cercano es ' . $lugar['nombre']
            . ' (' . $lugar['tipo'] . '), ' . $lugar['distancia_txt'] . '. ';
    }
    $pip = (int)($f['pip'] ?? 1);
    if ($pip === 2) $ubicacion .= 'El punto queda en el límite del distrito.';
    elseif ($pip === 3) $ubicacion .= 'El centroide cae en otro distrito, aunque la fuente lo declaró aquí.';
    elseif ($pip === 4) $ubicacion .= 'El centroide queda fuera del área metropolitana declarada.';
    $ubicacion = rtrim($ubicacion);

    $porTipo = $f['accesibilidad']['por_tipo'] ?? [];
    $servicios = [];
    foreach (['salud' => 'salud', 'educacion' => 'educación', 'transporte' => 'transporte',
              'servicios' => 'servicios', 'ocio' => 'esparcimiento'] as $k => $txt) {
        if ((int)($porTipo[$k] ?? 0) > 0) $servicios[] = $txt;
    }
    $textoAcc = $servicios
        ? 'Cerca hay referencias de ' . implode(', ', $servicios) . '. Es una señal de llegada y permanencia, no de ventas garantizadas.'
        : 'No hay referencias de servicios destacadas en el entorno inmediato; valide la visibilidad en una visita al punto.';

    $textoDem = (int)($f['demanda']['alumnos'] ?? 0) > 0
        ? 'Hay colegios con alumnos y docentes en el entorno cercano. Es población cautiva en horario escolar: sirve para entender el movimiento de ese momento, no para estimar residentes.'
        : 'No hay una masa escolar cercana destacable. La demanda debería venir de otras fuentes que este modelo no mide.';

    $textoComp = $sat >= 0.70
        ? 'La oferta del rubro ya es abundante en la manzana. El riesgo es llegar sin diferenciación.'
        : ($sat <= 0.20
            ? 'Hay poca oferta activa del rubro en la manzana. Es una ventana para probar el concepto antes de que se llene.'
            : 'La oferta del rubro es moderada. Hay espacio, pero la propuesta debe tener un motivo claro para ser elegida.');

    $zona = trim((string)($f['uso']['zona'] ?? ''));
    $textoPermiso = $zona !== ''
        ? 'La zonificación declara «' . $zona . '». ' . ucfirst(permiso_txt($permiso)) . '.'
        : 'No hay zonificación declarada para esta manzana; confirme el uso con la municipalidad.';

    if ((int)$permiso === 0) {
        $recomendacion = 'Primero confirme con la municipalidad si el giro puede instalarse. Sin ese visto, descarte el punto para este rubro.';
    } elseif ($sat >= 0.70) {
        $recomendacion = 'Solo avance con una propuesta claramente distinta y haga una prueba breve antes de comprometer un local.';
    } elseif ($dem >= 70 && $acc >= 70) {
        $recomendacion = 'Priorice este punto para una prueba piloto en horario de entrada y salida escolar; es donde la señal es más clara.';
    } else {
        $recomendacion = 'Úselo como segunda opción: compárelo con los cinco puntos críticos del distrito antes de fijar un local.';
    }

    $riesgos = [];
    if ($sat >= 0.70) $riesgos[] = 'Ya hay competencia activa: llegar tarde o sin diferenciación es el principal riesgo.';
    if ((int)$permiso !== 2) $riesgos[] = 'El uso comercial puede exigir revisión municipal antes de firmar.';
    if ($dem < 45) $riesgos[] = 'La demanda escolar no acompaña: no la reemplace por supuestos de tránsito.';
    if ($acc < 45) $riesgos[] = 'La zona tiene menos referencias de servicios: valide visibilidad y acceso desde la vía.';
    $riesgos[] = 'Los precios y alquileres disponibles son demostrativos; no fijan el costo real del local.';

    $promedio = (float)($comparacion['ioc_r'] ?? 0);
    if ($conRubro && $promedio > 0) {
        $posicion = $ioc >= $promedio ? 'por encima' : 'por debajo';
        $comparacion = 'Frente al promedio del distrito, este punto queda ' . $posicion . ' para ' . $rubroTxt . '.';
    } else {
        $comparacion = 'El índice general de este punto se compara con el resto de manzanas del distrito, no con un rubro específico.';
    }

    $enRanking = null;
    foreach ($criticos as $p) {
        if (!empty($p['seleccionada'])) { $enRanking = $p['orden']; break; }
    }
    $rankingTxt = $enRanking !== null
        ? 'El punto seleccionado aparece ' . $enRanking . ' en la lista de críticos del distrito.'
        : 'El punto seleccionado no está entre los cinco críticos del distrito; puede servir como alternativa.';

    return [
        'titulo' => $titulo,
        'veredicto' => $veredicto,
        'nivel' => nivel_ioc($ioc),
        'ubicacion' => $ubicacion,
        'ranking_txt' => $rankingTxt,
        'senales' => [
            ['titulo' => 'Demanda escolar', 'nivel' => nivel_demanda($dem), 'texto' => $textoDem],
            ['titulo' => 'Accesibilidad', 'nivel' => nivel_acceso($acc), 'texto' => $textoAcc],
            ['titulo' => 'Competencia', 'nivel' => nivel_competencia($sat), 'texto' => $textoComp],
            ['titulo' => 'Permisos', 'nivel' => permiso_txt($permiso), 'texto' => $textoPermiso],
        ],
        'recomendacion' => $recomendacion,
        'riesgos' => $riesgos,
        'comparacion' => $comparacion,
        'fuentes' => 'Los nombres de referencia vienen del padrón educativo del MINEDU y del catálogo de servicios '
            . '(RENIPRESS y OpenStreetMap); las calles, de la base vial metropolitana. Las señales usan datos del '
            . 'INEI, MINEDU, OGIT y el registro comercial de la aplicación.',
    ];
}

/**
 * Ficha de una manzana en una sola respuesta: F2 (localizacion), F3 (insumos),
 * 4a/4c (accesibilidad y demanda), F4 (ioc desglosado por rubro), G4 (entorno
 * competitivo), uso de suelo, comparadores y procedencia. Es la base de la
 * ficha HTML y del PDF; evita que el front haga 4 peticiones y reconciliarlas.
 */
function ficha_manzana(string $idmanzana, string $secuencia, string $rubro): array
{
    $d = db();
    $sec = (int)$secuencia;
    $columnas = [
        'm.idmanzana', 'm.secuencia', 'm.ubigeo', 'm.ubigeo_geom', 'di.nombre AS distrito',
        'm.estrato', 'm.n_hogar', 'm.n_pob', 'm.pip',
        'ST_X(ST_Centroid(m.geom)) AS lng', 'ST_Y(ST_Centroid(m.geom)) AS lat',
        'i.pob_total', 'i.area_km2', 'i.pob_densidad_km2', 'i.viviendas',
        'i.idx_calidad_vivienda', 'i.n_locales', 'i.locales_por_km2', 'i.locales_por_1000hab',
        'i.accesibilidad', 'i.n_ancla_radio', 'i.n_salud', 'i.n_educacion', 'i.n_transporte',
        'i.n_servicios', 'i.n_ocio', 'i.n_deporte', 'i.n_turismo',
        'i.n_educ_radio', 'i.alumnos_radio', 'i.docentes_radio', 'i.demanda',
        'i.uso', 'i.uso_zona', 'i.uso_comercio',
        's.confianza', 's.ioc_base', 's.acc', 's.dem',
    ];
    foreach (RUBROS_FICHA as $r) {
        $columnas[] = "s.comp_{$r}";
        $columnas[] = "s.sat_{$r}";
        $columnas[] = "s.ioc_{$r}";
    }
    $st = $d->prepare(
        'SELECT ' . implode(', ', $columnas) . '
           FROM manzana m
           LEFT JOIN distrito di ON di.ubigeo = m.ubigeo
           LEFT JOIN manzana_indicador i ON i.manzana_id = m.id
           LEFT JOIN manzana_score s ON s.manzana_id = m.id
          WHERE m.idmanzana = ? AND m.secuencia = ?'
    );
    $st->bind_param('si', $idmanzana, $sec);
    $st->execute();
    $f = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$f) {
        error_api('manzana no encontrada: ' . $idmanzana . ' (secuencia ' . $secuencia . ')', 404);
    }
    $enteros = ['secuencia', 'estrato', 'n_hogar', 'n_pob', 'pip', 'pob_total', 'viviendas',
                'n_locales', 'n_ancla_radio', 'n_salud', 'n_educacion', 'n_transporte',
                'n_servicios', 'n_ocio', 'n_deporte', 'n_turismo', 'n_educ_radio',
                'alumnos_radio', 'docentes_radio', 'uso_comercio'];
    $reales = ['lng', 'lat', 'area_km2', 'pob_densidad_km2', 'idx_calidad_vivienda',
               'locales_por_km2', 'locales_por_1000hab', 'accesibilidad', 'demanda',
               'ioc_base', 'acc', 'dem'];
    foreach (RUBROS_FICHA as $r) {
        $enteros[] = "comp_{$r}";
        $reales[] = "sat_{$r}";
        $reales[] = "ioc_{$r}";
    }
    $f = castear($f, $enteros, $reales);

    $nombres = [
        'cuidado' => 'Cuidado personal', 'gastronomia' => 'Gastronomía',
        'alimentos' => 'Alimentos', 'salud' => 'Salud',
        'financiero' => 'Financiero', 'automotriz' => 'Automotriz',
    ];
    $desglose = [];
    foreach (RUBROS_FICHA as $r) {
        $base = (float)($f['ioc_base'] ?? 0);
        $sat = (float)$f["sat_{$r}"];
        $dem = (float)($f['dem'] ?? 0);
        $afin = AFINIDAD_DEMANDA[$r];
        $descuento = round(30 * $sat, 2);
        $bono = round(BONO_DEMANDA_MAX * $afin * $dem / 100, 2);
        $desglose[$r] = [
            'rubro' => $r, 'nombre' => $nombres[$r], 'afinidad' => $afin,
            'competidores' => (int)$f["comp_{$r}"],
            'saturacion' => round($sat, 3),
            'descuento' => -$descuento, 'bono' => $bono,
            'ioc' => round(max(0.0, min(100.0, $base - $descuento + $bono)), 2),
        ];
    }

    // Comparadores con la MISMA base (manzanas con score), para no mezclar
    // promedios de poblacion con promedios de indice.
    $promedio = static function (?string $ubigeo) use ($d, $rubro): array {
        $extra = $rubro !== ''
            ? ', ROUND(AVG(s.ioc_' . $rubro . '), 2) AS ioc_r, ROUND(AVG(s.sat_' . $rubro . '), 3) AS sat_r'
            : '';
        $sql = 'SELECT COUNT(*) AS manzanas, ROUND(AVG(s.ioc_base), 2) AS ioc_base,
                       ROUND(AVG(s.acc), 2) AS acc, ROUND(AVG(s.dem), 2) AS dem' . $extra
             . ' FROM manzana_score s JOIN manzana_indicador i ON i.manzana_id = s.manzana_id'
             . ($ubigeo !== null ? ' WHERE s.ubigeo = ?' : '');
        $q = $d->prepare($sql);
        if ($ubigeo !== null) {
            $q->bind_param('s', $ubigeo);
        }
        $q->execute();
        $r = $q->get_result()->fetch_assoc();
        $q->close();
        return castear($r, ['manzanas'], ['ioc_base', 'acc', 'dem', 'ioc_r', 'sat_r']);
    };

    $procedencia = $d->query(
        "SELECT CONCAT(d.tabla, '.', d.columna) AS clave, d.descripcion,
                f.clave AS fuente, f.organizacion, f.licencia
           FROM diccionario d LEFT JOIN fuente f ON f.id = d.fuente_id
          WHERE (d.tabla = 'manzana' AND d.columna IN ('estrato', 'pip', 'n_pob'))
             OR (d.tabla = 'manzana_indicador' AND d.columna IN ('alumnos_radio', 'accesibilidad', 'uso_zona'))
             OR (d.tabla = 'manzana_score' AND d.columna = 'ioc_base')"
    )->fetch_all(MYSQLI_ASSOC);

    // Bloque numerico original: se conserva intacto para auditoria. El relato
    // que ve el usuario se construye aparte, sin exponer estas cifras.
    $datosFicha = [
        'ubigeo' => $f['ubigeo'], 'ubigeo_geom' => $f['ubigeo_geom'],
        'distrito' => $f['distrito'], 'estrato' => $f['estrato'],
        'confianza' => $f['confianza'], 'pip' => $f['pip'],
        'centro' => ['lng' => $f['lng'], 'lat' => $f['lat']],
        'poblacion' => $f['n_pob'], 'hogares' => $f['n_hogar'],
        'viviendas' => $f['viviendas'], 'area_km2' => $f['area_km2'],
        'pob_densidad_km2' => $f['pob_densidad_km2'],
        'idx_calidad_vivienda' => $f['idx_calidad_vivienda'],
        'n_locales' => $f['n_locales'], 'locales_por_km2' => $f['locales_por_km2'],
        'locales_por_1000hab' => $f['locales_por_1000hab'],
        'uso' => [
            'tipo' => $f['uso'], 'zona' => $f['uso_zona'],
            'comercio_nivel' => $f['uso_comercio'],
            'comercio_txt' => $f['uso_comercio'] === null ? 'sin zonificación'
                : ($f['uso_comercio'] == 2 ? 'permitido pleno'
                    : ($f['uso_comercio'] == 1 ? 'permitido condicionado' : 'no permitido')),
        ],
        'demanda' => [
            'locales' => $f['n_educ_radio'], 'alumnos' => $f['alumnos_radio'],
            'docentes' => $f['docentes_radio'], 'percentil' => $f['demanda'],
        ],
        'accesibilidad' => [
            'anclas_radio' => $f['n_ancla_radio'], 'percentil' => $f['accesibilidad'],
            'por_tipo' => [
                'salud' => $f['n_salud'], 'educacion' => $f['n_educacion'],
                'transporte' => $f['n_transporte'], 'servicios' => $f['n_servicios'],
                'ocio' => $f['n_ocio'], 'deporte' => $f['n_deporte'],
                'turismo' => $f['n_turismo'],
            ],
        ],
        'ioc' => [
            'base' => $f['ioc_base'], 'acc' => $f['acc'], 'dem' => $f['dem'],
            'por_rubro' => $desglose,
        ],
    ];

    $lugar = lugar_cercano($d, (float)$f['lng'], (float)$f['lat']);
    $via = via_cercana($d, (float)$f['lng'], (float)$f['lat']);
    $criticos = puntos_criticos($d, (string)$f['ubigeo'], $rubro, $idmanzana, $sec);
    $promedioDistrito = $promedio((string)$f['ubigeo']);
    $relato = relato_ficha($datosFicha, $desglose, $rubro, $lugar, $via,
                           $criticos, $promedioDistrito);

    return [
        'ok' => true,
        'idmanzana' => $f['idmanzana'],
        'secuencia' => $f['secuencia'],
        'rubro' => $rubro !== '' ? $rubro : null,
        'ficha' => $datosFicha,
        'lugar' => $lugar,
        'vial' => $via,
        'puntos_criticos' => $criticos,
        'relato' => $relato,
        'comparacion' => [
            'distrito' => $promedioDistrito,
            'lima' => $promedio(null),
        ],
        'entorno' => saturacion_manzana($idmanzana, $secuencia, $rubro),
        'procedencia' => $procedencia,
        'metodo' => [
            'ioc_base = 0,35*Mercado + 0,25*NSE + 0,20*Ecosistema + 0,20*Accesibilidad (percentiles 0..100)',
            'ioc_<r> = clamp(0..100, ioc_base - 30*sat_<r> + 12*afin_<r>*dem/100)',
            'competencia = locales activos del rubro dentro de la manzana; sat = percentil 0..1',
            'demanda = alumnos de colegios MINEDU a <=300 m, percentil 0..100 (poblacion cautiva en horario escolar)',
            'accesibilidad = anclas activas a <=500 m, percentil 0..100',
            'entorno = manzanas y competidores activos dentro del radio por rubro (400 m sin rubro)',
            'nombres de referencia = locales MINEDU/ESCALE + anclas RENIPRESS/OpenStreetMap; '
                . 'vias = base vial metropolitana; ranking = mismo campo del panel Top 5',
        ],
    ];
}

$action = param('action', '/^[a-z_]+$/') ?: 'ayuda';

switch ($action) {

    /* ------------------------------------------------------------ ayuda */
    case 'ayuda':
        salida([
            'ok'      => true,
            'api'     => 'GeoMetropolitano',
            'endpoints' => [
                'GET api/?action=salud',
                'GET api/?action=distritos',
                'GET api/?action=distritos_geojson',
                'GET api/?action=manzanas_geojson&ubigeo=150122[&real=1][&estrato=3]',
                'GET api/?action=empresas_geojson&ubigeo=150122[&giro=barberia][&zona=1][&real=1]',
                'GET api/?action=empresas_geojson&ubigeo=150122&rubro=gastronomia  (poligono + margen de 100 m)',
                'GET api/?action=resumen&ubigeo=150122',
                'GET api/?action=indicadores[&ubigeo=150122]  (capa analitica F3, agregada por estrato)',
                'GET api/?action=scoring[&ubigeo=150122][&rubro=gastronomia]  (indice de oportunidad comercial F4, por estrato)',
                'GET api/?action=fuentes  (catalogo de datasets + diccionario de columnas)',
                'GET api/?action=minedu[&ubigeo=150122]  (padron completo: alumnos/docentes por local y distrito)',
                'GET api/?action=saturacion&ubigeo=150122',
                'GET api/?action=saturacion&idmanzana=150131001000010[&secuencia=1][&rubro=salud]  (radio por rubro, 400 m por defecto)',
                'GET api/?action=ficha&idmanzana=150131001000010[&secuencia=1][&rubro=gastronomia]  (ficha completa de la manzana: insumos, ioc desglosado, entorno, comparadores y procedencia)',
                'GET api/?action=uso[&lat=-12.10&lng=-77.00]  (zona de uso de suelo en un punto)',
                'GET api/?action=uso&idmanzana=150131001000010  (uso y permiso de comercio de la manzana)',
                'GET api/?action=uso[&ubigeo=150122]  (reparto de manzanas por uso de suelo)',
            ],
            'rubros' => rubros_validos(),
            'radios_m' => RADIOS_RUBRO_M + ['defecto' => RADIO_MANZANA_M],
            'notas' => [
                'rubro=ninguno: el frontend muestra 0 locales en pantalla',
                'saturacion modo manzana: poblacion y competidores del entorno (radio por rubro, 400 m sin rubro)',
                '4a dimension: action=indicadores y action=scoring exponen accesibilidad '
                . 'y anclas de salud (RENIPRESS) + educacion, transporte, servicios, ocio, '
                . 'deporte y turismo (OpenStreetMap); '
                . 'manzanas_geojson trae n_salud, n_educacion, n_transporte, n_servicios, '
                . 'n_ocio, n_deporte, n_turismo, '
                . 'n_ancla_radio (anclas en radio de 500 m del centroide) y acc por manzana',
                '4c dimension: manzanas_geojson y action=indicadores traen n_educ_radio, '
                . 'alumnos_radio, docentes_radio y demanda (percentil de alumnos de colegios '
                . 'MINEDU a <=300 m); action=scoring expone dem por manzana',
                'radio del entorno: ' . implode(' · ', array_map(
                    static function ($k, $v) { return $k . ' ' . $v . ' m'; },
                    array_keys(RADIOS_RUBRO_M),
                    RADIOS_RUBRO_M
                )) . ' · sin rubro ' . RADIO_MANZANA_M . ' m',
                'ficha: una sola respuesta con la manzana, el ioc desglosado por los 6 rubros '
                . '(competidores activos, descuento y bono de demanda), el entorno del rubro, '
                . 'el promedio del distrito y de Lima, y la procedencia de los campos',
                'oportunidad: saturacion < 0.7 alta · 0.7-1.3 media · > 1.3 baja',
                'permisos: action=uso trae la zonificacion vigente (OGIT) y el nivel de comercio '
                . 'permitido (0 no · 1 condicionado · 2 pleno); manzanas_geojson y action=indicadores '
                . 'llevan uso, uso_zona y uso_comercio por manzana',
            ],
        ]);

    /* ------------------------------------------------------------ salud */
    case 'salud':
        $d = db();
        $conteos = [];
        foreach (['distrito', 'manzana', 'via', 'empresa', 'ancla'] as $t) {
            $conteos[$t] = (int)$d->query("SELECT COUNT(*) FROM `$t`")->fetch_row()[0];
        }
        // desglose de las anclas por tipo (4a dimension): salud=RENIPRESS,
        // los otros 6 tipos=OpenStreetMap.
        foreach (['salud', 'educacion', 'transporte', 'servicios', 'ocio', 'deporte', 'turismo'] as $tipoAncla) {
            $conteos['ancla_' . $tipoAncla] = (int)$d->query(
                "SELECT COUNT(*) FROM ancla WHERE tipo = '" . $tipoAncla . "'"
            )->fetch_row()[0];
        }
        // capa de permisos (uso de suelo): la tabla nace vacia en `esquema`,
        // pero en instalaciones antiguas puede no existir todavia.
        foreach (['uso_suelo', 'uso_zona'] as $t) {
            $hay = $d->query("SHOW TABLES LIKE '$t'")->num_rows > 0;
            $conteos[$t] = $hay ? (int)$d->query("SELECT COUNT(*) FROM `$t`")->fetch_row()[0] : 0;
        }
        $hayMinedu = $d->query("SHOW TABLES LIKE 'minedu_local'")->num_rows > 0;
        $conteos['minedu_local'] = $hayMinedu
            ? (int)$d->query('SELECT COUNT(*) FROM minedu_local')->fetch_row()[0] : 0;
        $hayInd = $d->query("SHOW TABLES LIKE 'manzana_indicador'")->num_rows > 0;
        $conteos['manzana_uso'] = $hayInd
            ? (int)$d->query('SELECT COUNT(*) FROM manzana_indicador WHERE uso IS NOT NULL')->fetch_row()[0]
            : 0;
        $pip = [];
        $r = $d->query('SELECT pip, COUNT(*) FROM manzana GROUP BY pip ORDER BY pip');
        while ($row = $r->fetch_row()) {
            $pip['pip' . $row[0]] = (int)$row[1];
        }
        $ultima = $d->query('SELECT paso, archivo, insertados, creado FROM importacion_log ORDER BY id DESC LIMIT 1')->fetch_assoc();
        $rubros = [];
        $r = $d->query(
            'SELECT g.rubro, COUNT(*) FROM empresa e JOIN giro g ON g.id = e.giro_id
             GROUP BY g.rubro ORDER BY g.rubro'
        );
        while ($row = $r->fetch_row()) {
            $rubros[$row[0]] = (int)$row[1];
        }
        salida([
            'ok'        => true,
            'bd'        => BD,
            'mysql'     => $d->server_info,
            'conteos'   => $conteos,
            'rubros'    => $rubros,
            'manzana_pip' => $pip,
            'ultima_importacion' => $ultima,
        ]);

    /* --------------------------------------------------------- distritos */
    case 'distritos':
        $d = db();
        $filas = $d->query(
            'SELECT d.ubigeo, d.nombre, d.departamento, d.provincia, d.nse,
                    ROUND(d.area_km2, 2) AS area_km2, d.poblacion, d.ing_prom,
                    ROUND(d.centroide_lng, 5) AS lon, ROUND(d.centroide_lat, 5) AS lat,
                    (SELECT COUNT(*) FROM manzana m WHERE m.ubigeo = d.ubigeo) AS manzanas,
                    (SELECT COUNT(*) FROM empresa e WHERE e.ubigeo = d.ubigeo) AS empresas
             FROM distrito d ORDER BY d.ubigeo'
        )->fetch_all(MYSQLI_ASSOC);
        $filas = array_map(
            fn($f) => castear($f, ['poblacion', 'manzanas', 'empresas'], ['area_km2', 'ing_prom', 'lon', 'lat']),
            $filas
        );
        salida(['ok' => true, 'total' => count($filas), 'distritos' => $filas]);

    case 'distritos_geojson':
        $d = db();
        $filas = geojson_columna($d,
            'SELECT d.ubigeo, d.nombre, ROUND(d.area_km2,2) AS area_km2, d.poblacion, d.nse,
                    ROUND(d.centroide_lng,5) AS lon, ROUND(d.centroide_lat,5) AS lat,
                    ST_AsGeoJSON(d.geom) AS g
             FROM distrito d ORDER BY d.ubigeo');
        $feat = [];
        foreach ($filas as $f) {
            $g = $f['g'];
            unset($f['g']);
            $feat[] = feature($g, castear($f, ['poblacion'], ['area_km2', 'lon', 'lat']));
        }
        salida(['ok' => true] + fc($feat));

    /* ---------------------------------------------------------- manzanas */
    case 'manzanas_geojson': {
        $ubigeo = ubigeo_param();
        existe_distrito($ubigeo);
        $real   = param('real') === '1';
        $estrato = param('estrato', '/^[1-5]$/');
        $col    = $real ? 'm.ubigeo_geom' : 'm.ubigeo';

        $where  = "$col = ?";
        $args   = [$ubigeo];
        $tipos  = 's';
        if ($estrato !== '') {
            $where .= ' AND m.estrato = ?';
            $args[] = (int)$estrato;
            $tipos .= 'i';
        }

        $d = db();
        $filas = geojson_columna($d,
            "SELECT m.idmanzana, m.ubigeo, m.ubigeo_geom, m.estrato, m.n_hogar, m.n_pob,
                    m.pip, m.secuencia,
                    s.confianza, s.ioc_base,
                    s.ioc_cuidado, s.ioc_gastronomia, s.ioc_alimentos, s.ioc_salud,
                    s.ioc_financiero, s.ioc_automotriz,
                    s.sat_cuidado, s.sat_gastronomia, s.sat_alimentos, s.sat_salud,
                    s.sat_financiero, s.sat_automotriz,
                    i.area_km2, i.pob_densidad_km2, i.idx_calidad_vivienda,
                    i.n_locales, i.locales_por_km2,
                    i.accesibilidad, i.n_salud, i.n_educacion, i.n_transporte, i.n_servicios,
                    i.n_ocio, i.n_deporte, i.n_turismo, i.n_ancla_radio,
                    i.n_educ_radio, i.alumnos_radio, i.docentes_radio, i.demanda,
                    i.uso, i.uso_zona, i.uso_comercio,
                    s.acc, s.dem,
                    ST_AsGeoJSON(m.geom, 6) AS g
             FROM manzana m
             LEFT JOIN manzana_score s ON s.manzana_id = m.id
             LEFT JOIN manzana_indicador i ON i.manzana_id = m.id
             WHERE $where ORDER BY m.idmanzana",
            $args, $tipos);

        $feat = [];
        $estratos = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $confianza = ['alta' => 0, 'baja' => 0];
        $porUso = [];
        $ioc = ['cuidado', 'gastronomia', 'alimentos', 'salud', 'financiero', 'automotriz'];
        foreach ($filas as $f) {
            $g = $f['g'];
            unset($f['g']);
            $estratos[(int)$f['estrato']]++;
            if (isset($f['confianza'])) {
                $confianza[$f['confianza'] === 'alta' ? 'alta' : 'baja']++;
            }
            if ($f['uso'] !== null) {
                $porUso[$f['uso']] = ($porUso[$f['uso']] ?? 0) + 1;
            } else {
                $porUso['sin_zona'] = ($porUso['sin_zona'] ?? 0) + 1;
            }
            $reales = ['ioc_base', 'area_km2', 'pob_densidad_km2', 'idx_calidad_vivienda',
                       'locales_por_km2', 'accesibilidad', 'acc', 'demanda', 'dem'];
            foreach ($ioc as $r) {
                $reales[] = 'ioc_' . $r;
                $reales[] = 'sat_' . $r;
            }
            $feat[] = feature($g, castear($f,
                ['estrato', 'n_hogar', 'n_pob', 'pip', 'secuencia', 'n_locales',
                 'n_salud', 'n_educacion', 'n_transporte', 'n_servicios',
                 'n_ocio', 'n_deporte', 'n_turismo', 'n_ancla_radio', 'uso_comercio',
                 'n_educ_radio', 'alumnos_radio', 'docentes_radio'], $reales));
        }
        arsort($porUso);
        salida(['ok' => true, 'ubigeo' => $ubigeo, 'criterio' => $real ? 'ubigeo_geom' : 'ubigeo',
                'total' => count($feat), 'por_estrato' => $estratos,
                'por_confianza' => $confianza,
                'por_uso' => $porUso] + fc($feat));
    }

    /* --------------------------------------------------------- empresas */
    case 'empresas_geojson': {
        $ubigeo = ubigeo_param();
        existe_distrito($ubigeo);
        $real   = param('real') === '1';
        $giro   = param('giro', '/^[a-z0-9_-]+$/');
        $zona   = param('zona', '/^\d+$/');
        $rubro  = rubro_param();

        $d = db();
        $from = 'FROM empresa e
                 JOIN giro g ON g.id = e.giro_id
                 LEFT JOIN zona z ON z.id = e.zona_id';
        $coords = 'e.lat IS NOT NULL AND e.lng IS NOT NULL AND e.geom IS NOT NULL';
        $criterio = $real ? 'ubigeo_geom' : 'ubigeo';
        $args = [];
        $tipos = '';

        if ($rubro !== '') {
            // G4 · criterio territorial estricto: poligono del distrito + margen
            // de 100 m hacia fuera (la acera de enfrente). Prefiltro b-tree (lng,lat).
            $margen = MARGEN_RUBRO_M;
            [$lngMin, $latMin, $lngMax, $latMax] = envolvente_distrito($ubigeo, (float)$margen);
            $from .= ' JOIN distrito d ON d.ubigeo = ?';
            $args[] = $ubigeo;
            $tipos .= 's';
            // MySQL 8 no implementa ST_Boundary (si MariaDB): se mide la
            // distancia al propio poligono, que para un punto fuera vale lo
            // mismo que a su borde. Verificado: identico a la version anterior
            // en los 43 distritos sobre MariaDB (0 diferencias).
            $where = 'g.rubro = ? AND ' . $coords . '
                      AND e.lng BETWEEN ? AND ? AND e.lat BETWEEN ? AND ?
                      AND (ST_Contains(d.geom, e.geom)
                           OR ST_Distance(e.geom, d.geom) * 111000 <= ' . $margen . ')';
            $args = array_merge($args, [$rubro, $lngMin, $lngMax, $latMin, $latMax]);
            $tipos .= 'sdddd';
            $criterio = 'poligono+' . $margen . 'm';
        } else {
            $col = $real ? 'e.ubigeo_geom' : 'e.ubigeo';
            $where = "$col = ? AND $coords";
            $args[] = $ubigeo;
            $tipos .= 's';
        }
        if ($giro !== '') {
            $where .= ' AND g.slug = ?';
            $args[] = $giro;
            $tipos .= 's';
        }
        if ($zona !== '') {
            $where .= ' AND e.zona_id = ?';
            $args[] = (int)$zona;
            $tipos .= 'i';
        }

        $filas = geojson_columna($d,
            "SELECT e.id, e.nombre, e.direccion, e.rating, e.ubigeo, e.ubigeo_geom,
                    e.precision_coord, e.en_limite, e.zona_id, e.fuente, e.osm_id,
                    g.slug AS giro, g.nombre AS giro_nombre, g.rubro, z.nombre AS zona,
                    CONCAT('{\"type\":\"Point\",\"coordinates\":[', e.lng, ',', e.lat, ']}') AS g
             $from
             WHERE $where
             ORDER BY e.nombre",
            $args, $tipos);

        $feat = [];
        $porPrecision = [];
        foreach ($filas as $f) {
            $g = $f['g'];
            unset($f['g']);
            $f['en_limite'] = (int)$f['en_limite'] === 1;
            $f = castear($f, ['id', 'zona_id'], ['rating']);
            $porPrecision[$f['precision_coord'] ?? 'sin_dato'] = ($porPrecision[$f['precision_coord'] ?? 'sin_dato'] ?? 0) + 1;
            $feat[] = feature($g, $f);
        }
        $extra = $rubro !== '' ? ['rubro' => $rubro, 'margen_m' => MARGEN_RUBRO_M] : [];
        salida(['ok' => true, 'ubigeo' => $ubigeo, 'criterio' => $criterio,
                'total' => count($feat), 'precision' => $porPrecision] + $extra + fc($feat));
    }

    /* ----------------------------------------------------------- resumen */
    case 'resumen': {
        $ubigeo = ubigeo_param();
        $d = db();

        $dist = $d->prepare(
            'SELECT d.ubigeo, d.nombre, d.departamento, d.provincia, d.nse,
                    ROUND(d.area_km2,2) area_km2, d.poblacion, d.ing_prom,
                    ROUND(d.centroide_lng,5) lon, ROUND(d.centroide_lat,5) lat
             FROM distrito d WHERE d.ubigeo = ?'
        );
        $dist->bind_param('s', $ubigeo);
        $dist->execute();
        $distrito = $dist->get_result()->fetch_assoc();
        if (!$distrito) {
            error_api('distrito no encontrado: ' . $ubigeo, 404);
        }

        $st = $d->prepare(
            'SELECT COUNT(*) total,
                    COALESCE(SUM(n_hogar),0) hogares,
                    COALESCE(SUM(n_pob),0) pob_manzanas,
                    SUM(pip = 1) pip_ok, SUM(pip > 1) pip_discrepancia
             FROM manzana WHERE ubigeo = ?'
        );
        $st->bind_param('s', $ubigeo);
        $st->execute();
        $m = $st->get_result()->fetch_assoc();

        $st = $d->prepare('SELECT estrato, COUNT(*) n FROM manzana WHERE ubigeo = ? GROUP BY estrato ORDER BY estrato');
        $st->bind_param('s', $ubigeo);
        $st->execute();
        $porEstrato = [];
        $resPor = $st->get_result();          // get_result() una sola vez por sentencia
        while ($row = $resPor->fetch_assoc()) {
            $porEstrato[(int)$row['estrato']] = (int)$row['n'];
        }

        // poblacion ponderada por estrato (proxy de NSE)
        $st = $d->prepare('SELECT estrato, COALESCE(SUM(n_pob),0) pob FROM manzana WHERE ubigeo = ? GROUP BY estrato');
        $st->bind_param('s', $ubigeo);
        $st->execute();
        $pobPorEstrato = [];
        $pobTotalEstrato = 0;
        foreach ($st->get_result() as $row) {
            $pobPorEstrato[(int)$row['estrato']] = (int)$row['pob'];
            $pobTotalEstrato += (int)$row['pob'];
        }
        $estratoProm = $pobTotalEstrato > 0
            ? round(array_sum(array_map(fn($e, $p) => $e * $p, array_keys($pobPorEstrato), $pobPorEstrato)) / $pobTotalEstrato, 2)
            : null;

        $st = $d->prepare('SELECT COUNT(*) FROM empresa WHERE ubigeo = ? AND activa = 1');
        $st->bind_param('s', $ubigeo);
        $st->execute();
        $empresas = (int)$st->get_result()->fetch_row()[0];

        $st = $d->prepare(
            'SELECT g.nombre giro, COUNT(*) n FROM empresa e JOIN giro g ON g.id = e.giro_id
             WHERE e.ubigeo = ? AND e.activa = 1 GROUP BY g.nombre ORDER BY n DESC, g.nombre'
        );
        $st->bind_param('s', $ubigeo);
        $st->execute();
        $empresasPorGiro = [];
        foreach ($st->get_result() as $row) {
            $empresasPorGiro[$row['giro']] = (int)$row['n'];
        }

        $st = $d->prepare(
            'SELECT precision_coord, COUNT(*) n FROM empresa
             WHERE ubigeo = ? GROUP BY precision_coord'
        );
        $st->bind_param('s', $ubigeo);
        $st->execute();
        $precision = [];
        foreach ($st->get_result() as $row) {
            $precision[$row['precision_coord'] ?? 'sin_dato'] = (int)$row['n'];
        }

        salida([
            'ok'        => true,
            'distrito'  => castear($distrito, ['poblacion'], ['area_km2', 'ing_prom', 'lon', 'lat']),
            'manzanas'  => [
                'total'        => (int)$m['total'],
                'hogares'      => (int)$m['hogares'],
                'poblacion'    => (int)$m['pob_manzanas'],
                'por_estrato'  => $porEstrato,
                'estrato_prom' => $estratoProm,
                'pip_ok'       => (int)$m['pip_ok'],
                'pip_discrepancia' => (int)$m['pip_discrepancia'],
            ],
            'empresas'  => [
                'total'        => $empresas,
                'por_giro'     => $empresasPorGiro,
                'precision'    => $precision,
            ],
        ]);
    }

    /* -------------------------------------------------------- saturacion */
    case 'saturacion': {
        $idmanzana = param('idmanzana', '/^[0-9A-Za-z]{1,18}$/');
        $rubro     = rubro_param();

        if ($idmanzana !== '') {
            salida(saturacion_manzana($idmanzana, param('secuencia', '/^\d{1,3}$/') ?: '1', $rubro));
            break;
        }

        $ubigeo = ubigeo_param();
        $d = db();

        $st = $d->prepare(
            'SELECT nombre, area_km2, poblacion FROM distrito WHERE ubigeo = ?'
        );
        $st->bind_param('s', $ubigeo);
        $st->execute();
        $dist = $st->get_result()->fetch_assoc();
        if (!$dist) {
            error_api('distrito no encontrado: ' . $ubigeo, 404);
        }

        $st = $d->prepare(
            'SELECT COUNT(*) manzanas,
                    COALESCE(SUM(n_pob),0) pob_manzanas,
                    COALESCE(SUM(n_hogar),0) hogares,
                    COALESCE(SUM(CASE WHEN estrato >= 4 THEN n_pob ELSE 0 END),0) pob_estrato_alto,
                    COALESCE(SUM(CASE WHEN estrato <= 2 THEN n_pob ELSE 0 END),0) pob_estrato_bajo
             FROM manzana WHERE ubigeo = ?'
        );
        $st->bind_param('s', $ubigeo);
        $st->execute();
        $m = $st->get_result()->fetch_assoc();

        $st = $d->prepare('SELECT COUNT(*) FROM empresa WHERE ubigeo = ? AND activa = 1');
        $st->bind_param('s', $ubigeo);
        $st->execute();
        $empresas = (int)$st->get_result()->fetch_row()[0];

        $area = round((float)$dist['area_km2'], 2);
        $r = fn(float $n): float => $area > 0 ? round($n / $area, 2) : 0.0;

        $pobTotal = (int)$m['pob_manzanas'];
        salida([
            'ok'         => true,
            'ubigeo'     => $ubigeo,
            'nombre'     => $dist['nombre'],
            'area_km2'   => $area,
            'densidad'   => [
                'pob_km2'      => $r((float)$dist['poblacion']),
                'manzanas_km2' => $r((float)$m['manzanas']),
                'empresas_km2' => $r((float)$empresas),
            ],
            'estratos'   => [
                'pob_total'      => $pobTotal,
                'pob_alto_4_5'   => (int)$m['pob_estrato_alto'],
                'pob_bajo_1_2'   => (int)$m['pob_estrato_bajo'],
                'ratio_alto'     => $pobTotal > 0 ? round((int)$m['pob_estrato_alto'] / $pobTotal, 3) : null,
            ],
            'vivienda'   => [
                'hogares'     => (int)$m['hogares'],
                'pob_hogar'   => (int)$m['hogares'] > 0 ? round($pobTotal / (int)$m['hogares'], 2) : null,
            ],
            'empresas'   => $empresas,
        ]);
    }

    /* -------------------------------------------------------------- ficha */
    case 'ficha': {
        $idmanzana = param('idmanzana', '/^[0-9A-Za-z]{1,18}$/');
        if ($idmanzana === '') {
            error_api('falta el parametro idmanzana');
        }
        $rubro = rubro_param();
        if ($rubro !== '' && !in_array($rubro, RUBROS_FICHA, true)) {
            error_api('rubro no valido para la ficha: ' . $rubro . ' (usa los 6 rubros del selector)');
        }
        salida(ficha_manzana($idmanzana, param('secuencia', '/^\d{1,3}$/') ?: '1', $rubro));
    }

    /* --------------------------------------------------------------- uso */
    case 'uso': {
        $d   = db();
        $lat = param('lat', '/^-?\d{1,3}(\.\d+)?$/');
        $lng = param('lng', '/^-?\d{1,3}(\.\d+)?$/');
        $idm = param('idmanzana', '/^[0-9\p{L}-]{1,18}$/u');
        $ubi = param('ubigeo', '/^\d{6}$/');

        $permisos = [
            0 => 'no permitido (uso incompatible)',
            1 => 'permitido condicionado',
            2 => 'permitido pleno',
        ];
        $notas = [
            'capa de permisos: zonificacion vigente de Lima Metropolitana (OGIT, 108.602 poligonos)',
            'uso de suelo por manzana = poligono que contiene el centroide (mayor superficie)',
            'uso_comercio: 0 incompatible · 1 condicionado · 2 pleno; NULL = manzana fuera de la capa',
            'no es una licencia de funcionamiento: es la clase de zonificacion vigente de la MML',
        ];

        // ---------------------------------------------------------- punto
        if ($lat !== '' || $lng !== '') {
            if ($lat === '' || $lng === '') {
                error_api('faltan lat y lng (hay que enviar las dos)');
            }
            $la = (float)$lat;
            $ln = (float)$lng;
            if ($la < -90.0 || $la > 90.0 || $ln < -180.0 || $ln > 180.0) {
                error_api('lat/lng fuera de rango');
            }
            $zona = zona_de_punto($d, $ln, $la);
            $mz   = manzana_de_punto($d, $ln, $la);
            $ind  = null;
            if ($mz !== null) {
                $st = $d->prepare(
                    'SELECT uso, uso_zona, uso_comercio, pob_total, n_locales,
                            locales_por_1000hab, accesibilidad
                       FROM manzana_indicador WHERE manzana_id = ?'
                );
                $st->bind_param('i', $mz['id']);
                $st->execute();
                $f = $st->get_result()->fetch_assoc();
                $st->close();
                if ($f) {
                    $ind = castear($f, ['uso_comercio', 'pob_total', 'n_locales'],
                        ['locales_por_1000hab', 'accesibilidad']);
                    $ind += ['idmanzana' => $mz['idmanzana'], 'ubigeo' => $mz['ubigeo'],
                             'estrato' => $mz['estrato']];
                }
            }
            salida([
                'ok'         => true,
                'modo'       => 'punto',
                'punto'      => ['lng' => round($ln, 7), 'lat' => round($la, 7)],
                'zona'       => $zona,
                'manzana'    => $ind,
                'permiso_comercio' => $zona['comercio'] ?? null,
                'permiso'    => $zona !== null ? ($permisos[$zona['comercio']] ?? null) : null,
                'notas'      => $notas,
            ], 200, 0);
        }

        // ------------------------------------------------------- idmanzana
        if ($idm !== '') {
            $st = $d->prepare(
                'SELECT manzana_id, idmanzana, ubigeo, estrato, uso, uso_zona, uso_comercio,
                        pob_total, n_locales, locales_por_1000hab, accesibilidad
                   FROM manzana_indicador WHERE idmanzana = ?'
            );
            $st->bind_param('s', $idm);
            $st->execute();
            $f = $st->get_result()->fetch_assoc();
            $st->close();
            if (!$f) {
                error_api('manzana no encontrada: ' . $idm, 404);
            }
            $fila = castear($f, ['estrato', 'uso_comercio', 'pob_total', 'n_locales'],
                ['locales_por_1000hab', 'accesibilidad']);
            unset($fila['manzana_id']);
            $zona = null;
            if (($f['uso_zona'] ?? null) !== null) {
                $st = $d->prepare('SELECT uso, comercio, regla FROM uso_zona WHERE zona = ?');
                $clase = (string)$f['uso_zona'];
                $st->bind_param('s', $clase);
                $st->execute();
                $z = $st->get_result()->fetch_row();
                $st->close();
                $zona = [
                    'clase'    => $clase,
                    'uso'      => $z[0] ?? null,
                    'comercio' => $z !== null ? (int)$z[1] : null,
                    'regla'    => $z[2] ?? null,
                ];
            }
            $com = $zona['comercio'] ?? null;
            salida([
                'ok'         => true,
                'modo'       => 'manzana',
                'manzana'    => $fila,
                'zona'       => $zona,
                'permiso_comercio' => $com,
                'permiso'    => $com !== null ? ($permisos[$com] ?? null) : null,
                'notas'      => $notas,
            ], 200, 0);
        }

        // ------------------------------------------------------ agregado
        if ($ubi !== '') {
            existe_distrito($ubi);
        }
        $where = $ubi !== '' ? 'WHERE ubigeo = ?' : '';
        $args  = $ubi !== '' ? [$ubi] : [];
        $tot   = geojson_columna($d,
            "SELECT COUNT(*) manzanas,
                    COALESCE(SUM(uso IS NOT NULL),0) con_uso,
                    COALESCE(SUM(uso_comercio = 0),0) no_permitido,
                    COALESCE(SUM(uso_comercio = 1),0) condicionado,
                    COALESCE(SUM(uso_comercio = 2),0) pleno
             FROM manzana_indicador $where", $args, $ubi !== '' ? 's' : '')[0];
        $porUso = geojson_columna($d,
            "SELECT COALESCE(uso,'sin_zona') uso, uso_comercio, COUNT(*) manzanas
             FROM manzana_indicador $where
             GROUP BY uso, uso_comercio ORDER BY manzanas DESC", $args, $ubi !== '' ? 's' : '');
        $filas  = (int)$tot['manzanas'];
        $conUso = (int)$tot['con_uso'];
        $lista  = [];
        foreach ($porUso as $p) {
            $lista[] = [
                'uso'         => $p['uso'],
                'manzanas'    => (int)$p['manzanas'],
                'comercio'    => $p['uso_comercio'] === null ? null : (int)$p['uso_comercio'],
                'permiso'     => $p['uso_comercio'] === null ? null : ($permisos[(int)$p['uso_comercio']] ?? null),
            ];
        }
        $nClases = (int)$d->query('SELECT COUNT(*) FROM uso_zona')->fetch_row()[0];
        salida([
            'ok'      => true,
            'modo'    => 'resumen',
            'ambito'  => $ubi !== '' ? $ubi : 'Lima Metropolitana',
            'resumen' => castear($tot, ['manzanas', 'con_uso', 'no_permitido', 'condicionado', 'pleno'])
                + ['cobertura_uso' => $filas > 0 ? round($conUso / $filas, 3) : null],
            'por_uso' => $lista,
            'clases_de_zona' => $nClases,
            'notas'   => $notas,
        ]);
    }

    /* -------------------------------------------------------- indicadores */
    case 'indicadores': {
        $ubigeo = param('ubigeo', '/^\d{6}$/');
        if ($ubigeo !== '') {
            existe_distrito($ubigeo);
        }
        $d = db();
        $where = $ubigeo !== '' ? 'WHERE ubigeo = ?' : '';
        $args  = $ubigeo !== '' ? [$ubigeo] : [];
        $tipos = $ubigeo !== '' ? 's' : '';

        $tot = geojson_columna($d,
            "SELECT COUNT(*) manzanas,
                    COALESCE(SUM(tiene_censo),0) con_censo,
                    COALESCE(SUM(pob_total),0) pob,
                    COALESCE(SUM(viviendas),0) viviendas,
                    COALESCE(SUM(n_locales),0) locales,
                    COALESCE(SUM(n_salud),0) anclas_salud,
                    COALESCE(SUM(n_educacion),0) anclas_educacion,
                    COALESCE(SUM(n_transporte),0) anclas_transporte,
                    COALESCE(SUM(n_servicios),0) anclas_servicios,
                    COALESCE(SUM(n_ocio),0) anclas_ocio,
                    COALESCE(SUM(n_deporte),0) anclas_deporte,
                    COALESCE(SUM(n_turismo),0) anclas_turismo,
                    COALESCE(SUM(n_ancla_radio),0) anclas_en_radio,
                    ROUND(AVG(accesibilidad),1) accesibilidad_media,
                    ROUND(AVG(CASE WHEN tiene_censo = 1 THEN idx_calidad_vivienda END), 1) idx_calidad,
                    ROUND(AVG(CASE WHEN tiene_censo = 1 AND area_km2 > 0 THEN pob_densidad_km2 END), 0) densidad_media,
                    COALESCE(SUM(n_educ_radio),0) locales_educ_radio,
                    COALESCE(SUM(alumnos_radio),0) alumnos_radio,
                    COALESCE(SUM(docentes_radio),0) docentes_radio,
                    ROUND(AVG(demanda),1) demanda_media,
                    COALESCE(SUM(uso IS NOT NULL),0) con_uso,
                    COALESCE(SUM(uso_comercio = 0),0) no_permitido,
                    COALESCE(SUM(uso_comercio = 1),0) condicionado,
                    COALESCE(SUM(uso_comercio = 2),0) pleno
             FROM manzana_indicador $where",
            $args, $tipos)[0];

        $porUso = geojson_columna($d,
            "SELECT COALESCE(uso,'sin_zona') uso, uso_comercio, COUNT(*) manzanas
             FROM manzana_indicador $where
             GROUP BY uso, uso_comercio ORDER BY manzanas DESC",
            $args, $tipos);

        $porEstrato = geojson_columna($d,
            "SELECT estrato, COUNT(*) manzanas,
                    COALESCE(SUM(tiene_censo),0) con_censo,
                    COALESCE(SUM(pob_total),0) pob,
                    COALESCE(SUM(n_locales),0) locales,
                    COALESCE(SUM(n_salud),0) anclas_salud,
                    COALESCE(SUM(n_educacion),0) anclas_educacion,
                    COALESCE(SUM(n_transporte),0) anclas_transporte,
                    COALESCE(SUM(n_servicios),0) anclas_servicios,
                    COALESCE(SUM(n_ocio),0) anclas_ocio,
                    COALESCE(SUM(n_deporte),0) anclas_deporte,
                    COALESCE(SUM(n_turismo),0) anclas_turismo,
                    COALESCE(SUM(n_ancla_radio),0) anclas_en_radio,
                    ROUND(AVG(accesibilidad),1) accesibilidad_media,
                    ROUND(AVG(CASE WHEN tiene_censo = 1 THEN idx_calidad_vivienda END), 1) idx_calidad,
                    ROUND(AVG(CASE WHEN tiene_censo = 1 THEN locales_por_1000hab END), 2) locales_1000,
                    COALESCE(SUM(alumnos_radio),0) alumnos_radio,
                    ROUND(AVG(demanda),1) demanda_media
             FROM manzana_indicador $where
             GROUP BY estrato ORDER BY estrato",
            $args, $tipos);

        $est = [];
        foreach ($porEstrato as $e) {
            $est[] = castear($e, ['estrato', 'manzanas', 'con_censo', 'pob', 'locales', 'anclas_salud',
                'anclas_educacion', 'anclas_transporte', 'anclas_servicios',
                'anclas_ocio', 'anclas_deporte', 'anclas_turismo', 'anclas_en_radio', 'alumnos_radio'],
                ['idx_calidad', 'locales_1000', 'accesibilidad_media', 'demanda_media']);
        }
        $tot = castear($tot, ['manzanas', 'con_censo', 'pob', 'viviendas', 'locales',
            'anclas_salud', 'anclas_educacion', 'anclas_transporte', 'anclas_servicios',
            'anclas_ocio', 'anclas_deporte', 'anclas_turismo', 'anclas_en_radio',
            'locales_educ_radio', 'alumnos_radio', 'docentes_radio',
            'con_uso', 'no_permitido', 'condicionado', 'pleno'],
            ['idx_calidad', 'densidad_media', 'accesibilidad_media', 'demanda_media']);
        $manzanas = (int)$tot['manzanas'];
        $conCenso = (int)$tot['con_censo'];
        $permisos = [
            0 => 'no permitido (uso incompatible)', 1 => 'permitido condicionado', 2 => 'permitido pleno',
        ];
        $uso = [];
        foreach ($porUso as $p) {
            $com = $p['uso_comercio'] === null ? null : (int)$p['uso_comercio'];
            $uso[] = ['uso' => $p['uso'], 'manzanas' => (int)$p['manzanas'],
                      'comercio' => $com, 'permiso' => $com === null ? null : $permisos[$com]];
        }

        salida([
            'ok'          => true,
            'ambito'      => $ubigeo !== '' ? $ubigeo : 'Lima Metropolitana',
            'resumen'     => $tot + [
                'cobertura_censo' => $manzanas > 0 ? round($conCenso / $manzanas, 3) : null,
                'cobertura_uso'   => $manzanas > 0 ? round((int)$tot['con_uso'] / $manzanas, 3) : null,
            ],
            'por_estrato' => $est,
            'por_uso'     => $uso,
            'notas'       => [
                'indicadores calculados por tools/importar.php indicadores (F3)',
                'poblacion y vivienda del CPV 2017; las manzanas sin censo tienen pob_total NULL y tiene_censo = 0',
                'locales asignados por contencion del punto en la manzana',
                '4a dimension: anclas (salud de RENIPRESS; educacion, transporte, servicios, '
                . 'ocio, deporte y turismo de OpenStreetMap) '
                . 'medidas en radio de 500 m del centroide; '
                . 'accesibilidad = percentil 0..100 de n_ancla_radio (anclas en radio), '
                . 'mientras que n_salud, n_educacion, n_transporte, n_servicios, n_ocio, '
                . 'n_deporte y n_turismo son la contencion puntual',
                '4c dimension: demanda cautiva = alumnos/docentes de locales educativos del padron '
                . 'MINEDU completo a <=300 m del centroide (no solo los que faltan en OSM); '
                . 'demanda = percentil 0..100 de alumnos_radio',
                'uso de suelo (capa de permisos): uso, uso_zona y uso_comercio por manzana; '
                . 'comercio 0 no permitido, 1 condicionado, 2 pleno (OGIT, zonificacion vigente 2026)',
            ],
        ]);
        break;
    }

    /* ------------------------------------------------------------ scoring */
    case 'scoring': {
        $scoreRubros = ['cuidado', 'gastronomia', 'alimentos', 'salud', 'financiero', 'automotriz'];
        $rubro = param('rubro', '/^[a-z0-9_-]+$/');
        if ($rubro !== '' && !in_array($rubro, $scoreRubros, true)) {
            error_api('rubro sin score en el modelo: ' . $rubro . ' (usa ?action=ayuda)');
        }
        $ubigeo = param('ubigeo', '/^\d{6}$/');
        if ($ubigeo !== '') {
            existe_distrito($ubigeo);
        }
        $d = db();

        $where = $ubigeo !== '' ? 'WHERE s.ubigeo = ?' : '';
        $args  = $ubigeo !== '' ? [$ubigeo] : [];
        $tipos = $ubigeo !== '' ? 's' : '';

        $selRubro = $rubro !== ''
            ? ", ROUND(AVG(s.ioc_{$rubro}), 2) ioc_rubro, ROUND(AVG(s.sat_{$rubro}), 3) sat_rubro"
            : '';

        $tot = geojson_columna($d,
            "SELECT COUNT(*) manzanas,
                    COALESCE(SUM(s.confianza = 'alta'),0) conf_alta,
                    ROUND(AVG(s.ioc_base), 1) ioc_prom,
                    ROUND(MIN(s.ioc_base), 1) ioc_min,
                    ROUND(MAX(s.ioc_base), 1) ioc_max,
                    ROUND(STDDEV(s.ioc_base), 1) ioc_desv,
                    ROUND(AVG(s.acc), 1) acc_prom,
                    ROUND(AVG(s.dem), 1) dem_prom
                    {$selRubro}
             FROM manzana_score s $where",
            $args, $tipos)[0];

        $porEstrato = geojson_columna($d,
            "SELECT s.estrato, COUNT(*) manzanas,
                    ROUND(AVG(s.ioc_base),1) ioc_prom,
                    ROUND(AVG(s.acc),1) acc_prom,
                    ROUND(AVG(s.dem),1) dem_prom
                    {$selRubro}
             FROM manzana_score s $where
             GROUP BY s.estrato ORDER BY s.estrato",
            $args, $tipos);

        $est = [];
        foreach ($porEstrato as $e) {
            $est[] = castear($e, ['estrato', 'manzanas'], ['ioc_prom', 'ioc_rubro', 'sat_rubro', 'acc_prom', 'dem_prom']);
        }
        $tot = castear($tot, ['manzanas', 'conf_alta'],
            ['ioc_prom', 'ioc_min', 'ioc_max', 'ioc_desv', 'ioc_rubro', 'sat_rubro', 'acc_prom', 'dem_prom']);

        salida([
            'ok'         => true,
            'ambito'     => $ubigeo !== '' ? $ubigeo : 'Lima Metropolitana',
            'rubro'      => $rubro !== '' ? $rubro : null,
            'resumen'    => $tot,
            'por_estrato'=> $est,
            'notas'      => [
                'ioc_base = 0,35*Mercado + 0,25*NivelSocioeconomico + 0,20*Ecosistema '
                . '+ 0,20*Accesibilidad (componentes en percentil 0-100)',
                'Accesibilidad (acc) = percentil 0..100 de las anclas de servicios a <=500 m del centroide '
                . '(n_ancla_radio; salud RENIPRESS + educacion, transporte, servicios, ocio, '
                . 'deporte y turismo OpenStreetMap)',
                'Demanda (dem) = percentil 0..100 de alumnos de colegios MINEDU a <=300 m del centroide; '
                . 'es poblacion cautiva en horario escolar, no residentes ni flujo peatonal',
                'ioc_<r> = clamp(0..100, ioc_base - 30*sat_<r> + 12*afin_<r>*dem/100); '
                . 'sat_<r> = percentil de competidores ACTIVOS del rubro en la manzana; '
                . 'afin = 1,00 gastronomia · 0,60 cuidado · 0,50 alimentos · 0,35 salud · 0,20 financiero · 0,05 automotriz',
                $rubro !== ''
                    ? "rubro={$rubro}: ioc_{$rubro} aplica la formula anterior"
                    : 'rubro vacio: solo ioc_base, sin ajuste de competencia ni demanda',
                "confianza 'alta' = 71.270 manzanas con censo; 'baja' = sin censo (Ecosistema + Accesibilidad)",
            ],
        ]);
        break;
    }

    /* ------------------------------------------------------------ fuentes */
    case 'fuentes': {
        $d = db();
        $fuentes = $d->query(
            "SELECT id, clave, nombre, organizacion, licencia, referencia, fichero,
                    tamano_bytes, filas, estado, fecha_ingesta, notas
             FROM fuente ORDER BY estado = 'ok' DESC, clave"
        )->fetch_all(MYSQLI_ASSOC);
        $fuentes = array_map(
            static fn($f) => castear($f, ['id', 'tamano_bytes', 'filas'], []),
            $fuentes
        );
        $dic = $d->query(
            'SELECT d.tabla, d.columna, d.tipo, d.descripcion, d.unidad, d.categoria,
                    d.visible_ui, f.clave AS fuente
             FROM diccionario d LEFT JOIN fuente f ON f.id = d.fuente_id
             ORDER BY d.tabla, d.columna'
        )->fetch_all(MYSQLI_ASSOC);
        $porTabla = [];
        $porCategoria = [];
        $porTipo = [];
        foreach ($dic as $c) {
            $porTabla[$c['tabla']][] = [
                'columna'    => $c['columna'],
                'tipo'       => $c['tipo'],
                'descripcion'=> $c['descripcion'],
                'unidad'     => $c['unidad'],
                'categoria'  => $c['categoria'],
                'fuente'     => $c['fuente'],
                'visible_ui' => (int)$c['visible_ui'],
            ];
            $porCategoria[$c['categoria']] = ($porCategoria[$c['categoria']] ?? 0) + 1;
            $porTipo[$c['tipo']] = ($porTipo[$c['tipo']] ?? 0) + 1;
        }
        ksort($porTabla);
        salida([
            'ok'            => true,
            'total_fuentes' => count($fuentes),
            'fuentes'       => $fuentes,
            'total_columnas'=> count($dic),
            'por_categoria' => $porCategoria,
            'por_tipo'      => $porTipo,
            'diccionario'   => $porTabla,
        ]);
    }

    /* ------------------------------------------------------------ minedu */
    case 'minedu': {
        $d = db();
        $ubigeo = param('ubigeo', '/^\d{6}$/');
        $where  = $ubigeo !== '' ? "WHERE m.ubigeo = '$ubigeo'" : '';

        $r = $d->query(
            "SELECT COUNT(*), COALESCE(SUM(m.instituciones),0), COALESCE(SUM(m.alumnos),0),
                    COALESCE(SUM(m.docentes),0), COALESCE(SUM(m.secciones),0),
                    COALESCE(SUM(m.alumnos > 0),0), COALESCE(SUM(m.imputado > 0),0)
             FROM minedu_local m $where"
        );
        if (!$r) {
            error_api('minedu resumen: ' . $d->error, 500);
        }
        $f = $r->fetch_row();

        $porDistrito = $d->query(
            "SELECT m.ubigeo, MAX(d.nombre) AS distrito, COUNT(*) AS locales,
                    SUM(m.alumnos) AS alumnos, SUM(m.docentes) AS docentes
             FROM minedu_local m LEFT JOIN distrito d ON d.ubigeo = m.ubigeo
             $where GROUP BY m.ubigeo ORDER BY alumnos DESC"
        )->fetch_all(MYSQLI_ASSOC);

        $top = $d->query(
            "SELECT m.codlocal, m.nombre, m.ubigeo, m.instituciones, m.alumnos, m.docentes,
                    ST_X(m.geom) AS lng, ST_Y(m.geom) AS lat
             FROM minedu_local m $where ORDER BY m.alumnos DESC LIMIT 10"
        )->fetch_all(MYSQLI_ASSOC);
        $top = array_map(
            static fn($x) => castear($x, ['instituciones', 'alumnos', 'docentes'], ['lng', 'lat']),
            $top
        );
        $porDistrito = array_map(
            static fn($x) => castear($x, ['locales', 'alumnos', 'docentes'], []),
            $porDistrito
        );

        salida([
            'ok'      => true,
            'ambito'  => $ubigeo !== '' ? $ubigeo : 'Lima Metropolitana',
            'resumen' => [
                'locales'        => (int)$f[0],
                'instituciones'  => (int)$f[1],
                'alumnos'        => (int)$f[2],
                'docentes'       => (int)$f[3],
                'secciones'      => (int)$f[4],
                'con_matricula'  => (int)$f[5],
                'imputados'      => (int)$f[6],
            ],
            'por_distrito' => $porDistrito,
            'top_locales'  => $top,
            'notas' => [
                'minedu_local es el padron COMPLETO de locales activos con coordenadas; '
                    . 'ancla (tipo=educacion) solo guarda los que OSM no cubria.',
                'alumnos/docentes vienen de estadistica/talumno y tdocente del API ESCALE, '
                    . 'sumados cuando varios codigos de institucion comparten un mismo local.',
                'es poblacion cautiva en horario escolar, no residentes ni flujo peatonal: '
                    . 'es la capa de la dimension Demanda ya integrada en manzana_indicador (300 m).',
            ],
        ]);
        break;
    }

    default:
        error_api("accion no reconocida: $action (usa ?action=ayuda)", 404);
}
