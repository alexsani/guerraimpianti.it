<?php
/**
 * ALTCHA: verifica anti-spam "proof-of-work", senza servizi esterni né cookie.
 *
 * - Aperto dal browser (GET altcha.php) restituisce una nuova sfida in JSON
 *   per il widget <altcha-widget> del modulo di contatto.
 * - Incluso da contatti.php fornisce altcha_verify() per controllare la risposta.
 *
 * Protocollo ALTCHA v3, algoritmo PBKDF2/SHA-256: il server sceglie un numero
 * a caso (counter) e pubblica l'inizio della chiave che ne deriva (keyPrefix);
 * il browser prova i numeri da 0 in su finché non trova la stessa chiave.
 * La sfida è firmata con HMAC, quindi non si può falsificare, e ogni sfida
 * vale una volta sola e per un tempo limitato.
 *
 * La chiave segreta per la firma viene creata al primo utilizzo nel file
 * .altcha-key.php (bloccato dal .htaccess e escluso da Git).
 * Richiede PHP 8.
 */

declare(strict_types=1);

const ALTCHA_ALGORITHM  = 'PBKDF2/SHA-256';
const ALTCHA_COST       = 5000;      // iterazioni PBKDF2 per ogni tentativo
const ALTCHA_MAX_COUNTER = 1500;     // tentativi massimi: circa 1 secondo su un telefono
const ALTCHA_TTL        = 1800;      // la sfida scade dopo 30 minuti
const ALTCHA_KEY_FILE   = __DIR__ . '/.altcha-key.php';

/** Chiave segreta per firmare le sfide: letta dal file, o creata la prima volta. */
function altcha_secret(): string
{
    if (is_file(ALTCHA_KEY_FILE)) {
        $key = include ALTCHA_KEY_FILE;
        if (is_string($key) && strlen($key) >= 32) return $key;
    }
    $key = bin2hex(random_bytes(32));
    $php = "<?php\n// Chiave segreta di ALTCHA, creata automaticamente: non condividerla.\nreturn '{$key}';\n";
    if (file_put_contents(ALTCHA_KEY_FILE, $php, LOCK_EX) === false) {
        throw new RuntimeException('Impossibile salvare la chiave di ALTCHA in ' . ALTCHA_KEY_FILE);
    }
    @chmod(ALTCHA_KEY_FILE, 0600);
    return $key;
}

/** JSON uguale a quello del widget (JSON.stringify con le chiavi in ordine alfabetico). */
function altcha_canonical_json(array $params): string
{
    ksort($params);
    return json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** Chiave derivata: PBKDF2-SHA256(password = nonce + counter a 32 bit, salt). */
function altcha_derive_key(string $nonceHex, string $saltHex, int $counter, int $cost, int $keyLength): string
{
    $password = hex2bin($nonceHex) . pack('N', $counter);
    return hash_pbkdf2('sha256', $password, hex2bin($saltHex), $cost, $keyLength, true);
}

function altcha_create_challenge(): array
{
    $params = [
        'algorithm' => ALTCHA_ALGORITHM,
        'cost'      => ALTCHA_COST,
        'expiresAt' => time() + ALTCHA_TTL,
        'keyLength' => 32,
        'nonce'     => bin2hex(random_bytes(16)),
        'salt'      => bin2hex(random_bytes(16)),
    ];
    $counter = random_int(0, ALTCHA_MAX_COUNTER);
    $key = altcha_derive_key($params['nonce'], $params['salt'], $counter, $params['cost'], $params['keyLength']);
    $params['keyPrefix'] = bin2hex(substr($key, 0, 16));
    ksort($params);
    return [
        'parameters' => $params,
        'signature'  => hash_hmac('sha256', altcha_canonical_json($params), altcha_secret()),
    ];
}

/**
 * Controlla la risposta del widget (campo "altcha" del modulo, in base64).
 * Restituisce '' se è valida, altrimenti il motivo (per il log, non per l'utente).
 */
function altcha_verify(string $payloadB64): string
{
    $payload = json_decode((string)base64_decode($payloadB64, true), true);
    $params    = $payload['challenge']['parameters'] ?? null;
    $signature = $payload['challenge']['signature'] ?? null;
    $solution  = $payload['solution'] ?? null;
    if (!is_array($params) || !is_string($signature) || !is_array($solution)) return 'payload non valido';

    // la firma garantisce che i parametri sono quelli creati da questo server
    $expected = hash_hmac('sha256', altcha_canonical_json($params), altcha_secret());
    if (!hash_equals($expected, $signature)) return 'firma non valida';

    if (($params['algorithm'] ?? '') !== ALTCHA_ALGORITHM) return 'algoritmo non previsto';
    if (!is_int($params['expiresAt'] ?? null) || $params['expiresAt'] < time()) return 'sfida scaduta';

    $counter = $solution['counter'] ?? null;
    $derived = $solution['derivedKey'] ?? null;
    if (!is_int($counter) || $counter < 0 || $counter > 4294967295 || !is_string($derived) || !preg_match('/^[0-9a-f]{64}$/', $derived)) {
        return 'soluzione non valida';
    }
    $key = bin2hex(altcha_derive_key($params['nonce'], $params['salt'], $counter, (int)$params['cost'], (int)$params['keyLength']));
    if (!hash_equals($key, $derived) || !str_starts_with($key, strtolower((string)$params['keyPrefix']))) {
        return 'soluzione errata';
    }

    // ogni sfida si può usare una volta sola: segno il nonce come usato fino alla scadenza
    $dir = sys_get_temp_dir();
    $used = $dir . '/gi-altcha-' . hash('sha256', $params['nonce'] . __DIR__);
    if (is_file($used)) return 'sfida già usata';
    @file_put_contents($used, (string)$params['expiresAt'], LOCK_EX);
    if (random_int(1, 50) === 1) {   // ogni tanto elimino i segni delle sfide scadute
        foreach (glob($dir . '/gi-altcha-*') ?: [] as $f) {
            if ((int)@file_get_contents($f) < time()) @unlink($f);
        }
    }
    return '';
}

// ---------- Chiamata diretta dal browser: nuova sfida ----------
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        echo json_encode(altcha_create_challenge(), JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        error_log('ALTCHA: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Verifica anti-spam non disponibile.']);
    }
}
