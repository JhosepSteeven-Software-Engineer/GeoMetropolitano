<?php
declare(strict_types=1);

/**
 * instalar.php — instalador de GeoMetropolitano para hosting (entrega DEVIOZ).
 *
 * Flujo: (1) probar credenciales y crear la base si no existe, (2) importar
 * db/geometropolitano.sql(.gz) por trozos con reanudacion, (3) verificar
 * conteos, escribir config/conexion.php, marcar instalado.lock y
 * autodestruirse. Bloqueado con una clave privada (CLAVE_HASH).
 *
 * Acciones: JSON por body (tambien acepta $_POST/$_GET).
 */

session_start();
set_time_limit(300);
ini_set('display_errors', '0');
error_reporting(E_ALL);

/* Clave privada de instalacion: cambiar con `php tools/clave.php "nueva"`. */
const CLAVE_HASH = '$2y$10$vhUMS.9GzWo.tM2yRC8TD.9//TcJ/pcRq325t5PXc9g9uInzkt.8G';
/** Tamaño maximo de sentencias SQL procesadas por peticion AJAX. */
const BLOQUE_IMPORT = 3145728;
/** Tablas que deben existir con filas antes de dar por buena la importacion. */
const TABLAS_CRITICAS = ['distrito', 'manzana', 'empresa'];

$_SESSION['tok'] ??= bin2hex(random_bytes(16));

/* ------------------------------------------------------------ respuestas */

