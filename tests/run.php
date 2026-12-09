<?php
require __DIR__ . '/bootstrap.php';
// Tests d'intégration. Prérequis : voir tests/run.sh. Efface les tables de la base de TEST.
$base = getenv('TEST_URL') ?: 'http://127.0.0.1:8000';
$pdo = new PDO('mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_NAME'), getenv('DB_USER'), getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!str_contains((string) getenv('DB_NAME'), 'test')) exit("Refus : la base doit contenir « test » dans son nom.\n");
foreach (['communes', 'climat', 'sante', 'dhis2_ou_mapping', 'dhis2_de_mapping', 'app_state', 'login_attempts', 'rate_limits', 'series_cache', 'forecast_results', 'jobs', 'alerts', 'correlations'] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
$pdo->exec(file_get_contents(__DIR__ . '/../sql/schema.sql'));
foreach (glob('/tmp/login-*.json') as $f) unlink($f);
$ins = $pdo->prepare('INSERT INTO communes (code, nom, district, region, latitude, longitude) VALUES (?,?,?,?,?,?)');
foreach ([['A','Commune Alpha','District 1','Région Test',-18.9,47.5], ['B','Commune Bêta','District 1','Région Test',-19.8,47.0],
          ['C','Commune Gamma','District 2','Région Test',-17.5,48.2], ['D','<b>XSS</b>','District 2','Région Test',-21.4,47.1]] as $c) $ins->execute($c);

$jar = tempnam(sys_get_temp_dir(), 'jar');
$fail = 0;
function http(string $method, string $path, array $headers = [], ?string $body = null, bool $cookies = true): array {
    global $base, $jar;
    $ch = curl_init($base . $path);
    $respHeaders = '';
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$respHeaders) { $respHeaders .= $h; return strlen($h); }, CURLOPT_TIMEOUT => 60]);
    if ($cookies) curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    return ['status' => $status, 'body' => $raw, 'json' => json_decode($raw, true), 'headers' => $respHeaders];
}
function check(string $label, bool $ok, mixed $debug = null): void {
    global $fail;
    echo ($ok ? '  ok    ' : '  ÉCHEC ') . $label . "\n";
    if (!$ok) { $fail++; if ($debug) echo '        ' . substr(is_string($debug) ? $debug : json_encode($debug), 0, 600) . "\n"; }
}

echo "Accès\n";
check('page protégée → /login', http('GET', '/')['status'] === 303);
check('API protégée → 401', http('GET', '/api/communes')['status'] === 401);
check('import protégé → 401', http('POST', '/api/import/sante')['status'] === 401);
check('cron sans secret → 401', http('GET', '/cron/sante')['status'] === 401);
check('cron avec jeton en URL → 401', http('GET', '/cron/sante?token=' . getenv('CRON_SECRET'))['status'] === 401);
foreach (['/app/Core/Config.php', '/vercel.json', '/sql/schema.sql', '/.env.example'] as $p) {
    check("fichier interne non servi : $p", !str_contains(http('GET', $p)['body'], 'APP_SECRET') && http('GET', $p)['status'] === 303);
}
$r = http('GET', '/login');
check('en-têtes de sécurité', str_contains($r['headers'], "script-src 'self'") && str_contains($r['headers'], 'X-Frame-Options: DENY'));
check('origine étrangère refusée', http('POST', '/login', ['Origin: https://evil.example'], 'utilisateur=admin&mot_de_passe=x')['status'] === 403);
check('mauvais mot de passe → 401', http('POST', '/login', [], 'utilisateur=admin&mot_de_passe=mauvais')['status'] === 401);
$r = http('POST', '/login', [], http_build_query(['utilisateur' => 'admin', 'mot_de_passe' => getenv('TEST_PASSWORD')]));
check('connexion → 303 + cookie HttpOnly Strict', $r['status'] === 303 && stripos($r['headers'], 'HttpOnly') !== false && stripos($r['headers'], 'SameSite=Strict') !== false, $r['headers']);
$page = http('GET', '/');
preg_match('/csrf-token" content="([a-f0-9]{64})"/', $page['body'], $m);
$csrf = $m[1] ?? '';
check('tableau de bord affiché avec jeton CSRF', $page['status'] === 200 && $csrf !== '', $page['body']);
foreach (['/carte', '/communes', '/import-climat', '/import-dhis2'] as $p) check("page $p", http('GET', $p)['status'] === 200);
$post = fn(string $p, array $d, bool $token = true) => http('POST', $p, array_merge(['Content-Type: application/json'], $token ? ["X-CSRF-Token: $csrf"] : []), json_encode($d));
check('POST sans CSRF → 403', $post('/api/communes', ['nom' => 'x'], false)['status'] === 403);
check('GET sur action → 404', http('GET', '/api/import/sante')['status'] === 404);
$cookie = file_get_contents($jar);
preg_match('/cs_session\s+(\S+)/', $cookie, $m);
check('cookie falsifié refusé', http('GET', '/api/communes', ['Cookie: cs_session=' . strrev($m[1] ?? 'a.b')], null, false)['status'] === 401);

