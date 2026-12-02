<?php
declare(strict_types=1);
/**
 * ═══════════════════════════════════════════════════════════════════════
 *  FORGE IA v2 — un logiciel qui fabrique des logiciels
 *
 *  • Décrivez un besoin → l'IA pose des questions, conçoit un workflow de blocs,
 *    se relit, se répare, puis s'améliore à partir de vos retours (diagnostic,
 *    rejeu automatique, juge avant/après, retour arrière).
 *  • Multi-clés Agnes en PARALLÈLE : chaque clé a son propre RPM, répartition
 *    dynamique, cooldown automatique sur 429, mode « lot » massivement parallèle.
 *  • API gratuite : texte→texte, image→texte, texte→image. Émulés par blocs :
 *    image→image (image_remix) et vidéo (storyboard animé).
 * ═══════════════════════════════════════════════════════════════════════
 */
error_reporting(E_ALL);
ini_set('display_errors', '0');

const DATA_DIR  = __DIR__ . '/data';
const IMG_DIR   = DATA_DIR . '/img';
const DB_FILE   = DATA_DIR . '/forge2.db';
const OLD_DB    = DATA_DIR . '/forge.db';
const KEYS_FILE = DATA_DIR . '/keys.json';
const MAX_STEPS = 14;
const RATIOS    = ['1:1', '3:4', '4:3', '16:9', '9:16'];

function default_settings(): array {
    return [
        'api_base' => 'https://apihub.agnes-ai.com/v1',
        'text_model' => 'agnes-3.0-flash', 'vision_model' => '', 'image_model' => 'agnes-image-2.5-flash',
        'text_models' => ['agnes-3.0-flash', 'agnes-2.0-flash'],
        'image_models' => ['agnes-image-2.5-flash', 'agnes-image-3.0-flash', 'agnes-image-2.1-flash'],
        'image_size' => '1K', 'default_rpm' => 20, 'key_conc' => 3, 'bulk_workers' => 0,
    ];
}

/* ───────────────────────── Catalogue de blocs ─────────────────────────── */
function blocks(): array {
    return [
        'llm_text' => ['label' => 'Agent texte', 'icon' => '✍️', 'cap' => 'texte → texte', 'native' => true,
            'desc' => "Un agent IA qui lit des données et produit un texte : analyser, rédiger, corriger, traduire, résumer, extraire. Avec « json » il renvoie des données structurées. Avec « each » il traite une liste en parallèle (lot).",
            'params' => 'prompt* · system · temperature · max_tokens · json · each · when'],
        'vision' => ['label' => 'Lecture d’image', 'icon' => '👁️', 'cap' => 'image → texte', 'native' => true,
            'desc' => "L’IA regarde une image : décrit, analyse, répond à une question, lit le texte visible, extrait des données (JSON). Avec « each » sur une entrée « images » : analyse de dizaines de photos en parallèle.",
            'params' => 'image* ({{photo}} ou {{item}}) · prompt* · json · max_tokens · each · when'],
        'image_gen' => ['label' => 'Génération d’image', 'icon' => '🎨', 'cap' => 'texte → image', 'native' => true,
            'desc' => "Crée 1 à 4 images depuis une description (prompt enrichi et traduit automatiquement). Avec « each » : une image par élément d’une liste.",
            'params' => 'prompt* · style · ratio · n (1-4) · enhance · each · when'],
        'image_remix' => ['label' => 'Retouche d’image (émulée)', 'icon' => '🪄', 'cap' => 'image → image (émulé)', 'native' => false,
            'desc' => "L’API gratuite n’a pas image→image : l’IA décrit l’image en détail, applique le changement, puis regénère. Proche de l’original, pas identique au pixel.",
            'params' => 'image* · instruction* · strength (fidele|libre) · ratio · n · when'],
        'storyboard' => ['label' => 'Vidéo (storyboard animé, émulée)', 'icon' => '🎞️', 'cap' => 'vidéo (émulée)', 'native' => false,
            'desc' => "Pas de vidéo en gratuit : scénario → 3 à 6 images clés cohérentes → diaporama animé avec légendes.",
            'params' => 'idea* · frames (3-6) · ratio · style · reference · when'],
        'forge_agent' => ['label' => 'Forge d’agent spécialiste', 'icon' => '🧠', 'cap' => 'auto-programmation', 'native' => true,
            'desc' => "L’IA écrit elle-même, à l’exécution, le prompt système d’un agent expert adapté au contexte détecté. À brancher dans le champ « system » d’un agent.",
            'params' => 'goal* · context · when'],
        'ask' => ['label' => 'Questions à l’utilisateur', 'icon' => '❓', 'cap' => 'dialogue', 'native' => true,
            'desc' => "En cours d’exécution, l’IA lit le contexte et pose 1 à 4 questions utiles avec réponses proposées ; l’app attend vos réponses puis continue. En lot, l’étape est ignorée.",
            'params' => 'topic* · context · max_questions (1-4) · when'],
        'router' => ['label' => 'Aiguillage (décision)', 'icon' => '🔀', 'cap' => 'décision', 'native' => true,
            'desc' => "L’IA classe une donnée dans une catégorie. Les étapes suivantes se déclenchent selon le résultat grâce au champ « when ».",
            'params' => 'input* · categories* (a|b|c) · criteria · when'],
        'refine' => ['label' => 'Affinage itératif', 'icon' => '🔁', 'cap' => 'boucle qualité', 'native' => true,
            'desc' => "Écrit un premier jet, le critique avec des critères, l’améliore, et recommence jusqu’au score visé (1 à 3 tours).",
            'params' => 'prompt* · system · criteria · rounds (1-3) · threshold (1-10) · max_tokens · when'],
        'data' => ['label' => 'Traitement de données', 'icon' => '🧮', 'cap' => 'outils (sans IA)', 'native' => true,
            'desc' => "Opérations instantanées sans IA : découper en lignes, lire un CSV, joindre une liste, compter, dédoublonner, extraire un champ, tranche.",
            'params' => 'op* (lines|csv|json|join|count|unique|first|last|slice|pick) · source* · arg · when'],
        'html_app' => ['label' => 'Génération de mini-application web', 'icon' => '🧩', 'cap' => 'code (app web)', 'native' => true,
            'desc' => "L’IA écrit une application web complète (HTML+CSS+JS, un seul fichier, sans dépendance) affichée dans l’app et téléchargeable.",
            'params' => 'prompt* · when'],
        'code_gen' => ['label' => 'Génération de code', 'icon' => '💻', 'cap' => 'code', 'native' => true,
            'desc' => "L’IA écrit un script ou un module dans le langage demandé (Python, JS, SQL, PHP…), prêt à copier ou télécharger.",
            'params' => 'prompt* · language · when'],
        'compose' => ['label' => 'Assemblage', 'icon' => '📎', 'cap' => 'mise en forme', 'native' => true,
            'desc' => "Assemble des résultats précédents avec un modèle de texte, sans appel IA.",
            'params' => 'template* · each · when'],
    ];
}
const OUTPUT_TYPES = ['text', 'markdown', 'image', 'gallery', 'slideshow', 'compare', 'cards', 'table', 'html', 'code'];
const INPUT_TYPES  = ['text', 'textarea', 'select', 'number', 'image', 'images', 'toggle', 'list', 'file'];
const EACH_TYPES   = ['llm_text', 'vision', 'image_gen', 'compose'];

function blocks_catalog_text(): string {
    $t = '';
    foreach (blocks() as $id => $b) $t .= "- \"$id\" ({$b['cap']}) : {$b['desc']}\n  Paramètres (* = obligatoire) : {$b['params']}\n";
    return $t;
}

/* ─────────────────────────────── Base de données ─────────────────────── */
function ensure_dirs(): void {
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0775, true);
    if (!is_dir(IMG_DIR)) @mkdir(IMG_DIR, 0775, true);
    $ht = DATA_DIR . '/.htaccess';
    if (!is_file($ht)) @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n");
}
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    ensure_dirs();
    $fresh = !is_file(DB_FILE);
    $pdo = new PDO('sqlite:' . DB_FILE);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec("PRAGMA busy_timeout=10000");
    @$pdo->exec("PRAGMA journal_mode=WAL");
    $pdo->exec("CREATE TABLE IF NOT EXISTS apps (id TEXT PRIMARY KEY, name TEXT, icon TEXT, description TEXT, spec TEXT, memory TEXT DEFAULT '', version INTEGER DEFAULT 1, created_at TEXT, updated_at TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS versions (id INTEGER PRIMARY KEY AUTOINCREMENT, app_id TEXT, version INTEGER, spec TEXT, note TEXT, created_at TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS runs (id TEXT PRIMARY KEY, app_id TEXT, spec TEXT, memory TEXT, ctx TEXT, status TEXT, rating INTEGER DEFAULT 0, note TEXT DEFAULT '', created_at TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS key_state (h TEXT PRIMARY KEY, cooldown REAL DEFAULT 0, ok INTEGER DEFAULT 0, fail INTEGER DEFAULT 0, last_err TEXT DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hits (h TEXT, t REAL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS hits_h ON hits(h,t)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inflight (id TEXT PRIMARY KEY, h TEXT, t REAL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS api_log (id INTEGER PRIMARY KEY AUTOINCREMENT, t REAL, kind TEXT, model TEXT, kmask TEXT, status INTEGER, ms INTEGER, ok INTEGER, err TEXT)");
    if ($fresh && is_file(OLD_DB)) { try { migrate_v1($pdo); } catch (Throwable $e) {} }
    return $pdo;
}
function migrate_v1(PDO $new): void {
    $old = new PDO('sqlite:' . OLD_DB); $old->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    foreach ($old->query("SELECT * FROM apps")->fetchAll(PDO::FETCH_ASSOC) as $a) {
        [$spec, $err] = validate_spec(json_decode((string)$a['spec'], true) ?: []);
        if ($err) continue;
        $new->prepare("INSERT OR IGNORE INTO apps (id,name,icon,description,spec,memory,version,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$a['id'], $spec['name'], $spec['icon'], $spec['description'], json_encode($spec, JSON_UNESCAPED_UNICODE), $a['memory'] ?? '', (int)$a['version'], $a['created_at'], $a['updated_at']]);
    }
    foreach ($old->query("SELECT * FROM versions")->fetchAll(PDO::FETCH_ASSOC) as $v)
        $new->prepare("INSERT INTO versions (app_id,version,spec,note,created_at) VALUES (?,?,?,?,?)")->execute([$v['app_id'], $v['version'], $v['spec'], $v['note'], $v['created_at']]);
    $c = $old->query("SELECT v FROM settings WHERE k='config'")->fetchColumn();
    if ($c) $new->prepare("INSERT OR IGNORE INTO settings (k,v) VALUES ('config',?)")->execute([$c]);
}
function setting_get(string $k, $d = null) {
    $st = db()->prepare("SELECT v FROM settings WHERE k=?"); $st->execute([$k]);
    $v = $st->fetchColumn(); if ($v === false) return $d;
    $j = json_decode((string)$v, true); return $j === null ? $d : $j;
}
function setting_set(string $k, $v): void {
    db()->prepare("INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v")->execute([$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
}
function settings(): array { static $c = null; if ($c === null) { $s = setting_get('config', []); $c = array_replace(default_settings(), is_array($s) ? $s : []); } return $c; }
function settings_reset_cache(): void { }
function new_id(): string { return bin2hex(random_bytes(5)); }
function slug_id(string $s): string {
    $s = strtolower(trim($s));
    $s = strtr($s, ['é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','à'=>'a','â'=>'a','î'=>'i','ï'=>'i','ô'=>'o','ö'=>'o','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c']);
    $s = trim(preg_replace('/[^a-z0-9_]+/', '_', $s) ?? '', '_');
    if ($s !== '' && ctype_digit($s[0])) $s = 'x' . $s;
    return substr($s, 0, 32);
}
function clampn($v, float $min, float $max, float $d): float { return is_numeric($v) ? max($min, min($max, (float)$v)) : $d; }

/* ───────────────── Clés API : RPM propre à chaque clé, en parallèle ───── */
function keys_cfg(): array {
    if (!is_file(KEYS_FILE)) return [];
    $raw = json_decode((string)file_get_contents(KEYS_FILE), true); if (!is_array($raw)) return [];
    $out = []; $rpm = (int)settings()['default_rpm'];
    foreach ($raw as $x) {
        if (is_string($x)) $x = ['k' => $x];
        if (!is_array($x) || empty($x['k'])) continue;
        $out[] = ['k' => (string)$x['k'], 'rpm' => (int)max(1, min(600, (int)($x['rpm'] ?? $rpm))), 'label' => mb_substr((string)($x['label'] ?? ''), 0, 40)];
    }
    return $out;
}
function keys_write(array $list): void {
    ensure_dirs(); $seen = []; $clean = [];
    foreach ($list as $x) { $k = trim((string)($x['k'] ?? '')); if (strlen($k) < 10 || isset($seen[$k])) continue; $seen[$k] = 1; $clean[] = ['k' => $k, 'rpm' => (int)max(1, min(600, (int)($x['rpm'] ?? 20))), 'label' => mb_substr((string)($x['label'] ?? ''), 0, 40)]; }
    file_put_contents(KEYS_FILE, json_encode(array_slice($clean, 0, 30)), LOCK_EX); @chmod(KEYS_FILE, 0600);
}
function key_mask(string $k): string { return strlen($k) > 12 ? substr($k, 0, 5) . '…' . substr($k, -4) : '••••'; }
function key_h(string $k): string { return substr(md5($k), 0, 12); }
/** Réserve un créneau sur la meilleure clé disponible (RPM + concurrence + cooldown). */
function key_acquire(): array {
    $keys = keys_cfg(); if (!$keys) return ['wait' => 1.0, 'none' => true];
    $pdo = db(); $conc = max(1, (int)settings()['key_conc']);
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $now = microtime(true); $best = null; $bestScore = INF; $minWait = 5.0;
        $pdo->prepare("DELETE FROM inflight WHERE t<?")->execute([$now - 170]);
        if (mt_rand(1, 40) === 1) $pdo->prepare("DELETE FROM hits WHERE t<?")->execute([$now - 120]);
        foreach ($keys as $k) {
            $h = key_h($k['k']);
            $st = $pdo->prepare("SELECT cooldown FROM key_state WHERE h=?"); $st->execute([$h]); $cd = (float)($st->fetchColumn() ?: 0);
            if ($cd > $now) { $minWait = min($minWait, $cd - $now); continue; }
            $st = $pdo->prepare("SELECT COUNT(*), MIN(t) FROM hits WHERE h=? AND t>?"); $st->execute([$h, $now - 60]); [$hits, $oldest] = array_values($st->fetch(PDO::FETCH_NUM));
            if ((int)$hits >= $k['rpm']) { $minWait = min($minWait, max(0.2, (float)$oldest + 60 - $now)); continue; }
            $st = $pdo->prepare("SELECT COUNT(*) FROM inflight WHERE h=?"); $st->execute([$h]); $inf = (int)$st->fetchColumn();
            if ($inf >= $conc) { $minWait = min($minWait, 0.4); continue; }
            $score = (int)$hits / $k['rpm'] + $inf * 0.15;
            if ($score < $bestScore) { $bestScore = $score; $best = [$k, $h]; }
        }
        if ($best) {
            $slot = bin2hex(random_bytes(6));
            $pdo->prepare("INSERT INTO hits (h,t) VALUES (?,?)")->execute([$best[1], $now]);
            $pdo->prepare("INSERT INTO inflight (id,h,t) VALUES (?,?,?)")->execute([$slot, $best[1], $now]);
            $pdo->exec('COMMIT');
            return ['key' => $best[0]['k'], 'h' => $best[1], 'slot' => $slot, 'mask' => key_mask($best[0]['k'])];
        }
        $pdo->exec('COMMIT');
        return ['wait' => max(0.2, $minWait)];
    } catch (Throwable $e) { @$pdo->exec('ROLLBACK'); return ['wait' => 0.5]; }
}
function key_release(string $slot): void { try { db()->prepare("DELETE FROM inflight WHERE id=?")->execute([$slot]); } catch (Throwable $e) {} }
function key_report(string $h, bool $ok, string $err = '', float $cooldown = 0.0): void {
    try {
        db()->prepare("INSERT INTO key_state (h,ok,fail,last_err,cooldown) VALUES (?,?,?,?,?) ON CONFLICT(h) DO UPDATE SET ok=ok+excluded.ok, fail=fail+excluded.fail, last_err=CASE WHEN excluded.fail>0 THEN excluded.last_err ELSE last_err END, cooldown=CASE WHEN excluded.cooldown>0 THEN excluded.cooldown ELSE cooldown END")
            ->execute([$h, $ok ? 1 : 0, $ok ? 0 : 1, mb_substr($err, 0, 200), $cooldown > 0 ? microtime(true) + $cooldown : 0]);
    } catch (Throwable $e) {}
}
function keys_public(): array {
    $now = microtime(true); $out = [];
    foreach (keys_cfg() as $i => $k) {
        $h = key_h($k['k']); $st = db()->prepare("SELECT * FROM key_state WHERE h=?"); $st->execute([$h]); $s = $st->fetch() ?: [];
        $c = db()->prepare("SELECT COUNT(*) FROM hits WHERE h=? AND t>?"); $c->execute([$h, $now - 60]);
        $out[] = ['i' => $i, 'mask' => key_mask($k['k']), 'rpm' => $k['rpm'], 'label' => $k['label'], 'hits' => (int)$c->fetchColumn(),
                  'cooldown' => max(0, (int)round(((float)($s['cooldown'] ?? 0)) - $now)), 'ok' => (int)($s['ok'] ?? 0), 'fail' => (int)($s['fail'] ?? 0), 'last_err' => (string)($s['last_err'] ?? '')];
    }
    return $out;
}
function suggested_workers(): int {
    $w = (int)settings()['bulk_workers']; if ($w > 0) return min(20, $w);
    return max(1, min(12, count(keys_cfg()) * max(1, (int)settings()['key_conc'])));
}

/* ───────────────────────────── Appels Agnes ──────────────────────────── */
function parse_api($body, int $code, string $err): array {
    if ($body === false || $body === '' || $body === null) return ['ok' => false, 'error' => 'Réseau : ' . ($err ?: 'réponse vide'), 'retryable' => true, 'status' => $code];
    $t = strtolower(ltrim(substr((string)$body, 0, 80)));
    if (str_starts_with($t, '<!doctype') || str_starts_with($t, '<html')) return ['ok' => false, 'error' => 'Serveur surchargé (page HTML reçue)', 'retryable' => true, 'status' => $code ?: 503];
    $d = json_decode((string)$body, true);
    if ($code >= 400 || (is_array($d) && isset($d['error']) && !isset($d['choices']) && !isset($d['data']))) {
        $msg = is_array($d) ? ($d['error']['message'] ?? (is_string($d['error'] ?? null) ? $d['error'] : substr((string)$body, 0, 300))) : substr((string)$body, 0, 300);
        $model = in_array($code, [400, 404, 422], true) && preg_match('/model/i', (string)$msg);
        return ['ok' => false, 'error' => "HTTP $code : $msg", 'status' => $code, 'model_error' => (bool)$model,
                'retryable' => !$model && in_array($code, [0, 401, 403, 408, 409, 425, 429, 500, 502, 503, 504], true)];
    }
    if (!is_array($d)) return ['ok' => false, 'error' => 'Réponse non-JSON', 'retryable' => true, 'status' => $code];
    return ['ok' => true, 'data' => $d, 'status' => $code];
}
function log_call(string $path, array $payload, array $a, int $ms, array $r): void {
    try {
        db()->prepare("INSERT INTO api_log (t,kind,model,kmask,status,ms,ok,err) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([microtime(true), $path, (string)($payload['model'] ?? ''), $a['mask'] ?? '', (int)($r['status'] ?? 0), $ms, $r['ok'] ? 1 : 0, $r['ok'] ? '' : mb_substr((string)$r['error'], 0, 240)]);
        if (mt_rand(1, 40) === 1) db()->exec("DELETE FROM api_log WHERE id < (SELECT MAX(id) - 400 FROM api_log)");
    } catch (Throwable $e) {}
}
/**
 * Planificateur : exécute N requêtes EN PARALLÈLE sur toutes les clés disponibles,
 * en respectant le RPM de chaque clé. 429 → cooldown de la clé + reprise ailleurs.
 */
function agnes_pool(array $jobs, float $budget = 105.0): array {
    if (getenv('FORGE_MOCK')) return mock_pool($jobs);
    if (!keys_cfg()) throw new Exception("Aucune clé API Agnes. Ajoutez-en dans Réglages.");
    $base = rtrim((string)settings()['api_base'], '/');
    $res = []; $tries = array_fill_keys(array_keys($jobs), 0); $queue = array_keys($jobs); $active = [];
    $mh = curl_multi_init(); $deadline = microtime(true) + $budget;
    while ($queue || $active) {
        $wait = 0.3;
        while ($queue) {
            $a = key_acquire();
            if (!isset($a['key'])) { $wait = (float)$a['wait']; break; }
            $j = array_shift($queue); $tries[$j]++;
            $ch = curl_init($base . $jobs[$j]['path']); $ra = new stdClass; $ra->v = null;
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 12,
                CURLOPT_TIMEOUT => (int)($jobs[$j]['timeout'] ?? 90),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $a['key']],
                CURLOPT_POSTFIELDS => json_encode($jobs[$j]['payload'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                CURLOPT_HEADERFUNCTION => function ($c, $line) use ($ra) { if (stripos($line, 'retry-after:') === 0) $ra->v = (float)trim(substr($line, 12)); return strlen($line); }]);
            curl_multi_add_handle($mh, $ch); $active[spl_object_id($ch)] = ['j' => $j, 'ch' => $ch, 'a' => $a, 't0' => microtime(true), 'ra' => $ra];
        }
        if (!$active && $queue) {
            if (microtime(true) + $wait > $deadline) { foreach ($queue as $j) $res[$j] = ['ok' => false, 'error' => 'Limite de débit (RPM) atteinte sur toutes les clés : réessayez dans un instant ou ajoutez des clés.', 'retryable' => false]; $queue = []; break; }
            usleep((int)($wait * 1e6)); continue;
        }
        if ($active) {
            do { $st = curl_multi_exec($mh, $run); } while ($st === CURLM_CALL_MULTI_PERFORM);
            if ($run) curl_multi_select($mh, 0.25);
            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle']; $m = $active[spl_object_id($ch)] ?? null; if (!$m) continue;
                $body = curl_multi_getcontent($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
                curl_multi_remove_handle($mh, $ch); curl_close($ch); unset($active[spl_object_id($ch)]);
                key_release($m['a']['slot']); $j = $m['j']; $ms = (int)((microtime(true) - $m['t0']) * 1000);
                $r = parse_api($body, $code, $err); $r['key'] = $m['a']['mask']; $r['ms'] = $ms;
                log_call($jobs[$j]['path'], $jobs[$j]['payload'], $m['a'], $ms, $r);
                if ($r['ok']) key_report($m['a']['h'], true);
                elseif ($code === 429) key_report($m['a']['h'], false, 'Limite atteinte (429)', max(5.0, min(90.0, (float)($m['ra']->v ?: 20.0))));
                elseif ($code === 401 || $code === 403) key_report($m['a']['h'], false, 'Clé refusée (' . $code . ')', 300);
                elseif (empty($r['model_error'])) key_report($m['a']['h'], false, (string)$r['error']);
                if (!$r['ok'] && !empty($r['retryable']) && $tries[$j] < 4 && microtime(true) < $deadline) $queue[] = $j; else $res[$j] = $r;
            }
        }
    }
    curl_multi_close($mh);
    foreach ($jobs as $j => $_) $res[$j] ??= ['ok' => false, 'error' => 'Échec'];
    ksort($res); return $res;
}
function text_chain(bool $vision): array {
    $s = settings();
    $c = $vision ? [$s['vision_model'] ?: $s['text_model'], $s['text_model'], 'agnes-2.0-flash', 'agnes-3.0-flash'] : [$s['text_model'], 'agnes-2.0-flash'];
    return array_values(array_unique(array_filter($c)));
}
function image_chain(): array { $s = settings(); return array_values(array_unique(array_filter(array_merge([$s['image_model']], (array)$s['image_models'])))); }
/** Plusieurs appels texte/vision en parallèle. $reqs[i] = [messages, temperature, max_tokens, timeout] */
function chat_many(array $reqs, bool $vision = false): array {
    $out = []; foreach ($reqs as $i => $_) $out[$i] = ['ok' => false, 'error' => 'Non exécuté'];
    $pending = array_keys($reqs);
    foreach (text_chain($vision) as $model) {
        if (!$pending) break;
        $jobs = [];
        foreach ($pending as $i) { $q = $reqs[$i]; $jobs[$i] = ['path' => '/chat/completions', 'timeout' => (int)($q['timeout'] ?? 90),
            'payload' => ['model' => $model, 'messages' => $q['messages'], 'temperature' => (float)($q['temperature'] ?? 0.7), 'max_tokens' => (int)($q['max_tokens'] ?? 2500), 'reasoning_effort' => 'none', 'chat_template_kwargs' => ['enable_thinking' => false]]]; }
        $next = [];
        foreach (agnes_pool($jobs) as $i => $r) {
            if ($r['ok']) {
                $c = $r['data']['choices'][0]['message']['content'] ?? ''; if (is_array($c)) $c = implode('', array_map(fn($p) => $p['text'] ?? '', $c));
                $out[$i] = trim((string)$c) !== '' ? ['ok' => true, 'text' => (string)$c, 'key' => $r['key'] ?? '', 'ms' => $r['ms'] ?? 0] : ['ok' => false, 'error' => 'Réponse IA vide'];
            } else { $out[$i] = ['ok' => false, 'error' => $r['error']]; if (!empty($r['model_error'])) $next[] = $i; }
        }
        $pending = $next;
    }
    return $out;
}
function ai_chat(array $messages, array $o = []): string {
    $r = chat_many([['messages' => $messages, 'temperature' => $o['temperature'] ?? 0.7, 'max_tokens' => $o['max_tokens'] ?? 2500, 'timeout' => $o['timeout'] ?? 90]], !empty($o['vision']))[0];
    if (!$r['ok']) throw new Exception($r['error']);
    return $r['text'];
}
function fetch_bin(string $url): ?string {
    $ch = curl_init($url); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3]);
    $b = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ($b !== false && $code < 400) ? (string)$b : null;
}
function save_image_bin(string $bin, int $maxW = 1280): string {
    ensure_dirs(); $img = @imagecreatefromstring($bin);
    if ($img === false) throw new Exception("Image illisible.");
    $w = imagesx($img); $h = imagesy($img); $tw = min($w, $maxW); $th = (int)round($h * $tw / $w);
    $c = imagecreatetruecolor($tw, $th); imagefill($c, 0, 0, imagecolorallocate($c, 255, 255, 255)); imagecopyresampled($c, $img, 0, 0, 0, 0, $tw, $th, $w, $h); imagedestroy($img);
    $name = bin2hex(random_bytes(6)) . '.jpg'; imagejpeg($c, IMG_DIR . '/' . $name, 86); imagedestroy($c);
    return 'img:' . $name;
}
/** Plusieurs images en parallèle. $reqs[i] = [prompt, ratio] → [ok, file|error] */
function gen_images(array $reqs): array {
    $out = []; foreach ($reqs as $i => $_) $out[$i] = ['ok' => false, 'error' => 'Non exécuté'];
    $pending = array_keys($reqs); $size = (string)settings()['image_size'];
    foreach (image_chain() as $model) {
        if (!$pending) break;
        $jobs = [];
        foreach ($pending as $i) { $q = $reqs[$i]; $jobs[$i] = ['path' => '/images/generations', 'timeout' => 120,
            'payload' => ['model' => $model, 'prompt' => mb_substr((string)$q['prompt'], 0, 4000), 'size' => $size, 'ratio' => in_array($q['ratio'] ?? '', RATIOS, true) ? $q['ratio'] : '1:1', 'extra_body' => ['response_format' => 'b64_json']]]; }
        $next = [];
        foreach (agnes_pool($jobs) as $i => $r) {
            if ($r['ok']) {
                $d = $r['data']['data'][0] ?? []; $bin = null;
                if (!empty($d['b64_json'])) { $b = base64_decode((string)$d['b64_json'], true); if ($b !== false) $bin = $b; } elseif (!empty($d['url'])) $bin = fetch_bin((string)$d['url']);
                if ($bin) { try { $out[$i] = ['ok' => true, 'file' => save_image_bin($bin), 'model' => $model]; } catch (Throwable $e) { $out[$i] = ['ok' => false, 'error' => $e->getMessage()]; } }
                else $out[$i] = ['ok' => false, 'error' => 'Aucune image reçue'];
            } else { $out[$i] = ['ok' => false, 'error' => $r['error']]; if (!empty($r['model_error'])) $next[] = $i; }
        }
        $pending = $next;
    }
    return $out;
}
function ai_images(string $prompt, string $ratio, int $n): array {
    $n = (int)max(1, min(4, $n)); $reqs = []; for ($i = 0; $i < $n; $i++) $reqs[] = ['prompt' => $prompt, 'ratio' => $ratio];
    $files = []; $last = '';
    foreach (gen_images($reqs) as $r) { if ($r['ok']) $files[] = $r['file']; else $last = $r['error']; }
    if (!$files) throw new Exception($last ?: 'Génération d’image impossible');
    return $files;
}
function mock_pool(array $jobs): array {
    $out = [];
    foreach ($jobs as $i => $j) {
        if ($j['path'] === '/images/generations') {
            $im = imagecreatetruecolor(64, 48); imagefill($im, 0, 0, imagecolorallocate($im, mt_rand(0, 255), 90, 160)); ob_start(); imagepng($im); $png = ob_get_clean();
            $out[$i] = ['ok' => true, 'data' => ['data' => [['b64_json' => base64_encode($png)]]], 'key' => 'mock', 'ms' => 1];
        } else {
            $p = json_encode($j['payload']['messages']);
            if (stripos($p, 'questions') !== false && stripos($p, 'json') !== false) $c = '{"questions":[{"q":"Quel ton ?","options":["Formel","Chaleureux"]}]}';
            elseif (stripos($p, 'html complet') !== false || stripos($p, '<!doctype') !== false) $c = "```html\n<!doctype html><html><body><h1>Mock</h1><script>document.body.append('ok')</script></body></html>\n```";
            elseif (stripos($p, 'json') !== false) $c = '{"genre":"essai","category":"support","items":["a","b"],"frames":[{"caption":"Scène 1","prompt":"a cat"},{"caption":"Scène 2","prompt":"a dog"},{"caption":"Scène 3","prompt":"a bird"}],"nom":"Objet","titre":"T","description":"d","score":9,"fidelite":"OK","commentaire":"ok","verdict":"mieux","raisons":["ok"]}';
            else $c = 'Texte simulé.';
            $out[$i] = ['ok' => true, 'data' => ['choices' => [['message' => ['content' => $c]]]], 'key' => 'mock', 'ms' => 1];
        }
    }
    return $out;
}

