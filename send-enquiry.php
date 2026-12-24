<?php
// Your Web Creators public form endpoint. Mail credentials live outside public_html.
declare(strict_types=1);
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$wantsJson = stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;
function respond(int $status, string $message): void {
    global $wantsJson;
    http_response_code($status);
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $status === 200, 'message' => $message], JSON_INVALID_UTF8_SUBSTITUTE);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        $title = $status === 200 ? 'Enquiry sent' : 'Enquiry not sent';
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $title . '</title><link rel="stylesheet" href="./assets/css/style.css"><main class="container-fluid shell section"><h1>' . $title . '</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p><p><a class="button button--outline" href="./contact.html#contact-form">Back to contact</a></p></main></html>';
    }
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: POST'); respond(405, 'Please submit an enquiry using the website form.'); }
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 65536) respond(413, 'Your enquiry is too large.');
if (isset($_SERVER['HTTP_ORIGIN']) && !in_array($_SERVER['HTTP_ORIGIN'], ['https://yourwebcreators.com', 'https://www.yourwebcreators.com'], true)) respond(403, 'Please submit your enquiry from our website.');
if (strtolower($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') respond(403, 'Please submit your enquiry from our website.');
function field(string $name, int $max, bool $required = false): string {
    $value = $_POST[$name] ?? '';
    if (!is_string($value) || strlen($value) > $max * 4 || !preg_match('//u', $value)) respond(422, 'Please check your form fields and try again.');
    $value = trim($value);
    // Count UTF-8 characters without requiring mbstring on shared hosting.
    if (preg_match_all('/./us', $value) > $max || ($required && $value === '') || strpos($value, "\0") !== false) respond(422, 'Please check your form fields and try again.');
    return $value;
}
if (field('website', 200) !== '') respond(422, 'Unable to submit this enquiry.');
$name = field('name', 100, true);
$email = field('email', 150, true);
$company = field('company', 150);
$service = field('service', 80, true);
if ($service === 'domain-hosting') $service = 'web-hosting';
$budget = field('budget', 80);
$callWindow = field('call_window', 150);
$message = field('message', 5000, true);
$intent = field('intent', 20);
if (preg_match('/[\r\n]/', $name . $email) || !filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match_all('/./us', $message) < 20 || ($_POST['consent'] ?? '') !== 'on') respond(422, 'Please enter a valid email address, a message of at least 20 characters and accept the Privacy Policy.');
$services = [
    'logo-design'=>'Logo Design', 'branding-solutions'=>'Branding', 'web-design-development'=>'Business Website', 'ecommerce-development'=>'E-Commerce Website',
    'seo'=>'SEO', 'social-media'=>'Social Media', 'marketing-combo'=>'360 Combo', 'digital-marketing'=>'Digital Marketing', 'ppc-sem'=>'PPC & Search Marketing',
    'web-hosting'=>'Web Hosting', 'mobile-app-development'=>'Mobile App Development', 'video-editing-animation'=>'Video Editing & Animation', 'not-sure'=>'Help deciding the right scope'
];
$budgets = ['Let’s discuss','Under $100','$100–$300','$301–$500','$501–$1000','$1001–$2500','Above $2500','Under $1,500','$1,500–$5,000','$5,000–$10,000','$10,000+'];
if (!isset($services[$service]) || !in_array($budget, $budgets, true)) respond(422, 'Please select a valid service and budget.');
// Keep the config and rate-limit counters outside the public document root.
$privateRoot = dirname(__DIR__);
$configPath = $privateRoot . '/ywc-mail-config.php';
if (!is_file($configPath) || !is_readable($configPath)) { error_log('YWC mail: private configuration missing.'); respond(503, 'Our enquiry service is temporarily unavailable. Please email hello@yourwebcreators.com directly.'); }
try {
    $config = require $configPath;
    if (!is_array($config) || empty($config['password']) || $config['password'] === 'REPLACE_WITH_MAILBOX_PASSWORD') throw new RuntimeException('Configuration incomplete');
    // Limit repeated valid submissions from the same originating IP; no raw IP stored in filename.
    $rateDir = $privateRoot . '/ywc-mail-rate';
    if (!is_dir($rateDir) && !@mkdir($rateDir, 0700, true) && !is_dir($rateDir)) throw new RuntimeException('Rate storage unavailable');
    $rateFile = $rateDir . '/' . hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown')) . '.json';
    $handle = @fopen($rateFile, 'c+');
    if (!$handle || !flock($handle, LOCK_EX)) throw new RuntimeException('Rate storage unavailable');
    @chmod($rateFile, 0600);
    $now = time(); $record = json_decode(stream_get_contents($handle) ?: '[]', true);
    $record = is_array($record) ? array_values(array_filter($record, static function ($t) use ($now) { return is_int($t) && $t > $now - 300; })) : [];
    if (count($record) >= 5) { flock($handle, LOCK_UN); fclose($handle); header('Retry-After: 300'); respond(429, 'Too many enquiries. Please wait a few minutes before trying again.'); }
    $record[] = $now; rewind($handle); ftruncate($handle, 0); fwrite($handle, json_encode($record)); fflush($handle); flock($handle, LOCK_UN); fclose($handle);
    // Periodically prune expired counters. The directory is never web-accessible.
    if (random_int(1, 100) === 1) foreach (glob($rateDir . '/*.json') ?: [] as $file) { if (is_file($file) && filemtime($file) < $now - 86400) @unlink($file); }
    require_once __DIR__ . '/assets/vendor/phpmailer/src/Exception.php';
    require_once __DIR__ . '/assets/vendor/phpmailer/src/PHPMailer.php';
    require_once __DIR__ . '/assets/vendor/phpmailer/src/SMTP.php';
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP(); $mail->Host = 'mail.yourwebcreators.com'; $mail->Port = 587;
    $mail->SMTPAuth = true; $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Username = 'hello@yourwebcreators.com'; $mail->Password = (string)$config['password'];
    $mail->Timeout = 15; $mail->CharSet = 'UTF-8'; $mail->SMTPDebug = 0;
    $mail->setFrom('hello@yourwebcreators.com', 'Your Web Creators');
    $mail->addAddress('sk099086@gmail.com'); // Testing inbox; change only here when going live.
    $mail->addReplyTo($email, $name);
    $mail->isHTML(false);
    $mail->Subject = 'YWC project enquiry: ' . $services[$service];
    $mail->Body = implode("\n", [
        'New website enquiry', '',
        $intent === 'call' ? 'Request: Discovery call' : 'Request: Project enquiry',
        'Name: ' . $name, 'Email: ' . $email, 'Company: ' . ($company ?: 'Not supplied'),
        'Service: ' . $services[$service], 'Budget: ' . $budget, 'Preferred call window: ' . ($callWindow ?: 'Not supplied'),
        '', 'Project context:', $message, '', 'Privacy Policy consent: Yes'
    ]);
    if (!$mail->send()) throw new RuntimeException('Mail not accepted');
    respond(200, 'Thank you! Your enquiry has been sent. Our team will be in touch.');
} catch (Throwable $e) {
    // Keep SMTP diagnostics and credentials out of public responses.
    error_log('YWC mail: enquiry failed (' . get_class($e) . ').');
    respond(503, 'We could not send your enquiry right now. Your message is still in the form; please try again or email hello@yourwebcreators.com directly.');
}
