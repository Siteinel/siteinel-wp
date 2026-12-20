<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\Gate;

if (! class_exists('WP_Post')) {
    class WP_Post
    {
        public string $post_type = 'post';

        public function __construct(public int $ID) {}
    }
}

if (! class_exists('WP_Comment')) {
    class WP_Comment
    {
        public function __construct(public string $comment_post_ID) {}
    }
}

function guardFor(string $userAgent, string $uri = '/'): array
{
    Functions\when('is_post_type_viewable')->justReturn(true);
    Functions\when('wp_parse_url')->alias(fn (string $url) => parse_url($url));
    Functions\when('nocache_headers')->justReturn();
    Functions\when('get_permalink')->alias(fn (WP_Post $post): string => 'https://example.com/'.($post->ID === 1 ? 'members/a/' : 'blog/b/'));
    Functions\when('get_post')->alias(fn (int $id): WP_Post => new WP_Post($id));
    $config = new Config(['site_secret' => str_repeat('a', 64), 'plan' => 'no_account', 'block_confirmed' => false, 'enabled' => true, 'ai_disallowed_paths' => ['/members/'], 'ai_allowed_paths' => ['/open/']]);
    Siteinel_Content_Guard::watch(new Gate($config, new FileListStore(sys_get_temp_dir().'/siteinel-no-list.php')), ['REQUEST_URI' => $uri, 'REQUEST_METHOD' => 'GET', 'HTTP_USER_AGENT' => $userAgent, 'REMOTE_ADDR' => '8.8.4.4'], []);

    return array_map(fn (WP_Post $post): int => $post->ID, Siteinel_Content_Guard::without_closed([new WP_Post(1), new WP_Post(2)]));
}

test('AI agents do not see posts of a closed section anywhere else; people do', function (): void {
    expect(guardFor('GPTBot/1.2'))->toBe([2])
        ->and(has_filter('the_posts', 'Siteinel_Content_Guard::without_closed'))->not->toBeFalse()
        ->and(Siteinel_Content_Guard::embeddable(1))->toBe(0)
        ->and(Siteinel_Content_Guard::embeddable(2))->toBe(2)
        ->and(Siteinel_Content_Guard::open_comments([new WP_Comment('1'), $open = new WP_Comment('2'), 7]))->toBe([$open, 7])
        ->and(guardFor('Mozilla/5.0 Chrome/143'))->toBe([1, 2]);
});

test('a list the owner opened stays whole, but a closed post cannot be asked for through it', function (): void {
    guardFor('GPTBot/1.2', '/open/');

    expect(has_filter('the_posts', 'Siteinel_Content_Guard::without_closed'))->toBeFalse()
        ->and(has_action('template_redirect', 'Siteinel_Content_Guard::refuse_single'))->not->toBeFalse();
});
