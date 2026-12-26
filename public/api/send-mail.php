<?php
declare(strict_types=1);

// env-loader.php না থাকলে require_once fatal error দেয়, ফলে পুরো API খালি 500 হয়ে
// যায় এবং কারণটা ব্রাউজারে দেখা যায় না। তাই আগে ফাইলটি আছে কি না যাচাই করা হচ্ছে।
if (!is_file($envLoader = __DIR__ . '/env-loader.php')) {
    error_log('[Env Loader] Missing required file: ' . $envLoader);
    http_response_code(500);
    header('Content-Type: application/json; charset=UTF-8');
    exit('{"status":"error","code":"env_loader_missing","message":"Server configuration is incomplete."}');
}
require_once $envLoader;

// Error suppression from polluting JSON responses
error_reporting(0);
ini_set('display_errors', '0');

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
    || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// ==========================================
// SMTP Credentials & Global Config
// ==========================================
if (!defined('SMTP_GMAIL_USER')) {
    define('SMTP_GMAIL_USER', env('SMTP_GMAIL_USER', 'imshibaji@gmail.com'));
}
if (!defined('SMTP_GMAIL_PASS')) {
    define('SMTP_GMAIL_PASS', env('SMTP_GMAIL_PASS', ''));
}

/**
 * Strip CR/LF characters from values placed in mail headers to prevent header injection.
 */
function sanitizeMailHeaderValue(string $value): string {
    return trim(str_replace(["\r", "\n", "\0"], ' ', $value));
}

/**
 * Encode UTF-8 mail subject safely for SMTP headers.
 */
function encodeMailSubject(string $subject): string {
    $clean = sanitizeMailHeaderValue($subject);
    if (preg_match('/[^\x20-\x7E]/', $clean)) {
        return '=?UTF-8?B?' . base64_encode($clean) . '?=';
    }
    return $clean;
}

/**
 * Lightweight Native Socket SMTP Sender (Re-usable Helper)
 * Falls back to PHP mail() if SMTP credentials are not configured.
 */
function sendViaGmailSMTP(
    string $to,
    string $subject,
    string $body,
    string $replyToEmail,
    string $replyToName,
    string $smtpUser = SMTP_GMAIL_USER,
    string $smtpPass = SMTP_GMAIL_PASS,
    bool $isHtml = false
): bool {
    $safeTo = sanitizeMailHeaderValue($to);
    $safeReplyEmail = sanitizeMailHeaderValue($replyToEmail);
    $safeReplyName = sanitizeMailHeaderValue($replyToName);
    $encodedSubject = encodeMailSubject($subject);
    $contentType = $isHtml ? 'text/html; charset=UTF-8' : 'text/plain; charset=UTF-8';

    // If SMTP App Password is missing, try PHP native mail() as fallback
    if ($smtpPass === '') {
        error_log('[Mail] SMTP_GMAIL_PASS is empty; falling back to native PHP mail() for: ' . $safeTo);
        $fallbackHeaders  = "MIME-Version: 1.0\r\n";
        $fallbackHeaders .= "Content-Type: {$contentType}\r\n";
        $fallbackHeaders .= "From: Shibaji Debnath <{$smtpUser}>\r\n";
        $fallbackHeaders .= "Reply-To: {$safeReplyName} <{$safeReplyEmail}>\r\n";
        $fallbackHeaders .= "X-Mailer: PHP/" . phpversion();
        return @mail($safeTo, $encodedSubject, $body, $fallbackHeaders);
    }

    $context = stream_context_create([
        'ssl' => [
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'allow_self_signed' => true,
        ],
    ]);

    $socket = @stream_socket_client('ssl://smtp.gmail.com:465', $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) {
        error_log("[Mail SMTP] Socket connection failed ({$errno}): {$errstr}");
        return false;
    }

    $read = function () use ($socket): string {
        $data = '';
        while ($str = fgets($socket, 515)) {
            $data .= $str;
            if (substr($str, 3, 1) === ' ') {
                break;
            }
        }
        return $data;
    };

    $write = function (string $cmd) use ($socket): void {
        fputs($socket, $cmd . "\r\n");
    };

    $read();
    $serverName = sanitizeMailHeaderValue((string)($_SERVER['SERVER_NAME'] ?? 'shibajidebnath.com'));
    $write("EHLO {$serverName}");
    $read();
    $write('AUTH LOGIN');
    $read();
    $write(base64_encode($smtpUser));
    $read();
    $write(base64_encode($smtpPass));
    $authRes = $read();
    if (strpos($authRes, '235') === false) {
        error_log('[Mail SMTP] AUTH LOGIN failed: ' . trim($authRes));
        fclose($socket);
        return false;
    }

    $write("MAIL FROM:<{$smtpUser}>");
    $read();
    $write("RCPT TO:<{$safeTo}>");
    $rcptRes = $read();
    if (strpos($rcptRes, '250') === false && strpos($rcptRes, '251') === false) {
        error_log('[Mail SMTP] RCPT TO rejected: ' . trim($rcptRes));
        fclose($socket);
        return false;
    }

    $write('DATA');
    $read();

    $headers  = "MIME-Version: 1.0\r\n";
    $headers .= "From: Shibaji Debnath <{$smtpUser}>\r\n";
    $headers .= "Reply-To: {$safeReplyName} <{$safeReplyEmail}>\r\n";
    $headers .= "To: <{$safeTo}>\r\n";
    $headers .= "Subject: {$encodedSubject}\r\n";
    $headers .= "Content-Type: {$contentType}\r\n";
    $headers .= "X-Mailer: Native-PHP-SMTP\r\n\r\n";

    // Dot-stuffing per RFC 5321 so lines beginning with "." do not truncate the email
    $safeBody = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $body));
    $safeBody = str_replace("\n", "\r\n", (string)$safeBody);

    $write($headers . $safeBody . "\r\n.");
    $res = $read();
    $write('QUIT');
    fclose($socket);

    $ok = strpos($res, '250') !== false;
    if (!$ok) {
        error_log('[Mail SMTP] DATA send failed: ' . trim($res));
    }
    return $ok;
}

