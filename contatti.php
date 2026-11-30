<?php
/**
 * Invio del modulo di contatto via email (hosting Linux Aruba, funzione mail() di PHP).
 *
 * Il modulo in index.html invia qui i dati con fetch() e si aspetta una risposta JSON:
 *   200 {"ok":true}                      messaggio inviato
 *   4xx/5xx {"ok":false,"error":"..."}   dati non validi, spam o errore di invio
 * Senza JavaScript il modulo arriva qui con un normale POST: in quel caso
 * si torna alla pagina con ?inviato=1 oppure si mostra un breve messaggio d'errore.
 *
 * Su Aruba il mittente (From e -f) deve essere una casella del dominio,
 * altrimenti il messaggio viene scartato: per questo l'indirizzo di chi scrive
 * va in Reply-To, così basta premere "Rispondi".
 */

// Richiede PHP 8 (da scegliere nel pannello di Aruba): con PHP 5 dà errore di sintassi.
declare(strict_types=1);
date_default_timezone_set('Europe/Rome');

// ---------- Configurazione ----------
const MAIL_TO        = 'info@guerraimpianti.it';          // dove arrivano le richieste
const MAIL_FROM      = 'info@guerraimpianti.it';          // casella del dominio su Aruba
const MAIL_FROM_NAME = 'Sito Guerra Impianti';
const MAX_PER_HOUR   = 5;                                 // invii massimi per indirizzo IP

// ---------- Risposta ----------
$wantsJson = stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

function reply(int $code, string $error = ''): void
{
    global $wantsJson;
    http_response_code($code);
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($error === '' ? ['ok' => true] : ['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    } elseif ($error === '') {
        header('Location: ./?inviato=1#contatti', true, 303);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><title>Invio non riuscito</title>'
           . '<p>' . htmlspecialchars($error) . '</p><p><a href="./#contatti">Torna al modulo</a></p>';
    }
    exit;
}

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    reply(405, 'Metodo non consentito.');
}

// ---------- Lettura dei campi ----------
// toglie spazi e caratteri di controllo; i ritorni a capo restano solo nel messaggio
function field(string $name, int $max, bool $multiline = false): string
{
    $v = $_POST[$name] ?? '';
    if (!is_string($v)) return '';
    $v = str_replace("\r\n", "\n", $v);
    $v = preg_replace($multiline ? '/[^\P{C}\n\t]/u' : '/\p{C}/u', '', $v) ?? '';
    return mb_substr(trim($v), 0, $max);
}

$nome      = field('nome', 100);
$telefono  = field('telefono', 30);
$email     = field('email', 254);
$messaggio = field('messaggio', 5000, true);
$altcha    = is_string($_POST['altcha'] ?? null) ? substr($_POST['altcha'], 0, 4000) : '';
$trappola  = field('_gotcha', 200);
$privacy   = isset($_POST['privacy']);

// ---------- Anti-spam ----------
// campo trappola compilato: è un bot. Rispondo "ok" per non dargli indizi.
if ($trappola !== '') reply(200);

// ---------- Validazione (stesse regole di js/main.js) ----------
$telOk   = $telefono === '' || (preg_match('/^\+?[\d\s.\/-]{6,20}$/', $telefono) && strlen(preg_replace('/\D/', '', $telefono)) >= 6);
$emailOk = $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) !== false;

if (mb_strlen($nome) < 2 || mb_strlen($messaggio) < 5 || ($telefono === '' && $email === '') || !$telOk || !$emailOk || !$privacy) {
    reply(422, 'Dati mancanti o non validi: controlla i campi del modulo.');
}

// ---------- Verifica ALTCHA (proof-of-work, vedi altcha.php) ----------
require __DIR__ . '/altcha.php';
try {
    $altchaError = $altcha === '' ? 'campo mancante' : altcha_verify($altcha);
} catch (Throwable $e) {
    $altchaError = $e->getMessage();
}
if ($altchaError !== '') {
    error_log('ALTCHA non superato: ' . $altchaError);
    reply(422, 'Verifica anti-spam non superata: spunta di nuovo “Non sono un robot” e riprova.');
}

// ---------- Limite di invii per IP ----------
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$rateFile = sys_get_temp_dir() . '/gi-contatti-' . hash('sha256', $ip . __FILE__) . '.json';
$now = time();
$recent = [];
if (is_file($rateFile)) {
    $recent = array_filter((array)json_decode((string)file_get_contents($rateFile), true), fn($t) => is_int($t) && $t > $now - 3600);
}
if (count($recent) >= MAX_PER_HOUR) {
    reply(429, 'Troppe richieste in poco tempo: riprova più tardi o contattaci per telefono.');
}

// ---------- Composizione dell'email ----------
$host = preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? 'guerraimpianti.it');
$subject = 'Richiesta dal sito: ' . $nome;
$body = "Nuova richiesta dal modulo di contatto di {$host}\n\n"
      . "Nome:      {$nome}\n"
      . 'Telefono:  ' . ($telefono !== '' ? $telefono : '-') . "\n"
      . 'Email:     ' . ($email !== '' ? $email : '-') . "\n"
      . "Privacy:   accettata\n"
      . 'Data:      ' . date('d/m/Y H:i') . "\n\n"
      . "Messaggio:\n{$messaggio}\n";

$headers = [
    'From: ' . mb_encode_mimeheader(MAIL_FROM_NAME, 'UTF-8') . ' <' . MAIL_FROM . '>',
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'X-Mailer: PHP',
];
if ($email !== '') {
    // i campi sono già senza ritorni a capo (niente header injection)
    $headers[] = 'Reply-To: ' . mb_encode_mimeheader($nome, 'UTF-8') . ' <' . $email . '>';
}

// In locale (php -S con CONTATTI_DEV=1) il messaggio viene scritto in un file invece di essere inviato
if (getenv('CONTATTI_DEV')) {
    $sent = file_put_contents(sys_get_temp_dir() . '/gi-contatti-ultimo.eml',
        implode("\r\n", $headers) . "\r\nTo: " . MAIL_TO . "\r\nSubject: {$subject}\r\n\r\n{$body}") !== false;
} else {
    $sent = mail(MAIL_TO, mb_encode_mimeheader($subject, 'UTF-8'), $body, implode("\r\n", $headers), '-f' . MAIL_FROM);
}

if (!$sent) {
    reply(500, 'Invio non riuscito. Riprova o contattaci per telefono o email.');
}

$recent[] = $now;
@file_put_contents($rateFile, json_encode(array_values($recent)), LOCK_EX);
reply(200);
