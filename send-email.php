<?php
// PHPMailer SMTP küldő. PHP futtatás szükséges.
// Állítsd be az .env-ben (vagy env változókkal):
// SMTP_HOST, SMTP_PORT (587), SMTP_USER, SMTP_PASS, FROM_EMAIL, TO_EMAIL, CC_EMAIL, SITE_NAME

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

$logFile = __DIR__ . '/form-debug.log';

// Autoload + dotenv (ha van)
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
    if (class_exists(\Dotenv\Dotenv::class)) {
        $dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
        $dotenv->safeLoad();
    }
} else {
    // fallback manual include (ha nincs composer autoload)
    require __DIR__ . '/phpmailer/PHPMailer.php';
    require __DIR__ . '/phpmailer/SMTP.php';
}

// Egyszerű .env fallback betöltés, ha az env üres marad
function loadEnvFallback($path)
{
    if (!file_exists($path)) {
        return;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (str_starts_with(trim($line), '#')) continue;
        if (!str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v, " \t\n\r\0\x0B\"'");
        if (!getenv($k)) {
            putenv("$k=$v");
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
        }
    }
}
loadEnvFallback(__DIR__ . '/.env');

function respond($code, $data)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

function sanitize($value)
{
    if (is_array($value)) return array_map('sanitize', $value);
    return htmlspecialchars(trim($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function base_subject($text)
{
    return '=?UTF-8?B?' . base64_encode($text) . '?=';
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, ['error' => 'Method not allowed']);
}

// JSON vagy form-data
$input = json_decode(file_get_contents('php://input'), true);
if (!$input) $input = $_POST;

$name    = sanitize($input['name'] ?? '');
$company = sanitize($input['company'] ?? '');
$email   = sanitize($input['email'] ?? '');
$phone   = sanitize($input['phone'] ?? '');
$service = sanitize($input['service'] ?? 'general');
$message = sanitize($input['message'] ?? '');

// Szolgáltatás címke
function mapServiceLabel($key)
{
    $labels = [
        'general'        => 'Kapcsolatfelvétel',
        'machine'        => 'Géptelepítés',
        'build'          => 'Ipari kivitelezés',
        'solar'          => 'Ipari napelem',
        'res-solar'      => 'Napelem',
        'res-ev'         => 'Elektromos autó töltő',
        'res-heatpump'   => 'Hőszivattyú',
        'res-inspection' => 'Felülvizsgálat',
        'res-eon'        => 'E.ON regisztrált szerelés',
        'res-fullbuild'  => 'Új épület kivitelezés',
        'res-retrofit'   => 'Felújítás',
        'res-smart'      => 'Okos otthon',
    ];
    return $labels[$key] ?? $key;
}
$serviceLabel = mapServiceLabel($service);

// log request
$logPayload = [
    'time' => date('Y-m-d H:i:s'),
    'service' => $serviceLabel,
    'name' => $name,
    'company' => $company,
    'email' => $email,
    'phone' => $phone,
];
@file_put_contents($logFile, json_encode($logPayload) . PHP_EOL, FILE_APPEND);

$errors = [];
if ($name === '') $errors[] = 'Név kötelező';
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Érvénytelen email';
if ($message === '') $errors[] = 'Üzenet kötelező';
if ($errors) respond(400, ['error' => implode(', ', $errors)]);

// ENV / defaults
$smtpHost = getenv('SMTP_HOST') ?: 'mail.net-tech.hu';
$smtpPort = getenv('SMTP_PORT') ?: 587;
$smtpUser = getenv('SMTP_USER') ?: '';
$smtpPass = getenv('SMTP_PASS') ?: '';
$fromEmail = getenv('FROM_EMAIL') ?: $smtpUser;
$toEmail = getenv('TO_EMAIL') ?: 'sz.daniel27@gmail.com';
$ccEmail = getenv('CC_EMAIL') ?: '';
$siteName = getenv('SITE_NAME') ?: 'IEQ Electric';

// Alap validáció az SMTP-re és feladóra
if (!$smtpUser || strpos($smtpUser, 'SAJAT_EMAIL@DOMAIN') !== false) {
    respond(500, ['error' => 'SMTP_USER nincs beállítva vagy placeholder maradt. Állítsd a teljes e-mail címre a .env-ben.']);
}
if (!$smtpPass || strpos($smtpPass, 'SAJAT_JELSZO') !== false) {
    respond(500, ['error' => 'SMTP_PASS nincs beállítva vagy placeholder maradt. Állítsd a jelszóra/app-jelszóra a .env-ben.']);
}
if (!$fromEmail || stripos($fromEmail, 'SAJAT_EMAIL@DOMAIN') !== false) {
    $fromEmail = $smtpUser;
}

// Levél tartalom
$subject = base_subject("[IEQ] Új üzenet ({$serviceLabel}) - $name");

// Logo beágyazás (ha van)
$logoCid = null;
$logoPath = __DIR__ . '/src/logo.png';
if (file_exists($logoPath)) {
    $logoCid = 'ieq-logo';
}

$html = "
<html lang='hu'>
<head><meta charset='UTF-8'><title>Új üzenet</title></head>
<body style='margin:0;background:#f5f7fb;font-family:-apple-system,BlinkMacSystemFont,\"Segoe UI\",sans-serif;color:#0f1b2a;padding:0;'>
  <div style='max-width:720px;margin:0 auto;padding:24px;'>
    <div style='background:#ffffff;border:1px solid rgba(15,27,42,0.08);border-radius:12px;overflow:hidden;box-shadow:0 10px 28px rgba(20,40,70,0.12);'>
      <div style='display:flex;align-items:center;gap:12px;padding:16px 18px;border-bottom:1px solid rgba(15,27,42,0.06);background:linear-gradient(120deg,rgba(252,70,4,0.06),rgba(255,255,255,0.95));'>
        <div style='height:48px;width:48px;'>
          ##LOGO##
        </div>
        <div>
          <div style='font-weight:700;letter-spacing:0.3px;color:#0f1b2a;'>{$siteName}</div>
          <div style='font-size:12px;color:#4b5a6d;'>Új üzenet érkezett a weboldalról</div>
        </div>
      </div>
      <div style='padding:20px 22px;'>
        <p style='margin:0 0 10px;font-size:12px;color:#f97316;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;'>Űrlap</p>
        <h2 style='margin:0 0 14px;font-size:20px;color:#0f1b2a;'>Szolgáltatás: {$serviceLabel}</h2>
        <div style='background:#f8fbff;border:1px solid rgba(15,27,42,0.06);border-radius:10px;padding:14px 16px;margin-bottom:12px;'>
          <p style='margin:0 0 8px;color:#4b5a6d;font-size:13px;'>Kapcsolati adatok</p>
          <p style='margin:0;color:#0f1b2a;line-height:1.5;'>
            <strong>Név:</strong> {$name}<br>
            <strong>Cégnév:</strong> " . ($company !== '' ? $company : '-') . "<br>
            <strong>Email:</strong> {$email}<br>
            <strong>Telefon:</strong> " . ($phone !== '' ? $phone : '-') . "
          </p>
        </div>
        <div style='background:#ffffff;border:1px solid rgba(15,27,42,0.06);border-radius:10px;padding:14px 16px;'>
          <p style='margin:0 0 8px;color:#4b5a6d;font-size:13px;'>Üzenet</p>
          <p style='margin:0;color:#0f1b2a;white-space:pre-wrap;line-height:1.5;'>{$message}</p>
        </div>
        <p style='margin:16px 0 0;font-size:12px;color:#4b5a6d;'>Beküldve: " . date('Y-m-d H:i:s') . "</p>
      </div>
    </div>
  </div>
</body>
</html>
";
$plain = "Új üzenet ({$serviceLabel})\nNév: {$name}\nCégnév: " . ($company ?: '-') . "\nEmail: {$email}\nTelefon: " . ($phone ?: '-') . "\n\nÜzenet:\n{$message}";

try {
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = $smtpHost;
    $mail->Port = (int)$smtpPort;
    $mail->SMTPAuth = true;
    $mail->Username = $smtpUser;
    $mail->Password = $smtpPass;
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;

    $mail->CharSet = 'UTF-8';
    $mail->setFrom($fromEmail, $siteName);
    $mail->addAddress($toEmail);
    if ($ccEmail) $mail->addCC($ccEmail);
    $mail->addReplyTo($email, $name);

    if ($logoCid) {
        $mail->addEmbeddedImage($logoPath, $logoCid, 'logo.png');
        $html = str_replace('##LOGO##', "<img src=\"cid:{$logoCid}\" alt=\"{$siteName}\" style=\"height:44px;width:44px;object-fit:contain;display:block;\">", $html);
    } else {
        $html = str_replace('##LOGO##', '', $html);
    }

    $mail->Subject = $subject;
    $mail->Body = $html;
    $mail->AltBody = $plain;
    $mail->isHTML(true);

    $mail->send();
    respond(200, ['ok' => true]);
} catch (Throwable $e) {
    @file_put_contents($logFile, '[ERROR] ' . $e->getMessage() . PHP_EOL, FILE_APPEND);
    respond(500, ['error' => 'Küldési hiba (SMTP)', 'detail' => $e->getMessage()]);
}
