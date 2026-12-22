<?php

require_once __DIR__ . '/../../include/class.Mailer.php';

use PozarniPoplach\Mailer;

test('send posts JSON to Brevo with api-key header', function () {
    $captured = null;
    $mailer = new Mailer('key-123', 'robot@example.com', 'Robot', function ($url, $headers, $body) use (&$captured) {
        $captured = compact('url', 'headers', 'body');
        return ['status' => 201, 'body' => '{"messageId":"x"}'];
    });

    $ok = $mailer->send([['email' => 'a@example.com', 'name' => 'A'], ['email' => 'not-an-email']], 'Subj', '<p>Hi</p>', 'Hi');

    expect($ok)->toBeTrue();
    expect($captured['url'])->toBe(Mailer::API_URL);
    expect($captured['headers'])->toContain('api-key: key-123');
    $payload = json_decode($captured['body'], true);
    expect($payload['sender'])->toBe(['email' => 'robot@example.com', 'name' => 'Robot']);
    expect($payload['to'])->toBe([['email' => 'a@example.com', 'name' => 'A']]);
    expect($payload['subject'])->toBe('Subj');
    expect($payload['textContent'])->toBe('Hi');
});

test('send reports Brevo errors', function () {
    $mailer = new Mailer('key', 'robot@example.com', 'Robot', fn () => ['status' => 401, 'body' => '{"message":"Key not found"}']);

    expect($mailer->send([['email' => 'a@example.com']], 'S', 'H'))->toBeFalse();
    expect($mailer->lastError)->toContain('401')->toContain('Key not found');
});

test('send fails without configuration', function () {
    $saved = [$_ENV['BREVO_API_KEY'] ?? null, getenv('BREVO_API_KEY')];
    unset($_ENV['BREVO_API_KEY']);
    putenv('BREVO_API_KEY');

    $mailer = new Mailer('', 'robot@example.com', null, fn () => throw new RuntimeException('must not be called'));
    expect($mailer->isConfigured())->toBeFalse();
    expect($mailer->send([['email' => 'a@example.com']], 'S', 'H'))->toBeFalse();
    expect($mailer->lastError)->toContain('not configured');

    if ($saved[0] !== null) {
        $_ENV['BREVO_API_KEY'] = $saved[0];
    }
    if ($saved[1] !== false) {
        putenv('BREVO_API_KEY=' . $saved[1]);
    }
});

test('send fails without a valid recipient', function () {
    $mailer = new Mailer('key', 'robot@example.com', 'Robot', fn () => throw new RuntimeException('must not be called'));
    expect($mailer->send([['email' => 'bad']], 'S', 'H'))->toBeFalse();
    expect($mailer->lastError)->toBe('No valid recipient.');
});

test('sendTemplate posts templateId and params without subject or content', function () {
    $payload = null;
    $mailer = new Mailer('key', 'robot@example.com', 'Robot', function ($url, $headers, $body) use (&$payload) {
        $payload = json_decode($body, true);
        return ['status' => 201, 'body' => '{}'];
    });

    expect($mailer->sendTemplate([['email' => 'a@example.com']], 4, ['DEVICE_NAME' => 'Garáž']))->toBeTrue();
    expect($payload['templateId'])->toBe(4);
    expect($payload['params'])->toBe(['DEVICE_NAME' => 'Garáž']);
    expect($payload)->not->toHaveKeys(['subject', 'htmlContent']);
});

test('sendTemplate leaves out empty params and still validates recipients', function () {
    $payload = null;
    $mailer = new Mailer('key', 'robot@example.com', 'Robot', function ($url, $headers, $body) use (&$payload) {
        $payload = json_decode($body, true);
        return ['status' => 201, 'body' => '{}'];
    });

    expect($mailer->sendTemplate([['email' => 'a@example.com']], 4))->toBeTrue();
    expect($payload)->not->toHaveKey('params');

    expect($mailer->sendTemplate([['email' => 'bad']], 4))->toBeFalse();
    expect($mailer->lastError)->toBe('No valid recipient.');
});
