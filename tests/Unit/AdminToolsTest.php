<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\Api\FailureType;
use Siteinel\WP\Core\Api\TransportException;
use Siteinel\WP\Core\Api\TransportResponse;
use Siteinel\WP\Core\State\InMemoryStateStore;

beforeEach(function (): void {
    $GLOBALS['siteinel_test_options'] = ['siteinel_connected' => true, 'siteinel_domain' => 'example.com', 'siteinel_plan' => 'scout'];
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $GLOBALS['siteinel_test_options'][$name] ?? $default);
    Functions\when('update_option')->alias(function (string $name, $value): bool {
        $GLOBALS['siteinel_test_options'][$name] = $value;

        return true;
    });
    $this->transport = new QueueTransport;
    Siteinel_Sync::$client = new ApiClient(new ClientConfig('https://api.siteinel.test/api/v1', 'example.com', 'wp', '1.0.0-test'), $this->transport, new InMemoryStateStore);
    Siteinel_Sync::client()->credentials()->store('sec-1', str_repeat('s', 64));
});

afterEach(function (): void {
    Siteinel_Sync::$client = null;
});

test('the push test reports delivery, a blocked push with help, or an unreachable App', function (): void {
    $this->transport->queue = [new TransportResponse(200, (string) json_encode(['ok' => false, 'status' => 'failed', 'http_status' => 403, 'error' => 'http_403', 'detail' => 'A WAF blocked it.', 'help_url' => 'https://siteinel.com/docs/push-allowlisting', 'egress_ips' => ['192.0.2.10']]))];
    $blocked = Siteinel_Admin_Tools::run_push_test();
    expect(json_decode($this->transport->sent[0]['body'], true)['push_url'])->toBe('https://example.com/?rest_route=/siteinel/v1/push');
    expect($blocked['ok'])->toBeFalse()->and($blocked['help_url'])->toContain('push-allowlisting');

    $this->transport->queue = [new TransportException(FailureType::Timeout)];
    expect(Siteinel_Admin_Tools::run_push_test())->toMatchArray(['ok' => false, 'error' => 'timeout']);

    $this->transport->queue = [new TransportResponse(402, (string) json_encode(['error' => 'plan_required']))];
    expect(Siteinel_Admin_Tools::run_push_test()['detail'])->toContain('paid plans');
});

test('no-account installs see the free-account prompt once per version', function (): void {
    $GLOBALS['siteinel_test_options']['siteinel_connected'] = false;
    Functions\when('get_current_user_id')->justReturn(1);
    Functions\when('get_user_meta')->justReturn('0.9.0');
    expect(Siteinel_Admin_Tools::show_upgrade_prompt())->toBeTrue();

    Functions\when('get_user_meta')->justReturn(SITEINEL_VERSION);
    expect(Siteinel_Admin_Tools::show_upgrade_prompt())->toBeFalse();

    $GLOBALS['siteinel_test_options']['siteinel_connected'] = true;
    Functions\when('get_user_meta')->justReturn('');
    expect(Siteinel_Admin_Tools::show_upgrade_prompt())->toBeFalse();
});