echo "Données\n";
$r = http('GET', '/api/dashboard/summary'); check('résumé sur base vide', $r['status'] === 200 && $r['json']['sante']['cas'] === null, $r['body']);
$r = $post('/api/communes', ['nom' => 'Commune Delta', 'latitude' => '-20', 'longitude' => '47']); check('ajout commune', $r['status'] === 200, $r['body']);
check('latitude invalide → 422', $post('/api/communes', ['nom' => 'z', 'latitude' => '200'])['status'] === 422);
$r = http('GET', '/api/communes?q=' . urlencode('%')); check('joker de recherche neutralisé', $r['json']['total'] === 0, $r['body']);

echo "DHIS2\n";
$r = http('GET', '/api/dhis2/overview'); check('diagnostic', ($r['json']['version'] ?? '') === '2.40-test' && $r['json']['niveaux'][0]['total'] === 3, $r['body']);
check('UID invalide → 422', http('GET', '/api/dhis2/dataset?id=' . urlencode('../me'))['status'] === 422);
$r = $post('/api/dhis2/mappings/auto', ['limit' => 20, 'offset' => 0]); check('mapping automatique', $r['status'] === 200 && count($r['json']['communes']['mappees']) === 5, $r['body']);
$pdo->exec('DELETE FROM dhis2_de_mapping');
foreach (['DeTest00001', 'DeTest00002'] as $de) $post('/api/dhis2/mappings', ['type' => 'maladie', 'id' => $de, 'maladie' => 'paludisme']);
check('commune inconnue refusée', $post('/api/dhis2/mappings', ['type' => 'commune', 'id' => 'OuTest00001', 'commune' => 'Nulle'])['status'] === 422);
$month = date('Ym');
$r = $post('/api/import/sante', ['debut' => date('Ym', strtotime('first day of -3 month')), 'fin' => $month, 'limit' => 2, 'offset' => 0]);
check('import santé par lot', $r['status'] === 200 && $r['json']['lot']['suivant'] === 2 && !$r['json']['lot']['termine'], $r['body']);
$v = $pdo->query('SELECT MIN(nb_cas), MAX(nb_cas), COUNT(*) FROM sante')->fetch(PDO::FETCH_NUM);
check('sommes : deux éléments d\'une maladie additionnés (15), non numérique ignoré', $v == [15, 15, 8], $v);
$post('/api/import/sante', ['debut' => $month, 'fin' => $month, 'limit' => 2, 'offset' => 0]);
check('réimport sans doublon', (int) $pdo->query('SELECT COUNT(*) FROM sante')->fetchColumn() === 8);
$pdo->exec("UPDATE dhis2_ou_mapping SET ou_id = 'OuInterdit1' WHERE commune = 'Commune Gamma'");
$r = $post('/api/import/sante', ['debut' => $month, 'fin' => $month, 'limit' => 100, 'offset' => 0]);
$errors = array_values(array_filter($r['json']['resultats'] ?? [], fn($x) => $x['erreur']));
check('unité refusée isolée, les autres importées', count($errors) === 1 && $errors[0]['commune'] === 'Commune Gamma' && (int) $pdo->query('SELECT COUNT(*) FROM sante')->fetchColumn() === 10, $r['body']);
check('plus de 12 mois → 422', $post('/api/import/sante', ['debut' => '202401', 'fin' => '202512'])['status'] === 422);

