<?php
/**
 * FFMS Message delivery — email and SMS for alerts and password reset.
 *
 * Every message is written to message_outbox first, then delivered, so there is always a record of what was
 * sent and why a delivery failed. Nothing here needs a paid service:
 *   email  PHP mail(), i.e. the SMTP server set in php.ini (XAMPP ships Mercury) or any real SMTP relay
 *   SMS    a webhook you configure (SMS_WEBHOOK_URL). Without one, SMS messages are recorded as "skipped"
 *          instead of failing, so the rest of the system is unaffected.
 * People only receive alerts if they turned delivery on in their own alert preferences.
 */

require_once __DIR__ . '/../db.php';

class MessageService {
    /**
     * Once the mail server or SMS gateway has refused a message in this run, later messages in the same run are recorded
     * as "skipped" instead of each waiting for the same failure (a background pass may have dozens to send).
     */
    private static array $down = [];

    /** Has this active user switched email or SMS alerts on? (One lookup, so a caller with many alerts can skip the rest.) */
    public static function optedIn(int $userId): bool {
        try {
            $stmt = getDbConnection()->prepare('SELECT notify_email, notify_sms, active FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $u = $stmt->fetch();
            return $u && (int)$u['active'] && ((int)$u['notify_email'] || (int)$u['notify_sms']);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Alert a user through the channels they opted into. */
    public static function forUser(int $userId, string $subject, string $body): void {
        try {
            $db = getDbConnection();
            $stmt = $db->prepare('SELECT email, phone, notify_email, notify_sms, active FROM users WHERE id = ?');
            $stmt->execute([$userId]);
            $u = $stmt->fetch();
            if (!$u || !(int)$u['active']) return;
            if ((int)$u['notify_email'] && !empty($u['email'])) self::send($userId, 'email', $u['email'], $subject, $body);
            if ((int)$u['notify_sms'] && !empty($u['phone'])) self::send($userId, 'sms', $u['phone'], null, mb_substr($body, 0, 300));
        } catch (Throwable $e) {
            error_log('FFMS message error: ' . $e->getMessage());
        }
    }

    /** Record and deliver one message. Returns the final status. */
    public static function send(?int $userId, string $channel, string $to, ?string $subject, string $body): string {
        $db = getDbConnection();
        $db->prepare("INSERT INTO message_outbox (user_id, channel, recipient, subject, body, status) VALUES (?, ?, ?, ?, ?, 'queued')")
           ->execute([$userId, $channel, mb_substr($to, 0, 190), $subject !== null ? mb_substr($subject, 0, 190) : null, $body]);
        $id = (int)$db->lastInsertId();

        $error = null;
        if (isset(self::$down[$channel])) {
            $status = 'skipped'; $error = 'Not attempted: ' . self::$down[$channel];
        } elseif ($channel === 'email') {
            $status = self::deliverEmail($to, (string)$subject, $body, $error) ? 'sent' : 'failed';
            if ($status === 'failed' && $error && strpos($error, 'valid email') === false) self::$down['email'] = 'the mail server refused an earlier message in this run.';
        } else {
            $status = self::deliverSms($to, $body, $error);
            if ($status === 'failed') self::$down['sms'] = 'the SMS gateway refused an earlier message in this run.';
        }
        $db->prepare('UPDATE message_outbox SET status = ?, error = ?, sent_at = ' . ($status === 'sent' ? 'NOW()' : 'NULL') . ' WHERE id = ?')
           ->execute([$status, $error !== null ? mb_substr($error, 0, 250) : null, $id]);
        return $status;
    }

    private static function deliverEmail(string $to, string $subject, string $body, ?string &$error): bool {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { $error = 'Not a valid email address.'; return false; }
        $headers = "From: " . MAIL_FROM . "\r\nContent-Type: text/plain; charset=UTF-8\r\nX-Mailer: FFMS";
        $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
        if (!$ok) $error = 'The mail server did not accept the message (check the SMTP settings in php.ini).';
        return $ok;
    }

    /** POSTs {to, message} to the configured SMS gateway. Returns sent / failed / skipped. */
    private static function deliverSms(string $to, string $body, ?string &$error): string {
        if (SMS_WEBHOOK_URL === '') { $error = 'No SMS gateway is configured.'; return 'skipped'; }
        if (!function_exists('curl_init')) { $error = 'PHP curl is not enabled.'; return 'failed'; }
        $ch = curl_init(SMS_WEBHOOK_URL);
        $headers = ['Content-Type: application/json'];
        if (SMS_WEBHOOK_TOKEN !== '') $headers[] = 'Authorization: Bearer ' . SMS_WEBHOOK_TOKEN;
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['to' => $to, 'message' => $body]),
            CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 3]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($code >= 200 && $code < 300) return 'sent';
        $error = $err !== '' ? $err : "Gateway answered HTTP {$code}.";
        return 'failed';
    }
}
