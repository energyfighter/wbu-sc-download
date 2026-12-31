<?php
/**
 * WBU Scorecard – Web-Version: kleiner Server für All-Inkl (PHP, ohne Datenbank).
 * Speichert jede Veranstaltung als JSON-Datei im Ordner "daten" (von außen gesperrt).
 *
 * Aktionen (POST, JSON):
 *   events      – heutige/aktuelle Veranstaltungen für die Punktrichter-Auswahl
 *   create      – Supervisor legt Veranstaltung an  -> id + Schlüssel
 *   push        – Scorecard oder Chat-Nachricht senden (Punktrichter; Supervisor-Chat mit Schlüssel)
 *   sup_pull    – Supervisor holt alle Scorecards + Nachrichten
 *   judge_pull  – Punktrichter holt seine Nachrichten
 *
 * Turnier-Anmeldung (WBU Sports + Seite /anmeldung/):
 *   t_publish   – Turnier veröffentlichen/ändern (neu: WBU-Passwort; ändern: Turnier-Schlüssel)
 *   t_list      – öffentlich: offene Turniere
 *   t_get       – öffentlich: ein Turnier
 *   t_register  – öffentlich: Sportler meldet sich an
 *   t_regs      – Veranstalter (Schlüssel): alle Anmeldungen
 *   t_paid      – Veranstalter: „bezahlt“ setzen/entfernen
 *   t_del       – Veranstalter: Anmeldung stornieren
 *
 * Live (WBU Sports ↔ Live-Seite ↔ Scorecard):
 *   l_create    – Live schalten (WBU-Passwort) -> lid + Schlüssel
 *   l_push      – WBU Sports schickt den aktuellen Stand (Kampfliste)
 *   l_pull      – WBU Sports holt die Ergebnisse vom Supervisor
 *   l_get       – öffentlich: Stand für Live-Seite / Fernseher
 *   l_list      – öffentlich: laufende Live-Veranstaltungen
 */
date_default_timezone_set('Europe/Berlin');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
// WBU Sports darf auch als Datei vom Laptop aus zugreifen
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') exit;

// WBU-Supervisor-Passwort: steht als Prüfsumme in config.php (nur auf dem Server, nicht öffentlich)
$CFG = @include __DIR__ . '/config.php';
// Veranstalter-Passwort (Windows-Programm / Tablet-App: Veranstaltung erstellen und hochladen) – nur als bcrypt-Prüfsumme; config.php kann es ersetzen
define('ORG_PASS_HASH', is_array($CFG) && !empty($CFG['org_pass_hash']) ? $CFG['org_pass_hash'] : '$2y$12$mu3hUCOpiBNobm4ewm0nBOyEACcTuLKhmO5KkkRJ/gBfiBIuPcukC');
function orgPassOk($p) { $p = (string)$p; return $p !== '' && (hash_equals(SUP_PASS_SHA256, hash('sha256', $p)) || password_verify($p, ORG_PASS_HASH)); }
define('SUP_PASS_SHA256', is_array($CFG) && !empty($CFG['sup_pass_sha256']) ? $CFG['sup_pass_sha256'] : str_repeat('x', 64));

$DIR = __DIR__ . '/daten';
if (!is_dir($DIR)) {
    @mkdir($DIR, 0755, true);
}
if (!file_exists("$DIR/.htaccess")) {
    @file_put_contents("$DIR/.htaccess", "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
}

function out($a) { echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
function fail($m, $c = 400) { http_response_code($c); out(['ok' => false, 'error' => $m]); }
function txt($s, $max = 200) { return mb_substr(trim((string)$s), 0, $max); }

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];
$a = $_GET['a'] ?? ($in['a'] ?? '');

// WBU Bundesliga: Kampf-Markierung (N/S/KN/KS) und Bundesland je Ecke
function ligaSet(&$x, $f) { $l = (string)($f['liga'] ?? '');
    if (in_array($l, ['N', 'S', 'KN', 'KS'], true)) { $x['liga'] = $l; $x['rbu'] = txt($f['rbu'] ?? '', 60); $x['bbu'] = txt($f['bbu'] ?? '', 60); } }
function evfile($id) {
    global $DIR;
    if (!is_string($id) || !preg_match('/^[a-f0-9]{16}$/', $id)) fail('Veranstaltung unbekannt', 404);
    return "$DIR/ev_$id.json";
}

/** Veranstaltung gesperrt lesen (und optional ändern + speichern). */
function withEvent($id, $fn, $write = false) {
    $f = evfile($id);
    if (!file_exists($f)) fail('Veranstaltung nicht gefunden', 404);
    $h = fopen($f, 'c+');
    if (!$h) fail('Speicherfehler', 500);
    flock($h, $write ? LOCK_EX : LOCK_SH);
    $ev = json_decode(stream_get_contents($h), true);
    if (!is_array($ev)) { flock($h, LOCK_UN); fclose($h); fail('Datei beschädigt', 500); }
    $res = $fn($ev);
    if ($write) {
        ftruncate($h, 0);
        rewind($h);
        fwrite($h, json_encode($ev, JSON_UNESCAPED_UNICODE));
        fflush($h);
    }
    flock($h, LOCK_UN);
    fclose($h);
    return $res;
}

function pinOk($ev, $pin) { return ($ev['pin'] ?? '') === '' || (string)$pin === (string)$ev['pin']; }


// ===================== Turnier-Anmeldung =====================
function tufile($id) {
    global $DIR;
    if (!is_string($id) || !preg_match('/^[a-f0-9]{16}$/', $id)) fail('Turnier unbekannt', 404);
    return "$DIR/tu_$id.json";
}
function withTurnier($id, $fn, $write = false) {
    $f = tufile($id);
    if (!file_exists($f)) fail('Turnier nicht gefunden', 404);
    $h = fopen($f, 'c+');
    if (!$h) fail('Speicherfehler', 500);
    flock($h, $write ? LOCK_EX : LOCK_SH);
    $t = json_decode(stream_get_contents($h), true);
    if (!is_array($t)) { flock($h, LOCK_UN); fclose($h); fail('Datei beschädigt', 500); }
    $res = $fn($t);
    if ($write) { ftruncate($h, 0); rewind($h); fwrite($h, json_encode($t, JSON_UNESCAPED_UNICODE)); fflush($h); }
    flock($h, LOCK_UN); fclose($h);
    return $res;
}
function tKeyOk($t, $key) { return is_string($key) && $key !== '' && hash_equals($t['key'], $key); }
// Öffentliche Angaben (ohne Schlüssel und ohne Anmeldedaten)
function tLid($tid) { global $DIR; if ($tid === '') return '';
    foreach (glob("$DIR/lv_*.json") as $f) { $l = json_decode((string)@file_get_contents($f), true);
        if (is_array($l) && empty($l['test']) && ($l['snap']['tid'] ?? '') === $tid) return $l['id']; }
    return ''; }
function tPublic($t) {
    $cnt = 0; $pers = []; $clubs = [];
    foreach ($t['regs'] as $r) if (regIn($t, $r)) {
        $cnt++; $pers[mb_strtolower($r['vorname'] . '|' . $r['name'] . '|' . $r['geb'])] = 1;
        if (trim($r['verein']) !== '') $clubs[mb_strtolower(trim($r['verein']))] = 1;
    }
    return ['id' => $t['id'], 'name' => $t['name'], 'ort' => $t['ort'], 'date' => $t['date'], 'promoter' => $t['promoter'],
            'schluss' => $t['schluss'], 'fee' => $t['fee'], 'inhaber' => $t['inhaber'], 'iban' => $t['iban'], 'bic' => $t['bic'],
            'info' => $t['info'], 'sports' => $t['sports'], 'open' => $t['open'], 'anz' => $cnt, 'pers' => count($pers), 'clubs' => count($clubs), 'docs' => $t['docs'] ?? new stdClass(),
            'feeMore' => $t['feeMore'] ?? 0, 'attest' => !empty($t['attest']), 'grace' => $t['grace'] ?? 3, 'rings' => $t['rings'] ?? 1, 'locked' => !empty($t['listpw'])];
}
function tMeta(&$t, $m) {
    $t['name'] = txt($m['name'] ?? ''); $t['ort'] = txt($m['ort'] ?? ''); $t['promoter'] = txt($m['promoter'] ?? '');
    $t['date'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $m['date'] ?? '') ? $m['date'] : '';
    $t['schluss'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $m['schluss'] ?? '') ? $m['schluss'] : '';
    $t['fee'] = max(0, min(9999, round((float)str_replace(',', '.', (string)($m['fee'] ?? 0)), 2)));
    $t['feeMore'] = max(0, min(9999, round((float)str_replace(',', '.', (string)($m['feeMore'] ?? 0)), 2)));
    $t['attest'] = !empty($m['attest']);
    $t['rings'] = (int)($m['rings'] ?? 1) === 2 ? 2 : 1;
    $t['grace'] = max(1, min(14, (int)($m['grace'] ?? 3)));
    // Fristen offener Anmeldungen an Anmeldeschluss/Nachfrist anpassen (außer schon gemahnte)
    foreach (($t['orders'] ?? []) as $k => $o) if (empty($o['reminded']) && empty($o['paid'])) $t['orders'][$k]['due'] = dueTs($t, $o['created']);
    if (array_key_exists('listpw', $m)) $t['listpw'] = trim((string)$m['listpw']) === '' ? '' : hash('sha256', trim((string)$m['listpw']));
    $t['inhaber'] = txt($m['inhaber'] ?? ''); $t['iban'] = txt(strtoupper(preg_replace('/\s+/', '', (string)($m['iban'] ?? ''))), 40);
    $t['bic'] = txt($m['bic'] ?? '', 20); $t['info'] = txt($m['info'] ?? '', 1500);
    $sp = array_values(array_intersect(['SP', 'K1', 'MB', 'SB'], (array)($m['sports'] ?? [])));
    $t['sports'] = $sp ?: ['SP', 'K1', 'MB', 'SB'];
    $t['open'] = !empty($m['open']);
}
function tOffen($t) {
    if (empty($t['open'])) return false;
    $bis = $t['schluss'] ?: $t['date'];
    return !$bis || date('Y-m-d') <= $bis;
}


// ===================== Kämpfer-Datenbank (geschlossen: nur Veranstalter, Supervisor, WBU) =====================
function kFile() { global $DIR; return "$DIR/kaempfer.json"; }
function kNorm($s) { return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string)$s))); }
function withKaempfer($fn) {
    $neu = !file_exists(kFile());
    $h = fopen(kFile(), 'c+'); if (!$h) fail('Speicherfehler', 500);
    flock($h, LOCK_EX);
    $k = json_decode(stream_get_contents($h), true); if (!is_array($k)) $k = [];
    if ($neu && !$k) kBackfill($k);
    $res = $fn($k);
    ftruncate($h, 0); rewind($h); fwrite($h, json_encode($k, JSON_UNESCAPED_UNICODE)); fflush($h);
    flock($h, LOCK_UN); fclose($h);
    return $res;
}
/** Einen Kämpfer eintragen oder ergänzen. Der Name ist eindeutig (mit Geburtsdatum, wenn bekannt). */
function kPut(&$k, $x, $src) {
    $vn = txt($x['vn'] ?? '', 60); $nn = txt($x['nn'] ?? '', 60); $full = txt($x['name'] ?? '', 120);
    if ($full === '') $full = trim("$vn $nn");
    if (mb_strlen($full) < 3 || !preg_match('/\p{L}/u', $full)) return;
    $geb = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($x['geb'] ?? '')) ? $x['geb'] : '';
    $n = kNorm($full); $key = null;
    foreach ($k as $id => $o) if (kNorm($o['name']) === $n && ($geb === '' || ($o['geb'] ?? '') === '' || $o['geb'] === $geb)) { $key = $id; break; }
    if ($key === null) { $key = substr(hash('sha256', $n . '|' . $geb . '|' . microtime()), 0, 12); $k[$key] = ['name' => $full, 'vn' => $vn, 'nn' => $nn, 'geb' => $geb, 'first' => time(), 'n' => 0, 'src' => []]; }
    $o = &$k[$key];
    foreach (['vn' => 60, 'nn' => 60, 'sex' => 2, 'gym' => 100, 'land' => 60, 'kg' => 8, 'sp' => 4, 'klasse' => 80, 'trainer' => 100] as $f => $max) {
        $v = txt($x[$f] ?? '', $max); if ($v !== '' && $v !== '–') $o[$f] = $v;
    }
    $kg = txt($x['kg'] ?? '', 8); if ($kg !== '' && is_numeric(str_replace(',', '.', $kg))) { $h = $o['kgh'] ?? []; $last = end($h);
        if (!$last || $last['kg'] !== $kg || $last['d'] !== date('Y-m-d')) $h[] = ['d' => date('Y-m-d'), 'kg' => $kg, 'src' => $src]; $o['kgh'] = array_slice($h, -40); }
    if ($geb !== '') $o['geb'] = $geb;
    if (!in_array($src, $o['src'], true)) { $o['src'] = array_slice(array_merge($o['src'], [$src]), -30); $o['n'] = count($o['src']); }
    $o['at'] = time();
}
function kFromReg($r) {
    return ['vn' => $r['vorname'] ?? '', 'nn' => $r['name'] ?? '', 'name' => trim(($r['vorname'] ?? '') . ' ' . ($r['name'] ?? '')), 'geb' => $r['geb'] ?? '', 'sex' => in_array($r['sex'] ?? '', ['m', 'w'], true) ? $r['sex'] : '',
            'gym' => $r['verein'] ?? '', 'land' => $r['land'] ?? '', 'kg' => $r['kg'] ?? '', 'sp' => $r['sp'] ?? '', 'klasse' => $r['klasse'] ?? '', 'trainer' => $r['trainer'] ?? ''];
}
/** Beim ersten Mal: alle bisherigen Turnier-Anmeldungen und Galas übernehmen */
function kBackfill(&$k) {
    global $DIR;
    foreach (glob("$DIR/tu_*.json") as $f) { $t = json_decode((string)@file_get_contents($f), true); if (!is_array($t)) continue;
        foreach (($t['regs'] ?? []) as $r) if (empty($r['storno'])) kPut($k, kFromReg($r), 't:' . $t['id']); }
    foreach (glob("$DIR/lv_*.json") as $f) { $l = json_decode((string)@file_get_contents($f), true); if (!is_array($l) || empty($l['snap']) || !empty($l['test']) || ($l['snap']['type'] ?? '') !== 'gala') continue;
        foreach (($l['snap']['rows'] ?? []) as $row) { $x = $row['f'] ?? null; if (!is_array($x)) continue;
            foreach (['r', 'b'] as $s) kPut($k, ['name' => $x[$s === 'r' ? 'red' : 'blue'] ?? '', 'land' => $x[$s . 'l'] ?? '', 'geb' => $x[$s . 'g'] ?? '', 'kg' => $x[$s . 'w'] ?? '', 'gym' => $x[$s . 'v'] ?? '', 'klasse' => $x['cls'] ?? ''], 'l:' . $l['id']); } }
}
/** Wer darf die Datenbank sehen? Veranstalter- und Supervisor-Konten sowie das WBU-Passwort (Superadmin) */
function kAllowed($in) {
    if (hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')))) return true;
    $me = clubByToken($in['tok'] ?? '');
    return $me && in_array($me['rolle'], ['veranstalter', 'sup'], true);
}

// ===================== Kampfbilanz, Titel, K.O.-Sperre (nur in WBU Sports, nicht öffentlich) =====================
const K_ARTEN = ['Profi', 'Semi-Pro', 'Master', 'K1', 'Bare Knuckle', 'Hybrid'];
const K_SPERRE = ['KO' => 90, 'TKO' => 30];   // Tage; RTD (Aufgabe) = keine Sperre
function kArt($txt, $default) {
    $t = mb_strtolower((string)$txt);
    if (preg_match('/bare|knuckle/', $t)) return 'Bare Knuckle';
    if (strpos($t, 'hybrid') !== false) return 'Hybrid';
    if (preg_match('/k1|k-1|kick/', $t)) return 'K1';
    if (strpos($t, 'master') !== false) return 'Master';
    if (strpos($t, 'semi') !== false) return 'Semi-Pro';
    if (strpos($t, 'profi') !== false || strpos($t, 'pro') === 0) return 'Profi';
    return $default;
}
function kTs($d) { $d = (string)$d; if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $d, $m)) $d = "$m[3]-$m[2]-$m[1]"; return strtotime(substr($d, 0, 10)) ?: 0; }
define('TTS_VOICES', ['Fenrir','Algenib','Orus','Alnilam','Charon','Iapetus','Umbriel','Puck','Enceladus','Rasalgethi','Sadaltager','Schedar','Achird','Algieba','Zubenelgenubi']);
function ttsCfg() { global $DIR; $c = json_decode((string)@file_get_contents("$DIR/tts_cfg.json"), true); return ['voice' => (is_array($c) && in_array($c['voice'] ?? '', TTS_VOICES, true)) ? $c['voice'] : 'Fenrir', 'rate' => is_array($c) && isset($c['rate']) ? (float)$c['rate'] : 0.9, 'pitch' => is_array($c) && isset($c['pitch']) ? (float)$c['pitch'] : 1.0, 'nrate' => is_array($c) && isset($c['nrate']) ? (float)$c['nrate'] : 0.75, 'npitch' => is_array($c) && isset($c['npitch']) ? (float)$c['npitch'] : null, 'vowel' => is_array($c) && !empty($c['vowel'])]; }
function ttsKey() { global $DIR, $CFG; $k = is_array($CFG) ? (string)($CFG['gtts_key'] ?? '') : ''; if ($k === '') $k = trim((string)@file_get_contents("$DIR/tts_key.txt")); return $k; }
function kIsSuper($in) { if (hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')))) return true; return isSuper(clubByToken($in['tok'] ?? '')); }
/** Alle Kämpfe aus den Resultaten (auch alte, importierte) je Name: Art, Ergebnis, K.O., Titel */
function kResIndex() {
    global $DIR; static $IX = null; if ($IX !== null) return $IX;
    $IX = ['f' => [], 't' => []]; $seen = []; $lvk = [];
    foreach (glob("$DIR/res_*.json") as $f) {
        $r = json_decode((string)@file_get_contents($f), true); if (!is_array($r) || !empty($r['hidden'])) continue;
        $ts = kTs($r['date'] ?? '') ?: (int)($r['at'] ?? 0); $ev = trim(($r['name'] ?: 'Veranstaltung') . ' · ' . ($r['ort'] ?? ''), ' ·');
        $def = ($r['type'] ?? '') === 'turnier' ? 'Semi-Pro' : 'Profi';
        $lid = (string)($r['lid'] ?? '');
        if ($lid !== '' && !isset($lvk[$lid])) { $lvk[$lid] = []; $l = json_decode((string)@file_get_contents(lvfile($lid)), true);
            foreach ((array)($l['snap']['rows'] ?? []) as $row) $lvk[$lid][kNorm($row['a'] ?? '') . '|' . kNorm($row['b'] ?? '')] = (string)(($row['kind'] ?? '') ?: ($row['kl'] ?? '')); }
        foreach ((array)($r['fights'] ?? []) as $x) {
            $red = trim((string)($x['red'] ?? '')); $blue = trim((string)($x['blue'] ?? '')); $k = (string)($x['k'] ?? '');
            if ($red === '' || $blue === '' || $k === '' || $k === 'NC') continue;
            $key = ($r['grp'] ?? '') . '|' . kNorm($red) . '|' . kNorm($blue); if (isset($seen[$key])) continue; $seen[$key] = 1;
            $art = kArt(($x['art'] ?? '') . ' ' . ($lvk[$lid][kNorm($red) . '|' . kNorm($blue)] ?? '') . ' ' . ($x['title'] ?? ''), $def);
            $draw = in_array($k, ['UDRAW', 'SDRAW', 'MDRAW', 'TDRAW'], true); $w = (string)($x['w'] ?? '');
            if (!$draw && !in_array($w, ['R', 'B'], true)) continue;
            foreach (['R' => [$red, $blue], 'B' => [$blue, $red]] as $side => [$me, $geg]) {
                $res = $draw ? 'D' : ($w === $side ? 'W' : 'L');
                $IX['f'][kNorm($me)][] = ['name' => $me, 'ts' => $ts, 'date' => date('Y-m-d', $ts), 'ev' => $ev, 'geg' => $geg, 'art' => $art, 'res' => $res, 'k' => $k, 'ko' => in_array($k, ['KO', 'TKO'], true), 'r' => (int)($x['r'] ?? 0), 'title' => (string)($x['title'] ?? ''), 'id' => $key];
                if ($res === 'W' && preg_match('/meister|champion|titel|title|wm\b|em\b|dm\b|world|europ|international|cup|gürtel|belt/i', (string)($x['title'] ?? '')))
                    $IX['t'][kNorm($me)][] = ['t' => trim($x['title']) . ' (' . $art . ')', 'j' => date('Y', $ts), 'ext' => 0, 'auto' => 1, 'ev' => $ev];
            }
        }
        foreach ((array)($r['places'] ?? []) as $p) if (!empty($p['first']['n']))   // Turnier: 1. Platz = Titel
            $IX['t'][kNorm($p['first']['n'])][] = ['t' => 'Sieger ' . ($p['kl'] ?? '') . ' – ' . ($r['name'] ?? ''), 'j' => date('Y', $ts), 'ext' => 0, 'auto' => 1, 'ev' => $ev];
    }
    return $IX;
}
function kLeer() { return ['w' => 0, 'wko' => 0, 'l' => 0, 'lko' => 0, 'd' => 0]; }
/** Bilanz, Sperre und Titel eines Kämpfers */
function kProfil($id, $x) {
    $IX = kResIndex(); $n = kNorm($x['name'] ?? ''); $fs = $IX['f'][$n] ?? [];
    usort($fs, function ($a, $b) { return $b['ts'] - $a['ts']; });
    $rec = [];
    foreach ($fs as $f) { $a = $f['art']; $rec[$a] = $rec[$a] ?? ['auto' => kLeer(), 'ext' => kLeer()];
        if ($f['res'] === 'W') { $rec[$a]['auto']['w']++; if ($f['ko']) $rec[$a]['auto']['wko']++; }
        elseif ($f['res'] === 'L') { $rec[$a]['auto']['l']++; if ($f['ko']) $rec[$a]['auto']['lko']++; }
        else $rec[$a]['auto']['d']++; }
    foreach ((array)($x['rec'] ?? []) as $a => $v) { $rec[$a] = $rec[$a] ?? ['auto' => kLeer(), 'ext' => kLeer()]; $rec[$a]['ext'] = array_merge(kLeer(), array_map('intval', (array)$v)); }
    foreach ($rec as $a => &$v) { $v['sum'] = kLeer(); foreach ($v['sum'] as $f => $_) $v['sum'][$f] = $v['auto'][$f] + $v['ext'][$f]; } unset($v);
    // Sperre: Niederlage durch K.O. 90 Tage, T.K.O. 30 Tage – Aufgabe (RTD) ohne Sperre
    $sp = null; $frei = (int)($x['frei'] ?? 0);
    foreach ($fs as $f) if ($f['res'] === 'L' && isset(K_SPERRE[$f['k']]) && $f['ts'] > $frei) {
        $bis = $f['ts'] + K_SPERRE[$f['k']] * 86400;
        if ($bis > time() && (!$sp || $bis > $sp['bis'])) $sp = ['bis' => $bis, 'grund' => ($f['k'] === 'KO' ? 'K.O.' : 'T.K.O.') . '-Niederlage am ' . date('d.m.Y', $f['ts']) . ' (' . $f['ev'] . ')'];
    }
    foreach ((array)($x['sperren'] ?? []) as $m) { $bis = kTs($m['bis'] ?? '') + 86399;
        if ($bis > time() && ($m['at'] ?? 0) > $frei && (!$sp || $bis > $sp['bis'])) $sp = ['bis' => $bis, 'grund' => $m['grund'] ?? 'von der WBU eingetragen']; }
    if ($sp) $sp['bisText'] = date('d.m.Y', $sp['bis']);
    $titel = array_merge($IX['t'][$n] ?? [], array_values((array)($x['titel'] ?? [])));
    return ['rec' => $rec, 'kampf' => $fs, 'sperre' => $sp, 'titel' => $titel];
}
/** Kämpfer aus allen Resultaten (auch alten) in die Datenbank übernehmen – einmal je Veranstaltung */
function kAusResultaten(&$k) {
    $da = []; foreach ($k as $o) $da[kNorm($o['name'])] = 1;
    foreach (kResIndex()['f'] as $n => $fs) if (!isset($da[$n])) { kPut($k, ['name' => $fs[0]['name']], 'resultate'); $da[$n] = 1; }
}
/** Trainer-Konto: darf nur Kämpfer aus dem eigenen Gym sehen und deren Bilanz ergänzen */
function kTrainerGym($in) { $me = clubByToken($in['tok'] ?? ''); return $me && $me['rolle'] === 'trainer' ? kNorm($me['club'] ?? '') : ''; }
/** Info an die WBU: eine Veranstaltung wurde zum ersten Mal hochgeladen (einmal pro Veranstaltung) */
function neueVeranstaltungMail($eid, $art, $name, $date, $ort, $anzahl, $link, $tok) {
    global $DIR;
    $eid = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$eid);
    $f = "$DIR/gemeldet.json";
    $h = fopen($f, 'c+'); if (!$h) return;
    flock($h, LOCK_EX);
    $g = json_decode(stream_get_contents($h), true); if (!is_array($g)) $g = [];
    $schon = $eid !== '' && isset($g[$eid]);
    if (!$schon && $eid !== '') { $g[$eid] = time(); ftruncate($h, 0); rewind($h); fwrite($h, json_encode($g)); fflush($h); }
    flock($h, LOCK_UN); fclose($h);
    if ($schon) return;
    $me = clubByToken($tok);
    $wer = $me ? ($me['trainer'] . ($me['club'] && $me['club'] !== '–' ? " ({$me['club']})" : '') . " – {$me['email']}") : 'ohne Konto (Tablet / Windows-Programm)';
    $d = $date ? date('d.m.Y', strtotime($date)) : '–';
    $body = "Eine neue Veranstaltung wurde in WBU Sports hochgeladen.\n\nArt: $art\nName: $name\nDatum: $d\nOrt: " . ($ort ?: '–') . "\n$anzahl\nVeranstalter: $wer\n\n" . ($link ? "Live-Seite: $link\n\n" : '') . "World Boxing Union";
    $host = preg_replace('/^www\./', '', preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? '')) ?: 'wbu-boxing.com';
    $hdr = "From: WBU Sports <noreply@$host>\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    @mail('info@wbu-boxing.com', '=?UTF-8?B?' . base64_encode("Neue Veranstaltung: $name ($d)") . '?=', $body, $hdr);
}


// ===================== Live =====================
// YouTube: läuft der Stream gerade? true / false / null (unbekannt) – liest die öffentliche YouTube-Seite (ohne Schlüssel)
function ytIstLive($u) {
    if (preg_match('~(?:v=|youtu\.be/|/live/|/embed/|/shorts/)([\w-]{11})~', $u, $m)) $url = 'https://www.youtube.com/watch?v=' . $m[1];
    elseif (preg_match('~/channel/(UC[\w-]{22})~', $u, $m)) $url = 'https://www.youtube.com/channel/' . $m[1] . '/live';
    elseif (preg_match('~youtube\.com/(@[\w.-]+)~', $u, $m)) $url = 'https://www.youtube.com/' . $m[1] . '/live';
    else return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER => ['Accept-Language: de-DE,de;q=0.9,en;q=0.8', 'Cookie: SOCS=CAI; CONSENT=YES+cb'],
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36']);
    $h = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if (!is_string($h) || $code !== 200 || strlen($h) < 5000) return null;
    if (strpos($h, '"isLiveNow":true') !== false) return true;
    if (strpos($h, '"isLiveNow":false') !== false) return false;
    if (strpos($h, 'ytInitialPlayerResponse') !== false) return false;   // Seite da, aber kein Livestream (beendet / Kanal sendet nicht)
    return null;
}
function lvfile($id) {
    global $DIR;
    if (!is_string($id) || !preg_match('/^[a-f0-9]{16}$/', $id)) fail('Live-Veranstaltung unbekannt', 404);
    return "$DIR/lv_$id.json";
}
// Live-Stand für die Öffentlichkeit: Geburtsdatum -> Alter am Veranstaltungstag, genaues Gewicht weg
function liveOeffentlich($sn) {
    if (!is_array($sn)) return $sn;
    $tag = strtotime((string)($sn['date'] ?? '')) ?: time();
    $alter = function ($g) use ($tag) { $t = strtotime((string)$g); if (!$t) return '';
        $a = (int)date('Y', $tag) - (int)date('Y', $t); if (date('md', $tag) < date('md', $t)) $a--; return ($a > 0 && $a < 100) ? $a : ''; };
    foreach ((array)($sn['rows'] ?? []) as $i => $r) {
        if (isset($r['f']) && is_array($r['f'])) {
            foreach (['r', 'b'] as $c) { $r['f'][$c . 'a'] = $alter($r['f'][$c . 'g'] ?? ''); unset($r['f'][$c . 'g'], $r['f'][$c . 'w']); }
        }
        foreach (['ai', 'bi'] as $k) if (isset($r[$k])) $r[$k] = trim(preg_replace('/(^| · )[\d.,]+ kg( · |$)/u', '$1$2', (string)$r[$k]), ' ·');
        $sn['rows'][$i] = $r;
    }
    return $sn;
}

function withLive($id, $fn, $write = false) {
    $f = lvfile($id);
    if (!file_exists($f)) fail('Live-Veranstaltung nicht gefunden', 404);
    $h = fopen($f, 'c+'); if (!$h) fail('Speicherfehler', 500);
    flock($h, $write ? LOCK_EX : LOCK_SH);
    $l = json_decode(stream_get_contents($h), true);
    if (!is_array($l)) { flock($h, LOCK_UN); fclose($h); fail('Datei beschädigt', 500); }
    $res = $fn($l);
    if ($write) { ftruncate($h, 0); rewind($h); fwrite($h, json_encode($l, JSON_UNESCAPED_UNICODE)); fflush($h); }
    flock($h, LOCK_UN); fclose($h);
    return $res;
}
const SUPER_ADMINS = ['1229d6a92e8ee18ddc6e38a831aeb6f769c980fd19be0826f5d4f9f310bd13ce'];
function isSuper($acc) { return $acc && (in_array(hash('sha256', strtolower(trim((string)($acc['email'] ?? '')))), SUPER_ADMINS, true) || in_array('super', (array)($acc['rights'] ?? []), true)); }
function isMainSuper($email) { return in_array(hash('sha256', strtolower(trim((string)$email))), SUPER_ADMINS, true); }
// Supervisor hat sich mit dieser Gala verbunden -> ab jetzt erscheint der Live-Monitor auf der Startseite
function supTouch($lid) { if (!$lid || !file_exists(lvfile($lid))) return;
    try { withLive($lid, function (&$l) { $l['sup'] = time(); }, true); } catch (Throwable $e) {} }
function liveRows($lid) {
    $f = @file_get_contents(lvfile($lid));
    $l = json_decode((string)$f, true);
    return is_array($l) ? ($l['snap'] ?? null) : null;
}


// ---- Unterlagen (Ausschreibung, Formulare, unterschriebene Erklärungen) ----
const DOC_KINDS = ['aus' => 'Ausschreibung', 'ablauf' => 'Ablaufplan', 'haft' => 'Teilnahmeerklärung & Haftungsausschluss', 'eltern' => 'Einverständniserklärung der Eltern',
                   'attest' => 'Sportärztliches Attest / Medical Check', 'plakat' => 'Plakat'];
function docdir() {
    global $DIR; $d = "$DIR/docs";
    if (!is_dir($d)) @mkdir($d, 0755, true);
    return $d;
}
/** Base64-Datei prüfen (PDF, JPG, PNG, Word) – gibt [Daten, Endung] zurück */
function decodeFile($b64, $max = 12000000) {
    $data = base64_decode(preg_replace('/^data:[^,]*,/', '', (string)$b64), true);
    if ($data === false || $data === '') fail('Datei fehlerhaft');
    if (strlen($data) > $max) fail('Datei zu groß (höchstens ' . round($max / 1000000) . ' MB)');
    if (strncmp($data, '%PDF', 4) === 0) return [$data, 'pdf'];
    if (strncmp($data, "\xFF\xD8", 2) === 0) return [$data, 'jpg'];
    if (strncmp($data, "\x89PNG", 4) === 0) return [$data, 'png'];
    if (strncmp($data, "PK", 2) === 0) return [$data, 'docx'];
    fail('Nur PDF, Foto (JPG/PNG) oder Word-Datei erlaubt');
}
function sendFile($path, $ext, $name) {
    if (!file_exists($path)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Datei nicht gefunden'); }
    $types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png',
              'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    header('Content-Disposition: ' . ($ext === 'docx' ? 'attachment' : 'inline') . '; filename="' . preg_replace('/[^\w.\- äöüÄÖÜß]/u', '_', $name) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path); exit;
}
/** Welche Unterlagen muss dieser Sportler hochladen? */
function needDocs($t, $reg) {
    $need = [];
    $docs = (array)($t['docs'] ?? []);
    if (!empty($docs['haft'])) $need[] = 'haft';
    // Shadow Boxing Battle ist kontaktlos: keine Einverständniserklärung und kein Attest nötig
    if (!empty($t['attest']) && $reg['sp'] !== 'SB') $need[] = 'attest';
    if (!empty($docs['eltern']) && $reg['sp'] !== 'SB' && $reg['geb'] && $t['date']) {
        $g = new DateTime($reg['geb']); $d = new DateTime($t['date']);
        if ($g->diff($d)->y < 18) $need[] = 'eltern';
    }
    return $need;
}


// ---- Club-/Trainer-Konten (für alle Turniere): selbst gewähltes Passwort ----
function clubsFile() { global $DIR; return "$DIR/clubs.json"; }
function withClubs($fn, $write = false) {
    $h = fopen(clubsFile(), 'c+'); if (!$h) fail('Speicherfehler', 500);
    flock($h, $write ? LOCK_EX : LOCK_SH);
    $c = json_decode(stream_get_contents($h), true); if (!is_array($c)) $c = [];
    $res = $fn($c);
    if ($write) { ftruncate($h, 0); rewind($h); fwrite($h, json_encode($c, JSON_UNESCAPED_UNICODE)); fflush($h); }
    flock($h, LOCK_UN); fclose($h);
    return $res;
}
function clubPublic($email, $a) { return ['email' => $email, 'club' => $a['club'], 'trainer' => $a['trainer'], 'tel' => $a['tel'], 'rolle' => $a['rolle'] ?? 'club', 'rights' => array_values((array)($a['rights'] ?? [])), 'rech' => $a['rech'] ?? null]; }
/** Nur mit Login (Turniere, Teilnehmer, Unterlagen) – der Live-Monitor bleibt frei */
/** Wie viele Konten sind registriert (nach Rolle)? */
function kontenZahl() {
    $c = json_decode((string)@file_get_contents(clubsFile()), true) ?: []; $n = ['gesamt' => count($c)];
    foreach ($c as $a) { $r = $a['rolle'] ?? 'club'; $n[$r] = ($n[$r] ?? 0) + 1; }
    return $n;
}

// ======================= Rechnung (PDF, ohne fremde Bibliotheken) =======================
$RECH_IMG = ['kopf' => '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', 'stempel' => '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'];
$PDFW = ['Helvetica' => [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,761,556,761,222,556,333,1000,556,556,333,1000,667,333,1000,761,611,761,761,222,222,333,333,350,556,1000,333,1000,500,333,944,761,500,667,278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500],
 'Helvetica-Bold' => [278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,761,556,761,278,556,500,1000,556,556,333,1000,667,333,1000,761,611,761,761,278,278,500,500,350,556,1000,333,1000,556,333,944,761,500,667,278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556]];

function pdfTxt($s) { $s = @iconv('UTF-8', 'Windows-1252//TRANSLIT', (string)$s); return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s); }
function pdfW($s, $font, $size) { global $PDFW; $s = @iconv('UTF-8', 'Windows-1252//TRANSLIT', (string)$s); $w = 0;
    for ($i = 0; $i < strlen($s); $i++) { $c = ord($s[$i]); $w += $c >= 32 ? $PDFW[$font][$c - 32] : 556; } return $w * $size / 1000; }
function euroR($v) { $v = round((float)$v, 2); return abs($v - round($v)) < 0.005 ? number_format($v, 0, ',', '.') . ',-€' : number_format($v, 2, ',', '.') . ' €'; }
/** Rechnung im Stil der WBU-Musterrechnung (Kopfbild, Stempel mit Unterschrift, § 19 UStG) */
/** Rechnung in der Sprache der Seite (DE/EN/ES/FR; Russisch auf Englisch, weil die PDF-Grundschrift kein Kyrillisch kennt) */
function invTr($s) {
    static $M = ['en' => ['Ohne Mehrwertsteuer (§ 19 UStG).' => 'No VAT (§ 19 UStG).', 'Bitte überweisen Sie den Betrag auf folgendes Konto:' => 'Please transfer the amount to the following account:', 'Verwendungszweck: ' => 'Payment reference: ', 'Rechnungsnummer: ' => 'Invoice number: ', 'Rechnung:' => 'Invoice:', 'Rechnung' => 'Invoice', 'Kunde:' => 'Customer:', 'Datum:  ' => 'Date:  ', 'Menge     -' => 'Qty     -', 'Beschreibung' => 'Description', '-  Einzelpreis' => '-  Unit price', '-   Gesamt' => '-   Total', 'Summe:' => 'Total:',
            'Ohne Mehrwertsteuer (§ 19 UStG). Der Rechnungsbetrag ist bereits vollständig bezahlt – vielen Dank!' => 'No VAT (§ 19 UStG). The invoice amount has already been paid in full – thank you!', 'Zahlung erfolgt am ' => 'Payment made on ', ' auf folgendes Konto:' => ' to the following account:', 'Startgeld ' => 'Entry fee ', '(Kat. ' => '(Cat. '],
        'es' => ['Ohne Mehrwertsteuer (§ 19 UStG).' => 'Sin IVA (§ 19 UStG).', 'Bitte überweisen Sie den Betrag auf folgendes Konto:' => 'Transfiera el importe a la siguiente cuenta:', 'Verwendungszweck: ' => 'Concepto: ', 'Rechnungsnummer: ' => 'N.º de factura: ', 'Rechnung:' => 'Factura:', 'Rechnung' => 'Factura', 'Kunde:' => 'Cliente:', 'Datum:  ' => 'Fecha:  ', 'Menge     -' => 'Cant.     -', 'Beschreibung' => 'Descripción', '-  Einzelpreis' => '-  Precio unit.', '-   Gesamt' => '-   Total', 'Summe:' => 'Total:',
            'Ohne Mehrwertsteuer (§ 19 UStG). Der Rechnungsbetrag ist bereits vollständig bezahlt – vielen Dank!' => 'Sin IVA (§ 19 UStG). El importe ya está pagado en su totalidad – ¡gracias!', 'Zahlung erfolgt am ' => 'Pago realizado el ', ' auf folgendes Konto:' => ' a la siguiente cuenta:', 'Startgeld ' => 'Cuota ', '(Kat. ' => '(Cat. '],
        'fr' => ['Ohne Mehrwertsteuer (§ 19 UStG).' => 'Sans TVA (§ 19 UStG).', 'Bitte überweisen Sie den Betrag auf folgendes Konto:' => 'Veuillez virer le montant sur le compte suivant :', 'Verwendungszweck: ' => 'Référence : ', 'Rechnungsnummer: ' => 'N° de facture : ', 'Rechnung:' => 'Facture :', 'Rechnung' => 'Facture', 'Kunde:' => 'Client :', 'Datum:  ' => 'Date :  ', 'Menge     -' => 'Qté     -', 'Beschreibung' => 'Description', '-  Einzelpreis' => '-  Prix unit.', '-   Gesamt' => '-   Total', 'Summe:' => 'Total :',
            'Ohne Mehrwertsteuer (§ 19 UStG). Der Rechnungsbetrag ist bereits vollständig bezahlt – vielen Dank!' => 'Sans TVA (§ 19 UStG). Le montant de la facture est déjà entièrement payé – merci !', 'Zahlung erfolgt am ' => 'Paiement effectué le ', ' auf folgendes Konto:' => ' sur le compte suivant :', 'Startgeld ' => 'Frais d\'inscription ', '(Kat. ' => '(Cat. ']];
    $l = $GLOBALS['INV_LANG'] ?? 'de'; if ($l === 'ru') $l = 'en';
    if (!isset($M[$l])) return $s;
    return strtr((string)$s, $M[$l]);
}
function invoicePdf($t, $o, $inv) {
    global $RECH_IMG;
    $PW = 595.28; $PH = 841.89; $L = 71; $R = 479;
    $pages = []; $c = '';
    $txt = function ($x, $y, $s, $font = 'Helvetica', $size = 11, $rgb = '0 0 0') use (&$c) {
        $f = $font === 'Helvetica-Bold' ? 'F2' : 'F1';
        $c .= "BT $rgb rg /$f $size Tf " . round($x, 2) . ' ' . round($y, 2) . ' Td (' . pdfTxt(invTr($s)) . ") Tj ET\n"; };
    $rtxt = function ($x, $y, $s, $font = 'Helvetica', $size = 11) use ($txt) { $txt($x - pdfW(invTr($s), $font, $size), $y, $s, $font, $size); };
    $line = function ($x1, $y1, $x2, $y2, $w = 0.6, $rgb = '0 0 0') use (&$c) { $c .= "$rgb RG $w w $x1 $y1 m $x2 $y2 l S\n"; };
    $newPage = function () use (&$c, &$pages) { if ($c !== '') $pages[] = $c; $c = ''; };
    // Kopf
    $y = $PH - 70;
    $c .= "q 408 0 0 138.4 $L " . ($y - 138.4) . " cm /Im1 Do Q\n"; $y -= 138.4 + 15;
    $a = 'World Boxing Union V. , Beckmannstrasse 9 , 31863 Coppenbrügge , '; $txt($L, $y, $a);
    $ux = $L + pdfW($a, 'Helvetica', 11); $txt($ux, $y, 'www.wbu-boxing.com', 'Helvetica', 11, '0 0 1'); $line($ux, $y - 1.5, $ux + pdfW('www.wbu-boxing.com', 'Helvetica', 11), $y - 1.5, 0.5, '0 0 1');
    $y -= 15; $txt($L, $y, 'Rechnung:'); $line($L, $y - 1.5, $L + pdfW(invTr('Rechnung'), 'Helvetica', 11), $y - 1.5, 0.5); $rtxt($R + 4, $y, 'Rechnungsnummer: ' . $inv['no']);
    $y -= 15; $txt($L, $y, 'Kunde:'); $rtxt($R + 4, $y, 'Datum:  ' . date('d.m.Y', $inv['date']));
    $y -= 25;
    foreach (array_filter($inv['addr'] ?? [$o['verein'] ?? '', $inv['name'] ?? '', $o['club'] ?? '']) as $k) { $txt($L, $y, $k); $y -= 14; }
    $y -= 22;
    $txt($L, $y, 'Menge     -'); $txt(178, $y, 'Beschreibung'); $txt(348, $y, '-  Einzelpreis'); $txt(436, $y, '-   Gesamt');
    $y -= 24; $sum = 0;
    foreach ($inv['items'] as $it) {
        if ($y < 230) { $newPage(); $y = $PH - 80; }
        $d = $it['text']; $fs = 11; while (pdfW($d, 'Helvetica', $fs) > 215 && $fs > 8) $fs -= 0.5;
        while (pdfW($d, 'Helvetica', $fs) > 215) $d = mb_substr($d, 0, -2) . '…';
        $txt($L, $y, '1'); $txt(126, $y, $d, 'Helvetica', $fs); $rtxt(404, $y, euroR($it['fee'])); $rtxt($R, $y, euroR($it['fee']));
        $sum += (float)$it['fee']; $y -= 24;
    }
    $rtxt($R + 2, $y + 8, '-----------'); $y -= 18;
    $txt(348, $y, 'Summe:'); $rtxt($R, $y, euroR($sum)); $y -= 40;
    if ($y < 285) { $newPage(); $y = $PH - 90; }
    $offen = !empty($inv['open']);
    $txt($L, $y, $offen ? 'Ohne Mehrwertsteuer (§ 19 UStG).' : 'Ohne Mehrwertsteuer (§ 19 UStG). Der Rechnungsbetrag ist bereits vollständig bezahlt – vielen Dank!', 'Helvetica-Bold', 10.5);
    $y -= 12;
    $c .= "q 165 0 0 75 $L " . ($y - 75) . " cm /Im2 Do Q\n"; $y -= 75 + 20;
    $txt($L, $y, $offen ? 'Bitte überweisen Sie den Betrag auf folgendes Konto:' : 'Zahlung erfolgt am ' . date('d.m.Y', strtotime(($t['date'] ?: date('Y-m-d')) . ' 12:00')) . ' auf folgendes Konto:'); $y -= 23;
    $bk = $inv['bank'] ?? null; $own = !$bk || preg_replace('/\s+/', '', strtoupper($bk['iban'] ?? '')) === 'DE18100101780614861707';
    if ($own) {
    $txt($L, $y, 'Torsten Knille'); $y -= 25;
    foreach (['IBAN:  DE18 1001 0178 0614 8617 07', 'BIC: REVODEB2'] as $b) { $c .= "0 0 0 rg " . ($L + 4) . ' ' . ($y + 2.5) . " 3 3 re f\n"; $txt($L + 14, $y, $b, 'Helvetica', 10.5); $y -= 23; }
    $txt($L, $y, 'Revolut Bank UAB, Zweigniederlassung Deutschland', 'Helvetica-Bold', 10.5); $y -= 13;
    $txt($L, $y, 'FORA Linden Palais, Unter den Linden 40, 10117, Berlin, Germany', 'Helvetica-Bold', 10.5);
    } else {
    $txt($L, $y, $bk['inhaber'] ?: '–'); $y -= 25;
    foreach (array_filter(['IBAN:  ' . trim(chunk_split(preg_replace('/\s+/', '', $bk['iban']), 4, ' ')), $bk['bic'] ? 'BIC: ' . $bk['bic'] : '']) as $b) { $c .= "0 0 0 rg " . ($L + 4) . ' ' . ($y + 2.5) . " 3 3 re f\n"; $txt($L + 14, $y, $b, 'Helvetica', 10.5); $y -= 23; }
    }
    if ($offen && !empty($inv['ref'])) { $y -= 26; $txt($L, $y, 'Verwendungszweck: ' . $inv['ref'], 'Helvetica-Bold', 11); }
    $newPage();
    // PDF zusammensetzen
    $img = function ($b64) { $d = base64_decode($b64); $s = getimagesizefromstring($d); return [$d, $s[0], $s[1], ($s['channels'] ?? 3) === 1 ? 'DeviceGray' : 'DeviceRGB']; };
    [$i1, $w1, $h1, $cs1] = $img($RECH_IMG['kopf']); [$i2, $w2, $h2, $cs2] = $img($RECH_IMG['stempel']);
    $obj = [];
    $obj[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $obj[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
    $obj[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
    $obj[5] = "<< /Type /XObject /Subtype /Image /Width $w1 /Height $h1 /ColorSpace /$cs1 /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($i1) . " >>\nstream\n$i1\nendstream";
    $obj[6] = "<< /Type /XObject /Subtype /Image /Width $w2 /Height $h2 /ColorSpace /$cs2 /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($i2) . " >>\nstream\n$i2\nendstream";
    $kids = []; $n = 7;
    foreach ($pages as $pc) {
        $z = gzcompress($pc);
        $obj[$n] = '<< /Length ' . strlen($z) . " /Filter /FlateDecode >>\nstream\n$z\nendstream";
        $obj[$n + 1] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 $PW $PH] /Contents $n 0 R /Resources << /Font << /F1 3 0 R /F2 4 0 R >> /XObject << /Im1 5 0 R /Im2 6 0 R >> >> >>";
        $kids[] = ($n + 1) . ' 0 R'; $n += 2;
    }
    $obj[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
    ksort($obj); $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $off = [];
    foreach ($obj as $i => $o2) { $off[$i] = strlen($out); $out .= "$i 0 obj\n$o2\nendobj\n"; }
    $x = strlen($out); $out .= "xref\n0 " . (count($obj) + 1) . "\n0000000000 65535 f \n";
    foreach ($obj as $i => $o2) $out .= sprintf("%010d 00000 n \n", $off[$i]);
    $out .= "trailer\n<< /Size " . (count($obj) + 1) . " /Root 1 0 R /Info << /Title (Rechnung " . $inv['no'] . ") /Author (World Boxing Union) >> >>\nstartxref\n$x\n%%EOF";
    return $out;
}
/*__UHREN_START__*/
// ======================= Boxograph-Uhren: Bestellungen, Rechnungen, E-Mails =======================
// Verkauf erst öffnen, wenn der Präsident es sagt. Solange false: nur Super-User können Testbestellungen aufgeben.
const UHR_VERKAUF = false;
const UHR_MAX = 100;   // First Edition: Stück je Modell
const UHR_N = [1 => 'One', 2 => 'Two', 3 => 'Three', 4 => 'Four', 5 => 'Five'];
function uhrD() { static $d = null; if ($d === null) $d = json_decode(gzuncompress(base64_decode(UHR_DATEN)), true); return $d; }
function uhrDir() { global $DIR; $d = "$DIR/uhren"; if (!is_dir($d)) @mkdir($d, 0755, true); return $d; }
function withUhren($fn, $write = false) {
    $fh = fopen(uhrDir() . '/bestellungen.json', 'c+'); flock($fh, $write ? LOCK_EX : LOCK_SH);
    $j = json_decode((string)stream_get_contents($fh), true); if (!is_array($j)) $j = ['o' => [], 'nr' => [], 'w' => []];
    $r = $fn($j);
    if ($write) { $s = json_encode($j, JSON_UNESCAPED_UNICODE); if ($s === false) { flock($fh, LOCK_UN); fail('Speichern fehlgeschlagen', 500); } ftruncate($fh, 0); rewind($fh); fwrite($fh, $s); fflush($fh); }
    flock($fh, LOCK_UN); fclose($fh); return $r;
}
function uhrNr(&$j, $art, $test) { $k = ($test ? 'T' : '') . $art . date('y'); $n = $j['nr'][$k] = (int)($j['nr'][$k] ?? 0) + 1;
    return ($test ? 'TEST-' : 'WBU-') . $art . date('y') . '-' . str_pad((string)$n, 3, '0', STR_PAD_LEFT); }
function uhrGeld($v, $l) { $v = round((float)$v, 2); $d = abs($v - round($v)) < 0.005 ? 0 : 2; return $l === 'en' ? '€' . number_format($v, $d, '.', ',') : number_format($v, $d, ',', $l === 'fr' || $l === 'ru' ? ' ' : '.') . ' €'; }
function uhrBremse($was, $max) {   // Schutz vor Missbrauch: höchstens $max Absendungen je Stunde und Anschluss
    $f = uhrDir() . '/bremse.json'; $fh = fopen($f, 'c+'); flock($fh, LOCK_EX); $j = json_decode((string)stream_get_contents($fh), true) ?: []; $t = time();
    $k = $was . substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . date('Ymd')), 0, 16); foreach ($j as $x => $l) { $j[$x] = array_values(array_filter($l, fn($z) => $z > $t - 3600)); if (!$j[$x]) unset($j[$x]); }
    $ok = count($j[$k] ?? []) < $max; if ($ok) $j[$k][] = $t; ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($j)); flock($fh, LOCK_UN); fclose($fh); if (!$ok) fail('Zu viele Versuche', 429); }
function uhrMail($to, $subj, $body, $pdf = null, $fn = '') {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $host = preg_replace('/^www\./', '', preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? '')) ?: 'wbu-boxing.com';
    $bnd = 'wbu' . bin2hex(random_bytes(8));
    $hdr = "From: World Boxing Union <noreply@$host>\r\nReply-To: info@wbu-boxing.com\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$bnd\"";
    $m = "--$bnd\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body)) . "\r\n";
    if ($pdf !== null) $m .= "--$bnd\r\nContent-Type: application/pdf; name=\"$fn\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$fn\"\r\n\r\n" . chunk_split(base64_encode($pdf)) . "\r\n";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subj) . '?=', $m . "--$bnd--", $hdr);
}
/** Rechnung 1 = Anzahlung, 2 = Restzahlung mit Versand */
function uhrRechnung($o, $nr) {
    $D = uhrD(); $l = $o['lang'] === 'ru' ? 'en' : $o['lang']; $GLOBALS['INV_LANG'] = $l; $w = 'WBU Boxograph Round ' . UHR_N[$o['n']];
    $X = ['de' => ['Anzahlung 50 %', 'abzgl. Anzahlung', 'Versand und Verpackung'], 'en' => ['Deposit 50 %', 'less deposit', 'Shipping and packaging'], 'es' => ['Anticipo 50 %', 'menos anticipo', 'Envío y embalaje'], 'fr' => ['Acompte 50 %', 'moins acompte', 'Port et emballage']][$l];
    $it = $nr === 1 ? [['text' => "$w, {$X[0]}", 'fee' => $o['anz']]]
        : [['text' => "$w, " . $D['v'][$l][$o['v']], 'fee' => $o['preis']], ['text' => "{$X[1]} ({$o['r1']})", 'fee' => -$o['anz']], ['text' => "{$X[2]} (DHL" . ($D['land'][$o['land']] > 8 ? ' Express' : '') . ")", 'fee' => $o['vk']]];
    $no = $o['r' . $nr];
    $pdf = invoicePdf(['date' => date('Y-m-d')], [], ['no' => $no, 'date' => time(), 'items' => $it, 'open' => 1, 'ref' => $no . ' ' . $o['name'], 'addr' => [$o['name'], $o['str'], $o['ort'], $D['l'][$l][$o['land']]]]);
    file_put_contents(uhrDir() . "/$no.pdf", $pdf); return $pdf;
}
/** Mail an den Käufer: best, anz, da, rest, versand, storno */
function uhrPost($o, $art) {
    $D = uhrD(); $l = $o['lang']; $g = fn($v) => uhrGeld($v, $l); $w = 'WBU Boxograph Round ' . UHR_N[$o['n']] . ', ' . $D['v'][$l][$o['v']]; $R = round($o['preis'] - $o['anz'] + $o['vk'], 2);
    $bank = fn($b, $no) => ['de' => "Betrag: ", 'en' => 'Amount: ', 'es' => 'Importe: ', 'fr' => 'Montant : ', 'ru' => 'Сумма: '][$l] . $g($b) . "\n" . ['de' => 'Kontoinhaber', 'en' => 'Account holder', 'es' => 'Titular', 'fr' => 'Titulaire', 'ru' => 'Получатель'][$l] . ": Torsten Knille\nIBAN: DE18 1001 0178 0614 8617 07\nBIC: REVODEB2\n" . ['de' => 'Verwendungszweck: ', 'en' => 'Reference: ', 'es' => 'Concepto: ', 'fr' => 'Référence : ', 'ru' => 'Назначение платежа: '][$l] . "$no {$o['name']}";
    $adr = "{$o['name']}\n{$o['str']}\n{$o['ort']}\n" . $D['l'][$l][$o['land']]; $b1 = $bank($o['anz'], $o['r1']); $b2 = $bank($R, $o['r2'] ?? ''); $tr = $o['track'] ?? '';
    $lk = $tr !== '' ? ($D['land'][$o['land']] > 8 ? "https://www.dhl.com/global-en/home/tracking.html?tracking-id=" : "https://www.dhl.de/de/privatkunden/pakete-empfangen/verfolgen.html?piececode=") . rawurlencode($tr) : '';
    $T = [
    'de' => ['hi' => 'Hallo', 'by' => "Bei Fragen antworte einfach auf diese E-Mail.\n\nSportliche Grüße\nWorld Boxing Union",
        'sum' => ['Uhr', 'Versand und Verpackung', 'Gesamtpreis', 'Anzahlung jetzt', 'Restzahlung vor der Lieferung', 'Lieferadresse', 'Bestellnummer'],
        'best' => ['Deine Bestellung', "vielen Dank für deine Bestellung! Wir bestätigen sie hiermit und haben eine Uhr der First Edition für dich vorgemerkt.\n\n%S\n\nBitte überweise jetzt die Anzahlung:\n\n$b1\n\nDie Rechnung hängt an. Sobald die Anzahlung da ist, ist deine Uhr fest reserviert. Den Rest zahlst du erst, wenn sie bei uns ist."],
        'anz' => ['Anzahlung angekommen', "deine Anzahlung von {$g($o['anz'])} ist angekommen. Deine Uhr ist jetzt fest für dich reserviert:\n$w\n\nDu musst im Moment nichts weiter tun. Sobald die Uhr bei uns ist, bekommst du die Rechnung über den Rest von {$g($R)}, der Versand ist darin schon enthalten."],
        'da' => ['Deine Uhr ist da', "deine Uhr ist bei uns angekommen!\n$w\n\nBitte überweise jetzt den Rest. Versand und Verpackung sind schon enthalten:\n\n$b2\n\nDie Rechnung hängt an. Sobald das Geld da ist, schicken wir deine Uhr los."],
        'rest' => ['Restzahlung angekommen', "deine Restzahlung von {$g($R)} ist angekommen, vielen Dank! Wir packen deine Uhr jetzt ein. Sobald sie unterwegs ist, bekommst du noch eine E-Mail."],
        'versand' => ['Deine Uhr ist unterwegs', "deine Uhr ist mit DHL unterwegs:\n$w" . ($tr !== '' ? "\n\nSendungsnummer: $tr\nSendung verfolgen: $lk" : '') . "\n\nWir wünschen dir viel Freude damit!"],
        'storno' => ['Bestellung storniert', "deine Bestellung {$o['nr']} ($w) ist storniert. Hast du schon etwas bezahlt, bekommst du das Geld auf dein Konto zurück."]],
    'en' => ['hi' => 'Hello', 'by' => "If you have any questions, simply reply to this email.\n\nBest regards\nWorld Boxing Union",
        'sum' => ['Watch', 'Shipping and packaging', 'Total price', 'Deposit now', 'Balance before delivery', 'Delivery address', 'Order number'],
        'best' => ['Your order', "thank you for your order! We hereby confirm it and have set aside a First Edition watch for you.\n\n%S\n\nPlease transfer the deposit now:\n\n$b1\n\nThe invoice is attached. Once the deposit has arrived, your watch is firmly reserved. You pay the rest only when it has reached us."],
        'anz' => ['Deposit received', "your deposit of {$g($o['anz'])} has arrived. Your watch is now firmly reserved for you:\n$w\n\nYou do not need to do anything else for now. As soon as the watch is with us, you will receive the invoice for the balance of {$g($R)}, which already includes shipping."],
        'da' => ['Your watch has arrived', "your watch has arrived with us!\n$w\n\nPlease transfer the balance now. Shipping and packaging are already included:\n\n$b2\n\nThe invoice is attached. As soon as the payment is in, we will send your watch."],
        'rest' => ['Balance received', "your balance of {$g($R)} has arrived, thank you! We are now packing your watch. You will get another email as soon as it is on its way."],
        'versand' => ['Your watch is on its way', "your watch is on its way with DHL:\n$w" . ($tr !== '' ? "\n\nTracking number: $tr\nTrack your parcel: $lk" : '') . "\n\nWe hope you enjoy it!"],
        'storno' => ['Order cancelled', "your order {$o['nr']} ($w) has been cancelled. If you have already paid something, the money will be returned to your account."]],
    'es' => ['hi' => 'Hola', 'by' => "Si tienes preguntas, responde a este correo.\n\nSaludos deportivos\nWorld Boxing Union",
        'sum' => ['Reloj', 'Envío y embalaje', 'Precio total', 'Anticipo ahora', 'Resto antes de la entrega', 'Dirección de entrega', 'Número de pedido'],
        'best' => ['Tu pedido', "¡muchas gracias por tu pedido! Con este correo lo confirmamos y te hemos apartado un reloj de la First Edition.\n\n%S\n\nTransfiere ahora el anticipo:\n\n$b1\n\nLa factura va adjunta. En cuanto llegue el anticipo, tu reloj queda reservado en firme. El resto lo pagas cuando el reloj esté con nosotros."],
        'anz' => ['Anticipo recibido', "hemos recibido tu anticipo de {$g($o['anz'])}. Tu reloj está ahora reservado en firme:\n$w\n\nPor ahora no tienes que hacer nada más. En cuanto el reloj esté con nosotros, recibirás la factura del resto de {$g($R)}, con el envío ya incluido."],
        'da' => ['Tu reloj ha llegado', "¡tu reloj ya está con nosotros!\n$w\n\nTransfiere ahora el resto. El envío y el embalaje ya están incluidos:\n\n$b2\n\nLa factura va adjunta. En cuanto llegue el pago, te enviamos el reloj."],
        'rest' => ['Resto recibido', "hemos recibido el resto de {$g($R)}. ¡Muchas gracias! Ahora preparamos tu reloj. Te escribiremos en cuanto esté en camino."],
        'versand' => ['Tu reloj está en camino', "tu reloj está en camino con DHL:\n$w" . ($tr !== '' ? "\n\nNúmero de seguimiento: $tr\nSeguir el paquete: $lk" : '') . "\n\n¡Que lo disfrutes!"],
        'storno' => ['Pedido anulado', "tu pedido {$o['nr']} ($w) ha sido anulado. Si ya has pagado algo, te devolveremos el dinero a tu cuenta."]],
    'fr' => ['hi' => 'Bonjour', 'by' => "Pour toute question, réponds simplement à cet e-mail.\n\nSportivement\nWorld Boxing Union",
        'sum' => ['Montre', 'Port et emballage', 'Prix total', 'Acompte maintenant', 'Solde avant livraison', 'Adresse de livraison', 'Numéro de commande'],
        'best' => ['Ta commande', "merci pour ta commande ! Nous la confirmons par cet e-mail et avons mis de côté une montre de la First Edition pour toi.\n\n%S\n\nMerci de virer maintenant l’acompte :\n\n$b1\n\nLa facture est jointe. Dès réception de l’acompte, ta montre est définitivement réservée. Tu paies le solde seulement quand elle est chez nous."],
        'anz' => ['Acompte reçu', "ton acompte de {$g($o['anz'])} est arrivé. Ta montre est maintenant définitivement réservée :\n$w\n\nTu n’as rien d’autre à faire pour l’instant. Dès que la montre est chez nous, tu reçois la facture du solde de {$g($R)}, port compris."],
        'da' => ['Ta montre est arrivée', "ta montre est arrivée chez nous !\n$w\n\nMerci de virer maintenant le solde. Le port et l’emballage sont déjà compris :\n\n$b2\n\nLa facture est jointe. Dès réception du paiement, nous expédions ta montre."],
        'rest' => ['Solde reçu', "ton solde de {$g($R)} est arrivé, merci ! Nous emballons maintenant ta montre. Tu recevras un autre e-mail dès qu’elle est en route."],
        'versand' => ['Ta montre est en route', "ta montre est en route avec DHL :\n$w" . ($tr !== '' ? "\n\nNuméro de suivi : $tr\nSuivre le colis : $lk" : '') . "\n\nNous espérons qu’elle te plaira !"],
        'storno' => ['Commande annulée', "ta commande {$o['nr']} ($w) est annulée. Si tu as déjà payé quelque chose, l’argent te sera remboursé sur ton compte."]],
    'ru' => ['hi' => 'Здравствуйте', 'by' => "Если есть вопросы, просто ответьте на это письмо.\n\nС наилучшими пожеланиями\nWorld Boxing Union",
        'sum' => ['Часы', 'Доставка и упаковка', 'Общая сумма', 'Предоплата сейчас', 'Остаток до отправки', 'Адрес доставки', 'Номер заказа'],
        'best' => ['Ваш заказ', "спасибо за ваш заказ! Мы его подтверждаем и отложили для вас часы First Edition.\n\n%S\n\nПожалуйста, переведите сейчас предоплату:\n\n$b1\n\nСчёт приложен. Как только предоплата поступит, часы будут закреплены за вами. Остаток вы платите, только когда часы будут у нас."],
        'anz' => ['Предоплата получена', "ваша предоплата {$g($o['anz'])} получена. Часы закреплены за вами:\n$w\n\nСейчас больше ничего делать не нужно. Как только часы будут у нас, вы получите счёт на остаток {$g($R)}, доставка уже включена."],
        'da' => ['Ваши часы прибыли', "ваши часы уже у нас!\n$w\n\nПожалуйста, переведите остаток. Доставка и упаковка уже включены:\n\n$b2\n\nСчёт приложен. Как только оплата поступит, мы отправим ваши часы."],
        'rest' => ['Остаток получен', "остаток {$g($R)} получен, спасибо! Мы упаковываем ваши часы. Когда они будут в пути, вы получите ещё одно письмо."],
        'versand' => ['Ваши часы в пути', "ваши часы отправлены через DHL:\n$w" . ($tr !== '' ? "\n\nНомер отправления: $tr\nОтследить: $lk" : '') . "\n\nПусть они вас радуют!"],
        'storno' => ['Заказ отменён', "ваш заказ {$o['nr']} ($w) отменён. Если вы уже что-то оплатили, деньги вернутся на ваш счёт."]],
    ][$l];
    $s = $T['sum']; $S = "{$s[6]}: {$o['nr']}\n{$s[0]}: $w: {$g($o['preis'])}\n{$s[1]}: {$g($o['vk'])}\n{$s[2]}: {$g(round($o['preis'] + $o['vk'], 2))}\n{$s[3]}: {$g($o['anz'])}\n{$s[4]}: {$g($R)}\n\n{$s[5]}:\n$adr";
    $subj = ($o['test'] ? '[TEST] ' : '') . $T[$art][0] . ' – WBU Boxograph (' . $o['nr'] . ')';
    $body = "{$T['hi']} {$o['name']},\n\n" . str_replace('%S', $S, $T[$art][1]) . "\n\n" . $T['by'];
    if ($art === 'best') $body .= "\n\n\n------------------------------------------------------------\n\n" . $D['r'][$l];   // Vertragstext auf dauerhaftem Datenträger
    $pdf = null; $fn = ''; if ($art === 'best' || $art === 'da') { $k = $art === 'best' ? 1 : 2; $pdf = uhrRechnung($o, $k); $fn = 'WBU-Rechnung-' . $o['r' . $k] . '.pdf'; }
    return uhrMail($o['mail'], $subj, $body, $pdf, $fn);
}
const UHR_DATEN = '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';
/*__UHREN_ENDE__*/
/** Rechnung ab dem Tag nach der Veranstaltung (Datum 00:00) */
function invoiceFrom($t) { return strtotime(($t['date'] ?: date('Y-m-d')) . ' 00:00:00') + 86400; }
/** Kürzel aus dem Turniernamen: „WBU DM 2027 – …“ -> WBU-DM27 */
function invPrefix($t) {
    $n = trim(explode(' – ', explode(' - ', $t['name'] ?? 'WBU')[0])[0]);
    $n = preg_replace_callback('/\b(19|20)(\d\d)\b/', function ($m) { return $m[2]; }, $n);
    $w = preg_split('/\s+/', strtoupper(preg_replace('/[^A-Za-z0-9 ]/', '', iconv('UTF-8', 'ASCII//TRANSLIT', $n))));
    $w = array_values(array_filter($w, 'strlen'));
    if (count($w) >= 2 && preg_match('/^\d+$/', end($w))) { $y = array_pop($w); $w[count($w) - 1] .= $y; }
    return substr(implode('-', $w), 0, 24) ?: 'WBU';
}
function nextInvoiceNo($ts) {
    $f = $GLOBALS['DIR'] . '/rechnung_nr.json'; $h = fopen($f, 'c+'); flock($h, LOCK_EX);
    $n = (int)stream_get_contents($h) + 1; ftruncate($h, 0); rewind($h); fwrite($h, (string)$n); flock($h, LOCK_UN); fclose($h);
    return date('ymd', $ts) . sprintf('%04d', $n);
}
/** Land · Alter · Gewicht eines Kämpfers (wie in WBU Sports) */
function fcInfo($f, $s, $date) {
    $p = [];
    if (($f[$s . 'l'] ?? '') !== '') $p[] = $f[$s . 'l'];
    $gb = strtotime((string)($f[$s . 'g'] ?? '')); $t = strtotime((string)$date) ?: time();
    if ($gb) { $age = (int)date('Y', $t) - (int)date('Y', $gb); if (date('md', $t) < date('md', $gb)) $age--; if ($age > 0 && $age < 100) $p[] = $age . ' J.'; }
    if (($f[$s . 'w'] ?? '') !== '') $p[] = str_replace('.', ',', (string)$f[$s . 'w']) . ' kg';
    return implode(' · ', $p);
}
function needLogin($tok) { $c = clubByToken($tok); if (!$c) fail('Bitte einloggen', 401); return $c; }
function newToken(&$a) { $tok = bin2hex(random_bytes(20)); $a['tok'] = array_slice(array_merge($a['tok'] ?? [], [hash('sha256', $tok)]), -10); return $tok; }
/** Eingeloggter Club zum Token (oder null) */
function clubByToken($tok) {
    // Veranstalter-Ansicht: „vk:<Turnier>:<Schlüssel>“ – sieht alles ohne eigenes Konto
    if (is_string($tok) && preg_match('/^vk:([A-Za-z0-9_-]+):(.+)$/', $tok, $m)) {
        $t = json_decode((string)@file_get_contents(tufile($m[1])), true);
        if (is_array($t) && tKeyOk($t, $m[2])) return ['email' => '__veranstalter__', 'club' => '–', 'trainer' => 'Veranstalter', 'tel' => '', 'rolle' => 'veranstalter', 'vtid' => $m[1]];
        return null;
    }
    if (!is_string($tok) || strlen($tok) < 20 || !file_exists(clubsFile())) return null;
    $c = json_decode((string)@file_get_contents(clubsFile()), true) ?: [];
    $hs = hash('sha256', $tok);
    foreach ($c as $em => $a) if (in_array($hs, $a['tok'] ?? [], true)) return empty($a['blocked']) ? clubPublic($em, $a) : null;
    return null;
}


// ---- Bezahlung per Überweisung: jede Anmeldung (Warenkorb) hat einen Zahlungscode ----
// Status: cart (noch offen) -> open (abgeschlossen, Zahlung offen) -> paid; nach Ablauf der Frist ohne Zahlung: storno
function ostat($o) {
    if (!empty($o['paid'])) return 'paid';
    if (!empty($o['storno']) || time() > ($o['due'] ?? 0)) return 'storno';
    return empty($o['closed']) ? 'cart' : 'open';
}
/** Zählt dieser Sportler im System (Teilnehmerliste, Kategorien, Bracket)?
 *  Ja – sofort nach dem Eintragen. Raus erst, wenn die Zahlungsfrist ohne vollständige Zahlung abgelaufen ist (storno). */
/** Kopf-Ausschnitt [x,y,w,h] (0..1) prüfen */
function kopfOk($k) { if (!is_array($k) || count($k) !== 4) return null; $k = array_map('floatval', array_values($k));
    foreach ($k as $v) if ($v < 0 || $v > 1) return null; if ($k[2] < .03 || $k[3] < .03) return null; return array_map(fn($v) => round($v, 4), $k); }
/** Prüfcode für den QR-Code der Akkreditierungskarte */
function akkSig($tid, $kind, $id) { global $CFG; $sec = (is_array($CFG) && !empty($CFG['update_key'])) ? $CFG['update_key'] : SUP_PASS_SHA256;
    return substr(hash_hmac('sha256', "akk|$tid|$kind|$id", $sec), 0, 10); }
/** frei laut Ausschreibung: ab 1 Sportler 1 Trainer; Betreuer 2 pro angefangene 5 Sportler, höchstens 4 */
function staffMax($n) { return ['trainer' => $n > 0 ? 1 : 0, 'betreuer' => $n > 0 ? min(4, 2 * (int)ceil($n / 5)) : 0]; }
function myAthletes($t, $email) { $n = 0; foreach ($t['regs'] as $x) if (($x['club'] ?? '') === $email && regAlive($t, $x)) $n++; return $n; }
function regIn($t, $x) { return regAlive($t, $x); }
/** Ist die Zahlung vollständig da? */
function regPaid($t, $x) {
    if (!empty($x['storno'])) return false;
    if (empty($x['oid'])) return !empty($x['paid']) || ($x['club'] ?? '') === 'veranstalter' || empty($t['fee']);
    $o = $t['orders'][$x['oid']] ?? null;
    return $o && ostat($o) === 'paid';
}
/** Welche Pflicht-Unterlagen fehlen bei diesem Sportler noch? */
function docsMiss($x) { return array_values(array_diff((array)($x['need'] ?? []), array_keys((array)($x['docs'] ?? [])))); }
/** Attest muss aus dem Jahr der Veranstaltung sein */
function attestOk($t, $d) {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d)) fail('Bitte das Ausstellungsdatum des sportärztlichen Attests angeben');
    $y = substr($t['date'] ?: date('Y-m-d'), 0, 4);
    if (substr($d, 0, 4) !== $y) fail("Das sportärztliche Attest muss aus dem Jahr $y sein (ausgestellt am " . date('d.m.Y', strtotime($d)) . ')');
    if (strtotime($d) > time() + 86400) fail('Das Ausstellungsdatum des Attests liegt in der Zukunft');
    return $d;
}
/** Unterlage eines Sportlers speichern */
function saveRegDoc($t, &$x, $k, $file) {
    [$data, $ext] = decodeFile($file['data'], 8000000);
    foreach (glob(docdir() . "/r_{$t['id']}_{$x['id']}_{$k}.*") as $old) @unlink($old);
    file_put_contents(docdir() . "/r_{$t['id']}_{$x['id']}_{$k}.$ext", $data);
    $x['docs'] = (array)($x['docs'] ?? []);
    $x['docs'][$k] = ['name' => txt($file['name'] ?? $k, 120), 'ext' => $ext, 'at' => time()];
    $x['frei'] = !docsMiss($x);
}
/** Noch nicht verfallen (bezahlt, offen oder im Warenkorb; Unterlagen da oder Nachfrist läuft noch) */
function regAlive($t, $x) {
    if (!empty($x['storno'])) return false;
    if (!empty($x['docDue']) && time() > $x['docDue'] && docsMiss($x)) return false;
    if (empty($x['oid'])) return true;
    $o = $t['orders'][$x['oid']] ?? null;
    return $o && ostat($o) !== 'storno';
}
function newCode($t) {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do { $c = 'WBU-'; for ($i = 0; $i < 6; $i++) $c .= $chars[random_int(0, strlen($chars) - 1)];
         $dup = false; foreach (($t['orders'] ?? []) as $o) if ($o['code'] === $c) $dup = true; } while ($dup);
    return $c;
}
/** Zahlungsfrist: Anmeldeschluss + Nachfrist (Standard 3 Tage). Bis zum Anmeldeschluss fliegt niemand raus. */
function dueTs($t, $from) {
    $base = $t['schluss'] ?: $t['date'];
    if (!$base) return $from + 7 * 86400;
    return strtotime($base . ' 23:59:59') + max(1, (int)($t['grace'] ?? 3)) * 86400;
}
/** Startgeld neu berechnen (nur im Warenkorb): erster Start eines Sportlers voll, jeder weitere ermäßigt */
function recalcFees(&$t) {
    $seen = [];
    usort($t['regs'], function ($a, $b) { return $a['no'] - $b['no']; });
    foreach ($t['regs'] as &$x) {
        if (!regAlive($t, $x)) continue;
        $p = mb_strtolower($x['vorname'] . '|' . $x['name'] . '|' . $x['geb']);
        $fee = (isset($seen[$p]) && !empty($t['feeMore'])) ? $t['feeMore'] : $t['fee'];
        $seen[$p] = 1;
        if (!empty($x['oid']) && ostat($t['orders'][$x['oid']]) === 'cart') $x['fee'] = $fee;
    }
}
function orderTotal($t, $oid) { $s = 0; foreach ($t['regs'] as $x) if (($x['oid'] ?? '') === $oid && empty($x['storno'])) $s += (float)$x['fee']; return round($s, 2); }
/** E-Mail an den Verein (Absender noreply@<Domain>) */
// Neue Registrierung: Meldung an info@wbu-boxing.com und Willkommens-Mail in der Sprache des Benutzers
function regMails($email, $in) {
    $roles = ['club' => 'Verein', 'trainer' => 'Trainer', 'einzel' => 'Einzelsportler', 'veranstalter' => 'Veranstalter', 'sup' => 'Supervisor', 'ref' => 'Kampfrichter / Offizieller', 'sonst' => 'Sonstiges'];
    $rk = (string)($in['rolle'] ?? 'club'); $rolle = $roles[$rk] ?? $rk;
    $name = txt($in['trainer'] ?? '', 100); $club = txt($in['club'] ?? '', 100); $tel = txt($in['tel'] ?? '', 40);
    $lang = strtolower(substr((string)($in['lang'] ?? ''), 0, 2));
    if (!in_array($lang, ['de', 'en', 'es', 'fr', 'ru'], true)) { $al = strtolower(substr((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 2)); $lang = in_array($al, ['de', 'en', 'es', 'fr', 'ru'], true) ? $al : 'en'; }
    wbuMail('info@wbu-boxing.com', "Neue Registrierung: $name ($rolle)",
        "Auf www.wbu-boxing.com hat sich ein neues Konto registriert:\n\nName: $name\nRolle: $rolle\nVerein: $club\nE-Mail: $email\nTelefon: " . ($tel !== '' ? $tel : '–') . "\nSprache: " . strtoupper($lang) . "\nZeit: " . date('d.m.Y H:i') . " Uhr");
    $T = [
      'de' => ['Willkommen bei der World Boxing Union', "Hallo $name,\n\nherzlich willkommen bei der World Boxing Union (WBU)! Dein Konto auf www.wbu-boxing.com ist angelegt.\n\nAnmelden: auf www.wbu-boxing.com oben auf das Schloss tippen und mit deiner E-Mail-Adresse ($email) und deinem Passwort einloggen.\n\nWeitere Angebote (z. B. Ausbildungen) werden für dich freigeschaltet, sobald sie verfügbar sind – du bekommst dann eine Nachricht.\n\nWenn du dich nicht registriert hast, antworte bitte kurz auf diese E-Mail.\n\nWorld Boxing Union"],
      'en' => ['Welcome to the World Boxing Union', "Hello $name,\n\nwelcome to the World Boxing Union (WBU)! Your account on www.wbu-boxing.com has been created.\n\nLog in: on www.wbu-boxing.com tap the lock at the top and log in with your e-mail address ($email) and your password.\n\nFurther services (e.g. courses) will be unlocked for you as soon as they are available – you will be notified.\n\nIf you did not register, please reply briefly to this e-mail.\n\nWorld Boxing Union"],
      'es' => ['Bienvenido a la World Boxing Union', "Hola $name:\n\n¡Bienvenido a la World Boxing Union (WBU)! Tu cuenta en www.wbu-boxing.com ha sido creada.\n\nIniciar sesión: en www.wbu-boxing.com toca el candado arriba e inicia sesión con tu correo ($email) y tu contraseña.\n\nOtros servicios (p. ej. formaciones) se activarán para ti en cuanto estén disponibles; recibirás un aviso.\n\nSi no te has registrado, responde brevemente a este correo.\n\nWorld Boxing Union"],
      'fr' => ['Bienvenue à la World Boxing Union', "Bonjour $name,\n\nBienvenue à la World Boxing Union (WBU) ! Ton compte sur www.wbu-boxing.com a été créé.\n\nConnexion : sur www.wbu-boxing.com, touche le cadenas en haut et connecte-toi avec ton adresse e-mail ($email) et ton mot de passe.\n\nD'autres services (p. ex. formations) seront activés pour toi dès qu'ils seront disponibles – tu recevras un message.\n\nSi tu ne t'es pas inscrit, réponds brièvement à cet e-mail.\n\nWorld Boxing Union"],
      'ru' => ['Добро пожаловать в World Boxing Union', "Здравствуйте, $name!\n\nДобро пожаловать в World Boxing Union (WBU)! Ваш аккаунт на www.wbu-boxing.com создан.\n\nВход: на www.wbu-boxing.com нажмите на замок вверху и войдите с вашим e-mail ($email) и паролем.\n\nДругие услуги (например, обучение) будут открыты для вас, как только станут доступны – вы получите уведомление.\n\nЕсли вы не регистрировались, пожалуйста, коротко ответьте на это письмо.\n\nWorld Boxing Union"],
    ];
    $host = preg_replace('/^www\./', '', preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? '')) ?: 'wbu-boxing.com';
    $hdr = "From: World Boxing Union <noreply@$host>\r\nReply-To: info@wbu-boxing.com\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    @mail($email, '=?UTF-8?B?' . base64_encode($T[$lang][0]) . '?=', $T[$lang][1], $hdr);
}
// Freischaltung eines Rechts: E-Mail an den Benutzer in seiner Sprache
// ===================== WBU Ausbildung (Online-Lehrmaterial + Prüfung) =====================
// Das Lehrmaterial und die Lösungen liegen NUR auf dem Server (daten/ausbildung/), nie im öffentlichen GitHub.
const AUS_C = ['off' => ['right' => 'kampfrichter', 'files' => ['off', 'wbu_rules'], 'q' => 30, 'pass' => 25, 'min' => 45],
               'boxen' => ['right' => 'trainer_boxen', 'files' => ['b_t1', 'b_t2', 'b_t3', 'wbu_rules'], 'q' => 60, 'pass' => 50, 'min' => 90],
               'k1' => ['right' => 'trainer_k1', 'files' => ['b_t1', 'b_t2', 'b_t3', 'k1_lehr', 'k1_regel', 'wbu_rules'], 'q' => 90, 'pass' => 75, 'min' => 120]];
const AUS_LANGS = ['de', 'en', 'es', 'fr', 'ru'];
const AUS_CHUNK = 22;      // Blöcke je Übersetzungs-Paket
const AUS_WEEK = 604800;
function ausDir() { global $DIR; $d = "$DIR/ausbildung"; if (!is_dir($d)) @mkdir($d, 0755, true); return $d; }
function ausBundle() { static $b = null; if ($b === null) $b = json_decode((string)@file_get_contents(ausDir() . '/bundle.json'), true) ?: []; return $b; }
/** Rohdaten eines Kontos (mit granted/aus/passed) */
function ausAcc($email) { $c = json_decode((string)@file_get_contents(clubsFile()), true) ?: []; return $c[$email] ?? null; }
/** Darf das Konto diesen Kurs sehen? Super-User: alles. */
function ausHas($me, $k) { if (!isset(AUS_C[$k])) return false; if (isSuper($me)) return true; return in_array(AUS_C[$k]['right'], (array)($me['rights'] ?? []), true); }
/** Status eines Kurses für ein Konto */
function ausState($me, $raw, $k) {
    $sup = isSuper($me); $acc = ausHas($me, $k); $r = AUS_C[$k]['right'];
    $since = (int)($raw['granted'][$r] ?? 0); $a = (array)($raw['aus'][$k] ?? []);
    $open = $since ? $since + AUS_WEEK : 0; $lock = (int)($a['lock'] ?? 0);
    $from = max($open, $lock);
    return ['applied' => (int)($raw['apply'][$k]['ts'] ?? 0), 'access' => $acc, 'passed' => (int)($a['passed'] ?? 0), 'score' => $a['score'] ?? null, 'tries' => (int)($a['tries'] ?? 0),
            'examFrom' => $sup ? 0 : $from, 'examOpen' => $acc && ($sup || ($since && time() >= $from)) && empty($a['passed']) || ($sup && $acc)];
}
/** Übersetzung per Claude (KI-Schlüssel steht nur in config.php auf dem Server) */
function ausAI($prompt, $maxTok = 16000) {
    global $CFG; $akey = is_array($CFG) ? (string)($CFG['anthropic_key'] ?? '') : '';
    if ($akey === '') fail('KI-Schlüssel fehlt auf dem Server (config.php: anthropic_key)', 503);
    @set_time_limit(600);
    $c = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 160,
        CURLOPT_POSTFIELDS => json_encode(['model' => 'claude-haiku-5-5', 'max_tokens' => $maxTok, 'messages' => [['role' => 'user', 'content' => $prompt]]]),
        CURLOPT_HTTPHEADER => ['content-type: application/json', 'x-api-key: ' . $akey, 'anthropic-version: 2023-06-01']]);
    $resp = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    $j = json_decode((string)$resp, true);
    if ($code !== 200 || !is_array($j)) fail('Übersetzung gerade nicht möglich (' . $code . ')', 502);
    $t = ''; foreach (($j['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $t .= $b['text'];
    $a = strpos($t, '['); $e = strrpos($t, ']');
    return $a !== false && $e > $a ? json_decode(substr($t, $a, $e - $a + 1), true) : null;
}
const AUS_LN = ['de' => 'German', 'en' => 'English', 'es' => 'Spanish', 'fr' => 'French', 'ru' => 'Russian'];
function ausSrc($f) { return (string)(ausBundle()['src'][$f] ?? (strpos($f, 'q_') === 0 ? 'de' : 'de')); }
function ausTrPrompt($lang, $json, $src = 'de') {
    return "Translate the following " . AUS_LN[$src] . " training material of the World Boxing Union (boxing / K1 kickboxing coach and officials education) into " . AUS_LN[$lang] . ".\n"
        . "Rules: Keep the JSON structure exactly – a JSON array with the same number of elements in the same order; strings stay strings, nested arrays (table rows) keep the same number of cells. "
        . "Use correct professional boxing terminology. Keep numbering (1.1, 2.3 …), names, abbreviations (WBU, KO, TKO, RTD, UD, SD, MD, sRPE, HRV, CMJ …) and units. Translate everything else completely and naturally. "
        . "Reply with ONLY the JSON array.\n\n" . $json;
}
/** Text-Teile eines Blocks (für die Übersetzung) */
function ausPart($b) { return ($b['t'] === 'table') ? $b['x'] : (($b['t'] === 'img') ? (string)($b['cap'] ?? '') : (string)$b['x']); }
function ausPut($b, $v) { if ($b['t'] === 'table') { if (is_array($v) && count($v) === count($b['x'])) $b['x'] = $v; } elseif ($b['t'] === 'img') $b['cap'] = (string)$v; else $b['x'] = (string)$v; return $b; }
function ausTrFile($f, $lang) { return ausDir() . '/tr2_' . preg_replace('/[^a-z0-9_]/', '', $f) . '_' . $lang . '.json'; }
const AUS_CH = 8;   // Blöcke je Übersetzungs-Abschnitt (klein = schnell, viele parallel)
/** Übersetzungen eines Teils: Karte Block-Nr -> Übersetzung (alte Paket-Dateien werden übernommen) */
function ausTrMap($f, $lang) {
    $m = json_decode((string)@file_get_contents(ausTrFile($f, $lang)), true);
    if (!is_array($m)) { $m = [];
        $old = json_decode((string)@file_get_contents(ausDir() . '/tr_' . preg_replace('/[^a-z0-9_]/', '', $f) . '_' . $lang . '.json'), true);
        if (is_array($old)) foreach ($old as $ci => $arr) if (is_array($arr)) foreach ($arr as $j => $v) $m[(int)$ci * AUS_CHUNK + (int)$j] = $v;
        if ($m) file_put_contents(ausTrFile($f, $lang), json_encode($m, JSON_UNESCAPED_UNICODE)); }
    return $m;
}
function ausTrSave($f, $lang, $add) {
    $file = ausTrFile($f, $lang); $fh = fopen($file . '.lock', 'c'); flock($fh, LOCK_EX);
    $m = json_decode((string)@file_get_contents($file), true) ?: [];
    foreach ($add as $k => $v) $m[$k] = $v;
    file_put_contents($file, json_encode($m, JSON_UNESCAPED_UNICODE)); flock($fh, LOCK_UN); fclose($fh);
}
/** offene Abschnitte (Nummern) */
function ausTrOpen($n, $m) { $o = []; for ($i = 0; $i * AUS_CH < $n; $i++) for ($k = $i * AUS_CH; $k < min($n, ($i + 1) * AUS_CH); $k++) if (!array_key_exists($k, $m) && !array_key_exists((string)$k, $m)) { $o[] = $i; break; } return $o; }
/** Lehrmaterial in Sprache: übersetzte Blöcke + Rest deutsch; $missing = offene Abschnitte */
function ausMat($f, $lang, &$missing, &$open = null) {
    $B = ausBundle()['mat'][$f] ?? null; if (!is_array($B)) fail('Lehrmaterial noch nicht hochgeladen', 404);
    $missing = 0; $open = []; if ($lang === ausSrc($f)) return $B;
    $m = ausTrMap($f, $lang);
    foreach ($B as $k => $b) if (array_key_exists($k, $m) || array_key_exists((string)$k, $m)) $B[$k] = ausPut($b, $m[$k] ?? $m[(string)$k]);
    $open = ausTrOpen(count(ausBundle()['mat'][$f]), $m); $missing = count($open);
    return $B;
}
/** Liste übersetzen; passt die Anzahl nicht, wird halbiert */
function ausTrList($lang, $parts, $extra = '', $src = 'de') {
    $res = ausAI(ausTrPrompt($lang, json_encode($parts, JSON_UNESCAPED_UNICODE), $src) . $extra);
    if (is_array($res) && count($res) === count($parts)) return $res;
    if (count($parts) === 1) return $parts;
    $h = intdiv(count($parts), 2);
    return array_merge(ausTrList($lang, array_slice($parts, 0, $h), $extra, $src), ausTrList($lang, array_slice($parts, $h), $extra, $src));
}
/** einen Abschnitt übersetzen ($i = Nummer, null = erster offener); Rückgabe: noch offene Abschnitte */
function ausTrNext($f, $lang, $i = null) {
    $B = ausBundle()['mat'][$f] ?? null; if (!is_array($B) || $lang === ausSrc($f)) return 0;
    $m = ausTrMap($f, $lang); $open = ausTrOpen(count($B), $m);
    if ($i === null) $i = $open[0] ?? null;
    if ($i === null || !in_array((int)$i, $open, true)) return count($open);
    $parts = array_map('ausPart', array_slice($B, $i * AUS_CH, AUS_CH));
    $res = ausTrList($lang, $parts, '', ausSrc($f)); $add = [];
    foreach ($res as $j => $v) $add[$i * AUS_CH + $j] = $v;
    ausTrSave($f, $lang, $add);
    return max(0, count($open) - 1);
}
/** Prüfungsfragen in Sprache (ohne Lösungen!) */
function ausQuestions($k, $lang, &$missing, &$open = null) {
    $Q = ausBundle()['q'][$k] ?? null; if (!is_array($Q)) fail('Prüfung noch nicht hochgeladen', 404);
    $missing = 0; $open = []; $m = $lang === 'de' ? [] : ausTrMap('q_' . $k, $lang); $out = [];
    foreach ($Q as $i => $q) { $t = $m[$i] ?? ($m[(string)$i] ?? null);
        $out[] = ['q' => (is_array($t) && is_string($t[0] ?? null)) ? $t[0] : $q['q'], 'o' => (is_array($t) && is_array($t[1] ?? null) && count($t[1]) === 4) ? $t[1] : $q['o']]; }
    if ($lang !== 'de') { $open = ausTrOpen(count($Q), $m); $missing = count($open); }
    return $out;
}
function ausTrQ($k, $lang, $i = null) {
    $Q = ausBundle()['q'][$k] ?? null; if (!is_array($Q) || $lang === 'de') return 0;
    $m = ausTrMap('q_' . $k, $lang); $open = ausTrOpen(count($Q), $m);
    if ($i === null) $i = $open[0] ?? null;
    if ($i === null || !in_array((int)$i, $open, true)) return count($open);
    $parts = array_map(function ($q) { return [$q['q'], $q['o']]; }, array_slice($Q, $i * AUS_CH, AUS_CH));
    $res = ausTrList($lang, $parts, "\n(Each element is [question, [answer a, b, c, d]] – keep the answer order exactly.)"); $add = [];
    foreach ($res as $j => $v) $add[$i * AUS_CH + $j] = $v;
    ausTrSave('q_' . $k, $lang, $add);
    return max(0, count($open) - 1);
}
/** fortlaufende Urkunden-Nummer (20100020, 20100021 …) */
function ausCertNo() {
    $f = ausDir() . '/certno.txt'; $fh = fopen($f, 'c+'); flock($fh, LOCK_EX);
    $n = max((int)stream_get_contents($fh), 19) + 1;   // erste Urkunde: 20100020 ftruncate($fh, 0); rewind($fh); fwrite($fh, (string)$n); fflush($fh); flock($fh, LOCK_UN); fclose($fh);
    return '2010' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);   // 20100020, 20100021 …
}
/** Cron: Prüfung freigeschaltet (1 Woche nach Freischaltung bzw. nach Sperre) -> E-Mail in der Sprache des Kontos */
function ausCron() {
    if (!file_exists(clubsFile())) return 0; $n = 0;
    withClubs(function (&$c) use (&$n) {
        foreach ($c as $em => &$x) {
            if (!is_array($x) || !empty($x['blocked'])) continue;
            foreach (AUS_C as $k => $cf) {
                if (!in_array($cf['right'], (array)($x['rights'] ?? []), true)) continue;
                $since = (int)($x['granted'][$cf['right']] ?? 0); if (!$since) { $x['granted'][$cf['right']] = time(); continue; }
                $a = (array)($x['aus'][$k] ?? []); if (!empty($a['passed'])) continue;
                $from = max($since + AUS_WEEK, (int)($a['lock'] ?? 0));
                if (time() < $from || (int)($a['mailed'] ?? 0) >= $from) continue;
                ausMailOpen($em, $x, $k); $x['aus'][$k]['mailed'] = time(); $n++;
            }
        }
        unset($x);
    }, true);
    return $n;
}
function ausMailOpen($email, $x, $k) {
    $lang = in_array($x['lang'] ?? '', AUS_LANGS, true) ? $x['lang'] : 'de'; $name = (string)($x['trainer'] ?? '');
    $C = ['off' => ['Ausbildung der Offiziellen', 'Officials course', 'Formación de oficiales', 'Formation des officiels', 'Обучение официальных лиц'],
          'boxen' => ['Diplom-A Trainerlizenz Boxen', 'Diploma A coaching licence Boxing', 'Licencia de entrenador Diploma A Boxeo', 'Licence d’entraîneur Diplôme A Boxe', 'Тренерская лицензия Диплом А: бокс'],
          'k1' => ['Diplom-A Trainerlizenz K1 Kickboxing', 'Diploma A coaching licence K1 Kickboxing', 'Licencia de entrenador Diploma A K1', 'Licence d’entraîneur Diplôme A K1', 'Тренерская лицензия Диплом А: K1']];
    $w = $C[$k][array_search($lang, AUS_LANGS, true)];
    $T = ['de' => ["Deine Prüfung ist freigeschaltet: $w", "Hallo $name,\n\ndeine Online-Prüfung „{$w}“ ist ab sofort freigeschaltet.\n\nSo geht es: www.wbu-boxing.com → Menü „Ausbildung“ → einloggen → „Prüfung“.\n\nViel Erfolg!\nWorld Boxing Union"],
          'en' => ["Your exam is now open: $w", "Hello $name,\n\nyour online exam “{$w}” is now open.\n\nHow to start: www.wbu-boxing.com → menu “Education” → log in → “Exam”.\n\nGood luck!\nWorld Boxing Union"],
          'es' => ["Tu examen ya está disponible: $w", "Hola $name:\n\ntu examen en línea «{$w}» ya está disponible.\n\nCómo empezar: www.wbu-boxing.com → menú «Formación» → iniciar sesión → «Examen».\n\n¡Mucho éxito!\nWorld Boxing Union"],
          'fr' => ["Ton examen est ouvert : $w", "Bonjour $name,\n\nton examen en ligne « {$w} » est désormais ouvert.\n\nPour commencer : www.wbu-boxing.com → menu « Formation » → se connecter → « Examen ».\n\nBonne chance !\nWorld Boxing Union"],
          'ru' => ["Экзамен открыт: $w", "Здравствуйте, $name!\n\nВаш онлайн-экзамен «{$w}» теперь доступен.\n\nКак начать: www.wbu-boxing.com → меню «Обучение» → войти → «Экзамен».\n\nУдачи!\nWorld Boxing Union"]];
    wbuMail($email, $T[$lang][0], $T[$lang][1]);
}
/** Kursgebühren (leer = folgt) und Bankverbindung – stehen nur in der E-Mail, nicht auf der Webseite */
const AUS_PRICE = ['off' => '99 €', 'boxen' => '299 €', 'k1' => '299 €'];
const AUS_BANK = "Kontoinhaber: Torsten Knille\nIBAN: DE18 1001 0178 0614 8617 07\nBIC: REVODEB2\nRevolut Bank UAB, Zweigniederlassung Deutschland";
const AUS_PKG = '248 €';
const AUS_REL = ['Ehemaliger / aktueller Trainer', 'Verein oder Verband', 'Andere Person'];
/** Rechnung für eine Kursanmeldung: fortlaufende Nummer WBU-AUS<JJ>-<NNN>, Kurs(e) mit Preis, Daten des Teilnehmers */
function ausInvoice($d, $k, $lang) {
    $f = ausDir() . '/rechnr.txt'; $fh = fopen($f, 'c+'); flock($fh, LOCK_EX);
    $j = json_decode((string)stream_get_contents($fh), true) ?: []; $yy = date('y'); $n = (int)($j[$yy] ?? 0) + 1; $j[$yy] = $n;
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($j)); flock($fh, LOCK_UN); fclose($fh);
    $no = "WBU-AUS$yy-" . str_pad((string)$n, 3, '0', STR_PAD_LEFT);
    $il = $lang === 'ru' ? 'en' : $lang;
    $N = ['off' => ['de' => 'Lizenz Offizielle (Online-Kurs)', 'en' => 'Officials Licence (online course)', 'es' => 'Licencia de oficiales (curso online)', 'fr' => 'Licence officiels (formation en ligne)'],
          'boxen' => ['de' => 'Diplom A Trainerlizenz Boxen', 'en' => 'Diploma A Coach Licence Boxing', 'es' => 'Diploma A Licencia entrenador Boxeo', 'fr' => 'Diplôme A Licence entraîneur Boxe'],
          'k1' => ['de' => 'Diplom A Trainerlizenz K1', 'en' => 'Diploma A Coach Licence K1', 'es' => 'Diploma A Licencia entrenador K1', 'fr' => 'Diplôme A Licence entraîneur K1']];
    $pk = ['de' => ' (Paket)', 'en' => ' (package)', 'es' => ' (paquete)', 'fr' => ' (formule)'][$il];
    if ($k === 'pk_boxen' || $k === 'pk_k1') { $tk = substr($k, 3); $items = [['text' => $N[$tk][$il] . $pk, 'fee' => 199], ['text' => $N['off'][$il] . $pk, 'fee' => 49]]; }
    else $items = [['text' => $N[$k][$il], 'fee' => (float)AUS_PRICE[$k]]];
    $GLOBALS['INV_LANG'] = $lang;
    $pdf = invoicePdf(['date' => date('Y-m-d')], [], ['no' => $no, 'date' => time(), 'items' => $items, 'open' => 1, 'ref' => "$no {$d['n']}",
        'addr' => [$d['n'], $d['s'], trim($d['z'] . ' ' . $d['c']), $d['l']]]);
    $dir = ausDir() . '/rechnungen'; if (!is_dir($dir)) @mkdir($dir, 0755, true); @file_put_contents("$dir/$no.pdf", $pdf);
    return [$pdf, $no];
}
function ausMailApply($email, $d, $k) {
    $lang = in_array($d['lang'] ?? '', AUS_LANGS, true) ? $d['lang'] : 'de'; $li = array_search($lang, AUS_LANGS, true); $name = $d['n'];
    $C = ['off' => ['Ausbildung der Offiziellen', 'Officials course', 'Formación de oficiales', 'Formation des officiels', 'Обучение официальных лиц'],
          'boxen' => ['Diplom A Trainerlizenz Boxen', 'Diploma A Coaching Licence Boxing', 'Diploma A Licencia de entrenador Boxeo', 'Diplôme A Licence d’entraîneur Boxe', 'Диплом А – тренерская лицензия: бокс'],
          'k1' => ['Diplom A Trainerlizenz K1 Kickboxing', 'Diploma A Coaching Licence K1 Kickboxing', 'Diploma A Licencia de entrenador K1 Kickboxing', 'Diplôme A Licence d’entraîneur K1 Kickboxing', 'Диплом А – тренерская лицензия: K1 кикбоксинг']];
    $C['pk_boxen'] = ['Komplettpaket: Diplom A Boxen + Offizielle', 'Complete package: Diploma A Boxing + Officials', 'Paquete completo: Diploma A Boxeo + Oficiales', 'Formule complète : Diplôme A Boxe + Officiels', 'Полный пакет: Диплом А бокс + официальные лица'];
    $C['pk_k1'] = ['Komplettpaket: Diplom A K1 + Offizielle', 'Complete package: Diploma A K1 + Officials', 'Paquete completo: Diploma A K1 + Oficiales', 'Formule complète : Diplôme A K1 + Officiels', 'Полный пакет: Диплом А K1 + официальные лица'];
    $w = $C[$k][$li]; $zw = 'WBU ' . ['off' => 'OFF', 'boxen' => 'BOX', 'k1' => 'K1', 'pk_boxen' => 'PAKET BOX', 'pk_k1' => 'PAKET K1'][$k] . ' ' . $name;
    $pr = $k === 'pk_boxen' || $k === 'pk_k1' ? AUS_PKG : AUS_PRICE[$k];
    $B = AUS_BANK . "\n" . ['Umsatzsteuerfrei nach § 19 UStG.', 'VAT exempt according to § 19 German VAT Act (UStG).', 'Exento de IVA según el § 19 UStG (Alemania).', 'Exonéré de TVA selon le § 19 UStG (Allemagne).', 'Освобождено от НДС согласно § 19 UStG (Германия).'][$li];
    $T = ['de' => ["Deine Anmeldung: $w", "Hallo $name,\n\nvielen Dank für deine Anmeldung zur Ausbildung „{$w}“ der World Boxing Union – schön, dass du dabei bist!\n\nDamit wir dich freischalten können, überweise bitte die Kursgebühr:\n\nBetrag: $pr\n$B\nVerwendungszweck: $zw\n\nDie Rechnung findest du im Anhang.\n\nSobald die Zahlung eingegangen ist und wir deine Angaben geprüft haben, schalten wir den Kurs frei. Du bekommst dann eine E-Mail und kannst sofort mit dem Lernmaterial beginnen. Eine Woche nach der Freischaltung ist die Online-Prüfung möglich.\n\nBei Fragen antworte einfach auf diese E-Mail.\n\nSportliche Grüße\nWorld Boxing Union"],
          'en' => ["Your registration: $w", "Hello $name,\n\nthank you for registering for the World Boxing Union course “{$w}” – great to have you with us!\n\nTo activate your course, please transfer the course fee:\n\nAmount: $pr\n$B\nReference: $zw\n\nYou will find the invoice attached.\n\nAs soon as the payment has arrived and we have checked your details, we will activate the course. You will receive an e-mail and can start with the study material right away. The online exam is possible one week after activation.\n\nIf you have any questions, simply reply to this e-mail.\n\nBest regards\nWorld Boxing Union"],
          'es' => ["Tu inscripción: $w", "Hola $name:\n\nmuchas gracias por inscribirte en la formación «{$w}» de la World Boxing Union. ¡Nos alegra contar contigo!\n\nPara activar tu curso, transfiere la tasa del curso:\n\nImporte: $pr\n$B\nConcepto: $zw\n\nEncontrarás la factura adjunta.\n\nEn cuanto recibamos el pago y hayamos comprobado tus datos, activaremos el curso. Recibirás un correo y podrás empezar con el material de inmediato. El examen online es posible una semana después de la activación.\n\nSi tienes preguntas, responde a este correo.\n\nSaludos deportivos\nWorld Boxing Union"],
          'fr' => ["Ton inscription : $w", "Bonjour $name,\n\nmerci pour ton inscription à la formation « {$w} » de la World Boxing Union – ravi de te compter parmi nous !\n\nPour activer ta formation, merci de virer les frais de formation :\n\nMontant : $pr\n$B\nRéférence : $zw\n\nTu trouveras la facture en pièce jointe.\n\nDès réception du paiement et vérification de tes informations, nous activerons la formation. Tu recevras un e-mail et pourras commencer tout de suite avec les supports de cours. L’examen en ligne est possible une semaine après l’activation.\n\nPour toute question, réponds simplement à cet e-mail.\n\nSportivement\nWorld Boxing Union"],
          'ru' => ["Ваша заявка: $w", "Здравствуйте, $name!\n\nСпасибо за регистрацию на курс «{$w}» World Boxing Union – рады видеть вас!\n\nЧтобы открыть доступ к курсу, пожалуйста, оплатите взнос:\n\nСумма: $pr\n$B\nНазначение платежа: $zw\n\nСчёт прилагается к письму (PDF).\n\nКак только оплата поступит и мы проверим ваши данные, курс будет открыт. Вы получите письмо и сразу сможете начать работу с учебными материалами. Онлайн-экзамен возможен через неделю после открытия доступа.\n\nЕсли есть вопросы, просто ответьте на это письмо.\n\nСпортивный привет,\nWorld Boxing Union"]];
    // Rechnung (PDF) mit seinen Daten – geht als Anhang mit
    [$pdf, $no] = ausInvoice($d, $k, $lang);
    $pdfName = "WBU-Rechnung-$no.pdf";
    $host = preg_replace('/^www\./', '', preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? '')) ?: 'wbu-boxing.com';
    $send = function ($to, $subj, $body) use ($host, $pdf, $pdfName) {
        $bnd = 'wbu' . bin2hex(random_bytes(8));
        $hdr = "From: World Boxing Union <noreply@$host>\r\nReply-To: info@wbu-boxing.com\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$bnd\"";
        $msg = "--$bnd\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body)) . "\r\n"
             . "--$bnd\r\nContent-Type: application/pdf; name=\"$pdfName\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$pdfName\"\r\n\r\n" . chunk_split(base64_encode($pdf)) . "\r\n--$bnd--";
        return @mail($to, '=?UTF-8?B?' . base64_encode($subj) . '?=', $msg, $hdr);
    };
    $send($email, $T[$lang][0], str_replace($zw, "$no $name", $T[$lang][1]));
    $zw = "$no $name";
    $W = "Neue Kursanmeldung: {$C[$k][0]}\n\nName: $name\nAdresse: {$d['s']}, {$d['z']} {$d['c']}, {$d['l']}\nTelefon: {$d['t']}\nE-Mail: $email\nSprache: " . strtoupper($lang) .
         "\n\nSportlicher Lebenslauf:\n{$d['cv']}\n\nReferenz: " . ($d['rn'] !== '' ? $d['rn'] : '– keine Angabe –') . " (" . AUS_REL[$d['rr']] . ")\nTelefon: " . ($d['rt'] ?: '–') . "\nE-Mail: " . ($d['rm'] ?: '–') .
         "\n\nVerwendungszweck: $zw\nFreischalten nach Zahlungseingang: www.wbu-boxing.com → Schloss → Benutzer.";
    $send('info@wbu-boxing.com', "Kursanmeldung: $name – {$C[$k][0]} (Rechnung $no)", $W);
    return $no;
}
function rightMail($email, $x, $g) {
    $lang = in_array($x['lang'] ?? '', ['de', 'en', 'es', 'fr', 'ru'], true) ? $x['lang'] : 'de';
    $N = ['news' => ['WBU News schreiben', 'Writing WBU News', 'Escribir WBU News', 'Rédiger les WBU News', 'Писать WBU News'],
          'trainer' => ['Trainerausbildung', 'Coach training', 'Formación de entrenadores', 'Formation d’entraîneur', 'Обучение тренеров'],
          'trainer_boxen' => ['Trainerausbildung Diplom A Boxen', 'Coach training Diploma A Boxing', 'Formación de entrenadores Diploma A Boxeo', 'Formation d’entraîneur Diplôme A Boxe', 'Обучение тренеров Диплом А: бокс'],
          'trainer_k1' => ['Trainerausbildung Diplom A K1 Kickboxing', 'Coach training Diploma A K1 Kickboxing', 'Formación de entrenadores Diploma A K1', 'Formation d’entraîneur Diplôme A K1', 'Обучение тренеров Диплом А: K1'],
          'kampfrichter' => ['Kampfrichter-Ausbildung', 'Officials training', 'Formación de oficiales', 'Formation des officiels', 'Обучение судей'],
          'veranstalter' => ['Veranstalter', 'Promoter', 'Promotor', 'Organisateur', 'Промоутер'],
          'supervisor' => ['Supervisor', 'Supervisor', 'Supervisor', 'Superviseur', 'Супервайзер'],
          'super' => ['Super-User (WBU-Verwaltung)', 'Super user (WBU administration)', 'Superusuario (administración WBU)', 'Super-utilisateur (administration WBU)', 'Суперпользователь (администрирование WBU)']];
    $k = array_search($lang, ['de', 'en', 'es', 'fr', 'ru'], true); $what = $N[$g][$k] ?? $g; $name = (string)($x['trainer'] ?? '');
    $T = ['de' => ["Freigeschaltet: $what", "Hallo $name,\n\ndu bist bei der World Boxing Union freigeschaltet für: $what.\n\nAnmelden: auf www.wbu-boxing.com oben auf das Schloss tippen und mit $email einloggen.\n\nWorld Boxing Union"],
          'en' => ["Unlocked: $what", "Hello $name,\n\nyou have been unlocked at the World Boxing Union for: $what.\n\nLog in: on www.wbu-boxing.com tap the lock at the top and log in with $email.\n\nWorld Boxing Union"],
          'es' => ["Activado: $what", "Hola $name:\n\nla World Boxing Union te ha activado para: $what.\n\nIniciar sesión: en www.wbu-boxing.com toca el candado arriba e inicia sesión con $email.\n\nWorld Boxing Union"],
          'fr' => ["Activé : $what", "Bonjour $name,\n\nla World Boxing Union t’a activé pour : $what.\n\nConnexion : sur www.wbu-boxing.com, touche le cadenas en haut et connecte-toi avec $email.\n\nWorld Boxing Union"],
          'ru' => ["Доступ открыт: $what", "Здравствуйте, $name!\n\nWorld Boxing Union открыл вам доступ: $what.\n\nВход: на www.wbu-boxing.com нажмите на замок вверху и войдите с $email.\n\nWorld Boxing Union"]];
    $host = preg_replace('/^www\./', '', preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? '')) ?: 'wbu-boxing.com';
    $hdr = "From: World Boxing Union <noreply@$host>\r\nReply-To: info@wbu-boxing.com\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    @mail($email, '=?UTF-8?B?' . base64_encode($T[$lang][0]) . '?=', $T[$lang][1], $hdr);
}
/** Anmeldung abschließen: Summe festschreiben, Rechnung (PDF) erzeugen, E-Mail mit Zahlungsdaten + Rechnung an den Verein */
function orderClose(&$t, &$o) {
    $o['closed'] = time(); $o['total'] = orderTotal($t, $o['id']);
    $names = []; foreach ($t['regs'] as $x) if (($x['oid'] ?? '') === $o['id'] && empty($x['storno'])) $names[] = "- {$x['vorname']} {$x['name']} (Kategorie {$x['nr']}): " . euro($x['fee']);
    // Rechnung gleich mitschicken (an den Verein, sonst an die Person, die angemeldet hat)
    $cl = json_decode((string)@file_get_contents(clubsFile()), true) ?: []; $acc = $cl[$o['club']] ?? []; $rech = is_array($acc['rech'] ?? null) ? $acc['rech'] : null;
    $t['invSeq'] = (int)($t['invSeq'] ?? 0) + 1;
    $o['inv'] = ['no' => invPrefix($t) . '-' . sprintf('%04d', $t['invSeq']), 'date' => time(), 'items' => orderInvItems($t, $o), 'name' => $acc['trainer'] ?? '', 'pre' => 1];
    $GLOBALS['INV_LANG'] = in_array($acc['lang'] ?? '', ['en', 'es', 'fr', 'ru'], true) ? $acc['lang'] : 'de';
    if ($rech) $o['inv']['addr'] = [$rech['e'], ($acc['trainer'] ?? '') !== $rech['e'] ? ($acc['trainer'] ?? '') : '', $rech['s'], trim($rech['z'] . ' ' . $rech['o']), $rech['l'], $o['club']];
    $pdf = invoicePdf($t, $o, $o['inv'] + ['open' => 1, 'ref' => $o['code'], 'bank' => ['inhaber' => $t['inhaber'] ?? '', 'iban' => $t['iban'] ?? '', 'bic' => $t['bic'] ?? '']]);
    wbuMailPdf($o['club'], "Deine Anmeldung {$o['code']} – bitte jetzt überweisen – {$t['name']}",
        "Hallo,\n\nvielen Dank für deine Anmeldung zu {$t['name']}:\n\n" . implode("\n", $names) . "\n\nBitte überweise jetzt genau diesen Betrag:\n\n" .
        bankText($t, $o, $o['total']) . "\n\nBitte nur den Code {$o['code']} als Verwendungszweck angeben. Deine Sportler stehen schon in der Teilnehmerliste. " .
        "Wer bis zum Anmeldeschluss nicht vollständig bezahlt hat, bekommt noch eine Erinnerung mit kurzer Nachfrist – danach werden die Sportler entfernt." .
        "\n\nDie Rechnung {$o['inv']['no']} findest du zusätzlich als PDF im Anhang.", $pdf, "WBU-Rechnung-{$o['inv']['no']}.pdf");
}
/** Rechnung einer Turnier-Anmeldung (gleiche Nummer vor und nach der Zahlung) */
function orderInvItems($t, $o) {
    $items = [];
    foreach ($t['regs'] as $x) if (($x['oid'] ?? '') === $o['id'] && empty($x['storno']))
        $items[] = ['text' => 'Startgeld ' . trim(explode(' – ', $t['name'])[0]) . ': ' . $x['vorname'] . ' ' . $x['name'] . ' (Kat. ' . $x['nr'] . ')', 'fee' => (float)$x['fee']];
    return $items;
}
function wbuMailPdf($to, $subject, $body, $pdf, $fn) {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $host = preg_replace('/^www\./', '', preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? '')) ?: 'wbu-boxing.com';
    global $CFG; $rt = (is_array($CFG) && !empty($CFG['reply_to'])) ? $CFG['reply_to'] : 'dm@wbu-boxing.com';
    $body .= "\n\nFragen? Einfach auf diese E-Mail antworten oder an $rt schreiben.\n\nWorld Boxing Union";
    $bnd = 'wbu' . bin2hex(random_bytes(8));
    $hdr = "From: WBU Turniere <noreply@$host>\r\nReply-To: $rt\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$bnd\"";
    $msg = "--$bnd\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body)) . "\r\n"
         . "--$bnd\r\nContent-Type: application/pdf; name=\"$fn\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$fn\"\r\n\r\n" . chunk_split(base64_encode($pdf)) . "\r\n--$bnd--";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $msg, $hdr);
}
function wbuMail($to, $subject, $body) {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $host = preg_replace('/^www\./', '', preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? '')) ?: 'wbu-boxing.com';
    global $CFG;
    $rt = (is_array($CFG) && !empty($CFG['reply_to'])) ? $CFG['reply_to'] : 'dm@wbu-boxing.com';
    $hdr = "From: WBU Turniere <noreply@$host>\r\nReply-To: $rt\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body . "\n\nFragen? Einfach auf diese E-Mail antworten oder an $rt schreiben.\n\nWorld Boxing Union", $hdr);
}
function euro($v) { return number_format((float)$v, 2, ',', '.') . ' €'; }
function bankText($t, $o, $betrag) {
    $bis = !empty($o['reminded']) ? date('d.m.Y', $o['due']) : 'sofort, spätestens zum Anmeldeschluss ' . date('d.m.Y', strtotime($t['schluss'] ?: $t['date']));
    return "Betrag: " . euro($betrag) . "\nEmpfänger: {$t['inhaber']}\nIBAN: {$t['iban']}" . ($t['bic'] ? "\nBIC: {$t['bic']}" : '') .
           "\nVerwendungszweck: {$o['code']}\nZahlbar: $bis";
}
/** Nach einer Zahlungsänderung: Verein freundlich informieren (jede Nachricht nur einmal) */
function payMail(&$t, &$o) {
    $total = orderTotal($t, $o['id']); $amt = (float)($o['paidAmt'] ?? 0);
    $st = !empty($o['paid']) ? ($amt > $total + 0.004 ? 'zuviel' : 'ok') : ($amt > 0 ? 'zuwenig' : '');
    $key = $st . '|' . number_format($amt, 2);
    if ($st === '' || ($o['mailKey'] ?? '') === $key) return;
    $o['mailKey'] = $key;
    $names = []; foreach ($t['regs'] as $x) if (($x['oid'] ?? '') === $o['id'] && empty($x['storno'])) $names[] = "- {$x['vorname']} {$x['name']} (Kategorie {$x['nr']})";
    $list = implode("\n", $names);
    if ($st === 'ok') wbuMail($o['club'], "Zahlung eingegangen – {$t['name']}",
        "Hallo,\n\nvielen Dank! Deine Zahlung über " . euro($amt) . " (Code {$o['code']}) ist eingegangen.\nDiese Sportler sind damit für {$t['name']} fest angemeldet:\n\n$list\n\nWir freuen uns auf euch!");
    elseif ($st === 'zuviel') wbuMail($o['club'], "Zahlung eingegangen – etwas zu viel überwiesen – {$t['name']}",
        "Hallo,\n\nvielen Dank! Für deine Anmeldung {$o['code']} sind " . euro($amt) . " eingegangen, die Summe beträgt aber nur " . euro($total) . ".\n" .
        "Deine Sportler sind im System:\n\n$list\n\nDen zu viel gezahlten Betrag von " . euro($amt - $total) . " klären wir mit dir – wir melden uns.");
    else wbuMail($o['club'], "Zahlung unvollständig – bitte Restbetrag überweisen – {$t['name']}",
        "Hallo,\n\nfür deine Anmeldung {$o['code']} ist eine Zahlung über " . euro($amt) . " eingegangen – die Summe beträgt aber " . euro($total) . ".\n" .
        "Es fehlen noch " . euro($total - $amt) . ". Bitte überweise den Rest – sonst werden diese Sportler nach dem Anmeldeschluss und einer kurzen Nachfrist wieder entfernt:\n\n$list\n\n" .
        "Bitte überweise den Restbetrag:\n\n" . bankText($t, $o, $total - $amt) . "\n\nVielen Dank!");
}

function orderView($t, $o) {
    $items = [];
    foreach ($t['regs'] as $x) if (($x['oid'] ?? '') === $o['id'] && empty($x['storno']))
        $items[] = ['id' => $x['id'], 'no' => $x['no'], 'vorname' => $x['vorname'], 'name' => $x['name'], 'nr' => $x['nr'], 'klasse' => $x['klasse'], 'fee' => $x['fee']];
    return ['id' => $o['id'], 'code' => $o['code'], 'status' => ostat($o), 'created' => $o['created'], 'closed' => $o['closed'] ?? null, 'due' => $o['due'],
            'reminded' => $o['reminded'] ?? null, 'total' => orderTotal($t, $o['id']), 'paidAmt' => $o['paidAmt'] ?? null, 'paidAt' => $o['paid'] ?? null, 'verein' => $o['verein'], 'club' => $o['club'], 'items' => $items];
}


// ======================= WBU News (Berichte mit Bildern, optional auch auf Facebook) =======================
function newsFile() { global $DIR; return "$DIR/news.json"; }
function newsDir() { global $DIR; $d = "$DIR/news"; if (!is_dir($d)) @mkdir($d, 0755, true); return $d; }
function fbFile() { global $DIR; return "$DIR/facebook.json"; }

// ===================== WBU COIN – WHITELIST (Wallet-Anmeldung, ohne Coin) =====================
function wlFile() { global $DIR; return "$DIR/whitelist.json"; }
function wlKey() { global $DIR; $f = "$DIR/whitelist.key"; if (!file_exists($f)) { @file_put_contents($f, random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)); @chmod($f, 0600); } return file_get_contents($f); }
function wlEnc($a) { $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); return base64_encode($n . sodium_crypto_secretbox(json_encode($a, JSON_UNESCAPED_UNICODE), $n, wlKey())); }
function wlDec($b) { $r = base64_decode((string)$b); if (strlen($r) < 25) return []; $m = sodium_crypto_secretbox_open(substr($r, 24), substr($r, 0, 24), wlKey()); return $m === false ? [] : (json_decode($m, true) ?: []); }
function withWl($fn, $write = false) {
    $f = wlFile(); $h = fopen($f, 'c+'); flock($h, $write ? LOCK_EX : LOCK_SH);
    $d = json_decode(stream_get_contents($h) ?: '[]', true) ?: [];
    $r = $fn($d);
    if ($write) { ftruncate($h, 0); rewind($h); fwrite($h, json_encode($d, JSON_UNESCAPED_UNICODE)); }
    flock($h, LOCK_UN); fclose($h); return $r;
}
function b58dec($s) {
    $al = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz'; $b = [];
    for ($i = 0; $i < strlen($s); $i++) { $c = strpos($al, $s[$i]); if ($c === false) return null;
        for ($j = 0; $j < count($b); $j++) { $c += $b[$j] * 58; $b[$j] = $c & 255; $c >>= 8; }
        while ($c > 0) { $b[] = $c & 255; $c >>= 8; } }
    for ($i = 0; $i < strlen($s) && $s[$i] === '1'; $i++) $b[] = 0;
    return implode('', array_map('chr', array_reverse($b)));
}
// Werbe-Code im Format WBU-XXXXX (alt: 6 Hex-Zeichen, bleiben gültig)
function wlNewRef($d) { $al = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; do { $c = 'WBU'; for ($i = 0; $i < 5; $i++) $c .= $al[random_int(0, strlen($al) - 1)]; } while (array_filter($d, fn($x) => ($x['ref'] ?? '') === $c)); return $c; }
function wlRefShow($c) { return strpos($c, 'WBU') === 0 ? 'WBU-' . substr($c, 3) : $c; }
// Wegwerf-E-Mail-Adressen sperren
const WL_TRASH = ['mailinator.com','guerrillamail.com','guerrillamail.net','guerrillamail.org','sharklasers.com','grr.la','10minutemail.com','10minutemail.net','temp-mail.org','tempmail.com','tempmail.net','temp-mail.io','tempmail.dev','tempmailo.com','tempr.email','discard.email','discardmail.com','dispostable.com','yopmail.com','yopmail.net','yopmail.fr','trashmail.com','trashmail.de','trashmail.net','wegwerfmail.de','wegwerfmail.net','einrot.com','spambog.com','spamgourmet.com','maildrop.cc','mailnesia.com','getnada.com','nada.email','mohmal.com','emailondeck.com','fakeinbox.com','throwawaymail.com','mintemail.com','mytemp.email','tmpmail.org','tmpmail.net','moakt.com','burnermail.io','inboxkitten.com','mailcatch.com','mailpoof.com','spam4.me','byom.de','emailfake.com','fakemail.net','tempinbox.com','minuteinbox.com','dropmail.me','10mail.org','emltmp.com','luxusmail.org','smailpro.com','tempail.com','crazymailing.com','mail.tm','mail.gw','harakirimail.com','33mail.com','anonaddy.me','trash-mail.com','wegwerfemail.de','muellmail.com','sofort-mail.de','spoofmail.de','zehnminutenmail.de','emailtemporanea.net','correotemporal.org','jetable.org','mailinator.net','mailinator2.com'];
function wlTrash($email) { $dom = strtolower(substr(strrchr($email, '@'), 1)); foreach (WL_TRASH as $t) if ($dom === $t || substr($dom, -strlen('.' . $t)) === '.' . $t) return true; return false; }
function wlHash($s) { return substr(hash_hmac('sha256', mb_strtolower(trim($s)), wlSecret()), 0, 24); }
function wlIdHashes($pd) { return ['em' => wlHash($pd['email']), 'ph' => wlHash(preg_replace('/\D/', '', $pd['phone'])), 'pe' => wlHash(preg_replace('/\s+/', ' ', $pd['name']) . '|' . $pd['dob'])]; }
// Konto-Übersicht: Geworbene und Bonus-Liste (Spiele laufen noch im Testmodus → Belohnungen warten)
function wlAccount($d, $r) {
    $codes = array_filter([$r['ref'] ?? '', $r['refOld'] ?? '']);
    $team = []; foreach ($d as $x) if (!empty($x['refBy']) && in_array($x['refBy'], $codes, true)) $team[] = ['fighter' => $x['fighter'], 'created' => $x['created'], 'ok' => !empty($x['mailOk']), 'spent' => round((float)($x['spent'] ?? 0), 2), 'rew' => !empty($x['refPaid'])];
    $bonus = $r['bonus'] ?? []; $free = 0; $wait = 0; foreach ($bonus as $b) { if (($b['st'] ?? '') === 'ok') $free += $b['n']; else $wait += $b['n']; }
    return ['code' => wlRefShow($r['ref'] ?? ''), 'team' => $team, 'bonus' => $bonus, 'free' => $free, 'wait' => $wait, 'games' => (int)($r['games'] ?? 0)];
}
function wlSecret() { return hash('sha256', wlKey() . 'wl-token'); }
function wlTok($wallet) { $t = time(); return $wallet . '.' . $t . '.' . substr(hash_hmac('sha256', "$wallet|$t", wlSecret()), 0, 32); }
function wlAuth($tok) {
    $p = explode('.', (string)$tok); if (count($p) !== 3) fail('Please connect your wallet again', 401);
    [$w, $t, $h] = $p; if (time() - (int)$t > 30 * 86400 || !hash_equals(substr(hash_hmac('sha256', "$w|$t", wlSecret()), 0, 32), $h)) fail('Please connect your wallet again', 401);
    return $w;
}
function wlPublic($r) { return ['id' => $r['id'], 'wallet' => $r['wallet'], 'fighter' => $r['fighter'], 'klassen' => $r['klassen'], 'sport' => $r['sport'] ?? 'pro', 'ref' => $r['ref'], 'refs' => $r['refs'] ?? 0, 'ok' => !empty($r['mailOk']), 'blocked' => !empty($r['blocked']), 'created' => $r['created']]; }
const WL_KL = ['Heavyweight','Bridgerweight','Cruiserweight','Light Heavyweight','Super Middleweight','Middleweight','Super Welterweight','Welterweight','Super Lightweight','Lightweight','Super Featherweight','Featherweight','Super Bantamweight','Bantamweight','Super Flyweight','Flyweight','Light Flyweight','Minimumweight'];
function wlMail($to, $lang, $subj, $body) {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $hdr = "From: WBU Coin <noreply@wbu-boxing.com>\r\nReply-To: info@wbu-boxing.com\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subj) . '?=', $body . "\n\n— World Boxing Union · www.wbu-boxing.com/coin\nWBU never asks you to send coins to a private wallet.", $hdr);
}
function wlConfirmMail($r, $pd) {
    $sig = substr(hash_hmac('sha256', 'ok|' . $r['id'], wlSecret()), 0, 24);
    $url = 'https://www.wbu-boxing.com/scorecard/api.php?a=wl_ok&id=' . $r['id'] . '&s=' . $sig;
    $de = ($r['lang'] ?? 'en') === 'de';
    wlMail($pd['email'] ?? '', $r['lang'] ?? 'en', $de ? 'WBU Coin – bitte E-Mail bestätigen' : 'WBU Coin – please confirm your e-mail',
        ($de ? "Hallo {$pd['name']},\n\ndanke für deine Vormerkung zum WBU-Coin-Presale als „{$r['fighter']}“.\nBitte bestätige deine E-Mail-Adresse mit diesem Link:\n\n$url\n\nDein Werbe-Code: " . wlRefShow($r['ref']) . "\nDein Empfehlungslink: https://www.wbu-boxing.com/coin/?ref={$r['ref']}"
             : "Hi {$pd['name']},\n\nthank you for registering for the WBU Coin presale as \"{$r['fighter']}\".\nPlease confirm your e-mail address with this link:\n\n$url\n\nYour referral code: " . wlRefShow($r['ref']) . "\nYour referral link: https://www.wbu-boxing.com/coin/?ref={$r['ref']}"));
}

function withNews($fn, $write = false) {
    $h = fopen(newsFile(), 'c+'); if (!$h) fail('Speicherfehler', 500);
    flock($h, $write ? LOCK_EX : LOCK_SH);
    $n = json_decode(stream_get_contents($h), true); if (!is_array($n)) $n = [];
    $res = $fn($n);
    if ($write) { ftruncate($h, 0); rewind($h); fwrite($h, json_encode($n, JSON_UNESCAPED_UNICODE)); fflush($h); }
    flock($h, LOCK_UN); fclose($h);
    return $res;
}
/** Darf dieses Konto Berichte schreiben? (WBU-Superadmin immer, sonst nur mit Freigabe) */
function newsStatus($me) {
    if (!$me || ($me['email'] ?? '') === '__veranstalter__') return 'none';
    if (isSuper($me)) return 'ok';
    $c = json_decode((string)@file_get_contents(clubsFile()), true) ?: [];
    return $c[$me['email']]['news'] ?? 'none';
}
function newsPublic($p) { return ['id' => $p['id'], 'd' => $p['d'], 't' => $p['t'], 'x' => $p['x'], 'n' => count($p['img'] ?? []), 'by' => $p['by'] ?? '', 'fb' => !empty($p['fb']), 'tr' => (object)($p['tr'] ?? [])]; }
// Automatische Übersetzung (Google-Übersetzer, frei zugängliche Schnittstelle) – für Berichte der Admins
function gTrPart($q, $tl, $sl) {
    $c = curl_init('https://translate.googleapis.com/translate_a/single?client=gtx&dt=t&sl=' . $sl . '&tl=' . $tl);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['q' => $q]), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
    $r = json_decode((string)curl_exec($c), true); curl_close($c);
    if (!is_array($r) || !is_array($r[0] ?? null)) return null;
    $o = ''; foreach ($r[0] as $seg) $o .= $seg[0] ?? '';
    return ['t' => $o, 'src' => is_string($r[2] ?? null) ? $r[2] : ''];
}
function gTr($text, $tl, $sl = 'auto') {
    $text = (string)$text; if (trim($text) === '') return ['t' => $text, 'src' => ''];
    $teile = []; $buf = '';
    foreach (preg_split('/(\n)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $z) {
        if (mb_strlen($buf . $z) > 3500 && $buf !== '') { $teile[] = $buf; $buf = ''; }
        $buf .= $z;
    }
    if ($buf !== '') $teile[] = $buf;
    $out = ''; $src = '';
    foreach ($teile as $q) { $r = gTrPart($q, $tl, $sl); if (!$r) return null; $out .= $r['t']; if (!$src) $src = $r['src']; }
    return ['t' => $out, 'src' => $src];
}
function newsAutoTr($t, $x) {
    $d = gTr($t . "\n" . mb_substr($x, 0, 400), 'en'); if (!$d) return null;
    $src = substr(strtolower($d['src'] ?: 'en'), 0, 2); $o = [];
    foreach (['en','de','es','fr','ru'] as $l) {
        if ($l === $src) continue;
        $a = gTr($t, $l, $src); $b = gTr($x, $l, $src);
        if ($a && $b) $o[$l] = ['t' => txt($a['t'], 160), 'x' => mb_substr(trim($b['t']), 0, 20000)];
    }
    return $o;
}
function newsTr($v) { $o = []; foreach (['en','de','es','fr','ru'] as $l) { $e = $v[$l] ?? null; if (is_array($e) && trim((string)($e['t'] ?? '')) !== '') $o[$l] = ['t' => txt($e['t'], 160), 'x' => mb_substr(trim((string)($e['x'] ?? '')), 0, 20000)]; } return $o; }
function newsImgUrl($id, $i) { return 'https://www.wbu-boxing.com/scorecard/api.php?a=n_img&id=' . $id . '&i=' . $i; }
function fbHttp($method, $path, $params) {
    $url = 'https://graph.facebook.com/v24.0/' . ltrim($path, '/');
    $c = curl_init();
    if ($method === 'GET') { curl_setopt($c, CURLOPT_URL, $url . '?' . http_build_query($params)); }
    else { curl_setopt_array($c, [CURLOPT_URL => $url, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($params)]); }
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    $r = json_decode((string)curl_exec($c), true); curl_close($c);
    if (!is_array($r)) return ['error' => ['message' => 'Facebook nicht erreichbar']];
    return $r;
}
/** Bericht auf der Facebook-Seite veröffentlichen – gibt Facebook-ID oder Fehlertext zurück */
function fbPublish($p) {
    $fb = json_decode((string)@file_get_contents(fbFile()), true);
    if (!is_array($fb) || empty($fb['page']) || empty($fb['tok'])) return ['err' => 'Facebook ist noch nicht verbunden'];
    $en = $p['tr']['en'] ?? ['t' => $p['t'], 'x' => $p['x']];   // Facebook immer Englisch, wenn vorhanden
    $msg = trim($en['t'] . "\n\n" . $en['x']) . "\n\nhttps://www.wbu-boxing.com/#news/" . $p['id'];
    $n = count($p['img'] ?? []);
    if ($n === 0) $r = fbHttp('POST', $fb['page'] . '/feed', ['message' => $msg, 'access_token' => $fb['tok']]);
    elseif ($n === 1) $r = fbHttp('POST', $fb['page'] . '/photos', ['url' => newsImgUrl($p['id'], 0), 'caption' => $msg, 'access_token' => $fb['tok']]);
    else {
        $media = [];
        for ($i = 0; $i < min($n, 10); $i++) {
            $u = fbHttp('POST', $fb['page'] . '/photos', ['url' => newsImgUrl($p['id'], $i), 'published' => 'false', 'access_token' => $fb['tok']]);
            if (!empty($u['id'])) $media['attached_media[' . count($media) . ']'] = json_encode(['media_fbid' => $u['id']]);
            elseif (!empty($u['error'])) return ['err' => 'Facebook: ' . ($u['error']['message'] ?? 'Fehler')];
        }
        $r = fbHttp('POST', $fb['page'] . '/feed', ['message' => $msg, 'access_token' => $fb['tok']] + $media);
    }
    if (!empty($r['error'])) return ['err' => 'Facebook: ' . ($r['error']['message'] ?? 'Fehler')];
    return ['id' => $r['post_id'] ?? ($r['id'] ?? '')];
}

// Geänderten Bericht auch auf Facebook ändern: Text direkt; geänderte Bilder → alter Beitrag weg, neu gepostet
function fbUpdate($p, $imgNeu) {
    $fb = json_decode((string)@file_get_contents(fbFile()), true);
    if (!is_array($fb) || empty($fb['tok']) || empty($p['fb'])) return ['err' => 'Facebook ist noch nicht verbunden'];
    if ($imgNeu) {
        fbHttp('POST', $p['fb'], ['method' => 'delete', 'access_token' => $fb['tok']]);
        return fbPublish($p);
    }
    $en = $p['tr']['en'] ?? ['t' => $p['t'], 'x' => $p['x']];
    $msg = trim($en['t'] . "\n\n" . $en['x']) . "\n\nhttps://www.wbu-boxing.com/#news/" . $p['id'];
    $r = fbHttp('POST', $p['fb'], ['message' => $msg, 'access_token' => $fb['tok']]);
    if (!empty($r['error'])) return ['err' => 'Facebook: ' . ($r['error']['message'] ?? 'Fehler')];
    return ['id' => $p['fb']];
}

// ===================== INSTAGRAM (über die verbundene Facebook-Seite) =====================
// Nur Berichte MIT Bild gehen auf Instagram (Instagram erlaubt keine reinen Text-Beiträge).
function igBild($f) {   // Seitenverhältnis auf 4:5 … 1,91:1 bringen (schwarz auffüllen), sonst lehnt Instagram ab
    $g = $f . '.ig.jpg'; if (file_exists($g) && filemtime($g) >= filemtime($f)) return $g;
    $im = @imagecreatefromjpeg($f); if (!$im) return $f;
    $w = imagesx($im); $h = imagesy($im); $r = $w / max(1, $h);
    if ($r >= 0.8 && $r <= 1.91) { imagedestroy($im); return $f; }
    if ($r < 0.8) { $nw = (int)ceil($h * 0.8); $nh = $h; } else { $nw = $w; $nh = (int)ceil($w / 1.91); }
    $c = imagecreatetruecolor($nw, $nh); imagefill($c, 0, 0, imagecolorallocate($c, 0, 0, 0));
    imagecopy($c, $im, (int)(($nw - $w) / 2), (int)(($nh - $h) / 2), 0, 0, $w, $h);
    imagejpeg($c, $g, 90); imagedestroy($c); imagedestroy($im); return $g;
}
function igKonto($fb, $neu = false) {   // Instagram-Business-Konto der Facebook-Seite suchen (wird gemerkt)
    if (!$neu && !empty($fb['ig'])) return $fb;
    $r = fbHttp('GET', $fb['page'], ['fields' => 'instagram_business_account{id,username}', 'access_token' => $fb['tok']]);
    $fb['ig'] = $r['instagram_business_account']['id'] ?? ''; $fb['igName'] = $r['instagram_business_account']['username'] ?? '';
    $fb['igErr'] = !empty($r['error']) ? ($r['error']['message'] ?? 'Fehler') : ($fb['ig'] ? '' : 'Mit der Facebook-Seite ist kein Instagram-Business-Konto verknüpft');
    @file_put_contents(fbFile(), json_encode($fb)); return $fb;
}
function igWarte($id, $tok) { for ($k = 0; $k < 15; $k++) { $s = fbHttp('GET', $id, ['fields' => 'status_code', 'access_token' => $tok]); $c = $s['status_code'] ?? ''; if ($c === 'FINISHED') return true; if ($c === 'ERROR' || $c === 'EXPIRED') return false; sleep(2); } return false; }
function igPublish($p) {
    $n = count($p['img'] ?? []); if ($n === 0) return ['err' => ''];   // ohne Bild: nicht auf Instagram
    $fb = json_decode((string)@file_get_contents(fbFile()), true);
    if (!is_array($fb) || empty($fb['tok'])) return ['err' => 'Facebook/Instagram ist noch nicht verbunden'];
    $fb = igKonto($fb); if (empty($fb['ig'])) return ['err' => 'Instagram: ' . ($fb['igErr'] ?: 'nicht verknüpft')];
    $en = $p['tr']['en'] ?? ['t' => $p['t'], 'x' => $p['x']];
    $cap = mb_substr(trim($en['t'] . "\n\n" . $en['x']), 0, 2100) . "\n\nwww.wbu-boxing.com";
    $url = function ($i) use ($p) { return newsImgUrl($p['id'], $i) . '&ig=1'; };
    $ig = $fb['ig']; $tk = $fb['tok'];
    if ($n === 1) $c = fbHttp('POST', "$ig/media", ['image_url' => $url(0), 'caption' => $cap, 'access_token' => $tk]);
    else {
        $kids = [];
        for ($i = 0; $i < min($n, 10); $i++) {
            $k = fbHttp('POST', "$ig/media", ['image_url' => $url($i), 'is_carousel_item' => 'true', 'access_token' => $tk]);
            if (empty($k['id'])) return ['err' => 'Instagram: ' . ($k['error']['message'] ?? 'Bild abgelehnt')];
            $kids[] = $k['id'];
        }
        foreach ($kids as $k) igWarte($k, $tk);
        $c = fbHttp('POST', "$ig/media", ['media_type' => 'CAROUSEL', 'children' => implode(',', $kids), 'caption' => $cap, 'access_token' => $tk]);
    }
    if (empty($c['id'])) return ['err' => 'Instagram: ' . ($c['error']['message'] ?? 'Fehler')];
    igWarte($c['id'], $tk);
    $r = fbHttp('POST', "$ig/media_publish", ['creation_id' => $c['id'], 'access_token' => $tk]);
    if (empty($r['id'])) return ['err' => 'Instagram: ' . ($r['error']['message'] ?? 'Fehler')];
    return ['id' => $r['id']];
}

function newsSecret() { global $DIR; $f = "$DIR/news.key"; if (!file_exists($f)) file_put_contents($f, bin2hex(random_bytes(32))); return trim((string)file_get_contents($f)); }
function newsOkSig($em) { return hash_hmac('sha256', 'news-ok|' . mb_strtolower($em), newsSecret()); }
/** Facebook-Beiträge der Seite als Berichte übernehmen (Bilder werden auf den eigenen Server kopiert) */
function fbImport($n) {
    $fb = json_decode((string)@file_get_contents(fbFile()), true);
    if (!is_array($fb) || empty($fb['tok'])) fail('Facebook ist noch nicht verbunden');
    $r = fbHttp('GET', $fb['page'] . '/posts', ['access_token' => $fb['tok'], 'limit' => $n,
        'fields' => 'id,message,created_time,full_picture,attachments{media,subattachments{media}}']);
    if (!empty($r['error'])) fail('Facebook: ' . ($r['error']['message'] ?? 'Fehler'));
    $neu = 0;
    foreach (array_reverse((array)($r['data'] ?? [])) as $po) {
        $msg = trim((string)($po['message'] ?? ''));
        $urls = [];
        foreach ((array)($po['attachments']['data'] ?? []) as $at) {
            foreach ((array)($at['subattachments']['data'] ?? []) as $sa) if (!empty($sa['media']['image']['src'])) $urls[] = $sa['media']['image']['src'];
            if (!$urls && !empty($at['media']['image']['src'])) $urls[] = $at['media']['image']['src'];
        }
        if (!$urls && !empty($po['full_picture'])) $urls[] = $po['full_picture'];
        if ($msg === '' && !$urls) continue;
        $exists = withNews(function (&$all) use ($po) { foreach ($all as $q) if (($q['fb'] ?? '') === $po['id']) return true; return false; });
        if ($exists) continue;
        $bilder = [];
        foreach (array_slice($urls, 0, 20) as $u) {
            $c = curl_init($u); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 40]);
            $d = curl_exec($c); curl_close($c);
            if (is_string($d) && strlen($d) > 500) {
                if (strncmp($d, "\xFF\xD8", 2) !== 0 && function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($d))) { ob_start(); imagejpeg($im, null, 85); $d = ob_get_clean(); imagedestroy($im); }
                if (strncmp($d, "\xFF\xD8", 2) === 0) $bilder[] = $d;
            }
        }
        $zeilen = preg_split('/\R/u', $msg, 2);
        $titel = mb_substr(trim($zeilen[0] ?? ''), 0, 120);
        if ($titel === '') $titel = 'Bericht vom ' . date('d.m.Y', strtotime((string)($po['created_time'] ?? 'now')) ?: time());
        $text = trim($zeilen[1] ?? '');
        if (mb_strlen($zeilen[0] ?? '') > 120) { $titel = mb_substr($zeilen[0], 0, 117) . ' …'; $text = $msg; }
        $ts = strtotime((string)($po['created_time'] ?? '')) ?: time();
        withNews(function (&$all) use ($po, $titel, $text, $bilder, $ts) {
            $id = bin2hex(random_bytes(6)); $dir = newsDir(); $img = [];
            foreach ($bilder as $k => $d) { file_put_contents("$dir/$id-$k.jpg", $d); $img[] = 1; }
            $all[] = ['id' => $id, 'ts' => $ts, 'd' => date('Y-m-d', $ts), 'em' => '__facebook__', 'by' => 'WBU', 'img' => $img, 'fb' => $po['id'], 't' => $titel, 'x' => $text, 'upd' => time()];
        }, true);
        $neu++;
    }
    return $neu;
}


// ---- Einmalig (31.12.2026): Neujahrsgruß des Präsidenten als WBU-News-Bericht (Webseite, dann wie immer Facebook/Instagram) ----
function newsNeujahr2027() {
    global $DIR; $bild = dirname(__DIR__) . '/start/img/news-2026-12-31-neujahr.jpg'; if (!is_file($bild)) return;
    $h = @fopen("$DIR/news_neujahr2027.done", 'x'); if (!$h) return;   // legt die Marke an – läuft dadurch garantiert nur ein einziges Mal
    ignore_user_abort(true); @set_time_limit(180);
    $p = ['id' => bin2hex(random_bytes(6)), 'ts' => time(), 'd' => date('Y-m-d'), 'em' => '', 'by' => 'Torsten Knille', 'img' => [1], 'fb' => '',
        't' => 'Happy New Year from the World Boxing Union', 'x' => '', 'upd' => time(), 'tr' => [
            'de' => ['t' => 'Ein frohes neues Jahr wünscht die World Boxing Union', 'x' => ''],
            'es' => ['t' => 'La World Boxing Union les desea un feliz Año Nuevo', 'x' => ''],
            'fr' => ['t' => 'La World Boxing Union vous souhaite une bonne année', 'x' => ''],
            'ru' => ['t' => 'World Boxing Union поздравляет с Новым годом', 'x' => '']]];
    if (!copy($bild, newsDir() . "/{$p['id']}-0.jpg")) { fwrite($h, 'Bild fehlt'); fclose($h); return; }
    withNews(function (&$n) use ($p) { $n[] = $p; }, true);
    $log = date('c') . ' ' . $p['id'];
    foreach (['fb' => 'fbPublish', 'ig' => 'igPublish'] as $k => $f) {
        if ($k === 'ig' && empty($p['fb'])) break;
        $r = $f($p); $log .= "\n$k: " . ($r['id'] ?? ($r['err'] ?? ''));
        if (!empty($r['id'])) { $p[$k] = $r['id']; withNews(function (&$n) use ($p, $k) { foreach ($n as &$q) if ($q['id'] === $p['id']) $q[$k] = $p[$k]; }, true); }
    }
    fwrite($h, $log); fclose($h);
}

// ---- Einmalig (20.11.2026): YouTube-Livestream für die Galas in Dillingen am 20. und 21.11. eintragen ----
function migYtDillingen() {
    global $DIR; $mark = "$DIR/mig_yt_dillingen.done"; if (file_exists($mark)) return;
    $yt = 'https://www.youtube.com/live/ji3uDNzOr6Y'; $tage = ['2026-11-20', '2026-11-21']; $log = [];
    $passt = function ($e) use ($tage) { $t = mb_strtolower(($e['ort'] ?? '') . ' ' . ($e['name'] ?? ''));
        return in_array(substr((string)($e['date'] ?? ''), 0, 10), $tage, true) && mb_strpos($t, 'dillingen') !== false; };
    $ids = [];
    foreach (glob("$DIR/ws_*.json") as $f) { $h = fopen($f, 'c+'); if (!$h) continue; flock($h, LOCK_EX); $w = json_decode((string)stream_get_contents($h), true);
        if (is_array($w) && !empty($w['ev']) && $passt($w['ev'])) { $w['ev']['yt'] = $yt; $w['ev']['ytAdm'] = 1; $w['mt'] = round(microtime(true) * 1000); $ids[] = $w['ev']['id'];
            ftruncate($h, 0); rewind($h); fwrite($h, json_encode($w, JSON_UNESCAPED_UNICODE)); fflush($h); $log[] = 'ws ' . $w['ev']['id'] . ' ' . ($w['ev']['date'] ?? '') . ' ' . ($w['ev']['ort'] ?? ''); }
        flock($h, LOCK_UN); fclose($h); }
    foreach (glob("$DIR/lv_*.json") as $f) { $h = fopen($f, 'c+'); if (!$h) continue; flock($h, LOCK_EX); $l = json_decode((string)stream_get_contents($h), true);
        if (is_array($l) && is_array($l['snap'] ?? null) && (in_array($l['snap']['eid'] ?? '', $ids, true) || $passt($l['snap']))) { $l['snap']['yt'] = $yt; $l['updated'] = time();
            ftruncate($h, 0); rewind($h); fwrite($h, json_encode($l, JSON_UNESCAPED_UNICODE)); fflush($h); $log[] = 'lv ' . basename($f); }
        flock($h, LOCK_UN); fclose($h); }
    @file_put_contents($mark, date('c') . "\n" . implode("\n", $log));
}
migYtDillingen();
// Ergebnis-Zettel: jede Datei an die KI geben – Fotos und PDF direkt, Excel/Word/CSV/Text als ausgelesener Text
function scDocBlock($media, $data, $name) {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (in_array($media, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $media, 'data' => $data]];
    if ($media === 'application/pdf' || $ext === 'pdf') return ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => $data]];
    $bin = base64_decode($data, true); if ($bin === false || $bin === '') fail('Die Datei konnte nicht gelesen werden.');
    $txt = '';
    if (substr($bin, 0, 2) === 'PK' && class_exists('ZipArchive')) {          // xlsx, xlsm, ods, docx, odt, pptx …
        $tmp = tempnam(sys_get_temp_dir(), 'sc'); file_put_contents($tmp, $bin); $z = new ZipArchive();
        if ($z->open($tmp) === true) {
            $ss = [];
            if (($x = $z->getFromName('xl/sharedStrings.xml')) !== false && preg_match_all('#<si>(.*?)</si>#s', $x, $m)) foreach ($m[1] as $si) $ss[] = html_entity_decode(strip_tags($si), ENT_QUOTES | ENT_XML1, 'UTF-8');
            for ($i = 0; $i < $z->numFiles; $i++) { $n = $z->getNameIndex($i);
                if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $n)) {          // Excel: Zeile für Zeile, Zellen mit „ | “
                    $x = $z->getFromIndex($i); $txt .= "\n--- Tabelle " . basename($n, '.xml') . " ---\n";
                    if (preg_match_all('#<row[^>]*>(.*?)</row>#s', $x, $rows)) foreach ($rows[1] as $row) { $cells = [];
                        if (preg_match_all('#<c([^>]*?)(?:/>|>(.*?)</c>)#s', $row, $cs, PREG_SET_ORDER)) foreach ($cs as $c) {
                            $v = ''; if (isset($c[2]) && preg_match('#<v>(.*?)</v>#s', $c[2], $vv)) $v = $vv[1]; elseif (isset($c[2]) && preg_match('#<t[^>]*>(.*?)</t>#s', $c[2], $vv)) $v = $vv[1];
                            if (strpos($c[1], 't="s"') !== false && $v !== '') $v = $ss[(int)$v] ?? '';
                            $cells[] = html_entity_decode(strip_tags($v), ENT_QUOTES | ENT_XML1, 'UTF-8'); }
                        if (trim(implode('', $cells)) !== '') $txt .= implode(' | ', $cells) . "\n"; }
                } elseif (preg_match('#^(word/document\.xml|content\.xml|ppt/slides/slide\d+\.xml)$#', $n)) {   // Word, OpenOffice, PowerPoint
                    $x = preg_replace('#</(w:p|text:p|text:h|a:p|table:table-row)>#', "\n", $z->getFromIndex($i));
                    $x = preg_replace('#</(w:tc|table:table-cell)>#', ' | ', $x);
                    $txt .= html_entity_decode(strip_tags($x), ENT_QUOTES | ENT_XML1, 'UTF-8') . "\n"; } }
            $z->close(); }
        @unlink($tmp);
    }
    if (trim($txt) === '') {
        if (mb_check_encoding($bin, 'UTF-8') && !preg_match('/[\x00-\x08\x0E-\x1F]/', substr($bin, 0, 4000))) $txt = $bin;   // CSV, TXT, HTML, JSON …
        else {   // alte Excel-/Word-Dateien (xls/doc): lesbare Textstücke herausholen
            $u = @mb_convert_encoding($bin, 'UTF-8', 'UTF-16LE'); $parts = [];
            foreach ([$u, @mb_convert_encoding($bin, 'UTF-8', 'Windows-1252')] as $s) if (preg_match_all('/[\p{L}\p{N}][\p{L}\p{N} .,:;\/\-()+]{2,}/u', (string)$s, $m)) $parts = array_merge($parts, $m[0]);
            $txt = implode("\n", array_unique($parts)); }
    }
    $txt = trim($txt); if ($txt === '') fail('In dieser Datei wurde kein lesbarer Inhalt gefunden – bitte als Foto, PDF oder Excel schicken.');
    return ['type' => 'text', 'text' => "Inhalt der Datei „" . $name . "“:\n" . mb_substr($txt, 0, 150000)];
}

// Einmalig: das alte gemeinsame Recht „trainer“ (galt für Boxen UND K1) in getrennte Rechte aufteilen –
// nach Kursanmeldung bzw. Prüfung. Ohne Hinweis bleibt „trainer“ stehen (schaltet nichts mehr frei) und wird in der Benutzerliste zum Zuordnen angezeigt.
if (file_exists(clubsFile()) && !file_exists(ausDir() . '/mig_trainer_rechte.done')) {
    withClubs(function (&$c) { foreach ($c as $em => &$x) { if (!is_array($x)) continue;
        $rt = (array)($x['rights'] ?? []); if (!in_array('trainer', $rt, true)) continue;
        $S = []; foreach (['boxen' => 'trainer_boxen', 'k1' => 'trainer_k1'] as $k => $r) if (isset($x['apply'][$k]) || !empty($x['aus'][$k]['passed']) || !empty($x['aus'][$k]['tries'])) $S[] = $r;
        if (!$S) continue;
        $g = (int)($x['granted']['trainer'] ?? 0); $ps = (int)($x['passed']['trainer'] ?? 0);
        foreach ($S as $r) { $rt[] = $r; if ($g) $x['granted'][$r] = $x['granted'][$r] ?? $g; }
        foreach (['boxen' => 'trainer_boxen', 'k1' => 'trainer_k1'] as $k => $r) if (!empty($x['aus'][$k]['passed'])) $x['passed'][$r] = (int)$x['aus'][$k]['passed'];
        unset($x['passed']['trainer']); $x['rights'] = array_values(array_unique(array_diff($rt, ['trainer']))); } unset($x); }, true);
    @file_put_contents(ausDir() . '/mig_trainer_rechte.done', date('c'));
}
switch ($a) {

case 'events':
    $list = [];
    foreach (glob("$DIR/ev_*.json") as $f) {
        $ev = json_decode(@file_get_contents($f), true);
        if (!is_array($ev)) continue;
        if (time() - ($ev['created'] ?? 0) > 48 * 3600) continue; // nur aktuelle (letzte 2 Tage)
        $list[] = ['id' => $ev['id'], 'name' => $ev['name'], 'ort' => $ev['ort'], 'date' => $ev['date'],
                   'sup' => $ev['sup'], 'pin' => ($ev['pin'] ?? '') !== '', 'created' => $ev['created']];
    }
    usort($list, function ($x, $y) { return $y['created'] - $x['created']; });
    out(['ok' => true, 'events' => $list]);

case 'join':     // Punktrichter: nur mit der PIN vom Supervisor – kommt direkt in die richtige Veranstaltung (keine Liste)
    $pin = preg_replace('/\D/', '', (string)($in['pin'] ?? ''));
    if (strlen($pin) < 4) fail('Bitte die PIN vom Supervisor eingeben (4 Ziffern)');
    $best = null;
    foreach (glob("$DIR/ev_*.json") as $f) { $o = json_decode((string)@file_get_contents($f), true);
        if (is_array($o) && time() - ($o['created'] ?? 0) <= 48 * 3600 && ($o['pin'] ?? '') === $pin && (!$best || $o['created'] > $best['created'])) $best = $o; }
    if (!$best) fail('Keine Veranstaltung mit dieser PIN gefunden – bitte die PIN beim Supervisor erfragen');
    out(['ok' => true, 'id' => $best['id'], 'name' => $best['name'], 'ort' => $best['ort'], 'date' => $best['date']]);

case 'auth':
    // Passwort prüfen, wenn eine bestehende Veranstaltung weitergeführt wird
    if (!hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')))) fail('Falsches Supervisor-Passwort', 403);
    out(['ok' => true]);

case 'create':
    if (!hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')))) fail('Falsches Supervisor-Passwort', 403);
    $id = bin2hex(random_bytes(8));
    $key = bin2hex(random_bytes(12));
    $pin = preg_replace('/\D/', '', (string)($in['pin'] ?? ''));
    if (strlen($pin) < 4) fail('Bitte eine PIN mit 4 Ziffern für die Punktrichter festlegen');
    foreach (glob("$DIR/ev_*.json") as $f) { $o = json_decode((string)@file_get_contents($f), true);   // PIN darf gerade nicht doppelt vergeben sein
        if (is_array($o) && time() - ($o['created'] ?? 0) <= 48 * 3600 && ($o['pin'] ?? '') === mb_substr($pin, 0, 8)) fail('Diese PIN ist gerade schon bei einer anderen Veranstaltung vergeben – bitte eine andere PIN wählen'); }
    $ev = ['id' => $id, 'key' => $key, 'name' => txt($in['name'] ?? ''), 'ort' => txt($in['ort'] ?? ''),
           'date' => txt($in['date'] ?? '', 20), 'sup' => txt($in['sup'] ?? ''), 'pin' => mb_substr($pin, 0, 8),
           'created' => time(), 'cards' => new stdClass(), 'msgs' => [], 'seen' => new stdClass(),
           'lid' => preg_match('/^[a-f0-9]{16}$/', (string)($in['lid'] ?? '')) ? $in['lid'] : '', 'cur' => null];
    if (file_put_contents(evfile($id), json_encode($ev, JSON_UNESCAPED_UNICODE)) === false) fail('Speicherfehler – Schreibrechte für den Ordner „daten“ prüfen', 500);
    out(['ok' => true, 'id' => $id, 'key' => $key]);

case 'push':
    $item = $in['item'] ?? null;
    if (!is_array($item) || empty($item['id'])) fail('Leere Sendung');
    withEvent($in['ev'] ?? '', function (&$ev) use ($in, $item) {
        $isSup = ($in['key'] ?? '') !== '' && hash_equals($ev['key'], (string)$in['key']);
        if (!$isSup && !pinOk($ev, $in['pin'] ?? '')) fail('Falsche PIN', 403);
        $item['srv'] = round(microtime(true) * 1000);
        if (($item['t'] ?? '') === 'cur') {            // Supervisor: aktueller Kampf (Namen für die Punktrichter)
            if (!$isSup) fail('Nicht berechtigt', 403);
            $ev['cur'] = ['no' => (int)($item['no'] ?? 0), 'kl' => txt($item['kl'] ?? ''), 'red' => txt($item['red'] ?? ''), 'blue' => txt($item['blue'] ?? ''),
                          'rc' => txt($item['rc'] ?? ''), 'bc' => txt($item['bc'] ?? '')];
            if (is_array($item['rst'] ?? null)) $ev['cur']['rst'] = ['no' => (int)($item['rst']['no'] ?? 0), 'ts' => (int)($item['rst']['ts'] ?? 0),   // Supervisor hat einen Kampf zurückgesetzt
                'ids' => array_slice(array_map(function ($x) { return txt($x, 40); }, (array)($item['rst']['ids'] ?? [])), 0, 20)];
            return;
        }
        if (($item['t'] ?? '') === 'res') {            // Supervisor: Ergebnis zurück an WBU Sports
            if (!$isSup) fail('Nicht berechtigt', 403);
            if (empty($ev['lid'])) return;
            $mid = txt($item['mid'] ?? '', 40); $res = is_array($item['res'] ?? null) ? $item['res'] : null;
            withLive($ev['lid'], function (&$l) use ($mid, $res) {
                $r = (array)$l['results'];
                if ($res === null) unset($r[$mid]);
                else $r[$mid] = ['k' => txt($res['k'] ?? '', 8), 'w' => in_array($res['w'] ?? null, ['R', 'B'], true) ? $res['w'] : null,
                                 'r' => isset($res['r']) ? (int)$res['r'] : null, 't' => txt($res['t'] ?? '', 10), 'ts' => (int)($res['ts'] ?? 0), 'by' => txt($res['by'] ?? '')];
                $l['results'] = (object)$r;
            }, true);
            return;
        }
        if (($item['t'] ?? '') === 'msg') {
            if (($item['from'] ?? '') === 'sup' && !$isSup) fail('Nicht berechtigt', 403);
            if (!$isSup) $item['from'] = 'judge';
            $item['text'] = txt($item['text'] ?? '', 500);
            foreach ($ev['msgs'] as $m) if ($m['id'] === $item['id']) return;
            $ev['msgs'][] = $item;
            if (count($ev['msgs']) > 600) $ev['msgs'] = array_slice($ev['msgs'], -600);
        } else {
            $cards = (array)$ev['cards'];
            $old = $cards[$item['id']] ?? null;
            if ($old && ($old['rev'] ?? 0) > ($item['rev'] ?? 0)) return; // ältere Fassung ignorieren
            $cards[$item['id']] = $item;
            if (count($cards) > 400) $cards = array_slice($cards, -400, null, true);
            $ev['cards'] = $cards;
            $seen = (array)$ev['seen'];
            $seen[txt($item['judge'] ?? '')] = time();
            $ev['seen'] = $seen;
        }
    }, true);
    out(['ok' => true]);

case 'sup_pull':
    $r = withEvent($in['ev'] ?? '', function (&$ev) use ($in) {
        if (!hash_equals($ev['key'], (string)($in['key'] ?? ''))) fail('Nicht berechtigt', 403);
        $active = 0; $names = [];
        foreach ((array)$ev['seen'] as $j => $t) if (time() - $t < 20) { $active++; $names[] = (string)$j; }
        $live = !empty($ev['lid']) ? liveRows($ev['lid']) : null;
        if (!empty($ev['lid'])) supTouch($ev['lid']);
        return ['cards' => array_values((array)$ev['cards']), 'msgs' => $ev['msgs'], 'judges' => $active, 'jnames' => $names, 'live' => $live];
    });
    out(['ok' => true] + $r);

case 'judge_pull':
    $judge = txt($in['judge'] ?? '');
    $r = withEvent($in['ev'] ?? '', function (&$ev) use ($in, $judge) {
        if (!pinOk($ev, $in['pin'] ?? '')) fail('Falsche PIN', 403);
        $seen = (array)$ev['seen'];
        $seen[$judge] = time();
        $ev['seen'] = $seen;
        $msgs = array_values(array_filter($ev['msgs'], function ($m) use ($judge) { return ($m['judge'] ?? '') === $judge; }));
        return ['msgs' => $msgs, 'name' => $ev['name'], 'sup' => $ev['sup'], 'cur' => $ev['cur'] ?? null];
    }, true);
    out(['ok' => true] + $r);

case 't_publish':
    $m = $in['t'] ?? [];
    if (!is_array($m)) fail('Angaben fehlen');
    if (!empty($in['tid']) && file_exists(tufile($in['tid']))) {
        withTurnier($in['tid'], function (&$t) use ($in, $m) {
            if (!tKeyOk($t, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
            tMeta($t, $m);
        }, true);
        out(['ok' => true, 'tid' => $in['tid'], 'key' => $in['key']]);
    }
    if (!orgPassOk($in['pass'] ?? '')) fail('Falsches Passwort', 403);
    // kein zweites Turnier mit gleichem Namen und Datum
    foreach (glob("$DIR/tu_*.json") as $f) { $o = json_decode((string)@file_get_contents($f), true);
        if (is_array($o) && mb_strtolower(trim($o['name'] ?? '')) === mb_strtolower(trim((string)($m['name'] ?? ''))) && ($o['date'] ?? '') === ($m['date'] ?? ''))
            fail('Dieses Turnier ist schon veröffentlicht (gleicher Name und Datum). Unter „Auf dem Server veröffentlicht“ kannst du das alte löschen.', 409); }
    $own = clubByToken($in['tok'] ?? '');
    $t = ['id' => bin2hex(random_bytes(8)), 'owner' => $own ? $own['email'] : '', 'key' => bin2hex(random_bytes(12)), 'created' => time(), 'regs' => [], 'nextNo' => 1];
    tMeta($t, $m);
    if (file_put_contents(tufile($t['id']), json_encode($t, JSON_UNESCAPED_UNICODE)) === false) fail('Speicherfehler – Schreibrechte für den Ordner „daten“ prüfen', 500);
    neueVeranstaltungMail($in['eid'] ?? ('t' . $t['id']), 'Turnier (Online-Anmeldung)', $t['name'] ?? '', $t['date'] ?? '', $t['ort'] ?? '', 'Anmeldung online: ja', '', $in['tok'] ?? '');
    out(['ok' => true, 'tid' => $t['id'], 'key' => $t['key']]);


case 't_doc':   // Veranstalter lädt Ausschreibung / Ablaufplan / Formulare hoch (oder löscht sie)
    $kind = (string)($in['kind'] ?? '');
    if (!isset(DOC_KINDS[$kind])) fail('Unbekannte Unterlage');
    $r = withTurnier($in['tid'] ?? '', function (&$t) use ($in, $kind) {
        if (!tKeyOk($t, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        $docs = (array)($t['docs'] ?? []);
        foreach (glob(docdir() . "/t_{$t['id']}_{$kind}.*") as $old) @unlink($old);
        if (empty($in['data'])) { unset($docs[$kind]); }
        else {
            [$data, $ext] = decodeFile($in['data'], 15000000);
            file_put_contents(docdir() . "/t_{$t['id']}_{$kind}.$ext", $data);
            $docs[$kind] = ['name' => txt($in['name'] ?? DOC_KINDS[$kind], 120), 'ext' => $ext, 'size' => strlen($data), 'at' => time()];
        }
        $t['docs'] = (object)$docs;
        return ['docs' => $t['docs']];
    }, true);
    out(['ok' => true] + $r);

case 't_docget':   // Plakat, Ausschreibung und Ablaufplan öffentlich; Formulare mit Login
    $tid = (string)($_GET['tid'] ?? $in['tid'] ?? ''); $kind = (string)($_GET['kind'] ?? $in['kind'] ?? '');
    if (!in_array($kind, ['plakat', 'aus', 'ablauf'], true)) needLogin((string)($_GET['tok'] ?? $in['tok'] ?? ''));
    if (!isset(DOC_KINDS[$kind])) fail('Unbekannte Unterlage');
    $t = json_decode((string)@file_get_contents(tufile($tid)), true);
    $d = $t['docs'][$kind] ?? null;
    if (!$d) fail('Nicht vorhanden', 404);
    sendFile(docdir() . "/t_{$tid}_{$kind}.{$d['ext']}", $d['ext'], $d['name']);

case 't_regdoc':   // Veranstalter: hochgeladene Erklärung eines Sportlers ansehen
    $tid = (string)($_GET['tid'] ?? ''); $rid = (string)($_GET['rid'] ?? ''); $kind = (string)($_GET['kind'] ?? '');
    $t = json_decode((string)@file_get_contents(tufile($tid)), true);
    if (!is_array($t) || !tKeyOk($t, (string)($_GET['key'] ?? ''))) fail('Nicht berechtigt', 403);
    foreach ($t['regs'] as $x) if ($x['id'] === $rid && $kind === 'foto' && !empty($x['foto']))
        sendFile(docdir() . "/r_{$tid}_{$rid}_foto.{$x['foto']}", $x['foto'], 'foto.' . $x['foto']);
    foreach ($t['regs'] as $x) if ($x['id'] === $rid && !empty($x['docs'][$kind]))
        sendFile(docdir() . "/r_{$tid}_{$rid}_{$kind}.{$x['docs'][$kind]['ext']}", $x['docs'][$kind]['ext'], $x['docs'][$kind]['name']);
    fail('Nicht vorhanden', 404);


case 't_public':   // nur mit Login: Teilnehmer, Kategorien, Clubs (ohne Kontaktdaten)
    $r = withTurnier($in['tid'] ?? '', function (&$t) use ($in) {
        $club = clubByToken($in['tok'] ?? '');
        $full = $club !== null;
        $list = []; $pids = []; $clubs = [];
        foreach ($t['regs'] as $x) {
            if (!regIn($t, $x)) continue;   // nur bezahlte Sportler sind im System
            $pids[mb_strtolower($x['vorname'] . '|' . $x['name'] . '|' . $x['geb'])] = 1; $clubs[mb_strtolower($x['verein'])] = 1;
            if (!$full) continue;   // ohne Login nur die Gesamtzahlen
            $e = ['id' => $x['id'], 'no' => $x['no'], 'nr' => $x['nr'], 'sp' => $x['sp'], 'sex' => $x['sex'], 'klasse' => $x['klasse'],
                  'verein' => $x['verein'], 'land' => $x['land'], 'trainer' => $x['trainer'], 'betreuer' => $x['betreuer'] ?? '',
                  'foto' => !empty($x['foto']), 'pid' => substr(hash('sha256', mb_strtolower($x['vorname'] . '|' . $x['name'] . '|' . $x['geb'])), 0, 12)];
            $e['vorname'] = $x['vorname']; $e['name'] = $x['name']; $e['kg'] = $x['kg']; $e['cm'] = $x['cm'] ?? ''; $e['geb'] = $x['geb'];
            $e['own'] = ($x['club'] ?? '') === $club['email'];
            if ($e['own']) $e['bezahlt'] = regPaid($t, $x);
            $list[] = $e;
        }
        $starts = 0; foreach ($t['regs'] as $x) if (regIn($t, $x)) $starts++;
        if ($full && $club['rolle'] === 'veranstalter') $res['konten'] = kontenZahl();
        return ($res ?? []) + ['regs' => $list, 'full' => $full, 'count' => ['persons' => count($pids), 'starts' => $starts, 'clubs' => count($clubs)]];
    });
    out(['ok' => true] + $r);

case 't_foto':     // mit Login: Foto eines Sportlers
    needLogin((string)($_GET['tok'] ?? ''));
    $tid = (string)($_GET['tid'] ?? ''); $rid = (string)($_GET['rid'] ?? '');
    $t = json_decode((string)@file_get_contents(tufile($tid)), true);
    if (is_array($t)) foreach ($t['regs'] as $x) if ($x['id'] === $rid && !empty($x['foto']) && empty($x['storno']))
        sendFile(docdir() . "/r_{$tid}_{$rid}_foto.{$x['foto']}", $x['foto'], 'foto.' . $x['foto']);
    fail('Kein Foto', 404);



case 'cron':   // vom Cronjob (über update.php): nach Anmeldeschluss Zahlungserinnerung mit Nachfrist verschicken
    if (!is_array($CFG) || empty($CFG['update_key']) || !hash_equals($CFG['update_key'], (string)($_GET['key'] ?? ''))) fail('Nicht berechtigt', 403);
    newsNeujahr2027();
    $sent = 0;
    // Anmeldungen 12 Stunden nach dem ersten Sportler automatisch abschließen: E-Mail mit Zahlungsdaten + Rechnung (PDF)
    foreach (glob("$DIR/tu_*.json") as $f) {
        $t0 = json_decode((string)@file_get_contents($f), true); $due = false;
        foreach ((array)($t0['orders'] ?? []) as $o0) if (ostat($o0) === 'cart' && (int)($o0['created'] ?? 0) <= time() - 12 * 3600) $due = true;
        if (!$due) continue;
        $sent += withTurnier(substr(basename($f, '.json'), 3), function (&$t) {
            $n = 0;
            foreach ($t['orders'] as $k => $o0) {
                if (ostat($o0) !== 'cart' || (int)($o0['created'] ?? 0) > time() - 12 * 3600) continue;
                if (orderTotal($t, $o0['id']) <= 0) continue;
                $o = &$t['orders'][$k]; orderClose($t, $o); unset($o); $n++;
            }
            return $n;
        }, true);
    }
    foreach (glob("$DIR/tu_*.json") as $f) {
        $id = substr(basename($f, '.json'), 3);
        $t0 = json_decode((string)@file_get_contents($f), true);
        $base = is_array($t0) ? ($t0['schluss'] ?: $t0['date']) : '';
        if (!$base || time() <= strtotime($base . ' 23:59:59') || (empty($t0['orders']) && empty($t0['regs']))) continue;
        $sent += withTurnier($id, function (&$t) {
            $n = 0; $grace = max(1, (int)($t['grace'] ?? 3));
            // Unterlagen (Attest, Haftungsausschluss, Einverständnis) fehlen: Erinnerung mit Nachfrist, danach raus – wie beim Startgeld
            $by = [];
            foreach ($t['regs'] as $i => $x) {
                if (!empty($x['docReminded']) || !regAlive($t, $x) || !docsMiss($x) || !filter_var($x['club'] ?? '', FILTER_VALIDATE_EMAIL)) continue;
                $by[$x['club']][] = $i;
            }
            foreach ($by as $mail => $is) {
                $due = strtotime(date('Y-m-d', time() + $grace * 86400) . ' 23:59:59'); $lines = [];
                foreach ($is as $i) {
                    $x = &$t['regs'][$i]; $x['docDue'] = $due; $x['docReminded'] = time();
                    $lines[] = "- {$x['vorname']} {$x['name']} (Kategorie {$x['nr']}): fehlt " . implode(', ', array_map(function ($k) { return DOC_KINDS[$k]; }, docsMiss($x)));
                    unset($x);
                }
                wbuMail($mail, "Letzte Erinnerung: Unterlagen bitte innerhalb von $grace Tagen hochladen – {$t['name']}",
                    "Hallo,\n\nder Anmeldeschluss für {$t['name']} ist vorbei. Für diese Sportler fehlen noch Pflicht-Unterlagen:\n\n" . implode("\n", $lines) .
                    "\n\nBitte lade sie innerhalb von $grace Tagen hoch – bis spätestens " . date('d.m.Y', $due) . ":\nwww.wbu-boxing.com/anmeldung/ → einloggen → Turnier → „Meine Anmeldungen & Bezahlung“ → Unterlagen.\n" .
                    "Das sportärztliche Attest muss aus dem Jahr " . substr($t['date'], 0, 4) . " sein.\n\nFehlt danach noch etwas, wird der Sportler komplett aus dem Turnier entfernt.\n\nVielen Dank!");
                $n++;
            }
            foreach (($t['orders'] ?? []) as $k => $o) {
                $st = ostat($o);
                if (!empty($o['reminded']) || $st === 'paid' || $st === 'storno') continue;
                $total = orderTotal($t, $o['id']);
                if ($total <= 0) continue;
                $o = &$t['orders'][$k];
                if (empty($o['closed'])) { $o['closed'] = time(); $o['total'] = $total; }
                $o['due'] = max($o['due'] ?? 0, strtotime(date('Y-m-d', time() + $grace * 86400) . ' 23:59:59'));
                $o['reminded'] = time();
                $amt = (float)($o['paidAmt'] ?? 0); $rest = round($total - $amt, 2);
                $names = []; foreach ($t['regs'] as $x) if (($x['oid'] ?? '') === $o['id'] && empty($x['storno'])) $names[] = "- {$x['vorname']} {$x['name']} (Kategorie {$x['nr']})";
                wbuMail($o['club'], "Letzte Erinnerung: Startgeld bitte innerhalb von $grace Tagen überweisen – {$t['name']}",
                    "Hallo,\n\nder Anmeldeschluss für {$t['name']} ist vorbei. Für deine Anmeldung {$o['code']} ist das Startgeld noch nicht vollständig bei uns eingegangen" .
                    ($amt > 0 ? " (eingegangen: " . euro($amt) . " von " . euro($total) . ")" : '') . ".\n\n" .
                    "Bitte überweise innerhalb von $grace Tagen – bis spätestens " . date('d.m.Y', $o['due']) . ":\n\n" . bankText($t, $o, $rest) . "\n\n" .
                    "Ist der Betrag bis dahin nicht vollständig eingegangen, werden diese Sportler komplett aus dem Turnier entfernt:\n\n" . implode("\n", $names) . "\n\nVielen Dank!");
                unset($o); $n++;
            }
            return $n;
        }, true);
    }
    $sent += ausCron();
    out(['ok' => true, 'sent' => $sent]);

case 'c_rech':     // eingeloggt: Rechnungsanschrift speichern
    $me = needLogin($in['tok'] ?? ''); $rv = (array)($in['rech'] ?? []); $rech = [];
    foreach (['e' => 120, 's' => 120, 'z' => 20, 'o' => 80, 'l' => 60] as $f => $mx) $rech[$f] = txt($rv[$f] ?? '', $mx);
    if (in_array('', $rech, true)) fail('Bitte die Rechnungsanschrift vollständig ausfüllen.');
    $em = $me['email']; withClubs(function (&$c) use ($em, $rech) { if (isset($c[$em])) $c[$em]['rech'] = $rech; }, true);
    out(['ok' => true, 'rech' => $rech]);

case 'c_register':   // Club / Trainer / Einzelsportler legt ein Konto an
    $email = mb_strtolower(trim((string)($in['email'] ?? '')));
    $pw = (string)($in['pw'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Bitte eine gültige E-Mail-Adresse angeben');
    if (mb_strlen($pw) < 6) fail('Das Passwort muss mindestens 6 Zeichen haben');
    $club = txt($in['club'] ?? '', 100); $trainer = txt($in['trainer'] ?? '', 100);
    if ($trainer === '') fail('Bitte deinen Namen angeben');
    if ($club === '') $club = '–';
    $r = withClubs(function (&$c) use ($email, $pw, $club, $trainer, $in) {
        if (isset($c[$email])) fail('Für diese E-Mail gibt es schon ein Konto – bitte einloggen');
        $rolle = in_array($in['rolle'] ?? '', ['club', 'trainer', 'einzel', 'veranstalter', 'sup', 'ref', 'sonst'], true) ? $in['rolle'] : 'club';
        $c[$email] = ['club' => $club, 'trainer' => $trainer, 'tel' => txt($in['tel'] ?? '', 40), 'rolle' => $rolle, 'pw' => password_hash($pw, PASSWORD_DEFAULT), 'created' => time(), 'tok' => [], 'lang' => substr(preg_replace('/[^a-z]/', '', strtolower((string)($in['lang'] ?? ''))), 0, 2)];
        $tok = newToken($c[$email]);
        return ['tok' => $tok, 'me' => clubPublic($email, $c[$email])];
    }, true);
    regMails($email, $in);   // Meldung an die WBU + Willkommens-Mail an den Benutzer
    out(['ok' => true] + $r);

case 'c_login':
    $email = mb_strtolower(trim((string)($in['email'] ?? '')));
    $r = withClubs(function (&$c) use ($email, $in) {
        if (!isset($c[$email]) || !password_verify((string)($in['pw'] ?? ''), $c[$email]['pw'])) { sleep(1); fail('E-Mail oder Passwort falsch', 403); }
        if (!empty($c[$email]['blocked'])) fail('Dieses Konto ist gesperrt – bitte an info@wbu-boxing.com wenden', 403);
        $tok = newToken($c[$email]);
        return ['tok' => $tok, 'me' => clubPublic($email, $c[$email])];
    }, true);
    out(['ok' => true] + $r);


case 'c_forgot':   // Passwort vergessen: Code per E-Mail (Antwort immer gleich, damit niemand E-Mails ausprobieren kann)
    $email = mb_strtolower(trim((string)($in['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Bitte eine gültige E-Mail-Adresse angeben');
    $send = withClubs(function (&$c) use ($email) {
        if (!isset($c[$email])) return null;
        if (time() - ($c[$email]['resetAt'] ?? 0) < 60) fail('Bitte eine Minute warten, dann erneut versuchen');
        $code = (string)random_int(100000, 999999);
        $c[$email]['reset'] = hash('sha256', $code); $c[$email]['resetAt'] = time(); $c[$email]['resetTry'] = 0;
        return $code;
    }, true);
    if ($send !== null) {
        $host = preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? 'wbu-boxing.com');
        $host = preg_replace('/^www\./', '', $host) ?: 'wbu-boxing.com';
        $subj = '=?UTF-8?B?' . base64_encode('WBU – Code zum Zurücksetzen deines Passworts') . '?=';
        $body = "Hallo,\n\ndein Code zum Zurücksetzen des Passworts für die WBU-Turnieranmeldung lautet:\n\n    $send\n\n"
              . "Der Code ist 30 Minuten gültig. Wenn du das nicht angefordert hast, kannst du diese E-Mail ignorieren.\n\nWorld Boxing Union";
        $hdr = "From: WBU Turniere <noreply@$host>\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
        if (!@mail($email, $subj, $body, $hdr)) fail('Die E-Mail konnte nicht gesendet werden – bitte später erneut versuchen', 500);
    }
    out(['ok' => true]);

case 'c_reset':    // Code + neues Passwort -> eingeloggt
    $email = mb_strtolower(trim((string)($in['email'] ?? '')));
    $pw = (string)($in['pw'] ?? '');
    if (mb_strlen($pw) < 6) fail('Das Passwort muss mindestens 6 Zeichen haben');
    $r = withClubs(function (&$c) use ($email, $pw, $in) {
        $a = &$c[$email];
        if (!isset($c[$email]) || empty($a['reset']) || time() - ($a['resetAt'] ?? 0) > 1800) fail('Der Code ist abgelaufen – bitte neu anfordern', 403);
        if (($a['resetTry'] ?? 0) >= 5) { $a['reset'] = ''; fail('Zu viele Versuche – bitte neuen Code anfordern', 403); }
        if (!hash_equals($a['reset'], hash('sha256', preg_replace('/\D/', '', (string)($in['code'] ?? ''))))) { $a['resetTry'] = ($a['resetTry'] ?? 0) + 1; return ['err' => 'Der Code stimmt nicht']; }
        $a['pw'] = password_hash($pw, PASSWORD_DEFAULT); $a['reset'] = ''; $a['tok'] = [];
        $tok = newToken($a);
        return ['tok' => $tok, 'me' => clubPublic($email, $a)];
    }, true);
    if (isset($r['err'])) fail($r['err'], 403);
    out(['ok' => true] + $r);

case 'n_list':     // öffentlich: neueste Berichte
    $all = file_exists(newsFile()) ? withNews(function (&$n) { return $n; }) : [];
    usort($all, function ($x, $y) { return $y['ts'] - $x['ts']; });
    out(['ok' => true, 'news' => array_map('newsPublic', array_slice($all, 0, 60))]);

case 'n_img':      // öffentlich: Bild eines Berichts
    $id = preg_replace('/[^a-f0-9]/', '', (string)($_GET['id'] ?? ($in['id'] ?? ''))); $i = (int)($_GET['i'] ?? ($in['i'] ?? 0));
    $f = newsDir() . "/$id-$i.jpg";
    if ($id === '' || !file_exists($f)) { http_response_code(404); header('Content-Type: text/plain'); exit('nicht gefunden'); }
    if (!empty($_GET['ig'])) $f = igBild($f);
    header('Content-Type: image/jpeg'); header('Cache-Control: public, max-age=31536000'); header_remove('Access-Control-Allow-Origin');
    readfile($f); exit;

case 'n_me':       // eingeloggt: darf ich schreiben?
    $me = needLogin($in['tok'] ?? '');
    $fb = json_decode((string)@file_get_contents(fbFile()), true);
    out(['ok' => true, 'me' => $me, 'status' => newsStatus($me), 'super' => isSuper($me), 'fb' => is_array($fb) && !empty($fb['page']) ? ($fb['name'] ?? 'Facebook') : '', 'ig' => is_array($fb) ? ($fb['igName'] ?? '') : '']);

case 'ig_check':   // Superadmin: Instagram-Konto der verbundenen Facebook-Seite suchen
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $fb = json_decode((string)@file_get_contents(fbFile()), true); if (!is_array($fb) || empty($fb['tok'])) fail('Facebook nicht verbunden');
    $fb = igKonto($fb, true);
    out(['ok' => true, 'ig' => $fb['ig'] ?? '', 'name' => $fb['igName'] ?? '', 'err' => $fb['igErr'] ?? '']);

case 'n_req':      // Schreibrechte anfragen
    $me = needLogin($in['tok'] ?? '');
    $first = withClubs(function (&$c) use ($me) { if (!isset($c[$me['email']]) || ($c[$me['email']]['news'] ?? '') === 'ok') return false; $was = $c[$me['email']]['news'] ?? ''; $c[$me['email']]['news'] = 'req'; return $was !== 'req'; }, true);
    if ($first) {
        $link = 'https://www.wbu-boxing.com/scorecard/api.php?a=n_ok&e=' . rawurlencode($me['email']) . '&k=' . newsOkSig($me['email']);
        wbuMail('info@wbu-boxing.com', 'WBU News – Anfrage auf Schreibrechte: ' . trim(($me['trainer'] ?? '') . ' ' . ($me['club'] ?? '')),
            "Neue Anfrage auf Schreibrechte für die WBU News:\n\nName: " . ($me['trainer'] ?? '') . "\nVerein: " . ($me['club'] ?? '') . "\nE-Mail: " . $me['email'] . "\n\n"
            . "FREIGEBEN – einfach diesen Link antippen:\n$link\n\nWenn du die Person nicht kennst, ignoriere diese E-Mail einfach.");
    }
    out(['ok' => true, 'status' => 'req']);

case 'n_ok':       // Freigabe per Link aus der E-Mail (nur mit gültiger Unterschrift)
    header('Content-Type: text/html; charset=utf-8');
    $em = mb_strtolower(trim((string)($_GET['e'] ?? ''))); $k = (string)($_GET['k'] ?? '');
    $okSig = $em !== '' && hash_equals(newsOkSig($em), $k);
    $done = $okSig ? withClubs(function (&$c) use ($em) { if (!isset($c[$em])) return false; $c[$em]['news'] = 'ok'; return $c[$em]; }, true) : false;
    if ($done) wbuMail($em, 'WBU News – du bist freigeschaltet', "Hallo " . ($done['trainer'] ?? '') . ",\n\ndu kannst ab sofort Berichte für die WBU News schreiben: auf www.wbu-boxing.com oben auf das Schloss tippen und mit deinem WBU-Konto anmelden.");
    echo '<!DOCTYPE html><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:Arial,sans-serif;background:#eceef1;color:#000;padding:40px;text-align:center"><h2>'
       . ($done ? '✅ Freigegeben' : '❌ Link ungültig oder Konto nicht gefunden') . '</h2><p>' . htmlspecialchars($em) . '</p><p><a href="https://www.wbu-boxing.com/">Zur WBU-Startseite</a></p></body>';
    exit;

case 'n_fbimport': // Superadmin: letzte Facebook-Beiträge als Berichte übernehmen
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    out(['ok' => true, 'neu' => fbImport(max(1, min(50, (int)($in['n'] ?? 10))))]);

case 'n_mine':     // eigene Berichte (Superadmin: alle)
    $me = needLogin($in['tok'] ?? ''); $sup = isSuper($me);
    if (newsStatus($me) !== 'ok') fail('Keine Schreibrechte', 403);
    $all = file_exists(newsFile()) ? withNews(function (&$n) { return $n; }) : [];
    $all = array_values(array_filter($all, function ($p) use ($me, $sup) { return $sup || ($p['em'] ?? '') === $me['email']; }));
    usort($all, function ($x, $y) { return $y['ts'] - $x['ts']; });
    out(['ok' => true, 'news' => array_map('newsPublic', $all)]);

case 'n_save':     // Bericht anlegen oder ändern (Bilder kommen fertig verkleinert als JPEG)
    $me = needLogin($in['tok'] ?? '');
    if (newsStatus($me) !== 'ok') fail('Keine Schreibrechte – bitte bei der WBU freischalten lassen', 403);
    $t = txt($in['t'] ?? '', 160); $x = mb_substr(trim((string)($in['x'] ?? '')), 0, 20000);
    if ($t === '') fail('Bitte eine Überschrift eintragen');
    $id = preg_replace('/[^a-f0-9]/', '', (string)($in['id'] ?? ''));
    $keep = array_map('intval', (array)($in['keep'] ?? []));   // beim Ändern: welche alten Bilder bleiben (Reihenfolge)
    $neu = array_slice((array)($in['img'] ?? []), 0, 30);
    $bilder = [];
    foreach ($neu as $b64) {
        $d = base64_decode(preg_replace('/^data:[^,]*,/', '', (string)$b64), true);
        if ($d === false || strncmp($d, "\xFF\xD8", 2) !== 0) fail('Bild fehlerhaft (nur JPEG)');
        if (strlen($d) > 4000000) fail('Ein Bild ist zu groß');
        $bilder[] = $d;
    }
    $bearb = $id !== ''; $imgNeu = $bearb && ($bilder || $keep !== range(0, max(0, count($keep) - 1)) || !empty($in['imgchg']));
    $sup = isSuper($me); $tr = isset($in['tr']) && is_array($in['tr']) ? newsTr($in['tr']) : null;
    $p = withNews(function (&$n) use ($id, $t, $x, $keep, $bilder, $me, $sup, $tr) {
        $i = $id === '' ? -1 : array_search($id, array_column($n, 'id'));
        if ($id !== '' && $i === false) fail('Bericht nicht gefunden', 404);
        if ($i >= 0 && !$sup && ($n[$i]['em'] ?? '') !== $me['email']) fail('Nur eigene Berichte bearbeiten', 403);
        $p = $i >= 0 ? $n[$i] : ['id' => bin2hex(random_bytes(6)), 'ts' => time(), 'd' => date('Y-m-d'), 'em' => $me['email'], 'by' => trim(($me['trainer'] ?? '') ?: ($me['club'] ?? '')), 'img' => [], 'fb' => ''];
        $dir = newsDir(); $alt = $p['img']; $tmp = [];
        foreach ($keep as $k) if (isset($alt[$k]) && file_exists("$dir/{$p['id']}-$k.jpg")) $tmp[] = file_get_contents("$dir/{$p['id']}-$k.jpg");
        foreach ($alt as $k => $_) @unlink("$dir/{$p['id']}-$k.jpg");
        $all = array_merge($tmp, $bilder); $p['img'] = [];
        foreach ($all as $k => $d) { file_put_contents("$dir/{$p['id']}-$k.jpg", $d); $p['img'][] = 1; }
        $p['t'] = $t; $p['x'] = $x; $p['upd'] = time(); if ($tr !== null) $p['tr'] = $tr;
        if ($i >= 0) $n[$i] = $p; else $n[] = $p;
        return $p;
    }, true);
    if ($tr === null) {   // nicht von der WBU mitgeliefert → automatisch in alle Sprachen übersetzen (Facebook bekommt dann Englisch)
        $auto = newsAutoTr($t, $x);
        if (is_array($auto)) { $p['tr'] = $auto; $pid = $p['id']; withNews(function (&$n) use ($pid, $auto) { foreach ($n as &$q) if ($q['id'] === $pid) $q['tr'] = $auto; }, true); }
    }
    $fbErr = '';
    if ($bearb && !empty($p['fb']) && empty($in['nofb'])) {   // schon auf Facebook → dort mit ändern
        $altAnz = (int)($in['altn'] ?? -1); if ($altAnz >= 0 && count($keep) !== $altAnz) $imgNeu = true;
        $r = fbUpdate($p, $imgNeu);
        if (!empty($r['id'])) { if ($r['id'] !== $p['fb']) { $nid = $r['id']; $pid = $p['id']; withNews(function (&$n) use ($pid, $nid) { foreach ($n as &$q) if ($q['id'] === $pid) $q['fb'] = $nid; }, true); $p['fb'] = $nid; } }
        else $fbErr = $r['err'] ?? 'Facebook-Fehler';
    }
    if (!empty($in['fb']) && empty($p['fb'])) {
        $r = fbPublish($p);
        if (!empty($r['id'])) withNews(function (&$n) use ($p, $r) { foreach ($n as &$q) if ($q['id'] === $p['id']) $q['fb'] = $r['id']; }, true);
        else $fbErr = $r['err'] ?? 'Facebook-Fehler';
        $p['fb'] = $r['id'] ?? '';
    }
    $igErr = '';
    if (!empty($p['fb']) && empty($p['ig']) && count($p['img'] ?? []) > 0 && empty($in['noig'])) {   // mit Bild → auch Instagram
        $r = igPublish($p);
        if (!empty($r['id'])) { $p['ig'] = $r['id']; withNews(function (&$n) use ($p) { foreach ($n as &$q) if ($q['id'] === $p['id']) $q['ig'] = $p['ig']; }, true); }
        else $igErr = $r['err'] ?? '';
    }
    out(['ok' => true, 'post' => newsPublic($p), 'fbErr' => $fbErr, 'igErr' => $igErr, 'ig' => !empty($p['ig'])]);

case 'fb_texts':   // Superadmin: Texte älterer Facebook-Beiträge lesen (nur lesen, nichts übernehmen)
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $fb = json_decode((string)@file_get_contents(fbFile()), true); if (!is_array($fb) || empty($fb['tok'])) fail('Facebook nicht verbunden');
    $out = []; $after = (string)($in['after'] ?? '');
    $q = ['fields' => 'id,message,created_time', 'limit' => 100, 'access_token' => $fb['tok']]; if ($after !== '') $q['after'] = $after;
    $r = fbHttp('GET', $fb['page'] . '/posts', $q);
    if (!empty($r['error'])) fail('Facebook: ' . ($r['error']['message'] ?? 'Fehler'));
    foreach ((array)($r['data'] ?? []) as $po) if (!empty($po['message'])) $out[] = ['d' => substr((string)$po['created_time'], 0, 10), 'm' => (string)$po['message']];
    out(['ok' => true, 'posts' => $out, 'after' => $r['paging']['cursors']['after'] ?? '', 'more' => !empty($r['paging']['next'])]);

case 'wp_despam':   // Superadmin: versteckte Spam-Links aus allen WordPress-Seiten und -Beiträgen löschen (dry=1: nur anzeigen)
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $wpl = dirname(__DIR__) . '/wp-load.php'; if (!file_exists($wpl)) fail('WordPress nicht gefunden');
    define('WP_USE_THEMES', false); require_once $wpl;
    $re = '#<(p|div|span|section)\b[^>]*style="[^"]*(?:height:\s*[0-2]px|display:\s*none|visibility:\s*hidden|font-size:\s*0|left:\s*-\d{3,})[^"]*"[^>]*>.*?</\1>#is';
    $rep = [];
    foreach (get_posts(['post_type' => ['page', 'post'], 'post_status' => 'any', 'numberposts' => -1]) as $po) {
        $c = $po->post_content; $n = 0;
        $neu = preg_replace_callback($re, function ($m) use (&$n) { if (stripos($m[0], '<a ') === false) return $m[0]; $n++; return ''; }, $c);
        if ($n) { $rep[] = ['id' => $po->ID, 'slug' => $po->post_name, 'raus' => $n];
            if (empty($in['dry'])) wp_update_post(['ID' => $po->ID, 'post_content' => $neu]); }
    }
    out(['ok' => true, 'dry' => !empty($in['dry']), 'seiten' => $rep]);

case 'wl_nonce':    // Text zum Unterschreiben (kostenlos, keine Zahlung)
    $w = preg_replace('/[^1-9A-HJ-NP-Za-km-z]/', '', (string)($in['wallet'] ?? ''));
    $pk = b58dec($w); if (!$pk || strlen($pk) !== 32) fail('Invalid wallet address');
    $n = bin2hex(random_bytes(12)); global $DIR; @mkdir("$DIR/wlnonce", 0700);
    foreach (glob("$DIR/wlnonce/*") ?: [] as $f) if (filemtime($f) < time() - 900) @unlink($f);
    $msg = "WBU Coin – presale registration\nWallet: $w\nNonce: $n\nThis signature is free and does not send any coins.";
    file_put_contents("$DIR/wlnonce/$n", $w);
    out(['ok' => true, 'msg' => $msg]);

case 'wl_auth':     // Unterschrift prüfen → Anmelde-Schlüssel (30 Tage)
    $w = (string)($in['wallet'] ?? ''); $msg = (string)($in['msg'] ?? ''); $sig = base64_decode((string)($in['sig'] ?? ''));
    if (!preg_match('/\nNonce: ([0-9a-f]{24})\n/', $msg, $m)) fail('Invalid request');
    global $DIR; $nf = "$DIR/wlnonce/{$m[1]}";
    if (!file_exists($nf) || trim(file_get_contents($nf)) !== $w || filemtime($nf) < time() - 900) fail('Please connect your wallet again');
    @unlink($nf); $pk = b58dec($w);
    if (!$pk || strlen($pk) !== 32 || strlen($sig) !== 64 || strpos($msg, "Wallet: $w\n") === false || !sodium_crypto_sign_verify_detached($sig, $msg, $pk)) fail('Invalid signature', 403);
    out(['ok' => true, 'tok' => wlTok($w)]);

case 'wl_me':
    $w = wlAuth($in['tok'] ?? '');
    $r = withWl(function (&$d) use ($w) { foreach ($d as $k => $x) if ($x['wallet'] === $w) { if (strpos($x['ref'] ?? '', 'WBU') !== 0) { $d[$k]['refOld'] = $x['ref']; $d[$k]['ref'] = wlNewRef($d); } return [$d[$k], wlAccount($d, $d[$k])]; } return null; }, true);
    out(['ok' => true, 'me' => $r ? array_merge(wlPublic($r[0]), ['p' => wlDec($r[0]['enc']), 'acc' => $r[1]]) : null, 'wallet' => $w]);

case 'wl_save':
    $w = wlAuth($in['tok'] ?? ''); $p = (array)($in['p'] ?? []);
    $pd = []; foreach (['name' => 80, 'dob' => 10, 'street' => 120, 'zip' => 20, 'city' => 80, 'country' => 60, 'email' => 120, 'phone' => 40] as $k => $mx) { $pd[$k] = txt($p[$k] ?? '', $mx); if ($pd[$k] === '') fail('Please fill in all required fields'); }
    if (!filter_var($pd['email'], FILTER_VALIDATE_EMAIL)) fail('Invalid e-mail address');
    if (wlTrash($pd['email'])) fail('Please use your real e-mail address – temporary e-mail addresses are not accepted');
    if (!preg_match('/^(19|20)\d\d-\d\d-\d\d$/', $pd['dob']) || strtotime($pd['dob']) === false || strtotime($pd['dob']) > time()) fail('Invalid date of birth');
    if (strlen(preg_replace('/\D/', '', $pd['phone'])) < 6) fail('Invalid phone number');
    $idh = wlIdHashes($pd);
    $fighter = txt($in['fighter'] ?? '', 30); if (mb_strlen($fighter) < 3) fail('Fighter name: at least 3 characters');
    $kl = array_values(array_unique(array_filter((array)($in['klassen'] ?? []), fn($k) => in_array($k, WL_KL, true)))); if (!$kl) fail('Please choose at least one weight class');
    if (empty($in['terms'])) fail('Please accept the participation terms');
    $lang = in_array($in['lang'] ?? '', ['en','de','es','fr','ru'], true) ? $in['lang'] : 'en';
    $refIn = preg_replace('/[^A-Z0-9]/', '', strtoupper((string)($in['refBy'] ?? '')));
    $res = withWl(function (&$d) use ($w, $pd, $fighter, $kl, $lang, $refIn, $idh) {
        foreach ($d as $x) if ($x['wallet'] !== $w && mb_strtolower($x['fighter']) === mb_strtolower($fighter) && array_intersect($x['klassen'], $kl)) fail('This fighter name already exists in this weight class');
        foreach ($d as $k => $x) { if ($x['wallet'] === $w) continue;
            if (empty($x['idh'])) { $o = wlDec($x['enc'] ?? ''); if ($o) { $d[$k]['idh'] = wlIdHashes(array_merge(['dob' => ''], $o)); $x = $d[$k]; } }
            $h = $x['idh'] ?? []; if (($h['em'] ?? '') === $idh['em']) fail('This e-mail address is already registered');
            if (($h['ph'] ?? '') === $idh['ph']) fail('This phone number is already registered');
            if (($h['pe'] ?? '') === $idh['pe']) fail('This person is already registered'); }
        $i = null; foreach ($d as $k => $x) if ($x['wallet'] === $w) $i = $k;
        if ($i === null) {
            $ref = wlNewRef($d);
            $r = ['id' => bin2hex(random_bytes(6)), 'wallet' => $w, 'ref' => $ref, 'refBy' => '', 'refs' => 0, 'created' => time(), 'mailOk' => false, 'bonus' => []];
            if ($refIn) foreach ($d as $k => $x) if (($x['ref'] ?? '') === $refIn || ($x['refOld'] ?? '') === $refIn) {
                $r['refBy'] = $x['ref']; $d[$k]['refs'] = ($x['refs'] ?? 0) + 1;
                // Geworbener: 10 Freispiele sofort · Werbender: 20 Freispiele, sobald der Geworbene für 5 $ gespielt hat
                $r['bonus'][] = ['t' => 'welcome', 'n' => 10, 'st' => 'ok', 'd' => time()];
                $d[$k]['bonus'] = $x['bonus'] ?? []; $d[$k]['bonus'][] = ['t' => 'ref', 'n' => 20, 'st' => 'wait', 'who' => $fighter, 'd' => time()];
                break; }
            $d[] = $r; $i = count($d) - 1; $neu = true;
        } else $neu = false;
        $alt = wlDec($d[$i]['enc'] ?? ''); $mailNeu = ($alt['email'] ?? '') !== $pd['email'];
        $d[$i]['fighter'] = $fighter; $d[$i]['klassen'] = $kl; $d[$i]['sport'] = 'pro'; $d[$i]['lang'] = $lang; $d[$i]['upd'] = time(); $d[$i]['enc'] = wlEnc($pd); $d[$i]['idh'] = $idh;
        if ($mailNeu) $d[$i]['mailOk'] = false;
        return [$d[$i], $neu || $mailNeu];
    }, true);
    if ($res[1]) wlConfirmMail($res[0], $pd);
    $acc = withWl(function ($d) use ($w) { foreach ($d as $x) if ($x['wallet'] === $w) return wlAccount($d, $x); return null; });
    out(['ok' => true, 'me' => array_merge(wlPublic($res[0]), ['p' => $pd, 'acc' => $acc]), 'mail' => $res[1]]);

case 'wl_ok':       // Link aus der Bestätigungs-Mail
    $id = preg_replace('/[^a-f0-9]/', '', (string)($_GET['id'] ?? '')); $sg = (string)($_GET['s'] ?? '');
    $ok = $id && hash_equals(substr(hash_hmac('sha256', 'ok|' . $id, wlSecret()), 0, 24), $sg) && withWl(function (&$d) use ($id) { foreach ($d as $k => $x) if ($x['id'] === $id) { $d[$k]['mailOk'] = true; return true; } return false; }, true);
    header('Location: https://www.wbu-boxing.com/coin/?wl=' . ($ok ? 'ok' : 'err') . '#whitelist'); exit;

case 'wl_stats':
    out(withWl(function ($d) { $pk = []; $n = 0; foreach ($d as $x) { if (!empty($x['blocked'])) continue; $n++; foreach ($x['klassen'] as $k) $pk[$k] = ($pk[$k] ?? 0) + 1; } return ['ok' => true, 'total' => $n, 'klassen' => $pk]; }));

case 'wl_admin':    // Superadmin: alle Anmeldungen (entschlüsselt)
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    out(['ok' => true, 'list' => withWl(function ($d) { return array_map(fn($x) => array_merge(wlPublic($x), ['p' => wlDec($x['enc'] ?? ''), 'refBy' => $x['refBy'] ?? '']), array_reverse($d)); })]);

case 'wl_block':
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $id = preg_replace('/[^a-f0-9]/', '', (string)($in['id'] ?? '')); $b = !empty($in['b']);
    withWl(function (&$d) use ($id, $b) { foreach ($d as $k => $x) if ($x['id'] === $id) $d[$k]['blocked'] = $b; }, true);
    out(['ok' => true]);

case 'wl_mail':     // Superadmin: Rundmail an alle bestätigten Anmeldungen
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $subj = txt($in['subj'] ?? '', 150); $body = mb_substr(trim((string)($in['text'] ?? '')), 0, 20000); if ($subj === '' || $body === '') fail('Betreff und Text angeben');
    $n = 0; foreach (withWl(fn($d) => $d) as $x) { if (empty($x['mailOk']) || !empty($x['blocked'])) continue; $pd = wlDec($x['enc'] ?? ''); if (wlMail($pd['email'] ?? '', $x['lang'] ?? 'en', $subj, $body)) $n++; }
    out(['ok' => true, 'sent' => $n]);

case 'n_tr':       // Superadmin: Übersetzungen eines Berichts setzen (Bilder und Facebook bleiben unberührt)
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $id = preg_replace('/[^a-f0-9]/', '', (string)($in['id'] ?? '')); $tr = newsTr((array)($in['tr'] ?? []));
    $p = withNews(function (&$n) use ($id, $tr) { foreach ($n as &$q) if ($q['id'] === $id) { $q['tr'] = $tr; return $q; } fail('Bericht nicht gefunden', 404); }, true);
    out(['ok' => true, 'post' => newsPublic($p)]);

case 'n_del':
    $me = needLogin($in['tok'] ?? ''); $sup = isSuper($me);
    $id = preg_replace('/[^a-f0-9]/', '', (string)($in['id'] ?? ''));
    withNews(function (&$n) use ($id, $me, $sup) {
        foreach ($n as $k => $p) if ($p['id'] === $id) {
            if (!$sup && ($p['em'] ?? '') !== $me['email']) fail('Nur eigene Berichte löschen', 403);
            foreach ($p['img'] as $i => $_) @unlink(newsDir() . "/$id-$i.jpg");
            array_splice($n, $k, 1); return;
        }
        fail('Bericht nicht gefunden', 404);
    }, true);
    out(['ok' => true]);

case 'a_inv':      // Super-User: Rechnung einer Kursanmeldung als PDF (base64)
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $no = preg_replace('/[^A-Z0-9-]/', '', (string)($in['no'] ?? '')); $f = ausDir() . "/rechnungen/$no.pdf";
    if ($no === '' || !file_exists($f)) fail('Rechnung nicht gefunden', 404);
    out(['ok' => true, 'no' => $no, 'pdf' => base64_encode(file_get_contents($f))]);

case 'a_apply':    // Ausbildung: Anmeldung zu einem Kurs mit Daten, sportlichem Lebenslauf und Referenz
    $me = needLogin($in['tok'] ?? ''); $k = (string)($in['k'] ?? ''); $pk = in_array($k, ['pk_boxen', 'pk_k1'], true); if (!$pk && !isset(AUS_C[$k])) fail('Unbekannter Kurs');
    $ks = $pk ? [substr($k, 3), 'off'] : [$k];
    $v = (array)($in['d'] ?? []); $d = [];
    foreach (['n' => 80, 's' => 120, 'z' => 20, 'c' => 80, 'l' => 60, 't' => 40, 'rn' => 80, 'rt' => 40, 'rm' => 120] as $f => $mx) $d[$f] = txt($v[$f] ?? '', $mx);
    $d['cv'] = mb_substr(trim((string)($v['cv'] ?? '')), 0, 3000); $d['rr'] = max(0, min(2, (int)($v['rr'] ?? 0)));
    $d['lang'] = in_array($v['lang'] ?? '', AUS_LANGS, true) ? $v['lang'] : 'de';
    foreach (['n', 's', 'z', 'c', 'l', 't', 'cv'] as $f) if ($d[$f] === '') fail('Bitte alle Pflichtfelder ausfüllen');
    if ($d['rm'] !== '' && !filter_var($d['rm'], FILTER_VALIDATE_EMAIL)) fail('E-Mail der Referenz ist ungültig');
    $d['ts'] = time(); $em = $me['email'];
    if ($pk) $d['pkg'] = $k;
    withClubs(function (&$c) use ($em, $ks, $d) { if (!isset($c[$em])) fail('Konto nicht gefunden', 404); foreach ($ks as $kk) $c[$em]['apply'][$kk] = $d; if (empty($c[$em]['tel'])) $c[$em]['tel'] = $d['t']; }, true);
    $no = ausMailApply($em, $d, $k);
    withClubs(function (&$c) use ($em, $ks, $no) { foreach ($ks as $kk) if (isset($c[$em]['apply'][$kk])) $c[$em]['apply'][$kk]['inv'] = $no; }, true);
    out(['ok' => true, 'inv' => $no]);

case 'a_me':       // Ausbildung: Status aller Kurse für das eingeloggte Konto
    $me = needLogin($in['tok'] ?? ''); $raw = ausAcc($me['email']) ?: [];
    $S = []; foreach (AUS_C as $k => $cf) $S[$k] = ausState($me, $raw, $k);
    out(['ok' => true, 'me' => ['name' => $me['trainer'], 'email' => $me['email']], 'super' => isSuper($me), 'c' => $S, 'bundle' => !empty(ausBundle()['mat'])]);

case 'a_mat':      // Lehrmaterial lesen (nur freigeschaltet) – Text kommt vom Server, keine Dateien zum Herunterladen
    $me = needLogin($in['tok'] ?? ''); $k = (string)($in['k'] ?? ''); $f = (string)($in['f'] ?? '');
    $lang = in_array($in['lang'] ?? '', AUS_LANGS, true) ? $in['lang'] : 'de';
    if (!ausHas($me, $k) || !in_array($f, AUS_C[$k]['files'], true)) fail('Nicht freigeschaltet', 403);
    $miss = 0; $op = []; $B = ausMat($f, $lang, $miss, $op);
    out(['ok' => true, 'b' => $B, 'missing' => $miss, 'open' => $op]);

case 'a_tr':       // ein weiteres Übersetzungs-Paket erzeugen (wird für alle gespeichert)
    $me = needLogin($in['tok'] ?? ''); $k = (string)($in['k'] ?? ''); $f = (string)($in['f'] ?? '');
    $lang = in_array($in['lang'] ?? '', AUS_LANGS, true) ? $in['lang'] : 'de';
    if (!ausHas($me, $k)) fail('Nicht freigeschaltet', 403);
    if ($f === 'q') { if (!isSuper($me) && !ausState($me, ausAcc($me['email']) ?: [], $k)['examOpen']) fail('Prüfung noch nicht freigeschaltet', 403); out(['ok' => true, 'left' => ausTrQ($k, $lang, isset($in['i']) ? (int)$in['i'] : null)]); }
    if (!in_array($f, AUS_C[$k]['files'], true)) fail('Unbekannt', 400);
    out(['ok' => true, 'left' => ausTrNext($f, $lang, isset($in['i']) ? (int)$in['i'] : null)]);

case 'a_img':      // Abbildung im Lehrmaterial (nur freigeschaltet)
    $me = needLogin($in['tok'] ?? ''); $k = (string)($in['k'] ?? ''); $n = (string)($in['n'] ?? '');
    if (!ausHas($me, $k)) fail('Nicht freigeschaltet', 403);
    $d = ausBundle()['img'][$n] ?? null; if (!$d) fail('Bild fehlt', 404);
    out(['ok' => true, 'd' => $d]);

case 'a_q':        // Prüfungsfragen (ohne Lösungen) – erst wenn die Prüfung freigeschaltet ist
    $me = needLogin($in['tok'] ?? ''); $k = (string)($in['k'] ?? ''); $lang = in_array($in['lang'] ?? '', AUS_LANGS, true) ? $in['lang'] : 'de';
    if (!ausHas($me, $k)) fail('Nicht freigeschaltet', 403);
    $st = ausState($me, ausAcc($me['email']) ?: [], $k);
    if (!$st['examOpen']) fail('Die Prüfung ist noch nicht freigeschaltet', 403);
    $miss = 0; $op = []; $Q = ausQuestions($k, $lang, $miss, $op);
    // laufender Versuch: bereits gegebene Antworten bleiben fest (nach Neuladen geht es bei der nächsten Frage weiter)
    $done = withClubs(function (&$c) use ($me, $k) { $x = &$c[$me['email']]; if (empty($x['aus'][$k]['cur'])) $x['aus'][$k]['cur'] = ['start' => time(), 'ans' => []]; return count($x['aus'][$k]['cur']['ans']); }, true);
    out(['ok' => true, 'q' => $Q, 'missing' => $miss, 'open' => $op, 'done' => $done, 'pass' => AUS_C[$k]['pass'], 'min' => AUS_C[$k]['min']]);

case 'a_ans':      // eine Antwort abgeben – nur der Reihe nach, nicht änderbar
    $me = needLogin($in['tok'] ?? ''); $k = (string)($in['k'] ?? ''); $i = (int)($in['i'] ?? -1); $v = (int)($in['v'] ?? -1);
    if (!ausHas($me, $k)) fail('Nicht freigeschaltet', 403);
    $n = count(ausBundle()['q'][$k] ?? []);
    $r = withClubs(function (&$c) use ($me, $k, $i, $v, $n) { $x = &$c[$me['email']]; $cur = &$x['aus'][$k]['cur'];
        if (empty($cur)) fail('Kein laufender Prüfungsversuch', 409);
        if ($i !== count($cur['ans']) || $i >= $n || $v < 0 || $v > 3) fail('Diese Frage ist bereits beantwortet', 409);
        $cur['ans'][] = $v; return count($cur['ans']); }, true);
    out(['ok' => true, 'done' => $r]);


case 'a_submit':   // Prüfung abgeben – Auswertung nur auf dem Server
    $me = needLogin($in['tok'] ?? ''); $k = (string)($in['k'] ?? '');
    if (!ausHas($me, $k)) fail('Nicht freigeschaltet', 403);
    $Q = ausBundle()['q'][$k] ?? null; if (!is_array($Q)) fail('Prüfung fehlt', 404);
    $sup = isSuper($me);
    if (!ausState($me, ausAcc($me['email']) ?: [], $k)['examOpen']) fail('Die Prüfung ist noch nicht freigeschaltet', 403);
    $ans = (array)((ausAcc($me['email'])['aus'][$k]['cur']['ans']) ?? []); $ok = 0;
    foreach ($Q as $i => $q) if (isset($ans[$i]) && (int)$ans[$i] === (int)$q['r']) $ok++;
    $pass = $ok >= AUS_C[$k]['pass'];
    $r = withClubs(function (&$c) use ($me, $k, $ok, $pass, $sup) {
        $x = &$c[$me['email']]; $a = (array)($x['aus'][$k] ?? []);
        $a['tries'] = (int)($a['tries'] ?? 0) + 1; $a['score'] = $ok; $a['last'] = time(); unset($a['cur']);
        if ($pass) { $a['passed'] = $a['passed'] ?? time(); $a['cert'] = $a['cert'] ?? ($sup ? 'MUSTER' : ausCertNo()); $x['passed'][AUS_C[$k]['right']] = $x['passed'][AUS_C[$k]['right']] ?? time(); unset($a['lock']); }
        elseif (!$sup) { $a['lock'] = time() + AUS_WEEK; }
        $x['aus'][$k] = $a; return $a;
    }, true);
    $out = ['ok' => true, 'score' => $ok, 'of' => count($Q), 'pass' => $pass, 'next' => $pass ? 0 : (int)($r['lock'] ?? 0)];
    // Auswertung: nur die eigene Antwort und ob sie richtig/falsch war – die richtige Lösung wird nie gezeigt
    $out['mine'] = array_map(function ($i) use ($ans) { return isset($ans[$i]) ? (int)$ans[$i] : -1; }, array_keys($Q));
    $out['right'] = array_map(function ($q, $i) use ($ans) { return isset($ans[$i]) && (int)$ans[$i] === (int)$q['r']; }, $Q, array_keys($Q));
    out($out);

case 'a_cert':     // Daten für die Urkunde (nur nach bestandener Prüfung)
    $me = needLogin($in['tok'] ?? ''); $k = (string)($in['k'] ?? ''); $raw = ausAcc($me['email']) ?: [];
    $a = (array)($raw['aus'][$k] ?? []); if (empty($a['passed'])) fail('Prüfung noch nicht bestanden', 403);
    out(['ok' => true, 'name' => (string)($raw['trainer'] ?? ''), 'date' => date('d.m.Y', (int)$a['passed']), 'no' => (string)($a['cert'] ?? ''), 'k' => $k, 'bg' => (string)(ausBundle()['img']['urk_bg'] ?? '')]);

case 'a_upload':   // Super-User: Lehrmaterial-Paket (Text, Abbildungen, Fragen mit Lösungen) auf den Server laden
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $b = $in['bundle'] ?? null;
    if (!is_array($b) || empty($b['mat']) || empty($b['q'])) fail('Paket ungültig', 400);
    $old = ausBundle(); foreach ((array)($old['mat'] ?? []) as $f => $x) if (!isset($b['mat'][$f])) { $b['mat'][$f] = $x; if (isset($old['src'][$f])) $b['src'][$f] = $old['src'][$f]; }
    file_put_contents(ausDir() . '/bundle.json', json_encode($b, JSON_UNESCAPED_UNICODE));
    if (!empty($in['reset'])) foreach (glob(ausDir() . '/tr*_*.json') as $f) if (strpos(basename($f), 'wbu_rules') === false) @unlink($f);
    out(['ok' => true, 'files' => count($b['mat']), 'q' => array_map('count', $b['q'])]);

case 'a_addmat':   // Super-User: einen Lehrmaterial-Teil hinzufügen/ersetzen (z. B. WBU-Regelwerk von „Rules & Fees“)
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $f = preg_replace('/[^a-z0-9_]/', '', (string)($in['f'] ?? '')); $bl = $in['blocks'] ?? null; $src = in_array($in['src'] ?? '', AUS_LANGS, true) ? $in['src'] : 'de';
    if ($f === '' || !is_array($bl) || !$bl) fail('Teil ungültig', 400);
    $b = ausBundle(); $b['mat'][$f] = array_values($bl); $b['src'][$f] = $src;
    file_put_contents(ausDir() . '/bundle.json', json_encode($b, JSON_UNESCAPED_UNICODE));
    foreach (glob(ausDir() . '/tr*_' . $f . '_*.json') as $x) @unlink($x);
    out(['ok' => true, 'f' => $f, 'n' => count($bl)]);

case 'a_trstat':   // Super-User: Stand der Übersetzungen
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $S = []; $B = ausBundle();
    foreach (AUS_LANGS as $l) {
        foreach (array_keys($B['mat'] ?? []) as $f) { if ($l === ausSrc($f)) continue; $m = 0; $o = []; ausMat($f, $l, $m, $o); $S[$l][$f] = $o; }
        if ($l === 'de') continue;
        foreach (array_keys($B['q'] ?? []) as $k) { $m = 0; $o = []; ausQuestions($k, $l, $m, $o); $S[$l]['q_' . $k] = $o; } }
    out(['ok' => true, 's' => $S]);

/*__UHRENFALL_START__*/
case 'b_stand':     // Uhrenseite: ist der Verkauf offen? Super-User dürfen vorher testen
    out(['ok' => true, 'offen' => UHR_VERKAUF, 'sup' => isSuper(clubByToken($in['tok'] ?? ''))]);

case 'b_order':     // Uhr bestellen -> Bestätigung und Rechnung über die Anzahlung per E-Mail
    $sup = isSuper(clubByToken($in['tok'] ?? '')); if (!UHR_VERKAUF && !$sup) fail('zu', 403);
    if (trim((string)($in['website'] ?? '')) !== '') fail('Fehler', 400);
    $D = uhrD(); $n = (int)($in['n'] ?? 0); $v = (string)($in['v'] ?? ''); $c = (string)($in['land'] ?? ''); $l = in_array($in['lang'] ?? '', ['de', 'en', 'es', 'fr', 'ru'], true) ? $in['lang'] : 'en';
    if (!isset($D['preis'][$n]) || !isset($D['v']['de'][$v]) || !isset($D['land'][$c]) || empty($in['agb'])) fail('Angaben unvollständig');
    $o = ['n' => $n, 'v' => $v, 'land' => $c, 'lang' => $l]; $ein = fn($s, $m) => txt(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$s), $m);
    foreach (['name' => 80, 'str' => 120, 'ort' => 100] as $f => $mx) { $o[$f] = $ein($in[$f] ?? '', $mx); if ($o[$f] === '') fail('Angaben unvollständig'); if (preg_match('/[^\x{0000}-\x{024F}\x{1E00}-\x{1EFF}\x{2000}-\x{206F}]/u', $o[$f])) fail('Bitte lateinische Buchstaben'); }
    $o['mail'] = $ein($in['mail'] ?? '', 120); if (!filter_var($o['mail'], FILTER_VALIDATE_EMAIL)) fail('E-Mail ungültig');
    $o['preis'] = (float)$D['preis'][$n]; $o['anz'] = (float)round($o['preis'] * $D['anz'] / 100); $o['vk'] = (float)$D['vp'][$D['land'][$c]]; $o['test'] = !UHR_VERKAUF;
    if (abs((float)($in['preis'] ?? 0) - $o['preis'] - $o['vk']) > 0.005) fail('Die Preise haben sich geändert. Bitte die Seite neu laden.', 409);
    uhrBremse('b', $sup ? 60 : 5);
    $o = withUhren(function (&$j) use ($o) {
        if (count(array_filter($j['o'], fn($x) => $x['n'] === $o['n'] && $x['test'] === $o['test'] && $x['st'] !== 'storno')) >= UHR_MAX) fail('aus', 409);
        $o['id'] = bin2hex(random_bytes(6)); $o['nr'] = uhrNr($j, 'BOX', $o['test']); $o['r1'] = uhrNr($j, 'UHR', $o['test']); $o['st'] = 'neu'; $o['t'] = ['neu' => time()]; $j['o'][$o['id']] = $o; return $o; }, true);
    $ok = uhrPost($o, 'best'); if (!$ok) withUhren(function (&$j) use ($o) { $j['o'][$o['id']]['mailErr'] = 'best'; }, true);
    uhrMail('info@wbu-boxing.com', ($o['test'] ? '[TEST] ' : '') . "Neue Uhren-Bestellung: {$o['name']} – Round " . UHR_N[$n], "Bestellnummer: {$o['nr']}\nUhr: Boxograph Round " . UHR_N[$n] . ', ' . $D['v']['de'][$v] . "\n\n{$o['name']}\n{$o['str']}\n{$o['ort']}\n{$D['l']['de'][$c]}\nE-Mail: {$o['mail']}\n\nPreis: " . euro($o['preis']) . "\nVersand und Verpackung: " . euro($o['vk']) . "\nAnzahlung: " . euro($o['anz']) . " (Rechnung {$o['r1']})\n\nAlle Bestellungen: www.wbu-boxing.com → Schloss → Uhren-Bestellungen.");
    out(['ok' => true, 'nr' => $o['nr']]);

case 'b_ruf':       // Vertrag widerrufen: speichern, Eingang sofort bestätigen
    $sup = isSuper(clubByToken($in['tok'] ?? '')); if (!UHR_VERKAUF && !$sup) fail('zu', 403);
    $ein = fn($s, $m) => txt(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$s), $m); $w = ['name' => $ein($in['name'] ?? '', 80), 'nr' => $ein($in['nr'] ?? '', 60), 'mail' => $ein($in['mail'] ?? '', 120), 't' => time()];
    if ($w['name'] === '' || $w['nr'] === '' || !filter_var($w['mail'], FILTER_VALIDATE_EMAIL)) fail('Angaben unvollständig');
    uhrBremse('w', $sup ? 60 : 5); $l = in_array($in['lang'] ?? '', ['de', 'en', 'es', 'fr', 'ru'], true) ? $in['lang'] : 'en'; $z = date('d.m.Y, H:i:s') . ' (' . date('T') . ')'; $te = UHR_VERKAUF ? '' : '[TEST] ';
    withUhren(function (&$j) use ($w) { $j['w'][] = $w; foreach ($j['o'] as &$o) if (in_array(mb_strtoupper($w['nr']), [$o['nr'], $o['r1'], $o['r2'] ?? '-'], true) && mb_strtolower($o['mail']) === mb_strtolower($w['mail'])) $o['ruf'] = $w['t']; unset($o); }, true);
    $B = ['de' => ['Eingangsbestätigung: Widerruf', "wir haben deinen Widerruf erhalten.\n\nInhalt: Hiermit widerrufe ich den Vertrag zur Bestellung oder Rechnung %N.\nName: %M\nEingegangen am: %Z\n\nWir melden uns bei dir."], 'en' => ['Acknowledgement of receipt: withdrawal', "we have received your withdrawal.\n\nContent: I hereby withdraw from the contract for order or invoice %N.\nName: %M\nReceived on: %Z\n\nWe will get back to you."],
          'es' => ['Acuse de recibo: desistimiento', "hemos recibido tu desistimiento.\n\nContenido: Por la presente desisto del contrato del pedido o factura %N.\nNombre: %M\nRecibido el: %Z\n\nNos pondremos en contacto contigo."], 'fr' => ['Accusé de réception : rétractation', "nous avons reçu ta rétractation.\n\nContenu : Je me rétracte par la présente du contrat relatif à la commande ou facture %N.\nNom : %M\nReçu le : %Z\n\nNous te recontacterons."],
          'ru' => ['Подтверждение получения: отказ от договора', "мы получили ваш отказ.\n\nСодержание: Настоящим я отказываюсь от договора по заказу или счёту %N.\nИмя: %M\nПолучено: %Z\n\nМы свяжемся с вами."]][$l];
    $hi = ['de' => 'Hallo', 'en' => 'Hello', 'es' => 'Hola', 'fr' => 'Bonjour', 'ru' => 'Здравствуйте'][$l];
    $ok = uhrMail($w['mail'], $te . $B[0], "$hi {$w['name']},\n\n" . strtr($B[1], ['%N' => $w['nr'], '%M' => $w['name'], '%Z' => $z]) . "\n\nWorld Boxing Union\ninfo@wbu-boxing.com");
    uhrMail('info@wbu-boxing.com', "{$te}Widerruf einer Uhren-Bestellung: {$w['name']}", "Name: {$w['name']}\nBestell- oder Rechnungsnummer: {$w['nr']}\nE-Mail: {$w['mail']}\nEingegangen: $z\n\nDer Kunde hat automatisch eine Eingangsbestätigung bekommen.");
    if (!$ok) fail('E-Mail konnte nicht gesendet werden', 500); out(['ok' => true]);

case 'b_list':      // Super-User: alle Uhren-Bestellungen
case 'b_do':        // Super-User: nächster Schritt (Zahlung da, zweite Rechnung, verschickt, storno, Test löschen)
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $post = null; $mailOk = null;
    if ($a === 'b_do') {
        $id = (string)($in['id'] ?? ''); $x = (string)($in['x'] ?? '');
        // Schritt => [erlaubte Stände, neuer Stand, E-Mail]
        $S = ['anz' => [['neu'], 'anz', 'anz'], 'da' => [['anz'], 'da', 'da'], 'rest' => [['da'], 'rest', 'rest'], 'versand' => [['rest'], 'versand', 'versand'], 'storno' => [['neu', 'anz', 'da', 'rest'], 'storno', 'storno']];
        $post = withUhren(function (&$j) use ($id, $x, $S, $in, &$post) {
            if (!isset($j['o'][$id])) fail('Bestellung nicht gefunden', 404); $o = &$j['o'][$id];
            if ($x === 'weg') { if (!$o['test']) fail('Echte Bestellungen können nur storniert werden', 403); foreach (['r1', 'r2'] as $k) if (!empty($o[$k])) @unlink(uhrDir() . "/{$o[$k]}.pdf"); unset($o, $j['o'][$id]); return null; }
            if ($x === 'nochmal') { $m = ['neu' => 'best', 'anz' => 'anz', 'da' => 'da', 'rest' => 'rest', 'versand' => 'versand', 'storno' => 'storno'][$o['st']]; $r = [$o, $m]; unset($o); return $r; }
            if (!isset($S[$x])) fail('Unbekannter Schritt'); if (!in_array($o['st'], $S[$x][0], true)) fail('Dieser Schritt ist schon erledigt. Bitte die Liste neu laden.', 409);
            if ($x === 'da') $o['r2'] = uhrNr($j, 'UHR', $o['test']);
            if ($x === 'versand') $o['track'] = preg_replace('/[^A-Za-z0-9]/', '', mb_substr((string)($in['track'] ?? ''), 0, 60));
            $o['st'] = $S[$x][1]; $o['t'][$o['st']] = time(); $r = [$o, $S[$x][2]]; unset($o); return $r; }, true);
        if ($post) { $mailOk = uhrPost($post[0], $post[1]); withUhren(function (&$j) use ($post, $mailOk) { if ($mailOk) unset($j['o'][$post[0]['id']]['mailErr']); else $j['o'][$post[0]['id']]['mailErr'] = $post[1]; }, true); }
    }
    $D = uhrD(); $j = withUhren(fn($j) => $j); $L = [];
    foreach ($j['o'] as $o) { $o['uhr'] = 'Round ' . UHR_N[$o['n']]; $o['var'] = $D['v']['de'][$o['v']]; $o['landN'] = $D['l']['de'][$o['land']]; $L[] = $o; }
    usort($L, fn($p, $q) => $q['t']['neu'] <=> $p['t']['neu']); out(['ok' => true, 'list' => $L, 'offen' => UHR_VERKAUF, 'max' => UHR_MAX, 'mailOk' => $mailOk, 'ruf' => array_reverse($j['w'])]);

case 'b_inv':       // Super-User: Uhren-Rechnung als PDF (base64)
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $no = preg_replace('/[^A-Z0-9-]/', '', (string)($in['no'] ?? '')); $f = uhrDir() . "/$no.pdf"; if ($no === '' || !file_exists($f)) fail('Rechnung nicht gefunden', 404);
    out(['ok' => true, 'no' => $no, 'pdf' => base64_encode(file_get_contents($f))]);
/*__UHRENFALL_ENDE__*/

case 'u_list':     // Super-User: alle registrierten Benutzer mit Rechten
case 'u_set':      // Super-User: Rechte / Rolle / Sperre eines Benutzers ändern
case 'u_del':      // Super-User: Benutzerkonto löschen
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $RIGHTS = ['news', 'trainer', 'trainer_boxen', 'trainer_k1', 'kampfrichter', 'veranstalter', 'supervisor', 'super'];
    $mails = [];
    $r = withClubs(function (&$c) use ($a, $in, $RIGHTS, $me, &$mails) {
        if ($a === 'u_del') {
            $em = mb_strtolower(trim((string)($in['email'] ?? ''))); if (!isset($c[$em])) fail('Konto nicht gefunden', 404);
            if (isMainSuper($em)) fail('Der Haupt-Super-User kann nicht gelöscht werden', 403);
            unset($c[$em]);
        }
        if ($a === 'u_set') {
            $em = mb_strtolower(trim((string)($in['email'] ?? ''))); if (!isset($c[$em])) fail('Konto nicht gefunden', 404);
            $x = &$c[$em];
            if (isset($in['rights'])) {
                $new = array_values(array_intersect($RIGHTS, (array)$in['rights']));
                if (in_array('super', $new, true) !== in_array('super', (array)($x['rights'] ?? []), true) && !isMainSuper($me['email'])) fail('Super-User vergeben kann nur der Haupt-Super-User', 403);
                $old = (array)($x['rights'] ?? []); if (($x['news'] ?? '') === 'ok') $old[] = 'news';
                foreach (array_diff($new, $old) as $g) $mails[] = [$em, $x, $g];
                foreach (array_diff($new, $old) as $g) $x['granted'][$g] = time();
                if (in_array('news', $new, true)) $x['news'] = 'ok'; elseif (($x['news'] ?? '') === 'ok') unset($x['news']);
                $x['rights'] = array_values(array_diff($new, ['news']));
            }
            if (isset($in['rolle']) && in_array($in['rolle'], ['club', 'trainer', 'einzel', 'veranstalter', 'sup', 'ref', 'sonst'], true)) $x['rolle'] = $in['rolle'];
            if (isset($in['blocked'])) { if (isMainSuper($em)) fail('Der Haupt-Super-User kann nicht gesperrt werden', 403); $x['blocked'] = !empty($in['blocked']); if ($x['blocked']) $x['tok'] = []; }
            unset($x);
        }
        $L = [];
        foreach ($c as $e => $x) { if ($e === '__veranstalter__') continue;
            $rt = array_values((array)($x['rights'] ?? [])); if (($x['news'] ?? '') === 'ok') array_unshift($rt, 'news');
            $L[] = ['email' => $e, 'name' => (string)($x['trainer'] ?? ''), 'club' => (string)($x['club'] ?? ''), 'tel' => (string)($x['tel'] ?? ''), 'rolle' => (string)($x['rolle'] ?? 'club'),
                    'created' => (int)($x['created'] ?? 0), 'rights' => $rt, 'newsReq' => ($x['news'] ?? '') === 'req', 'blocked' => !empty($x['blocked']), 'passed' => (object)($x['passed'] ?? []), 'main' => isMainSuper($e), 'sup' => isSuper(array_merge($x, ['email' => $e])), 'lang' => (string)($x['lang'] ?? ''), 'kurs' => (object)array_map(function ($v) { return ['passed' => (int)($v['passed'] ?? 0), 'tries' => (int)($v['tries'] ?? 0), 'score' => $v['score'] ?? null]; }, array_filter((array)($x['aus'] ?? []), 'is_array')), 'apply' => (object)($x['apply'] ?? [])]; }
        usort($L, function ($p, $q) { return $q['created'] <=> $p['created']; });
        return $L;
    }, $a === 'u_set' || $a === 'u_del');
    foreach ($mails as [$em, $x, $g]) rightMail($em, $x, $g);
    out(['ok' => true, 'users' => $r]);

case 'n_users':    // Superadmin: Anfragen und Freigaben
case 'n_grant':
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    $em = mb_strtolower(trim((string)($in['email'] ?? '')));
    $r = withClubs(function (&$c) use ($a, $em, $in) {
        if ($a === 'n_grant') { if (!isset($c[$em])) fail('Konto nicht gefunden', 404); if (!empty($in['on'])) $c[$em]['news'] = 'ok'; else unset($c[$em]['news']); }
        $L = [];
        foreach ($c as $e => $x) if (!empty($x['news'])) $L[] = ['email' => $e, 'name' => trim(($x['trainer'] ?? '') . ' · ' . ($x['club'] ?? ''), ' ·'), 'status' => $x['news']];
        return $L;
    }, $a === 'n_grant');
    out(['ok' => true, 'users' => $r]);

case 'fb_connect': // Superadmin: Facebook verbinden (App-ID, App-Geheimcode, Zugangsschlüssel aus dem Graph API Explorer)
case 'fb_pick':
case 'fb_off':
    $me = needLogin($in['tok'] ?? ''); if (!isSuper($me)) fail('Nur für die WBU', 403);
    if ($a === 'fb_off') { @unlink(fbFile()); out(['ok' => true]); }
    if ($a === 'fb_pick') {
        $pend = json_decode((string)@file_get_contents(fbFile() . '.pending'), true) ?: [];
        foreach ($pend as $pg) if ((string)$pg['id'] === (string)($in['page'] ?? '')) {
            $neu = ['page' => $pg['id'], 'name' => $pg['name'], 'tok' => $pg['access_token'], 'at' => time()];
            file_put_contents(fbFile(), json_encode($neu)); @unlink(fbFile() . '.pending');
            $neu = igKonto($neu, true);
            out(['ok' => true, 'name' => $pg['name'], 'ig' => $neu['igName'] ?? '', 'igErr' => $neu['igErr'] ?? '']);
        }
        fail('Seite nicht gefunden – bitte neu verbinden');
    }
    $app = preg_replace('/\D/', '', (string)($in['app'] ?? '')); $sec = trim((string)($in['secret'] ?? '')); $tok = trim((string)($in['token'] ?? ''));
    if ($app === '' || $sec === '' || $tok === '') fail('Bitte App-ID, App-Geheimcode und Zugangsschlüssel eintragen');
    $l = fbHttp('GET', 'oauth/access_token', ['grant_type' => 'fb_exchange_token', 'client_id' => $app, 'client_secret' => $sec, 'fb_exchange_token' => $tok]);
    if (empty($l['access_token'])) fail('Facebook: ' . ($l['error']['message'] ?? 'Schlüssel wurde nicht angenommen'));
    $pg = fbHttp('GET', 'me/accounts', ['access_token' => $l['access_token'], 'fields' => 'id,name,access_token', 'limit' => 100]);
    $pages = array_values(array_filter((array)($pg['data'] ?? []), function ($x) { return !empty($x['access_token']); }));
    if (!$pages) fail('Facebook: keine Seite gefunden – beim Zugangsschlüssel die Seite „Official WBU“ mit auswählen');
    file_put_contents(fbFile() . '.pending', json_encode($pages));
    out(['ok' => true, 'pages' => array_map(function ($x) { return ['id' => $x['id'], 'name' => $x['name']]; }, $pages)]);

case 'c_me':
    $me = clubByToken($in['tok'] ?? '');
    if (!$me) fail('Bitte neu einloggen', 403);
    out(['ok' => true, 'me' => $me + ['super' => isSuper($me)]]);

case 't_admin':      // WBU Sports: alle veröffentlichten Turniere (auch geschlossene) – nur für Veranstalter
case 't_admin_del':  // … und ein Turnier löschen (nur mit WBU-Passwort)
    $me = needLogin($in['tok'] ?? '');
    if ($me['rolle'] !== 'veranstalter') fail('Nur für Veranstalter', 403);
    if ($a === 't_admin_del') {
        if (!hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')))) fail('Falsches WBU-Passwort', 403);
        $f = tufile($in['tid'] ?? ''); if (!file_exists($f)) fail('Nicht gefunden', 404);
        rename($f, $f . '.geloescht-' . date('Ymd-His'));
        out(['ok' => true]);
    }
    $list = [];
    foreach (glob("$DIR/tu_*.json") as $f) {
        $t = json_decode(@file_get_contents($f), true); if (!is_array($t)) continue;
        $p = tPublic($t); $p['created'] = $t['created'] ?? 0; $p['open'] = !empty($t['open']); $p['owner'] = $t['owner'] ?? ''; $list[] = $p;
    }
    usort($list, function ($x, $y) { return strcmp($x['date'], $y['date']) ?: $x['created'] - $y['created']; });
    out(['ok' => true, 'turniere' => $list]);

case 'c_setrole':   // eigenes Konto: Rolle ändern (z. B. Verein -> Veranstalter)
    $rolle = (string)($in['rolle'] ?? '');
    if (!in_array($rolle, ['club', 'trainer', 'einzel', 'veranstalter', 'sup', 'ref', 'sonst'], true)) fail('Unbekannte Rolle');
    $me = needLogin($in['tok'] ?? '');
    if (empty($me['email']) || strpos($me['email'], '@') === false) fail('Nicht möglich', 403);
    withClubs(function (&$c) use ($me, $rolle) { $c[$me['email']]['rolle'] = $rolle; }, true);
    out(['ok' => true, 'me' => clubByToken($in['tok'] ?? '')]);

case 'c_logo_set':  // eigenes Konto: ein Logo (Verein/Veranstalter) für Urkunden hochladen – ersetzt das alte
    $me = needLogin($in['tok'] ?? '');
    if (empty($me['email']) || strpos($me['email'], '@') === false) fail('Nur mit eigenem Konto möglich', 403);
    [$data, $ext] = decodeFile($in['data'] ?? '', 3000000);
    if ($ext !== 'jpg' && $ext !== 'png') fail('Das Logo muss ein Bild sein (JPG oder PNG)');
    $id = substr(hash('sha256', 'logo|' . $me['email']), 0, 14);
    foreach (['jpg', 'png'] as $e) @unlink(docdir() . "/logo_$id.$e");
    file_put_contents(docdir() . "/logo_$id.$ext", $data);
    withClubs(function (&$c) use ($me, $ext) { $c[$me['email']]['logo'] = $ext; $c[$me['email']]['logoAt'] = time(); }, true);
    out(['ok' => true, 'id' => $id]);

case 'c_logos':     // eingeloggt: alle hochgeladenen Logos (eigenes zuerst) – zum Auswählen für die Urkunde
    $me = needLogin($in['tok'] ?? '');
    $list = withClubs(function (&$c) use ($me) { $L = [];
        foreach ($c as $em => $x) if (!empty($x['logo'])) {
            $id = substr(hash('sha256', 'logo|' . $em), 0, 14);
            $L[] = ['id' => $id, 'name' => trim((string)($x['club'] ?? '')) ?: (string)($x['trainer'] ?? ''), 'own' => $em === ($me['email'] ?? ''), 'v' => (int)($x['logoAt'] ?? 0)];
        }
        usort($L, fn($a, $b) => $b['own'] <=> $a['own'] ?: strcasecmp($a['name'], $b['name']));
        return $L; });
    out(['ok' => true, 'logos' => $list]);

case 'c_logo':      // Logo-Bild (öffentlich lesbar, wie auf einer Urkunde)
    $id = preg_replace('/[^a-f0-9]/', '', (string)($_GET['id'] ?? ''));
    foreach (['png', 'jpg'] as $e) if ($id !== '' && file_exists(docdir() . "/logo_$id.$e")) sendFile(docdir() . "/logo_$id.$e", $e, "logo.$e");
    fail('Kein Logo', 404);

case 't_find':      // öffentlich: offenes Turnier über den Namen finden (z. B. Banner „DM 2027“ auf der Startseite)
    $words = array_filter(preg_split('/\s+/', mb_strtolower(txt($in['q'] ?? ($_GET['q'] ?? ''), 80))));
    if (!$words) fail('Suchbegriff fehlt');
    $best = null;
    foreach (glob("$DIR/tu_*.json") as $f) { $t = json_decode((string)@file_get_contents($f), true);
        if (!is_array($t) || empty($t['open'])) continue; $n = mb_strtolower((string)($t['name'] ?? ''));
        $ok = true; foreach ($words as $w) if (mb_strpos($n, $w) === false) $ok = false;
        if ($ok && (!$best || strcmp((string)$t['date'], (string)$best['date']) < 0)) $best = $t; }
    if (!$best) fail('Turnier nicht gefunden', 404);
    out(['ok' => true, 'tid' => $best['id']]);

case 't_info':      // öffentlich (ohne Login): Turnierseite zum Informieren – Plakat, Ausschreibung, Eckdaten
    $t = json_decode((string)@file_get_contents(tufile($in['tid'] ?? ($_GET['tid'] ?? ''))), true);
    if (!is_array($t)) fail('Turnier nicht gefunden', 404);
    $p = tPublic($t); unset($p['iban'], $p['bic'], $p['inhaber']);
    $p['docs'] = array_intersect_key((array)($t['docs'] ?? []), ['plakat' => 1, 'aus' => 1, 'ablauf' => 1, 'haft' => 1]);
    if ($lid = tLid($t['id'] ?? '')) $p['lid'] = $lid;   // Live-Seite dieses Turniers (Fight Card + Brackets)
    out(['ok' => true, 't' => $p]);

case 't_list':
    needLogin($in['tok'] ?? '');
    $list = [];
    foreach (glob("$DIR/tu_*.json") as $f) {
        $t = json_decode(@file_get_contents($f), true);
        if (!is_array($t) || empty($t['open'])) continue;
        if ($t['date'] && $t['date'] < date('Y-m-d', time() - 86400)) continue; // vorbei
        $p = tPublic($t); $p['offen'] = tOffen($t);
        $list[] = $p;
    }
    usort($list, function ($x, $y) { return strcmp($x['date'], $y['date']); });
    out(['ok' => true, 'turniere' => $list]);

case 't_get':
    needLogin($in['tok'] ?? '');
    $r = withTurnier($in['tid'] ?? '', function (&$t) { $p = tPublic($t); $p['offen'] = tOffen($t); if ($lid = tLid($t['id'] ?? '')) $p['lid'] = $lid; return $p; });
    out(['ok' => true, 'turnier' => $r]);

case 't_register':
    $r = $in['r'] ?? null;
    if (!is_array($r)) fail('Angaben fehlen');
    if (!empty($r['website'])) out(['ok' => true, 'no' => 0]); // Spam-Falle
    $reg = ['vorname' => txt($r['vorname'] ?? '', 60), 'name' => txt($r['name'] ?? '', 60),
            'geb' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['geb'] ?? '') ? $r['geb'] : '',
            'sex' => ($r['sex'] ?? '') === 'w' ? 'w' : 'm', 'verein' => txt($r['verein'] ?? '', 100), 'land' => txt($r['land'] ?? '', 60),
            'trainer' => txt($r['trainer'] ?? '', 100), 'email' => txt($r['email'] ?? '', 120), 'tel' => txt($r['tel'] ?? '', 40),
            'sp' => txt($r['sp'] ?? '', 4), 'nr' => (int)($r['nr'] ?? 0), 'kg' => txt($r['kg'] ?? '', 8), 'klasse' => txt($r['klasse'] ?? '', 80),
            'bem' => txt($r['bem'] ?? '', 500), 'betreuer' => txt($r['betreuer'] ?? '', 200),
            'cm' => txt($r['cm'] ?? '', 5)];
    if ($reg['vorname'] === '' || $reg['name'] === '' || $reg['geb'] === '') fail('Bitte Vorname, Name und Geburtsdatum angeben');
    if (!filter_var($reg['email'], FILTER_VALIDATE_EMAIL)) fail('Bitte eine gültige E-Mail-Adresse angeben');
    if ($reg['nr'] < 100 || $reg['nr'] > 1000 || $reg['klasse'] === '') fail('Bitte eine Klasse wählen');
    $files = is_array($r['files'] ?? null) ? $r['files'] : [];
    $club = clubByToken($in['tok'] ?? '');
    if (!$club) fail('Bitte zuerst einloggen', 401);
    if (!in_array($club['rolle'], ['club', 'trainer', 'einzel', 'veranstalter'], true) || $club['email'] === '__veranstalter__') fail('Sportler anmelden können nur Clubs, Trainer, Einzelsportler und Veranstalter', 403);
    $reg['club'] = $club['email'];
    if ($reg['verein'] === '') $reg['verein'] = $club['club'];
    $res = withTurnier($in['tid'] ?? '', function (&$t) use ($reg, $files) {
        if (!tOffen($t)) fail('Die Anmeldung für dieses Turnier ist geschlossen', 403);
        if (!in_array($reg['sp'], $t['sports'], true)) fail('Diese Sportart wird bei diesem Turnier nicht angeboten');
        foreach ($t['regs'] as $x) {
            if (regAlive($t, $x) && $x['nr'] === $reg['nr'] && $x['geb'] === $reg['geb']
                && mb_strtolower($x['name'] . $x['vorname']) === mb_strtolower($reg['name'] . $reg['vorname'])) fail('Dieser Sportler ist in dieser Klasse bereits angemeldet');
        }
        if (count($t['regs']) >= 3000) fail('Teilnehmerzahl erreicht', 403);
        $reg['id'] = bin2hex(random_bytes(6)); $reg['no'] = $t['nextNo']++; $reg['at'] = time(); $reg['paid'] = false;
        // Unterschriebene Erklärungen: Pflicht je nach Alter – erst damit ist der Sportler freigegeben
        // Pflicht-Unterlagen: können gleich oder später (unter „Meine Anmeldungen“) hochgeladen werden – wie beim Startgeld
        $need = needDocs($t, $reg); $reg['docs'] = []; $reg['need'] = $need;
        if (in_array('attest', $need, true) && !empty($files['attest']['data'])) $reg['attestDate'] = attestOk($t, $files['attest']['datum'] ?? '');
        foreach ($need as $k) if (!empty($files[$k]['data'])) saveRegDoc($t, $reg, $k, $files[$k]);
        if (!empty($files['foto']['data'])) {      // Foto des Sportlers (freiwillig)
            [$data, $ext] = decodeFile($files['foto']['data'], 6000000);
            if ($ext !== 'jpg' && $ext !== 'png') fail('Das Foto muss ein Bild (JPG/PNG) sein');
            file_put_contents(docdir() . "/r_{$t['id']}_{$reg['id']}_foto.$ext", $data);
            $reg['foto'] = $ext;
            if ($k = kopfOk($files['foto']['kopf'] ?? null)) $reg['kopf'] = $k;
        }
        $reg['frei'] = !docsMiss($reg);
        // Warenkorb des Vereins für dieses Turnier (ein Zahlungscode für alle Sportler darin)
        if (!empty($t['fee'])) {
            $t['orders'] = $t['orders'] ?? [];
            $oid = null;
            foreach ($t['orders'] as $o) if ($o['club'] === $reg['club'] && ostat($o) === 'cart') $oid = $o['id'];
            if (!$oid) {
                $oid = bin2hex(random_bytes(5));
                $t['orders'][$oid] = ['id' => $oid, 'code' => newCode($t), 'club' => $reg['club'], 'verein' => $reg['verein'], 'created' => time(), 'due' => dueTs($t, time()), 'closed' => null];
            }
            $reg['oid'] = $oid; $reg['fee'] = $t['fee'];
        } else $reg['fee'] = 0;
        $t['regs'][] = $reg;
        recalcFees($t);
        return ['no' => $reg['no'], 'name' => $t['name'], 'reg' => $reg, 'tid' => $t['id']];
    }, true);
    $rg = $res['reg']; $tid0 = $res['tid']; unset($res['reg'], $res['tid']);
    withKaempfer(function (&$k) use ($rg, $tid0) { kPut($k, kFromReg($rg), 't:' . $tid0); });
    out(['ok' => true] + $res);


case 't_import':   // Veranstalter: in WBU Sports eingetragene / vorab gemeldete Sportler online eintragen
    $list = $in['list'] ?? [];
    if (!is_array($list)) fail('Liste fehlt');
    $r = withTurnier($in['tid'] ?? '', function (&$t) use ($in, $list) {
        if (!tKeyOk($t, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        $ids = []; $neu = [];
        foreach (array_slice($list, 0, 500) as $x) {
            $full = txt($x['name'] ?? '', 120); $vn = txt($x['vn'] ?? '', 60); $nn = txt($x['nn'] ?? '', 60);
            if ($vn === '' && $nn === '') { $p = strrpos($full, ' '); $vn = $p === false ? $full : substr($full, 0, $p); $nn = $p === false ? '' : substr($full, $p + 1); }
            $reg = ['vorname' => $vn, 'name' => $nn, 'geb' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $x['geb'] ?? '') ? $x['geb'] : '',
                    'sex' => in_array($x['sex'] ?? '', ['m', 'w'], true) ? $x['sex'] : ((int)($x['nr'] ?? 0) === 1000 ? 'x' : 'm'),
                    'verein' => txt($x['verein'] ?? '', 100), 'land' => '', 'trainer' => txt($x['trainer'] ?? '', 100), 'email' => '', 'tel' => '',
                    'sp' => txt($x['sp'] ?? '', 4), 'nr' => (int)($x['nr'] ?? 0), 'kg' => txt($x['kg'] ?? '', 8), 'klasse' => txt($x['klasse'] ?? '', 80),
                    'bem' => 'vom Veranstalter eingetragen', 'betreuer' => '', 'cm' => '',
                    'id' => bin2hex(random_bytes(6)), 'no' => $t['nextNo']++, 'at' => time(), 'paid' => false, 'docs' => [], 'need' => [], 'frei' => true,
                    'club' => 'veranstalter', 'fee' => $t['fee']];
            $t['regs'][] = $reg;
            $ids[(string)($x['pid'] ?? '')] = $reg['id'];
            $neu[] = $reg;
        }
        return ['ids' => $ids, 'neu' => $neu, 'tid' => $t['id']];
    }, true);
    $neu = $r['neu']; $tid0 = $r['tid']; unset($r['neu'], $r['tid']);
    if ($neu) withKaempfer(function (&$k) use ($neu, $tid0) { foreach ($neu as $rg) kPut($k, kFromReg($rg), 't:' . $tid0); });
    out(['ok' => true] + $r);


case 't_my':        // Verein: eigene Anmeldungen, Warenkorb, Zahlungen
    $club = needLogin($in['tok'] ?? '');
    $r = withTurnier($in['tid'] ?? '', function (&$t) use ($club) {
        $os = [];
        foreach (($t['orders'] ?? []) as $o) if ($o['club'] === $club['email']) $os[] = orderView($t, $o);
        usort($os, function ($a, $b) { return $b['created'] - $a['created']; });
        $mine = [];
        foreach ($t['regs'] as $x) if (($x['club'] ?? '') === $club['email'] && regAlive($t, $x))
            $mine[] = ['id' => $x['id'], 'vorname' => $x['vorname'], 'name' => $x['name'], 'nr' => $x['nr'], 'need' => $x['need'] ?? [], 'docs' => array_keys((array)($x['docs'] ?? [])),
                       'miss' => docsMiss($x), 'docDue' => $x['docDue'] ?? null, 'attestDate' => $x['attestDate'] ?? null];
        $staff = []; foreach (($t['staff'] ?? []) as $x) if ($x['club'] === $club['email']) $staff[] = ['id' => $x['id'], 'name' => $x['name'], 'rolle' => $x['rolle'], 'foto' => !empty($x['foto']), 'kopf' => $x['kopf'] ?? null];
        return ['staff' => $staff, 'staffMax' => staffMax(myAthletes($t, $club['email'])), 'rechnungAb' => invoiceFrom($t), 'regs' => $mine, 'year' => substr($t['date'] ?: date('Y-m-d'), 0, 4), 'orders' => $os, 'bank' => ['inhaber' => $t['inhaber'], 'iban' => $t['iban'], 'bic' => $t['bic']], 'schluss' => $t['schluss'] ?: $t['date']];
    });
    out(['ok' => true] + $r);

case 't_staff_add':  // Verein/Trainer: Trainer oder Betreuer fürs Turnier anmelden (für die Akkreditierung, kostenlos)
    $club = needLogin($in['tok'] ?? '');
    if (empty($club['email']) || strpos($club['email'], '@') === false) fail('Nur mit eigenem Konto möglich', 403);
    $name = txt($in['name'] ?? '', 80); $rolle = ($in['rolle'] ?? '') === 'trainer' ? 'trainer' : 'betreuer';
    if (mb_strlen($name) < 3) fail('Bitte Vor- und Nachnamen angeben');
    $r = withTurnier($in['tid'] ?? '', function (&$t) use ($club, $name, $rolle, $in) {
        $mine = array_values(array_filter($t['staff'] ?? [], fn($x) => $x['club'] === $club['email']));
        $n = myAthletes($t, $club['email']); $max = staffMax($n)[$rolle];
        if ($n === 0) fail('Bitte zuerst Sportler anmelden – dann sind 1 Trainer und 2 Betreuer frei (ab 6 Sportlern bis zu 4 Betreuer).');
        $has = count(array_filter($mine, fn($x) => $x['rolle'] === $rolle));
        if ($has >= $max) fail($rolle === 'trainer' ? 'Es ist schon ein Trainer angemeldet – pro Team ist 1 Trainer frei.'
            : "Es sind schon $max Betreuer angemeldet – laut Ausschreibung sind 2 Betreuer pro angefangene 5 Sportler frei, höchstens 4 pro Team. Weitere zahlen Eintritt.");
        foreach ($mine as $x) if (mb_strtolower($x['name']) === mb_strtolower($name)) fail('Diese Person ist schon angemeldet');
        $s = ['id' => bin2hex(random_bytes(6)), 'club' => $club['email'], 'verein' => $club['club'] ?: $club['trainer'], 'name' => $name, 'rolle' => $rolle, 'at' => time()];
        if (!empty($in['foto'])) { [$data, $ext] = decodeFile($in['foto'], 6000000); if ($ext !== 'jpg' && $ext !== 'png') fail('Das Foto muss ein Bild sein (JPG/PNG)');
            file_put_contents(docdir() . "/s_{$t['id']}_{$s['id']}.$ext", $data); $s['foto'] = $ext; if ($k = kopfOk($in['kopf'] ?? null)) $s['kopf'] = $k; }
        $t['staff'][] = $s; return ['id' => $s['id']];
    }, true);
    out(['ok' => true] + $r);

case 't_staff_del':
    $club = needLogin($in['tok'] ?? '');
    withTurnier($in['tid'] ?? '', function (&$t) use ($club, $in) {
        $keep = [];
        foreach (($t['staff'] ?? []) as $x) { if ($x['id'] === ($in['id'] ?? '') && $x['club'] === $club['email']) { if (!empty($x['foto'])) @unlink(docdir() . "/s_{$t['id']}_{$x['id']}.{$x['foto']}"); continue; } $keep[] = $x; }
        $t['staff'] = $keep;
    }, true);
    out(['ok' => true]);

case 't_staffdoc':   // Foto eines Trainers/Betreuers: eigener Verein (tok) oder Veranstalter (key)
    $tid = (string)($_GET['tid'] ?? ''); $sid = (string)($_GET['sid'] ?? '');
    $t = json_decode((string)@file_get_contents(tufile($tid)), true);
    if (!is_array($t)) fail('Nicht gefunden', 404);
    $me = clubByToken((string)($_GET['tok'] ?? ''));
    foreach (($t['staff'] ?? []) as $x) if ($x['id'] === $sid && !empty($x['foto']) && (tKeyOk($t, (string)($_GET['key'] ?? '')) || ($me && $me['email'] === $x['club'])))
        sendFile(docdir() . "/s_{$tid}_{$sid}.{$x['foto']}", $x['foto'], 'foto.' . $x['foto']);
    fail('Kein Foto', 404);

case 't_akk':        // Veranstalter: alle Personen für Akkreditierungskarten (Sportler im System + Trainer/Betreuer)
    $r = withTurnier($in['tid'] ?? '', function (&$t) use ($in) {
        if (!tKeyOk($t, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        $L = [];
        foreach ($t['regs'] as $x) if (regIn($t, $x))
            $L[] = ['k' => 'r', 'id' => $x['id'], 'name' => trim($x['vorname'] . ' ' . $x['name']), 'verein' => $x['verein'], 'rolle' => 'sportler', 'klasse' => $x['klasse'], 'nr' => $x['nr'],
                    'foto' => !empty($x['foto']), 'kopf' => $x['kopf'] ?? null, 'sig' => akkSig($t['id'], 'r', $x['id'])];
        foreach (($t['staff'] ?? []) as $x)
            $L[] = ['k' => 's', 'id' => $x['id'], 'name' => $x['name'], 'verein' => $x['verein'], 'rolle' => $x['rolle'], 'klasse' => '', 'nr' => 0,
                    'foto' => !empty($x['foto']), 'kopf' => $x['kopf'] ?? null, 'sig' => akkSig($t['id'], 's', $x['id'])];
        return ['list' => $L, 'name' => $t['name'], 'date' => $t['date'], 'ort' => $t['ort'] ?? ''];
    });
    out(['ok' => true] + $r);

case 't_kopf':       // Veranstalter: Kopf-Ausschnitt eines Fotos festlegen
    $k = kopfOk($in['kopf'] ?? null); if (!$k) fail('Ausschnitt fehlerhaft');
    withTurnier($in['tid'] ?? '', function (&$t) use ($in, $k) {
        if (!tKeyOk($t, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        $list = ($in['kind'] ?? '') === 's' ? 'staff' : 'regs';
        foreach (($t[$list] ?? []) as $i => $x) if ($x['id'] === ($in['id'] ?? '')) { $t[$list][$i]['kopf'] = $k; return; }
        fail('Nicht gefunden', 404);
    }, true);
    out(['ok' => true]);

case 't_akkcheck':   // öffentlich: QR-Code einer Akkreditierungskarte prüfen (Einlass)
    $c = explode('.', (string)($in['c'] ?? ($_GET['c'] ?? '')));
    if (count($c) !== 4) out(['ok' => true, 'valid' => false]);
    [$tid, $kind, $id, $sig] = $c;
    $t = json_decode((string)@file_get_contents(tufile($tid)), true);
    if (!is_array($t) || !hash_equals(akkSig($tid, $kind, $id), $sig)) out(['ok' => true, 'valid' => false]);
    $p = null;
    if ($kind === 'r') { foreach ($t['regs'] as $x) if ($x['id'] === $id && regIn($t, $x)) $p = ['name' => trim($x['vorname'] . ' ' . $x['name']), 'verein' => $x['verein'], 'rolle' => 'sportler', 'klasse' => $x['klasse']]; }
    else foreach (($t['staff'] ?? []) as $x) if ($x['id'] === $id) $p = ['name' => $x['name'], 'verein' => $x['verein'], 'rolle' => $x['rolle'], 'klasse' => ''];
    out(['ok' => true, 'valid' => (bool)$p, 'p' => $p, 'turnier' => $t['name'], 'date' => $t['date']]);

case 't_mydoc':     // Verein: fehlende Unterlage eines eigenen Sportlers nachreichen
    $club = needLogin($in['tok'] ?? '');
    $r = withTurnier($in['tid'] ?? '', function (&$t) use ($club, $in) {
        $k = (string)($in['kind'] ?? '');
        foreach ($t['regs'] as &$x) if ($x['id'] === ($in['rid'] ?? '') && ($x['club'] ?? '') === $club['email']) {
            if (!regAlive($t, $x)) fail('Dieser Sportler ist nicht mehr angemeldet (Frist abgelaufen)');
            if (!in_array($k, (array)($x['need'] ?? []), true)) fail('Diese Unterlage wird für diesen Sportler nicht gebraucht');
            if (empty($in['data'])) fail('Bitte eine Datei wählen');
            if ($k === 'attest') $x['attestDate'] = attestOk($t, $in['datum'] ?? '');
            saveRegDoc($t, $x, $k, ['data' => $in['data'], 'name' => $in['name'] ?? $k]);
            return ['miss' => docsMiss($x)];
        }
        fail('Nicht gefunden', 404);
    }, true);
    out(['ok' => true] + $r);

case 't_invoice':   // Rechnung herunterladen: Verein (eigene, bezahlte Bestellung) oder Veranstalter (Schlüssel)
    $GLOBALS['INV_LANG'] = in_array($_GET['lang'] ?? ($in['lang'] ?? ''), ['en', 'es', 'fr', 'ru'], true) ? ($_GET['lang'] ?? $in['lang']) : 'de';
    $in2 = $in + $_GET;
    $club = clubByToken($in2['tok'] ?? '');
    $res = withTurnier($in2['tid'] ?? '', function (&$t) use ($in2, $club) {
        $o = &$t['orders'][$in2['oid'] ?? ''];
        if (empty($o)) fail('Nicht gefunden', 404);
        $own = $club && (($o['club'] ?? '') === $club['email'] || $club['rolle'] === 'veranstalter');
        if (!$own && !tKeyOk($t, $in2['key'] ?? '')) fail('Nicht berechtigt', 403);
        if (ostat($o) !== 'paid') fail('Die Rechnung gibt es, sobald die Zahlung eingegangen ist.');
        if (time() < invoiceFrom($t)) fail('Die Rechnung wird am ' . date('d.m.Y', invoiceFrom($t)) . ' erstellt (Tag nach der Veranstaltung).');
        if (!empty($o['inv']['pre'])) { $o['inv']['items'] = orderInvItems($t, $o); $o['inv']['date'] = invoiceFrom($t); $o['inv']['paid'] = ((int)($o['paid'] ?? 0) > 1e9 ? (int)$o['paid'] : time()); unset($o['inv']['pre']); }
        if (empty($o['inv'])) {
            $ts = invoiceFrom($t);
            $items = [];
            foreach ($t['regs'] as $x) if (($x['oid'] ?? '') === $o['id'] && empty($x['storno']))
                $items[] = ['text' => 'Startgeld ' . trim(explode(' – ', $t['name'])[0]) . ': ' . $x['vorname'] . ' ' . $x['name'] . ' (Kat. ' . $x['nr'] . ')', 'fee' => (float)$x['fee']];
            $cl = json_decode((string)@file_get_contents(clubsFile()), true) ?: [];
            $t['invSeq'] = (int)($t['invSeq'] ?? 0) + 1;
            $o['inv'] = ['no' => invPrefix($t) . '-' . sprintf('%04d', $t['invSeq']), 'date' => $ts, 'paid' => ((int)($o['paid'] ?? 0) > 1e9 ? (int)$o['paid'] : time()), 'items' => $items, 'name' => $cl[$o['club']]['trainer'] ?? ''];
        }
        return ['inv' => $o['inv'], 'o' => $o, 't' => $t];
    }, true);
    $pdf = invoicePdf($res['t'], $res['o'], $res['inv']);
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="WBU-Rechnung-' . $res['inv']['no'] . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf; exit;

case 't_checkout':  // Verein: Anmeldung abschließen -> Summe steht fest, jetzt überweisen
case 't_cartdel':   // Verein: Sportler aus dem Warenkorb nehmen
    $club = needLogin($in['tok'] ?? '');
    $r = withTurnier($in['tid'] ?? '', function (&$t) use ($club, $in, $a) {
        if ($a === 't_cartdel') {
            foreach ($t['regs'] as &$x) if ($x['id'] === ($in['rid'] ?? '') && ($x['club'] ?? '') === $club['email']) {
                $o = $t['orders'][$x['oid'] ?? ''] ?? null;
                if (!$o || ostat($o) !== 'cart') fail('Nur Sportler einer noch nicht abgeschlossenen Anmeldung können entfernt werden');
                $x['storno'] = true; unset($x);
                recalcFees($t);
                return ['ok' => 1];
            }
            fail('Nicht gefunden', 404);
        }
        if (!isset($t['orders'][$in['oid'] ?? ''])) fail('Anmeldung nicht gefunden', 404);
        $o = &$t['orders'][$in['oid']];
        if ($o['club'] !== $club['email'] || ostat($o) !== 'cart') fail('Diese Anmeldung kann nicht abgeschlossen werden');
        if (orderTotal($t, $o['id']) <= 0) fail('Die Anmeldung ist leer');
        orderClose($t, $o);
        return ['order' => orderView($t, $o)];
    }, true);
    out(['ok' => true] + $r);

case 't_pay':       // Veranstalter: Zahlungen aus dem Kontoauszug zuordnen (Betrag muss genau passen)
case 't_opaid':     // Veranstalter: Zahlung von Hand bestätigen / zurücknehmen
    $r = withTurnier($in['tid'] ?? '', function (&$t) use ($in, $a) {
        if (!tKeyOk($t, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        $res = [];
        if ($a === 't_opaid') {
            if (!isset($t['orders'][$in['oid'] ?? ''])) fail('Nicht gefunden', 404);
            $o = &$t['orders'][$in['oid']];
            if (!empty($in['paid'])) { $o['paid'] = time(); $o['paidAmt'] = orderTotal($t, $o['id']); $o['manual'] = true; payMail($t, $o); }
            else { $o['paid'] = null; $o['paidAmt'] = round(array_sum($o['tx'] ?? []), 2) ?: null; $o['manual'] = false; }
            return ['res' => []];
        }
        // Buchungen je Code sammeln: jede Buchung hat eine eigene Kennung, doppelt eingelesene Auszüge zählen nicht doppelt
        foreach ((array)($in['items'] ?? []) as $it) {
            $code = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)($it['code'] ?? '')));
            $amt = round((float)($it['amount'] ?? 0), 2);
            $ref = substr(preg_replace('/[^a-z0-9]/i', '', (string)($it['ref'] ?? '')), 0, 64) ?: md5($code . $amt);
            $found = null;
            foreach ($t['orders'] as $k => $o) if (str_replace('-', '', $o['code']) === $code) $found = $k;
            if ($found === null) { $res[] = ['code' => $it['code'], 'st' => 'unbekannt', 'amount' => $amt]; continue; }
            $o = &$t['orders'][$found];
            if ($amt > 0) { $o['tx'] = $o['tx'] ?? []; $o['tx'][$ref] = $amt; }
            unset($o);
        }
        $done = [];
        foreach ((array)($in['items'] ?? []) as $it) {
            $code = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)($it['code'] ?? '')));
            foreach ($t['orders'] as $k => $o) if (str_replace('-', '', $o['code']) === $code && !isset($done[$k])) {
                $done[$k] = 1;
                $o = &$t['orders'][$k];
                $total = orderTotal($t, $o['id']);
                $sum = round(array_sum($o['tx'] ?? []), 2);
                if (empty($o['manual'])) {
                    $o['paidAmt'] = $sum;
                    if (empty($o['closed'])) $o['closed'] = time();
                    $o['paid'] = ($sum + 0.004 >= $total && $total > 0) ? ($o['paid'] ?: time()) : null;
                }
                payMail($t, $o);
                $res[] = ['code' => $o['code'], 'verein' => $o['verein'], 'st' => !empty($o['paid']) ? ($sum > $total + 0.004 ? 'zu viel' : 'bezahlt') : 'zu wenig', 'total' => $total, 'amount' => $sum];
                unset($o);
            }
        }
        return ['res' => $res];
    }, true);
    out(['ok' => true] + $r);

case 't_regs':
    $r = withTurnier($in['tid'] ?? '', function (&$t) use ($in) {
        if (!tKeyOk($t, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        $regs = [];
        foreach ($t['regs'] as $x) { $x['paid'] = regPaid($t, $x); $x['alive'] = regAlive($t, $x); $x['ostat'] = !empty($x['oid']) && isset($t['orders'][$x['oid']]) ? ostat($t['orders'][$x['oid']]) : ($x['paid'] ? 'paid' : ''); $regs[] = $x; }
        $os = []; foreach (($t['orders'] ?? []) as $o) $os[] = orderView($t, $o);
        return ['regs' => $regs, 'orders' => $os, 'turnier' => tPublic($t), 'konten' => kontenZahl()];
    });
    out(['ok' => true] + $r);

case 't_paid':
case 't_del':
    withTurnier($in['tid'] ?? '', function (&$t) use ($in, $a) {
        if (!tKeyOk($t, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        foreach ($t['regs'] as &$x) if ($x['id'] === ($in['rid'] ?? '')) {
            if ($a === 't_paid') $x['paid'] = !empty($in['paid']); else $x['storno'] = !empty($in['storno']);
            return;
        }
        fail('Anmeldung nicht gefunden', 404);
    }, true);
    out(['ok' => true]);


case 'l_create':
    // Veranstalter-Passwort – oder das Konto des WBU-Präsidenten (Superadmin) ohne Passwort
    if (!orgPassOk($in['pass'] ?? '') && !isSuper(clubByToken($in['tok'] ?? ''))) fail('Falsches Passwort', 403);
    $l = ['id' => bin2hex(random_bytes(8)), 'key' => bin2hex(random_bytes(12)), 'created' => time(), 'updated' => time(), 'snap' => null, 'results' => new stdClass()];
    if (!empty($in['test'])) {   // Testveranstaltung: voll bedienbar, aber nirgends öffentlich (Liste, Startseite, Ergebnisse, Datenbank)
        $l['test'] = 1; $tdev = txt($in['tdev'] ?? '', 80);
        // „Alles zurücksetzen“: dieselbe Test-Live leeren statt eine neue anzulegen
        $rl = (string)($in['rlid'] ?? '');
        if (preg_match('/^[a-f0-9]{16}$/', $rl) && file_exists(lvfile($rl))) { $o = json_decode((string)@file_get_contents(lvfile($rl)), true);
            if (is_array($o) && !empty($o['test']) && hash_equals((string)($o['key'] ?? ''), (string)($in['rkey'] ?? ''))) { $l['id'] = $o['id']; $l['key'] = $o['key']; } }
        if ($tdev !== '') { $l['tdev'] = $tdev;   // je Gerät und Art (Gala/Turnier) nur eine Test-Live – alte Kopien wegräumen
            foreach (glob("$DIR/lv_*.json") as $f) { $o = json_decode((string)@file_get_contents($f), true);
                if (is_array($o) && !empty($o['test']) && ($o['tdev'] ?? '') === $tdev && ($o['id'] ?? '') !== $l['id']) @unlink($f); } }
    }
    if (file_put_contents(lvfile($l['id']), json_encode($l, JSON_UNESCAPED_UNICODE)) === false) fail('Speicherfehler – Schreibrechte für den Ordner „daten“ prüfen', 500);
    out(['ok' => true, 'lid' => $l['id'], 'key' => $l['key']]);

case 'l_push':
    $snap = $in['snap'] ?? null;
    if (!is_array($snap)) fail('Leerer Stand');
    $js = json_encode($snap, JSON_UNESCAPED_UNICODE);
    if (strlen($js) > 1500000) fail('Stand zu groß');
    withLive($in['lid'] ?? '', function (&$l) use ($in, $snap) {
        if (!tKeyOk($l, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        if (!empty($l['fc']) && (int)($snap['fcv'] ?? 0) < (int)$l['fc']['v'] && !empty($l['snap']['rows'])) { $snap['rows'] = $l['snap']['rows']; $snap['fcv'] = $l['fc']['v']; }
        if (trim((string)($snap['yt'] ?? '')) === '' && !empty($l['snap']['yt'])) $snap['yt'] = $l['snap']['yt'];
        $l['snap'] = $snap; $l['updated'] = time(); $GLOBALS['lvTest'] = !empty($l['test']);
    }, true);
    if (!empty($GLOBALS['lvTest'])) out(['ok' => true]);
    $sn = $snap; $lid = (string)$in['lid'];
    if (trim((string)($sn['name'] ?? '')) !== '') {
        $nk = count($sn['rows'] ?? []);
        neueVeranstaltungMail($sn['eid'] ?? ('l' . $lid), ($sn['type'] ?? '') === 'turnier' ? 'Turnier' : 'Gala', txt($sn['name']), txt($sn['date'] ?? '', 20), txt($sn['ort'] ?? ''),
            (($sn['type'] ?? '') === 'turnier' ? 'Kämpfe in der Kampfliste: ' : 'Kämpfe auf der Fight Card: ') . $nk, 'https://www.wbu-boxing.com/live/?l=' . $lid, $in['tok'] ?? '');
    }
    if (is_array($in['k'] ?? null) && $in['k']) withKaempfer(function (&$k) use ($in, $lid) { foreach (array_slice($in['k'], 0, 600) as $x) if (is_array($x)) kPut($k, $x, 'l:' . $lid); });
    out(['ok' => true]);

case 'l_pull':
    $r = withLive($in['lid'] ?? '', function (&$l) use ($in) {
        if (!tKeyOk($l, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        return ['results' => $l['results'], 'fc' => $l['fc'] ?? null];
    });
    out(['ok' => true] + $r);

// ---- Gala: Fight Card vom Supervisor ändern (Scorecard oder WBU-Sports-Konto) ----
case 'l_fc':
case 'l_grant':
    $lid = (string)($in['lid'] ?? '');
    $okPass = hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')));
    $okEv = false;   // Supervisor im Browser: seine Scorecard-Veranstaltung (mit WBU-Passwort angelegt) gehört zu dieser Gala
    if (!$okPass && !empty($in['ev'])) { $e = json_decode((string)@file_get_contents(evfile((string)$in['ev'])), true); $okEv = is_array($e) && tKeyOk($e, $in['key'] ?? '') && ($e['lid'] ?? '') === $lid; }
    $acc = clubByToken($in['tok'] ?? '');
    $r = withLive($lid, function (&$l) use ($in, $a, $okPass, $okEv, $acc) {
        $g = (array)($l['grants'] ?? []);
        $okAcc = $acc && isset($g[$acc['email']]);
        if (!$okPass && !$okEv && !$okAcc) fail('Nicht berechtigt – bitte als Supervisor mit dem WBU-Passwort anmelden', 403);
        if ($acc && ($okPass || $okEv)) { $g[$acc['email']] = time(); $l['grants'] = $g; }   // Konto für diese Veranstaltung freischalten
        $l['sup'] = time();   // Supervisor ist verbunden -> Live-Monitor auf der Startseite
        if ($a === 'l_grant') return [];
        if (($l['snap']['type'] ?? '') !== 'gala') fail('Nur bei Galas möglich');
        $fs = [];
        foreach (array_slice((array)($in['fights'] ?? []), 0, 80) as $f) {
            if (!is_array($f)) continue;
            $x = ['id' => preg_replace('/[^A-Za-z0-9_-]/', '', (string)($f['id'] ?? '')) ?: bin2hex(random_bytes(5))];
            foreach (['red', 'blue', 'rl', 'rg', 'rw', 'rv', 'bl', 'bg', 'bw', 'bv', 'cls', 'cls0', 'title', 'kind', 'dur'] as $k) $x[$k] = txt($f[$k] ?? '', 120);
            $x['rounds'] = max(1, min(12, (int)($f['rounds'] ?? 6)));
            $fs[] = $x;
        }
        $v = (int)round(microtime(true) * 1000);
        $by = txt($in['by'] ?? ($acc['trainer'] ?? 'Supervisor'));
        $l['fc'] = ['v' => $v, 'by' => $by, 'fights' => $fs];
        // Stand für Punktrichter, WBU Live und WBU Time sofort anpassen (auch wenn der Veranstalter gerade nicht online ist)
        $old = []; foreach (($l['snap']['rows'] ?? []) as $row) $old[$row['mid'] ?? ''] = $row;
        $rows = [];
        foreach ($fs as $i => $f) {
            $o = $old[$f['id']] ?? [];
            $rows[] = ['mid' => $f['id'], 'no' => $i + 1, 'rd' => $f['title'], 'kl' => implode(' · ', array_filter([$f['cls'], $f['kind']])), 'a' => $f['red'], 'ac' => '',
                       'b' => $f['blue'], 'bc' => '', 'done' => !empty($o['done']), 'ai' => fcInfo($f, 'r', $l['snap']['date'] ?? ''), 'bi' => fcInfo($f, 'b', $l['snap']['date'] ?? ''),
                       'rounds' => $f['rounds'], 'dur' => $f['dur'], 'kind' => $f['kind'], 'res' => $o['res'] ?? '', 'f' => $f];
        }
        foreach ($old as $mid => $o) if (!empty($o['done']) && !in_array($mid, array_column($fs, 'id'), true)) $rows[] = $o;   // gewertete Kämpfe bleiben
        $l['snap']['rows'] = $rows; $l['snap']['fcv'] = $v; $l['snap']['fcBy'] = $by; $l['updated'] = time();
        return ['v' => $v];
    }, $a === 'l_fc' || ($acc && ($okPass || $okEv)));
    out(['ok' => true] + $r);

// ---- Resultate: Supervisor schließt die Veranstaltung ab -> Daten + PDF an den Server, E-Mail ans Büro, öffentliche Tabelle ----
case 'r_submit':
    $okPass = hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')));
    if (!$okPass && !empty($in['ev'])) { $e = json_decode((string)@file_get_contents(evfile((string)$in['ev'])), true); $okPass = is_array($e) && tKeyOk($e, $in['key'] ?? ''); }
    if (!$okPass) fail('Falsches WBU-Passwort', 403);
    $d = is_array($in['data'] ?? null) ? $in['data'] : fail('Keine Ergebnisse');
    $lid = preg_match('/^[a-f0-9]{16}$/', (string)($d['lid'] ?? '')) ? $d['lid'] : '';
    if ($lid !== '') { $lt = json_decode((string)@file_get_contents(lvfile($lid)), true); if (is_array($lt) && !empty($lt['test'])) out(['ok' => true, 'test' => true]); }   // Testveranstaltung: nichts in die Ergebnisse
    $T = function ($k, $n = 120) use ($d) { return txt($d[$k] ?? '', $n); };
    $grp = $lid ?: substr(sha1(mb_strtolower($T('name') . '|' . $T('date') . '|' . $T('ort'))), 0, 16);
    $fs = [];
    foreach (array_slice((array)($d['fights'] ?? []), 0, 150) as $f) {
        if (!is_array($f)) continue;
        $x = ['no' => (int)($f['no'] ?? 0)];
        foreach (['title', 'red', 'blue', 'ri', 'bi', 'dur', 'k', 'kn', 'w', 't', 'ref', 'art'] as $k) $x[$k] = txt($f[$k] ?? '', 160);
        $x['rounds'] = (int)($f['rounds'] ?? 0); $x['r'] = (int)($f['r'] ?? 0);
        $x['judges'] = [];
        foreach (array_slice((array)($f['judges'] ?? []), 0, 5) as $j) if (is_array($j)) $x['judges'][] = ['n' => txt($j['n'] ?? '', 80), 'r' => (int)($j['r'] ?? 0), 'b' => (int)($j['b'] ?? 0)];
        ligaSet($x, $f);
        $fs[] = $x;
    }
    // Bundesliga-Angaben fehlen (ältere App)? Aus dem Live-Stand von WBU Sports holen (gleiche Namen rot/blau)
    if ($lid !== '' && isset($lt) && is_array($lt)) foreach ($fs as &$x) { if (!empty($x['liga'])) continue;
        foreach ((array)($lt['snap']['rows'] ?? []) as $row) { $rf = $row['f'] ?? null;
            if (is_array($rf) && !empty($rf['liga']) && mb_strtolower(trim((string)($rf['red'] ?? ''))) === mb_strtolower($x['red']) && mb_strtolower(trim((string)($rf['blue'] ?? ''))) === mb_strtolower($x['blue'])) { ligaSet($x, $rf); break; } } }
    unset($x);
    $ring = max(1, (int)($d['ring'] ?? 1));
    $rec = ['grp' => $grp, 'lid' => $lid, 'type' => $T('type', 10) === 'turnier' ? 'turnier' : 'gala', 'name' => $T('name'), 'promoter' => $T('promoter'), 'ort' => $T('ort'),
            'date' => $T('date', 20), 'sup' => $T('sup'), 'arzt' => $T('arzt'), 'ring' => $ring, 'fights' => $fs, 'at' => time()];
    $f = "$DIR/res_" . substr(sha1($grp . '|' . $ring . '|' . mb_strtolower($rec['sup'])), 0, 20) . '.json';
    $again = file_exists($f);
    $old = $again ? json_decode((string)@file_get_contents($f), true) : null;
    if (is_array($old) && !empty($old['hidden'])) $rec['hidden'] = 1;
    if (file_put_contents($f, json_encode($rec, JSON_UNESCAPED_UNICODE)) === false) fail('Speicherfehler', 500);
    // E-Mail mit PDF ans Büro
    $title = ($rec['name'] ?: 'Veranstaltung') . ' · ' . $rec['ort'] . ' · ' . $rec['date'];
    $lines = [];
    foreach ($fs as $x) $lines[] = "Kampf {$x['no']}: {$x['red']} vs. {$x['blue']}" . ($x['title'] ? " ({$x['title']})" : '') . ' – ' . ($x['kn'] ?: 'ohne Ergebnis') .
        ($x['w'] ? ' – Sieger ' . ($x['w'] === 'R' ? $x['red'] : $x['blue']) : '') . ($x['r'] ? " – Runde {$x['r']}" . ($x['t'] ? " / {$x['t']}" : '') : '');
    $body = ($again ? "KORRIGIERTER Bericht\n\n" : '') . "Veranstaltung: $title\nArt: " . ($rec['type'] === 'turnier' ? 'Turnier' : 'Gala') . ($rec['promoter'] ? "\nPromoter: {$rec['promoter']}" : '') .
            "\nSupervisor: {$rec['sup']}\nRingarzt: {$rec['arzt']}" . ($ring > 1 ? "\nRing: $ring" : '') . "\n\n" . implode("\n", $lines) .
            "\n\nDie Ergebnisse stehen auf der Resultate-Seite: https://www.wbu-boxing.com/live/?resultate=1\n\nWorld Boxing Union";
    $pdf = base64_decode(preg_replace('/^data:[^,]*,/', '', (string)($in['pdf'] ?? '')), true);
    $host = preg_replace('/^www\./', '', preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? '')) ?: 'wbu-boxing.com';
    $bnd = 'wbu' . bin2hex(random_bytes(8));
    $hdr = "From: WBU Scorecard <noreply@$host>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$bnd\"";
    $msg = "--$bnd\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($body)) . "\r\n";
    if ($pdf && strlen($pdf) < 8000000 && substr($pdf, 0, 4) === '%PDF') {
        $fn = 'WBU-Bericht-' . preg_replace('/[^A-Za-z0-9-]+/', '_', $rec['date'] . '-' . $rec['ort']) . '.pdf';
        $msg .= "--$bnd\r\nContent-Type: application/pdf; name=\"$fn\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$fn\"\r\n\r\n" . chunk_split(base64_encode($pdf)) . "\r\n";
    }
    $msg .= "--$bnd--";
    $sent = @mail('info@wbu-boxing.com', '=?UTF-8?B?' . base64_encode(($again ? 'Korrektur: ' : '') . 'Ergebnisse ' . $title) . '?=', $msg, $hdr);
    out(['ok' => true, 'mail' => (bool)$sent]);

case 'r_import':   // Ergebnisse einer früheren Veranstaltung (z. B. aus der Draw-Liste) – nur mit WBU-Passwort (der einmalige Import-Schlüssel ist verbraucht)
    $okI = hash_equals('0000000000000000000000000000000000000000000000000000000000000000', hash('sha256', (string)($in['imp'] ?? '')));
    if (!$okI && !hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')))) fail('Nicht berechtigt', 403);
    $d = is_array($in['data'] ?? null) ? $in['data'] : fail('Keine Daten');
    $T = function ($k, $n = 120) use ($d) { return txt($d[$k] ?? '', $n); };
    $grp = substr(sha1(mb_strtolower($T('name') . '|' . $T('date') . '|' . $T('ort'))), 0, 16);
    $fs = [];
    foreach (array_slice((array)($d['fights'] ?? []), 0, 400) as $f) { if (!is_array($f)) continue;
        $x = ['no' => (int)($f['no'] ?? 0)]; foreach (['title', 'red', 'blue', 'ri', 'bi', 'dur', 'k', 'kn', 'w', 't', 'ref', 'art'] as $k) $x[$k] = txt($f[$k] ?? '', 160);
        $x['rounds'] = (int)($f['rounds'] ?? 0); $x['r'] = (int)($f['r'] ?? 0); $x['judges'] = []; $fs[] = $x; }
    $pe = function ($e) { return is_array($e) && trim((string)($e['n'] ?? '')) !== '' ? ['n' => txt($e['n'], 120), 'c' => txt($e['c'] ?? '', 120)] : null; };
    $pl = [];
    foreach (array_slice((array)($d['places'] ?? []), 0, 200) as $p) if (is_array($p)) $pl[] = ['kl' => txt($p['kl'] ?? '', 160), 'first' => $pe($p['first'] ?? null), 'second' => $pe($p['second'] ?? null), 'third' => array_values(array_filter(array_map($pe, (array)($p['third'] ?? []))))];
    $rec = ['grp' => $grp, 'lid' => '', 'type' => $T('type', 10) === 'gala' ? 'gala' : 'turnier', 'name' => $T('name'), 'promoter' => $T('promoter'), 'ort' => $T('ort'), 'date' => $T('date', 20),
            'sup' => $T('sup'), 'arzt' => $T('arzt'), 'ring' => 1, 'fights' => $fs, 'places' => $pl, 'at' => time(), 'import' => 1];
    if (file_put_contents("$DIR/res_" . substr(sha1($grp . '|import'), 0, 20) . '.json', json_encode($rec, JSON_UNESCAPED_UNICODE)) === false) fail('Speicherfehler', 500);
    out(['ok' => true, 'kaempfe' => count($fs), 'kategorien' => count($pl)]);

case 'r_list':
    $G = [];
    foreach (glob("$DIR/res_*.json") as $f) {
        $r = json_decode((string)@file_get_contents($f), true);
        if (!is_array($r) || (!empty($r['hidden']) && empty($in['all']))) continue;
        $g = &$G[$r['grp']];
        if (!$g) $g = ['id' => $r['grp'], 'type' => $r['type'], 'name' => $r['name'], 'promoter' => $r['promoter'], 'ort' => $r['ort'], 'date' => $r['date'], 'arzt' => $r['arzt'], 'sups' => [], 'fights' => [], 'at' => 0, 'hidden' => !empty($r['hidden']), 'lid' => $r['lid']];
        if (!empty($r['places'])) $g['places0'] = $r['places'];
        if ($r['sup'] !== '' && !in_array($r['sup'], $g['sups'], true)) $g['sups'][] = $r['sup'];
        foreach ($r['fights'] as $x) { $x['ring'] = $r['ring']; $g['fights'][] = $x; }
        $g['at'] = max($g['at'], $r['at']);
        unset($g);
    }
    foreach ($G as &$g) {
        usort($g['fights'], function ($a, $b) { return [$a['ring'], $a['no']] <=> [$b['ring'], $b['no']]; });
        if ($g['type'] === 'turnier' && $g['lid']) { $l = json_decode((string)@file_get_contents(lvfile($g['lid'])), true); $g['places'] = $l['snap']['places'] ?? []; }
        if (empty($g['places']) && !empty($g['places0'])) $g['places'] = $g['places0'];
        unset($g['places0']);
        $t = strtotime(preg_replace('/^(\d{2})\.(\d{2})\.(\d{4})$/', '$3-$2-$1', (string)$g['date'])) ?: $g['at']; $g['ts'] = $t;
        unset($g['lid']);
    }
    unset($g);
    // Öffentlich: Offizielle (Punktrichter, Ringrichter, Supervisor, Ringarzt) werden nie namentlich genannt – nur das Ergebnis
    foreach ($G as &$g) {
        unset($g['arzt'], $g['sups']);
        foreach ($g['fights'] as &$x) {
            unset($x['ref']);
            $x['judges'] = array_map(function ($j) { return ['r' => (int)($j['r'] ?? 0), 'b' => (int)($j['b'] ?? 0)]; }, (array)($x['judges'] ?? []));
        }
        unset($x);
    }
    unset($g);
    $L = array_values($G);
    usort($L, function ($a, $b) { return $b['ts'] <=> $a['ts']; });
    out(['ok' => true, 'list' => $L]);

case 'bl_table':   // WBU Bundesliga: Tabellen Nord/Süd (+ Kinder & Jugend) automatisch aus den Bundesliga-Einzelkämpfen
    $DIV = ['N' => ['Niedersachsen','Bremen','Hamburg','Schleswig-Holstein','Mecklenburg-Vorpommern','Brandenburg','Berlin','Sachsen-Anhalt'],
            'S' => ['Nordrhein-Westfalen','Rheinland-Pfalz','Saarland','Hessen','Thüringen','Baden-Württemberg','Bayern','Sachsen']];
    $DRAW = ['UDRAW', 'SDRAW', 'MDRAW', 'TDRAW'];
    $norm = function ($n) { $n = trim(preg_replace('/\s+/u', ' ', (string)$n)); $k = mb_strtolower($n);
        $al = ['nrw' => 'Nordrhein-Westfalen', 'bw' => 'Baden-Württemberg', 'mv' => 'Mecklenburg-Vorpommern', 'sh' => 'Schleswig-Holstein', 'rlp' => 'Rheinland-Pfalz'];
        foreach ($al as $s0 => $full) if ($k === $s0 || strpos($k, $s0 . ' ') === 0) return $full . mb_substr($n, mb_strlen($s0));
        return $n; };
    $tabs = []; $fl = []; $days = []; $h2h = [];
    foreach (['N', 'S', 'KN', 'KS'] as $lg) { $tabs[$lg] = []; foreach ($DIV[substr($lg, -1)] as $b) $tabs[$lg][$b] = ['team' => $b, 'd' => 0, 'w' => 0, 'u' => 0, 'l' => 0, 'kp' => 0, 'kg' => 0, 'lp' => 0]; }
    $md = [];
    foreach (glob("$DIR/res_*.json") as $f) { $r = json_decode((string)@file_get_contents($f), true);
        if (!is_array($r) || !empty($r['hidden'])) continue;
        foreach ((array)$r['fights'] as $x) { if (empty($x['liga'])) continue;
            $a = $norm($x['rbu'] ?? ''); $b = $norm($x['bbu'] ?? ''); if ($a === '' || $b === '') continue;
            $pa = $pb = null; $k = (string)($x['k'] ?? '');
            if (($x['w'] ?? '') === 'R') { $pa = 2; $pb = 0; } elseif (($x['w'] ?? '') === 'B') { $pa = 0; $pb = 2; } elseif (in_array($k, $DRAW, true)) { $pa = $pb = 1; }
            $fl[] = ['ts' => strtotime(preg_replace('/^(\d{2})\.(\d{2})\.(\d{4})$/', '$3-$2-$1', (string)$r['date'])) ?: $r['at'], 'date' => $r['date'], 'name' => $r['name'], 'ort' => $r['ort'],
                     'liga' => $x['liga'], 'no' => $x['no'], 'red' => $x['red'], 'blue' => $x['blue'], 'rbu' => $a, 'bbu' => $b, 'w' => $x['w'] ?? '', 'k' => $k, 'kn' => $x['kn'] ?? '',
                     'r' => $x['r'] ?? 0, 't' => $x['t'] ?? '', 'rounds' => $x['rounds'] ?? 0, 'dur' => $x['dur'] ?? '', 'judges' => array_map(function ($j) { return ['r' => (int)($j['r'] ?? 0), 'b' => (int)($j['b'] ?? 0)]; }, (array)($x['judges'] ?? [])), 'pa' => $pa, 'pb' => $pb];
            if ($pa === null) continue;   // No Contest / ohne Ergebnis: keine Punkte
            $pair = [$a, $b]; sort($pair); $key = $r['grp'] . '|' . $x['liga'] . '|' . implode('|', $pair);
            if (!isset($md[$key])) $md[$key] = ['liga' => $x['liga'], 'p' => [$pair[0] => 0, $pair[1] => 0], 'n' => 0, 'date' => $r['date'], 'name' => $r['name'], 'ort' => $r['ort']];
            $md[$key]['p'][$a] += $pa; $md[$key]['p'][$b] += $pb; $md[$key]['n']++; } }
    foreach ($md as $m) { $ts = array_keys($m['p']); $lg = $m['liga'];
        $ok = $m['n'] >= 5;   // ein Duell (Spieltag) zählt ab 5 gewerteten Bundesliga-Kämpfen (vorgesehen: 5–7)
        $days[] = ['liga' => $lg, 'date' => $m['date'], 'name' => $m['name'], 'ort' => $m['ort'], 'a' => $ts[0], 'b' => $ts[1], 'pa' => $m['p'][$ts[0]], 'pb' => $m['p'][$ts[1]], 'n' => $m['n'], 'ok' => $ok];
        if (!$ok) continue;
        foreach ([0, 1] as $i) { $me = $ts[$i]; $op = $ts[1 - $i]; $x = $m['p'][$me]; $y = $m['p'][$op];
            if (!isset($tabs[$lg][$me])) $tabs[$lg][$me] = ['team' => $me, 'd' => 0, 'w' => 0, 'u' => 0, 'l' => 0, 'kp' => 0, 'kg' => 0, 'lp' => 0];
            $t = &$tabs[$lg][$me]; $t['d']++; $t['kp'] += $x; $t['kg'] += $y;
            $g = $x > $y ? 2 : ($x === $y ? 1 : 0);
            if ($g === 2) $t['w']++; elseif ($g === 1) $t['u']++; else $t['l']++;
            $t['lp'] += $g; $h2h[$lg][$me][$op] = ($h2h[$lg][$me][$op] ?? 0) + $g;
            unset($t); } }
    // Rangfolge laut Ligaordnung: Ligapunkte, Punkte aus Einzelkämpfen, direkter Vergleich, Punktedifferenz, Siege
    foreach ($tabs as $lg => $T) { $T = array_values($T); $H = $h2h[$lg] ?? [];
        usort($T, function ($p, $q) use ($H) { $hp = $H[$p['team']][$q['team']] ?? 0; $hq = $H[$q['team']][$p['team']] ?? 0;
            return [$q['lp'], $q['kp'], $hq, $q['kp'] - $q['kg'], $q['w'], $p['team']] <=> [$p['lp'], $p['kp'], $hp, $p['kp'] - $p['kg'], $p['w'], $q['team']]; });
        $tabs[$lg] = $T; }
    usort($fl, function ($p, $q) { return [$q['ts'], $p['no']] <=> [$p['ts'], $q['no']]; });
    out(['ok' => true, 'tables' => $tabs, 'days' => $days, 'fights' => $fl]);

case 'r_hide':
    if (!hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')))) fail('Falsches WBU-Passwort', 403);
    $n = 0;
    foreach (glob("$DIR/res_*.json") as $f) {
        $r = json_decode((string)@file_get_contents($f), true);
        if (!is_array($r) || $r['grp'] !== ($in['id'] ?? '')) continue;
        if (!empty($in['hide'])) $r['hidden'] = 1; else unset($r['hidden']);
        file_put_contents($f, json_encode($r, JSON_UNESCAPED_UNICODE)); $n++;
    }
    out(['ok' => true, 'n' => $n]);

// ---- WBU-Sports-Konto: Galas, für die dieses Konto als Supervisor freigeschaltet ist ----
case 'l_mine':
    $acc = needLogin($in['tok'] ?? '');
    $list = [];
    foreach (glob("$DIR/lv_*.json") as $f) {
        $l = json_decode(@file_get_contents($f), true);
        if (!is_array($l) || empty($l['snap']) || ($l['snap']['type'] ?? '') !== 'gala' || !isset(((array)($l['grants'] ?? []))[$acc['email']])) continue;
        $d = strtotime((string)($l['snap']['date'] ?? '')) ?: 0;
        if ($d && $d < strtotime('today') - 86400) continue;   // nach der Veranstaltung endet die Freigabe
        $list[] = ['id' => $l['id'], 'name' => $l['snap']['name'] ?? '', 'ort' => $l['snap']['ort'] ?? '', 'date' => $l['snap']['date'] ?? '', 'kampfe' => count($l['snap']['rows'] ?? [])];
    }
    out(['ok' => true, 'list' => $list]);

case 'l_result':
    // Ergebnis von der Android-App (Supervisor per Bluetooth): mit WBU-Passwort
    // … oder vom Bedienplatz (zweiter PC am Ring) mit dem Schlüssel aus dem Bedienplatz-Link
    $byKey = !empty($in['key']) && !empty($in['lid']) && tKeyOk(json_decode((string)@file_get_contents(lvfile($in['lid'])), true) ?: [], $in['key']);
    if (!$byKey && !hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')))) fail('Falsches WBU-Passwort', 403);
    $mid = txt($in['mid'] ?? '', 40); $res = is_array($in['res'] ?? null) ? $in['res'] : null;
    if ($mid === '' || !$res) fail('Ergebnis fehlt');
    withLive($in['lid'] ?? '', function (&$l) use ($mid, $res) {
        $r = (array)$l['results'];
        $r[$mid] = ['k' => txt($res['k'] ?? '', 8), 'w' => in_array($res['w'] ?? null, ['R', 'B'], true) ? $res['w'] : null,
                    'r' => isset($res['r']) ? (int)$res['r'] : null, 't' => txt($res['t'] ?? '', 10), 'ts' => (int)($res['ts'] ?? 0), 'by' => txt($res['by'] ?? '')];
        $l['results'] = (object)$r;
    }, true);
    out(['ok' => true]);

case 'l_clock':     // Zeitnahme: Uhr eines Rings speichern (Veranstalter-Schlüssel)
    $st = $in['st'] ?? null; $rg = (string)(int)($in['ring'] ?? 1);
    if (!is_array($st)) fail('Kein Uhrzeit-Stand');
    $d = (int)round(microtime(true) * 1000) - (int)($in['now'] ?? 0);   // Uhr des Geräts -> Serverzeit
    if (!empty($st['t0'])) $st['t0'] += $d;
    if (!empty($st['med']['t0'])) $st['med']['t0'] += $d;
    withLive($in['lid'] ?? '', function (&$l) use ($in, $st, $rg) {
        if (!tKeyOk($l, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        $c = (array)($l['clock'] ?? []); $c[$rg] = $st; $l['clock'] = $c;
    }, true);
    out(['ok' => true]);

case 'l_wg':        // Wiegen im Turnier: von jedem Leitstand der Veranstaltung (Veranstalter-Schlüssel), sofort für alle Geräte
    $rg = (string)(int)($in['ring'] ?? 1); $mid = txt($in['mid'] ?? '', 60);
    $r = withLive($in['lid'] ?? '', function (&$l) use ($in, $rg, $mid) {
        if (!tKeyOk($l, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        $W = (array)($l['wg'] ?? []); $w = (array)($W[$rg] ?? []);
        if (($w['mid'] ?? '') !== $mid || !empty($in['reset'])) $w = ['mid' => $mid];
        $c = (string)($in['c'] ?? '');
        if (empty($in['reset']) && ($c === 'r' || $c === 'b')) { $v = ($in['v'] ?? '') === 'x' ? 'x' : 1; $w[$c] = $v;
            if (isset($in['kg']) && is_numeric($in['kg'])) { $k = (array)($w['kg'] ?? []); $k[$c] = round((float)$in['kg'], 1); $w['kg'] = $k; } }
        $w['t'] = (int)round(microtime(true) * 1000); $W[$rg] = $w; $l['wg'] = $W; return ['wg' => $w];
    }, true);
    out(['ok' => true] + $r);

case 'jserr':      // Scorecard: Anzeige-Fehler mitschreiben (zur Fehlersuche, ohne persönliche Daten)
    $line = date('c') . ' ' . json_encode(['m' => txt($in['m'] ?? '', 600), 'v' => txt($in['v'] ?? '', 20), 'r' => txt($in['r'] ?? '', 10), 'ua' => txt($in['ua'] ?? '', 160)], JSON_UNESCAPED_UNICODE) . "\n";
    @file_put_contents("$DIR/jserr.log", $line, FILE_APPEND); out(['ok' => true]);

case 'sc_info':     // Scorecard: ist der Zettel-Scan freigeschaltet (KI-Schlüssel auf dem Server)?
    out(['ok' => true, 'scan' => is_array($CFG) && !empty($CFG['anthropic_key'])]);

case 'sc_scan':     // Supervisor: Foto/PDF des Ergebnis-Zettels -> KI (Claude Haiku) liest die Ergebnisse und ordnet sie den Kämpfen zu
    $ok = hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')));
    if (!$ok && !empty($in['ev'])) $ok = (bool)withEvent($in['ev'], function (&$ev) use ($in) { return hash_equals((string)($ev['key'] ?? ''), (string)($in['key'] ?? '')); });
    if (!$ok) fail('Nicht berechtigt', 403);
    $akey = is_array($CFG) ? (string)($CFG['anthropic_key'] ?? '') : '';
    if ($akey === '') fail('KI-Schlüssel fehlt auf dem Server (config.php: anthropic_key)', 503);
    $media = (string)($in['media'] ?? ''); $data = (string)($in['data'] ?? '');
    if ($data === '' || strlen($data) > 14000000) fail('Datei leer oder zu groß (höchstens 10 MB).');
    $src = scDocBlock($media, $data, (string)($in['name'] ?? ''));
    $lv = json_decode((string)@file_get_contents(lvfile($in['lid'] ?? '')), true);
    $rows = is_array($lv) ? ($lv['snap']['rows'] ?? []) : [];
    if (!$rows) fail('Keine Kämpfe in dieser Veranstaltung gefunden');
    $fc = ''; $mids = []; $byNo = [];
    foreach ($rows as $x) { $mids[(string)$x['mid']] = 1; if (($x['no'] ?? '') !== '') $byNo[(string)$x['no']] = (string)$x['mid']; $fc .= 'mid=' . $x['mid'] . ' | Kampf ' . ($x['no'] ?? '') . ' | ROT: ' . ($x['a'] ?? '') . ' | BLAU: ' . ($x['b'] ?? '') . ' | ' . ($x['kl'] ?? '') . ' | Runden: ' . ($x['rounds'] ?? '') . ($x['done'] ? ' | hat schon ein Ergebnis' : '') . "\n"; }
    $prompt = "Du liest den Ergebnis-Zettel eines Supervisors von einer Box-Veranstaltung (Handschrift, oft Abkürzungen).\n"
        . "Veranstaltung: " . ($lv['snap']['name'] ?? '') . "\nFight Card (alle Kämpfe):\n$fc\n"
        . "Ordne jedes Ergebnis auf dem Zettel dem richtigen Kampf zu (über Namen oder Kampfnummer). Sieger: R = rote Ecke, B = blaue Ecke.\n"
        . "Entscheidung k: UD (Punkte einstimmig), SD (Punkte geteilt), MD (Punkte Mehrheit), KO, TKO, RTD (Aufgabe in der Ecke), DQ, UDRAW/SDRAW/MDRAW (Unentschieden), TD (technische Entscheidung), TDRAW, NC (No Contest). Nur „Punkte/PS/n.P.“ ohne Angabe = UD.\n"
        . "r = Runde (Zahl) nur bei KO/TKO/RTD/DQ/TD, t = Zeit wie 1:23 falls angegeben, sonst leer.\n"
        . "Antworte NUR mit JSON: {\"results\":[{\"mid\":\"…\",\"no\":1,\"red\":\"Name Rot laut Zettel\",\"blue\":\"Name Blau laut Zettel\",\"w\":\"R|B|\",\"k\":\"…\",\"r\":3,\"t\":\"\",\"sure\":true,\"note\":\"was auf dem Zettel stand\"}]}. Kämpfe ohne Eintrag weglassen. Steht ein Ergebnis auf dem Zettel, das zu keinem Kampf der Fight Card passt, trotzdem aufnehmen mit mid=\"\". sure=false, wenn du unsicher bist.";
    $body = json_encode(['model' => 'claude-haiku-5-5', 'max_tokens' => 3000, 'messages' => [['role' => 'user', 'content' => [$src, ['type' => 'text', 'text' => $prompt]]]]]);
    $c = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => ['content-type: application/json', 'x-api-key: ' . $akey, 'anthropic-version: 2023-06-01']]);
    $resp = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    $j = json_decode((string)$resp, true);
    if ($code !== 200 || !is_array($j)) fail('KI nicht erreichbar (' . $code . ')' . (is_array($j) && !empty($j['error']['message']) ? ': ' . $j['error']['message'] : ''), 502);
    $txt = ''; foreach (($j['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $txt .= $b['text'];
    $a = strpos($txt, '{'); $e = strrpos($txt, '}'); $p = $a !== false && $e > $a ? json_decode(substr($txt, $a, $e - $a + 1), true) : null;
    if (!is_array($p) || !isset($p['results'])) fail('Der Zettel konnte nicht gelesen werden – bitte ein schärferes Foto machen.', 422);
    $K = ['UD', 'SD', 'MD', 'UDRAW', 'SDRAW', 'MDRAW', 'KO', 'TKO', 'RTD', 'DQ', 'TDRAW', 'TD', 'NC']; $out = [];
    $raw = [];
    foreach ((array)$p['results'] as $x) { $m = (string)($x['mid'] ?? ''); $k = strtoupper((string)($x['k'] ?? ''));
        if (!isset($mids[$m]) && isset($byNo[(string)($x['no'] ?? '')])) $m = $byNo[(string)$x['no']];   // Ersatz: über die Kampfnummer
        if (!isset($mids[$m]) || !in_array($k, $K, true)) { $raw[] = txt(trim(($x['no'] ?? '') . ' ' . ($x['red'] ?? '') . ' – ' . ($x['blue'] ?? '') . ': ' . ($x['note'] ?? ($x['w'] ?? '') . ' ' . $k)), 120); continue; }
        $out[] = ['mid' => $m, 'w' => in_array($x['w'] ?? '', ['R', 'B'], true) ? $x['w'] : '', 'k' => $k, 'r' => is_numeric($x['r'] ?? null) ? (int)$x['r'] : null,
                  't' => txt($x['t'] ?? '', 8), 'sure' => !empty($x['sure']), 'note' => txt($x['note'] ?? '', 80)]; }
    out(['ok' => true, 'results' => $out, 'raw' => array_slice($raw, 0, 40), 'evname' => (string)($lv['snap']['name'] ?? ''), 'nf' => count($rows), 'usage' => $j['usage'] ?? null]);

case 'l_clockget':  // WBU Time: öffentlich lesen (Fernseher)
    $rg = (string)(int)($in['ring'] ?? ($_GET['ring'] ?? 1));
    $r = withLive($in['lid'] ?? ($_GET['lid'] ?? ''), function (&$l) use ($rg) { return ['st' => ((array)($l['clock'] ?? []))[$rg] ?? null, 'wg' => ((array)($l['wg'] ?? []))[$rg] ?? null, 'name' => $l['snap']['name'] ?? '']; });
    out(['ok' => true, 'srv' => (int)round(microtime(true) * 1000)] + $r);

case 'l_get':
    // Öffentlich (WBU Live, Live-Monitor, Fernseher): ohne Geburtsdatum und genaues Gewicht – nur Alter und Gewichtsklasse.
    // Vollständig nur für Berechtigte (WBU-Passwort, Supervisor-Veranstaltung, freigeschaltetes Konto) – die brauchen es zum Bearbeiten der Fight Card.
    $lidG = (string)($in['lid'] ?? '');
    $full = hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')));
    if (!$full && !empty($in['ev'])) { $e = json_decode((string)@file_get_contents(evfile((string)$in['ev'])), true); $full = is_array($e) && tKeyOk($e, $in['key'] ?? '') && ($e['lid'] ?? '') === $lidG; }
    $accG = $full ? null : clubByToken($in['tok'] ?? '');
    $r = withLive($lidG, function (&$l) use ($full, $accG) {
        $ok = $full || ($accG && isset(((array)($l['grants'] ?? []))[$accG['email']]));
        return ['snap' => $ok ? $l['snap'] : liveOeffentlich($l['snap']), 'updated' => $l['updated'], '_sup' => $ok];
    });
    if (!empty($r['_sup'])) supTouch($lidG);
    unset($r['_sup']);
    out(['ok' => true] + $r);

case 'l_plakat':   // Veranstalter lädt das Plakat seiner Gala / seines Turniers hoch (oder löscht es) – erscheint automatisch rechts bei „WBU Shows“
    $lid = (string)($in['lid'] ?? '');
    $r = withLive($lid, function (&$l) use ($in, $DIR) {
        if (!tKeyOk($l, $in['key'] ?? '')) fail('Nicht berechtigt', 403);
        $f = "$DIR/plakat_{$l['id']}.jpg";
        if (empty($in['data'])) { @unlink($f); unset($l['plakat']); return ['plakat' => 0]; }
        [$data, $ext] = decodeFile($in['data'], 10000000);
        if (!in_array($ext, ['jpg', 'png'], true)) fail('Bitte ein Foto (JPG oder PNG) hochladen');
        $im = @imagecreatefromstring($data); if (!$im) fail('Bild konnte nicht gelesen werden');
        $w = imagesx($im); $h = imagesy($im); $nw = min(900, $w); $nh = (int)round($h * $nw / $w);
        $o = imagecreatetruecolor($nw, $nh); imagecopyresampled($o, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagejpeg($o, $f, 86); imagedestroy($o); imagedestroy($im);
        $l['plakat'] = time(); return ['plakat' => $l['plakat']];
    }, true);
    out(['ok' => true] + $r);

case 'l_plakatimg':  // öffentlich: Plakat einer Gala
    $id = preg_replace('/[^a-f0-9]/', '', (string)($_GET['id'] ?? ''));
    $f = "$DIR/plakat_$id.jpg";
    if ($id === '' || !file_exists($f)) { http_response_code(404); header('Content-Type: text/plain'); exit('nicht gefunden'); }
    header('Content-Type: image/jpeg'); header('Cache-Control: public, max-age=86400'); header_remove('Access-Control-Allow-Origin');
    readfile($f); exit;

case 'shows':      // öffentlich: kommende Galas und Turniere aus WBU Sports für Startseite (Plakat + Countdown)
    $list = []; $heute = date('Y-m-d');
    foreach (glob("$DIR/lv_*.json") as $f) {
        $l = json_decode((string)@file_get_contents($f), true);
        if (!is_array($l) || empty($l['snap']) || !empty($l['test']) || !in_array($l['snap']['type'] ?? '', ['gala', 'turnier'], true)) continue;
        $sn = $l['snap']; $d = substr((string)($sn['date'] ?? ''), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $d < $heute) continue;
        $t = preg_match('/^\d{1,2}:\d{2}$/', (string)($sn['time'] ?? '')) ? str_pad($sn['time'], 5, '0', STR_PAD_LEFT) : '19:00';
        $list[] = ['d' => $d, 'n' => (string)($sn['name'] ?? ''), 'ort' => (string)($sn['ort'] ?? ''), 'st' => [$d . 'T' . $t],
                   'img' => !empty($l['plakat']) ? '/scorecard/api.php?a=l_plakatimg&id=' . $l['id'] . '&v=' . $l['plakat'] : '', 'lid' => $l['id'], 'type' => $sn['type'], 'tid' => (string)($sn['tid'] ?? '')];
    }
    out(['ok' => true, 'shows' => $list]);

case 'yt_live':   // öffentlich: YouTube-Livestreams der Veranstaltungen (Veranstaltungstag) – läuft der Stream gerade?
    $heute = date('Y-m-d'); $gestern = (int)date('G') < 6 ? date('Y-m-d', time() - 86400) : '-'; $out = []; $cf = "$DIR/ytlive.json";   // Folgetag nur bis 6 Uhr morgens (lange Shows)
    $cache = json_decode((string)@file_get_contents($cf), true) ?: []; $neu = 0;
    foreach (glob("$DIR/lv_*.json") as $f) { $l = json_decode((string)@file_get_contents($f), true); $sn = is_array($l) && empty($l['test']) ? ($l['snap'] ?? null) : null;
        if (!is_array($sn)) continue; $yt = trim((string)($sn['yt'] ?? '')); $d = substr((string)($sn['date'] ?? ''), 0, 10);
        if ($yt === '' || ($d !== $heute && $d !== $gestern)) continue;
        $c = $cache[$yt] ?? null;
        if ((!$c || time() - (int)$c['at'] > 90) && $neu < 3) { $neu++; $c = ['at' => time(), 'live' => ytIstLive($yt)]; $cache[$yt] = $c; }
        $out[] = ['lid' => $l['id'], 'name' => $sn['name'] ?? '', 'ort' => $sn['ort'] ?? '', 'date' => $d, 'yt' => $yt, 'live' => $c ? $c['live'] : null]; }
    if ($neu) @file_put_contents($cf, json_encode($cache, JSON_UNESCAPED_UNICODE));
    header('Cache-Control: no-store');
    out(['ok' => true, 'yt' => $out]);

case 'l_list':
    $list = [];
    foreach (glob("$DIR/lv_*.json") as $f) {
        $l = json_decode(@file_get_contents($f), true);
        if (!is_array($l) || empty($l['snap'])) continue;
        if (!empty($l['test']) && time() - ($l['updated'] ?? 0) > 86400) continue;   // Testveranstaltung: nur für die Scorecard (24 h), öffentliche Seiten filtern 'test'
        $sn = $l['snap'];
        // sichtbar: kürzlich bearbeitet ODER Veranstaltungstag ist heute/noch nicht vorbei (Galas/Turniere früh angelegt)
        $evDay = strtotime((string)($sn['date'] ?? '')) ?: 0;
        if (time() - ($l['updated'] ?? 0) > 3 * 86400 && !($evDay && $evDay >= strtotime('today') - 86400)) continue;
        $open = 0; foreach (($sn['rows'] ?? []) as $x) if (empty($x['done'])) $open++;
        $list[] = ['id' => $l['id'], 'name' => $sn['name'] ?? '', 'ort' => $sn['ort'] ?? '', 'date' => $sn['date'] ?? '', 'arzt' => $sn['arzt'] ?? '',
                   'type' => $sn['type'] ?? '', 'offen' => $open, 'updated' => $l['updated'], 'sup' => (int)($l['sup'] ?? 0), 'rings' => $sn['rings'] ?? 1, 'ringName' => $sn['ringName'] ?? 'Ring', 'test' => (int)!empty($l['test'])];
    }
    usort($list, function ($x, $y) { return $y['updated'] - $x['updated']; });
    $seen = []; $list = array_values(array_filter($list, function ($x) use (&$seen) {   // Testveranstaltungen: je Name nur die neueste zeigen
        if (empty($x['test'])) return true; $k = $x['type'] ?: $x['name']; if (isset($seen[$k])) return false; $seen[$k] = 1; return true; }));
    out(['ok' => true, 'live' => $list]);

case 'k_list':     // Kämpfer-Datenbank lesen (geschlossen)
    $tg = kAllowed($in) ? '' : kTrainerGym($in);
    if (!kAllowed($in) && $tg === '') fail('Die Kämpfer-Datenbank sehen nur Veranstalter, Supervisoren, Trainer (eigenes Gym) und die WBU – bitte einloggen', 403);
    $L = withKaempfer(function (&$k) use ($tg) { $o = []; kAusResultaten($k);
        foreach ($k as $id => $x) { if ($tg !== '' && kNorm($x['gym'] ?? '') !== $tg) continue; $P = kProfil($id, $x); $bil = [];
            foreach ($P['rec'] as $a => $v) $bil[] = $a . ' ' . $v['sum']['w'] . '-' . $v['sum']['l'] . '-' . $v['sum']['d'];
            $o[] = ['bil' => implode(' · ', $bil), 'sperre' => $P['sperre'], 'titel' => count($P['titel']), 'id' => $id, 'name' => $x['name'], 'vn' => $x['vn'] ?? '', 'nn' => $x['nn'] ?? '', 'geb' => $x['geb'] ?? '', 'sex' => $x['sex'] ?? '',
            'gym' => $x['gym'] ?? '', 'land' => $x['land'] ?? '', 'kg' => $x['kg'] ?? '', 'sp' => $x['sp'] ?? '', 'klasse' => $x['klasse'] ?? '', 'trainer' => $x['trainer'] ?? '', 'n' => $x['n'] ?? 0, 'at' => $x['at'] ?? 0]; }
        return $o; });
    usort($L, function ($a, $b) { return strcasecmp($a['gym'] ?: 'zzz', $b['gym'] ?: 'zzz') ?: strcasecmp($a['name'], $b['name']); });
    header('Cache-Control: no-store');
    out(['ok' => true, 'list' => $L]);

case 'k_save':     // Kämpfer von Hand eintragen oder korrigieren (Veranstalter / WBU)
    if (!kAllowed($in)) fail('Nicht berechtigt', 403);
    $x = $in['x'] ?? null; if (!is_array($x)) fail('Angaben fehlen');
    withKaempfer(function (&$k) use ($x) {
        $id = (string)($x['id'] ?? '');
        if ($id !== '' && isset($k[$id])) { $name = txt($x['name'] ?? '', 120); if (mb_strlen($name) >= 3) $k[$id]['name'] = $name;
            foreach (['gym' => 100, 'land' => 60, 'kg' => 8, 'trainer' => 100] as $f => $m) if (isset($x[$f])) $k[$id][$f] = txt($x[$f], $m);
            if (isset($x['geb'])) $k[$id]['geb'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$x['geb']) ? $x['geb'] : '';
            $k[$id]['at'] = time(); }
        else kPut($k, $x, 'hand');
    });
    out(['ok' => true]);

case 'k_import':   // Liste einspielen (z. B. Starterliste eines früheren Turniers) – nur Name, Gym, Land
    if (!kAllowed($in)) fail('Nicht berechtigt', 403);
    $list = $in['list'] ?? []; if (!is_array($list) || !$list) fail('Die Liste ist leer');
    $src = 'import:' . preg_replace('/[^A-Za-z0-9_.-]/', '', (string)($in['label'] ?? 'liste'));
    $n = withKaempfer(function (&$k) use ($list, $src) { $vor = count($k);
        foreach (array_slice($list, 0, 3000) as $x) if (is_array($x)) kPut($k, ['vn' => $x['vn'] ?? '', 'nn' => $x['nn'] ?? '', 'name' => $x['name'] ?? '', 'gym' => $x['gym'] ?? '', 'land' => $x['land'] ?? ''], $src);
        return [count($k) - $vor, count($k)]; });
    out(['ok' => true, 'neu' => $n[0], 'gesamt' => $n[1]]);

case 'k_suggest':  // Namensvorschläge beim Eintippen – gegen Doppel-Einträge
    $q = kNorm($in['q'] ?? ''); if (mb_strlen($q) < 3) out(['ok' => true, 'list' => [], 'andere' => 0]);
    $tok = array_values(array_filter(explode(' ', $q)));
    $hit = function ($name) use ($tok) { $w = explode(' ', kNorm($name)); foreach ($tok as $t) { $ok = false; foreach ($w as $x) if (mb_strpos($x, $t) === 0) { $ok = true; break; } if (!$ok) return false; } return true; };
    $voll = function ($name) use ($q) { return kNorm($name) === $q; };
    if (kAllowed($in)) {   // Veranstalter / Supervisor / WBU: ganze Datenbank
        $L = withKaempfer(function (&$k) use ($hit) { $o = [];
            foreach ($k as $id => $x) if ($hit($x['name'])) $o[] = ['id' => $id, 'name' => $x['name'], 'vn' => $x['vn'] ?? '', 'nn' => $x['nn'] ?? '', 'gym' => $x['gym'] ?? '', 'land' => $x['land'] ?? '', 'geb' => $x['geb'] ?? '', 'sex' => $x['sex'] ?? '', 'trainer' => $x['trainer'] ?? ''];
            return $o; });
        usort($L, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });
        out(['ok' => true, 'list' => array_slice($L, 0, 10), 'andere' => 0]);
    }
    $me = needLogin($in['tok'] ?? '');   // Verein / Trainer: nur die eigenen, früher gemeldeten Sportler – fremde Daten bleiben geschlossen
    $own = []; $seen = [];
    foreach (glob("$DIR/tu_*.json") as $f) { $t = json_decode((string)@file_get_contents($f), true); if (!is_array($t)) continue;
        foreach (($t['regs'] ?? []) as $r) { if (($r['club'] ?? '') !== $me['email'] || !empty($r['storno'])) continue;
            $n = trim(($r['vorname'] ?? '') . ' ' . ($r['name'] ?? '')); $key = kNorm($n) . '|' . ($r['geb'] ?? '');
            if (isset($seen[$key]) || !$hit($n)) continue; $seen[$key] = 1;
            $own[] = ['id' => '', 'name' => $n, 'vn' => $r['vorname'] ?? '', 'nn' => $r['name'] ?? '', 'gym' => $r['verein'] ?? '', 'land' => $r['land'] ?? '', 'geb' => $r['geb'] ?? '', 'sex' => $r['sex'] ?? '', 'trainer' => $r['trainer'] ?? ''];
        } }
    $andere = withKaempfer(function (&$k) use ($voll, $own) { $n = 0; foreach ($k as $x) if ($voll($x['name'])) { $mine = false; foreach ($own as $o) if (kNorm($o['name']) === kNorm($x['name']) && ($o['geb'] === ($x['geb'] ?? '') || ($x['geb'] ?? '') === '')) $mine = true; if (!$mine) $n++; } return $n; });
    out(['ok' => true, 'list' => array_slice($own, 0, 10), 'andere' => $andere]);

case 'k_del':      // Eintrag löschen (nur WBU-Passwort)
    if (!hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')))) fail('Löschen nur mit dem WBU-Passwort', 403);
    withKaempfer(function (&$k) use ($in) { unset($k[(string)($in['id'] ?? '')]); });
    out(['ok' => true]);

// ===================== WBU Sports: Veranstaltungen auf dem Server (für alle Geräte, Supervisor-Zugang) =====================
case 'tts_info':  // Ringsprecher: ist eine Google-Stimme eingerichtet? Welche Stimme / welches Tempo?
    $tc = ttsCfg(); out(['ok' => true, 'google' => ttsKey() !== '', 'voice' => $tc['voice'], 'rate' => $tc['rate'], 'pitch' => $tc['pitch'], 'nrate' => $tc['nrate'], 'npitch' => $tc['npitch'], 'vowel' => $tc['vowel'], 'voices' => TTS_VOICES]);

case 'tts_key':   // Ringsprecher: Google-Schlüssel speichern (nur WBU-Passwort / WBU-Konto)
    if (!kIsSuper($in)) fail('Nur mit dem WBU-Supervisor-Passwort', 403);
    $k = trim((string)($in['key'] ?? ''));
    if ($k !== '' && !preg_match('/^[A-Za-z0-9_\-]{20,80}$/', $k)) fail('Der Schlüssel sieht nicht richtig aus');
    if (!empty($in['delKey'])) @unlink("$DIR/tts_key.txt"); elseif ($k !== '') file_put_contents("$DIR/tts_key.txt", $k, LOCK_EX);
    if (isset($in['voice']) || isset($in['rate']) || isset($in['pitch'])) { $tc = ttsCfg();
        if (isset($in['vowel'])) $tc['vowel'] = !empty($in['vowel']);
        if (isset($in['nrate'])) $tc['nrate'] = max(0.6, min(1.1, round((float)$in['nrate'], 2)));
        if (isset($in['npitch'])) $tc['npitch'] = max(0.8, min(1.1, round((float)$in['npitch'], 2)));
        if (isset($in['pitch'])) $tc['pitch'] = max(0.8, min(1.1, round((float)$in['pitch'], 2)));
        if (isset($in['voice']) && in_array($in['voice'], TTS_VOICES, true)) $tc['voice'] = $in['voice'];
        if (isset($in['rate'])) $tc['rate'] = max(0.6, min(1.3, round((float)$in['rate'], 2)));
        file_put_contents("$DIR/tts_cfg.json", json_encode($tc), LOCK_EX); }
    out(['ok' => true, 'google' => ttsKey() !== '']);

case 'tts':       // Ringsprecher: Text -> MP3 (Google Chirp 3 HD, kostenlos bis 1 Mio. Zeichen/Monat), mit Zwischenspeicher
    $txt = trim(mb_substr((string)($in['text'] ?? ''), 0, 400));
    $lang = (string)($in['lang'] ?? 'de');
    $VO = ['de' => 'de-DE', 'en' => 'en-US', 'es' => 'es-ES', 'fr' => 'fr-FR', 'ru' => 'ru-RU'];
    if ($txt === '' || !isset($VO[$lang])) fail('Kein Text');
    $key = ttsKey(); if ($key === '') fail('Keine Google-Stimme eingerichtet', 409);
    $tc = ttsCfg(); $vn = (isset($in['voice']) && in_array($in['voice'], TTS_VOICES, true)) ? $in['voice'] : $tc['voice'];
    $rate = isset($in['rate']) ? max(0.6, min(1.3, round((float)$in['rate'], 2))) : $tc['rate'];
    $voice = $VO[$lang] . '-Chirp3-HD-' . $vn;
    // Tonlage: wird beim Abspielen tiefer gestellt (langsamer abgespielt) – Google spricht dafür entsprechend schneller
    $pitch = isset($in['pitch']) ? max(0.8, min(1.1, round((float)$in['pitch'], 2))) : $tc['pitch'];
    $sr = max(0.5, min(2.0, round($rate / $pitch, 3)));
    @mkdir("$DIR/tts", 0755, true);
    $f = "$DIR/tts/" . sha1($voice . '|' . $sr . '|' . $txt) . '.mp3';
    if (!is_file($f)) {
        // Schutz: nur angemeldete Veranstalter/Supervisor dürfen neue Ansagen erzeugen
        if (!kIsSuper($in) && !clubByToken($in['tok'] ?? '')) fail('Bitte anmelden', 401);
        $req = json_encode(['input' => ['text' => $txt], 'voice' => ['languageCode' => $VO[$lang], 'name' => $voice],
            'audioConfig' => ['audioEncoding' => 'MP3', 'speakingRate' => $sr]], JSON_UNESCAPED_UNICODE);
        $c = curl_init('https://texttospeech.googleapis.com/v1/text:synthesize?key=' . urlencode($key));
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $req, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
        $r = json_decode((string)curl_exec($c), true); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
        if ($code !== 200 || empty($r['audioContent'])) fail('Google-Stimme: ' . ($r['error']['message'] ?? ('Fehler ' . $code)), 502);
        file_put_contents($f, base64_decode($r['audioContent']), LOCK_EX);
    }
    out(['ok' => true, 'mp3' => base64_encode((string)file_get_contents($f)), 'pitch' => $pitch]);

case 'ws_save':   // ganze Veranstaltung speichern – Veranstalter (Konto), Supervisor (WBU-Passwort) oder WBU
case 'ws_list':
case 'ws_get':
case 'ws_del':
case 'ws_lock':
    $sup = hash_equals(SUP_PASS_SHA256, hash('sha256', (string)($in['pass'] ?? '')));
    $acc = clubByToken($in['tok'] ?? ''); $su = $acc && isSuper($acc);
    if (!$sup && !$acc) fail('Bitte einloggen', 401);
    $mail = $acc ? strtolower($acc['email']) : '';
    $wsf = function ($id) use ($DIR) { if (!preg_match('/^[A-Za-z0-9_-]{3,40}$/', (string)$id)) fail('Ungültige Veranstaltung'); return "$DIR/ws_$id.json"; };
    $mayAll = $sup || $su;
    if ($a === 'ws_list') { $o = [];
        foreach (glob("$DIR/ws_*.json") as $f) { $w = json_decode((string)@file_get_contents($f), true); if (!is_array($w) || empty($w['ev'])) continue;
            if (!$mayAll && ($w['owner'] ?? '') !== $mail) continue; $e = $w['ev'];
            $o[] = ['id' => $e['id'], 'type' => $e['type'] ?? '', 'name' => $e['name'] ?? '', 'ort' => $e['ort'] ?? '', 'date' => $e['date'] ?? '', 'mt' => $w['mt'] ?? 0, 'by' => $w['by'] ?? '',
                'n' => ($e['type'] ?? '') === 'gala' ? count($e['fights'] ?? []) : count($e['cats'] ?? []), 'lock' => $w['lock'] ?? null]; }
        usort($o, function ($x, $y) { return strcmp((string)$y['date'], (string)$x['date']); });
        out(['ok' => true, 'list' => $o, 'sup' => $mayAll]); }
    $f = $wsf($in['id'] ?? ($in['ev']['id'] ?? ''));
    $fh = fopen($f, 'c+'); flock($fh, LOCK_EX); $w = json_decode((string)stream_get_contents($fh), true) ?: [];
    $isOwner = ($w['owner'] ?? '') !== '' && ($w['owner'] ?? '') === $mail;
    if (!empty($w['ev']) && !$mayAll && !$isOwner) { flock($fh, LOCK_UN); fclose($fh); fail('Diese Veranstaltung gehört einem anderen Veranstalter', 403); }
    $res = ['ok' => true];
    if ($a === 'ws_get') { if (empty($w['ev'])) { flock($fh, LOCK_UN); fclose($fh); fail('Veranstaltung nicht gefunden', 404); } $res += ['ev' => $w['ev'], 'mt' => $w['mt'] ?? 0, 'lock' => $w['lock'] ?? null]; }
    elseif ($a === 'ws_save') { $ev = $in['ev'] ?? null; if (!is_array($ev) || empty($ev['id'])) { flock($fh, LOCK_UN); fclose($fh); fail('Leere Veranstaltung'); }
        if (strlen(json_encode($ev)) > 4000000) { flock($fh, LOCK_UN); fclose($fh); fail('Veranstaltung zu groß'); }
        if (empty($w['owner']) && $mail && !$sup) $w['owner'] = $mail;
        if (!empty($w['ev']['ytAdm']) && trim((string)($ev['yt'] ?? '')) === '' && !empty($w['ev']['yt'])) { $ev['yt'] = $w['ev']['yt']; $ev['ytAdm'] = 1; }
        $w['ev'] = $ev; $w['mt'] = round(microtime(true) * 1000); $w['by'] = txt($in['name'] ?? ($acc['trainer'] ?? 'Supervisor'), 60); $res['mt'] = $w['mt']; }
    elseif ($a === 'ws_del') { if (!$su && !$isOwner) { flock($fh, LOCK_UN); fclose($fh); fail('Löschen nur der Veranstalter oder die WBU', 403); } $w = ['deleted' => time()]; }
    elseif ($a === 'ws_lock') { $L = $w['lock'] ?? null; $dev = txt($in['dev'] ?? '', 40);
        if (empty($in['peek']) && (!$L || ($L['dev'] ?? '') === $dev || time() - (int)($L['at'] ?? 0) > 90 || !empty($in['take']))) $w['lock'] = $L = ['dev' => $dev, 'name' => txt($in['name'] ?? '', 60), 'at' => time(), 'since' => ($L && ($L['dev'] ?? '') === $dev) ? ($L['since'] ?? time()) : time()];
        $res['lock'] = $L; }
    ftruncate($fh, 0); rewind($fh); fwrite($fh, json_encode($w, JSON_UNESCAPED_UNICODE)); fflush($fh); flock($fh, LOCK_UN); fclose($fh);
    out($res);

case 'k_profil':   // Sportlerprofil: Bilanz je Sportart, Kämpfe, Titel, Sperre, Gewichte, Änderungen
    $tg = kAllowed($in) ? '' : kTrainerGym($in); $su = kIsSuper($in);
    if (!kAllowed($in) && $tg === '') fail('Nicht berechtigt', 403);
    $id = (string)($in['id'] ?? '');
    $r = withKaempfer(function (&$k) use ($id, $tg, $su, $in) { if (!isset($k[$id])) fail('Kämpfer nicht gefunden', 404); $x = $k[$id];
        if ($tg !== '' && kNorm($x['gym'] ?? '') !== $tg) fail('Nur Kämpfer aus deinem Gym', 403);
        $me = clubByToken($in['tok'] ?? ''); $trainerHier = $me && $me['rolle'] === 'trainer' && kNorm($me['club'] ?? '') === kNorm($x['gym'] ?? '');
        return kProfil($id, $x) + ['name' => $x['name'], 'gym' => $x['gym'] ?? '', 'kgh' => $x['kgh'] ?? [], 'log' => array_slice($x['log'] ?? [], -30),
            'darf' => $su ? 'super' : ($trainerHier ? 'trainer' : ''), 'arten' => K_ARTEN]; });
    out(['ok' => true] + $r);

case 'k_bilanz':   // Bilanz von anderswo nachtragen: Trainer (gleiches Gym) nur nach oben, WBU auch nach unten
    $su = kIsSuper($in); $me = clubByToken($in['tok'] ?? '');
    $art = (string)($in['art'] ?? ''); if (!in_array($art, K_ARTEN, true)) fail('Unbekannte Sportart');
    $neu = []; foreach (kLeer() as $f => $_) $neu[$f] = max(0, min(999, (int)($in['v'][$f] ?? 0)));
    if ($neu['wko'] > $neu['w'] || $neu['lko'] > $neu['l']) fail('„davon K.O.“ kann nicht größer sein als Siege bzw. Niederlagen');
    withKaempfer(function (&$k) use ($in, $art, $neu, $su, $me) { $id = (string)($in['id'] ?? ''); if (!isset($k[$id])) fail('Kämpfer nicht gefunden', 404);
        $x = &$k[$id]; $alt = array_merge(kLeer(), array_map('intval', (array)($x['rec'][$art] ?? [])));
        if (!$su) { if (!$me || $me['rolle'] !== 'trainer' || kNorm($me['club'] ?? '') !== kNorm($x['gym'] ?? '')) fail('Die Bilanz ändert nur der Trainer aus dem gleichen Gym (Rolle „Trainer“) oder die WBU', 403);
            foreach ($neu as $f => $v) if ($v < $alt[$f]) fail('Die Bilanz kann nur ergänzt werden – Zahlen dürfen nicht kleiner werden. Fehler bitte an die WBU melden.'); }
        $x['rec'][$art] = $neu;
        $x['log'][] = ['at' => time(), 'by' => $su ? 'WBU' : ($me['trainer'] . ' (' . $me['club'] . ')'), 'was' => "Bilanz $art (extern): " . implode('-', [$alt['w'], $alt['l'], $alt['d']]) . ' → ' . implode('-', [$neu['w'], $neu['l'], $neu['d']])];
        $x['log'] = array_slice($x['log'], -60); });
    out(['ok' => true]);

case 'k_titel':    // Titel eintragen: WBU-Titel nur WBU; Trainer nur Titel anderer Verbände (Vermerk „extern“) – löschen nur WBU
    $su = kIsSuper($in); $me = clubByToken($in['tok'] ?? '');
    withKaempfer(function (&$k) use ($in, $su, $me) { $id = (string)($in['id'] ?? ''); if (!isset($k[$id])) fail('Kämpfer nicht gefunden', 404); $x = &$k[$id];
        $trainer = $me && $me['rolle'] === 'trainer' && kNorm($me['club'] ?? '') === kNorm($x['gym'] ?? '');
        if (!$su && !$trainer) fail('Titel trägt nur der Trainer aus dem gleichen Gym oder die WBU ein', 403);
        if (isset($in['del'])) { if (!$su) fail('Titel löschen nur die WBU', 403); $t = $x['titel'][(int)$in['del']] ?? null; array_splice($x['titel'], (int)$in['del'], 1);
            $x['log'][] = ['at' => time(), 'by' => 'WBU', 'was' => 'Titel gelöscht: ' . ($t['t'] ?? '')]; return; }
        $t = txt($in['t'] ?? '', 160); if (mb_strlen($t) < 3) fail('Bitte den Titel eintragen');
        $ext = $su ? (int)!empty($in['ext']) : 1;
        if (!$su && preg_match('/\bwbu\b|world boxing union/i', $t)) fail('WBU-Titel trägt nur die WBU ein');
        $x['titel'][] = ['t' => $t, 'j' => txt($in['j'] ?? '', 4), 'ext' => $ext, 'by' => $su ? 'WBU' : $me['trainer']];
        $x['log'][] = ['at' => time(), 'by' => $su ? 'WBU' : $me['trainer'], 'was' => 'Titel eingetragen: ' . $t . ($ext ? ' (extern)' : '')]; });
    out(['ok' => true]);

case 'k_sperre':   // nur WBU: Sperre von Hand eintragen (z. B. K.O. bei einem anderen Verband) oder alle Sperren aufheben (ärztliche Freigabe)
    if (!kIsSuper($in)) fail('Sperren ändert nur die WBU', 403);
    withKaempfer(function (&$k) use ($in) { $id = (string)($in['id'] ?? ''); if (!isset($k[$id])) fail('Kämpfer nicht gefunden', 404); $x = &$k[$id];
        if (!empty($in['frei'])) { $x['frei'] = time(); $x['log'][] = ['at' => time(), 'by' => 'WBU', 'was' => 'Sperre aufgehoben' . (($g = txt($in['grund'] ?? '', 120)) ? ": $g" : '')]; return; }
        $bis = (string)($in['bis'] ?? ''); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bis)) fail('Bitte ein Datum wählen');
        $x['sperren'][] = ['bis' => $bis, 'grund' => txt($in['grund'] ?? '', 160) ?: 'von der WBU eingetragen', 'at' => time()];
        $x['log'][] = ['at' => time(), 'by' => 'WBU', 'was' => 'Sperre bis ' . date('d.m.Y', kTs($bis)) . ' eingetragen']; });
    out(['ok' => true]);

default:
    fail('Unbekannte Aktion');
}