echo "Climat et tableau de bord\n";
$r = $post('/api/import/climat', ['debut' => date('Y-m-d', strtotime('-100 days')), 'fin' => date('Y-m-d'), 'limit' => 20, 'offset' => 0, 'mappees' => '1']);
check('import climat', $r['status'] === 200 && $r['json']['lot']['termine'] && $r['json']['resultats'][0]['lignes'] === 101, $r['body']);
$post('/api/import/climat', ['debut' => date('Y-m-d', strtotime('-5 days')), 'fin' => date('Y-m-d'), 'limit' => 20]);
check('réimport climat sans doublon', (int) $pdo->query('SELECT COUNT(*) FROM climat')->fetchColumn() === 505);
check('-999 converti en NULL', (int) $pdo->query('SELECT COUNT(rayonnement) FROM climat')->fetchColumn() === 0);
$r = http('GET', '/api/dashboard/summary'); check('résumé', $r['json']['sante']['cas'] > 0 && $r['json']['climat']['temperature'] > 15, $r['body']);
$exp = $pdo->query("SELECT SUM(precipitation) / COUNT(DISTINCT commune) FROM climat WHERE precipitation IS NOT NULL
    AND date > DATE_SUB((SELECT MAX(date) FROM climat), INTERVAL 30 DAY)")->fetchColumn();
check('résumé : précipitations cumulées (SUM, pas AVG)', abs((float) $r['json']['climat']['precipitation'] - round((float) $exp, 1)) < 0.11, [$r['json']['climat'], $exp]);
$etag = preg_match('/^ETag: (\S+)/mi', $r['headers'], $m) ? $m[1] : '';
check('ETag présent sur GET API', $etag !== '', $r['headers']);
$r2 = http('GET', '/api/dashboard/summary', ["If-None-Match: $etag"]);
check('If-None-Match → 304 sans corps', $r2['status'] === 304 && $r2['body'] === '', $r2['status']);
$r2 = http('HEAD', '/api/dashboard/summary');
check('HEAD → 200 sans corps', $r2['status'] === 200 && $r2['body'] === '', $r2['status']);
check('POST API origine étrangère → 403', http('POST', '/api/communes', ['Content-Type: application/json', "X-CSRF-Token: $csrf", 'Origin: https://evil.example'], json_encode(['nom' => 'x']))['status'] === 403);
$r = http('GET', '/api/dashboard/series?mois=6'); check('séries : une ligne par jour', count($r['json']['climat']) === 101, count($r['json']['climat'] ?? []));
check('cache privé sur les lectures', str_contains($r['headers'], 'Cache-Control: private'));
$sums = $pdo->query("SELECT (SELECT COALESCE(SUM(value),0) FROM series_cache WHERE source = 'sante'), (SELECT SUM(nb_cas) FROM sante s JOIN communes c ON c.nom = s.commune)")->fetch(PDO::FETCH_NUM);
check('cache santé cohérent avec la table sante', (float) $sums[0] === (float) $sums[1] && $sums[0] > 0, $sums);
$tot = array_sum(array_column(http('GET', '/api/dashboard/series?mois=6')['json']['maladies'], 'total'));
check('séries santé issues du cache = table sante', $tot == $sums[1], [$tot, $sums]);
$r = http('GET', '/api/v1/forecast?maladie=paludisme&horizon=3'); check('prévision : métriques toujours présentes',
    $r['status'] === 200 && array_key_exists('mae', $r['json']) && array_key_exists('n_train', $r['json']) && is_array($r['json']['previsions']) && is_array($r['json']['avertissements']), $r['body']);
check('prévision : maladie obligatoire', http('GET', '/api/v1/forecast')['status'] === 422);
check('prévision : commune inconnue → 404', http('GET', '/api/v1/forecast?maladie=paludisme&commune=Nulle')['status'] === 404);
check('prévision : horizon borné', http('GET', '/api/v1/forecast?maladie=paludisme&horizon=99')['json']['horizon'] === 12);
check('filtres', count(http('GET', '/api/dashboard/filters')['json']['communes']) === 5);
$r = http('GET', '/api/correlation?maladie=paludisme&climat=temperature'); check('corrélation (format global / par commune / décalages)',
    $r['status'] === 200 && isset($r['json']['global']['n'], $r['json']['per_commune']) && count($r['json']['lags']) === 4 && array_key_exists('coefficient', $r['json']), $r['body']);
$r = http('GET', '/api/correlation?maladie=paludisme&climat=precipitation&maxLag=1&lag=5'); check('maxLag borne les décalages',
    $r['status'] === 200 && count($r['json']['lags']) === 2 && $r['json']['lag'] === 1, $r['body']);
check('maxLag invalide ignoré par bornage', http('GET', '/api/correlation?maladie=paludisme&maxLag=99')['status'] === 200);
check('variable injectée refusée', http('GET', '/api/correlation?maladie=paludisme&climat=' . urlencode('1) --'))['status'] === 422);
$r = http('GET', '/api/map'); check('carte', count($r['json']['communes']) === 5, $r['body']);

echo "Jobs & alertes\n";
$r = $post('/api/v1/jobs/import', ['type' => 'sante', 'debut' => date('Ym', strtotime('first day of last month')), 'fin' => date('Ym')]);
check('job import santé mis en file', $r['status'] === 200 && ($r['json']['status'] ?? '') === 'pending' && (int)($r['json']['job_id'] ?? 0) > 0, $r['body']);
$r = http('GET', '/api/v1/alerts'); check('liste alertes', $r['status'] === 200 && is_array($r['json']['alerts'] ?? null), $r['body']);
echo "Tâches planifiées\n";
foreach (['sante', 'climat', 'mapping'] as $job) {
    $r = http('GET', "/cron/$job", ['Authorization: Bearer ' . getenv('CRON_SECRET')], null, false);
    check("cron $job (mise en file puis traitement)", $r['status'] === 200 && ($r['json']['status'] ?? '') === 'enqueued' && ($r['json']['worker']['worker'] ?? '') === 'ok', $r['body']);
}
echo "Communes DHIS2\n";
$pdo->exec("UPDATE communes SET ou_id = 'OuTest00001', district_ou = 'DistrictT01', region_ou = 'RegionTest1' WHERE code = 'A'");
$sync = (new App\Services\HierarchySync())->run(new App\Dhis2\Dhis2Client());
check('noms de district et de région renseignés', $sync['communes_avec_district'] === 1 && $pdo->query("SELECT CONCAT(district, '/', region) FROM communes WHERE code = 'A'")->fetchColumn() === 'District Test/Région Test', json_encode($sync));
echo "Worker\n";
$pdo->exec("INSERT INTO jobs (type, payload) VALUES ('mapping', '{\"limit\":5,\"offset\":0}')");
$cron = ['Authorization: Bearer ' . getenv('CRON_SECRET')];
check('worker sans secret refusé (401)', http('GET', '/cron/worker', [], null, false)['status'] === 401);
$r = http('GET', '/cron/worker', $cron, null, false);
check('worker accepte GET (Vercel Cron)', $r['status'] === 200 && ($r['json']['worker'] ?? '') === 'ok' && ($r['json']['processed'] ?? 0) >= 1, $r['body']);
check('worker accepte aussi POST', http('POST', '/cron/worker', $cron, '', false)['status'] === 200);
check('worker refuse PUT (405)', http('PUT', '/cron/worker', $cron, '', false)['status'] === 405);
echo "Limitation du débit\n";
$r = http('GET', '/api/v1/alerts');
check('en-têtes X-RateLimit présents', $r['status'] === 200 && preg_match('/^X-RateLimit-Limit: 100\s*$/mi', $r['headers']) === 1 && preg_match('/^X-RateLimit-Remaining: \d+/mi', $r['headers']) === 1, $r['headers']);
$ipKey = substr(hash_hmac('sha256', 'rl|127.0.0.1', (string) getenv('APP_SECRET')), 0, 40);
$bucket = intdiv(time(), 60);
foreach ([$bucket, $bucket + 1] as $b) $pdo->prepare('INSERT INTO rate_limits (ip_key, bucket, hits) VALUES (?, ?, 100) ON DUPLICATE KEY UPDATE hits = 100')->execute([$ipKey, $b]);
$r = http('GET', '/api/v1/alerts');
check('101e requête de la minute refusée (429)', $r['status'] === 429 && ($r['json']['error']['code'] ?? '') === 'rate_limited'
    && preg_match('/^Retry-After: \d+/mi', $r['headers']) === 1 && !empty($r['json']['meta']['request_id']), $r['headers'] . $r['body']);
check('les pages HTML ne sont pas limitées', http('GET', '/')['status'] === 200);
$pdo->exec('DELETE FROM rate_limits');
check('le débit est rétabli une fois la fenêtre vidée', http('GET', '/api/v1/alerts')['status'] === 200);
echo "Déconnexion et force brute\n";
check('déconnexion', http('POST', '/logout', [], "csrf=$csrf")['status'] === 303 && http('GET', '/api/communes')['status'] === 401);
for ($i = 0; $i < 5; $i++) http('POST', '/login', [], 'utilisateur=admin&mot_de_passe=faux');
check('blocage après 5 échecs (429)', http('POST', '/login', [], http_build_query(['utilisateur' => 'admin', 'mot_de_passe' => getenv('TEST_PASSWORD')]))['status'] === 429);
$pdo->exec('DELETE FROM login_attempts');
foreach (glob('/tmp/login-*.json') as $f) unlink($f);

echo $fail ? "\n$fail échec(s)\n" : "\nTous les tests passent.\n";
exit($fail ? 1 : 0);