// =========================================================================
// যদি অন্য কোনো ফাইল (যেমন enquiry.php) এটি include করে, তবে নিচের অংশ থামবে
// =========================================================================
if (basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== basename(__FILE__)) {
    return;
}

// =========================================================================
// কন্টাক্ট ফর্ম প্রসেসিং (সরাসরি /api/send-mail.php হিট হলে এটি চলবে)
// =========================================================================
header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method Not Allowed']);
    exit;
}

// Rate Limiting (IP-based, max 5 requests per 10 mins)
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
$rateLimitFile = sys_get_temp_dir() . '/rate_' . md5($ip) . '.json';
$now = time();

if (file_exists($rateLimitFile)) {
    $data = json_decode((string)file_get_contents($rateLimitFile), true);
    if (is_array($data) && ($now - ($data['start_time'] ?? 0)) < 600) {
        if (($data['count'] ?? 0) >= 5) {
            http_response_code(429);
            echo json_encode(['success' => false, 'error' => 'Too many requests. Please retry in 10 minutes.']);
            exit;
        }
        $data['count'] = (int)($data['count'] ?? 0) + 1;
    } else {
        $data = ['start_time' => $now, 'count' => 1];
    }
} else {
    $data = ['start_time' => $now, 'count' => 1];
}
@file_put_contents($rateLimitFile, json_encode($data));

$raw = file_get_contents('php://input');
$input = json_decode((string)$raw, true);

if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid JSON payload.']);
    exit;
}

// 1. Honeypot check
if (!empty($input['company_website_url'])) {
    echo json_encode(['success' => true]);
    exit;
}

// 2. Time-trap check (block ultra-fast bot submissions under 1 second)
$formInitTime = isset($input['form_timestamp']) ? (int)$input['form_timestamp'] : 0;
if ($formInitTime > 0 && ($now - $formInitTime) < 1) {
    echo json_encode(['success' => true]);
    exit;
}

// 3. CSRF Validation
$submittedToken = (string)($input['csrf_token'] ?? '');
$sessionToken = (string)($_SESSION['csrf_token'] ?? '');

if ($submittedToken === '' || $sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
    error_log('[Mail CSRF] Token mismatch. submitted=' . ($submittedToken !== '' ? 'present' : 'empty') . ' session=' . ($sessionToken !== '' ? 'present' : 'empty'));
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Security token mismatch. Please refresh the page and retry.']);
    exit;
}

// Input Sanitization (plain text, do NOT HTML-escape for plain-text emails)
$name = sanitizeMailHeaderValue((string)($input['name'] ?? ''));
$email = filter_var(trim((string)($input['email'] ?? '')), FILTER_VALIDATE_EMAIL);
$scope = sanitizeMailHeaderValue((string)($input['engagement_scope'] ?? 'General Advisory'));
$message = trim((string)($input['message'] ?? ''));

if ($name === '' || !$email || $message === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'error' => 'Please provide a valid name, email, and message.']);
    exit;
}

// Admin notification email
$adminSubject = "Advisory Inquiry: {$name} [{$scope}]";
$adminBody = "Hi Shibaji,\n\n"
           . "You have received a new consultation inquiry:\n\n"
           . "Name: {$name}\n"
           . "Email: {$email}\n"
           . "Scope: {$scope}\n"
           . "IP: {$ip}\n\n"
           . "Message:\n{$message}\n";

$adminRecipient = env('ADMIN_EMAIL', SMTP_GMAIL_USER);
$adminSent = sendViaGmailSMTP((string)$adminRecipient, $adminSubject, $adminBody, (string)$email, $name);

// Auto-reply to sender
$clientSubject = 'Inquiry Received: Technical Consultation with Shibaji Debnath';
$clientBody = "Hi {$name},\n\n"
            . "Thank you for reaching out regarding '{$scope}'.\n\n"
            . "I have received your project details and system requirements. I will review your inquiry and follow up within 24 business hours.\n\n"
            . "Summary of your submission:\n"
            . "--------------------------------------------------\n"
            . "Objective: {$scope}\n"
            . "Message: {$message}\n"
            . "--------------------------------------------------\n\n"
            . "Best regards,\n\n"
            . "Shibaji Debnath\n"
            . "CTO | Senior System Architect\n"
            . "https://shibajidebnath.com\n";

if ($adminSent) {
    @sendViaGmailSMTP((string)$email, $clientSubject, $clientBody, (string)$adminRecipient, 'Shibaji Debnath');

    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    echo json_encode([
        'success'   => true,
        'new_token' => $_SESSION['csrf_token'],
    ]);
} else {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Server failed to deliver email. Please check SMTP credentials or message directly on WhatsApp.',
    ]);
}
