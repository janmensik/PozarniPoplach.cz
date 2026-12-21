<?php

namespace PozarniPoplach;

/**
 * Minimal transactional email sender using the Brevo REST API
 * (POST https://api.brevo.com/v3/smtp/email). No SDK needed.
 *
 * .env:
 *   BREVO_API_KEY       required
 *   BREVO_SENDER_EMAIL  verified sender in Brevo (default MASTER_EMAIL)
 *   BREVO_SENDER_NAME   default "PožárníPoplach.cz"
 */
class Mailer
{
    public const API_URL = 'https://api.brevo.com/v3/smtp/email';

    public ?string $lastError = null;

    /** @var callable|null fn(string $url, array $headers, string $body): array{status:int, body:string} */
    protected $transport;

    public function __construct(
        protected ?string $apiKey = null,
        protected ?string $senderEmail = null,
        protected ?string $senderName = null,
        ?callable $transport = null
    ) {
        $this->apiKey = self::clean($this->apiKey) ?? self::env('BREVO_API_KEY');
        $this->senderEmail = self::clean($this->senderEmail) ?? self::env('BREVO_SENDER_EMAIL') ?? self::env('MASTER_EMAIL');
        $this->senderName = self::clean($this->senderName) ?? self::env('BREVO_SENDER_NAME') ?? 'PožárníPoplach.cz';
        $this->transport = $transport;
    }

    # ...................................................................
    protected static function env(string $name): ?string
    {
        return self::clean($_ENV[$name] ?? getenv($name));
    }

    # ...................................................................
    protected static function clean(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' && trim($value) !== 'REPLACE_ME' ? trim($value) : null;
    }

    # ...................................................................
    public function isConfigured(): bool
    {
        return $this->apiKey !== null && $this->senderEmail !== null;
    }

    # ...................................................................
    /**
     * @param array<int, array{email: string, name?: string}> $to
     */
    public function send(array $to, string $subject, string $html, ?string $text = null): bool
    {
        $content = ['subject' => $subject, 'htmlContent' => $html];
        if ($text !== null) {
            $content['textContent'] = $text;
        }

        return $this->dispatch($to, $content);
    }

    # ...................................................................
    /**
     * Send a template designed in Brevo. Subject and body come from the
     * template, which reads the values as {{ params.NAME }}.
     *
     * @param array<int, array{email: string, name?: string}> $to
     * @param array<string, scalar> $params
     */
    public function sendTemplate(array $to, int $templateId, array $params = []): bool
    {
        $content = ['templateId' => $templateId];
        if ($params) {
            $content['params'] = $params;
        }

        return $this->dispatch($to, $content);
    }

    # ...................................................................
    protected function dispatch(array $to, array $content): bool
    {
        $this->lastError = null;

        if (!$this->isConfigured()) {
            $this->lastError = 'Brevo is not configured (BREVO_API_KEY / BREVO_SENDER_EMAIL missing).';
            return false;
        }

        $recipients = [];
        foreach ($to as $recipient) {
            $email = trim((string) ($recipient['email'] ?? ''));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $recipients[] = array_filter(['email' => $email, 'name' => $recipient['name'] ?? null]);
            }
        }
        if (!$recipients) {
            $this->lastError = 'No valid recipient.';
            return false;
        }

        $payload = [
            'sender' => ['email' => $this->senderEmail, 'name' => $this->senderName],
            'to' => $recipients,
        ] + $content;

        $response = $this->post(self::API_URL, [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $this->apiKey,
        ], json_encode($payload, JSON_UNESCAPED_UNICODE));

        if ($response['status'] >= 200 && $response['status'] < 300) {
            return true;
        }

        $this->lastError = 'Brevo HTTP ' . $response['status'] . ': ' . mb_substr($response['body'], 0, 500);
        return false;
    }

    # ...................................................................
    /** @return array{status: int, body: string} */
    protected function post(string $url, array $headers, string $body): array
    {
        if ($this->transport) {
            return ($this->transport)($url, $headers, $body);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
        ]);
        $result = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($result === false) {
            $result = 'curl error: ' . curl_error($ch);
        }
        curl_close($ch);

        return ['status' => $status, 'body' => (string) $result];
    }
}
