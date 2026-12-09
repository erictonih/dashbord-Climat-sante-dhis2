<?php
declare(strict_types=1);
/**
 * Génère sql/data/communes_madagascar.sql à partir de l'export DHIS2 des unités de niveau « Commune »
 * (/api/organisationUnits.json?filter=level:eq:4&fields=id,code,name,parent,path,geometry&paging=false).
 *
 * Usage : php bin/generer-communes.php orgunit_mada_level4_Commune.json > sql/data/communes_madagascar.sql
 *
 * Règles :
 *  - les entrées « CSB … » (centres de santé non fonctionnels, doublons marqués _DELETE) ne sont pas des communes : exclues ;
 *  - `nom` doit être unique (les tables climat et sante référencent la commune par son nom) : un nom porté par
 *    plusieurs unités est suffixé « (code) », ou « (identifiant DHIS2) » à défaut de code ;
 *  - latitude/longitude = centroïde du polygone (le plus grand pour un MultiPolygon) ; sans géométrie : moyenne des communes
 *    localisées du même district (sinon de la région), marquée coord_approx = 1 ;
 *  - district_ou / region_ou = identifiants DHIS2 des parents (extraits du chemin) ; les noms se remplissent par bin/sync-hierarchie.php.
 */

/** @param array<int,array{0:float,1:float}> $ring */
function ringCentroid(array $ring): array
{
    $a = $cx = $cy = 0.0;
    for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
        [$x0, $y0] = $ring[$i]; [$x1, $y1] = $ring[$i + 1];
        $f = $x0 * $y1 - $x1 * $y0;
        $a += $f; $cx += ($x0 + $x1) * $f; $cy += ($y0 + $y1) * $f;
    }
    if (abs($a) < 1e-12) { // polygone dégénéré : moyenne des sommets
        $n = max(1, count($ring));
        return [array_sum(array_column($ring, 0)) / $n, array_sum(array_column($ring, 1)) / $n, 0.0];
    }
    return [$cx / (3 * $a), $cy / (3 * $a), abs($a) / 2];
}

/** @return array{0:float,1:float}|null [latitude, longitude] */
function centroid(?array $geometry): ?array
{
    if (!$geometry || empty($geometry['coordinates'])) return null;
    $polygons = $geometry['type'] === 'MultiPolygon' ? $geometry['coordinates'] : [$geometry['coordinates']];
    $best = null;
    foreach ($polygons as $polygon) {
        $c = ringCentroid($polygon[0]);
        if ($best === null || $c[2] > $best[2]) $best = $c;
    }
    return $best === null ? null : [round($best[1], 6), round($best[0], 6)];
}

/** Clé de comparaison de MySQL (collation insensible à la casse et aux accents) : sert à détecter les homonymes. */
function nameKey(string $name): string
{
    $name = mb_strtolower(trim($name), 'UTF-8');
    $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
    return preg_replace('/\s+/', ' ', str_replace(["'", '’', '`', '?'], '', $ascii === false ? $name : $ascii));
}

function q(?string $v): string
{
    return $v === null ? 'NULL' : "'" . str_replace(['\\', "'"], ['\\\\', "''"], $v) . "'";
}

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;
$file = $argv[1] ?? null;
if ($file === null || !is_file($file)) { fwrite(STDERR, "Usage : php bin/generer-communes.php export.json > sortie.sql\n"); exit(1); }
$units = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['organisationUnits'] ?? [];

$kept = array_values(array_filter($units, fn($u) => !preg_match('/^\s*CSB/iu', $u['name'])));
usort($kept, fn($a, $b) => [$a['name'], $a['id']] <=> [$b['name'], $b['id']]);
$count = array_count_values(array_map(fn($u) => nameKey($u['name']), $kept));

