<?php
/**
 * Application email delivery and notification helper.
 * Supports PHPMailer (when installed) and native PHP 8.2 OpenSSL SMTP STARTTLS/SSL
 * for Gmail SMTP (smtp.gmail.com:587 TLS) without hardcoded credentials.
 * Fails gracefully and logs delivery states cleanly into `email_logs`.
 */

if (!defined('FIB_MAILER_LOADED')) {
    define('FIB_MAILER_LOADED', true);

    function isPhpMailerAvailable(): bool {
        if (class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
            return true;
        }
        $vendorAutoload = __DIR__ . '/../vendor/autoload.php';
        $bundledPhpMailer = __DIR__ . '/../libs/PHPMailer/src/PHPMailer.php';
        if (is_file($vendorAutoload)) {
            require_once $vendorAutoload;
            return class_exists('PHPMailer\\PHPMailer\\PHPMailer');
        }
        if (is_file($bundledPhpMailer)) {
            require_once __DIR__ . '/../libs/PHPMailer/src/Exception.php';
            require_once $bundledPhpMailer;
            require_once __DIR__ . '/../libs/PHPMailer/src/SMTP.php';
            return class_exists('PHPMailer\\PHPMailer\\PHPMailer');
        }
        return false;
    }

    function isNativeSmtpTransportAvailable(): bool {
        return function_exists('stream_socket_client') && extension_loaded('openssl');
    }

    function isSmtpConfigured(): bool {
        if (!defined('SMTP_ENABLED') || SMTP_ENABLED !== true) {
            return false;
        }
        if (
            !defined('SMTP_HOST') || trim((string)SMTP_HOST) === '' ||
            !defined('SMTP_USER') || trim((string)SMTP_USER) === '' ||
            !defined('SMTP_PASS') || trim((string)SMTP_PASS) === ''
        ) {
            return false;
        }
        return isPhpMailerAvailable() || isNativeSmtpTransportAvailable();
    }

    /**
     * Resolve sender email & display name cleanly (aligning Gmail From with SMTP_USER when needed).
     */
    function resolveMailerSender(): array {
        $fromEmail = defined('MAIL_FROM_EMAIL') ? trim((string)MAIL_FROM_EMAIL) : '';
        $smtpUser = defined('SMTP_USER') ? trim((string)SMTP_USER) : '';
        if (($fromEmail === '' || strcasecmp($fromEmail, 'noreply@ctu.edu.ph') === 0) && filter_var($smtpUser, FILTER_VALIDATE_EMAIL)) {
            $fromEmail = $smtpUser;
        }
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL) && filter_var($smtpUser, FILTER_VALIDATE_EMAIL)) {
            $fromEmail = $smtpUser;
        }
        $fromName = defined('MAIL_FROM_NAME') && trim((string)MAIL_FROM_NAME) !== ''
            ? trim((string)MAIL_FROM_NAME)
            : 'FindItBack – Campus Lost & Found';

        return ['email' => $fromEmail, 'name' => $fromName];
    }

    /**
     * Build canonical application URLs strictly from trusted config (never HTTP_HOST).
     * Rejects scheme prefixes or protocol-relative paths to prevent phishing redirects.
     */
    function buildAppAbsoluteUrl(string $relativePath = ''): string {
        $cleanRel = ltrim(trim($relativePath), '/');
        if ($cleanRel !== '' && preg_match('#^(?:[a-z][a-z0-9+\-.]*:|//)#i', $cleanRel)) {
            return '';
        }
        if (defined('APP_URL') && trim((string)APP_URL) !== '') {
            $base = trim((string)APP_URL);
            $parts = @parse_url($base);
            if (is_array($parts) && isset($parts['scheme'], $parts['host']) && in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
                return rtrim($base, '/') . '/' . $cleanRel;
            }
        }
        if (PHP_SAPI === 'cli') {
            $pathPrefix = defined('BASE_URL') ? '/' . trim((string)BASE_URL, '/') . '/' : '/LostandFoundSystem/';
            return 'http://localhost' . $pathPrefix . $cleanRel;
        }
        return '';
    }

    /**
     * Strip sensitive credential text, base64 auth strings, tokens, and normalize error strings before logging.
     */
    function sanitizeMailErrorSummary(string $raw): string {
        $clean = trim(preg_replace('/\s+/', ' ', $raw));
        if (defined('SMTP_PASS') && trim((string)SMTP_PASS) !== '') {
            $passVal = (string)SMTP_PASS;
            $clean = str_replace([$passVal, base64_encode($passVal)], '[REDACTED]', $clean);
        }
        $clean = preg_replace('/token=[a-f0-9]{16,}/i', 'token=[REDACTED]', $clean) ?? $clean;
        return mb_substr($clean, 0, 240);
    }

    /**
     * Low-level PHP OpenSSL SMTP client supporting Gmail port 587 STARTTLS and 465 SMTPS.
     */
    function sendViaNativeSmtp(
        string $host,
        int $port,
        string $encryption,
        string $username,
        string $password,
        string $fromEmail,
        string $fromName,
        string $toEmail,
        string $toName,
        string $subject,
        string $htmlBody,
        string $altBody
    ): array {
        $schemePrefix = ($encryption === 'ssl') ? 'ssl://' : 'tcp://';
        $remote = $schemePrefix . $host . ':' . ($port > 0 ? $port : 587);
        $context = stream_context_create([
            'ssl' => [
                'verify_peer'       => true,
                'verify_peer_name'  => true,
                'allow_self_signed' => false,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($remote, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
        if (!$fp) {
            return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary("SMTP connect failed ({$errno}): {$errstr}")];
        }

        stream_set_timeout($fp, 10);

        $readResponse = static function () use ($fp): array {
            $lines = [];
            $code = 0;
            while (!feof($fp)) {
                $line = fgets($fp, 1024);
                if ($line === false) {
                    break;
                }
                $lineTrim = rtrim($line, "\r\n");
                $lines[] = $lineTrim;
                if (preg_match('/^(\d{3})([ -])/', $lineTrim, $m)) {
                    $code = (int)$m[1];
                    if ($m[2] === ' ') {
                        break;
                    }
                } else {
                    break;
                }
            }
            return ['code' => $code, 'text' => implode(' | ', $lines)];
        };

        $writeCmd = static function (string $cmd) use ($fp): bool {
            return fwrite($fp, $cmd . "\r\n") !== false;
        };

        try {
            $greet = $readResponse();
            if ($greet['code'] !== 220) {
                fclose($fp);
                return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary('Unexpected SMTP greeting: ' . $greet['text'])];
            }

            $ehloHost = 'localhost';
            $writeCmd('EHLO ' . $ehloHost);
            $ehlo = $readResponse();
            if ($ehlo['code'] !== 250) {
                fclose($fp);
                return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary('SMTP EHLO failed: ' . $ehlo['text'])];
            }

            if ($encryption === 'tls') {
                $writeCmd('STARTTLS');
                $tlsResp = $readResponse();
                if ($tlsResp['code'] !== 220) {
                    fclose($fp);
                    return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary('SMTP STARTTLS rejected: ' . $tlsResp['text'])];
                }
                if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    fclose($fp);
                    return ['ok' => false, 'configured' => true, 'error' => 'Failed to upgrade SMTP socket to TLS encryption.'];
                }
                $writeCmd('EHLO ' . $ehloHost);
                $ehloTls = $readResponse();
                if ($ehloTls['code'] !== 250) {
                    fclose($fp);
                    return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary('Post-TLS EHLO failed: ' . $ehloTls['text'])];
                }
            }

            $writeCmd('AUTH LOGIN');
            $authResp = $readResponse();
            if ($authResp['code'] !== 334) {
                fclose($fp);
                return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary('SMTP AUTH LOGIN failed: ' . $authResp['text'])];
            }

            $writeCmd(base64_encode($username));
            $userResp = $readResponse();
            if ($userResp['code'] !== 334) {
                fclose($fp);
                return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary('SMTP username rejected: ' . $userResp['text'])];
            }

            $writeCmd(base64_encode($password));
            $passResp = $readResponse();
            if ($passResp['code'] !== 235) {
                fclose($fp);
                return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary('SMTP authentication failed (check Gmail App Password): ' . $passResp['text'])];
            }

            $writeCmd('MAIL FROM:<' . $fromEmail . '>');
            $fromResp = $readResponse();
            if ($fromResp['code'] !== 250) {
                fclose($fp);
                return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary('SMTP MAIL FROM rejected: ' . $fromResp['text'])];
            }

            $writeCmd('RCPT TO:<' . $toEmail . '>');
            $rcptResp = $readResponse();
            if (!in_array($rcptResp['code'], [250, 251], true)) {
                fclose($fp);
                return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary('SMTP RCPT TO rejected: ' . $rcptResp['text'])];
            }

            $writeCmd('DATA');
            $dataResp = $readResponse();
            if ($dataResp['code'] !== 354) {
                fclose($fp);
                return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary('SMTP DATA rejected: ' . $dataResp['text'])];
            }

            $safeFromName = str_replace(["\r", "\n"], '', $fromName);
            $safeToName = str_replace(["\r", "\n"], '', $toName ?: $toEmail);
            $safeSubject = str_replace(["\r", "\n"], '', $subject);
            $encodedSubject = '=?UTF-8?B?' . base64_encode($safeSubject) . '?=';
            $encodedFromName = '=?UTF-8?B?' . base64_encode($safeFromName) . '?=';
            $encodedToName = '=?UTF-8?B?' . base64_encode($safeToName) . '?=';

            $plainBody = $altBody !== '' ? $altBody : trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</tr>'], "\n", $htmlBody)));
            $boundary = '=_FIB_' . bin2hex(random_bytes(12));

            $headers = [
                'Date: ' . date('r'),
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@finditback.local>',
                "From: {$encodedFromName} <{$fromEmail}>",
                "To: {$encodedToName} <{$toEmail}>",
                "Subject: {$encodedSubject}",
                'MIME-Version: 1.0',
                "Content-Type: multipart/alternative; boundary=\"{$boundary}\"",
            ];

            $payload = implode("\r\n", $headers) . "\r\n\r\n"
                . "--{$boundary}\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($plainBody), 76, "\r\n") . "\r\n"
                . "--{$boundary}\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($htmlBody), 76, "\r\n") . "\r\n"
                . "--{$boundary}--\r\n";

            // Dot-stuff per RFC 5321
            $dotStuffed = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $payload));
            $wireData = str_replace("\n", "\r\n", $dotStuffed) . "\r\n.";

            if (fwrite($fp, $wireData . "\r\n") === false) {
                fclose($fp);
                return ['ok' => false, 'configured' => true, 'error' => 'Failed writing message data to SMTP stream.'];
            }

            $endResp = $readResponse();
            $writeCmd('QUIT');
            @fclose($fp);

            if ($endResp['code'] !== 250) {
                return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary('SMTP message rejected: ' . $endResp['text'])];
            }

            return ['ok' => true, 'configured' => true, 'error' => ''];
        } catch (Throwable $e) {
            @fclose($fp);
            return ['ok' => false, 'configured' => true, 'error' => sanitizeMailErrorSummary($e->getMessage())];
        }
    }

    /**
     * Send an application email safely using PHPMailer if installed, or native OpenSSL STARTTLS SMTP.
     */
    function sendAppEmail(string $toEmail, string $toName, string $subject, string $htmlBody, string $altBody = ''): array {
        $toEmail = trim($toEmail);
        if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'configured' => isSmtpConfigured(), 'error' => 'Recipient email address is invalid.'];
        }

        if (!isSmtpConfigured()) {
            return ['ok' => false, 'configured' => false, 'error' => 'SMTP email delivery is disabled or unconfigured on this server.'];
        }

        $sender = resolveMailerSender();
        if (!filter_var($sender['email'], FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'configured' => false, 'error' => 'Sender email address is not configured.'];
        }

        $host = trim((string)SMTP_HOST);
        $port = defined('SMTP_PORT') ? (int)SMTP_PORT : 587;
        $enc = defined('SMTP_ENCRYPTION') ? strtolower(trim((string)SMTP_ENCRYPTION)) : 'tls';
        $user = trim((string)SMTP_USER);
        $pass = (string)SMTP_PASS;

        if (isPhpMailerAvailable()) {
            try {
                $mailClass = 'PHPMailer\\PHPMailer\\PHPMailer';
                $mail = new $mailClass(true);
                $mail->isSMTP();
                $mail->Host = $host;
                $mail->SMTPAuth = true;
                $mail->Username = $user;
                $mail->Password = $pass;
                $mail->CharSet = 'UTF-8';
                $mail->Timeout = 10;

                if ($enc === 'ssl') {
                    $mail->SMTPSecure = 'ssl';
                    $mail->Port = $port > 0 ? $port : 465;
                } else {
                    $mail->SMTPSecure = 'tls';
                    $mail->Port = $port > 0 ? $port : 587;
                }

                $mail->setFrom($sender['email'], $sender['name']);
                $mail->addAddress($toEmail, $toName !== '' ? $toName : $toEmail);
                $mail->isHTML(true);
                $mail->Subject = $subject;
                $mail->Body = $htmlBody;
                $mail->AltBody = $altBody !== '' ? $altBody : trim(strip_tags($htmlBody));

                $mail->send();
                return ['ok' => true, 'configured' => true, 'error' => ''];
            } catch (Throwable $e) {
                $msg = sanitizeMailErrorSummary($e->getMessage());
                error_log('Mail send failed: ' . $msg);
                return ['ok' => false, 'configured' => true, 'error' => $msg ?: 'Unable to send email right now.'];
            }
        }

        $res = sendViaNativeSmtp(
            $host,
            $port,
            $enc,
            $user,
            $pass,
            $sender['email'],
            $sender['name'],
            $toEmail,
            $toName,
            $subject,
            $htmlBody,
            $altBody
        );
        if (!$res['ok']) {
            error_log('Native SMTP send failed: ' . ($res['error'] ?? 'Unknown error'));
        }
        return $res;
    }

    /**
     * Build a consistent FindItBack HTML + Plain-Text email template.
     */
    function buildFindItBackEmailHtml(array $options): array {
        $badge = trim((string)($options['badge'] ?? 'FindItBack Campus Update'));
        $headline = trim((string)($options['headline'] ?? 'Campus Lost & Found Notification'));
        $recipientName = trim((string)($options['recipient_name'] ?? 'Campus Member'));
        $intro = trim((string)($options['intro'] ?? ''));
        $details = is_array($options['details'] ?? null) ? $options['details'] : [];
        $actionNote = trim((string)($options['action_note'] ?? ''));
        $ctaLabel = trim((string)($options['cta_label'] ?? 'Open FindItBack'));
        $ctaPath = trim((string)($options['cta_path'] ?? 'dashboard.php'));
        $ctaUrl = buildAppAbsoluteUrl($ctaPath);

        $rowsHtml = '';
        $rowsText = [];
        foreach ($details as $label => $value) {
            $valStr = trim((string)$value);
            if ($valStr === '') {
                continue;
            }
            $rowsHtml .= '<tr>'
                . '<td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;color:#475569;font-size:13px;font-weight:600;width:36%;vertical-align:top;">'
                . htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td style="padding:8px 12px;border-bottom:1px solid #e2e8f0;color:#0f172a;font-size:13px;vertical-align:top;">'
                . nl2br(htmlspecialchars($valStr, ENT_QUOTES, 'UTF-8')) . '</td>'
                . '</tr>';
            $rowsText[] = "{$label}: {$valStr}";
        }

        $actionBlockHtml = $actionNote !== ''
            ? '<div style="margin:16px 0;padding:12px 14px;border-left:4px solid #c9971c;background:#fffbeb;border-radius:4px;color:#78350f;font-size:13px;line-height:1.55;">'
            . '<strong>Requested Action / Details:</strong><br>' . nl2br(htmlspecialchars($actionNote, ENT_QUOTES, 'UTF-8'))
            . '</div>'
            : '';

        $ctaHtml = $ctaUrl !== ''
            ? '<p style="margin:20px 0 6px;"><a href="' . htmlspecialchars($ctaUrl, ENT_QUOTES, 'UTF-8') . '" style="display:inline-block;padding:11px 20px;background:#102542;color:#ffffff;text-decoration:none;font-weight:700;font-size:13.5px;border-radius:6px;">'
            . htmlspecialchars($ctaLabel, ENT_QUOTES, 'UTF-8') . ' &rarr;</a></p>'
            : '';

        $html = '<!DOCTYPE html><html><body style="margin:0;padding:20px;background:#f4f6f9;font-family:Segoe UI,Arial,sans-serif;color:#1e293b;">'
            . '<div style="max-width:620px;margin:0 auto;background:#ffffff;border:1px solid #cbd5e1;border-radius:8px;overflow:hidden;">'
            . '<div style="background:#102542;padding:18px 24px;border-bottom:4px solid #c9971c;">'
            . '<div style="font-size:11px;letter-spacing:0.08em;text-transform:uppercase;color:#fcd34d;font-weight:700;">CTU Daanbantayan Campus</div>'
            . '<div style="font-size:20px;font-weight:800;color:#ffffff;margin-top:2px;">FindItBack &ndash; Campus Lost &amp; Found</div>'
            . '</div>'
            . '<div style="padding:24px;">'
            . '<span style="display:inline-block;padding:4px 10px;border-radius:999px;background:#eff6ff;color:#1e3a8a;font-size:11.5px;font-weight:700;margin-bottom:10px;">'
            . htmlspecialchars($badge, ENT_QUOTES, 'UTF-8') . '</span>'
            . '<h2 style="margin:0 0 10px;font-size:18px;color:#0f172a;">' . htmlspecialchars($headline, ENT_QUOTES, 'UTF-8') . '</h2>'
            . '<p style="margin:0 0 12px;font-size:14px;line-height:1.55;">Hello <strong>' . htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8') . '</strong>,</p>'
            . ($intro !== '' ? '<p style="margin:0 0 14px;font-size:14px;line-height:1.6;color:#334155;">' . nl2br(htmlspecialchars($intro, ENT_QUOTES, 'UTF-8')) . '</p>' : '')
            . ($rowsHtml !== '' ? '<table style="width:100%;border-collapse:collapse;border:1px solid #e2e8f0;border-radius:6px;margin:14px 0;">' . $rowsHtml . '</table>' : '')
            . $actionBlockHtml
            . $ctaHtml
            . '<p style="margin:18px 0 0;font-size:12px;color:#64748b;line-height:1.5;">You are receiving this official notice from FindItBack (Supreme Student Government Custody &amp; Campus Lost and Found Registry, CTU Daanbantayan Campus).</p>'
            . '</div>'
            . '</div></body></html>';

        $textLines = array_filter([
            'FindItBack - Campus Lost & Found (CTU Daanbantayan Campus)',
            strtoupper($badge) . ': ' . $headline,
            'Hello ' . $recipientName . ',',
            $intro,
            !empty($rowsText) ? implode("\n", $rowsText) : '',
            $actionNote !== '' ? "Requested Action / Details:\n" . $actionNote : '',
            $ctaUrl !== '' ? "{$ctaLabel}: {$ctaUrl}" : '',
        ]);

        return [
            'html' => $html,
            'text' => implode("\n\n", $textLines),
        ];
    }

    /**
     * Insert a safe delivery record into `email_logs` (never throws or exposes credentials).
     */
    function recordEmailLog(PDO $pdo, array $entry): void {
        try {
            $ins = $pdo->prepare(
                "INSERT INTO email_logs
                    (recipient_user_id, recipient_email, recipient_role, event_key, entity_type, entity_id, subject, status, error_summary, dedup_key, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
            );
            $ins->execute([
                isset($entry['recipient_user_id']) && (int)$entry['recipient_user_id'] > 0 ? (int)$entry['recipient_user_id'] : null,
                mb_substr(trim((string)($entry['recipient_email'] ?? '')), 0, 190),
                mb_substr(trim((string)($entry['recipient_role'] ?? 'user')), 0, 30),
                mb_substr(trim((string)($entry['event_key'] ?? 'notification')), 0, 80),
                isset($entry['entity_type']) && $entry['entity_type'] !== '' ? mb_substr((string)$entry['entity_type'], 0, 30) : null,
                isset($entry['entity_id']) && (int)$entry['entity_id'] > 0 ? (int)$entry['entity_id'] : null,
                mb_substr(trim((string)($entry['subject'] ?? 'FindItBack Notification')), 0, 255),
                in_array(($entry['status'] ?? ''), ['sent', 'failed', 'skipped'], true) ? $entry['status'] : 'failed',
                isset($entry['error_summary']) && trim((string)$entry['error_summary']) !== ''
                    ? sanitizeMailErrorSummary((string)$entry['error_summary'])
                    : null,
                isset($entry['dedup_key']) && trim((string)$entry['dedup_key']) !== ''
                    ? mb_substr(trim((string)$entry['dedup_key']), 0, 120)
                    : null,
            ]);
        } catch (Throwable $e) {
            error_log('Failed writing email_logs: ' . $e->getMessage());
        }
    }

    /**
     * Send a tracked email for a specific workflow event with duplicate suppression & graceful failure.
     * Should ALWAYS be called after DB commits so mail failures cannot disrupt transactions.
     */
    function sendTrackedEventEmail(PDO $pdo, array $params): array {
        $toEmail = trim((string)($params['recipient_email'] ?? ''));
        $toName = trim((string)($params['recipient_name'] ?? 'Campus Member'));
        $toUserId = (int)($params['recipient_user_id'] ?? 0);
        $role = trim((string)($params['recipient_role'] ?? 'user'));
        $eventKey = trim((string)($params['event_key'] ?? 'notification'));
        $entityType = isset($params['entity_type']) ? trim((string)$params['entity_type']) : null;
        $entityId = isset($params['entity_id']) ? (int)$params['entity_id'] : null;
        $subject = trim((string)($params['subject'] ?? 'FindItBack Notification'));
        $dedupKey = trim((string)($params['dedup_key'] ?? ''));

        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'configured' => isSmtpConfigured(), 'status' => 'skipped', 'error' => 'Invalid or empty recipient email.'];
        }

        if ($dedupKey !== '') {
            try {
                $dupStmt = $pdo->prepare(
                    "SELECT id FROM email_logs
                     WHERE dedup_key = ?
                       AND (status = 'sent' OR (status = 'skipped' AND created_at >= DATE_SUB(NOW(), INTERVAL 2 MINUTE)))
                     LIMIT 1"
                );
                $dupStmt->execute([mb_substr($dedupKey, 0, 120)]);
                if ($dupStmt->fetchColumn()) {
                    return ['ok' => true, 'configured' => isSmtpConfigured(), 'status' => 'deduped', 'error' => ''];
                }
            } catch (Throwable $e) {
                // Proceed carefully if dedup lookup fails
            }
        }

        $rendered = buildFindItBackEmailHtml($params);

        if (!isSmtpConfigured()) {
            $msg = 'SMTP delivery is disabled or unconfigured on this server; in-app notification preserved.';
            recordEmailLog($pdo, [
                'recipient_user_id' => $toUserId,
                'recipient_email'   => $toEmail,
                'recipient_role'    => $role,
                'event_key'         => $eventKey,
                'entity_type'       => $entityType,
                'entity_id'         => $entityId,
                'subject'           => $subject,
                'status'            => 'skipped',
                'error_summary'     => $msg,
                'dedup_key'         => $dedupKey,
            ]);
            return ['ok' => false, 'configured' => false, 'status' => 'skipped', 'error' => $msg];
        }

        $res = sendAppEmail($toEmail, $toName, $subject, $rendered['html'], $rendered['text']);
        $status = !empty($res['ok']) ? 'sent' : 'failed';

        recordEmailLog($pdo, [
            'recipient_user_id' => $toUserId,
            'recipient_email'   => $toEmail,
            'recipient_role'    => $role,
            'event_key'         => $eventKey,
            'entity_type'       => $entityType,
            'entity_id'         => $entityId,
            'subject'           => $subject,
            'status'            => $status,
            'error_summary'     => $res['error'] ?? '',
            'dedup_key'         => $dedupKey,
        ]);

        return [
            'ok'         => !empty($res['ok']),
            'configured' => !empty($res['configured']),
            'status'     => $status,
            'error'      => (string)($res['error'] ?? ''),
        ];
    }

    /**
     * Convenience wrapper to email a registered user by user ID cleanly after commit.
     */
    function sendUserEventEmail(PDO $pdo, int $userId, array $event): array {
        if ($userId <= 0) {
            return ['ok' => false, 'configured' => isSmtpConfigured(), 'status' => 'skipped', 'error' => 'Missing recipient user ID.'];
        }
        try {
            $stmt = $pdo->prepare('SELECT id, name, email, role, account_status FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $u = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$u || strtolower((string)($u['account_status'] ?? 'active')) !== 'active') {
                return ['ok' => false, 'configured' => isSmtpConfigured(), 'status' => 'skipped', 'error' => 'Recipient account inactive or unavailable.'];
            }
            $event['recipient_user_id'] = (int)$u['id'];
            $event['recipient_email'] = (string)$u['email'];
            $event['recipient_name'] = (string)$u['name'];
            $event['recipient_role'] = (string)$u['role'];
            return sendTrackedEventEmail($pdo, $event);
        } catch (Throwable $e) {
            error_log('sendUserEventEmail lookup error: ' . $e->getMessage());
            return ['ok' => false, 'configured' => isSmtpConfigured(), 'status' => 'failed', 'error' => 'Failed looking up user email.'];
        }
    }

    /**
     * Resolve configured administrator notification Gmail recipient(s) cleanly.
     */
    function getConfiguredAdminNotificationEmails(PDO $pdo): array {
        $rawSetting = function_exists('getSystemSetting')
            ? getSystemSetting($pdo, 'admin_notification_email', '')
            : '';
        if ($rawSetting === '' && defined('ADMIN_NOTIFICATION_EMAIL')) {
            $rawSetting = trim((string)ADMIN_NOTIFICATION_EMAIL);
        }
        if (trim($rawSetting) === '') {
            return [];
        }
        $candidates = preg_split('/[\s,;]+/', trim($rawSetting), -1, PREG_SPLIT_NO_EMPTY);
        $valid = [];
        foreach ($candidates as $addr) {
            $addr = strtolower(trim($addr));
            if (filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $valid[] = $addr;
            }
        }
        return array_values(array_unique($valid));
    }

    /**
     * Dispatch a notification email to the configured Admin notification Gmail address(es).
     */
    function notifyAdminsByEmail(PDO $pdo, array $event): int {
        $recipients = getConfiguredAdminNotificationEmails($pdo);
        if (empty($recipients)) {
            return 0;
        }
        $sentOrLogged = 0;
        foreach ($recipients as $addr) {
            $payload = $event;
            $payload['recipient_user_id'] = null;
            $payload['recipient_email'] = $addr;
            $payload['recipient_name'] = 'FindItBack Administrator';
            $payload['recipient_role'] = 'admin';
            if (!empty($event['dedup_key'])) {
                $payload['dedup_key'] = $event['dedup_key'] . ':' . md5($addr);
            }
            $res = sendTrackedEventEmail($pdo, $payload);
            if (!empty($res['ok']) || ($res['status'] ?? '') === 'skipped') {
                $sentOrLogged++;
            }
        }
        return $sentOrLogged;
    }
}