/* ───────────────────────── Utilitaires texte / JSON ───────────────────── */
function extract_json(string $s): ?array {
    $s = trim($s); $s = preg_replace('/^```[a-zA-Z]*\s*|\s*```$/u', '', $s) ?? $s;
    foreach ([['{', '}'], ['[', ']']] as [$o, $c]) {
        $a = strpos($s, $o); $b = strrpos($s, $c);
        if ($a !== false && $b !== false && $b > $a) { $j = json_decode(substr($s, $a, $b - $a + 1), true); if (is_array($j)) return $j; }
    }
    return null;
}
function clean_output(string $s): string { $s = trim($s); $s = preg_replace('/^```[a-zA-Z]*\s*\n?|\n?```$/u', '', $s) ?? $s; return trim($s); }
function extract_code(string $s, string $pref = ''): array {
    if (preg_match('/```([a-zA-Z0-9+#_-]*)\s*\n(.*?)```/su', $s, $m)) return [strtolower($m[1]) ?: $pref, rtrim($m[2])];
    if (preg_match('/```([a-zA-Z0-9+#_-]*)\s*\n(.*)$/su', $s, $m)) return [strtolower($m[1]) ?: $pref, rtrim($m[2])];
    return [$pref, trim($s)];
}
function ctx_get(array $ctx, string $path) {
    $cur = $ctx;
    foreach (explode('.', $path) as $p) {
        if (is_array($cur) && array_key_exists($p, $cur)) $cur = $cur[$p];
        elseif (is_array($cur) && ctype_digit($p) && array_key_exists((int)$p, $cur)) $cur = $cur[(int)$p];
        else return null;
    }
    return $cur;
}
function value_text($v): string {
    if ($v === null) return '';
    if (is_string($v)) return str_starts_with($v, 'img:') ? '[image]' : $v;
    if (is_bool($v)) return $v ? 'oui' : 'non';
    if (is_scalar($v)) return (string)$v;
    if (is_array($v) && array_is_list($v) && !array_filter($v, fn($x) => !is_scalar($x))) return implode("\n", array_map('value_text', $v));
    $j = (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    return preg_replace('/"img:[a-f0-9]+\.jpg"/', '"[image]"', $j) ?? $j;
}
function resolve_tpl(string $tpl, array $ctx): string { return (string)preg_replace_callback('/\{\{\s*([A-Za-z0-9_.]+)\s*\}\}/', fn($m) => value_text(ctx_get($ctx, $m[1])), $tpl); }
function raw_ref(string $tpl, array $ctx) {
    if (preg_match('/^\s*\{\{\s*([A-Za-z0-9_.]+)\s*\}\}\s*$/', $tpl, $m)) return ctx_get($ctx, $m[1]);
    return resolve_tpl($tpl, $ctx);
}
function first_image($v): ?string {
    if (is_string($v) && str_starts_with($v, 'img:')) return $v;
    if (is_array($v)) foreach ($v as $x) { $r = first_image($x); if ($r) return $r; }
    return null;
}
function img_data_url(string $ref): string {
    $f = basename(substr($ref, 4));
    if (!preg_match('/^[a-f0-9]{12}\.jpg$/', $f) || !is_file(IMG_DIR . '/' . $f)) throw new Exception("Image introuvable.");
    $im = @imagecreatefromjpeg(IMG_DIR . '/' . $f);
    if ($im && imagesx($im) > 1024) { $h = (int)round(imagesy($im) * 1024 / imagesx($im)); $r = imagecreatetruecolor(1024, $h); imagecopyresampled($r, $im, 0, 0, 0, 0, 1024, $h, imagesx($im), imagesy($im)); ob_start(); imagejpeg($r, null, 84); $bin = (string)ob_get_clean(); }
    else $bin = (string)file_get_contents(IMG_DIR . '/' . $f);
    return 'data:image/jpeg;base64,' . base64_encode($bin);
}
function preview_text($v, int $n = 300): string { $t = value_text($v); return mb_strlen($t) > $n ? mb_substr($t, 0, $n) . '…' : $t; }
function cond_true(string $expr, array $ctx): bool {
    $e = trim(resolve_tpl($expr, $ctx));
    if (preg_match('/^(.*?)\s*(==|!=|contient|contains)\s*(.*)$/isu', $e, $m)) {
        $a = mb_strtolower(trim($m[1])); $b = mb_strtolower(trim($m[3], " \t\"'")); $a = trim($a, "\"'");
        return match (mb_strtolower($m[2])) { '==' => $a === $b, '!=' => $a !== $b, default => $b !== '' && str_contains($a, $b) };
    }
    return $e !== '' && !in_array(mb_strtolower($e), ['0', 'false', 'non', 'no', 'null', '[]'], true);
}

/* ───────────────────────── Validation de spécification ───────────────── */
function type_alias(string $t): string {
    static $m = ['text' => 'llm_text', 'llm' => 'llm_text', 'chat' => 'llm_text', 'txt2txt' => 'llm_text', 'agent' => 'llm_text', 'rewrite' => 'llm_text', 'translate' => 'llm_text', 'summarize' => 'llm_text',
        'img2txt' => 'vision', 'image_analysis' => 'vision', 'vision_analysis' => 'vision', 'analyze_image' => 'vision', 'ocr' => 'vision',
        'txt2img' => 'image_gen', 'image' => 'image_gen', 'generate_image' => 'image_gen', 'image_generation' => 'image_gen',
        'img2img' => 'image_remix', 'image_edit' => 'image_remix', 'image_to_image' => 'image_remix', 'remix' => 'image_remix', 'edit_image' => 'image_remix',
        'video' => 'storyboard', 'video_gen' => 'storyboard', 'txt2video' => 'storyboard', 'img2video' => 'storyboard', 'animation' => 'storyboard',
        'agent_forge' => 'forge_agent', 'meta_agent' => 'forge_agent', 'template' => 'compose', 'merge' => 'compose',
        'question' => 'ask', 'questions' => 'ask', 'ask_user' => 'ask', 'clarify' => 'ask', 'classify' => 'router', 'route' => 'router', 'branch' => 'router', 'condition' => 'router', 'classifier' => 'router',
        'loop' => 'refine', 'iterate' => 'refine', 'critique' => 'refine', 'transform' => 'data', 'tool' => 'data', 'parse' => 'data', 'split' => 'data', 'code' => 'code_gen', 'script' => 'code_gen',
        'web_app' => 'html_app', 'app' => 'html_app', 'html' => 'html_app', 'website' => 'html_app'];
    $t = strtolower(trim($t)); return $m[$t] ?? $t;
}
function in_alias(string $t): string {
    static $m = ['string' => 'text', 'longtext' => 'textarea', 'paragraph' => 'textarea', 'choice' => 'select', 'enum' => 'select', 'dropdown' => 'select',
        'int' => 'number', 'integer' => 'number', 'photo' => 'image', 'picture' => 'image', 'photos' => 'images', 'multi_image' => 'images', 'bool' => 'toggle', 'boolean' => 'toggle', 'checkbox' => 'toggle',
        'lines' => 'list', 'array' => 'list', 'csv' => 'file', 'textfile' => 'file', 'document' => 'file'];
    $t = strtolower(trim($t)); return $m[$t] ?? $t;
}
function tpl_roots(string $s): array { preg_match_all('/\{\{\s*([A-Za-z0-9_]+)(?:\.[A-Za-z0-9_.]+)?\s*\}\}/', $s, $m); return $m[1] ?? []; }
function step_extra_roots(string $type, string $id): array {
    return match ($type) { 'image_remix' => [$id . '_description'], 'image_gen' => [$id . '_prompt'], 'router' => [$id . '_why'], 'refine' => [$id . '_score', $id . '_history'], 'storyboard' => [$id . '_titre'], default => [] };
}
function validate_spec(array $s): array {
    $err = []; $warn = [];
    $spec = ['name' => trim(mb_substr((string)($s['name'] ?? ''), 0, 80)), 'icon' => mb_substr(trim((string)($s['icon'] ?? '✨')) ?: '✨', 0, 4),
             'description' => trim(mb_substr((string)($s['description'] ?? ''), 0, 400)), 'inputs' => [], 'steps' => [], 'outputs' => []];
    if ($spec['name'] === '') $err[] = 'name manquant';
    $roots = ['memory' => true]; $imageInputs = []; $seen = [];
    foreach (array_slice((array)($s['inputs'] ?? []), 0, 10) as $i => $in) {
        if (!is_array($in)) continue;
        $label = trim(mb_substr((string)($in['label'] ?? ''), 0, 80));
        $id = slug_id((string)($in['id'] ?? '')) ?: slug_id($label) ?: 'champ' . ($i + 1);
        if (isset($seen[$id])) { $err[] = "entrée en double : $id"; continue; } $seen[$id] = true;
        $type = in_alias((string)($in['type'] ?? 'text'));
        if (!in_array($type, INPUT_TYPES, true)) { $warn[] = "type d’entrée $id inconnu → text"; $type = 'text'; }
        $o = ['id' => $id, 'label' => $label ?: $id, 'type' => $type, 'required' => !empty($in['required']), 'help' => trim(mb_substr((string)($in['help'] ?? ''), 0, 200)),
              'default' => isset($in['default']) && is_scalar($in['default']) ? (string)$in['default'] : '', 'placeholder' => trim(mb_substr((string)($in['placeholder'] ?? ''), 0, 160))];
        if ($type === 'select') {
            $opts = array_values(array_filter(array_map(fn($x) => trim((string)(is_array($x) ? ($x['value'] ?? $x['label'] ?? '') : $x)), (array)($in['options'] ?? [])), fn($x) => $x !== ''));
            if (count($opts) < 2) $err[] = "entrée $id : select sans options"; $o['options'] = array_slice($opts, 0, 14);
            if ($o['default'] === '' && $opts) $o['default'] = $opts[0];
        }
        if ($type === 'image' || $type === 'images') $imageInputs[$id] = true;
        $roots[$id] = 'in'; $spec['inputs'][] = $o;
    }
    $steps = array_slice((array)($s['steps'] ?? []), 0, MAX_STEPS); if (!$steps) $err[] = 'aucune étape (steps)';
    $fields = ['prompt', 'system', 'image', 'instruction', 'idea', 'goal', 'context', 'template', 'each', 'reference', 'style', 'strength', 'ratio', 'frames', 'n', 'when', 'topic', 'max_questions', 'input', 'categories', 'criteria', 'rounds', 'threshold', 'op', 'source', 'arg', 'language'];
    $dataOps = ['lines', 'csv', 'json', 'join', 'count', 'unique', 'first', 'last', 'slice', 'pick']; $stepKinds = [];
    foreach ($steps as $i => $st) {
        if (!is_array($st)) continue;
        $type = type_alias((string)($st['type'] ?? ''));
        if (!isset(blocks()[$type])) { $err[] = "étape " . ($i + 1) . " : type « " . ($st['type'] ?? '?') . " » inconnu (types valides : " . implode(', ', array_keys(blocks())) . ")"; continue; }
        $id = slug_id((string)($st['id'] ?? '')) ?: $type . ($i + 1);
        if (isset($roots[$id])) { $err[] = "id d’étape en double ou en conflit avec une entrée : $id"; continue; }
        $o = ['id' => $id, 'type' => $type, 'label' => trim(mb_substr((string)($st['label'] ?? ''), 0, 90)) ?: blocks()[$type]['label'], 'why' => trim(mb_substr((string)($st['why'] ?? ''), 0, 240))];
        foreach ($fields as $f) if (isset($st[$f]) && (is_string($st[$f]) || is_numeric($st[$f]))) $o[$f] = mb_substr((string)$st[$f], 0, 8000);
        if (isset($st['temperature'])) $o['temperature'] = clampn($st['temperature'], 0, 1.2, 0.7);
        if (isset($st['max_tokens'])) $o['max_tokens'] = (int)clampn($st['max_tokens'], 200, 8000, 2000);
        foreach (['json', 'enhance'] as $f) if (isset($st[$f])) $o[$f] = (bool)$st[$f];
        $req = ['llm_text' => ['prompt'], 'vision' => ['image', 'prompt'], 'image_gen' => ['prompt'], 'image_remix' => ['image', 'instruction'], 'storyboard' => ['idea'], 'forge_agent' => ['goal'], 'compose' => ['template'],
                'ask' => ['topic'], 'router' => ['input', 'categories'], 'refine' => ['prompt'], 'data' => ['op', 'source'], 'html_app' => ['prompt'], 'code_gen' => ['prompt']][$type];
        foreach ($req as $f) if (trim((string)($o[$f] ?? '')) === '') $err[] = "étape $id ($type) : champ « $f » obligatoire";
        if ($type === 'data' && !in_array($o['op'] ?? '', $dataOps, true)) $err[] = "étape $id : op « " . ($o['op'] ?? '') . " » inconnue (valides : " . implode(', ', $dataOps) . ")";
        if (isset($o['each']) && !in_array($type, EACH_TYPES, true)) unset($o['each']);
        $hasEach = !empty($o['each']);
        foreach ($o as $f => $v) {
            if (!is_string($v) || in_array($f, ['label', 'why', 'type', 'id'], true)) continue;
            foreach (tpl_roots($v) as $r) {
                if (($r === 'item' || $r === 'index') && $hasEach) continue;
                if (!isset($roots[$r])) $err[] = "étape $id : variable {{{$r}}} inconnue ou définie plus tard (disponibles : " . implode(', ', array_keys($roots)) . ($hasEach ? ', item, index' : '') . ")";
            }
        }
        if (in_array($type, ['vision', 'image_remix'], true) && !empty($o['image'])) {
            if (!preg_match('/^\s*\{\{\s*([A-Za-z0-9_]+)(?:\.[A-Za-z0-9_.]+)?\s*\}\}\s*$/', (string)$o['image'], $m)) $err[] = "étape $id : « image » doit être une seule variable, ex. {{photo}}";
            elseif (($roots[$m[1]] ?? null) === 'in' && !isset($imageInputs[$m[1]])) $err[] = "étape $id : l’entrée « {$m[1]} » n’est pas de type image/images";
        }
        if ($type === 'image_gen' || $type === 'image_remix') $o['n'] = (int)clampn($o['n'] ?? 1, 1, 4, 1);
        if ($type === 'image_gen' && !empty($o['ratio']) && !str_contains((string)$o['ratio'], '{{') && !in_array($o['ratio'], RATIOS, true)) $o['ratio'] = '1:1';
        if ($type === 'ask') $o['max_questions'] = (int)clampn($o['max_questions'] ?? 3, 1, 4, 3);
        if ($type === 'refine') { $o['rounds'] = (int)clampn($o['rounds'] ?? 2, 1, 3, 2); $o['threshold'] = (int)clampn($o['threshold'] ?? 8, 1, 10, 8); }
        $roots[$id] = 'step:' . $type; $stepKinds[$id] = $type;
        foreach (step_extra_roots($type, $id) as $x) $roots[$x] = 'extra';
        $spec['steps'][] = $o;
    }
    $outRoots = array_diff_key($roots, ['item' => 1, 'index' => 1]);
    foreach (array_slice((array)($s['outputs'] ?? []), 0, 10) as $o) {
        if (!is_array($o)) continue;
        $type = strtolower((string)($o['type'] ?? 'text'));
        $type = ['list' => 'cards', 'json' => 'cards', 'images' => 'gallery', 'video' => 'slideshow', 'app' => 'html', 'web' => 'html', 'csv' => 'table'][$type] ?? $type;
        if (!in_array($type, OUTPUT_TYPES, true)) { $warn[] = "sortie de type $type inconnu → text"; $type = 'text'; }
        $from = trim((string)($o['from'] ?? '')); if ($from === '') { $err[] = 'une sortie n’a pas de « from »'; continue; }
        foreach (array_merge(tpl_roots($from), tpl_roots((string)($o['before'] ?? ''))) as $r) if (!isset($outRoots[$r])) $err[] = "sortie « from » : variable {{{$r}}} inconnue";
        $r1 = tpl_roots($from)[0] ?? ''; if (($stepKinds[$r1] ?? '') === 'storyboard') $type = 'slideshow';
        $spec['outputs'][] = ['type' => $type, 'title' => trim(mb_substr((string)($o['title'] ?? ''), 0, 80)) ?: 'Résultat', 'from' => $from, 'before' => trim((string)($o['before'] ?? ''))];
    }
    if (!$spec['outputs'] && $spec['steps']) {
        $l = end($spec['steps']); $map = ['llm_text' => 'markdown', 'vision' => 'markdown', 'image_gen' => 'gallery', 'image_remix' => 'gallery', 'storyboard' => 'slideshow', 'compose' => 'markdown', 'forge_agent' => 'text', 'ask' => 'text', 'router' => 'text', 'refine' => 'markdown', 'data' => 'cards', 'html_app' => 'html', 'code_gen' => 'code'];
        $spec['outputs'][] = ['type' => $map[$l['type']], 'title' => 'Résultat', 'from' => '{{' . $l['id'] . '}}', 'before' => ''];
        $warn[] = 'sortie ajoutée automatiquement';
    }
    return [$spec, array_values(array_unique($err)), $warn];
}
function spec_caps(array $spec): array {
    $c = []; foreach ($spec['steps'] ?? [] as $st) { $b = blocks()[$st['type']] ?? null; if ($b) $c[$b['cap']] = ['cap' => $b['cap'], 'native' => $b['native']]; }
    return array_values($c);
}
function spec_has_bulk(array $spec): bool { foreach ($spec['steps'] ?? [] as $s) if (!empty($s['each'])) return true; return false; }

/* ───────────────────────────── Moteur d’exécution ────────────────────── */
function sys_with_memory(string $system, string $memory): string {
    $s = trim($system) !== '' ? $system : "Tu es un assistant expert, précis et fiable.";
    $s .= "\nRéponds dans la langue de l'utilisateur, sauf consigne contraire. N'invente jamais de faits absents des données fournies.";
    if (trim($memory) !== '') $s .= "\n\nPRÉFÉRENCES APPRISES DE L'UTILISATEUR (à respecter) :\n" . $memory;
    return $s;
}
function llm_req(array $st, array $ctx, string $memory): array {
    $json = !empty($st['json']);
    $system = sys_with_memory(resolve_tpl((string)($st['system'] ?? ''), $ctx), $memory) . ($json ? "\nRéponds UNIQUEMENT par un JSON valide, sans texte autour ni balises." : '');
    return ['messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => resolve_tpl((string)$st['prompt'], $ctx)]],
            'temperature' => $st['temperature'] ?? ($json ? 0.2 : 0.7), 'max_tokens' => $st['max_tokens'] ?? 2500, 'json' => $json];
}
function vision_req(array $st, array $ctx, string $memory, ?string $img): array {
    $json = !empty($st['json']);
    return ['messages' => [['role' => 'system', 'content' => sys_with_memory("Tu es un analyste visuel rigoureux : tu décris uniquement ce qui est réellement visible.", $memory)],
        ['role' => 'user', 'content' => [['type' => 'text', 'text' => resolve_tpl((string)$st['prompt'], $ctx) . ($json ? "\n\nRéponds UNIQUEMENT par un JSON valide." : '')], ['type' => 'image_url', 'image_url' => ['url' => img_data_url((string)$img)]]]]],
        'temperature' => $st['temperature'] ?? 0.3, 'max_tokens' => $st['max_tokens'] ?? 1800, 'timeout' => 100, 'json' => $json];
}
function enhance_req(string $prompt): array {
    return ['messages' => [['role' => 'system', 'content' => "You are an expert prompt writer for text-to-image models. Rewrite the user's request as ONE vivid English prompt (max 120 words): subject, action, setting, composition, lighting, colors, medium/style, mood. Keep every explicit constraint (text to display, colors, number of items). Output only the prompt."], ['role' => 'user', 'content' => $prompt]], 'temperature' => 0.6, 'max_tokens' => 400, 'timeout' => 45];
}
function image_prompt(array $st, array $ctx): string {
    $p = resolve_tpl((string)$st['prompt'], $ctx); $style = resolve_tpl((string)($st['style'] ?? ''), $ctx); return $style !== '' ? "$p. Style : $style" : $p;
}
function each_list(string $each, array $ctx): array {
    $list = raw_ref($each, $ctx);
    if (is_string($list)) { $d = json_decode($list, true); $list = is_array($d) ? $d : array_values(array_filter(array_map('trim', preg_split('/\R/u', $list) ?: []))); }
    return is_array($list) ? array_values($list) : [];
}
/** Exécute une étape (ou une phase d'étape). Retourne ['v'=>valeur] | ['more'=>true] | ['pause'=>questions] | ['skipped'=>true] */
function exec_step(array $st, array &$ctx, string $memory, int $phase, bool $bulk): array {
    $id = $st['id'];
    if (!empty($st['when']) && !cond_true((string)$st['when'], $ctx)) return ['v' => '', 'skipped' => true];
    if (!empty($st['each']) && in_array($st['type'], EACH_TYPES, true)) return exec_each($st, $ctx, $memory, $phase);
    switch ($st['type']) {
        case 'compose': return ['v' => resolve_tpl((string)$st['template'], $ctx)];

        case 'data': {
            $src = raw_ref((string)$st['source'], $ctx); $arg = resolve_tpl((string)($st['arg'] ?? ''), $ctx); $op = $st['op'];
            $arr = is_array($src) ? $src : [];
            switch ($op) {
                case 'lines': return ['v' => array_values(array_filter(array_map('trim', preg_split('/\R/u', value_text($src)) ?: []), fn($x) => $x !== ''))];
                case 'csv': {
                    $rows = array_values(array_filter(preg_split('/\R/u', trim(value_text($src))) ?: [], fn($l) => trim($l) !== '')); if (!$rows) return ['v' => []];
                    $d = ','; foreach ([';', "\t", ','] as $c) if (substr_count($rows[0], $c) > substr_count($rows[0], $d) || ($c === ';' && substr_count($rows[0], ';') > 0 && substr_count($rows[0], ',') === 0)) { $d = $c; }
                    $head = array_map('trim', str_getcsv($rows[0], $d)); $out = [];
                    foreach (array_slice($rows, 1, 500) as $l) { $c = str_getcsv($l, $d); $r = []; foreach ($head as $k => $h) $r[$h !== '' ? $h : 'col' . ($k + 1)] = trim((string)($c[$k] ?? '')); $out[] = $r; }
                    return ['v' => $out];
                }
                case 'json': { $j = json_decode(value_text($src), true); if ($j === null) $j = extract_json(value_text($src)); return ['v' => $j ?? []]; }
                case 'join': return ['v' => implode($arg !== '' ? str_replace('\n', "\n", $arg) : "\n\n", array_map('value_text', $arr))];
                case 'count': return ['v' => (string)count($arr)];
                case 'unique': return ['v' => array_values(array_unique(array_map('value_text', $arr)))];
                case 'first': return ['v' => $arr[0] ?? ''];
                case 'last': return ['v' => $arr ? end($arr) : ''];
                case 'slice': { [$a, $b] = array_pad(array_map('intval', explode(',', $arg ?: '0,10')), 2, 10); return ['v' => array_slice($arr, $a, $b)]; }
                case 'pick': return ['v' => array_values(array_map(fn($x) => is_array($x) ? ($x[$arg] ?? '') : '', $arr))];
            }
            return ['v' => ''];
        }

        case 'forge_agent': {
            $goal = resolve_tpl((string)$st['goal'], $ctx); $context = resolve_tpl((string)($st['context'] ?? ''), $ctx);
            $out = ai_chat([['role' => 'system', 'content' => "Tu es un ingénieur de prompts. Tu écris le PROMPT SYSTÈME d'un agent IA expert, parfaitement adapté au contexte fourni. Structure : rôle précis, public et registre, méthode en étapes, contraintes absolues (faits, noms, chiffres, forme), format de sortie (uniquement le résultat, sans préambule). 120 à 250 mots. Réponds UNIQUEMENT par le prompt système."],
                ['role' => 'user', 'content' => "OBJECTIF DE L'AGENT :\n$goal\n\nCONTEXTE DÉTECTÉ :\n$context"]], ['temperature' => 0.6, 'max_tokens' => 900]);
            return ['v' => clean_output($out)];
        }

        case 'llm_text': {
            $q = llm_req($st, $ctx, $memory); $out = ai_chat($q['messages'], $q);
            if ($q['json']) {
                $j = extract_json($out);
                if ($j === null) { $q['messages'][] = ['role' => 'assistant', 'content' => $out]; $q['messages'][] = ['role' => 'user', 'content' => "Ce n'est pas du JSON valide. Renvoie uniquement le JSON."]; $j = extract_json(ai_chat($q['messages'], $q)); }
                if ($j === null) throw new Exception("L'IA n'a pas renvoyé de JSON exploitable.");
                return ['v' => $j];
            }
            return ['v' => clean_output($out)];
        }

        case 'vision': {
            $img = first_image(raw_ref((string)$st['image'], $ctx)); if (!$img) throw new Exception("Aucune image fournie à analyser.");
            $q = vision_req($st, $ctx, $memory, $img); $out = ai_chat($q['messages'], $q + ['vision' => true]);
            if ($q['json']) { $j = extract_json($out); if ($j === null) throw new Exception("L'analyse d'image n'a pas renvoyé de JSON."); return ['v' => $j]; }
            return ['v' => clean_output($out)];
        }

        case 'image_gen': {
            $p = image_prompt($st, $ctx);
            if (!(isset($st['enhance']) && $st['enhance'] === false)) { try { $p = clean_output(ai_chat(enhance_req($p)['messages'], enhance_req($p))) ?: $p; } catch (Throwable $e) {} }
            $files = ai_images($p, resolve_tpl((string)($st['ratio'] ?? '1:1'), $ctx), (int)resolve_tpl((string)($st['n'] ?? 1), $ctx));
            $ctx[$id . '_prompt'] = $p; return ['v' => count($files) === 1 ? $files[0] : $files];
        }

        case 'image_remix': {
            $S = &$ctx['__st'][$id];
            if ($phase === 0) {
                $img = first_image(raw_ref((string)$st['image'], $ctx)); if (!$img) throw new Exception("Aucune image à retoucher.");
                $instr = resolve_tpl((string)$st['instruction'], $ctx); $faithful = !str_contains(strtolower(resolve_tpl((string)($st['strength'] ?? 'fidele'), $ctx)), 'libre');
                $desc = ai_chat([['role' => 'user', 'content' => [['type' => 'text', 'text' => "Describe this image in exhaustive detail so that it could be recreated faithfully by an image generator: subjects (appearance, pose, clothing, expression), objects, exact composition and framing, camera angle, background, colors, lighting, materials, art style/medium, any visible text. Plain text, 150-250 words."], ['type' => 'image_url', 'image_url' => ['url' => img_data_url($img)]]]]], ['vision' => true, 'temperature' => 0.2, 'max_tokens' => 700, 'timeout' => 100]);
                $merge = ai_chat([['role' => 'system', 'content' => "You write prompts for a text-to-image model. Given a detailed DESCRIPTION of an existing image and a requested CHANGE, write ONE final English prompt (max 180 words) describing the resulting image. " . ($faithful ? "Keep EVERYTHING not mentioned by the change strictly identical: same composition, subjects, colors, framing, style." : "Keep the general spirit and subject but you may reinterpret composition and details freely.") . " Output only the prompt."], ['role' => 'user', 'content' => "DESCRIPTION:\n$desc\n\nCHANGE:\n$instr"]], ['temperature' => 0.4, 'max_tokens' => 500]);
                $S = ['prompt' => clean_output($merge), 'desc' => clean_output($desc)]; return ['more' => true, 'status' => 'Image décrite, génération…'];
            }
            $files = ai_images((string)($S['prompt'] ?? ''), resolve_tpl((string)($st['ratio'] ?? '1:1'), $ctx), (int)resolve_tpl((string)($st['n'] ?? 1), $ctx));
            $ctx[$id . '_description'] = $S['desc'] ?? ''; return ['v' => count($files) === 1 ? $files[0] : $files];
        }

        case 'storyboard': {
            $S = &$ctx['__st'][$id];
            if ($phase === 0) {
                $idea = resolve_tpl((string)$st['idea'], $ctx); $nf = (int)max(3, min(6, (int)resolve_tpl((string)($st['frames'] ?? 4), $ctx) ?: 4)); $style = resolve_tpl((string)($st['style'] ?? ''), $ctx); $anchor = '';
                if (!empty($st['reference'])) { $ref = first_image(raw_ref((string)$st['reference'], $ctx)); if ($ref) $anchor = ai_chat([['role' => 'user', 'content' => [['type' => 'text', 'text' => "Describe in English the visual universe of this image (subjects, colors, lighting, style) in 80 words, to keep a video storyboard consistent with it."], ['type' => 'image_url', 'image_url' => ['url' => img_data_url($ref)]]]]], ['vision' => true, 'max_tokens' => 300, 'timeout' => 100]); }
                $plan = ai_chat([['role' => 'system', 'content' => sys_with_memory("Tu es réalisateur et storyboarder. Tu transformes une idée en séquence de $nf images clés racontant une progression (début, développement, fin). Chaque 'prompt' est en ANGLAIS, autonome, détaillé (sujet, action, décor, plan, lumière) ; tous partagent EXACTEMENT le même style visuel et les mêmes personnages/objets décrits de façon identique. Chaque 'caption' est une légende courte en français. Réponds UNIQUEMENT en JSON : {\"titre\":\"...\",\"style_global\":\"...\",\"frames\":[{\"caption\":\"...\",\"prompt\":\"...\"}]}", $memory)],
                    ['role' => 'user', 'content' => "IDÉE : $idea\nSTYLE DEMANDÉ : " . ($style ?: 'libre, cohérent') . ($anchor ? "\nUNIVERS DE RÉFÉRENCE : $anchor" : '')]], ['temperature' => 0.6, 'max_tokens' => 2200]);
                $j = extract_json($plan); $frames = is_array($j['frames'] ?? null) ? array_slice(array_values($j['frames']), 0, $nf) : [];
                if (count($frames) < 2) throw new Exception("Le scénario du storyboard est invalide.");
                $S = ['frames' => $frames, 'global' => (string)($j['style_global'] ?? $style), 'titre' => (string)($j['titre'] ?? '')]; return ['more' => true, 'status' => 'Scénario écrit, génération des images clés…'];
            }
            $ratio = resolve_tpl((string)($st['ratio'] ?? '16:9'), $ctx); $reqs = [];
            foreach ($S['frames'] as $f) $reqs[] = ['prompt' => trim(($S['global'] ?? '') . '. ' . (string)($f['prompt'] ?? '')), 'ratio' => $ratio];
            $res = gen_images($reqs); $out = []; $last = '';
            foreach ($res as $i => $r) { if ($r['ok']) $out[] = ['image' => $r['file'], 'caption' => (string)($S['frames'][$i]['caption'] ?? '')]; else $last = $r['error']; }
            if (count($out) < 2) throw new Exception($last ?: "Images clés non générées.");
            $ctx[$id . '_titre'] = $S['titre'] ?? ''; return ['v' => $out];
        }

        case 'ask': {
            if ($bulk) return ['v' => '(non précisé — traitement en lot)'];
            $n = (int)$st['max_questions'];
            $out = ai_chat([['role' => 'system', 'content' => "Tu aides à lever les ambiguïtés avant un traitement. À partir du CONTEXTE et du SUJET, pose au maximum $n questions courtes, concrètes et réellement utiles (pas de questions dont la réponse est déjà dans le contexte). Pour chaque question propose 2 à 4 réponses possibles dans « options ». S'il n'y a rien d'utile à demander, renvoie une liste vide. Réponds UNIQUEMENT en JSON : {\"questions\":[{\"q\":\"...\",\"options\":[\"...\"]}]}"],
                ['role' => 'user', 'content' => "SUJET : " . resolve_tpl((string)$st['topic'], $ctx) . "\n\nCONTEXTE :\n" . resolve_tpl((string)($st['context'] ?? ''), $ctx)]], ['temperature' => 0.4, 'max_tokens' => 700]);
            $j = extract_json($out); $qs = [];
            foreach (array_slice((array)($j['questions'] ?? []), 0, $n) as $q) if (is_array($q) && !empty($q['q'])) $qs[] = ['q' => (string)$q['q'], 'options' => array_slice(array_map('strval', (array)($q['options'] ?? [])), 0, 4)];
            if (!$qs) return ['v' => '(aucune précision nécessaire)'];
            $ctx['__st'][$id] = ['questions' => $qs]; return ['pause' => $qs];
        }

        case 'router': {
            $cats = array_values(array_filter(array_map('trim', preg_split('/[|\n,;]+/u', resolve_tpl((string)$st['categories'], $ctx)) ?: []))); if (!$cats) throw new Exception("Aucune catégorie.");
            $out = ai_chat([['role' => 'system', 'content' => "Tu es un classificateur. Choisis la SEULE catégorie la plus adaptée parmi : " . implode(' | ', $cats) . ". " . resolve_tpl((string)($st['criteria'] ?? ''), $ctx) . " Réponds UNIQUEMENT en JSON : {\"category\":\"<une catégorie exacte>\",\"reason\":\"1 phrase\"}"],
                ['role' => 'user', 'content' => value_text(raw_ref((string)$st['input'], $ctx))]], ['temperature' => 0.1, 'max_tokens' => 300]);
            $j = extract_json($out) ?? []; $cat = trim((string)($j['category'] ?? '')); $pick = $cats[0];
            foreach ($cats as $c) if (mb_strtolower($c) === mb_strtolower($cat)) { $pick = $c; break; }
            $ctx[$id . '_why'] = (string)($j['reason'] ?? ''); return ['v' => $pick];
        }

        case 'refine': {
            $S = &$ctx['__st'][$id]; $rounds = (int)$st['rounds']; $thr = (int)$st['threshold'];
            if ($phase === 0) {
                $q = llm_req($st, $ctx, $memory); $draft = clean_output(ai_chat($q['messages'], $q));
                $S = ['draft' => $draft, 'hist' => []]; if ($rounds < 1) return ['v' => $draft];
                return ['more' => true, 'status' => 'Premier jet écrit, critique en cours…'];
            }
            $crit = resolve_tpl((string)($st['criteria'] ?? 'clarté, fidélité aux faits, style adapté, concision'), $ctx);
            $c = ai_chat([['role' => 'system', 'content' => "Tu es un critique exigeant. Évalue le TEXTE selon ces critères : $crit. Réponds UNIQUEMENT en JSON : {\"score\":<1-10>,\"problemes\":[\"...\"],\"corrections\":[\"consigne précise d'amélioration\"]}"],
                ['role' => 'user', 'content' => "CONSIGNE INITIALE :\n" . resolve_tpl((string)$st['prompt'], $ctx) . "\n\nTEXTE :\n" . $S['draft']]], ['temperature' => 0.2, 'max_tokens' => 700]);
            $j = extract_json($c) ?? []; $score = (int)($j['score'] ?? 0);
            $S['hist'][] = ['tour' => $phase, 'score' => $score, 'problemes' => (array)($j['problemes'] ?? [])];
            $ctx[$id . '_score'] = (string)$score; $ctx[$id . '_history'] = $S['hist'];
            if ($score >= $thr || $phase >= $rounds) return ['v' => $S['draft']];
            $q = llm_req($st, $ctx, $memory);
            $S['draft'] = clean_output(ai_chat(array_merge($q['messages'], [['role' => 'assistant', 'content' => $S['draft']], ['role' => 'user', 'content' => "Améliore ce texte en appliquant ces corrections, sans rien inventer :\n- " . implode("\n- ", array_map('value_text', (array)($j['corrections'] ?? $j['problemes'] ?? []))) . "\nRéponds uniquement par le texte amélioré."]]), $q));
            return ['more' => true, 'status' => "Tour $phase : score $score/10, amélioration appliquée…"];
        }

        case 'html_app': {
            $out = ai_chat([['role' => 'system', 'content' => sys_with_memory("Tu es un développeur front-end senior. Écris une application web COMPLÈTE et FONCTIONNELLE dans UN SEUL fichier HTML complet (<!doctype html>), CSS et JavaScript inclus, SANS aucune dépendance externe ni appel réseau. Interface en français, responsive, soignée (thème sombre ou clair cohérent), accessible, avec une vraie logique (calculs, état, validations). Sauvegarde éventuelle via localStorage dans try/catch. Réponds UNIQUEMENT par le code dans un bloc ```html.", $memory)],
                ['role' => 'user', 'content' => resolve_tpl((string)$st['prompt'], $ctx)]], ['temperature' => 0.4, 'max_tokens' => 8000, 'timeout' => 140]);
            [, $code] = extract_code($out, 'html'); if (stripos($code, '<html') === false && stripos($code, '<!doctype') === false) throw new Exception("L'IA n'a pas renvoyé de page HTML complète.");
            return ['v' => $code];
        }

        case 'code_gen': {
            $lang = resolve_tpl((string)($st['language'] ?? 'python'), $ctx) ?: 'python';
            $out = ai_chat([['role' => 'system', 'content' => sys_with_memory("Tu es un ingénieur logiciel senior. Écris du code $lang propre, commenté en français, avec gestion d'erreurs, prêt à l'emploi. Réponds UNIQUEMENT par le code dans un seul bloc ```$lang.", $memory)],
                ['role' => 'user', 'content' => resolve_tpl((string)$st['prompt'], $ctx)]], ['temperature' => 0.3, 'max_tokens' => 6000, 'timeout' => 140]);
            [$l, $code] = extract_code($out, $lang); return ['v' => ['language' => $l ?: $lang, 'code' => $code]];
        }
    }
    throw new Exception('Bloc inconnu : ' . $st['type']);
}
/** « each » : traite une liste PAR LOTS en parallèle (chaque phase = un lot). */
function exec_each(array $st, array &$ctx, string $memory, int $phase): array {
    $id = $st['id']; $img = $st['type'] === 'image_gen'; $chunk = $img ? 4 : 8; $cap = $img ? 24 : 80;
    $list = array_slice(each_list((string)$st['each'], $ctx), 0, $cap); $total = count($list);
    if ($phase === 0) $ctx['__st'][$id] = ['out' => []];
    $off = $phase * $chunk; $slice = array_slice($list, $off, $chunk); $out = [];
    $items = []; foreach ($slice as $k => $it) { $c = $ctx; $c['item'] = $it; $c['index'] = $off + $k + 1; $items[] = $c; }
    switch ($st['type']) {
        case 'compose': foreach ($items as $c) $out[] = resolve_tpl((string)$st['template'], $c); break;
        case 'llm_text': {
            $reqs = array_map(fn($c) => llm_req($st, $c, $memory), $items); $res = chat_many($reqs);
            foreach ($res as $i => $r) { $json = $reqs[$i]['json']; if (!$r['ok']) { $out[] = $json ? ['erreur' => $r['error']] : '⚠ ' . $r['error']; continue; } if ($json) { $j = extract_json($r['text']); $out[] = $j ?? ['erreur' => 'JSON invalide', 'brut' => mb_substr($r['text'], 0, 200)]; } else $out[] = clean_output($r['text']); }
            break;
        }
        case 'vision': {
            $reqs = []; $map = [];
            foreach ($items as $i => $c) { $im = first_image(raw_ref((string)$st['image'], $c)); if ($im) { $map[count($reqs)] = $i; $reqs[] = vision_req($st, $c, $memory, $im); } }
            $res = $reqs ? chat_many($reqs, true) : []; $out = array_fill(0, count($items), !empty($st['json']) ? ['erreur' => 'Aucune image'] : '⚠ Aucune image');
            foreach ($res as $k => $r) { $i = $map[$k]; $json = $reqs[$k]['json']; if (!$r['ok']) { $out[$i] = $json ? ['erreur' => $r['error']] : '⚠ ' . $r['error']; continue; } if ($json) { $j = extract_json($r['text']); $out[$i] = $j ?? ['erreur' => 'JSON invalide']; } else $out[$i] = clean_output($r['text']); }
            break;
        }
        case 'image_gen': {
            $prompts = array_map(fn($c) => image_prompt($st, $c), $items);
            if (!(isset($st['enhance']) && $st['enhance'] === false)) { $er = chat_many(array_map(fn($p) => enhance_req($p), $prompts)); foreach ($er as $i => $r) if ($r['ok']) $prompts[$i] = clean_output($r['text']) ?: $prompts[$i]; }
            $reqs = []; foreach ($items as $i => $c) $reqs[] = ['prompt' => $prompts[$i], 'ratio' => resolve_tpl((string)($st['ratio'] ?? '1:1'), $c)];
            foreach (gen_images($reqs) as $r) $out[] = $r['ok'] ? $r['file'] : '⚠ ' . $r['error'];
            break;
        }
    }
    $ctx['__st'][$id]['out'] = array_merge($ctx['__st'][$id]['out'], $out);
    $more = $off + $chunk < $total;
    if ($more) return ['more' => true, 'status' => min($total, $off + $chunk) . " / $total traités", 'progress' => [min($total, $off + $chunk), $total]];
    return ['v' => $ctx['__st'][$id]['out']];
}
function outputs_resolved(array $spec, array $ctx): array {
    $o = [];
    foreach ($spec['outputs'] as $out) {
        $v = raw_ref($out['from'], $ctx); $b = $out['before'] !== '' ? raw_ref($out['before'], $ctx) : null;
        if ($v === null || $v === '' || $v === []) continue;
        $o[] = ['type' => $out['type'], 'title' => $out['title'], 'value' => $v, 'before' => $b];
    }
    return $o;
}
function public_ctx(array $ctx): array { unset($ctx['__st'], $ctx['__bulk']); return $ctx; }

/* ───────────────────────────── Modèles d'apps ────────────────────────── */
function templates(): array {
    $T = [];
    $T['atelier_texte'] = ['name' => 'Atelier d’écriture intelligent', 'icon' => '✒️', 'description' => 'Comprend le genre du texte, vous pose les bonnes questions, forge un agent spécialiste, réécrit en boucle qualité puis contrôle la fidélité.',
        'inputs' => [
            ['id' => 'texte', 'label' => 'Votre texte', 'type' => 'textarea', 'required' => true, 'placeholder' => 'Collez ici le texte à améliorer…', 'help' => 'Discours, poème, article, e-mail, scénario… l’IA détecte le genre.'],
            ['id' => 'objectif', 'label' => 'Niveau d’intervention', 'type' => 'select', 'options' => ['Corriger seulement', 'Améliorer le style', 'Réécrire en profondeur'], 'default' => 'Améliorer le style'],
            ['id' => 'consigne', 'label' => 'Consigne (facultatif)', 'type' => 'text', 'placeholder' => 'ex. plus direct, garder les vers']],
        'steps' => [
            ['id' => 'contexte', 'type' => 'llm_text', 'label' => 'Comprendre le texte', 'why' => 'Détecte genre, ton, public et ce qu’il ne faut jamais changer.', 'json' => true, 'temperature' => 0.2,
             'prompt' => "Analyse ce texte et réponds en JSON : {\"genre\":\"\",\"langue\":\"\",\"registre\":\"\",\"public\":\"\",\"ton\":\"\",\"forme_a_respecter\":\"\",\"elements_a_preserver\":[\"noms propres, chiffres, citations…\"],\"points_faibles\":[\"\"]}\n\nTEXTE :\n{{texte}}"],
            ['id' => 'precisions', 'type' => 'ask', 'label' => 'Quelques questions', 'why' => 'L’IA lève les ambiguïtés avant de réécrire.', 'topic' => "Intention de l'auteur pour ce texte (objectif : {{objectif}} ; consigne : {{consigne}})", 'context' => '{{contexte}}', 'max_questions' => 2],
            ['id' => 'expert', 'type' => 'forge_agent', 'label' => 'Forger l’agent spécialiste', 'why' => 'L’IA écrit elle-même le prompt d’un rédacteur expert de CE genre.', 'goal' => "Réécrire ce texte avec le niveau d'intervention « {{objectif}} ». Consigne : {{consigne}}\nPrécisions de l'auteur : {{precisions}}", 'context' => '{{contexte}}'],
            ['id' => 'version', 'type' => 'refine', 'label' => 'Réécrire et affiner', 'why' => 'Écrit, se critique, s’améliore jusqu’au score visé.', 'system' => '{{expert}}', 'criteria' => 'fidélité aux faits et à la voix de l’auteur, clarté, rythme, absence de tournures d’IA', 'rounds' => 2, 'threshold' => 8, 'max_tokens' => 4000,
             'prompt' => "Niveau d'intervention : {{objectif}}\nConsigne : {{consigne}}\nPrécisions : {{precisions}}\nContexte : {{contexte}}\n\nTEXTE ORIGINAL :\n{{texte}}\n\nRéponds uniquement par le texte final."],
            ['id' => 'controle', 'type' => 'llm_text', 'label' => 'Contrôler la fidélité', 'why' => 'Vérifie qu’aucun fait n’a été inventé ou déformé.', 'json' => true,
             'prompt' => "Compare ORIGINAL et NOUVEAU. JSON : {\"score\":0-10,\"fidelite\":\"OK ou ALERTE\",\"commentaire\":\"2 phrases\",\"elements_modifies_a_verifier\":[\"\"]}\n\nORIGINAL :\n{{texte}}\n\nNOUVEAU :\n{{version}}"]],
        'outputs' => [['type' => 'markdown', 'title' => 'Texte amélioré', 'from' => '{{version}}'], ['type' => 'cards', 'title' => 'Contrôle qualité', 'from' => '{{controle}}'], ['type' => 'cards', 'title' => 'Ce que l’IA a compris', 'from' => '{{contexte}}']]];
    $T['analyse_image'] = ['name' => 'Analyseur d’image', 'icon' => '🔍', 'description' => 'Décrit, analyse ou interroge n’importe quelle image.',
        'inputs' => [['id' => 'photo', 'label' => 'Image à analyser', 'type' => 'image', 'required' => true], ['id' => 'question', 'label' => 'Votre question (facultatif)', 'type' => 'text', 'placeholder' => 'ex. Que lit-on sur l’étiquette ?']],
        'steps' => [['id' => 'analyse', 'type' => 'vision', 'label' => 'Regarder l’image', 'why' => 'L’IA observe l’image et répond.', 'image' => '{{photo}}', 'prompt' => "Analyse cette image : sujet, contexte, détails importants, texte visible, ambiance. Question de l'utilisateur : {{question}}. Structure la réponse avec de courts titres."]],
        'outputs' => [['type' => 'markdown', 'title' => 'Analyse', 'from' => '{{analyse}}']]];
    $T['studio_image'] = ['name' => 'Studio d’images', 'icon' => '🎨', 'description' => 'Transforme une idée en images, avec prompt optimisé automatiquement.',
        'inputs' => [['id' => 'idee', 'label' => 'Votre idée', 'type' => 'textarea', 'required' => true, 'placeholder' => 'ex. un phare au bord d’une falaise sous l’orage'],
            ['id' => 'style', 'label' => 'Style', 'type' => 'select', 'options' => ['Photo réaliste', 'Illustration', 'Aquarelle', 'Rendu 3D', 'Manga', 'Minimaliste'], 'default' => 'Photo réaliste'],
            ['id' => 'format', 'label' => 'Format', 'type' => 'select', 'options' => ['1:1', '16:9', '9:16', '4:3', '3:4'], 'default' => '1:1']],
        'steps' => [['id' => 'images', 'type' => 'image_gen', 'label' => 'Créer 4 variantes', 'why' => 'Le prompt est enrichi puis envoyé en parallèle au modèle d’image.', 'prompt' => '{{idee}}', 'style' => '{{style}}', 'ratio' => '{{format}}', 'n' => 4]],
        'outputs' => [['type' => 'gallery', 'title' => 'Images', 'from' => '{{images}}']]];
    $T['remix_image'] = ['name' => 'Retouche d’image par l’IA', 'icon' => '🪄', 'description' => 'Modifie une photo en gardant son esprit (émulation image→image).',
        'inputs' => [['id' => 'photo', 'label' => 'Image de départ', 'type' => 'image', 'required' => true], ['id' => 'changement', 'label' => 'Ce qu’il faut changer', 'type' => 'textarea', 'required' => true, 'placeholder' => 'ex. passer en ambiance nuit avec des néons'],
            ['id' => 'fidelite', 'label' => 'Fidélité', 'type' => 'select', 'options' => ['Fidèle', 'Libre'], 'default' => 'Fidèle', 'help' => 'Fidèle = même composition ; Libre = réinterprétation.']],
        'steps' => [['id' => 'remix', 'type' => 'image_remix', 'label' => 'Décrire → modifier → regénérer', 'why' => 'L’API gratuite n’a pas image→image : ce bloc l’émule.', 'image' => '{{photo}}', 'instruction' => '{{changement}}', 'strength' => '{{fidelite}}', 'n' => 2]],
        'outputs' => [['type' => 'compare', 'title' => 'Avant / après', 'from' => '{{remix}}', 'before' => '{{photo}}'], ['type' => 'text', 'title' => 'Description détectée', 'from' => '{{remix_description}}']]];
    $T['storyboard'] = ['name' => 'Vidéo storyboard animée', 'icon' => '🎞️', 'description' => 'Fabrique une courte « vidéo » : scénario, images clés cohérentes, diaporama animé.',
        'inputs' => [['id' => 'idee', 'label' => 'Idée de la vidéo', 'type' => 'textarea', 'required' => true, 'placeholder' => 'ex. un renard découvre une ville futuriste'],
            ['id' => 'nb', 'label' => 'Nombre d’images clés', 'type' => 'select', 'options' => ['4', '5', '6'], 'default' => '4'], ['id' => 'ref', 'label' => 'Image de référence (facultatif)', 'type' => 'image', 'help' => 'Garde le même univers visuel.']],
        'steps' => [['id' => 'film', 'type' => 'storyboard', 'label' => 'Écrire et illustrer', 'why' => 'Scénario → images cohérentes → diaporama.', 'idea' => '{{idee}}', 'frames' => '{{nb}}', 'ratio' => '16:9', 'reference' => '{{ref}}']],
        'outputs' => [['type' => 'slideshow', 'title' => 'Votre vidéo animée', 'from' => '{{film}}']]];
    $T['fiche_produit'] = ['name' => 'Fiche produit depuis une photo', 'icon' => '🛍️', 'description' => 'Analyse la photo d’un produit, rédige la fiche marketing et crée un visuel.',
        'inputs' => [['id' => 'photo', 'label' => 'Photo du produit', 'type' => 'image', 'required' => true], ['id' => 'cible', 'label' => 'Public visé', 'type' => 'text', 'placeholder' => 'ex. jeunes actifs urbains']],
        'steps' => [['id' => 'produit', 'type' => 'vision', 'label' => 'Analyser le produit', 'why' => 'Extrait ce qui est réellement visible.', 'image' => '{{photo}}', 'json' => true, 'prompt' => "Analyse ce produit. JSON : {\"nom\":\"\",\"categorie\":\"\",\"couleurs\":[\"\"],\"matieres\":[\"\"],\"caracteristiques\":[\"\"],\"etat\":\"\"}"],
            ['id' => 'fiche', 'type' => 'llm_text', 'label' => 'Rédiger la fiche', 'why' => 'Texte marketing sans rien inventer.', 'temperature' => 0.7, 'max_tokens' => 1500, 'prompt' => "Rédige une fiche produit (titre, accroche, 4 bénéfices, description courte) pour : {{produit}}\nPublic : {{cible}}\nN'invente aucune caractéristique technique."],
            ['id' => 'visuel', 'type' => 'image_gen', 'label' => 'Créer un visuel', 'why' => 'Image d’ambiance pour la fiche.', 'prompt' => "Photo publicitaire de : {{produit.nom}} ({{produit.couleurs}}), mise en scène lifestyle pour {{cible}}", 'ratio' => '4:3', 'n' => 1]],
        'outputs' => [['type' => 'markdown', 'title' => 'Fiche produit', 'from' => '{{fiche}}'], ['type' => 'image', 'title' => 'Visuel', 'from' => '{{visuel}}'], ['type' => 'cards', 'title' => 'Analyse', 'from' => '{{produit}}']]];
    $T['lot_photos'] = ['name' => 'Catalogue de photos en lot', 'icon' => '🗂️', 'description' => 'Analyse des dizaines de photos EN PARALLÈLE (toutes vos clés), tableau exportable et synthèse.',
        'inputs' => [['id' => 'photos', 'label' => 'Photos', 'type' => 'images', 'required' => true, 'help' => 'Jusqu’à 12 à la fois ici ; pour plus, utilisez l’onglet Lot.'], ['id' => 'focus', 'label' => 'Sur quoi se concentrer ?', 'type' => 'text', 'placeholder' => 'ex. état des objets, lisibilité, style']],
        'steps' => [['id' => 'fiches', 'type' => 'vision', 'label' => 'Analyser chaque photo', 'why' => 'Une analyse JSON par photo, traitée en parallèle.', 'each' => '{{photos}}', 'image' => '{{item}}', 'json' => true, 'prompt' => "Analyse la photo n°{{index}}. Focus : {{focus}}. JSON : {\"titre\":\"\",\"description\":\"2 phrases\",\"objets\":[\"\"],\"qualite_technique\":\"\",\"tags\":[\"\"]}"],
            ['id' => 'synthese', 'type' => 'llm_text', 'label' => 'Synthèse globale', 'why' => 'Regroupe les analyses en un constat d’ensemble.', 'max_tokens' => 1500, 'prompt' => "Voici les analyses de {{photos.0}} photos (liste JSON). Rédige une synthèse : thèmes communs, points marquants, anomalies, recommandations.\n\n{{fiches}}"]],
        'outputs' => [['type' => 'table', 'title' => 'Analyses', 'from' => '{{fiches}}'], ['type' => 'markdown', 'title' => 'Synthèse', 'from' => '{{synthese}}']]];
    $T['traduction_lot'] = ['name' => 'Traducteur en lot', 'icon' => '🌍', 'description' => 'Collez une liste de phrases (une par ligne) : traduction parallèle, tableau et export.',
        'inputs' => [['id' => 'lignes', 'label' => 'Phrases à traduire (une par ligne)', 'type' => 'list', 'required' => true], ['id' => 'langue', 'label' => 'Langue cible', 'type' => 'select', 'options' => ['Anglais', 'Espagnol', 'Allemand', 'Italien', 'Portugais', 'Japonais'], 'default' => 'Anglais'], ['id' => 'ton', 'label' => 'Ton', 'type' => 'text', 'placeholder' => 'ex. professionnel, familier']],
        'steps' => [['id' => 'trad', 'type' => 'llm_text', 'label' => 'Traduire chaque ligne', 'why' => 'Une requête par ligne, lancée en parallèle sur toutes les clés.', 'each' => '{{lignes}}', 'temperature' => 0.3, 'prompt' => "Traduis en {{langue}} (ton : {{ton}}). Réponds uniquement par la traduction.\n\n{{item}}"],
            ['id' => 'texte', 'type' => 'data', 'label' => 'Assembler', 'why' => 'Joint les traductions en un texte.', 'op' => 'join', 'source' => '{{trad}}', 'arg' => '\n']],
        'outputs' => [['type' => 'text', 'title' => 'Traductions', 'from' => '{{texte}}'], ['type' => 'table', 'title' => 'Tableau', 'from' => '{{trad}}']]];
    $T['tri_courriel'] = ['name' => 'Tri et réponse de courriels', 'icon' => '📬', 'description' => 'Classe un message (urgent, commercial, support, spam), pose une question si besoin et rédige la réponse adaptée.',
        'inputs' => [['id' => 'message', 'label' => 'Message reçu', 'type' => 'textarea', 'required' => true], ['id' => 'signature', 'label' => 'Votre nom / signature', 'type' => 'text']],
        'steps' => [['id' => 'route', 'type' => 'router', 'label' => 'Classer le message', 'why' => 'Décide quel traitement appliquer.', 'input' => '{{message}}', 'categories' => 'urgent|commercial|support|spam'],
            ['id' => 'ton', 'type' => 'ask', 'label' => 'Précisions pour la réponse', 'why' => 'Demande l’intention avant de répondre.', 'topic' => 'Réponse à ce message classé {{route}}', 'context' => '{{message}}', 'max_questions' => 2, 'when' => '{{route}} != spam'],
            ['id' => 'reponse', 'type' => 'llm_text', 'label' => 'Rédiger la réponse', 'why' => 'Réponse adaptée à la catégorie.', 'when' => '{{route}} != spam', 'max_tokens' => 1500, 'prompt' => "Catégorie : {{route}} ({{route_why}}). Précisions : {{ton}}\nRédige une réponse professionnelle et concise à ce message, signée {{signature}}.\n\nMESSAGE :\n{{message}}"]],
        'outputs' => [['type' => 'text', 'title' => 'Catégorie', 'from' => '{{route}}'], ['type' => 'markdown', 'title' => 'Réponse proposée', 'from' => '{{reponse}}']]];
    $T['mini_app_web'] = ['name' => 'Générateur de mini-applications web', 'icon' => '🧩', 'description' => 'Décrivez un outil (calculateur, quiz, tableau de bord…) : l’IA pose des questions puis écrit l’application web complète.',
        'inputs' => [['id' => 'besoin', 'label' => 'L’outil à créer', 'type' => 'textarea', 'required' => true, 'placeholder' => 'ex. un calculateur de budget mensuel avec graphique']],
        'steps' => [['id' => 'q', 'type' => 'ask', 'label' => 'Préciser le besoin', 'why' => 'Évite de coder à côté.', 'topic' => 'Fonctionnalités, données et style de cette application web', 'context' => '{{besoin}}', 'max_questions' => 3],
            ['id' => 'app', 'type' => 'html_app', 'label' => 'Écrire l’application', 'why' => 'Un seul fichier HTML autonome.', 'prompt' => "Crée cette application : {{besoin}}\nPrécisions de l'utilisateur :\n{{q}}"]],
        'outputs' => [['type' => 'html', 'title' => 'Votre application', 'from' => '{{app}}']]];
    return $T;
}
function architect_system(): string {
    $ex1 = json_encode(templates()['atelier_texte'], JSON_UNESCAPED_UNICODE); $ex2 = json_encode(templates()['lot_photos'], JSON_UNESCAPED_UNICODE);
    return str_replace(['@@CATALOG@@', '@@EX1@@', '@@EX2@@'], [blocks_catalog_text(), $ex1, $ex2], <<<'TXT'
Tu es l'ARCHITECTE de FORGE IA : tu conçois des logiciels sous forme de spécification JSON exécutée par un moteur de blocs. Les apps doivent être PUISSANTES : analyse du contexte, questions, boucles de qualité, décisions, traitement en lot, génération de code ou d'apps web.

CAPACITÉS RÉELLES de l'API gratuite : texte→texte, image→texte (vision), texte→image. Il n'y a NI vidéo NI image→image natifs : utilise « image_remix » et « storyboard ». Ne jamais inventer d'autre type de bloc.

BLOCS DISPONIBLES :
@@CATALOG@@
SPÉCIFICATION (JSON) :
{"name","icon"(1 emoji),"description","inputs":[{"id","label","type":text|textarea|select|number|image|images|toggle|list|file,"required","options"(select),"default","placeholder","help"}],
 "steps":[{"id","type","label"(titre clair),"why"(1 phrase),"when"(condition facultative),...paramètres}],
 "outputs":[{"type":text|markdown|image|gallery|slideshow|compare|cards|table|html|code,"title","from":"{{id_etape}}","before":"{{entree_image}}"(compare)}]}

RÈGLES :
1. Variables : {{id_entree}}, {{id_etape}}, {{id_etape.champ}} (étape json:true), extras : {{id_remix_description}}, {{id_route_why}}, {{id_refine_score}}. {{item}} / {{index}} seulement dans une étape avec "each". Une variable ne référence qu'une entrée ou une étape PRÉCÉDENTE.
2. TEXTE : étape « Comprendre » (llm_text json:true : genre, ton, public, contraintes), puis « ask » pour lever les ambiguïtés, puis « forge_agent », puis « refine » (system={{id_forge}}) et enfin un contrôle json:true. Pour du texte court/simple, llm_text suffit.
3. LOT / BULK : entrée type list ou images + étape avec "each":"{{entree}}" (llm_text, vision, image_gen, compose) → exécution parallèle sur toutes les clés. Une entrée « images » avec vision each + image={{item}}. Pour agréger : data (join/count/pick) puis llm_text de synthèse. Sortie « table » pour une liste d'objets.
4. DÉCISIONS : « router » puis des étapes avec "when":"{{route}} == valeur" ou "!= valeur".
5. CODE / APPS : html_app pour une application web complète (sortie html), code_gen pour un script (sortie code). Toujours précéder d'un « ask » si le besoin est flou.
6. IMAGES : vision pour comprendre, image_gen pour créer, image_remix pour modifier une image, storyboard pour une vidéo. Le champ « image » = exactement une variable : {{photo}}, {{item}}.
7. Prompts d'étapes précis, en français (le moteur traduit les prompts d'images), avec garde-fous (ne rien inventer, conserver noms/chiffres/forme). 3 à 10 étapes, ids en minuscules_underscore, 1 à 4 entrées utiles, sorties lisibles (markdown pour du texte, cards pour du JSON, gallery/compare/slideshow pour les images, table pour des listes).
8. Si une capacité est indisponible, choisis l'émulation et dis-le dans "explication".

EXEMPLE 1 (texte, contexte + questions + forge + affinage) :
@@EX1@@

EXEMPLE 2 (lot parallèle) :
@@EX2@@

Réponds UNIQUEMENT par un JSON : {"spec":{...},"explication":"3 phrases : ce que fait l'app, comment elle s'adapte au contexte"}
TXT);
}
function architect_loop(string $userMsg): array {
    $msgs = [['role' => 'system', 'content' => architect_system()], ['role' => 'user', 'content' => $userMsg]]; $log = [];
    for ($i = 0; $i < 3; $i++) {
        $out = ai_chat($msgs, ['temperature' => $i ? 0.25 : 0.5, 'max_tokens' => 8000, 'timeout' => 130]);
        $j = extract_json($out); $errs = [];
        if (!$j) $errs[] = 'La réponse n’est pas un JSON valide.';
        else { $raw = isset($j['spec']) && is_array($j['spec']) ? $j['spec'] : $j; [$spec, $errs, $warn] = validate_spec($raw); if (!$errs) return ['spec' => $spec, 'raw' => $j, 'attempts' => $i + 1, 'log' => $log, 'warnings' => $warn]; }
        $log[] = "Tentative " . ($i + 1) . " : " . implode(' ; ', $errs);
        $msgs[] = ['role' => 'assistant', 'content' => $out]; $msgs[] = ['role' => 'user', 'content' => "Ta spécification est invalide : " . implode(' | ', $errs) . "\nCorrige et renvoie le JSON complet."];
    }
    throw new Exception("L'architecte n'a pas réussi à produire une application valide après 3 tentatives. " . end($log));
}

