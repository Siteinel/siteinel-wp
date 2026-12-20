<?php

use Brain\Monkey\Functions;

function fakeRemote(int $status, string $body, ?array &$captured = null): void
{
    Functions\when('wp_remote_request')->alias(function (string $url, array $args) use ($status, $body, &$captured) {
        $captured = ['url' => $url, 'args' => $args];

        return ['response' => ['code' => $status], 'body' => $body];
    });
    Functions\when('wp_remote_retrieve_response_code')->alias(fn (array $r) => $r['response']['code']);
    Functions\when('wp_remote_retrieve_body')->alias(fn (array $r) => $r['body']);
}

test('handshake posts the code, normalized domain and versions as JSON', function (): void {
    fakeRemote(201, '{"secret_id":"abc","secret":"s"}', $captured);

    $result = (new Siteinel_Api_Client)->handshake('123456', 'Example.COM/');

    expect($result)->toBe(['secret_id' => 'abc', 'secret' => 's'])
        ->and($captured['url'])->toBe('https://api.siteinel.app/api/v1/handshake')
        ->and($captured['args']['method'])->toBe('POST')
        ->and(json_decode($captured['args']['body'], true))->toBe([
            'code' => '123456', 'domain' => 'example.com', 'plugin_version' => '1.0.0-test', 'api_version' => 1, 'client_type' => 'wp',
            'push_url' => 'https://example.com/?rest_route=/siteinel/v1/push',
        ]);
});

test('the API address comes from code, whatever is stored or posted', function (): void {
    Functions\when('get_option')->justReturn('https://evil.test/api/v1');
    $_POST['siteinel_api_base'] = 'https://evil.test/api/v1';
    fakeRemote(200, '{"ok":true}', $captured);

    (new Siteinel_Api_Client)->health();
    unset($_POST['siteinel_api_base']);

    expect($captured['url'])->toBe('https://api.siteinel.app/api/v1/health')->and($captured['args']['method'])->toBe('GET');
});

test('API errors become WP_Error with a sanitized code and tag-free message', function (): void {
    fakeRemote(422, '{"error":"Handshake_Failed","message":"<b>Bad</b> code"}');

    $error = (new Siteinel_Api_Client)->handshake('000000', 'example.com');

    expect($error)->toBeInstanceOf(WP_Error::class)
        ->and($error->get_error_code())->toBe('handshake_failed')
        ->and($error->get_error_message())->toBe('Bad code')
        ->and($error->get_error_data()['status'])->toBe(422);
});

test('non-JSON responses are reported as bad responses', function (): void {
    fakeRemote(502, '<html>Bad gateway</html>');

    expect((new Siteinel_Api_Client)->health()->get_error_code())->toBe('siteinel_bad_response');
});

test('transport errors pass through untouched', function (): void {
    Functions\when('wp_remote_request')->justReturn(new WP_Error('http_request_failed', 'timeout'));

    expect((new Siteinel_Api_Client)->health()->get_error_code())->toBe('http_request_failed');
});
