<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Api\FailureType;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\CurlTransport;
use Siteinel\WP\Gate\FileStateStore;
use Siteinel\WP\Gate\GateStateStore;

test('core state lives in non-autoloaded siteinel_state_* options', function (): void {
    Functions\expect('update_option')->once()->with('siteinel_state_siteinel_rtt', [120], false);
    Functions\expect('get_option')->once()->with('siteinel_state_siteinel_rtt', null)->andReturn([120]);

    $store = new Siteinel_State_Store;
    $store->set('siteinel.rtt', [120]);

    expect($store->get('siteinel.rtt'))->toBe([120]);
});

test('the API credential is shared with the early gate through the guarded config file', function (): void {
    Functions\expect('update_option')->never();
    $store = new Siteinel_State_Store;

    $store->set('siteinel.credentials', ['id' => 'sec-9', 'secret' => 'shh']);

    expect(Config::load()->values['credentials'])->toBe(['id' => 'sec-9', 'secret' => 'shh'])
        ->and((new GateStateStore(new FileStateStore))->get('siteinel.credentials'))->toBe(['id' => 'sec-9', 'secret' => 'shh'])
        ->and($store->get('siteinel.credentials'))->toBe(['id' => 'sec-9', 'secret' => 'shh']);

    $store->forget('siteinel.credentials');
    expect($store->get('siteinel.credentials'))->toBeNull();
});

test('response headers survive the WP Requests dictionary, so secret rotation is seen', function (): void {
    $dictionary = new class
    {
        /** @var array<string, string> */
        private array $data = ['x-siteinel-next-secret-id' => 'sec-2', 'x-siteinel-next-secret' => 'secret-2', 'content-type' => 'application/json'];

        public function getAll(): array
        {
            return $this->data;
        }
    };
    $response = ['body' => '{"plan":"scout"}', 'response' => ['code' => 200]];
    Functions\when('wp_remote_request')->justReturn($response);
    Functions\when('wp_remote_retrieve_headers')->justReturn($dictionary);
    Functions\when('wp_remote_retrieve_response_code')->justReturn(200);
    Functions\when('wp_remote_retrieve_body')->justReturn('{"plan":"scout"}');

    $result = (new Siteinel_Wp_Transport)->send('GET', 'https://api.siteinel.test/api/v1/account', [], '', 2000);

    expect($result->headers['x-siteinel-next-secret-id'])->toBe('sec-2')
        ->and($result->headers['x-siteinel-next-secret'])->toBe('secret-2')
        ->and((array) $dictionary)->not->toHaveKey('x-siteinel-next-secret-id');
});

test('WP HTTP errors map to core failure types', function (string $message, FailureType $type): void {
    expect(Siteinel_Wp_Transport::failure_type($message))->toBe($type);
})->with([
    ['cURL error 28: Operation timed out after 2000 milliseconds', FailureType::Timeout],
    ['cURL error 6: Could not resolve host: api.siteinel.app', FailureType::Dns],
    ['cURL error 60: SSL certificate problem', FailureType::Tls],
    ['cURL error 7: Failed to connect to api.siteinel.app port 443: Connection refused', FailureType::Connect],
]);

test('curl errors map to core failure types', function (int $errno, FailureType $type): void {
    expect(CurlTransport::failureType($errno))->toBe($type);
})->with([[28, FailureType::Timeout], [6, FailureType::Dns], [60, FailureType::Tls], [7, FailureType::Connect], [3, FailureType::Other]]);
