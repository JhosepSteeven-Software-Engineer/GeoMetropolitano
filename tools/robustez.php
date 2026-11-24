<?php
declare(strict_types=1);

/**
 * Robustez del indice de oportunidad (F4) con las 4 dimensiones de produccion.
 *
 *   /opt/lampp/bin/php tools/robustez.php
 *
 * Recalcula `ioc_base` para las 71.270 manzanas con censo bajo varios juegos
 * de pesos y mide, contra el escenario base (0,35 Mercado · 0,25 NSE ·
 * 0,20 Ecosistema · 0,20 Accesibilidad):
 *
 *   - solapamiento del top-100 / top-1000 / top-5000
 *   - correlacion de Pearson de los scores crudos (proxy barato del orden)
 *
 * Ademas valida que el escenario base reproduce `manzana_score.ioc_base` y
 * mide la correlacion de la accesion con las otras tres dimensiones (para
 * saber si la 4a aporta informacion nueva).
 *
 * Segunda parte (4c): reproduce `ioc_<rubro>` con la formula de produccion
 * (bono de demanda por afinidad) y compara TOP-N y concentracion espacial en
 * bloques de ~1 km frente a K=0/6/18 y afinidad uniforme. Solo lectura.
 */

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const DB_HOST = 'localhost';
const DB_USER = 'root';
const DB_NAME = 'geometropolitano';

/** Pesos de dimension [Mercado, NSE, Ecosistema, Accesibilidad]. */
const ESCENARIOS = [
    'base (produccion)'  => [0.35, 0.25, 0.20, 0.20],
    'equilibrio'         => [0.25, 0.25, 0.25, 0.25],
    'volumen'            => [0.50, 0.15, 0.20, 0.15],
    'bajo riesgo'        => [0.20, 0.45, 0.15, 0.20],
    'ecosistema'         => [0.20, 0.20, 0.45, 0.15],
    'densidad pura'      => [0.65, 0.10, 0.10, 0.15],
    'NSE puro'           => [0.15, 0.60, 0.10, 0.15],
    'sin accesibilidad'  => [0.4375, 0.3125, 0.25, 0.00],
    'accesibilidad pura' => [0.05, 0.05, 0.05, 0.85],
];

function ok(string $msg): void
{
    echo "  [ok]   $msg\n";
}

function fallo(string $msg): void
{
    fwrite(STDERR, "ERROR: $msg\n");
    exit(1);
}

/** Pearson de dos listas numericas indexadas 0..n-1. */
function pearson(array $x, array $y): float
{
    $n = count($x);
    if ($n < 2) {
        return 0.0;
    }
    $sx = 0.0;
    $sy = 0.0;
    $sxx = 0.0;
    $syy = 0.0;
    $sxy = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $a = $x[$i];
        $b = $y[$i];
        $sx  += $a;
        $sy  += $b;
        $sxx += $a * $a;
        $syy += $b * $b;
        $sxy += $a * $b;
    }
    $num = $n * $sxy - $sx * $sy;
    $den = sqrt(($n * $sxx - $sx * $sx) * ($n * $syy - $sy * $sy));
    return $den > 0.0 ? $num / $den : 0.0;
}

/**
 * Indices de las N primeras posiciones segun score descendente.
 * El desempate es por manzana_id para que el ranking sea determinista.
 */
function topN(array $scores, int $n): array
{
    $idx = array_keys($scores);
    usort($idx, static function ($a, $b) use ($scores) {
        $d = $scores[$b] <=> $scores[$a];
        return $d !== 0 ? $d : $a <=> $b;
    });
    return array_slice($idx, 0, $n, true);
}

$d = new mysqli(DB_HOST, DB_USER, '', DB_NAME);

echo "=== Robustez del indice de oportunidad (4 dimensiones) ===\n\n";

