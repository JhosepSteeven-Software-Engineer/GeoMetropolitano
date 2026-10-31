<?php
declare(strict_types=1);

/**
 * tools/clave.php — regenera la clave privada del instalador.
 *
 *   php tools/clave.php "Mi clave nueva"
 *
 * Actualiza la constante CLAVE_HASH de instalar.php con el hash bcrypt.
 * Entrega la clave en claro al cliente junto a db/CLAVE.txt: el instalador
 * solo guarda el hash (ver password_verify en instalar.php).
 */

if ($argc < 2 || trim((string)$argv[1]) === '') {
    fwrite(STDERR, "Uso: php tools/clave.php \"clave privada\"\n");
    exit(1);
}

$clave = (string)$argv[1];
$hash = password_hash($clave, PASSWORD_BCRYPT);

$f = dirname(__DIR__) . '/instalar.php';
$src = is_file($f) ? (string)file_get_contents($f) : '';
// sustitucion por posicion, no por preg_replace: el propio hash contiene
// "$2y$10$" y en la cadena de reemplazo de PCRE esas secuencias son
// backreferences que truncarian el hash.
$ini = strpos($src, 'const CLAVE_HASH = ');
$fin = $ini === false ? false : strpos($src, ';', $ini);
if ($ini === false || $fin === false) {
    fwrite(STDERR, "no se encontro const CLAVE_HASH en instalar.php\n");
    exit(1);
}
$nuevo = substr($src, 0, $ini) . "const CLAVE_HASH = '" . $hash . "'"
    . substr($src, $fin);

if (!password_verify($clave, $hash)) {
    fwrite(STDERR, "el hash generado no verifica la clave: no se guarda\n");
    exit(1);
}
if (file_put_contents($f, $nuevo) === false) {
    fwrite(STDERR, "no se pudo escribir instalar.php\n");
    exit(1);
}

echo "CLAVE_HASH actualizado en instalar.php\n";
echo "hash: " . $hash . "\n";
echo "clave (entregar al cliente, no al publico): " . $clave . "\n";
