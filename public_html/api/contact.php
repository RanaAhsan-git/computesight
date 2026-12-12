<?php
/**
 * ComputeSight website form handler (Hostinger shared hosting, PHP mail()).
 *
 * Receives the contact form and the footer newsletter sign-up (POST from js/main.js) and emails them to the
 * team inbox. Replies in the inbox go straight to the visitor (Reply-To). Always answers with JSON.
 *
 * Protection: same-site posts only, hidden honeypot field, per-IP rate limit, length limits, and newline
 * stripping on everything that goes into a mail header.
 */
declare(strict_types=1);

const TO_EMAIL       = 'mickey@computesight.com';
const FROM_EMAIL     = 'mickey@computesight.com';   // must be a mailbox on this domain, or Hostinger refuses to send
const SITE_HOSTS     = ['computesight.com', 'www.computesight.com'];
const MAX_PER_10_MIN = 5;

header_remove('X-Powered-By');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

function reply(int $code, array $body): void
{
    http_response_code($code);
    echo json_encode($body);
    exit;
}

function field(string $key, int $max): string
{
    $value = isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : '';
    return mb_substr($value, 0, $max);
}

function oneLine(string $value): string
{
    return trim((string) preg_replace('/[\r\n\t]+/', ' ', $value));   // no line breaks = no header injection
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reply(405, ['ok' => false, 'error' => 'Use POST.']);
}

// only accept submissions made from this website's own pages
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
$host = strtolower((string) parse_url($origin, PHP_URL_HOST));
if ($host === '' || !in_array($host, SITE_HOSTS, true)) {
    reply(403, ['ok' => false, 'error' => 'Forbidden.']);
}

// honeypot: a hidden field people never see; bots fill it in. Pretend success and drop it.
if (field('website', 200) !== '') {
    reply(200, ['ok' => true]);
}

// rate limit: at most MAX_PER_10_MIN submissions per visitor IP every 10 minutes
$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$bucket = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cs-form-' . hash('sha256', $ip . __FILE__);
$now = time();
$recent = array_filter(array_map('intval', @file($bucket, FILE_IGNORE_NEW_LINES) ?: []), static fn (int $t): bool => $t > $now - 600);
if (count($recent) >= MAX_PER_10_MIN) {
    reply(429, ['ok' => false, 'error' => 'Too many messages. Please try again in a few minutes.']);
}
$recent[] = $now;
@file_put_contents($bucket, implode("\n", $recent), LOCK_EX);

$email = oneLine(field('email', 200));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    reply(422, ['ok' => false, 'error' => 'Please enter a valid email address.']);
}

$sent = gmdate('Y-m-d H:i') . ' UTC';
$message = field('message', 5000);

if ($message === '') {
    // footer newsletter sign-up (only an email address)
    $subject = 'Newsletter sign-up: ' . $email;
    $body = "New newsletter sign-up on computesight.com\n\n"
          . "Email: {$email}\n\n"
          . "Add this address to the newsletter list.\n\n--\nSent {$sent}\n";
} else {
    // contact form enquiry
    $name = oneLine(field('name', 120));
    if ($name === '') {
        reply(422, ['ok' => false, 'error' => 'Please enter your name.']);
    }
    $company  = oneLine(field('company', 160));
    $interest = oneLine(field('interest', 300));
    $page     = oneLine(field('page', 200));
    $subject  = 'Website enquiry: ' . ($company !== '' ? $company : $name);
    $body = "New enquiry from computesight.com\n\n"
          . "Name:     {$name}\n"
          . "Email:    {$email}\n"
          . 'Company:  ' . ($company !== '' ? $company : '-') . "\n"
          . 'Interest: ' . ($interest !== '' ? $interest : '-') . "\n"
          . 'Page:     ' . ($page !== '' ? $page : '-') . "\n\n"
          . "Message:\n{$message}\n\n"
          . "--\nReply to this email to answer {$name} directly.\nSent {$sent}\n";
}

$headers = [
    'From'                      => 'ComputeSight Website <' . FROM_EMAIL . '>',
    'Reply-To'                  => $email,
    'MIME-Version'              => '1.0',
    'Content-Type'              => 'text/plain; charset=UTF-8',
    'Content-Transfer-Encoding' => '8bit',
    'X-Mailer'                  => 'ComputeSight website',
];

$ok = mail(TO_EMAIL, mb_encode_mimeheader($subject, 'UTF-8'), $body, $headers, '-f' . FROM_EMAIL);

if (!$ok) {
    reply(500, ['ok' => false, 'error' => 'The message could not be sent. Please email ' . TO_EMAIL . ' directly.']);
}
reply(200, ['ok' => true]);