// 1) componentes crudos, con el mismo calculo que paso_scoring():
//    Mercado = 0,70 pctl_dens + 0,30 pctl_pob · NSE = 0,60 pctl_cal + 0,40 ((estrato-1)*25)
//    Ecosistema = percentil de locales_por_km2 · Accesibilidad = percentil de n_ancla_radio.
$r = $d->query(
    'SELECT t.manzana_id, t.mercado, t.nse, t.eco, COALESCE(t.accesibilidad, 0) AS acc, s.ioc_base
     FROM (
       SELECT manzana_id, estrato,
         0.7*pctl_dens + 0.3*pctl_pob AS mercado,
         0.6*pctl_cal + 0.4*((estrato-1)*25) AS nse,
         eco, accesibilidad
       FROM (
         SELECT manzana_id, estrato,
           CASE WHEN pob_densidad_km2 IS NULL THEN NULL
                ELSE PERCENT_RANK() OVER (PARTITION BY (pob_densidad_km2 IS NULL) ORDER BY pob_densidad_km2) * 100 END AS pctl_dens,
           CASE WHEN pob_total IS NULL THEN NULL
                ELSE PERCENT_RANK() OVER (PARTITION BY (pob_total IS NULL) ORDER BY pob_total) * 100 END AS pctl_pob,
           CASE WHEN idx_calidad_vivienda IS NULL THEN NULL
                ELSE PERCENT_RANK() OVER (PARTITION BY (idx_calidad_vivienda IS NULL) ORDER BY idx_calidad_vivienda) * 100 END AS pctl_cal,
           PERCENT_RANK() OVER (ORDER BY locales_por_km2) * 100 AS eco,
           accesibilidad
         FROM manzana_indicador
       ) p
     ) t
     JOIN manzana_score s ON s.manzana_id = t.manzana_id
     WHERE t.mercado IS NOT NULL AND t.nse IS NOT NULL'
);

$id     = [];   // ids en orden de lectura
$merc   = [];
$nse    = [];
$eco    = [];
$acc    = [];
$prod   = [];   // ioc_base de produccion
while ($row = $r->fetch_row()) {
    $id[]   = (int)$row[0];
    $merc[] = (float)$row[1];
    $nse[]  = (float)$row[2];
    $eco[]  = (float)$row[3];
    $acc[]  = (float)$row[4];
    $prod[] = (float)$row[5];
}
$n = count($id);
if ($n < 70000) {
    fallo("solo $n manzanas con censo y componentes completos (se esperaban ~71.270)");
}
ok("$n manzanas con censo y las 4 dimensiones completas");

// 2) scores por escenario
$scores = [];
foreach (ESCENARIOS as $nombre => $w) {
    $s = [];
    for ($i = 0; $i < $n; $i++) {
        $s[$i] = $w[0] * $merc[$i] + $w[1] * $nse[$i] + $w[2] * $eco[$i] + $w[3] * $acc[$i];
    }
    $scores[$nombre] = $s;
}

// 3) validacion: el escenario base debe reproducir manzana_score.ioc_base
$base  = $scores['base (produccion)'];
$maxDif = 0.0;
$sinCuadre = 0;
for ($i = 0; $i < $n; $i++) {
    $dif = abs(round($base[$i], 2) - $prod[$i]);
    if ($dif > $maxDif) {
        $maxDif = $dif;
    }
    if ($dif > 0.01) {
        $sinCuadre++;
    }
}
ok(sprintf('base = ioc_base de produccion (%d descuadres, max %.3f)', $sinCuadre, $maxDif));

// 4) solapamiento de top-N y Pearson contra la base
$tops = [100, 1000, 5000];
$baseTop = [];
foreach ($tops as $t) {
    $baseTop[$t] = topN($base, $t);
}
$baseTopIds = [];
foreach ($tops as $t) {
    $baseTopIds[$t] = array_map(static function ($i) use ($id) { return $id[$i]; }, $baseTop[$t]);
}

printf("\n| %-20s | %s | %s | %s | %s |\n", 'escenario', 'top-100', 'top-1000', 'top-5000', 'Pearson');
printf("|%-21s|%s|%s|%s|%s|\n", '---', '---', '---', '---', '---');
foreach (ESCENARIOS as $nombre => $w) {
    $s = $scores[$nombre];
    $pct = [];
    foreach ($tops as $t) {
        $top = topN($s, $t);
        $topIds = array_map(static function ($i) use ($id) { return $id[$i]; }, $top);
        $iguales = count(array_intersect($topIds, $baseTopIds[$t]));
        $pct[$t] = $iguales / $t * 100;
    }
    $rP = pearson($base, $s);
    printf("| %-20s | %5.1f %% | %6.1f %% | %6.1f %% | %6.3f |\n",
        $nombre, $pct[100], $pct[1000], $pct[5000], $rP);
}