$rows = [];
$noGeo = $renamed = 0;
foreach ($kept as $u) {
    $name = trim($u['name']);
    $code = $u['code'] ?? null;
    if ($count[nameKey($u['name'])] > 1) { $name .= ' (' . ($code ?? $u['id']) . ')'; $renamed++; }
    $path = explode('/', $u['path']);               // ['', pays, région, district, commune]
    $geo = centroid($u['geometry'] ?? null);
    if ($geo === null) $noGeo++;
    $rows[] = [$u['id'], $code, $name, $path[3] ?? null, $path[2] ?? null, $geo[0] ?? null, $geo[1] ?? null, 0];
}

// Sans géométrie : centre moyen des communes localisées du même district, à défaut de la région (coord_approx = 1).
$sum = ['d' => [], 'r' => []];
foreach ($rows as $r) {
    if ($r[5] === null) continue;
    foreach (['d' => $r[3], 'r' => $r[4]] as $k => $id) {
        if ($id === null) continue;
        $sum[$k][$id] ??= [0.0, 0.0, 0];
        $sum[$k][$id][0] += $r[5]; $sum[$k][$id][1] += $r[6]; $sum[$k][$id][2]++;
    }
}
$approx = $stillNull = 0;
foreach ($rows as &$r) {
    if ($r[5] !== null) continue;
    $m = $sum['d'][$r[3] ?? ''] ?? $sum['r'][$r[4] ?? ''] ?? null;
    if ($m === null) { $stillNull++; continue; }
    $r[5] = round($m[0] / $m[2], 6); $r[6] = round($m[1] / $m[2], 6); $r[7] = 1; $approx++;
}
unset($r);
$names = array_map('nameKey', array_column($rows, 2));
if (count($names) !== count(array_unique($names))) { fwrite(STDERR, "Noms encore dupliqués après désambiguïsation.\n"); exit(2); }

echo "-- Communes de Madagascar (DHIS2, niveau 4) : " . count($rows) . " communes, $renamed noms désambiguïsés, $noGeo sans géométrie dont $approx localisées au centre de leur district/région (coord_approx = 1) et $stillNull sans coordonnées.\n";
echo "-- Généré par bin/generer-communes.php. Idempotent : upsert sur ou_id ; supprime les anciennes communes sans ou_id.\n";
echo "-- À exécuter sur une base dont les tables climat et sante sont vides (ou à ré-importer ensuite) : elles référencent la commune par son nom.\n\n";
echo "DELETE FROM communes WHERE ou_id IS NULL;\n";
foreach (array_chunk($rows, 200) as $chunk) {
    echo "INSERT INTO communes (ou_id, code, nom, district_ou, region_ou, latitude, longitude, coord_approx) VALUES\n";
    echo implode(",\n", array_map(fn($r) => '(' . implode(',', [q($r[0]), q($r[1]), q($r[2]), q($r[3]), q($r[4]),
        $r[5] === null ? 'NULL' : sprintf('%.6f', $r[5]), $r[6] === null ? 'NULL' : sprintf('%.6f', $r[6]), (string) $r[7]]) . ')', $chunk));
    echo "\nON DUPLICATE KEY UPDATE code = VALUES(code), nom = VALUES(nom), district_ou = VALUES(district_ou),\n"
        . "  region_ou = VALUES(region_ou), latitude = VALUES(latitude), longitude = VALUES(longitude), coord_approx = VALUES(coord_approx);\n";
}
echo "\n-- Correspondance DHIS2 prête : plus besoin du mapping automatique par nom.\n";
echo "INSERT INTO dhis2_ou_mapping (commune, ou_id, ou_name)\n  SELECT nom, ou_id, nom FROM communes WHERE ou_id IS NOT NULL\n"
    . "ON DUPLICATE KEY UPDATE ou_id = VALUES(ou_id);\n";
echo "DELETE FROM dhis2_ou_mapping WHERE ou_id NOT IN (SELECT ou_id FROM communes WHERE ou_id IS NOT NULL);\n";