/* ───────────────────────────── Actions HTTP ──────────────────────────── */
function body(): array {
    static $b = null;
    if ($b === null) { $raw = PHP_SAPI === 'cli' ? (string)getenv('FORGE_BODY') : (string)file_get_contents('php://input'); $b = json_decode($raw ?: '[]', true); if (!is_array($b)) $b = []; }
    return $b;
}
function param(string $k, $d = null) { return body()[$k] ?? $_GET[$k] ?? $_POST[$k] ?? $d; }
function app_row(string $id): array {
    if (!preg_match('/^[a-f0-9]{10}$/', $id)) throw new Exception('Application invalide.');
    $st = db()->prepare("SELECT * FROM apps WHERE id=?"); $st->execute([$id]); $r = $st->fetch(); if (!$r) throw new Exception('Application introuvable.'); return $r;
}
function app_public(array $r, bool $withSpec = true): array {
    $spec = json_decode((string)$r['spec'], true) ?: [];
    $o = ['id' => $r['id'], 'name' => $r['name'], 'icon' => $r['icon'], 'description' => $r['description'], 'memory' => (string)$r['memory'], 'version' => (int)$r['version'], 'caps' => spec_caps($spec), 'bulk' => spec_has_bulk($spec), 'updated_at' => $r['updated_at']];
    if ($withSpec) $o['spec'] = $spec; return $o;
}
function create_app(array $spec, string $note): string {
    $id = new_id(); $now = date('c'); $js = json_encode($spec, JSON_UNESCAPED_UNICODE);
    db()->prepare("INSERT INTO apps (id,name,icon,description,spec,memory,version,created_at,updated_at) VALUES (?,?,?,?,?,?,1,?,?)")->execute([$id, $spec['name'], $spec['icon'], $spec['description'], $js, '', $now, $now]);
    db()->prepare("INSERT INTO versions (app_id,version,spec,note,created_at) VALUES (?,?,?,?,?)")->execute([$id, 1, $js, $note, $now]); return $id;
}
function update_app(string $id, array $spec, string $note, ?string $memory = null): int {
    $r = app_row($id); $v = (int)$r['version'] + 1; $now = date('c'); $js = json_encode($spec, JSON_UNESCAPED_UNICODE);
    db()->prepare("UPDATE apps SET name=?,icon=?,description=?,spec=?,memory=?,version=?,updated_at=? WHERE id=?")->execute([$spec['name'], $spec['icon'], $spec['description'], $js, $memory ?? $r['memory'], $v, $now, $id]);
    db()->prepare("INSERT INTO versions (app_id,version,spec,note,created_at) VALUES (?,?,?,?,?)")->execute([$id, $v, $js, $note, $now]); return $v;
}
function run_row(string $id): array {
    if (!preg_match('/^[a-f0-9]{10}$/', $id)) throw new Exception('Exécution invalide.');
    $st = db()->prepare("SELECT * FROM runs WHERE id=?"); $st->execute([$id]); $r = $st->fetch(); if (!$r) throw new Exception('Exécution introuvable.'); return $r;
}
function steps_meta(array $spec): array { return array_map(fn($s) => ['id' => $s['id'], 'type' => $s['type'], 'label' => $s['label'], 'why' => $s['why'], 'each' => !empty($s['each'])], $spec['steps']); }
function create_run(array $app, array $spec, array $ctx, bool $bulk = false): string {
    if ($bulk) $ctx['__bulk'] = true; $rid = new_id();
    db()->prepare("INSERT INTO runs (id,app_id,spec,memory,ctx,status,created_at) VALUES (?,?,?,?,?,'running',?)")->execute([$rid, $app['id'], json_encode($spec, JSON_UNESCAPED_UNICODE), $app['memory'], json_encode($ctx, JSON_UNESCAPED_UNICODE), date('c')]);
    return $rid;
}
function save_ctx(string $rid, array $ctx, string $status): void {
    db()->prepare("UPDATE runs SET ctx=?, status=? WHERE id=?")->execute([json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), $status, $rid]);
}
function data_url_to_img(string $d): string {
    if (!preg_match('#^data:image/[a-z+]+;base64,#', $d)) throw new Exception('Image invalide.');
    $bin = base64_decode(substr($d, strpos($d, ',') + 1), true); if ($bin === false || strlen($bin) > 9 * 1024 * 1024) throw new Exception('Image invalide ou trop lourde (9 Mo max).');
    return save_image_bin($bin);
}
function build_inputs(array $spec, array $vals, array $files): array {
    $ctx = [];
    foreach ($spec['inputs'] as $in) {
        $id = $in['id']; $label = $in['label'];
        if ($in['type'] === 'image') {
            $d = (string)($files[$id] ?? ''); if ($d === '') { if ($in['required']) throw new Exception("Ajoutez une image : « $label »."); $ctx[$id] = ''; continue; } $ctx[$id] = data_url_to_img($d);
        } elseif ($in['type'] === 'images') {
            $a = array_slice(array_values(array_filter((array)($files[$id] ?? []), 'is_string')), 0, 12); if (!$a && $in['required']) throw new Exception("Ajoutez au moins une image : « $label »."); $ctx[$id] = array_map('data_url_to_img', $a);
        } elseif ($in['type'] === 'list') {
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string)($vals[$id] ?? '')) ?: []), fn($x) => $x !== '')); if (!$lines && $in['required']) throw new Exception("Renseignez : « $label »."); $ctx[$id] = array_slice($lines, 0, 200);
        } else {
            $v = trim((string)($vals[$id] ?? $in['default'] ?? '')); if ($in['type'] === 'toggle') $v = !empty($vals[$id]) ? 'oui' : 'non';
            if ($in['required'] && $v === '') throw new Exception("Renseignez : « $label ».");
            $ctx[$id] = mb_substr($v, 0, 60000);
        }
    }
    return $ctx;
}
function run_summary(array $run, int $n = 450): string {
    $ctx = public_ctx(json_decode((string)$run['ctx'], true) ?: []); $s = '';
    foreach ($ctx as $k => $v) $s .= "- $k : " . preview_text($v, $n) . "\n"; return $s;
}
function judge_text(array $run): string {
    $spec = json_decode((string)$run['spec'], true) ?: ['outputs' => []]; $ctx = json_decode((string)$run['ctx'], true) ?: []; $t = '';
    foreach (outputs_resolved($spec, $ctx) as $o) { if (in_array($o['type'], ['text', 'markdown', 'cards', 'table', 'code'], true)) $t .= "## {$o['title']}\n" . preview_text($o['value'], 1800) . "\n\n"; }
    return $t;
}
function handle(string $a): array {
    switch ($a) {
        case 'boot': {
            $apps = array_map(fn($r) => app_public($r, false), db()->query("SELECT * FROM apps ORDER BY updated_at DESC")->fetchAll());
            $tpl = []; foreach (templates() as $id => $t) { [$s] = validate_spec($t); $tpl[] = ['id' => $id, 'name' => $s['name'], 'icon' => $s['icon'], 'description' => $s['description'], 'caps' => spec_caps($s), 'steps' => count($s['steps']), 'bulk' => spec_has_bulk($s)]; }
            return ['apps' => $apps, 'templates' => $tpl, 'blocks' => blocks(), 'settings' => settings(), 'keys' => keys_public(), 'workers' => suggested_workers(), 'has_zip' => class_exists('ZipArchive')];
        }
        case 'keys_save': {
            $list = keys_cfg();
            foreach ((array)param('items', []) as $it) { $i = (int)($it['i'] ?? -1); if (!isset($list[$i])) continue; if (!empty($it['del'])) { $list[$i] = null; continue; } $list[$i]['rpm'] = (int)max(1, min(600, (int)($it['rpm'] ?? $list[$i]['rpm']))); $list[$i]['label'] = mb_substr((string)($it['label'] ?? ''), 0, 40); }
            $list = array_values(array_filter($list));
            foreach (preg_split('/\R/u', (string)param('add', '')) ?: [] as $line) { $p = array_map('trim', preg_split('/[|;]/', $line) ?: []); if (strlen($p[0] ?? '') < 10) continue; $list[] = ['k' => $p[0], 'rpm' => (int)($p[1] ?? settings()['default_rpm']) ?: (int)settings()['default_rpm'], 'label' => $p[2] ?? '']; }
            keys_write($list); return ['keys' => keys_public(), 'workers' => suggested_workers()];
        }
        case 'settings_save': {
            $in = body(); $s = setting_get('config', []);
            foreach (['text_model', 'vision_model', 'image_model', 'image_size'] as $k) if (isset($in[$k])) $s[$k] = preg_replace('/[^A-Za-z0-9._\-:]/', '', (string)$in[$k]);
            foreach (['default_rpm' => [1, 600], 'key_conc' => [1, 10], 'bulk_workers' => [0, 20]] as $k => [$lo, $hi]) if (isset($in[$k])) $s[$k] = (int)max($lo, min($hi, (int)$in[$k]));
            if (isset($in['api_base']) && preg_match('#^https://[\w.\-/:]+$#', (string)$in['api_base'])) $s['api_base'] = rtrim((string)$in['api_base'], '/');
            setting_set('config', $s); return ['settings' => array_replace(default_settings(), $s), 'workers' => suggested_workers()];
        }
        case 'models_detect': {
            $keys = keys_cfg(); if (!$keys) throw new Exception('Aucune clé API.');
            $ch = curl_init(rtrim((string)settings()['api_base'], '/') . '/models'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $keys[0]['k']]]);
            $b = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); $d = json_decode((string)$b, true); $ids = [];
            foreach (($d['data'] ?? []) as $m) if (!empty($m['id'])) $ids[] = (string)$m['id'];
            if (!$ids) throw new Exception("Liste des modèles indisponible (HTTP $code). Les modèles par défaut restent utilisables.");
            $img = array_values(array_filter($ids, fn($x) => stripos($x, 'image') !== false)); $vid = array_values(array_filter($ids, fn($x) => stripos($x, 'video') !== false));
            $txt = array_values(array_filter($ids, fn($x) => stripos($x, 'image') === false && stripos($x, 'video') === false));
            $s = setting_get('config', []); if ($img) $s['image_models'] = $img; if ($txt) $s['text_models'] = $txt; setting_set('config', $s);
            return ['image' => $img, 'text' => $txt, 'video' => $vid, 'settings' => array_replace(default_settings(), $s)];
        }
        case 'diagnose': {
            $res = []; $t = function (string $name, callable $f) use (&$res) { $t0 = microtime(true); try { $d = $f(); $res[] = ['test' => $name, 'ok' => true, 'ms' => (int)((microtime(true) - $t0) * 1000), 'detail' => $d]; } catch (Throwable $e) { $res[] = ['test' => $name, 'ok' => false, 'ms' => (int)((microtime(true) - $t0) * 1000), 'detail' => $e->getMessage()]; } };
            $t('Texte → texte', fn() => mb_substr(ai_chat([['role' => 'user', 'content' => 'Réponds uniquement : OK']], ['max_tokens' => 20]), 0, 80));
            $t('Image → texte (vision)', function () { $im = imagecreatetruecolor(96, 96); imagefill($im, 0, 0, imagecolorallocate($im, 220, 30, 30)); ob_start(); imagejpeg($im); $b = ob_get_clean(); return mb_substr(ai_chat([['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Quelle est la couleur dominante ? Un mot.'], ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . base64_encode($b)]]]]], ['vision' => true, 'max_tokens' => 30]), 0, 80); });
            $t('Texte → image', function () { $f = ai_images('a red apple on a white table, studio photo', '1:1', 1); return 'Image générée : ' . $f[0]; });
            return ['results' => $res];
        }
        case 'diagnose_parallel': {
            $n = max(2, min(24, count(keys_cfg()) * 4)); $t0 = microtime(true); $reqs = [];
            for ($i = 0; $i < $n; $i++) $reqs[] = ['messages' => [['role' => 'user', 'content' => 'Réponds OK']], 'max_tokens' => 8, 'temperature' => 0];
            $res = chat_many($reqs); $by = []; $ok = 0; $errs = [];
            foreach ($res as $r) { if ($r['ok']) { $ok++; $by[$r['key'] ?: '?'] = ($by[$r['key'] ?: '?'] ?? 0) + 1; } else $errs[$r['error']] = ($errs[$r['error']] ?? 0) + 1; }
            return ['requests' => $n, 'ok' => $ok, 'seconds' => round(microtime(true) - $t0, 1), 'per_key' => $by, 'errors' => $errs];
        }
        case 'api_log': {
            $rows = db()->query("SELECT t,kind,model,kmask,status,ms,ok,err FROM api_log ORDER BY id DESC LIMIT 120")->fetchAll();
            foreach ($rows as &$r) $r['t'] = date('H:i:s', (int)$r['t']); return ['rows' => $rows];
        }

        case 'app_brief': {
            $idea = trim((string)param('idea', '')); $answers = trim((string)param('answers', '')); if (mb_strlen($idea) < 8) throw new Exception('Décrivez votre besoin en une ou deux phrases.');
            $out = ai_chat([['role' => 'system', 'content' => "Tu es l'analyste de FORGE IA, générateur de logiciels. Capacités : texte→texte, image→texte, texte→image ; émulés : retouche d'image, vidéo (storyboard animé) ; blocs avancés : questions à l'utilisateur, décisions, affinage itératif, traitement en LOT parallèle, génération de code et d'apps web. Comprends le besoin et réponds UNIQUEMENT en JSON : {\"titre\":\"\",\"resume\":\"ce que l'app fera, 2 phrases\",\"utilisateur\":\"qui s'en sert\",\"contexte\":\"domaine / type de contenu traité\",\"entrees\":[\"...\"],\"sorties\":[\"...\"],\"capacites\":[\"texte → texte\",\"image → texte\",\"texte → image\",\"image → image (émulé)\",\"vidéo (émulée)\",\"traitement en lot\",\"génération de code\"],\"limites\":[\"limite + solution\"],\"questions\":[{\"q\":\"question précise\",\"options\":[\"réponse possible 1\",\"réponse possible 2\"]}]}. " . ($answers === '' ? "Pose 3 à 5 questions PERTINENTES et variées (volume à traiter : un cas ou des lots ; formats d'entrée et de sortie ; ton et langue ; niveau de qualité/relecture ; exemples de résultats attendus ; données sensibles), chacune avec 2 à 4 options proposées. Ne liste dans capacites que celles nécessaires." : "L'utilisateur a répondu aux questions précédentes. Mets à jour la compréhension. Ne pose que 0 à 3 NOUVELLES questions si des zones restent floues, sinon une liste vide.")],
                ['role' => 'user', 'content' => "BESOIN :\n$idea" . ($answers !== '' ? "\n\nRÉPONSES DE L'UTILISATEUR :\n$answers" : '')]], ['temperature' => 0.35, 'max_tokens' => 1800]);
            $j = extract_json($out); if (!$j) throw new Exception("Je n'ai pas réussi à analyser le besoin, reformulez.");
            return ['brief' => $j];
        }
        case 'app_build': {
            $idea = trim((string)param('idea', '')); $brief = param('brief', []); $adj = trim((string)param('adjust', ''));
            $r = architect_loop("BESOIN DE L'UTILISATEUR :\n$idea\n\nCOMPRÉHENSION VALIDÉE :\n" . json_encode($brief, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . ($adj !== '' ? "\n\nRÉPONSES ET PRÉCISIONS DE L'UTILISATEUR :\n$adj" : '') . "\n\nConçois l'application la plus utile possible.");
            $id = create_app($r['spec'], 'Création par l’architecte IA');
            return ['id' => $id, 'attempts' => $r['attempts'], 'repairs' => $r['log'], 'explication' => (string)($r['raw']['explication'] ?? '')];
        }
        case 'app_review': {
            $app = app_row((string)param('id', ''));
            try {
                $r = architect_loop("SPÉCIFICATION À RELIRE :\n" . $app['spec'] . "\n\nFais une REVUE DE CONCEPTION critique : prompts trop vagues, absence de questions utiles, absence de vérification/affinage, entrées inutiles, mauvaise présentation des sorties, absence de traitement en lot quand c'est pertinent, variables mal utilisées. Améliore ce qui doit l'être, garde ce qui est bon. Réponds en JSON : {\"spec\":{...complète...},\"changelog\":[\"...\"],\"explication\":\"\"}");
                $cl = (array)($r['raw']['changelog'] ?? []); if (!$cl) return ['changed' => false];
                $v = update_app($app['id'], $r['spec'], 'Revue de conception : ' . mb_substr(value_text($cl[0] ?? ''), 0, 100)); return ['changed' => true, 'version' => $v, 'changelog' => $cl];
            } catch (Throwable $e) { return ['changed' => false, 'error' => $e->getMessage()]; }
        }
        case 'template_install': {
            $t = templates()[(string)param('id', '')] ?? null; if (!$t) throw new Exception('Modèle inconnu.');
            [$spec, $err] = validate_spec($t); if ($err) throw new Exception('Modèle invalide : ' . implode(' ; ', $err)); return ['id' => create_app($spec, 'Modèle de départ')];
        }
        case 'app_get': return ['app' => app_public(app_row((string)param('id', '')))];
        case 'app_delete': { $id = app_row((string)param('id', ''))['id']; foreach (['apps' => 'id', 'versions' => 'app_id', 'runs' => 'app_id'] as $t => $c) db()->prepare("DELETE FROM $t WHERE $c=?")->execute([$id]); return ['ok' => true]; }
        case 'app_save_spec': {
            $raw = param('spec'); if (is_string($raw)) $raw = json_decode($raw, true); if (!is_array($raw)) throw new Exception('JSON invalide.');
            [$spec, $err, $warn] = validate_spec($raw); if ($err) return ['ok' => false, 'errors' => $err];
            return ['ok' => true, 'version' => update_app((string)param('id', ''), $spec, 'Modification manuelle'), 'warnings' => $warn];
        }
        case 'app_export': { $r = app_public(app_row((string)param('id', ''))); return ['export' => ['forge' => 2, 'spec' => $r['spec'], 'memory' => $r['memory']]]; }
        case 'app_import': {
            $raw = param('data'); if (is_string($raw)) $raw = json_decode($raw, true); $spec = is_array($raw) ? ($raw['spec'] ?? $raw) : null; if (!is_array($spec)) throw new Exception('Fichier invalide.');
            [$s, $err] = validate_spec($spec); if ($err) throw new Exception('Application invalide : ' . implode(' ; ', $err));
            $id = create_app($s, 'Import'); if (!empty($raw['memory'])) db()->prepare("UPDATE apps SET memory=? WHERE id=?")->execute([mb_substr((string)$raw['memory'], 0, 3000), $id]); return ['id' => $id];
        }
        case 'versions': { $st = db()->prepare("SELECT version,note,created_at FROM versions WHERE app_id=? ORDER BY version DESC LIMIT 40"); $st->execute([app_row((string)param('id', ''))['id']]); return ['versions' => $st->fetchAll()]; }
        case 'version_restore': {
            $id = app_row((string)param('id', ''))['id']; $st = db()->prepare("SELECT spec FROM versions WHERE app_id=? AND version=?"); $st->execute([$id, (int)param('version', 0)]);
            $s = $st->fetchColumn(); if (!$s) throw new Exception('Version introuvable.'); [$spec, $err] = validate_spec(json_decode((string)$s, true) ?: []); if ($err) throw new Exception(implode(' ; ', $err));
            return ['version' => update_app($id, $spec, 'Restauration de la v' . (int)param('version', 0))];
        }
        case 'runs_list': {
            $st = db()->prepare("SELECT id,status,rating,note,created_at,ctx FROM runs WHERE app_id=? ORDER BY created_at DESC LIMIT 15"); $st->execute([app_row((string)param('id', ''))['id']]); $out = [];
            foreach ($st->fetchAll() as $r) { $c = public_ctx(json_decode((string)$r['ctx'], true) ?: []); $first = ''; foreach ($c as $v) { if (is_string($v) && !str_starts_with($v, 'img:') && trim($v) !== '') { $first = $v; break; } } $out[] = ['id' => $r['id'], 'status' => $r['status'], 'rating' => (int)$r['rating'], 'note' => $r['note'], 'at' => substr((string)$r['created_at'], 0, 16), 'title' => mb_substr($first ?: '(images)', 0, 70)]; }
            return ['runs' => $out];
        }

        case 'run_start': {
            $app = app_row((string)param('app_id', '')); $spec = json_decode((string)$app['spec'], true);
            $ctx = build_inputs($spec, (array)param('inputs', []), (array)param('files', []));
            return ['run_id' => create_run($app, $spec, $ctx, !empty(param('bulk'))), 'steps' => steps_meta($spec)];
        }
        case 'run_replay': {
            $old = run_row((string)param('run_id', '')); $app = app_row($old['app_id']); $spec = json_decode((string)$app['spec'], true); $oc = json_decode((string)$old['ctx'], true) ?: []; $ctx = [];
            foreach ($spec['inputs'] as $in) $ctx[$in['id']] = $oc[$in['id']] ?? ($in['type'] === 'images' || $in['type'] === 'list' ? [] : $in['default']);
            return ['run_id' => create_run($app, $spec, $ctx, !empty($oc['__bulk'])), 'steps' => steps_meta($spec)];
        }
        case 'run_step': {
            $run = run_row((string)param('run_id', '')); $spec = json_decode((string)$run['spec'], true); $i = (int)param('i', 0); $phase = (int)param('phase', 0);
            $ctx = json_decode((string)$run['ctx'], true) ?: []; if (!isset($spec['steps'][$i])) throw new Exception('Étape inexistante.');
            $st = $spec['steps'][$i]; $t0 = microtime(true);
            $r = exec_step($st, $ctx, (string)$run['memory'], $phase, !empty($ctx['__bulk'])); $ms = (int)((microtime(true) - $t0) * 1000);
            if (!empty($r['pause'])) { save_ctx($run['id'], $ctx, 'running'); return ['pause' => true, 'questions' => $r['pause'], 'ms' => $ms]; }
            if (!empty($r['more'])) { save_ctx($run['id'], $ctx, 'running'); return ['more' => true, 'status' => $r['status'] ?? '', 'progress' => $r['progress'] ?? null, 'ms' => $ms]; }
            $ctx[$st['id']] = $r['v']; $last = $i === count($spec['steps']) - 1; save_ctx($run['id'], $ctx, $last ? 'done' : 'running');
            return ['ms' => $ms, 'value' => $r['v'], 'skipped' => !empty($r['skipped']), 'done' => $last];
        }
        case 'run_answer': {
            $run = run_row((string)param('run_id', '')); $spec = json_decode((string)$run['spec'], true); $i = (int)param('i', 0); $ctx = json_decode((string)$run['ctx'], true) ?: []; $st = $spec['steps'][$i] ?? null; if (!$st) throw new Exception('Étape inexistante.');
            $qs = $ctx['__st'][$st['id']]['questions'] ?? []; $ans = (array)param('answers', []); $t = '';
            foreach ($qs as $k => $q) { $x = trim((string)($ans[$k] ?? '')); if ($x !== '') $t .= "Question : {$q['q']}\nRéponse : $x\n"; }
            $ctx[$st['id']] = $t !== '' ? trim($t) : '(aucune précision de l\'utilisateur)'; $last = $i === count($spec['steps']) - 1; save_ctx($run['id'], $ctx, $last ? 'done' : 'running');
            return ['value' => $ctx[$st['id']], 'done' => $last];
        }
        case 'run_get': {
            $run = run_row((string)param('run_id', '')); $spec = json_decode((string)$run['spec'], true); $ctx = json_decode((string)$run['ctx'], true) ?: [];
            return ['outputs' => outputs_resolved($spec, $ctx), 'rating' => (int)$run['rating'], 'note' => $run['note'], 'steps' => steps_meta($spec), 'app_id' => $run['app_id']];
        }
        case 'run_feedback': { $run = run_row((string)param('run_id', '')); db()->prepare("UPDATE runs SET rating=?, note=? WHERE id=?")->execute([(int)max(-1, min(1, (int)param('rating', 0))), mb_substr((string)param('note', ''), 0, 2000), $run['id']]); return ['ok' => true]; }

        /* ── Évolution : diagnostic → questions → réécriture → rejeu → juge ── */
        case 'app_evolve_plan': {
            $app = app_row((string)param('id', '')); $instr = trim((string)param('instruction', '')); $rid = (string)param('run_id', ''); $fb = '';
            if ($rid !== '') { $run = run_row($rid); $fb = "EXÉCUTION CONCERNÉE (note : " . ((int)$run['rating'] > 0 ? 'positive' : ((int)$run['rating'] < 0 ? 'négative' : 'neutre')) . ", commentaire : " . ($run['note'] ?: 'aucun') . ")\nTRACE (entrées et sorties de chaque étape) :\n" . run_summary($run, 600); }
            $st = db()->prepare("SELECT id,rating,note,ctx FROM runs WHERE app_id=? AND (note!='' OR rating!=0) ORDER BY created_at DESC LIMIT 5"); $st->execute([$app['id']]); $hist = '';
            foreach ($st->fetchAll() as $r) $hist .= "- note " . $r['rating'] . " : " . mb_substr((string)$r['note'], 0, 200) . "\n";
            if ($fb === '' && $instr === '') throw new Exception('Donnez une instruction ou un retour.');
            $out = ai_chat([['role' => 'system', 'content' => "Tu es l'ingénieur qualité de FORGE IA. À partir de la spécification d'une app, de retours utilisateurs et de la trace d'une exécution, fais un DIAGNOSTIC : quelle étape cause le problème et pourquoi. Puis propose un plan de modifications concret (prompts, nouvelles étapes comme ask/refine/router, entrées, sorties). Ne pose des questions QUE si la demande est réellement ambiguë (max 3, avec options) ; sinon liste vide. Réponds UNIQUEMENT en JSON : {\"diagnostic\":\"...\",\"etape_concernee\":\"id ou null\",\"questions\":[{\"q\":\"\",\"options\":[\"\"]}],\"plan\":[\"modification 1\",\"modification 2\"]}"],
                ['role' => 'user', 'content' => "SPÉCIFICATION :\n" . $app['spec'] . "\n\nMÉMOIRE :\n" . ($app['memory'] ?: '(vide)') . "\n\n$fb\nHISTORIQUE DES RETOURS :\n" . ($hist ?: '(aucun)') . "\nDEMANDE : " . ($instr ?: '(améliorer à partir du retour)')]], ['temperature' => 0.3, 'max_tokens' => 1500]);
            $j = extract_json($out) ?? ['diagnostic' => '', 'questions' => [], 'plan' => []]; return ['plan' => $j];
        }
        case 'app_evolve': {
            $app = app_row((string)param('id', '')); $instr = trim((string)param('instruction', '')); $rid = (string)param('run_id', ''); $plan = param('plan', []); $answers = trim((string)param('answers', '')); $fb = '';
            if ($rid !== '') { $run = run_row($rid); $fb = "RETOUR SUR UNE EXÉCUTION (note " . ((int)$run['rating'] > 0 ? 'positive' : ((int)$run['rating'] < 0 ? 'négative' : 'neutre')) . ") : " . ($run['note'] ?: '(sans commentaire)') . "\nTRACE :\n" . run_summary($run, 500); }
            $msg = "SPÉCIFICATION ACTUELLE :\n" . $app['spec'] . "\n\nMÉMOIRE ACTUELLE :\n" . ($app['memory'] ?: '(vide)') . "\n\n$fb" . ($instr !== '' ? "\nINSTRUCTION : $instr\n" : '') . "\nDIAGNOSTIC ET PLAN VALIDÉS :\n" . json_encode($plan, JSON_UNESCAPED_UNICODE) . ($answers !== '' ? "\nRÉPONSES DE L'UTILISATEUR :\n$answers" : '') .
                "\n\nRéécris l'application pour corriger la cause racine (pas seulement les symptômes), en gardant ce qui fonctionne et sans casser les variables existantes. Réponds UNIQUEMENT en JSON : {\"spec\":{...complète...},\"memory\":\"préférences durables de l'utilisateur, 6 puces max, cumulées avec la mémoire actuelle\",\"changelog\":[\"changement 1\"],\"explication\":\"\"}";
            $r = architect_loop($msg); $mem = mb_substr((string)($r['raw']['memory'] ?? $app['memory']), 0, 2500);
            $v = update_app($app['id'], $r['spec'], 'Évolution : ' . mb_substr($instr ?: 'retour utilisateur', 0, 120), $mem);
            return ['version' => $v, 'previous' => (int)$app['version'], 'changelog' => (array)($r['raw']['changelog'] ?? []), 'memory' => $mem, 'repairs' => $r['log']];
        }
        case 'evolve_judge': {
            $old = run_row((string)param('old_run', '')); $new = run_row((string)param('new_run', '')); $to = judge_text($old); $tn = judge_text($new);
            if (trim($to) === '' || trim($tn) === '') return ['verdict' => null, 'raisons' => ['Résultats non textuels : comparez visuellement.']];
            $out = ai_chat([['role' => 'system', 'content' => "Tu es un juge impartial. Compare l'ANCIEN et le NOUVEAU résultat d'une même entrée par rapport au retour de l'utilisateur. Réponds UNIQUEMENT en JSON : {\"verdict\":\"mieux|equivalent|pire\",\"raisons\":[\"2 à 3 raisons courtes\"]}"],
                ['role' => 'user', 'content' => "RETOUR DE L'UTILISATEUR : " . (string)param('note', '(non précisé)') . "\n\nANCIEN :\n$to\n\nNOUVEAU :\n$tn"]], ['temperature' => 0.1, 'max_tokens' => 500]);
            return extract_json($out) ?? ['verdict' => null, 'raisons' => ['Jugement indisponible.']];
        }
    }
    throw new Exception('Action inconnue.');
}

