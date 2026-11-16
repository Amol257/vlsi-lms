<?php
/**
 * Transactional Email Dispatcher for VLSI LMS
 * Sends emails using Resend HTTPS API via cURL, or falls back to server log.
 */
require_once __DIR__ . '/bootstrap.php';

/**
 * Send an email via Resend API or file log fallback.
 *
 * @param string $to Recipient email address
 * @param string $subject Email subject line
 * @param string $html_body Full HTML content
 * @param string $text_body Plain text fallback
 * @return array{success: bool, id: ?string, error: ?string}
 */
function lms_send_email(string $to, string $subject, string $html_body, string $text_body = ''): array {
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'id' => null, 'error' => 'Invalid recipient email'];
    }

    $api_key = lms_config('resend.api_key');
    $from = lms_config('mail.from', 'VLSI Insights <learn@vlsiinsights.com>');

    // Check if Resend API key is configured
    if (!empty($api_key) && is_string($api_key) && !str_contains($api_key, 'placeholder') && !str_contains($api_key, '<')) {
        $payload = [
            'from' => $from,
            'to' => [$to],
            'subject' => $subject,
            'html' => $html_body
        ];
        if (!empty($text_body)) {
            $payload['text'] = $text_body;
        }

        $ch = curl_init('https://api.resend.com/emails');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . trim($api_key),
                'Content-Type: application/json'
            ],
            CURLOPT_TIMEOUT => 10
        ]);

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err) {
            error_log("Resend curl error sending to {$to}: {$err}");
            return ['success' => false, 'id' => null, 'error' => $err];
        }

        if ($http_code >= 200 && $http_code < 300) {
            $data = json_decode($response, true);
            $msg_id = $data['id'] ?? null;
            return ['success' => true, 'id' => $msg_id, 'error' => null];
        } else {
            error_log("Resend API error ({$http_code}): {$response}");
            return ['success' => false, 'id' => null, 'error' => "HTTP {$http_code}: {$response}"];
        }
    }

    // Fallback: Log to secure log file when Resend is unconfigured
    $log_line = sprintf(
        "[%s] MAIL_FALLBACK to=%s subject=\"%s\"\n",
        date('Y-m-d H:i:s'),
        $to,
        str_replace('"', '\"', $subject)
    );
    error_log($log_line);

    return ['success' => true, 'id' => 'fallback-logged', 'error' => null];
}