// 4b) 4c · sensibilidad del ajuste por rubro. ¿Cambia el ranking si el bono
//     de demanda desaparece, se duplica o se reparte por igual entre rubros?
//     Ademas se mide si el bono concentra el top-1000 en pocos bloques de ~1 km.
$AFIN_RUBRO = [
    'gastronomia' => 1.00, 'cuidado' => 0.60, 'alimentos' => 0.50,
    'salud' => 0.35, 'financiero' => 0.20, 'automotriz' => 0.05,
];
$ESC_RUBRO = [
    'produccion (K=12)' => [12.0, true],
    'sin bono (K=0)'    => [0.0, true],
    'bono bajo (K=6)'   => [6.0, true],
    'bono alto (K=18)'  => [18.0, true],
    'afin uniforme'     => [12.0, false],
];
$concentracion = [];
foreach ($AFIN_RUBRO as $rubro => $afin) {
    $qr = $d->query(
        "SELECT s.manzana_id, s.ioc_base, s.sat_{$rubro}, COALESCE(s.dem,0), s.ioc_{$rubro},
                CONCAT(FLOOR(ST_X(ST_Centroid(m.geom))*100), ':',
                       FLOOR(ST_Y(ST_Centroid(m.geom))*100)) AS bloque
         FROM manzana_score s JOIN manzana m ON m.id = s.manzana_id
        WHERE m.secuencia = 1"
    );
    $mid = $b0 = $sat0 = $dem0 = $bloq = [];
    $prod0 = [];
    while ($row = $qr->fetch_row()) {
        $mid[]  = (int)$row[0];
        $b0[]   = (float)$row[1];
        $sat0[] = (float)$row[2];
        $dem0[] = (float)$row[3];
        $prod0[(int)$row[0]] = (float)$row[4];
        $bloq[] = $row[5];
    }
    $nr = count($mid);
    printf("\n=== rubro %s (afin %.2f, %d manzanas) ===\n", $rubro, $afin, $nr);
    printf("| %-20s | %s | %s | %s | %s | %s |\n",
        'escenario', 'top-100', 'top-1000', 'top-5000', 'Pearson', 'max bloque');
    printf("|%-21s|%s|%s|%s|%s|%s|\n", '---', '---', '---', '---', '---', '---');
    $topsProd = [];
    $sProd = null;
    foreach ($ESC_RUBRO as $nombre => [$k, $porRubro]) {
        $s = [];
        for ($i = 0; $i < $nr; $i++) {
            $a = $porRubro ? $afin : 0.5;
            $v = $b0[$i] - 30.0 * $sat0[$i] + $k * $a * $dem0[$i] / 100.0;
            $s[$i] = max(0.0, min(100.0, round($v, 2)));
        }
        if ($nombre === 'produccion (K=12)') {
            $dif = 0;
            $maxDif = 0.0;
            for ($i = 0; $i < $nr; $i++) {
                $dd = abs($s[$i] - $prod0[$mid[$i]]);
                if ($dd > $maxDif) { $maxDif = $dd; }
                if ($dd > 0.015) { $dif++; }
            }
            if ($dif > 0) {
                fallo("rubro $rubro: la formula de produccion no reproduce ioc_$rubro ($dif descuadres, max $maxDif)");
            }
            ok("rubro $rubro: formula de produccion reproduce ioc_$rubro ($nr filas)");
            $sProd = $s;
        }
        $pct = [];
        $top1000Ids = [];
        foreach ($tops as $t) {
            $top = topN($s, $t);
            $ids = array_map(static function ($i) use ($mid) { return $mid[$i]; }, $top);
            if ($nombre === 'produccion (K=12)') {
                $topsProd[$t] = $ids;
                $pct[$t] = 100.0;
            } else {
                $pct[$t] = count(array_intersect($ids, $topsProd[$t])) / $t * 100.0;
            }
            if ($t === 1000) { $top1000Ids = $ids; }
        }
        // bloques de ~1 km (0,01 grados): ¿donde caen los 1000 mejores?
        $posById = array_flip($mid);
        $conteo = [];
        foreach ($top1000Ids as $topId) {
            $b = $bloq[$posById[$topId]];
            $conteo[$b] = ($conteo[$b] ?? 0) + 1;
        }
        arsort($conteo);
        $maxBloque = (int)reset($conteo);
        $bloquesDist = count($conteo);
        $concentracion[$rubro][$nombre] = $maxBloque / 10.0;
        printf("| %-20s | %5.1f %% | %6.1f %% | %6.1f %% | %6.3f | %4d /%d |\n",
            $nombre, $pct[100], $pct[1000], $pct[5000], pearson($sProd, $s), $maxBloque, $bloquesDist);
    }
    $delta = abs($concentracion[$rubro]['produccion (K=12)'] - $concentracion[$rubro]['sin bono (K=0)']);
    if ($delta > 5.0) {
        fallo("rubro $rubro: el bono de demanda concentra el top-1000 $delta pp mas que sin bono");
    }
    ok("rubro $rubro: concentracion estable con/sin bono (delta $delta pp)");
}

// 5) informacion nueva de la 4a dimension: correlacion con las otras
printf("\ncorrelacion de la accesibilidad con las otras dimensiones: ");
printf('mercado %+.3f · NSE %+.3f · ecosistema %+.3f',
    pearson($acc, $merc), pearson($acc, $nse), pearson($acc, $eco));
printf("\n\nListo: robustez\n");
