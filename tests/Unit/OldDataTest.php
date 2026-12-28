<?php

use Siteinel\WP\Gate\Config;

test('nothing is moved when the owner chose the data folder', function (): void {
    @mkdir(Siteinel_Old_Data::dir(), 0755, true);
    file_put_contents(Siteinel_Old_Data::dir().'/config.php', "<?php return ['site_secret' => '".str_repeat('a', 64)."'];");

    expect(Config::load(Siteinel_Old_Data::dir().'/config.php'))->not->toBeNull()
        ->and(Siteinel_Old_Data::move())->toBeFalse()
        ->and(Siteinel_Old_Data::dir().'/config.php')->toBeFile();
    unlink(Siteinel_Old_Data::dir().'/config.php');
});
