<?php
// Contact form on newpage.html#contact. Sends one email through Resend to the league's mailbox.
// POST JSON: name, email, subject, message, website (hidden field, must be empty).
// Uses resend_key and mail_from from dg-config.php, the same two lines the practice emails use.
// An optional 'contact_to' line there sends the messages somewhere else.
// Messages are not kept on the server. uploads/contact-rate.json only holds hashed visitor addresses and times.
header('Content-Type: application/json');
header('Cache-Control: no-store');
require __DIR__ . '/storage.php';
require __DIR__ . '/image-utils.php';

const CONTACT_TO       = 'dgsportsinfo@gmail.com';
const CONTACT_RATE     = __DIR__ . '/uploads/contact-rate.json';
const CONTACT_PER_HOUR = 5;    // messages per visitor per hour
const CONTACT_PER_DAY  = 40;   // everyone together, so spam can't use up the Resend allowance that practice emails need

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}
function contact_config() {
    foreach ([dirname(__DIR__), dirname(__DIR__, 2), __DIR__] as $dir) {   // the same places admin-auth.php looks
        if (!@is_file($dir . '/dg-config.php')) continue;
        $x = include $dir . '/dg-config.php';
        if (is_array($x) && !empty($x['resend_key']) && !empty($x['mail_from'])) return $x;
    }
    return null;
}
function contact_field($in, $key, $max, $oneLine = true) {
    $v = is_string($in[$key] ?? null) ? $in[$key] : '';
    if ($oneLine) $v = preg_replace('/\s+/u', ' ', $v);
    if (mb_strlen(trim($v)) > $max) fail("That is too long. Please keep the $key under $max characters.");
    return dg_clean_text($v, $max);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('POST required', 405);
// Browsers don't let other websites send this type, so only our own page can use the form.
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fail('Bad request');
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 65536), true);
if (!is_array($in)) fail('Bad request');
if (($in['website'] ?? '') !== '') { echo json_encode(['ok' => true]); exit; }   // hidden field: only bots fill it in

$name    = contact_field($in, 'name', 100);
$email   = contact_field($in, 'email', 200);
$subject = contact_field($in, 'subject', 150);
$message = contact_field($in, 'message', 5000, false);
if ($name === '') fail('Please type your name.');
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Please check your email address, so we can write back.');
if ($message === '') fail('Please write a message.');

$cfg = contact_config();
if (!$cfg || !function_exists('curl_init')) fail('Our contact form is not working right now.', 503);

// Count this message before sending it.
if (!dg_ensure_private_uploads()) fail('Our contact form is not working right now.', 500);
$lock = fopen(CONTACT_RATE . '.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX)) fail('Our contact form is busy. Please try again.', 503);
$now  = time();
$who  = substr(hash('sha256', ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '') . '|dg-contact'), 0, 16);   // behind Cloudflare the first one is the visitor
$sent = array_values(array_filter(dg_read_json(CONTACT_RATE), fn($r) => is_array($r) && ($r[1] ?? 0) > $now - 86400));
if (count(array_filter($sent, fn($r) => $r[0] === $who && $r[1] > $now - 3600)) >= CONTACT_PER_HOUR) fail('You have sent a few messages already. Please try again in an hour.', 429);
if (count($sent) >= CONTACT_PER_DAY) fail('Our contact form is very busy today.', 429);
$sent[] = [$who, $now];
dg_write_json(CONTACT_RATE, $sent);
flock($lock, LOCK_UN);
fclose($lock);

// Same sending address as the practice emails, under the website's name. Replying goes to the visitor.
$from = preg_match('/<([^<>]+)>/', $cfg['mail_from'], $m) ? $m[1] : trim($cfg['mail_from']);
$ch = curl_init(getenv('DG_RESEND_URL') ?: 'https://api.resend.com/emails');   // the variable is only for testing
curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cfg['resend_key'], 'Content-Type: application/json', 'User-Agent: dg-contact-form'],
    CURLOPT_POSTFIELDS => json_encode([
        'from'     => "Dwarf Giraffe Website <$from>",
        'to'       => [!empty($cfg['contact_to']) ? (string)$cfg['contact_to'] : CONTACT_TO],
        'reply_to' => $email,
        'subject'  => 'Website message: ' . ($subject !== '' ? $subject : "from $name"),
        'text'     => "Name: $name\nEmail: $email\n" . ($subject !== '' ? "Subject: $subject\n" : '') . "\n$message\n\n--\nSent from the contact form on the website. Press Reply to answer $name.\n",
    ])]);
curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
if ($code < 200 || $code > 299) {
    error_log("Contact form email not sent: Resend answered $code " . curl_error($ch));
    fail('Your message could not be sent.', 502);
}
echo json_encode(['ok' => true]);