function json_out(array $datos, int $cod = 200): never
{
    http_response_code($cod);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/** Cuerpo de la peticion: JSON preferido, con respaldo en POST/GET. */
function cuerpo(): array
{
    static $c = null;
    if ($c !== null) {
        return $c;
    }
    $c = [];
    $raw = file_get_contents('php://input');
    if (is_string($raw) && $raw !== '') {
        $j = json_decode($raw, true);
        if (is_array($j)) {
            $c = $j;
        }
    }
    if (!$c && !empty($_POST)) {
        $c = $_POST;
    } elseif (!$c && !empty($_GET)) {
        $c = $_GET;
    }
    return $c;
}

function tok_ok(array $p): bool
{
    return is_string($p['tok'] ?? null) && hash_equals($_SESSION['tok'], $p['tok']);
}

/** Credenciales validas de esta instalacion (guardadas por accion=probar). */
function credenciales(): ?array
{
    $c = $_SESSION['instal'] ?? null;
    return is_array($c) ? $c : null;
}

function conectar(array $cred): mysqli|false
{
    // PHP 8.1+ convierte los errores de mysqli en excepciones: este instalador
    // trabaja con el estilo query()/select_db() === false (y debe responder
    // JSON, nunca un fatal), asi que se desactiva ese modo en cada proceso.
    mysqli_report(MYSQLI_REPORT_OFF);
    $d = @new mysqli($cred['host'], $cred['usuario'], $cred['clave'], '', (int)$cred['puerto']);
    return $d->connect_error ? false : $d;
}

/** Fichero SQL de datos: .gz primero, luego .sql; en db/ y en la raiz. */
function fichero_sql(): ?string
{
    foreach (['db/geometropolitano.sql.gz', 'db/geometropolitano.sql',
              'geometropolitano.sql.gz', 'geometropolitano.sql'] as $f) {
        if (is_file(__DIR__ . '/' . $f)) {
            return $f;
        }
    }
    return null;
}

function progreso_archivo(array $cred): string
{
    $id = substr(md5($cred['host'] . '|' . $cred['puerto'] . '|' . $cred['base']
        . '|' . $cred['usuario']), 0, 12);
    return __DIR__ . '/config/.import_' . $id . '.json';
}

function progreso_leer(array $cred): array
{
    $f = progreso_archivo($cred);
    if (is_file($f)) {
        $j = json_decode((string)file_get_contents($f), true);
        if (is_array($j)) {
            return $j;
        }
    }
    return [];
}

function progreso_guardar(array $cred, array $p): bool
{
    // fusiona con lo ya guardado (total, tablas...) para no repetirlo en cada escritura
    $f = progreso_archivo($cred);
    return file_put_contents($f,
        json_encode(array_merge(progreso_leer($cred), $p), JSON_UNESCAPED_SLASHES),
        LOCK_EX) !== false;
}

/** Borra este fichero (autodestruccion tras instalar bien). */
function autodestruir(): bool
{
    @chmod(__FILE__, 0644);
    @unlink(__FILE__);
    return !is_file(__FILE__);
}

/* ------------------------------------------- lectura del SQL por trozos */

function sql_abrir(string $ruta): array
{
    $gz = str_ends_with($ruta, '.gz');
    $h = $gz ? gzopen($ruta, 'rb') : fopen($ruta, 'rb');
    return $h === false ? [] : ['h' => $h, 'gz' => $gz, 'ruta' => $ruta,
        'bytes' => (int)filesize($ruta)];
}

function sql_seek(array $s, int $off): bool
{
    return $s['gz'] ? gzseek($s['h'], $off) === 0 : fseek($s['h'], $off) === 0;
}

function sql_tell(array $s): int
{
    return (int)($s['gz'] ? gztell($s['h']) : ftell($s['h']));
}

function sql_leer(array $s, int $n): string
{
    $b = $s['gz'] ? gzread($s['h'], $n) : fread($s['h'], $n);
    return $b === false ? '' : $b;
}

function sql_cerrar(array $s): void
{
    $s['gz'] ? gzclose($s['h']) : fclose($s['h']);
}

/** Buffer no consumido del parser: compartido con sql_siguiente() para que
 *  importar() pueda saber la posicion EXACTA de la proxima sentencia
 *  (gztell incluye lo leido de mas; restarle el pendiente lo deja exacto). */
function &sql_pend(): string
{
    static $p = '';
    return $p;
}

/**
 * Devuelve la siguiente sentencia desde la posicion actual y deja en $sig la
 * posicion exacta en la que empieza la siguiente (para guardar el progreso y
 * que la reanudacion sea exacta). El buffer leido de mas persiste en el
 * estatico compartido $pend entre llamadas del mismo proceso; en cada
 * peticion AJAX el proceso PHP es nuevo y $pend arranca vacio.
 *
 * Corta respetando comillas simples/dobles, backticks y comentarios, asi que
 * cualquier contenido de datos (incluso con ";" dentro) queda integro.
 */
function sql_siguiente(array $s, int &$sig): ?string
{
    $pend = &sql_pend();
    $i = 0;          // exploracion sobre $pend: NUNCA se reinicia al leer mas
    $estado = 0;      // 0 exterior · 39 ' · 34 " · 96 ` · 4 comentario /* · 5 --/#
    $eof = false;

    while (true) {
        $len = strlen($pend);
        // margen de3 bytes: las ramas / * · - - · \ y comillas miran adelante
        // (i+1, i+2); asi nunca se decide en el borde de un trozo leido.
        $fin = $eof ? $len : max($i, $len - 3);
        while ($i < $fin) {
            $c = $pend[$i];
            if ($estado === 0) {
                if ($c === ';') {
                    $sent = substr($pend, 0, $i + 1);
                    $pend = substr($pend, $i + 1);
                    $sig = sql_tell($s) - strlen($pend);
                    return $sent;
                }
                if ($c === "'" || $c === '"' || $c === '`') {
                    $estado = ord($c);
                } elseif ($c === '/' && ($pend[$i + 1] ?? '') === '*') {
                    $estado = 4; $i++;
                } elseif ($c === '#') {
                    $estado = 5;
                } elseif ($c === '-' && ($pend[$i + 1] ?? '') === '-'
                          && preg_match('/\s/', $pend[$i + 2] ?? ' ')) {
                    $estado = 5; $i += 2;
                }
            } elseif ($estado === 4) {
                if ($c === '*' && ($pend[$i + 1] ?? '') === '/') { $estado = 0; $i++; }
            } elseif ($estado === 5) {
                if ($c === "\n") { $estado = 0; }
            } elseif ($c === '\\') {
                $i++; // escapado (p. ej. \') : salta el siguiente caracter
            } elseif (ord($c) === $estado) {
                // comilla simple: '' cierra y reabre; cualquier otra repite
                $siguiente = $pend[$i + 1] ?? '';
                if ($estado === 39 && $siguiente === "'") { $i++; }
                else { $estado = 0; }
            }
            $i++;
        }
        if ($eof) {
            $resto = trim(substr($pend, $i));
            $pend = '';
            $sig = $s['bytes'];
            return $resto === '' ? null : $resto . ';';
        }
        $b = sql_leer($s, 262144);
        if ($b === '') { $eof = true; } else { $pend .= $b; }
    }
}

/* ------------------------------------------------------------- pantallas */

function html_pagina(string $cuerpo, int $cod = 200): never
{
    http_response_code($cod);
    header('Content-Type: text/html; charset=utf-8');
    echo $cuerpo;
    exit;
}

$LOCK = __DIR__ . '/instalado.lock';
$yaInstalado = is_file($LOCK);
$accion = (string)(cuerpo()['accion'] ?? '');

if ($accion !== '') {
    if ($yaInstalado) {
        json_out(['ok' => false,
            'error' => 'ya instalado: borra instalado.lock y config/conexion.php '
                . 'si quieres volver a ejecutar el instalador'], 410);
    }

    switch ($accion) {

        /* --------------------------------------------- 1. probar y preparar */
        case 'probar': {
            $p = cuerpo();
            if (!tok_ok($p)) {
                json_out(['ok' => false, 'error' => 'token invalido: recarga la pagina'], 403);
            }
            $clave = (string)($p['clave_privada'] ?? '');
            if (!password_verify($clave, CLAVE_HASH)) {
                json_out(['ok' => false, 'error' => 'clave privada incorrecta'], 403);
            }
            $cred = [
                'host'     => trim((string)($p['host'] ?? 'localhost')),
                'puerto'   => (int)($p['puerto'] ?? 3306),
                'base'     => trim((string)($p['base'] ?? '')),
                'usuario'  => trim((string)($p['usuario'] ?? '')),
                'clave'    => (string)($p['clave'] ?? ''),
                'url'      => rtrim(trim((string)($p['url'] ?? '')), '/'),
            ];
            if ($cred['host'] === '' || $cred['base'] === '' || $cred['usuario'] === '') {
                json_out(['ok' => false, 'error' => 'host, base y usuario son obligatorios'], 400);
            }
            if (!preg_match('/^[A-Za-z0-9_]+$/', $cred['base'])) {
                json_out(['ok' => false, 'error' => 'nombre de base invalido (solo letras, numeros y _)'], 400);
            }
            $ruta = fichero_sql();
            if ($ruta === null) {
                json_out(['ok' => false,
                    'error' => 'falta db/geometropolitano.sql(.gz): subelo junto al proyecto'], 422);
            }
            $d = conectar($cred);
            if ($d === false) {
                json_out(['ok' => false, 'error' => 'conexion fallida: ' . mysqli_connect_error()], 500);
            }
            if (!$d->select_db($cred['base'])) {
                if (!$d->query('CREATE DATABASE IF NOT EXISTS `' . $cred['base']
                    . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')) {
                    json_out(['ok' => false, 'error' => 'no existe la base y no se pudo crear: '
                        . $d->error . ' (creala en el panel del hosting)'], 500);
                }
                if (!$d->select_db($cred['base'])) {
                    json_out(['ok' => false, 'error' => 'no se pudo usar la base "' . $cred['base']
                        . '": ' . $d->error], 500);
                }
            }
            $tablas = [];
            $r = $d->query('SHOW TABLES');
            while ($r && $f = $r->fetch_row()) {
                $tablas[] = (string)$f[0];
            }
            if ($tablas) {
                json_out(['ok' => false,
                    'error' => 'la base "' . $cred['base'] . '" ya contiene '
                        . count($tablas) . ' tabla(s): no se sobrescriben datos. '
                        . 'Usa una base vacia o borrala antes de instalar.'], 409);
            }
            if (!is_writable(__DIR__ . '/config')) {
                json_out(['ok' => false,
                    'error' => 'la carpeta config/ no es escribible para PHP: dale permisos de '
                        . 'escritura (hosting: el dueño de los archivos es tu usuario de PHP; '
                        . 'local: chmod o+w config)'], 500);
            }
            $_SESSION['instal'] = $cred;
            // Total para la barra: gztell (y por tanto el avance) esta en datos
            // DESCOMPRIMIDOS, asi que en .gz hay que medirlos una sola vez aqui.
            $total = 0;
            $s = sql_abrir(__DIR__ . '/' . $ruta);
            if ($s) {
                if ($s['gz']) {
                    while ($total < 1073741824
                            && ($b = sql_leer($s, 8388608)) !== '') {
                        $total += strlen($b);
                    }
                } else {
                    $total = (int)filesize(__DIR__ . '/' . $ruta);
                }
                sql_cerrar($s);
            }
            if ($total <= 0) {
                json_out(['ok' => false,
                    'error' => 'no se pudo leer ' . basename($ruta) . ' (fichero vacio o corrupto)'], 422);
            }
            if (!progreso_guardar($cred, ['base' => 0, 'saltar' => 0, 'fin' => false,
                'tablas' => [], 'pos' => 0, 'total' => $total])) {
                json_out(['ok' => false,
                    'error' => 'no se pudo crear el fichero de progreso en config/ (permisos)'], 500);
            }
            json_out(['ok' => true, 'servidor' => $d->server_info, 'bytes' => $total,
                'sql' => ['nombre' => basename($ruta), 'bytes' => (int)filesize(__DIR__ . '/' . $ruta)]]);
        }

        /* ------------------------------------------------- 2. importar por trozos */
        case 'importar': {
            $p = cuerpo();
            if (!tok_ok($p) || ($cred = credenciales()) === null) {
                json_out(['ok' => false, 'error' => 'sin credenciales: vuelve al paso 1'], 403);
            }
            $ruta = fichero_sql();
            $s = $ruta !== null ? sql_abrir(__DIR__ . '/' . $ruta) : [];
            if (!$s) {
                json_out(['ok' => false, 'error' => 'no se pudo abrir ' . (string)$ruta], 500);
            }
            $prog = progreso_leer($cred);
            // Reanudacion por base + sentencias: la base es la posicion del stream
            // al INICIO de la peticion (aqui el buffer esta vacio, asi que es
            // exacta tambien en .gz). Las sentencias ya ejecutadas desde la base
            // se re-parsean y se saltan sin ejecutar: reintento idempotente.
            $base = (int)($prog['base'] ?? 0);
            $saltar = (int)($prog['saltar'] ?? 0);
            $total = (int)($prog['total'] ?? 0);
            if ($total <= 0 && $s['gz']) {
                // progreso sin total (primera vez o version anterior): medirlo aqui,
                // una sola vez, desde el principio del fichero
                while ($total < 1073741824 && ($b = sql_leer($s, 8388608)) !== '') {
                    $total += strlen($b);
                }
                progreso_guardar($cred, ['total' => $total]);
                sql_seek($s, 0);
            }
            $tablas = is_array($prog['tablas'] ?? null) ? $prog['tablas'] : [];
            if (!sql_seek($s, $base)) {
                json_out(['ok' => false, 'error' => 'no se pudo posicionar en el fichero'], 500);
            }

            $d = conectar($cred);
            if ($d === false || !$d->select_db($cred['base'])) {
                json_out(['ok' => false, 'error' => 'conexion perdida: ' . mysqli_connect_error()], 500);
            }
            // cada peticion abre su propia conexion: hay que reponer aqui los
            // SET del dump (foreign_key_checks=0), o los CREATE/INSERT con FK
            // fuera de orden fallarian en el segundo trozo.
            $d->query("SET NAMES utf8mb4");
            $d->query("SET FOREIGN_KEY_CHECKS=0");
            $d->query("SET UNIQUE_CHECKS=0");

            $ejecutado = 0;
            $vistas = 0;   // sentencias parseadas desde la base (saltadas + ejecutadas)
            $enviadas = 0;
            $error = null;
            $fin = false;
            $sig = $base;
            while ($ejecutado < BLOQUE_IMPORT) {
                $sent = sql_siguiente($s, $sig);
                if ($sent === null) {
                    $fin = true;
                    break;
                }
                if ($vistas < $saltar) {
                    $vistas++;            // ya ejecutada en una peticion anterior
                    continue;
                }
                // el dump cierra restaurando variables de sesion (@OLD_*) que solo
                // existen en la primera conexion; no tocan datos y finalizar()
                // repone foreign_key_checks/unique_checks explicitamente
                $restaura = preg_match('/^\s*(?:\/\*!\d+\s*)?SET\s+[A-Za-z0-9_]+\s*=\s*@OLD_/i',
                    $sent) === 1;
                if (!$restaura && $d->query($sent) === false) {
                    $error = 'fallo al importar (sentencia ' . $vistas . '): ' . $d->error
                        . ' :: ' . substr(preg_replace('/\s+/', ' ', $sent), 0, 160);
                    break;
                }
                $vistas++;
                $saltar = $vistas;        // solo avanza tras ejecutar bien
                $ejecutado += strlen($sent);
                $enviadas++;
                if (preg_match('/^\s*\/\*!\s*\d+\s+CREATE TABLE(?: IF NOT EXISTS)?\s+`?(\w+)`?/i',
                        $sent, $m)
                    || preg_match('/^\s*CREATE TABLE(?: IF NOT EXISTS)?\s+`?(\w+)`?/i', $sent, $m)) {
                    $tablas[] = $m[1];
                }
                progreso_guardar($cred, ['base' => $base, 'saltar' => $saltar, 'fin' => false,
                    'tablas' => array_values(array_unique($tablas)), 'pos' => (int)sql_tell($s)]);
            }
            // posicion EXACTA de la proxima sentencia: gztell (en datos
            // descomprimidos) menos lo leido de mas que sigue en el buffer
            $pos = (int)sql_tell($s) - strlen(sql_pend());
            sql_cerrar($s);

            if ($error !== null) {
                // el progreso intermedio de esta peticion quedo en base de apertura
                // + sentencias ejecutadas: el reintento repite solo las pendientes
                json_out(['ok' => false, 'error' => $error], 500);
            }
            // salida limpia: la siguiente peticion arranca aqui, sin re-parsear
            progreso_guardar($cred, ['base' => $pos, 'saltar' => 0, 'fin' => $fin,
                'tablas' => array_values(array_unique($tablas)), 'pos' => $pos]);
            json_out(['ok' => true, 'fin' => $fin, 'offset' => $pos, 'bytes' => $total,
                'pct' => $total > 0 ? (int)min(100, floor($pos * 100 / $total)) : 0,
                'sentencias' => $enviadas,
                'tablas' => array_values(array_unique($tablas))]);
        }

        /* ------------------------------------------------------ 3. finalizar */
        case 'finalizar': {
            $p = cuerpo();
            if (!tok_ok($p) || ($cred = credenciales()) === null) {
                json_out(['ok' => false, 'error' => 'sin credenciales: vuelve al paso 1'], 403);
            }
            $prog = progreso_leer($cred);
            if (($prog['fin'] ?? false) !== true) {
                json_out(['ok' => false,
                    'error' => 'la importacion esta incompleta: vuelve a pulsar "Importar" '
                        . '(el progreso se conserva)'], 409);
            }
            $esperadas = is_array($prog['tablas'] ?? null) ? $prog['tablas'] : [];
            if (!$esperadas) {
                json_out(['ok' => false, 'error' => 'no se registro ninguna tabla importada'], 500);
            }
            $d = conectar($cred);
            if ($d === false || !$d->select_db($cred['base'])) {
                json_out(['ok' => false, 'error' => 'conexion perdida: ' . mysqli_connect_error()], 500);
            }
            $d->query("SET NAMES utf8mb4");
            // restaura lo que cada trozo de import tenia a cero
            $d->query("SET FOREIGN_KEY_CHECKS=1");
            $d->query("SET UNIQUE_CHECKS=1");
            $conteos = [];
            $faltan = [];
            foreach ($esperadas as $t) {
                if (!preg_match('/^\w+$/', $t)) { continue; }
                $r = $d->query('SELECT COUNT(*) FROM `' . $t . '`');
                if ($r === false) { $faltan[] = $t; continue; }
                $conteos[$t] = (int)$r->fetch_row()[0];
            }
            foreach (TABLAS_CRITICAS as $t) {
                if (!isset($conteos[$t]) || $conteos[$t] <= 0) {
                    $faltan[] = $t;
                }
            }
            if ($faltan) {
                json_out(['ok' => false,
                    'error' => 'faltan tablas o filas: ' . implode(', ', array_unique($faltan))], 500);
            }

            // config/conexion.php: la app (api/, index) lo lee con require
            $cfg = "<?php\n"
                . "// Generado por instalar.php el " . date('Y-m-d H:i:s') . ".\n"
                . "// Credenciales de la BD: no se versiona (.gitignore) ni se sirve por HTTP.\n"
                . "return [\n"
                . "    'host'     => " . var_export($cred['host'], true) . ",\n"
                . "    'puerto'   => " . var_export((int)$cred['puerto'], true) . ",\n"
                . "    'base'     => " . var_export($cred['base'], true) . ",\n"
                . "    'usuario'  => " . var_export($cred['usuario'], true) . ",\n"
                . "    'clave'    => " . var_export($cred['clave'], true) . ",\n"
                . "    'url'      => " . var_export($cred['url'], true) . ",\n"
                . "];\n";
            if (file_put_contents(__DIR__ . '/config/conexion.php', $cfg) === false) {
                json_out(['ok' => false,
                    'error' => 'no se pudo escribir config/conexion.php (permisos)'], 500);
            }
            @chmod(__DIR__ . '/config/conexion.php', 0640);

            if (file_put_contents($LOCK, json_encode([
                    'instalado' => date(DATE_ATOM),
                    'base'      => $cred['base'],
                    'servidor'  => $d->server_info,
                    'conteos'   => $conteos,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false) {
                json_out(['ok' => false, 'error' => 'no se pudo escribir instalado.lock'], 500);
            }
            @unlink(progreso_archivo($cred));
            $autodest = autodestruir();

            json_out(['ok' => true, 'conteos' => $conteos, 'base' => $cred['base'],
                'servidor' => $d->server_info, 'autodestruccion' => $autodest]);
        }

        /* --------------------------------------------------------- estado */
        case 'estado': {
            $p = cuerpo();
            json_out(['ok' => true, 'instalado' => false, 'tok_ok' => tok_ok($p),
                'sql' => fichero_sql()]);
        }

        default:
            json_out(['ok' => false, 'error' => 'accion desconocida: ' . $accion], 400);
    }
}

/* El instalador ya corrio: pantalla informativa en vez del formulario. */
if ($yaInstalado) {
    $j = json_decode((string)file_get_contents($LOCK), true);
    $cuando = is_array($j) && isset($j['instalado']) ? (string)$j['instalado'] : '';
    $baseLock = is_array($j) && isset($j['base']) ? (string)$j['base'] : '';
    html_pagina(<<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta name="robots" content="noindex, nofollow" />
<title>Ya instalado · GeoMetropolitano</title>
<style>
  :root { --accent:#e43540; --ink:#2c313f; --muted:#6b7684; --line:#e3e6ea;
          --bg:#fafaf8; --card:#ffffff; --ok:#1c8a4a; --bad:#c11f2a; }
  * { box-sizing:border-box; margin:0; padding:0; }
  body { font-family:"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;
         background:var(--bg); color:var(--ink); min-height:100vh;
         display:flex; align-items:flex-start; justify-content:center; padding:48px 16px; }
  .card { width:100%; max-width:560px; background:var(--card); border-radius:12px;
          box-shadow:0 12px 30px rgba(20,26,38,.18); overflow:hidden; }
  .head { background:var(--ink); color:#fff; padding:22px 26px; display:flex;
          align-items:center; gap:12px; }
  .mark { background:var(--accent); font-weight:700; border-radius:8px;
          padding:6px 9px; letter-spacing:.5px; }
  .head h1 { font-size:17px; font-weight:600; }
  .head small { display:block; color:#a8b1bd; font-weight:400; font-size:12px; }
  .body { padding:24px 26px 26px; display:grid; gap:14px; font-size:14px; line-height:1.6; }
  .ok  { background:#eaf7ef; color:var(--ok); border:1px solid #bfe6cd; border-radius:8px;
         padding:10px 12px; font-size:13px; line-height:1.5; }
  code { background:#f1f3f5; border-radius:4px; padding:1px 5px; font-size:12.5px; }
  a.btn { display:inline-block; background:var(--accent); color:#fff; text-decoration:none;
          border-radius:8px; padding:11px 16px; font-size:14px; font-weight:600; }
</style>
</head>
<body><div class="card">
  <div class="head">
    <span class="mark">GM</span>
    <span><h1>GeoMetropolitano · ya instalado</h1><small>Lima Metropolitana</small></span>
  </div>
  <div class="body">
    <div class="ok">Este sitio ya tiene su base de datos montada: no hace falta
      (ni se permite) volver a instalar sobre datos existentes.</div>
    <div>Instalado {$cuando} &middot; base <code>{$baseLock}</code></div>
    <div>Si necesitas reinstalar, borra <code>instalado.lock</code>,
      <code>config/conexion.php</code> y la base de datos, y vuelve a subir
      <code>instalar.php</code>.</div>
    <div><a class="btn" href="index.html">Abrir GeoMetropolitano</a></div>
  </div>
</div>
</body>
</html>
HTML);
}

/* ------------------------------------------------------- pantalla (GET) */

$tok = $_SESSION['tok'];
$sql = fichero_sql();
$notaSql = $sql !== null
    ? 'SQL detectado: <code>' . htmlspecialchars($sql) . '</code> ('
      . sprintf('%.1f', filesize(__DIR__ . '/' . $sql) / 1048576) . ' MB)'
    : '⚠ No se encuentra <code>db/geometropolitano.sql(.gz)</code>: sube el dump junto al instalador.';

html_pagina(<<<HTML
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta name="robots" content="noindex, nofollow" />
<title>Instalacion · GeoMetropolitano</title>
<style>
  :root { --accent:#e43540; --ink:#2c313f; --muted:#6b7684; --line:#e3e6ea;
          --bg:#fafaf8; --card:#ffffff; --ok:#1c8a4a; --bad:#c11f2a; }
  * { box-sizing:border-box; margin:0; padding:0; }
  body { font-family:"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;
         background:var(--bg); color:var(--ink); min-height:100vh;
         display:flex; align-items:flex-start; justify-content:center; padding:48px 16px; }
  .card { width:100%; max-width:560px; background:var(--card); border-radius:12px;
          box-shadow:0 12px 30px rgba(20,26,38,.18); overflow:hidden; }
  .head { background:var(--ink); color:#fff; padding:22px 26px; display:flex;
          align-items:center; gap:12px; }
  .mark { background:var(--accent); font-weight:700; border-radius:8px;
          padding:6px 9px; letter-spacing:.5px; }
  .head h1 { font-size:17px; font-weight:600; }
  .head small { display:block; color:#a8b1bd; font-weight:400; font-size:12px; }
  form { padding:24px 26px 26px; display:grid; gap:14px; }
  .fila { display:grid; grid-template-columns:1fr 110px; gap:12px; }
  label { display:block; font-size:12px; font-weight:600; color:var(--muted);
          margin-bottom:5px; text-transform:uppercase; letter-spacing:.4px; }
  input { width:100%; padding:10px 12px; border:1px solid var(--line); border-radius:8px;
          font-size:14px; font-family:inherit; background:#fff; color:var(--ink); }
  input:focus { outline:none; border-color:var(--accent); }
  .btn { border:0; border-radius:8px; padding:12px 16px; font-size:14px; font-weight:600;
         cursor:pointer; font-family:inherit; }
  .btn-p { background:var(--accent); color:#fff; }
  .btn-p:hover { filter:brightness(.94); }
  .btn-g { background:#eef0f3; color:var(--ink); }
  .btn:disabled { opacity:.55; cursor:not-allowed; }
  .nota { font-size:12.5px; color:var(--muted); line-height:1.55; }
  .err { background:#fdeced; color:var(--bad); border:1px solid #f3c3c7; border-radius:8px;
         padding:10px 12px; font-size:13px; line-height:1.5; display:none; }
  .ok  { background:#eaf7ef; color:var(--ok); border:1px solid #bfe6cd; border-radius:8px;
         padding:10px 12px; font-size:13px; line-height:1.5; display:none; }
  .barra { height:10px; background:#eef0f3; border-radius:99px; overflow:hidden; }
  .barra i { display:block; height:100%; width:0; background:var(--accent);
             transition:width .25s ease; }
  .prog { font-size:12.5px; color:var(--muted); display:flex; justify-content:space-between; }
  hr { border:0; border-top:1px solid var(--line); margin:4px 0; }
  .hito { font-size:13px; color:var(--ink); display:none; }
  .hito b { color:var(--ok); }
  code { background:#f1f3f5; border-radius:4px; padding:1px 5px; font-size:12.5px; }
</style>
</head>
<body><div class="card">
  <div class="head">
    <span class="mark">GM</span>
    <span><h1>GeoMetropolitano · instalacion</h1><small>Lima Metropolitana</small></span>
  </div>
  <form id="f" autocomplete="off">
    <div class="nota">Introduce la <b>clave privada</b> de instalacion y los datos de la base de
      datos MySQL del hosting. La base debe estar <b>vacia</b>: este instalador nunca
      sobrescribe datos existentes.</div>

    <div><label for="clave_privada">Clave privada</label>
      <input id="clave_privada" name="clave_privada" type="password" required /></div>

    <div class="fila">
      <div><label for="host">Servidor MySQL (host)</label>
        <input id="host" name="host" value="localhost" required /></div>
      <div><label for="puerto">Puerto</label>
        <input id="puerto" name="puerto" value="3306" inputmode="numeric" /></div>
    </div>

    <div><label for="base">Base de datos</label>
      <input id="base" name="base" placeholder="u123456789_geometropolitano" required /></div>

    <div class="fila">
      <div><label for="usuario">Usuario MySQL</label>
        <input id="usuario" name="usuario" required /></div>
      <div><label for="clave">Contrasena</label>
        <input id="clave" name="clave" type="password" /></div>
    </div>

    <div><label for="url">URL publica del sitio</label>
      <input id="url" name="url" placeholder="https://devioz.com/GeoMetropolitano" /></div>

    <div class="prog" id="prog" hidden><span id="progTxt">Preparando...</span>
      <span id="progPct">0%</span></div>
    <div class="barra" id="barra" hidden><i id="barraFill"></i></div>

    <div class="err" id="err"></div>
    <div class="ok" id="ok"></div>
    <div class="hito" id="hito"></div>

    <hr />
    <button class="btn btn-p" id="btn1" type="submit">1 · Comprobar y preparar</button>
    <button class="btn btn-g" id="btn2" type="button" disabled>2 · Importar base de datos</button>
    <button class="btn btn-g" id="btn3" type="button" disabled>3 · Finalizar instalacion</button>

    <div class="nota">{$notaSql}</div>
    <input type="hidden" id="tok" value="{$tok}" />
  </form>
</div>
<script>
(function () {
  "use strict";
  var f = document.getElementById("f"), tok = document.getElementById("tok").value;
  var err = document.getElementById("err"), ok = document.getElementById("ok");
  var hito = document.getElementById("hito");
  var prog = document.getElementById("prog"), barra = document.getElementById("barra");
  var fill = document.getElementById("barraFill"), txt = document.getElementById("progTxt");
  var pct = document.getElementById("progPct");
  var b1 = document.getElementById("btn1"), b2 = document.getElementById("btn2");
  var b3 = document.getElementById("btn3");
  var cred = null, total = 0;

  function msg(el, s) { el.textContent = s; el.style.display = s ? "block" : "none"; }
  function datos() {
    return {
      tok: tok,
      clave_privada: f.clave_privada.value,
      host: f.host.value, puerto: f.puerto.value, base: f.base.value,
      usuario: f.usuario.value, clave: f.clave.value, url: f.url.value
    };
  }
  function llamada(accion, extra) {
    var cuerpo = Object.assign({ accion: accion }, extra);
    return fetch("instalar.php", { method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(cuerpo) }).then(function (r) {
      return r.json().then(function (j) { return j; });
    });
  }

  f.addEventListener("submit", function (e) {
    e.preventDefault(); msg(err, ""); msg(ok, "");
    b1.disabled = true; b1.textContent = "Comprobando...";
    llamada("probar", datos()).then(function (j) {
      b1.disabled = false; b1.textContent = "1 · Comprobar y preparar";
      if (!j.ok) { msg(err, j.error || "error desconocido"); return; }
      cred = j.sql; total = j.bytes;
      msg(ok, "Conexion correcta (" + j.servidor + "). SQL: " + j.sql.nombre
        + " - " + (j.sql.bytes / 1048576).toFixed(1) + " MB.");
      b2.disabled = false;
    }).catch(function (e) { b1.disabled = false; msg(err, "fallo de red: " + e); });
  });

  b2.addEventListener("click", function () {
    msg(err, ""); msg(ok, "");
    b2.disabled = true; prog.hidden = false; barra.hidden = false;
    (function paso() {
      llamada("importar", {}).then(function (j) {
        if (!j.ok) { msg(err, j.error || "fallo de importacion"); b2.disabled = false; return; }
        total = j.bytes || total;
        var p = j.pct || 0;
        fill.style.width = p + "%"; pct.textContent = p + "%";
        txt.textContent = j.tablas.length + " tablas · "
          + (j.offset / 1048576).toFixed(1) + " / " + (total / 1048576).toFixed(1) + " MB";
        if (j.fin) {
          msg(ok, "Importacion terminada: " + j.tablas.length + " tablas.");
          b3.disabled = false; b2.disabled = true;
          return;
        }
        setTimeout(paso, 60);
      }).catch(function (e) {
        msg(err, "fallo de red (" + e + "); pulsa de nuevo, el progreso se conserva.");
        b2.disabled = false;
      });
    })();
  });

  b3.addEventListener("click", function () {
    msg(err, ""); b3.disabled = true; b3.textContent = "Verificando...";
    llamada("finalizar", {}).then(function (j) {
      if (!j.ok) { msg(err, j.error || "fallo al finalizar"); b3.disabled = false;
        b3.textContent = "3 · Finalizar instalacion"; return; }
      f.style.display = "none"; prog.hidden = true; barra.hidden = true;
      var n = Object.keys(j.conteos).length;
      hito.style.display = "block";
      hito.innerHTML = "<b>Instalacion completada.</b><br/>Base <code>"
        + j.base + "</code> - " + n + " tablas verificadas (" + j.servidor + ").<br/>"
        + (j.autodestruccion
           ? "instalar.php se ha eliminado."
           : "<b>Accion manual:</b> borra instalar.php (sin permiso de escritura sobre si mismo).")
        + "<br/><br/><a class='btn btn-p' style='display:inline-block;text-decoration:none;"
        + "color:#fff;padding:11px 16px' href='index.html'>Abrir GeoMetropolitano</a>";
    }).catch(function (e) { msg(err, "fallo de red: " + e); b3.disabled = false;
      b3.textContent = "3 · Finalizar instalacion"; });
  });
})();
</script>
</div></body>
</html>
HTML);