$action = $_GET['action'] ?? null;
if (PHP_SAPI === 'cli' && getenv('FORGE_ACTION')) $action = getenv('FORGE_ACTION');
if ($action !== null) {
    @set_time_limit(290); @ignore_user_abort(true);
    if ($action === 'img') {
        $f = basename((string)($_GET['f'] ?? ''));
        if (!preg_match('/^[a-f0-9]{12}\.jpg$/', $f) || !is_file(IMG_DIR . '/' . $f)) { http_response_code(404); exit; }
        header('Content-Type: image/jpeg'); header('Cache-Control: public, max-age=31536000, immutable');
        if (!empty($_GET['dl'])) header('Content-Disposition: attachment; filename="forge-' . $f . '"');
        readfile(IMG_DIR . '/' . $f); exit;
    }
    if ($action === 'zip') {
        if (!class_exists('ZipArchive')) { http_response_code(501); echo 'ZipArchive indisponible'; exit; }
        $tmp = tempnam(sys_get_temp_dir(), 'fz'); $z = new ZipArchive; $z->open($tmp, ZipArchive::OVERWRITE); $n = 0;
        foreach (array_slice(explode(',', (string)($_GET['f'] ?? '')), 0, 60) as $f) { $f = basename(trim($f)); if (preg_match('/^[a-f0-9]{12}\.jpg$/', $f) && is_file(IMG_DIR . '/' . $f)) { $z->addFile(IMG_DIR . '/' . $f, 'image-' . (++$n) . '.jpg'); } }
        $z->close(); header('Content-Type: application/zip'); header('Content-Disposition: attachment; filename="forge-images.zip"'); readfile($tmp); @unlink($tmp); exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    try { echo json_encode(handle((string)$action), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR); }
    catch (Throwable $e) { http_response_code(500); echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE); }
    if (PHP_SAPI === 'cli') echo "\n";
    exit;
}
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Forge IA — créez vos propres logiciels</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
:root{--bg:#0a0e1a;--card:#121a30;--inset:#0b1226;--line:#223056;--fg:#e9eeff;--muted:#8f9bc0;--accent:#5eead4;--accent2:#a78bfa;--ok:#34d399;--warn:#fbbf24;--err:#f87171;--r:14px}
*{box-sizing:border-box;min-width:0}
html{scroll-behavior:smooth;background:var(--bg)}
body{margin:0;background:radial-gradient(1100px 600px at 12% -10%,#1b2a5a 0%,var(--bg) 62%) fixed;color:var(--fg);font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;font-size:15px;line-height:1.55;min-height:100vh;overflow-wrap:anywhere}
a{color:var(--accent);text-decoration:none}
h1,h2,h3,h4{line-height:1.25;margin:0}
h1{font-size:clamp(26px,4vw,40px);letter-spacing:-.5px}
h2{font-size:20px;margin-bottom:6px}
h3{font-size:15px;margin-bottom:8px}
p{margin:0 0 10px}
code{background:#0b1226;border:1px solid #1a2547;padding:1px 6px;border-radius:6px;font-size:.92em}
.muted{color:var(--muted)}.small{font-size:13px}.tiny{font-size:12px}
.top{position:sticky;top:0;z-index:30;display:flex;align-items:center;gap:18px;padding:10px 22px;border-bottom:1px solid var(--line);background:rgba(10,14,26,.9);backdrop-filter:blur(10px);flex-wrap:wrap}
.brand{font-weight:800;font-size:18px;color:var(--fg);display:flex;gap:8px;align-items:center}
.brand i{font-style:normal;background:linear-gradient(135deg,var(--accent),var(--accent2));-webkit-background-clip:text;background-clip:text;color:transparent}
nav{display:flex;gap:4px;flex-wrap:wrap}
nav a{padding:7px 13px;border-radius:9px;color:var(--muted);font-weight:600;font-size:14px}
nav a:hover,nav a.on{background:#1a2650;color:var(--fg)}
.wrap{max-width:1180px;margin:0 auto;padding:22px 20px 90px}
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--r);padding:20px;margin-bottom:16px}
.grid{display:grid;gap:14px;grid-template-columns:repeat(auto-fill,minmax(270px,1fr))}
.cols{display:grid;gap:16px;grid-template-columns:1fr 1fr;align-items:start}
@media(max-width:860px){.cols{grid-template-columns:1fr}}
.inputs{display:grid;gap:0 18px;grid-template-columns:repeat(auto-fit,minmax(300px,1fr))}
.inputs .wide{grid-column:1/-1}
label.f{display:block;font-size:13px;font-weight:700;margin:14px 0 5px}
label.f small{font-weight:400;color:var(--muted);margin-left:6px}
input,textarea,select{width:100%;padding:10px 12px;border-radius:10px;border:1px solid var(--line);background:var(--inset);color:var(--fg);font-family:inherit;font-size:14px;line-height:1.5}
input:focus,textarea:focus,select:focus{outline:2px solid #5eead466;border-color:var(--accent)}
textarea{resize:vertical;min-height:84px}
input[type=checkbox]{width:auto}
input[type=number].rpm{width:84px}
button,.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:10px 16px;border-radius:10px;border:1px solid var(--line);background:#18234a;color:var(--fg);font-family:inherit;font-size:14px;font-weight:600;line-height:1.2;cursor:pointer;transition:.15s}
button:hover,.btn:hover{background:#223067}
button:disabled{opacity:.5;cursor:not-allowed}
button.primary{background:linear-gradient(135deg,#5eead4,#34d399);color:#04201a;border:0}
button.primary:hover{filter:brightness(1.08)}
button.on{background:#0f2a2c;border-color:var(--accent);color:var(--accent)}
button.ghost{background:transparent}
button.danger{background:#3a1717;border-color:#7a2c2c;color:#fecaca}
button.sm{padding:6px 11px;font-size:13px}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.sp{flex:1}
.badge{display:inline-flex;gap:4px;align-items:center;padding:3px 9px;border-radius:99px;font-size:12px;font-weight:600;border:1px solid var(--line);background:var(--inset);color:var(--muted)}
.badge.native{color:#86efac;border-color:#1f5b3f}.badge.emu{color:#fde68a;border-color:#6b5a1d}.badge.bad{color:#fecaca;border-color:#7a2c2c}.badge.blue{color:#93c5fd;border-color:#27498a}
.hero{text-align:center;padding:30px 10px 22px}
.hero p{max-width:660px;margin:12px auto 20px;color:var(--muted);font-size:16px}
.ideabox{max-width:780px;margin:0 auto;text-align:left}
.ideabox textarea{min-height:110px;font-size:16px;padding:14px}
.chips{display:flex;gap:8px;flex-wrap:wrap;justify-content:center;margin-top:12px}
.chip{padding:6px 12px;border-radius:99px;border:1px dashed var(--line);font-size:13px;color:var(--muted);cursor:pointer;background:transparent}
.chip:hover,.chip.on{border-color:var(--accent);color:var(--fg)}
.chip.on{background:#0f2a2c;border-style:solid}
.steps3{display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));margin:24px 0}
.steps3 div{padding:16px;border:1px solid var(--line);border-radius:var(--r);background:#0e1630}
.steps3 b{display:inline-grid;place-items:center;width:26px;height:26px;border-radius:50%;background:linear-gradient(135deg,var(--accent),var(--accent2));color:#07101e;font-size:13px;margin-right:8px}
.appcard{cursor:pointer;transition:.15s;display:flex;flex-direction:column;gap:8px;margin:0}
.appcard:hover{border-color:var(--accent);transform:translateY(-2px)}
.ico{font-size:28px;line-height:1}
.stepper{display:flex;gap:8px;margin-bottom:18px;flex-wrap:wrap}
.stepper span{padding:6px 14px;border-radius:99px;border:1px solid var(--line);font-size:13px;color:var(--muted)}
.stepper span.on{border-color:var(--accent);color:var(--accent);background:#0f2a2c}
.tabs{display:flex;gap:4px;border-bottom:1px solid var(--line);margin:14px 0 18px;flex-wrap:wrap}
.tabs a{padding:9px 15px;border-radius:9px 9px 0 0;color:var(--muted);font-weight:600;font-size:14px}
.tabs a.on{color:var(--accent);border-bottom:2px solid var(--accent)}
.tl{list-style:none;margin:0;padding:0}
.tl li{display:flex;gap:12px;padding:10px 0;border-bottom:1px solid #1a2547}
.tl li:last-child{border:0}
.tl .st{width:26px;height:26px;border-radius:50%;display:grid;place-items:center;font-size:13px;flex:none;border:1px solid var(--line);background:var(--inset)}
.tl li.run .st{border-color:var(--accent)}.tl li.ok .st{background:#0f2f25;border-color:#1f6b4c;color:var(--ok)}.tl li.err .st{background:#3a1717;border-color:#7a2c2c;color:var(--err)}.tl li.skip .st{opacity:.5}
.tl .tx{flex:1}
.spin{width:14px;height:14px;border:2px solid #3a4a7d;border-top-color:var(--accent);border-radius:50%;animation:sp .8s linear infinite;display:inline-block;vertical-align:-2px}
@keyframes sp{to{transform:rotate(360deg)}}
.bar{height:6px;border-radius:99px;background:#1a2547;overflow:hidden;margin:6px 0}
.bar i{display:block;height:100%;background:linear-gradient(90deg,var(--accent),var(--ok));transition:width .3s}
.box{white-space:pre-wrap;overflow:auto;max-height:280px;padding:11px 13px;border-radius:10px;background:var(--inset);border:1px solid #1a2547;line-height:1.6;font-size:14px;overflow-wrap:anywhere}
.box.full{max-height:none}
.md{line-height:1.75;font-size:15.5px;max-width:78ch}
.md h3,.md h4,.md h5{margin:18px 0 6px;color:var(--accent)}.md h3{font-size:18px}.md h4{font-size:16px}.md h5{font-size:15px}
.md ul,.md ol{margin:6px 0 12px;padding-left:24px}.md li{margin:3px 0}.md p{margin:0 0 12px}
.md blockquote{margin:10px 0;padding:8px 14px;border-left:3px solid var(--accent2);background:#141a3a;border-radius:0 8px 8px 0;color:#cfd7ff}
.md pre{background:var(--inset);border:1px solid #1a2547;border-radius:10px;padding:12px;overflow:auto;font-size:13px;line-height:1.5}
.md hr{border:0;border-top:1px solid var(--line);margin:16px 0}
.md table,.tbl{border-collapse:collapse;width:100%;font-size:14px}
.md th,.md td,.tbl th,.tbl td{border:1px solid #1f2c53;padding:7px 10px;text-align:left;vertical-align:top}
.md th,.tbl th{background:#16214a;font-weight:700}
.tblw{overflow:auto;max-height:480px;border-radius:10px;border:1px solid #1f2c53}
.tbl td img{width:64px;height:64px;object-fit:cover;border-radius:6px;cursor:zoom-in}
.kv{display:grid;grid-template-columns:minmax(110px,28%) 1fr;gap:8px 16px;font-size:14px;margin:0}
.kv dt{color:var(--muted);font-weight:600;text-transform:capitalize}.kv dd{margin:0}
.kv dd ul{margin:0;padding-left:18px}
.tags{display:flex;gap:6px;flex-wrap:wrap}.tags span{padding:2px 9px;border-radius:99px;background:#16214a;border:1px solid #27366b;font-size:12.5px}
.gal{display:grid;gap:12px;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));align-items:start}
.gal figure,.fig{margin:0;position:relative}
.gal img,.imgx{width:100%;height:auto;display:block;border-radius:12px;border:1px solid var(--line);cursor:zoom-in;background:var(--inset)}
.imgx{max-width:720px}
.cmp{display:grid;gap:12px;grid-template-columns:1fr 1fr;align-items:start}
@media(max-width:560px){.cmp{grid-template-columns:1fr}}
.cap2{font-size:12px;color:var(--muted);margin-bottom:4px;font-weight:600}
.show{position:relative;border-radius:14px;overflow:hidden;background:#000;border:1px solid var(--line);aspect-ratio:16/9;max-width:860px}
.show .sl{position:absolute;inset:0;opacity:0;transition:opacity .9s}
.show .sl.on{opacity:1}
.show .sl img{width:100%;height:100%;object-fit:cover;cursor:zoom-in}
.show .sl.on img{animation:kb 7s ease-out forwards}
@keyframes kb{from{transform:scale(1)}to{transform:scale(1.09)}}
.show .cap{position:absolute;left:0;right:0;bottom:0;padding:30px 18px 14px;background:linear-gradient(transparent,rgba(0,0,0,.85));color:#fff;font-size:16px;font-weight:600}
.show .ctl{position:absolute;top:10px;right:10px;display:flex;gap:6px;z-index:2}
.dots{display:flex;gap:6px;justify-content:center;margin-top:10px;max-width:860px}.dots i{width:9px;height:9px;border-radius:50%;background:#2a3a6d;cursor:pointer}.dots i.on{background:var(--accent)}
.frame{width:100%;height:520px;border:1px solid var(--line);border-radius:12px;background:#fff}
.code{position:relative}
.code pre{margin:0;background:var(--inset);border:1px solid #1a2547;border-radius:10px;padding:14px;overflow:auto;max-height:520px;font-size:13px;line-height:1.55;white-space:pre}
.up{border:2px dashed var(--line);border-radius:12px;padding:14px;text-align:center;cursor:pointer;color:var(--muted)}
.up:hover{border-color:var(--accent)}
.up .pv{display:flex;gap:8px;flex-wrap:wrap;justify-content:center;margin-top:8px}
.up img{max-width:100%;max-height:150px;border-radius:8px}
.step-card{border:1px solid var(--line);border-radius:12px;padding:14px;margin-bottom:10px;background:#0e1630}
.step-card .n{display:inline-grid;place-items:center;width:24px;height:24px;border-radius:50%;background:#1d2b5c;font-size:12px;font-weight:700;margin-right:8px}
details summary{cursor:pointer;color:var(--accent);font-size:13px;margin-top:8px}
.note{border-left:3px solid var(--accent2);padding:10px 14px;background:#141a3a;border-radius:0 10px 10px 0;font-size:14px}
.note.warn{border-color:var(--warn);background:#2a2410}.note.err{border-color:var(--err);background:#2a1212}.note.ok{border-color:var(--ok);background:#0f2a22}
.qa{border:1px solid var(--line);border-radius:12px;padding:12px 14px;margin:10px 0;background:#0e1630}
.qa b{display:block;margin-bottom:6px}
.qa .chips{justify-content:flex-start;margin:0 0 8px}
.modal{position:fixed;inset:0;background:rgba(3,6,15,.82);display:none;align-items:center;justify-content:center;padding:16px;z-index:60}
.modal.open{display:flex}
.dlg{background:var(--card);border:1px solid var(--line);border-radius:16px;width:min(900px,100%);max-height:calc(100vh - 32px);display:flex;flex-direction:column;overflow:hidden}
.dlg-h{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:15px 20px;border-bottom:1px solid var(--line)}
.dlg-h h2{margin:0}
.dlg-b{padding:18px 20px;overflow:auto;flex:1 1 auto;min-height:0}
.dlg-b>*+*{margin-top:14px}
.dlg-f{display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end;padding:13px 20px;border-top:1px solid var(--line)}
#lb{position:fixed;inset:0;background:rgba(2,4,10,.94);display:none;flex-direction:column;z-index:80}
#lb.open{display:flex}
#lb .lbm{flex:1;display:flex;align-items:center;justify-content:center;padding:16px;min-height:0}
#lb img{max-width:100%;max-height:100%;object-fit:contain;border-radius:8px}
#lb .lbb{display:flex;gap:8px;justify-content:center;align-items:center;padding:12px;flex-wrap:wrap}
.toasts{position:fixed;right:16px;bottom:16px;display:flex;flex-direction:column;gap:8px;z-index:90;max-width:min(380px,calc(100vw - 32px))}
.toast{padding:11px 15px;border-radius:10px;background:#0f2a22;border:1px solid #1f6b4c;font-size:14px;box-shadow:0 6px 24px #0008}
.toast.err{background:#2c1212;border-color:#7a2c2c}
.empty{text-align:center;padding:30px;color:var(--muted)}
.help{font-size:12px;color:var(--muted);margin-top:4px}
.big{font-size:15.5px}
.krow{display:grid;grid-template-columns:1.1fr 1.2fr 90px 1.6fr auto;gap:8px;align-items:center;padding:8px 0;border-bottom:1px solid #1a2547}
@media(max-width:760px){.krow{grid-template-columns:1fr 1fr}}
.res-item{display:flex;gap:10px;align-items:center;padding:8px 0;border-bottom:1px solid #1a2547}
.outcard{margin-bottom:14px}
</style>
</head>
<body>
<header class="top">
  <a class="brand" href="#/"><span>⚒️</span><i>Forge IA</i></a>
  <nav id="nav">
    <a href="#/" data-r="home" title="Vos applications">Mes apps</a>
    <a href="#/create" data-r="create" title="Décrire un besoin : l’IA construit l’app">＋ Créer</a>
    <a href="#/templates" data-r="templates" title="Applications prêtes à l’emploi">Modèles</a>
    <a href="#/blocks" data-r="blocks" title="Ce que l’IA sait faire">Capacités</a>
    <a href="#/settings" data-r="settings" title="Clés API (RPM), modèles, diagnostic">Réglages</a>
  </nav>
</header>
<main class="wrap" id="app"></main>
<div class="modal" id="modal"><div class="dlg" role="dialog" aria-modal="true"><div class="dlg-h"><h2 id="mTitle"></h2><button class="sm ghost" data-act="closeModal" aria-label="Fermer">✕</button></div><div class="dlg-b" id="mBody"></div><div class="dlg-f" id="mFoot"></div></div></div>
<div id="lb"><div class="lbm"><img id="lbImg" alt=""></div><div class="lbb"><button data-act="lbPrev">◀</button><span id="lbCount" class="muted small"></span><button data-act="lbNext">▶</button><a class="btn" id="lbDl" href="#">⬇ Télécharger</a><button data-act="lbClose">✕ Fermer</button></div></div>
<div class="toasts" id="toasts"></div>
<script>
const SELF = location.pathname.split('/').pop() || 'index.php';
const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const S = { boot: null, app: null, files: {}, run: null, draft: {idea: '', brief: null, answers: {}}, tab: 'use', bulk: null, stepVals: {} };
const EXAMPLES = [
  'Un outil qui transforme mes notes de réunion en compte rendu avec actions à mener',
  'Analyser 30 photos de produits en parallèle et sortir un tableau',
  'Un correcteur de discours politique qui garde ma voix',
  'Un générateur de mini-application web (calculateur, quiz…)',
  'Une app qui crée une courte vidéo animée à partir d’une idée'
];
async function api(action, body = {}) {
  const r = await fetch(SELF + '?action=' + action, {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)});
  let j; try { j = await r.json(); } catch { throw new Error('Réponse invalide du serveur (délai dépassé ?). Réessayez : le travail déjà fait est conservé.'); }
  if (j.error) throw new Error(j.error);
  return j;
}
function toast(msg, err) { const t = document.createElement('div'); t.className = 'toast' + (err ? ' err' : ''); t.textContent = msg; $('#toasts').appendChild(t); setTimeout(() => t.remove(), 4800); }
function modal(title, html, foot) { $('#mTitle').textContent = title; $('#mBody').innerHTML = html; $('#mFoot').innerHTML = foot ?? '<button data-act="closeModal">Fermer</button>'; $('#modal').classList.add('open'); initShows(); }
function closeModal() { $('#modal').classList.remove('open'); }
$('#modal').addEventListener('click', e => { if (e.target.id === 'modal') closeModal(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape') { closeModal(); lbClose(); } if ($('#lb').classList.contains('open')) { if (e.key === 'ArrowRight') lbStep(1); if (e.key === 'ArrowLeft') lbStep(-1); } });
const sleep = ms => new Promise(r => setTimeout(r, ms));
const dl = (name, text, type = 'text/plain') => { const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([text], {type: type + ';charset=utf-8'})); a.download = name; a.click(); };

/* ───── Rendu : texte, tableaux, images ───── */
const isImg = v => typeof v === 'string' && v.startsWith('img:');
const imgUrl = v => SELF + '?action=img&f=' + encodeURIComponent(v.slice(4));
const imgTag = (v, cls = '') => `<img class="${cls}" loading="lazy" src="${imgUrl(v)}" data-act="zoom" data-v="${esc(v)}" alt="Image">`;
function inl(s) { return esc(s).replace(/`([^`]+)`/g, '<code>$1</code>').replace(/\*\*(.+?)\*\*/g, '<b>$1</b>').replace(/(^|[\s(])\*(?!\s)([^*\n]+?)\*(?=[\s).,;:!?]|$)/g, '$1<i>$2</i>').replace(/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>'); }
function md(src) {
  const L = String(src ?? '').replace(/\r/g, '').split('\n'); const out = []; let i = 0;
  const blockStart = l => /^(#{1,4}\s|```|>\s?|\s*[-*•]\s+|\s*\d+[.)]\s+|\s*\|.*\||\s*(---|\*\*\*)\s*$)/.test(l);
  while (i < L.length) {
    const l = L[i]; let m;
    if (/^```/.test(l)) { const b = []; i++; while (i < L.length && !/^```/.test(L[i])) b.push(L[i++]); i++; out.push('<pre><code>' + esc(b.join('\n')) + '</code></pre>'); continue; }
    if (/^\s*$/.test(l)) { i++; continue; }
    if (m = l.match(/^(#{1,4})\s+(.*)$/)) { const n = Math.min(5, m[1].length + 2); out.push(`<h${n}>${inl(m[2])}</h${n}>`); i++; continue; }
    if (/^\s*(---|\*\*\*)\s*$/.test(l)) { out.push('<hr>'); i++; continue; }
    if (/^>\s?/.test(l)) { const b = []; while (i < L.length && /^>\s?/.test(L[i])) b.push(L[i++].replace(/^>\s?/, '')); out.push('<blockquote>' + inl(b.join(' ')) + '</blockquote>'); continue; }
    if (/^\s*\|.*\|\s*$/.test(l) && i + 1 < L.length && /^\s*\|?\s*:?-{2,}/.test(L[i + 1])) {
      const cells = r => r.trim().replace(/^\||\|$/g, '').split('|').map(c => c.trim()); const head = cells(l); i += 2; const rows = [];
      while (i < L.length && /^\s*\|.*\|\s*$/.test(L[i])) rows.push(cells(L[i++]));
      out.push('<div class="tblw"><table class="tbl"><thead><tr>' + head.map(h => `<th>${inl(h)}</th>`).join('') + '</tr></thead><tbody>' + rows.map(r => '<tr>' + r.map(c => `<td>${inl(c)}</td>`).join('') + '</tr>').join('') + '</tbody></table></div>'); continue; }
    if (/^\s*[-*•]\s+/.test(l)) { const b = []; while (i < L.length && /^\s*[-*•]\s+/.test(L[i])) b.push(L[i++].replace(/^\s*[-*•]\s+/, '')); out.push('<ul>' + b.map(x => `<li>${inl(x)}</li>`).join('') + '</ul>'); continue; }
    if (/^\s*\d+[.)]\s+/.test(l)) { const b = []; while (i < L.length && /^\s*\d+[.)]\s+/.test(L[i])) b.push(L[i++].replace(/^\s*\d+[.)]\s+/, '')); out.push('<ol>' + b.map(x => `<li>${inl(x)}</li>`).join('') + '</ol>'); continue; }
    const p = []; while (i < L.length && !/^\s*$/.test(L[i]) && (p.length === 0 || !blockStart(L[i]))) p.push(L[i++]);
    out.push('<p>' + p.map(inl).join('<br>') + '</p>');
  }
  return '<div class="md">' + out.join('') + '</div>';
}
function cell(v) {
  if (v == null || v === '') return '<span class="muted">—</span>';
  if (isImg(v)) return imgTag(v);
  if (Array.isArray(v)) return v.every(x => typeof x !== 'object') ? `<div class="tags">${v.map(x => `<span>${esc(x)}</span>`).join('')}</div>` : '<ul>' + v.map(x => `<li>${cell(x)}</li>`).join('') + '</ul>';
  if (typeof v === 'object') return kv(v);
  return esc(v).replace(/\n/g, '<br>');
}
function kv(o) {
  if (Array.isArray(o)) return cell(o);
  if (o && typeof o === 'object') return '<dl class="kv">' + Object.entries(o).map(([k, v]) => `<dt>${esc(k.replace(/_/g, ' '))}</dt><dd>${cell(v)}</dd>`).join('') + '</dl>';
  return esc(o);
}
function toRows(v) {
  if (!Array.isArray(v)) return null;
  if (v.every(x => x && typeof x === 'object' && !Array.isArray(x))) { const cols = [...new Set(v.flatMap(x => Object.keys(x)))]; return {cols, rows: v.map(x => cols.map(c => x[c]))}; }
  return {cols: ['#', 'Valeur'], rows: v.map((x, i) => [i + 1, x])};
}
const plain = v => v == null ? '' : typeof v === 'string' ? v : Array.isArray(v) && v.every(x => typeof x !== 'object') ? v.join('; ') : JSON.stringify(v);
function csvOf(t) { const q = s => '"' + String(s).replace(/"/g, '""') + '"'; return '﻿' + [t.cols, ...t.rows.map(r => r.map(plain))].map(r => r.map(q).join(';')).join('\n'); }
const OUTS = {};
let outSeq = 0;
function actions(...b) { return `<div class="row" style="margin-top:10px">${b.join('')}</div>`; }
function renderOutput(o) {
  const v = o.value, id = 'o' + (++outSeq); OUTS[id] = o; let h = '';
  const first = x => Array.isArray(x) ? x[0] : x;
  const txt = typeof v === 'string' ? v : JSON.stringify(v, null, 2);
  switch (o.type) {
    case 'markdown': h = md(txt) + actions(`<button class="sm" data-act="copyOut" data-v="${id}">📋 Copier</button>`, `<button class="sm" data-act="dlOut" data-v="${id}" data-f="md">⬇ .md</button>`); break;
    case 'text': h = `<div class="box">${esc(txt)}</div>` + actions(`<button class="sm" data-act="copyOut" data-v="${id}">📋 Copier</button>`, `<button class="sm" data-act="dlOut" data-v="${id}" data-f="txt">⬇ .txt</button>`); break;
    case 'image': case 'gallery': { const a = (Array.isArray(v) ? v : [v]).filter(isImg); h = a.length ? '<div class="gal">' + a.map(x => `<figure>${imgTag(x)}</figure>`).join('') + '</div>' + actions(a.length > 1 && S.boot?.has_zip ? `<a class="btn sm" href="${SELF}?action=zip&f=${a.map(x => x.slice(4)).join(',')}">⬇ Tout (zip)</a>` : '', `<a class="btn sm" href="${imgUrl(a[0])}&dl=1">⬇ Première image</a>`) : '<p class="muted">Aucune image générée.</p>'; break; }
    case 'compare': { const af = (Array.isArray(v) ? v : [v]).filter(isImg), bf = [first(o.before)].filter(isImg); h = `<div class="cmp"><div><div class="cap2">Avant</div>${bf[0] ? imgTag(bf[0]) : ''}</div><div><div class="cap2">Après</div>${af[0] ? imgTag(af[0]) : ''}</div></div>` + (af.length > 1 ? '<div class="cap2" style="margin-top:12px">Autres variantes</div><div class="gal">' + af.slice(1).map(x => imgTag(x)).join('') + '</div>' : ''); break; }
    case 'slideshow': h = slideshow(v); break;
    case 'table': { const t = toRows(v); h = t ? `<div class="tblw"><table class="tbl"><thead><tr>${t.cols.map(c => `<th>${esc(c.replace(/_/g, ' '))}</th>`).join('')}</tr></thead><tbody>${t.rows.map(r => '<tr>' + r.map(c => `<td>${cell(c)}</td>`).join('') + '</tr>').join('')}</tbody></table></div>` + actions(`<button class="sm" data-act="dlOut" data-v="${id}" data-f="csv">⬇ CSV</button>`, `<button class="sm" data-act="dlOut" data-v="${id}" data-f="json">⬇ JSON</button>`) : `<div class="box">${esc(txt)}</div>`; break; }
    case 'html': h = `<iframe class="frame" sandbox="allow-scripts allow-forms allow-modals" srcdoc="${esc(txt)}"></iframe>` + actions(`<button class="sm" data-act="dlOut" data-v="${id}" data-f="html">⬇ Télécharger l’app (.html)</button>`, `<button class="sm" data-act="openHtml" data-v="${id}">⛶ Plein écran</button>`, `<button class="sm" data-act="copyOut" data-v="${id}">📋 Copier le code</button>`); break;
    case 'code': h = `<div class="code"><div class="cap2">${esc(v.language || 'code')}</div><pre><code>${esc(v.code || '')}</code></pre></div>` + actions(`<button class="sm" data-act="copyOut" data-v="${id}">📋 Copier</button>`, `<button class="sm" data-act="dlOut" data-v="${id}" data-f="code">⬇ Télécharger</button>`); break;
    default: h = `<div class="box full">${kv(v)}</div>`;
  }
  return `<div class="card outcard" data-g="${id}"><h3>${esc(o.title)}</h3>${h}</div>`;
}
let slideId = 0; const SS = {};
function slideshow(frames) {
  const a = (Array.isArray(frames) ? frames : []).filter(f => f && isImg(f.image)); if (!a.length) return '<p class="muted">Aucune image clé.</p>';
  const id = 'sh' + (++slideId);
  return `<div class="show" id="${id}">${a.map((f, i) => `<div class="sl ${i ? '' : 'on'}"><img src="${imgUrl(f.image)}" data-act="zoom" data-v="${esc(f.image)}" alt=""><div class="cap">${esc(f.caption || '')}</div></div>`).join('')}<div class="ctl"><button class="sm" data-act="ssPlay" data-v="${id}">⏯</button></div></div><div class="dots" data-for="${id}">${a.map((_, i) => `<i class="${i ? '' : 'on'}" data-act="ssGo" data-v="${id}:${i}"></i>`).join('')}</div>` + actions(S.boot?.has_zip ? `<a class="btn sm" href="${SELF}?action=zip&f=${a.map(x => x.image.slice(4)).join(',')}">⬇ Images (zip)</a>` : '');
}
function ssGo(id, i) { const el = document.getElementById(id); if (!el) return; const sl = $$('.sl', el); i = (i + sl.length) % sl.length; sl.forEach((s, k) => s.classList.toggle('on', k === i)); $$('i', $(`.dots[data-for="${id}"]`)).forEach((d, k) => d.classList.toggle('on', k === i)); (SS[id] ||= {}).i = i; }
function ssStart(id) { const s = (SS[id] ||= {i: 0}); clearInterval(s.t); s.playing = true; s.t = setInterval(() => { if (!document.getElementById(id)) { clearInterval(s.t); return; } ssGo(id, s.i + 1); }, 3600); }
function initShows() { $$('.show').forEach(el => { if (!SS[el.id]?.t) ssStart(el.id); }); }
function valueHtml(v) {
  if (v == null || v === '') return '<span class="muted">(vide)</span>';
  if (isImg(v)) return imgTag(v, 'imgx');
  if (Array.isArray(v) && v.length && v.every(isImg)) return '<div class="gal">' + v.map(x => imgTag(x)).join('') + '</div>';
  if (typeof v === 'string') return `<div class="box" style="max-height:200px">${esc(v)}</div>`;
  return `<div class="box" style="max-height:260px">${kv(v)}</div>`;
}
/* Lightbox avec navigation */
const LB = {list: [], i: 0};
function lbOpen(list, i) { LB.list = list; LB.i = i; lbShow(); $('#lb').classList.add('open'); }
function lbShow() { const v = LB.list[LB.i]; $('#lbImg').src = imgUrl(v); $('#lbDl').href = imgUrl(v) + '&dl=1'; $('#lbCount').textContent = (LB.i + 1) + ' / ' + LB.list.length; }
function lbStep(d) { if (!LB.list.length) return; LB.i = (LB.i + d + LB.list.length) % LB.list.length; lbShow(); }
function lbClose() { $('#lb').classList.remove('open'); }

/* ───── Actions ───── */
const ACT = {
  closeModal, lbClose, lbPrev: () => lbStep(-1), lbNext: () => lbStep(1),
  zoom: el => { const g = el.closest('[data-g],.res-item,.dlg-b,.tl') || document; const list = [...new Set($$('[data-act=zoom]', g).map(x => x.dataset.v))]; lbOpen(list, Math.max(0, list.indexOf(el.dataset.v))); },
  copyOut: el => { const o = OUTS[el.dataset.v]; navigator.clipboard.writeText(o.type === 'code' ? o.value.code : (typeof o.value === 'string' ? o.value : JSON.stringify(o.value, null, 2))).then(() => toast('Copié')); },
  dlOut: el => { const o = OUTS[el.dataset.v], f = el.dataset.f, t = typeof o.value === 'string' ? o.value : JSON.stringify(o.value, null, 2);
    if (f === 'csv') dl('tableau.csv', csvOf(toRows(o.value)), 'text/csv'); else if (f === 'json') dl('donnees.json', t, 'application/json'); else if (f === 'html') dl('application.html', o.value, 'text/html');
    else if (f === 'code') { const ext = {python: 'py', javascript: 'js', js: 'js', typescript: 'ts', php: 'php', sql: 'sql', bash: 'sh', html: 'html', css: 'css', java: 'java', go: 'go', rust: 'rs', csharp: 'cs', cpp: 'cpp', c: 'c'}[(o.value.language || '').toLowerCase()] || 'txt'; dl('code.' + ext, o.value.code); }
    else dl('resultat.' + f, t, 'text/plain'); },
  openHtml: el => { const w = window.open('', '_blank'); if (w) { w.document.write(OUTS[el.dataset.v].value); w.document.close(); } },
  ssPlay: el => { const s = SS[el.dataset.v] ||= {i: 0}; if (s.playing) { clearInterval(s.t); s.playing = false; } else ssStart(el.dataset.v); },
  ssGo: el => { const [id, i] = el.dataset.v.split(':'); const s = SS[id]; if (s) { clearInterval(s.t); s.playing = false; } ssGo(id, +i); },
  example: el => { const t = $('#idea'); t.value = el.dataset.v; t.focus(); },
  analyze: () => doBrief(), refine: () => doBrief(true), build: () => doBuild(),
  backIdea: () => { S.draft.brief = null; viewCreate(); },
  pickOpt: el => { const q = el.closest('.qa'); $('input', q).value = el.dataset.v; $$('.chip', q).forEach(c => c.classList.toggle('on', c === el)); },
  openApp: el => location.hash = '#/app/' + el.dataset.id,
  install: async el => { try { el.disabled = true; const r = await api('template_install', {id: el.dataset.id}); toast('Application ajoutée'); location.hash = '#/app/' + r.id; } catch (e) { toast(e.message, true); el.disabled = false; } },
  run: () => runApp(), retry: el => resumeRun(+el.dataset.i),
  toggleVal: el => { const d = $('#sv' + el.dataset.i); d.hidden = !d.hidden; el.textContent = d.hidden ? 'voir le détail' : 'masquer'; },
  rate: async el => { if (!S.run) return; S.run.rating = +el.dataset.v; $$('[data-act=rate]').forEach(b => b.classList.toggle('on', +b.dataset.v === S.run.rating)); await api('run_feedback', {run_id: S.run.id, rating: S.run.rating, note: $('#fbNote').value}).catch(() => {}); },
  saveFb: async () => { try { await api('run_feedback', {run_id: S.run.id, rating: S.run.rating || 0, note: $('#fbNote').value}); toast('Retour enregistré'); } catch (e) { toast(e.message, true); } },
  evolveFb: async () => { await ACT.saveFb(); startEvolve({run_id: S.run.id, instruction: $('#fbNote').value, note: $('#fbNote').value}); },
  evolveInstr: () => { const t = $('#evoText').value.trim(); if (!t) return toast('Décrivez ce que vous voulez changer', true); startEvolve({instruction: t}); },
  evolveApply: () => applyEvolve(),
  keepVer: () => { closeModal(); toast('Nouvelle version conservée'); viewApp(S.app.id, S.tab); },
  revertVer: async el => { try { await api('version_restore', {id: S.app.id, version: +el.dataset.v}); await loadApp(S.app.id); closeModal(); toast('Version précédente restaurée'); viewApp(S.app.id, S.tab); } catch (e) { toast(e.message, true); } },
  openRun: async el => { try { const r = await api('run_get', {run_id: el.dataset.id}); S.run = {id: el.dataset.id, steps: r.steps, rating: r.rating}; $('#resCard').innerHTML = `<div class="row"><h3 class="sp">Exécution du ${esc(el.dataset.at)}</h3></div>${r.outputs.map(renderOutput).join('') || '<p class="muted">Aucune sortie.</p>'}${feedbackHtml(r.rating, r.note)}`; initShows(); $('#resCard').scrollIntoView({behavior: 'smooth'}); } catch (e) { toast(e.message, true); } },
  delApp: () => modal('Supprimer cette application ?', '<p>Cette action est définitive (versions et historique inclus).</p>', '<button data-act="closeModal">Annuler</button><button class="danger" data-act="delApp2">Supprimer</button>'),
  delApp2: async () => { await api('app_delete', {id: S.app.id}); closeModal(); toast('Supprimée'); location.hash = '#/'; },
  exportApp: async () => { const r = await api('app_export', {id: S.app.id}); dl((S.app.name || 'app').replace(/\W+/g, '_') + '.forge.json', JSON.stringify(r.export, null, 1), 'application/json'); },
  importApp: () => $('#impFile').click(),
  saveSpec: async () => { try { const r = await api('app_save_spec', {id: S.app.id, spec: $('#specJson').value}); if (!r.ok) { $('#specErr').innerHTML = '<div class="note err"><b>Spécification invalide :</b><br>' + r.errors.map(esc).join('<br>') + '</div>'; return; } toast('Enregistré (v' + r.version + ')'); await loadApp(S.app.id); viewApp(S.app.id, 'how'); } catch (e) { toast(e.message, true); } },
  restore: async el => { try { await api('version_restore', {id: S.app.id, version: +el.dataset.v}); toast('Version restaurée'); await loadApp(S.app.id); viewApp(S.app.id, 'versions'); } catch (e) { toast(e.message, true); } },
  saveKeys: async () => { try { const items = $$('.krow[data-i]').map(r => ({i: +r.dataset.i, rpm: +$('.rpm', r).value, label: $('.lab', r).value, del: $('.del', r).checked})); const r = await api('keys_save', {items, add: $('#keysAdd').value}); S.boot.keys = r.keys; S.boot.workers = r.workers; toast(r.keys.length + ' clé(s) enregistrée(s)'); viewSettings(); } catch (e) { toast(e.message, true); } },
  detect: async el => { el.disabled = true; try { const r = await api('models_detect'); S.boot.settings = r.settings; toast(`Modèles détectés : ${r.text.length} texte, ${r.image.length} image` + (r.video.length ? `, ${r.video.length} vidéo (non utilisable en gratuit)` : '')); viewSettings(); } catch (e) { toast(e.message, true); el.disabled = false; } },
  saveSettings: async () => { try { const r = await api('settings_save', {text_model: $('#sTxt').value, vision_model: $('#sVis').value, image_model: $('#sImg').value, image_size: $('#sSize').value, api_base: $('#sBase').value, default_rpm: +$('#sRpm').value, key_conc: +$('#sConc').value, bulk_workers: +$('#sWork').value}); S.boot.settings = r.settings; S.boot.workers = r.workers; toast('Réglages enregistrés'); } catch (e) { toast(e.message, true); } },
  diag: async el => { el.disabled = true; modal('Diagnostic en cours…', '<p><span class="spin"></span> Test du texte, de la vision et de l’image (peut prendre ~30 s)…</p>', ''); try { const r = await api('diagnose'); modal('Résultat du diagnostic', r.results.map(x => `<div class="row"><b>${esc(x.test)}</b><span class="badge ${x.ok ? 'native' : 'bad'}">${x.ok ? '✓ OK' : '✗ Échec'} · ${(x.ms / 1000).toFixed(1)} s</span></div><div class="box" style="max-height:120px">${esc(x.detail)}</div>`).join('')); } catch (e) { modal('Diagnostic', `<div class="note err">${esc(e.message)}</div>`); } el.disabled = false; },
  diagPar: async el => { el.disabled = true; modal('Test du parallélisme…', '<p><span class="spin"></span> Envoi de requêtes simultanées sur toutes les clés…</p>', ''); try { const r = await api('diagnose_parallel'); modal('Test du parallélisme', `<p><b>${r.ok}/${r.requests}</b> requêtes réussies en <b>${r.seconds} s</b>.</p><h3>Répartition par clé</h3>${Object.entries(r.per_key).map(([k, n]) => `<div class="row"><code>${esc(k)}</code><span class="badge native">${n} requêtes</span></div>`).join('') || '<p class="muted">Aucune.</p>'}${Object.keys(r.errors).length ? `<h3>Erreurs</h3>${Object.entries(r.errors).map(([k, n]) => `<div class="note err small">${n} × ${esc(k)}</div>`).join('')}` : ''}`); } catch (e) { modal('Test', `<div class="note err">${esc(e.message)}</div>`); } el.disabled = false; },
  journal: async () => { try { const r = await api('api_log'); modal('Journal des appels API', r.rows.length ? `<div class="tblw"><table class="tbl"><thead><tr><th>Heure</th><th>Appel</th><th>Modèle</th><th>Clé</th><th>HTTP</th><th>ms</th><th>Erreur</th></tr></thead><tbody>${r.rows.map(x => `<tr><td>${x.t}</td><td>${esc(x.kind)}</td><td>${esc(x.model)}</td><td>${esc(x.kmask)}</td><td>${x.ok ? '✓' : x.status}</td><td>${x.ms}</td><td>${esc(x.err)}</td></tr>`).join('')}</tbody></table></div>` : '<p class="muted">Aucun appel enregistré.</p>'); } catch (e) { toast(e.message, true); } },
  bulkStart: () => bulkStart(), bulkStop: () => { if (S.bulk) S.bulk.cancel = true; toast('Arrêt après les exécutions en cours…'); },
  bulkView: el => { const r = S.bulk.results[+el.dataset.k]; modal('Résultat #' + (+el.dataset.k + 1), r.error ? `<div class="note err">${esc(r.error)}</div>` : r.outputs.map(renderOutput).join('')); },
  bulkCsv: () => { const rows = S.bulk.results.map((r, k) => ({n: k + 1, entrée: S.bulk.labels[k], statut: r.error ? 'erreur' : 'ok', erreur: r.error || '', ...Object.fromEntries((r.outputs || []).map(o => [o.title, o.type === 'image' || o.type === 'gallery' || o.type === 'compare' ? [].concat(o.value).map(x => isImg(x) ? location.origin + location.pathname.replace(/[^/]*$/, '') + imgUrl(x) : x).join(' ') : plain(o.type === 'code' ? o.value.code : o.value)]))})); const t = toRows(rows); dl('lot-resultats.csv', csvOf(t), 'text/csv'); },
  bulkJson: () => dl('lot-resultats.json', JSON.stringify(S.bulk.results, null, 1), 'application/json'),
};
document.addEventListener('click', e => { const el = e.target.closest('[data-act]'); if (!el) return; const f = ACT[el.dataset.act]; if (f) { if (el.tagName === 'A' && el.getAttribute('href')) return; e.preventDefault(); f(el); } });

/* ───── Routeur ───── */
async function boot() { S.boot = await api('boot'); }
async function route() {
  const h = location.hash.replace(/^#\/?/, '').split('/'); const r = h[0] || 'home';
  $$('#nav a').forEach(a => a.classList.toggle('on', a.dataset.r === (r === 'app' ? 'home' : r)));
  window.scrollTo(0, 0);
  try {
    if (!S.boot || ['home', 'templates', 'settings'].includes(r)) await boot();
    ({home: viewHome, create: viewCreate, templates: viewTemplates, blocks: viewBlocks, settings: viewSettings}[r] || (r === 'app' ? () => viewApp(h[1], h[2] || 'use') : viewHome))();
  } catch (e) { $('#app').innerHTML = `<div class="card"><div class="note err">${esc(e.message)}</div></div>`; }
}
window.addEventListener('hashchange', route);
const capBadges = caps => (caps || []).map(c => `<span class="badge ${c.native ? 'native' : 'emu'}" title="${c.native ? 'Fonction native de l’API gratuite' : 'Absente de l’API gratuite : émulée par un bloc préprogrammé'}">${esc(c.cap)}</span>`).join(' ');
const keyWarn = () => S.boot.keys.length ? '' : `<div class="note warn" style="margin-bottom:16px"><b>Première étape :</b> ajoutez vos clés API Agnes (avec leur limite RPM) dans <a href="#/settings">Réglages</a>.</div>`;

function viewHome() {
  const apps = S.boot.apps;
  $('#app').innerHTML = `${keyWarn()}
  <section class="hero"><h1>Décrivez un outil.<br>L’IA le <i style="font-style:normal;color:var(--accent)">construit</i>.</h1>
  <p>Texte, analyse et création d’images, « vidéo », traitement en lot, apps web et code. L’IA vous pose des questions, conçoit le workflow, se relit, puis s’améliore avec vos retours. Toutes vos clés travaillent en parallèle.</p>
  <div class="ideabox"><textarea id="idea" placeholder="Ex. : une app qui lit 50 photos de tickets de caisse et range mes dépenses par catégorie…"></textarea>
  <div class="row" style="margin-top:12px"><span class="muted small sp">Plus c’est concret, mieux c’est. Vous validerez la compréhension avant la construction.</span><button class="primary" data-act="analyze">Créer mon application →</button></div>
  <div class="chips">${EXAMPLES.map(x => `<span class="chip" data-act="example" data-v="${esc(x)}">${esc(x.length > 54 ? x.slice(0, 52) + '…' : x)}</span>`).join('')}</div></div></section>
  <div class="steps3"><div><b>1</b><strong>Vous décrivez</strong><p class="muted small" style="margin-top:6px">En français, avec vos mots. L’IA vous pose les bonnes questions.</p></div><div><b>2</b><strong>L’IA conçoit et se relit</strong><p class="muted small" style="margin-top:6px">Choix des blocs, prompts, validation automatique, auto-réparation, revue de conception.</p></div><div><b>3</b><strong>Vous utilisez, elle évolue</strong><p class="muted small" style="margin-top:6px">Votre retour déclenche diagnostic, réécriture, test comparatif et retour arrière possible.</p></div></div>
  <div class="row" style="margin-bottom:12px"><h2 class="sp">Mes applications</h2><a class="btn sm" href="#/templates">Modèles prêts à l’emploi</a><button class="sm" data-act="importApp">Importer</button><input type="file" id="impFile" accept=".json" hidden></div>
  ${apps.length ? '<div class="grid">' + apps.map(a => `<div class="card appcard" data-act="openApp" data-id="${a.id}"><div class="row"><span class="ico">${esc(a.icon)}</span><div class="sp"></div>${a.bulk ? '<span class="badge blue">lot</span>' : ''}<span class="badge">v${a.version}</span></div><h3 style="margin:0">${esc(a.name)}</h3><p class="muted small" style="margin:0">${esc(a.description)}</p><div class="row">${capBadges(a.caps)}</div></div>`).join('') + '</div>'
  : `<div class="card empty">Aucune application pour l’instant.<br>Décrivez un besoin ci-dessus ou <a href="#/templates">installez un modèle</a>.</div>`}`;
  $('#impFile').onchange = async e => { try { const t = await e.target.files[0].text(); const r = await api('app_import', {data: t}); toast('Application importée'); location.hash = '#/app/' + r.id; } catch (er) { toast(er.message, true); } };
}

/* ───── Création : questions, compréhension, construction, revue ───── */
function qList(b) { return (b.questions || []).map(q => typeof q === 'string' ? {q, options: []} : q).filter(q => q && q.q); }
function viewCreate() {
  const d = S.draft;
  if (!d.brief) {
    $('#app').innerHTML = `${keyWarn()}<div class="stepper"><span class="on">1 · Décrire</span><span>2 · Questions et compréhension</span><span>3 · Construction</span></div>
    <div class="card"><h2>Que voulez-vous pouvoir faire ?</h2><p class="muted small">Décrivez le besoin comme à un collègue : qui l’utilise, ce qu’il fournit, ce qu’il veut obtenir, en combien d’exemplaires.</p>
    <textarea id="idea" style="min-height:150px" placeholder="Ex. : un outil pour mon association qui transforme un texte brut en post Instagram avec une image adaptée…">${esc(d.idea)}</textarea>
    <div class="chips" style="justify-content:flex-start">${EXAMPLES.map(x => `<span class="chip" data-act="example" data-v="${esc(x)}">${esc(x.length > 54 ? x.slice(0, 52) + '…' : x)}</span>`).join('')}</div>
    <div class="row" style="margin-top:14px"><button class="primary" data-act="analyze">Analyser mon besoin →</button></div></div>`; return;
  }
  const b = d.brief, L = a => (Array.isArray(a) ? a : []).map(x => `<li>${esc(typeof x === 'string' ? x : JSON.stringify(x))}</li>`).join(''), qs = qList(b);
  $('#app').innerHTML = `<div class="stepper"><span>1 · Décrire</span><span class="on">2 · Questions et compréhension</span><span>3 · Construction</span></div>
  <div class="card"><h2>${esc(b.titre || 'Votre application')}</h2><p class="big">${esc(b.resume || '')}</p>
  <div class="cols" style="margin-top:12px"><div><h3>Pour qui / contexte</h3><p class="small">${esc(b.utilisateur || '')}<br><span class="muted">${esc(b.contexte || '')}</span></p><h3>Vous fournirez</h3><ul class="small">${L(b.entrees)}</ul><h3>Vous obtiendrez</h3><ul class="small">${L(b.sorties)}</ul></div>
  <div><h3>Capacités mobilisées</h3><div class="row">${(b.capacites || []).map(c => `<span class="badge ${/émul/i.test(c) ? 'emu' : 'native'}">${esc(c)}</span>`).join(' ')}</div>
  ${(b.limites || []).length ? `<h3 style="margin-top:14px">Limites et solutions</h3><div class="note warn small"><ul style="margin:0;padding-left:18px">${L(b.limites)}</ul></div>` : ''}</div></div></div>
  <div class="card"><h2>${qs.length ? 'Quelques questions pour bien faire' : 'Compréhension complète'}</h2>
  <p class="muted small">${qs.length ? 'Cliquez une réponse proposée ou écrivez la vôtre. Ignorez celles qui ne vous concernent pas.' : 'L’IA n’a plus de question. Ajoutez une précision si vous le souhaitez.'}</p>
  ${qs.map((q, i) => `<div class="qa"><b>${esc(q.q)}</b>${(q.options || []).length ? `<div class="chips">${q.options.map(o => `<button class="chip" data-act="pickOpt" data-v="${esc(o)}">${esc(o)}</button>`).join('')}</div>` : ''}<input type="text" data-q="${i}" data-qq="${esc(q.q)}" placeholder="Votre réponse…"></div>`).join('')}
  <label class="f">Autres précisions ou corrections <small>(facultatif)</small></label><textarea id="adjust" placeholder="Ex. : il me faut aussi un export, et les résultats doivent rester courts…"></textarea>
  <div class="row" style="margin-top:14px"><button data-act="backIdea">← Modifier ma description</button><div class="sp"></div>${qs.length ? '<button data-act="refine">Affiner (l’IA reprend mes réponses)</button>' : ''}<button class="primary" data-act="build">Construire l’application ⚒️</button></div></div>`;
}
const collectAnswers = () => $$('[data-q]').map(i => i.value.trim() ? `Q : ${i.dataset.qq}\nR : ${i.value.trim()}` : '').filter(Boolean).concat($('#adjust')?.value.trim() ? ['Précisions : ' + $('#adjust').value.trim()] : []).join('\n');
async function doBrief(again) {
  const idea = again ? S.draft.idea : $('#idea').value.trim(); if (idea.length < 8) return toast('Décrivez votre besoin en une phrase au moins.', true);
  const answers = again ? (S.draft.answers = [S.draft.answers || '', collectAnswers()].filter(Boolean).join('\n')) : ''; if (!again) S.draft.answers = '';
  S.draft.idea = idea; if (!location.hash.startsWith('#/create')) location.hash = '#/create';
  $('#app').innerHTML = `<div class="stepper"><span class="on">1 · Décrire</span><span>2 · Questions et compréhension</span><span>3 · Construction</span></div><div class="card empty"><span class="spin"></span> L’IA analyse votre besoin…</div>`;
  try { const r = await api('app_brief', {idea, answers}); S.draft.brief = r.brief; viewCreate(); } catch (e) { toast(e.message, true); S.draft.brief = again ? S.draft.brief : null; viewCreate(); }
}
async function doBuild() {
  const adjust = [S.draft.answers || '', collectAnswers()].filter(Boolean).join('\n');
  const prog = t => $('#app').innerHTML = `<div class="stepper"><span>1 · Décrire</span><span>2 · Questions et compréhension</span><span class="on">3 · Construction</span></div><div class="card"><h2><span class="spin"></span> ${t}</h2><p class="small muted">Conception du workflow → validation automatique et réparation → revue de conception critique. Environ 1 à 2 minutes.</p></div>`;
  prog('Conception du workflow…');
  try {
    const r = await api('app_build', {idea: S.draft.idea, brief: S.draft.brief, adjust}); S.draft = {idea: '', brief: null, answers: ''};
    prog('Revue de conception critique…'); let rev = null; try { rev = await api('app_review', {id: r.id}); } catch {}
    location.hash = '#/app/' + r.id;
    modal('Application créée ✓', `<p>${esc(r.explication || 'Votre application est prête.')}</p>${r.attempts > 1 ? `<div class="note small">Auto-réparation : ${r.attempts - 1} défaut(s) de la première version corrigé(s) par l’IA.</div>` : ''}${rev?.changed ? `<h3>Améliorations de la revue</h3><ul>${(rev.changelog || []).map(c => `<li>${esc(typeof c === 'string' ? c : JSON.stringify(c))}</li>`).join('')}</ul>` : ''}`, `<button class="primary" data-act="closeModal">Ouvrir mon application</button>`);
  } catch (e) { toast(e.message, true); viewCreate(); }
}

function viewTemplates() {
  $('#app').innerHTML = `<h2>Modèles prêts à l’emploi</h2><p class="muted">Installez-en un en un clic : vous pourrez ensuite le modifier en décrivant vos changements.</p>
  <div class="grid">${S.boot.templates.map(t => `<div class="card" style="margin:0"><div class="ico">${esc(t.icon)}</div><h3 style="margin:8px 0 4px">${esc(t.name)}</h3><p class="muted small">${esc(t.description)}</p><div class="row" style="margin-bottom:12px">${capBadges(t.caps)}${t.bulk ? '<span class="badge blue">lot</span>' : ''}</div><button class="primary sm" data-act="install" data-id="${t.id}">Installer (${t.steps} étapes)</button></div>`).join('')}</div>`;
}
function viewBlocks() {
  $('#app').innerHTML = `<h2>Ce que l’IA sait faire</h2><p class="muted">Chaque application est un assemblage de ces blocs. Ceux marqués « émulé » remplacent des fonctions absentes de l’API gratuite.</p>
  <div class="note" style="margin:14px 0"><b>API gratuite Agnes :</b> texte → texte ✓ · image → texte ✓ · texte → image ✓ · vidéo ✗ · image → image ✗ (émulés par blocs).<br><b>Logique avancée :</b> questions, décisions (<code>when</code>), boucles de qualité, traitement en lot parallèle (<code>each</code>), génération de code et d’apps web.</div>
  <div class="grid">${Object.entries(S.boot.blocks).map(([id, b]) => `<div class="card" style="margin:0"><div class="row"><span class="ico">${b.icon}</span><h3 style="margin:0">${esc(b.label)}</h3></div><div style="margin:10px 0"><span class="badge ${b.native ? 'native' : 'emu'}">${esc(b.cap)}</span></div><p class="small">${esc(b.desc)}</p><p class="tiny muted">Type : <code>${id}</code><br>${esc(b.params)}</p></div>`).join('')}</div>`;
}
function viewSettings() {
  const s = S.boot.settings, K = S.boot.keys, opt = (list, cur, blank) => (blank ? '<option value="">(identique au texte)</option>' : '') + [...new Set([cur, ...list])].filter(Boolean).map(m => `<option ${m === cur ? 'selected' : ''}>${esc(m)}</option>`).join('');
  const total = K.reduce((a, k) => a + k.rpm, 0);
  $('#app').innerHTML = `<h2>Réglages</h2>
  <div class="card"><h3>🔑 Clés API Agnes — en parallèle, avec leur propre RPM</h3>
  <p class="muted small">Chaque clé a sa limite de requêtes par minute. Forge répartit les appels sur toutes les clés en même temps, respecte le RPM de chacune, met en pause une clé qui répond « 429 » puis la réutilise. Capacité cumulée : <b>${total} requêtes/min</b> sur ${K.length} clé(s) · ${S.boot.workers} exécutions simultanées en lot.</p>
  ${K.length ? `<div class="krow tiny muted"><span>Clé</span><span>Libellé</span><span>RPM</span><span>État</span><span>Suppr.</span></div>` + K.map(k => `<div class="krow" data-i="${k.i}"><code>${esc(k.mask)}</code><input class="lab" value="${esc(k.label)}" placeholder="libellé"><input class="rpm" type="number" min="1" max="600" value="${k.rpm}"><span class="tiny">${k.cooldown ? `<span class="badge bad">pause ${k.cooldown}s</span>` : '<span class="badge native">prête</span>'} <span class="badge">${k.hits}/${k.rpm} cette minute</span> <span class="badge">${k.ok} ok</span>${k.fail ? ` <span class="badge bad" title="${esc(k.last_err)}">${k.fail} échecs</span>` : ''}</span><label class="tiny"><input class="del" type="checkbox"> </label></div>`).join('') : '<p class="muted">Aucune clé.</p>'}
  <label class="f">Ajouter des clés <small>une par ligne : <code>sk-… | RPM | libellé</code> (RPM facultatif)</small></label><textarea id="keysAdd" placeholder="sk-aaaa… | 30 | clé perso&#10;sk-bbbb… | 60"></textarea>
  <div class="row" style="margin-top:10px"><button class="primary" data-act="saveKeys">Enregistrer</button><button data-act="diagPar">⚡ Tester le parallélisme</button><button data-act="diag">🩺 Diagnostic texte / vision / image</button><button data-act="journal">📜 Journal des appels</button></div>
  <p class="help">Protégez l’accès à ce site (mot de passe serveur) s’il est public : les clés sont stockées dans le dossier data/ (protégé par .htaccess).</p></div>
  <div class="card"><h3>⚙️ Cadence</h3><div class="cols"><div><label class="f">RPM par défaut des nouvelles clés</label><input id="sRpm" type="number" min="1" max="600" value="${s.default_rpm}"></div><div><label class="f">Requêtes simultanées max par clé</label><input id="sConc" type="number" min="1" max="10" value="${s.key_conc}"></div></div>
  <label class="f">Exécutions simultanées en mode Lot <small>0 = automatique (${S.boot.workers})</small></label><input id="sWork" type="number" min="0" max="20" value="${s.bulk_workers}"></div>
  <div class="card"><h3>🧠 Modèles</h3><div class="row"><button data-act="detect">🔄 Détecter les modèles de mon compte</button><span class="muted small">Garde la liste à jour (image 2.5, 3.0…).</span></div>
  <div class="cols" style="margin-top:6px"><div><label class="f">Modèle de texte</label><select id="sTxt">${opt(s.text_models, s.text_model)}</select><label class="f">Modèle de vision</label><select id="sVis">${opt(s.text_models, s.vision_model, true)}</select></div>
  <div><label class="f">Modèle d’image</label><select id="sImg">${opt(s.image_models, s.image_model)}</select><p class="help">Si un modèle est refusé, Forge bascule sur les suivants de la liste.</p><label class="f">Qualité d’image</label><select id="sSize">${['1K', '2K'].map(x => `<option ${x === s.image_size ? 'selected' : ''}>${x}</option>`).join('')}</select></div></div>
  <label class="f">URL de l’API</label><input id="sBase" value="${esc(s.api_base)}"><div class="row" style="margin-top:14px"><button class="primary" data-act="saveSettings">Enregistrer</button></div></div>`;
  if (s.vision_model) $('#sVis').value = s.vision_model;
}

/* ───── Application ───── */
async function loadApp(id) { S.app = (await api('app_get', {id})).app; }
async function viewApp(id, tab) {
  if (!S.app || S.app.id !== id) { await loadApp(id); S.files = {}; S.run = null; S.bulk = null; }
  const a = S.app; S.tab = tab;
  const tabs = [['use', 'Utiliser'], ['bulk', 'Lot (en masse)'], ['how', 'Fonctionnement'], ['improve', 'Améliorer'], ['versions', 'Versions']];
  $('#app').innerHTML = `${keyWarn()}<div class="row"><span class="ico">${esc(a.icon)}</span><div class="sp"><h1 style="font-size:26px">${esc(a.name)}</h1><p class="muted small" style="margin:2px 0 0">${esc(a.description)}</p></div><button class="sm" data-act="exportApp">Exporter</button><button class="sm danger" data-act="delApp">Supprimer</button></div>
  <div class="row" style="margin-top:10px">${capBadges(a.caps)}<span class="badge">v${a.version}</span></div>
  <div class="tabs">${tabs.map(([k, l]) => `<a href="#/app/${id}/${k}" class="${k === tab ? 'on' : ''}">${l}</a>`).join('')}</div><div id="tabBody"></div>`;
  ({use: tabUse, bulk: tabBulk, how: tabHow, improve: tabImprove, versions: tabVersions}[tab] || tabUse)();
}
function inputHtml(i, wide) {
  const h = i.help ? `<div class="help">${esc(i.help)}</div>` : '', lab = `<label class="f">${esc(i.label)}${i.required ? ' *' : (i.type === 'select' ? '' : '<small>facultatif</small>')}</label>`;
  const w = wide || ['textarea', 'list', 'image', 'images', 'file'].includes(i.type) ? ' wide' : '';
  let f;
  if (i.type === 'textarea' || i.type === 'list') f = lab + `<textarea data-in="${i.id}" style="min-height:${i.type === 'list' ? 130 : 110}px" placeholder="${esc(i.placeholder || (i.type === 'list' ? 'Une entrée par ligne…' : ''))}">${esc(i.default)}</textarea>`;
  else if (i.type === 'file') f = lab + `<textarea data-in="${i.id}" placeholder="Collez le contenu ou choisissez un fichier texte / CSV…">${esc(i.default)}</textarea><div style="margin-top:6px"><input type="file" accept=".txt,.csv,.md,.json,.tsv" data-txtfile="${i.id}"></div>`;
  else if (i.type === 'select') f = lab + `<select data-in="${i.id}">${(i.options || []).map(o => `<option ${o === i.default ? 'selected' : ''}>${esc(o)}</option>`).join('')}</select>`;
  else if (i.type === 'number') f = lab + `<input type="number" data-in="${i.id}" value="${esc(i.default)}">`;
  else if (i.type === 'toggle') f = `<label class="f row"><input type="checkbox" data-in="${i.id}" ${i.default === 'oui' ? 'checked' : ''}> ${esc(i.label)}</label>`;
  else if (i.type === 'image' || i.type === 'images') f = lab + `<div class="up" data-up="${i.id}" data-multi="${i.type === 'images' ? 1 : 0}">📷 Cliquer pour choisir ${i.type === 'images' ? 'des images (plusieurs)' : 'une image'}<div class="pv" id="pv_${i.id}"></div><input type="file" accept="image/*" ${i.type === 'images' ? 'multiple' : ''} hidden data-file="${i.id}"></div>`;
  else f = lab + `<input type="text" data-in="${i.id}" value="${esc(i.default)}" placeholder="${esc(i.placeholder)}">`;
  return `<div class="${w.trim()}">${f}${h}</div>`;
}
function bindInputs(root) {
  $$('[data-up]', root).forEach(z => { const f = $('input', z), id = z.dataset.up, multi = z.dataset.multi === '1'; z.addEventListener('click', e => { if (e.target !== f) f.click(); });
    f.onchange = async () => { const arr = await Promise.all([...f.files].slice(0, 12).map(resizeFile)); S.files[id] = multi ? arr : arr[0]; paintPv(id, multi); }; if (S.files[id]) paintPv(id, multi); });
  $$('[data-txtfile]', root).forEach(f => f.onchange = async () => { $(`[data-in="${f.dataset.txtfile}"]`, root).value = await f.files[0].text(); });
}
function paintPv(id, multi) { const v = S.files[id]; $('#pv_' + id).innerHTML = (multi ? v : [v]).map(x => `<img src="${x}" alt="">`).join(''); }
function resizeFile(file) { return new Promise((res, rej) => { const rd = new FileReader(); rd.onload = () => { const im = new Image(); im.onload = () => { const k = Math.min(1, 1280 / Math.max(im.width, im.height)), c = document.createElement('canvas'); c.width = Math.round(im.width * k); c.height = Math.round(im.height * k); c.getContext('2d').drawImage(im, 0, 0, c.width, c.height); res(c.toDataURL('image/jpeg', .86)); }; im.onerror = rej; im.src = rd.result; }; rd.onerror = rej; rd.readAsDataURL(file); }); }
const collect = (root = document) => { const o = {}; $$('[data-in]', root).forEach(el => o[el.dataset.in] = el.type === 'checkbox' ? el.checked : el.value); return o; };
function tabUse() {
  const a = S.app;
  $('#tabBody').innerHTML = `<div class="card"><h3>① Vos données</h3><div class="inputs">${a.spec.inputs.map(i => inputHtml(i)).join('') || '<p class="muted">Aucune donnée à fournir.</p>'}</div><div class="row" style="margin-top:18px"><button class="primary" id="runBtn" data-act="run">▶ Lancer</button><span class="muted small">${a.spec.steps.length} étape(s) : ${a.spec.steps.map(s => esc(s.label)).join(' → ')}</span></div></div>
  <div id="resCard"></div><div id="runsList"></div>`;
  bindInputs($('#tabBody')); loadRuns();
}
async function loadRuns() { try { const r = await api('runs_list', {id: S.app.id}); if (!$('#runsList')) return; $('#runsList').innerHTML = r.runs.length ? `<details class="card"><summary style="margin:0">Dernières exécutions (${r.runs.length})</summary><div style="margin-top:10px">${r.runs.map(x => `<div class="res-item"><span>${x.status === 'done' ? '✅' : '⏳'}</span><span class="sp small">${esc(x.title)}<br><span class="tiny muted">${esc(x.at.replace('T', ' '))}${x.rating ? (x.rating > 0 ? ' · 👍' : ' · 👎') : ''}</span></span><button class="sm" data-act="openRun" data-id="${x.id}" data-at="${esc(x.at.replace('T', ' '))}">Rouvrir</button></div>`).join('')}</div></details>` : ''; } catch {} }
const ICON = {llm_text: '✍️', vision: '👁️', image_gen: '🎨', image_remix: '🪄', storyboard: '🎞️', forge_agent: '🧠', compose: '📎', ask: '❓', router: '🔀', refine: '🔁', data: '🧮', html_app: '🧩', code_gen: '💻'};
function tlHtml(steps) { return `<ul class="tl">${steps.map((s, i) => `<li id="st${i}"><span class="st">${i + 1}</span><div class="tx"><b>${ICON[s.type] || ''} ${esc(s.label)}${s.each ? ' <span class="badge blue">lot parallèle</span>' : ''}</b><div class="tiny muted">${esc(s.why)}</div><div class="tiny" id="stm${i}"></div><div id="sq${i}"></div><div id="sv${i}" hidden style="margin-top:8px"></div></div></li>`).join('')}</ul>`; }
function setStep(i, state, msg, extra = '') {
  const li = $('#st' + i); if (!li) return; li.className = state; const st = $('.st', li);
  st.innerHTML = state === 'run' ? '<span class="spin"></span>' : state === 'ok' ? '✓' : state === 'err' ? '!' : state === 'skip' ? '–' : i + 1; $('#stm' + i).innerHTML = (msg || '') + extra;
}
/* Cœur d'exécution partagé (simple et lot) : gère phases, pauses « ask », reprise */
async function execRun(runId, steps, hooks, from = 0) {
  for (let i = from; i < steps.length; i++) {
    let phase = 0; hooks.start?.(i);
    while (true) {
      const r = await api('run_step', {run_id: runId, i, phase});
      if (r.pause) { const ans = await hooks.ask(i, r.questions); const a = await api('run_answer', {run_id: runId, i, answers: ans}); hooks.ok?.(i, {value: a.value, ms: r.ms}); break; }
      if (r.more) { phase++; hooks.more?.(i, r); continue; }
      hooks.ok?.(i, r); break;
    }
  }
}
function askForm(i, qs) {
  return new Promise(res => {
    const box = $('#sq' + i); box.innerHTML = `<div class="note" style="margin-top:8px"><b>L’IA a besoin de précisions</b>${qs.map((q, k) => `<div class="qa"><b>${esc(q.q)}</b>${(q.options || []).length ? `<div class="chips">${q.options.map(o => `<button class="chip" data-act="pickOpt" data-v="${esc(o)}">${esc(o)}</button>`).join('')}</div>` : ''}<input type="text" data-a="${k}" placeholder="Votre réponse (facultatif)…"></div>`).join('')}<div class="row"><button class="primary sm" id="askGo${i}">Continuer</button><button class="sm" id="askSkip${i}">Passer</button></div></div>`;
    $('#stm' + i).textContent = 'En attente de vos réponses…'; $('.st', $('#st' + i)).textContent = '?';
    const done = skip => { const a = qs.map((_, k) => skip ? '' : $(`[data-a="${k}"]`, box).value); box.innerHTML = ''; res(a); };
    $('#askGo' + i).onclick = () => done(false); $('#askSkip' + i).onclick = () => done(true);
  });
}
async function runApp() {
  const a = S.app; const btn = $('#runBtn'); btn.disabled = true; S.stepVals = {};
  try {
    const r = await api('run_start', {app_id: a.id, inputs: collect($('#tabBody')), files: S.files});
    S.run = {id: r.run_id, steps: r.steps, rating: 0};
    $('#resCard').innerHTML = `<div class="card" id="tlCard"><h3>② Déroulement</h3>${tlHtml(r.steps)}</div><div id="outs"></div>`; $('#tlCard').scrollIntoView({behavior: 'smooth', block: 'start'});
    await resumeRun(0);
  } catch (e) { toast(e.message, true); }
  btn.disabled = false;
}
async function resumeRun(from) {
  const R = S.run;
  const hooks = {
    start: i => setStep(i, 'run', 'En cours…'),
    more: (i, r) => setStep(i, 'run', esc(r.status || 'En cours…') + (r.progress ? `<div class="bar"><i style="width:${Math.round(r.progress[0] / r.progress[1] * 100)}%"></i></div>` : '')),
    ok: (i, r) => { setStep(i, r.skipped ? 'skip' : 'ok', r.skipped ? 'Ignorée (condition non remplie)' : `${(r.ms / 1000).toFixed(1)} s`, r.skipped ? '' : ` · <a href="#" data-act="toggleVal" data-i="${i}">voir le détail</a>`); $('#sv' + i).innerHTML = valueHtml(r.value); },
    ask: askForm
  };
  try { await execRun(R.id, R.steps, hooks, from); }
  catch (e) { const i = Math.max(0, $$('#tlCard li').findIndex(l => l.classList.contains('run'))); setStep(i, 'err', `<span style="color:var(--err)">${esc(e.message)}</span> `, `<button class="sm" data-act="retry" data-i="${i}">↻ Réessayer cette étape</button>`); return; }
  const out = await api('run_get', {run_id: R.id});
  const tl = $('#tlCard'); tl.outerHTML = `<details class="card" id="tlCard"><summary style="margin:0">Déroulement terminé (${R.steps.length} étapes)</summary>${tl.innerHTML.replace(/^<h3>.*?<\/h3>/, '')}</details>`;
  $('#outs').innerHTML = `${out.outputs.map(renderOutput).join('') || '<div class="card empty">Aucun résultat à afficher.</div>'}${feedbackHtml(0, '')}`; initShows();
  $('#outs').scrollIntoView({behavior: 'smooth', block: 'start'}); loadRuns();
}
const feedbackHtml = (rating, note) => `<div class="card"><h3>③ Votre avis fait évoluer l’app</h3><p class="muted small">Dites ce qui va ou non : l’IA diagnostique l’étape en cause, vous pose des questions si besoin, réécrit l’app, la retestera sur ce même cas et vous dira si c’est mieux — avec retour arrière possible.</p>
  <div class="row"><button class="sm ${rating > 0 ? 'on' : ''}" data-act="rate" data-v="1">👍 Bien</button><button class="sm ${rating < 0 ? 'on' : ''}" data-act="rate" data-v="-1">👎 À améliorer</button></div>
  <textarea id="fbNote" placeholder="Ex. trop long, ton trop formel, j’aime les phrases courtes…" style="margin-top:10px;min-height:70px">${esc(note || '')}</textarea>
  <div class="row" style="margin-top:10px"><button class="sm" data-act="saveFb">Enregistrer le retour</button><button class="primary sm" data-act="evolveFb">🔁 Améliorer l’app avec ce retour</button></div></div>`;

/* ───── Évolution : diagnostic → questions → réécriture → rejeu → juge ───── */
let EV = null;
async function startEvolve(ctx) {
  EV = {...ctx}; modal('Analyse en cours…', '<p><span class="spin"></span> L’IA étudie la trace de l’exécution et cherche la cause du problème…</p>', '');
  try {
    const r = await api('app_evolve_plan', {id: S.app.id, instruction: ctx.instruction || '', run_id: ctx.run_id || ''}); EV.plan = r.plan; const qs = qList(r.plan);
    modal('Diagnostic et plan', `${r.plan.diagnostic ? `<div class="note"><b>Diagnostic :</b> ${esc(r.plan.diagnostic)}${r.plan.etape_concernee ? ` <span class="badge">étape : ${esc(r.plan.etape_concernee)}</span>` : ''}</div>` : ''}
      ${(r.plan.plan || []).length ? `<h3>Modifications prévues</h3><ul>${r.plan.plan.map(p => `<li>${esc(typeof p === 'string' ? p : JSON.stringify(p))}</li>`).join('')}</ul>` : ''}
      ${qs.length ? `<h3>Questions de l’IA</h3>${qs.map((q, i) => `<div class="qa"><b>${esc(q.q)}</b>${(q.options || []).length ? `<div class="chips">${q.options.map(o => `<button class="chip" data-act="pickOpt" data-v="${esc(o)}">${esc(o)}</button>`).join('')}</div>` : ''}<input type="text" data-eq="${i}" data-qq="${esc(q.q)}" placeholder="Votre réponse…"></div>`).join('')}` : ''}`,
      `<button data-act="closeModal">Annuler</button><button class="primary" data-act="evolveApply">Appliquer ces changements</button>`);
  } catch (e) { closeModal(); toast(e.message, true); }
}
async function applyEvolve() {
  const answers = $$('[data-eq]').map(i => i.value.trim() ? `Q : ${i.dataset.qq}\nR : ${i.value.trim()}` : '').filter(Boolean).join('\n');
  modal('Réécriture de l’application…', '<p><span class="spin"></span> L’IA réécrit les étapes concernées, valide la spécification et se répare si besoin (30 à 90 s)…</p>', '');
  try {
    const r = await api('app_evolve', {id: S.app.id, instruction: EV.instruction || '', run_id: EV.run_id || '', plan: EV.plan, answers}); await loadApp(S.app.id);
    let verdict = '';
    if (EV.run_id) {
      modal('Test de la nouvelle version…', '<p><span class="spin"></span> L’IA rejoue le même cas avec la nouvelle version, puis compare les deux résultats…</p>', '');
      try {
        const rp = await api('run_replay', {run_id: EV.run_id}); const hooks = {ask: async (i, qs) => qs.map(() => ''), ok() {}, more() {}, start() {}};
        await execRun(rp.run_id, rp.steps, hooks); const j = await api('evolve_judge', {old_run: EV.run_id, new_run: rp.run_id, note: EV.note || EV.instruction || ''});
        const out = await api('run_get', {run_id: rp.run_id}); S.run = {id: rp.run_id, steps: rp.steps, rating: 0};
        verdict = `<h3>Verdict du test sur le même cas</h3><div class="note ${j.verdict === 'pire' ? 'err' : j.verdict === 'mieux' ? 'ok' : ''}"><b>${j.verdict === 'mieux' ? '✓ Meilleur' : j.verdict === 'pire' ? '✗ Moins bon' : j.verdict ? '≈ Équivalent' : 'Non comparable automatiquement'}</b><ul style="margin:6px 0 0;padding-left:18px">${(j.raisons || []).map(x => `<li>${esc(x)}</li>`).join('')}</ul></div><h3>Nouveau résultat</h3>${out.outputs.map(renderOutput).join('')}`;
        EV.verdict = j.verdict;
      } catch (e) { verdict = `<div class="note warn small">Test automatique impossible : ${esc(e.message)}</div>`; }
    }
    modal('Application améliorée (v' + r.version + ')', `<h3>Changements</h3><ul>${(r.changelog || []).map(c => `<li>${esc(typeof c === 'string' ? c : JSON.stringify(c))}</li>`).join('') || '<li>Mise à jour des prompts.</li>'}</ul>${r.memory ? `<h3>Ce que l’app a retenu de vous</h3><div class="box">${esc(r.memory)}</div>` : ''}${r.repairs?.length ? `<div class="note small">Auto-réparation appliquée (${r.repairs.length}).</div>` : ''}${verdict}`,
      `<button data-act="revertVer" data-v="${r.previous}">↩ Revenir à la version précédente</button><button class="primary" data-act="keepVer">Garder cette version</button>`);
  } catch (e) { closeModal(); toast(e.message, true); }
}

/* ───── Onglet Lot : exécutions en masse, parallèles ───── */
function tabBulk() {
  const a = S.app, vary = a.spec.inputs.filter(i => ['textarea', 'text', 'list', 'image', 'images', 'file'].includes(i.type));
  if (!vary.length) { $('#tabBody').innerHTML = '<div class="card empty">Cette application n’a pas d’entrée adaptée au traitement en lot.</div>'; return; }
  const cur = S.bulkVar && vary.find(v => v.id === S.bulkVar) ? S.bulkVar : vary[0].id;
  $('#tabBody').innerHTML = `<div class="card"><h3>Traiter beaucoup d’éléments d’un coup</h3><p class="muted small">Une exécution complète de l’app par élément, lancées en parallèle (${S.boot.workers} en même temps) sur toutes vos clés, dans le respect de leur RPM. Les étapes « questions » sont ignorées en lot.</p>
  <label class="f">Champ qui varie</label><select id="bulkVar">${vary.map(v => `<option value="${v.id}" ${v.id === cur ? 'selected' : ''}>${esc(v.label)}</option>`).join('')}</select><div id="bulkIn"></div>
  <h3 style="margin-top:18px">Autres paramètres (identiques pour toutes les exécutions)</h3><div class="inputs" id="bulkFixed"></div>
  <div class="row" style="margin-top:14px"><label class="small">Simultanées :</label><input id="bulkW" type="number" min="1" max="20" value="${S.boot.workers}" style="width:80px"><button class="primary" data-act="bulkStart" id="bulkBtn">▶ Lancer le lot</button><button data-act="bulkStop" id="bulkStop" hidden>⏹ Arrêter</button></div></div><div id="bulkOut"></div>`;
  const draw = () => {
    const id = $('#bulkVar').value, inp = a.spec.inputs.find(i => i.id === id); S.bulkVar = id;
    $('#bulkIn').innerHTML = (inp.type === 'image' || inp.type === 'images') ? `<label class="f">Images <small>une exécution par image</small></label><div class="up" data-up="__bulk" data-multi="1">📷 Choisir plusieurs images<div class="pv" id="pv___bulk"></div><input type="file" accept="image/*" multiple hidden data-file="__bulk"></div>` : `<label class="f">Éléments <small>une ligne = une exécution</small></label><textarea id="bulkLines" style="min-height:160px" placeholder="Un élément par ligne…"></textarea>`;
    $('#bulkFixed').innerHTML = a.spec.inputs.filter(i => i.id !== id).map(i => inputHtml(i)).join('') || '<p class="muted small">Aucun.</p>'; bindInputs($('#tabBody'));
    $$('[data-up="__bulk"]').forEach(z => { const f = $('input', z); z.onclick = e => { if (e.target !== f) f.click(); }; f.onchange = async () => { S.files.__bulk = await Promise.all([...f.files].slice(0, 100).map(resizeFile)); paintPv('__bulk', true); }; });
  };
  $('#bulkVar').onchange = draw; draw();
}
async function bulkStart() {
  const a = S.app, id = $('#bulkVar').value, inp = a.spec.inputs.find(i => i.id === id), isImg_ = inp.type === 'image' || inp.type === 'images';
  const fixed = collect($('#bulkFixed')), fixedFiles = {...S.files}; delete fixedFiles.__bulk;
  const items = isImg_ ? (S.files.__bulk || []) : $('#bulkLines').value.split('\n').map(x => x.trim()).filter(Boolean);
  if (!items.length) return toast('Ajoutez au moins un élément.', true); if (items.length > 300) return toast('300 éléments maximum par lot.', true);
  const W = Math.max(1, Math.min(20, +$('#bulkW').value || 4)); const B = S.bulk = {cancel: false, results: [], labels: items.map((x, k) => isImg_ ? 'Image ' + (k + 1) : x.slice(0, 60))}; let next = 0, done = 0, fail = 0;
  $('#bulkBtn').disabled = true; $('#bulkStop').hidden = false;
  const paint = () => { $('#bulkOut').innerHTML = `<div class="card"><div class="row"><h3 class="sp">Progression : ${done} / ${items.length}${fail ? ` · ${fail} erreur(s)` : ''}</h3>${done === items.length || B.cancel ? `<button class="sm" data-act="bulkCsv">⬇ CSV</button><button class="sm" data-act="bulkJson">⬇ JSON</button>` : ''}</div><div class="bar"><i style="width:${Math.round(done / items.length * 100)}%"></i></div>${items.map((_, k) => { const r = B.results[k]; return `<div class="res-item"><span>${r ? (r.error ? '❌' : '✅') : (B.running?.has(k) ? '<span class="spin"></span>' : '⏳')}</span><span class="sp small">${esc(B.labels[k])}${r?.error ? `<br><span class="tiny" style="color:var(--err)">${esc(r.error)}</span>` : ''}</span>${r && !r.error ? `<button class="sm" data-act="bulkView" data-k="${k}">Voir</button>` : ''}</div>`; }).join('')}</div>`; };
  B.running = new Set(); paint();
  const one = async k => {
    const inputs = {...fixed}, files = {...fixedFiles}; if (isImg_) files[id] = inp.type === 'images' ? [items[k]] : items[k]; else inputs[id] = items[k];
    const r = await api('run_start', {app_id: a.id, inputs, files, bulk: true}); const hooks = {ask: async (i, qs) => qs.map(() => ''), ok() {}, more() {}, start() {}};
    let tries = 0; while (true) { try { await execRun(r.run_id, r.steps, hooks, hooks.from || 0); break; } catch (e) { if (++tries > 1) throw e; await sleep(2500); } }
    const out = await api('run_get', {run_id: r.run_id}); return {outputs: out.outputs, run: r.run_id};
  };
  const worker = async () => { while (!B.cancel && next < items.length) { const k = next++; B.running.add(k); paint(); try { B.results[k] = await one(k); } catch (e) { B.results[k] = {error: e.message}; fail++; } B.running.delete(k); done++; paint(); } };
  await Promise.all(Array.from({length: Math.min(W, items.length)}, worker));
  $('#bulkBtn').disabled = false; $('#bulkStop').hidden = true; for (let k = 0; k < items.length; k++) B.results[k] ||= {error: 'Non traité (arrêté)'}; paint(); toast(`Lot terminé : ${items.length - fail} réussie(s)${fail ? `, ${fail} en erreur` : ''}`, !!fail);
}

function tabHow() {
  const a = S.app, B = S.boot.blocks;
  $('#tabBody').innerHTML = `<div class="note" style="margin-bottom:14px">Voici comment l’application travaille, étape par étape. Chaque étape utilise un « bloc » (fonction préprogrammée) et un prompt écrit par l’IA pour votre besoin.</div>
  ${a.spec.steps.map((s, i) => `<div class="step-card"><div class="row"><span class="n">${i + 1}</span><b>${ICON[s.type] || ''} ${esc(s.label)}</b>${s.each ? '<span class="badge blue">lot parallèle sur ' + esc(s.each) + '</span>' : ''}${s.when ? '<span class="badge">si ' + esc(s.when) + '</span>' : ''}<span class="sp"></span><span class="badge ${B[s.type]?.native ? 'native' : 'emu'}">${esc(B[s.type]?.cap || s.type)}</span></div>
  <p class="small muted" style="margin:8px 0 0">${esc(s.why || B[s.type]?.desc || '')}</p><details><summary>Voir les instructions de l’étape</summary><div class="box" style="margin-top:8px">${esc(s.prompt || s.idea || s.instruction || s.topic || s.goal || s.template || s.input || s.source || '')}</div></details></div>`).join('')}
  <details class="card"><summary style="margin:0">⚙️ Mode avancé : modifier la spécification (JSON)</summary><textarea id="specJson" style="min-height:340px;font-family:ui-monospace,Consolas,monospace;font-size:12.5px;margin-top:10px">${esc(JSON.stringify(a.spec, null, 2))}</textarea><div id="specErr" style="margin-top:8px"></div><div class="row" style="margin-top:10px"><button class="primary sm" data-act="saveSpec">Valider et enregistrer</button></div></details>`;
}
function tabImprove() {
  const a = S.app;
  $('#tabBody').innerHTML = `<div class="cols"><div class="card"><h3>Dites ce que vous voulez changer</h3><p class="muted small">En français. L’IA analyse, vous pose des questions si besoin, modifie l’app, la valide, et crée une nouvelle version (l’ancienne reste restaurable).</p>
  <textarea id="evoText" placeholder="Ex. : ajoute une étape qui propose 3 titres ; pose-moi des questions sur le public ; traite aussi une liste de textes en lot…" style="min-height:140px"></textarea>
  <div class="row" style="margin-top:12px"><button class="primary" data-act="evolveInstr">🔁 Faire évoluer l’application</button></div></div>
  <div class="card"><h3>🧠 Ce que l’app a appris de vous</h3>${a.memory ? `<div class="box">${esc(a.memory)}</div>` : '<p class="muted small">Rien pour l’instant. Après une exécution, notez le résultat (👍/👎 + commentaire) puis « Améliorer l’app avec ce retour » : l’IA retient vos préférences et les applique à chaque exécution.</p>'}</div></div>`;
}
async function tabVersions() {
  $('#tabBody').innerHTML = '<div class="card"><span class="spin"></span></div>';
  const r = await api('versions', {id: S.app.id});
  $('#tabBody').innerHTML = `<div class="card"><h3>Historique</h3>${r.versions.map(v => `<div class="row" style="padding:8px 0;border-bottom:1px solid #1a2547"><span class="badge">v${v.version}</span><span class="sp small">${esc(v.note)}<br><span class="tiny muted">${esc(v.created_at.replace('T', ' ').slice(0, 16))}</span></span>${v.version === S.app.version ? '<span class="badge native">actuelle</span>' : `<button class="sm" data-act="restore" data-v="${v.version}">Restaurer</button>`}</div>`).join('')}</div>`;
}
route();
</script>
</body>
</html>
