<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\AiAgent\AiAgents;
use Siteinel\WP\Core\AiAgent\PathRules;
use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ApiException;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\Api\FailureType;
use Siteinel\WP\Core\Behavior\BrowserSignals;
use Siteinel\WP\Core\Behavior\Detection;
use Siteinel\WP\Core\Behavior\Event;
use Siteinel\WP\Core\Behavior\EventType;
use Siteinel\WP\Core\Challenge\AllowToken;
use Siteinel\WP\Core\Challenge\AppChallengeRenderer;
use Siteinel\WP\Core\Challenge\L0ChallengeService;
use Siteinel\WP\Core\Challenge\L0Renderer;
use Siteinel\WP\Core\Challenge\ResponseHeaders;
use Siteinel\WP\Core\Country\CountryFile;
use Siteinel\WP\Core\Country\VisitorCountry;
use Siteinel\WP\Core\Decision\Action;
use Siteinel\WP\Core\Decision\ChallengeSource;
use Siteinel\WP\Core\Decision\Context;
use Siteinel\WP\Core\Decision\Decision;
use Siteinel\WP\Core\Decision\DecisionEngine;
use Siteinel\WP\Core\Decision\Plan;
use Siteinel\WP\Core\Ip\VisitorAddress;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\ListStore;
use Siteinel\WP\Core\Stats\Outcome;
use Siteinel\WP\Core\Support\VisitorText;

/**
 * The early request gate (Design.md Q3: local-first). Runs before WordPress and any page cache
 * serve the request, with plain PHP only. Order comes from siteinel/core's DecisionEngine:
 * AI user agent on a URL closed to AI → search engine (allowed, or blocked if the owner chose so) → country the owner closed the site to → allow cookie → local list → default allow.
 *
 * Never gated: wp-admin (except admin-ajax.php and admin-post.php for logged-out visitors), wp-login.php, wp-cron.php and the App push route (owners must never be
 * locked out; WordPress auth protects those). CLI never runs the gate.
 */
final class Gate
{
    public const HEADER = 'X-Siteinel';

    /** wp-login.php, wp-cron.php and the scripts in wp-admin (with its network and user screens). */
    private const OWNER_URLS = '~/(?:wp-login\.php|wp-cron\.php|wp-admin(?:/(?:network|user|maint))?(?:/(?:[^/]+\.php)?)?)$~';

    /** In wp-admin by address only: plugins answer logged-out visitors here, so they are gated like any public URL. */
    private const PUBLIC_ADMIN_URLS = '~/wp-admin/admin-(?:ajax|post)\.php$~';

    /** Prefix of WordPress's login cookie. Before WordPress loads it is only a claim (see Siteinel_Ajax_Guard). */
    private const LOGIN_COOKIE = 'wordpress_logged_in_';

    /** Marks a report from the page script, in the URL and in the form data. */
    public const REPORT_FIELD = 'siteinel_signal';

    /** Reasons of a Decision made here: see FailedCaptchas. */
    private const FAILED_CAPTCHAS = 'failed_captchas';

    /** Decisions that wrong captchas do not change: refused by name, or let in for who they are. */
    private const SETTLED = ['ai_user_agent', 'search_engine_blocked', 'search_engine', 'invalid_ip', 'allow_token', 'ai_allowed_url', 'country_blocked'];

    private const PUSH_ROUTE = '/siteinel/v1/push';

    /** WordPress shows what these name, from the query string or a form, whatever the path says. */
    private const CONTENT_VARS = ['p', 'page_id', 'attachment_id', 'attachment', 'name', 'pagename', 'post_type', 'cat', 'category_name', 'tag', 'tag_id', 'author', 'author_name', 's', 'm', 'year', 'monthnum', 'day', 'w', 'feed', 'embed', 'withcomments', 'preview', 'taxonomy', 'term'];

    public function __construct(
        private Config $config,
        private ListStore $store,
        private ?BehaviorRecorder $behavior = null,
        private ?EscalationStore $escalation = null,
        private ?ApiClient $app = null,
        private ?Suspects $suspects = null,
        private ?ActivityLog $activity = null,
        private ?FailedCaptchas $captchas = null,
    ) {}

    /**
     * @param  array<string, mixed>  $server  $_SERVER
     * @param  array<string, mixed>  $cookies  $_COOKIE
     * @param  array<string, mixed>  $post  $_POST
     * @return Response|null null lets the request continue
     */
    public function handle(array $server, array $cookies, array $post, int $nowMs): ?Response
    {
        if (! $this->config->values['enabled'] || $this->isExempt($server, $post, $cookies)) {
            return null;
        }
        if (($redirect = $this->toHttps($server)) !== null) {
            return $redirect;
        }
        $ip = $this->address($server)->address;
        $now = intdiv($nowMs, 1000);
        $userAgent = self::userAgent($server);
        $decision = $this->decide($server, $cookies, $ip, $now, $post);

        if ($decision->action === Action::Allow || $decision->action === Action::Track) {
            $isReport = self::isReport($server, $post);
            $browserCheck = $this->config->values['behavior_check'] ?? true;
            if (! $isReport) {
                $events = $this->behavior?->observe($ip, $server, $now, $decision->reason === 'search_engine', $browserCheck) ?? [];
            } elseif ($browserCheck && $decision->reason !== 'search_engine' && self::isSameOrigin($server)) {
                $event = $this->behavior?->browserReport($ip, $userAgent, is_string($post['page'] ?? null) ? $post['page'] : '/', $post, $now);
                $events = $event === null ? [] : [$event];
            } else {
                $events = [];
            }
            if ($this->weigh($ip, $userAgent, $events, $decision, $now) || ($decision->action === Action::Track && ! $isReport && $decision->reason !== 'ai_allowed_url')) {
                $this->activity?->add('suspected', $now);
            }

            if (! $isReport) {
                $this->activity?->visit(Outcome::of($decision), $now);
            }

            return $isReport ? new Response(204, ResponseHeaders::noStore()) : null;
        }
        if ($decision->action === Action::Block) {
            if ($decision->reason === 'ai_user_agent') {
                $this->behavior?->refused(EventType::AiAgent, $ip, $userAgent, self::path($server), $now);
            } elseif ($decision->reason === 'listed_confirmed') {
                // Not for a verdict of the App (escalation_…): it counted that one when it answered.
                $this->behavior?->refused(EventType::ListBlock, $ip, $userAgent, self::path($server), $now);
            } elseif ($decision->reason === self::FAILED_CAPTCHAS) {
                $this->reportFailedCaptchas($ip, $server, $now, $this->captchas?->blockedUntil($ip, $now, $this->claimed($server)) ?? $now);
            }
            if ($decision->reason !== 'search_engine_blocked') {
                $this->activity?->add('blocked', $now);
            }
            if (! self::isReport($server, $post)) {
                $this->activity?->visit(Outcome::of($decision), $now);
            }

            // Decided before any answer is looked at: a blocked IP can never earn an allow cookie.
            return $this->refuse($server, $decision->reason, $now);
        }
        // The answer comes from our own page. Another site must not be able to answer wrongly for its visitors.
        $isPost = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')) === 'POST' && ($server['HTTP_SEC_FETCH_SITE'] ?? '') !== 'cross-site';
        if ($isPost && is_string($post[AppChallengeRenderer::FIELD_ID] ?? null) && $this->app !== null) {
            return $this->verifyApp($ip, $post[AppChallengeRenderer::FIELD_ID], AppChallengeRenderer::answerFrom($post, $this->config->values['site_secret']), $decision, $server, $nowMs, $now);
        }
        $sound = $isPost && ($post[L0Renderer::FIELD_SOUND] ?? null) === '1';
        if ($isPost && is_string($post[L0Renderer::FIELD_TOKEN] ?? null)) {
            $answer = $post[L0Renderer::FIELD_ANSWER] ?? '';

            return $this->verifyL0($ip, $post[L0Renderer::FIELD_TOKEN], is_string($answer) ? $answer : '', $sound, $server, $nowMs, $now);
        }
        if ($sound) {
            return $this->challenge($ip, $server, $nowMs, null, true);
        }

        $this->activity?->add('challenged', $now);
        if (! self::isReport($server, $post)) {
            $this->activity?->visit(Outcome::of($decision), $now);
        }

        return $this->challengeFor($decision, $ip, $server, $nowMs);
    }

    /**
     * Act on new signals: ask the App about the address (plans with escalation), and challenge it
     * from the next request on when its signals add up.
     *
     * @param  list<Event>  $events
     * @return bool Whether any of them is suspicious.
     */
    private function weigh(string $ip, string $userAgent, array $events, Decision $decision, int $now): bool
    {
        $events = array_values(array_filter($events, static fn (Event $e): bool => $e->type->isSuspicious()));
        if ($events === []) {
            return false;
        }
        if ($decision->monitor) {
            $this->escalation?->queue($ip, $userAgent, $events, $now);
        }
        if (($this->config->values['behavior_check'] ?? true) && $this->behavior?->isLikelyBot($ip, $events, $now, $decision->reason === 'listed_mid')) {
            $this->suspects?->mark($ip, $now);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $post
     */
    private static function isReport(array $server, array $post): bool
    {
        return ($server['REQUEST_METHOD'] ?? '') === 'POST' && ($post[self::REPORT_FIELD] ?? null) === '1'
            && preg_match('~[?&]'.self::REPORT_FIELD.'=1(?:&|$)~', self::path($server)) === 1;
    }

    /**
     * Another site must not be able to report its own visitors here and get them challenged.
     *
     * @param  array<string, mixed>  $server
     */
    private static function isSameOrigin(array $server): bool
    {
        if (isset($server['HTTP_SEC_FETCH_SITE'])) {
            return $server['HTTP_SEC_FETCH_SITE'] === 'same-origin';
        }
        $origin = is_string($server['HTTP_ORIGIN'] ?? null) ? preg_replace('~^https?://~', '', $server['HTTP_ORIGIN']) : null;

        return $origin !== null && $origin === ($server['HTTP_HOST'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $cookies
     * @param  array<string, mixed>  $post
     */
    private function decide(array $server, array $cookies, string $ip, int $now, array $post = []): Decision
    {
        $secret = $this->config->values['site_secret'];
        $plan = Plan::tryFrom($this->config->values['plan']) ?? Plan::NoAccount;
        $verdict = $plan->hasEscalation() ? $this->escalation?->verdict($ip, $now) : null;
        $blockedCountries = $this->config->values['blocked_countries'] ?? [];
        $context = new Context(
            ip: $ip,
            userAgent: self::userAgent($server),
            hasValidAllowToken: (new AllowToken($secret))->isValid(is_string($cookies[AllowToken::COOKIE] ?? null) ? $cookies[AllowToken::COOKIE] : null, $ip, $now),
            pendingLocalChallenge: ($verdict['action'] ?? null) === 'local_challenge',
            blockConfirmed: $this->config->values['block_confirmed'],
            requestUri: self::path($server),
            aiDisallowedPaths: $this->config->values['ai_disallowed_paths'] ?? PathRules::WHOLE_SITE,
            aiAllowedPaths: $this->config->values['ai_allowed_paths'] ?? [],
            blockSearchEngines: $this->config->values['block_search_engines'] ?? false,
            signatureAgent: is_string($server['HTTP_SIGNATURE_AGENT'] ?? null) ? $server['HTTP_SIGNATURE_AGENT'] : '',
            requestMethod: is_string($server['REQUEST_METHOD'] ?? null) ? $server['REQUEST_METHOD'] : 'GET',
            aliases: self::aliases($server, $post),
            suspiciousBehavior: ($this->config->values['behavior_check'] ?? true) && ($this->suspects?->has($ip, $now) ?? false),
            country: $blockedCountries === [] ? null : $this->country($server),
            blockedCountries: $blockedCountries,
        );
        $list = $this->list($ip);
        $this->behavior?->tune($list?->policy->detection() ?? new Detection);
        $decision = (new DecisionEngine($plan))->decide($context, $list);

        // Guardian/Sentinel: the App's escalation verdict applies to IPs the local list does not
        // know about; search-engine and allow-cookie decisions still win.
        if (in_array($decision->reason, ['not_listed', 'behavior'], true) && in_array($verdict['action'] ?? null, ['challenge', 'block'], true)) {
            $decision = $verdict['action'] === 'block'
                ? new Decision(Action::Block, 'escalation_'.$verdict['level'])
                : new Decision(Action::Challenge, 'escalation_'.$verdict['level'], null, null, ChallengeSource::App, 'medium');
        }
        if (in_array($decision->reason, self::SETTLED, true) || $this->captchas === null) {
            return $decision;
        }

        return $decision->action !== Action::Block && $this->countsCaptchas($ip) && $this->captchas->blockedUntil($ip, $now, $this->claimed($server)) !== null
            ? new Decision(Action::Block, self::FAILED_CAPTCHAS)
            : $decision;
    }

    /**
     * The country of this visitor: from a CDN, or else from the country file, which comes with paid plans.
     *
     * @param  array<string, mixed>  $server
     */
    public function country(array $server): ?string
    {
        $header = $this->config->values['country_header'] ?? '';
        if ($header === '' && ($this->config->values['ip_header'] ?? '') === 'cf-connecting-ip') {
            $header = 'cf-ipcountry'; // The owner says that Cloudflare is in front, also when another proxy is between.
        }

        return VisitorCountry::find(
            $this->address($server),
            $server['HTTP_CF_IPCOUNTRY'] ?? null,
            $header === '' ? null : $server['HTTP_'.strtoupper(str_replace('-', '_', $header))] ?? null,
            CountryFile::open(Config::countryPath()),
        );
    }

    /**
     * Whether wrong captchas may close the site to this address. Not to one of the server's own network:
     * that is a proxy which does not say who called it, and every visitor would share it.
     */
    private function countsCaptchas(string $ip): bool
    {
        return ($this->config->values['block_failed_captchas'] ?? true)
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Count a wrong answer. One that came too late, or was sent twice, says nothing about the visitor.
     *
     * @param  array<string, mixed>  $server
     * @return Response|null The refusal, when it was one too many.
     */
    private function wrongAnswer(string $reason, string $ip, array $server, int $now): ?Response
    {
        if (! in_array($reason, ['wrong_answer', 'too_fast'], true) || ! $this->countsCaptchas($ip)) {
            return null;
        }
        $until = $this->captchas?->failed($ip, $now, $this->claimed($server));
        if ($until === null) {
            return null;
        }
        $this->reportFailedCaptchas($ip, $server, $now, $until);
        $this->activity?->add('blocked', $now);

        return $this->refuse($server, self::FAILED_CAPTCHAS, $now);
    }

    /** @param  array<string, mixed>  $server */
    private function reportFailedCaptchas(string $ip, array $server, int $now, int $until): void
    {
        $this->behavior?->refused(EventType::ListBlock, $ip, self::userAgent($server), self::path($server), $now, ['failed_captchas' => FailedCaptchas::LIMIT, 'until' => $until]);
    }

    /**
     * Other URLs for what WordPress will answer. It takes a REST route or a post from the query string or
     * a form on any path, and /index.php/page is /page. Without these, a closed section could be read
     * through an open URL.
     *
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $post
     * @return list<string>
     */
    private static function aliases(array $server, array $post): array
    {
        $uri = self::path($server);
        $query = explode('?', $uri, 2)[1] ?? '';
        parse_str($query, $get); // As PHP does: "rest.route" and "rest%5Froute" are rest_route too.
        $path = PathRules::normalizePath($uri);
        $page = (string) preg_replace('~/index\.php(?=/|$)~', '', $path, 1);
        $aliases = $page === $path ? [] : [($page === '' ? '/' : $page).($query === '' ? '' : '?'.$query)];

        foreach ([$get['rest_route'] ?? '', $post['rest_route'] ?? ''] as $route) {
            if ($route === '') {
                continue;
            }
            $route = '/wp-json/'.(is_string($route) ? ltrim($route, '/') : '');
            $aliases[] = $route;
            if (rtrim($page, '/') !== '') {
                $aliases[] = rtrim($page, '/').$route; // WordPress in a subfolder.
            }
        }
        $named = array_intersect_key($get + $post, array_flip(self::CONTENT_VARS));
        if ($named !== []) {
            $aliases[] = '/?'.http_build_query($named);
        }

        return $aliases;
    }

    /** Whether this visitor calls itself an AI agent. A claim, only ever used to refuse. @param  array<string, mixed>  $server */
    public function claimsAi(array $server): bool
    {
        return AiAgents::matches(self::userAgent($server), $this->list($this->address($server)->address)->aiAgents ?? [])
            || AiAgents::signs(is_string($server['HTTP_SIGNATURE_AGENT'] ?? null) ? $server['HTTP_SIGNATURE_AGENT'] : '');
    }

    /**
     * What the URL rules say about AI on a request: true open, false closed, null no rule.
     *
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $post
     */
    public function aiAccess(array $server, array $post = []): ?bool
    {
        return DecisionEngine::aiAccess(new Context(
            ip: '',
            requestUri: self::path($server),
            aiDisallowedPaths: $this->config->values['ai_disallowed_paths'] ?? PathRules::WHOLE_SITE,
            aiAllowedPaths: $this->config->values['ai_allowed_paths'] ?? [],
            requestMethod: is_string($server['REQUEST_METHOD'] ?? null) ? $server['REQUEST_METHOD'] : 'GET',
            aliases: self::aliases($server, $post),
        ));
    }

    /**
     * The answer for a visitor who does not get in, in the language they asked for.
     *
     * @param  array<string, mixed>  $server
     * @param  string  $reason  Reason of the Decision.
     */
    public function refuse(array $server, string $reason, int $now): Response
    {
        if ($this->config->values['blocked_page'] ?? false) {
            $ip = $this->address($server)->address;

            return BlockedPage::response($server, $this->config->values['domain'] ?? '', $ip, BlockedPage::why($reason), $reason === self::FAILED_CAPTCHAS ? $this->captchas?->blockedUntil($ip, $now, $this->claimed($server)) : null);
        }

        return new Response(403, ResponseHeaders::noStore() + ['Content-Type' => 'text/plain; charset=utf-8', self::HEADER => 'block'], VisitorText::get('Access denied.', self::language($server))."\n");
    }

    /**
     * The visitor's language for gate pages, from Accept-Language (WordPress is not loaded yet).
     *
     * @param  array<string, mixed>  $server
     */
    public static function language(array $server): string
    {
        return VisitorText::negotiate($server['HTTP_ACCEPT_LANGUAGE'] ?? null);
    }

    /**
     * A request the gate let through has reached a decoy URL: report it, and on plans with
     * escalation ask for a verdict on the address. The visitor gets a captcha from the next request on.
     *
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $cookies
     * @return bool False when no decoy may be shown or flagged: a verified search engine, or a visitor that
     *              another page sent here (an image or link to a decoy would flag all of its readers).
     */
    public function honeypotHit(array $server, array $cookies, int $now): bool
    {
        if (BrowserSignals::isLedByPage($server)) {
            return false;
        }
        $ip = $this->address($server)->address;
        $decision = $this->decide($server, $cookies, $ip, $now);
        if ($decision->reason === 'search_engine') {
            return false;
        }
        $event = $this->behavior?->honeypotHit($ip, self::userAgent($server), self::path($server), $now);
        if ($this->weigh($ip, self::userAgent($server), $event === null ? [] : [$event], $decision, $now)) {
            $this->activity?->add('suspected', $now);
        }

        return true;
    }

    /**
     * Judged by the script that runs, not by a name that merely appears in the URL: everything
     * this returns true for is open to blocked IPs.
     *
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $post
     * @param  array<string, mixed>  $cookies
     */
    public function isExempt(array $server, array $post = [], array $cookies = []): bool
    {
        $uri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';
        $path = PathRules::normalizePath($uri);

        if (self::isPublicAdminUrl($server)) {
            return self::claimsLogin($cookies);
        }

        return (preg_match(self::OWNER_URLS, $path) === 1 && ! str_contains($path, '.php/') && ! self::isFrontController($server))
            || self::isAppPush($server, $path, $uri, $post);
    }

    /**
     * admin-ajax.php or admin-post.php.
     *
     * @param  array<string, mixed>  $server
     */
    public static function isPublicAdminUrl(array $server): bool
    {
        return preg_match(self::PUBLIC_ADMIN_URLS, PathRules::normalizePath(self::path($server))) === 1;
    }

    /** @param  array<string, mixed>  $cookies */
    public static function claimsLogin(array $cookies): bool
    {
        foreach (array_keys($cookies) as $name) {
            if (str_starts_with((string) $name, self::LOGIN_COOKIE)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The App push route, POST only: page caches never serve POSTs, so the query form cannot
     * unlock a cached page. WordPress reads ?rest_route= only in its front controller (the site
     * root, a subdirectory or index.php), and there a rest_route parameter or form field beats
     * the /wp-json/ path, so neither may name another route. The App sends JSON, never a form.
     *
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $post
     */
    private static function isAppPush(array $server, string $path, string $uri, array $post): bool
    {
        if (strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')) !== 'POST' || $post !== [] || str_contains($uri, '#')) { // Servers differ on what follows a "#".
            return false;
        }
        parse_str(explode('#', explode('?', $uri, 2)[1] ?? '', 2)[0], $params);
        $route = $params['rest_route'] ?? null;
        $pushPath = '/wp-json'.self::PUSH_ROUTE;
        $path = rtrim($path, '/').'/';

        if (str_ends_with($path, $pushPath.'/')) {
            $before = substr($path, 0, -strlen($pushPath.'/'));

            return ($route === null || $route === self::PUSH_ROUTE) && self::isFrontControllerPath($before.'/');
        }

        return $route === self::PUSH_ROUTE && self::isFrontControllerPath($path);
    }

    /** A folder, or index.php in one; any other script in the path would run instead of WordPress's front page. */
    private static function isFrontControllerPath(string $path): bool
    {
        return ! str_contains((string) preg_replace('~/index\.php/$~', '/', $path), '.php/');
    }

    /**
     * True when the server sent this request to WordPress's main index.php: a URL such as
     * /pricing/wp-login.php then shows site content, not the login screen. Unknown counts as
     * false, so an unusual server never locks the owner out.
     *
     * @param  array<string, mixed>  $server
     */
    private static function isFrontController(array $server): bool
    {
        $script = $server['SCRIPT_FILENAME'] ?? null;
        $script = is_string($script) ? str_replace('\\', '/', $script) : '';

        return basename($script) === 'index.php' && preg_match('~/wp-admin(?:/(?:network|user))?/index\.php$~', $script) !== 1;
    }

    private function list(string $ip): ?IpList
    {
        if ($this->store instanceof SqliteListStore) {
            return $this->store->forIp($ip);
        }
        $data = $this->store->load();

        return $data === null ? null : IpList::fromArray($data);
    }

    /**
     * Paid plans: an App-minted challenge at the decision's level (the only visitor-time App
     * call). Anything that goes wrong (no client, App slow or down, unknown renderer) falls
     * back to the local L0, never to a block.
     *
     * @param  array<string, mixed>  $server
     */
    private function challengeFor(Decision $decision, string $ip, array $server, int $nowMs, ?string $error = null): Response
    {
        if ($this->app === null || $decision->challengeSource !== ChallengeSource::App || ! in_array($decision->challengeLevel, ['light', 'medium', 'hard'], true)) {
            return $this->challenge($ip, $server, $nowMs, $error);
        }
        try {
            $minted = $this->app->mintChallenge($ip, $decision->challengeLevel);
        } catch (ApiException) {
            return $this->challenge($ip, $server, $nowMs, $error);
        }
        $html = AppChallengeRenderer::render($minted, $this->selfUrl($server), $this->config->values['site_secret'], $error, self::language($server));
        if ($html === null) {
            // Reported to the App with the next failure report (/client/failures).
            $renderer = is_string($minted['renderer'] ?? null) ? $minted['renderer'] : 'missing';
            $this->app->failures()->record('challenge/render:unsupported_renderer:'.substr($renderer, 0, 64), FailureType::Other, null, 0, null);

            return $this->challenge($ip, $server, $nowMs, $error);
        }

        return new Response(403, ResponseHeaders::noStore() + ['Content-Type' => 'text/html; charset=utf-8', self::HEADER => 'challenge'], $html);
    }

    /**
     * Check an App challenge answer. The App records served/pass/fail itself.
     *
     * @param  array<string, mixed>  $server
     */
    private function verifyApp(string $ip, string $challengeId, string $answer, Decision $decision, array $server, int $nowMs, int $now): Response
    {
        if ($this->app === null) {
            return $this->challenge($ip, $server, $nowMs);
        }
        try {
            $result = $this->app->verifyChallenge($challengeId, $answer, $ip);
        } catch (ApiException $e) {
            // App unreachable: the visitor still gets a way through, via L0.
            return $e->isUnreachable() ? $this->challenge($ip, $server, $nowMs) : $this->challengeFor($decision, $ip, $server, $nowMs, 'Please try again.');
        }
        if (($result['passed'] ?? false) !== true) {
            return $this->wrongAnswer(is_string($result['reason'] ?? null) ? $result['reason'] : '', $ip, $server, $now)
                ?? $this->challengeFor($decision, $ip, $server, $nowMs, 'That was not right. Please try again.');
        }
        $this->captchas?->passed($ip, $this->claimed($server));
        $ttl = max(60, min(86400, (int) ($result['allow_ttl'] ?? AllowToken::DEFAULT_TTL)));

        return new Response(303, ResponseHeaders::noStore() + ['Location' => $this->selfUrl($server), self::HEADER => 'pass'], '', [
            AllowToken::COOKIE => ['value' => (new AllowToken($this->config->values['site_secret']))->issue($ip, $now, $ttl), 'expires' => $now + $ttl],
        ]);
    }

    /**
     * @param  array<string, mixed>  $server
     * @param  bool  $sound  Beeps to count, for a visitor who cannot see the picture.
     */
    private function challenge(string $ip, array $server, int $nowMs, ?string $error = null, bool $sound = false): Response
    {
        $service = new L0ChallengeService($this->config->values['site_secret']);
        $challenge = $sound ? $service->issueSound($ip, $nowMs) : $service->issue($ip, $nowMs);
        if (! $sound || $error !== null) { // Asking for sound is not another challenge.
            $this->behavior?->challenge($error === null ? EventType::ChallengeServed : EventType::ChallengeRetry, $ip, self::userAgent($server), self::path($server), intdiv($nowMs, 1000));
        }
        $html = L0Renderer::render($challenge, $this->selfUrl($server), '', $error, self::language($server));

        return new Response(403, ResponseHeaders::noStore() + ['Content-Type' => 'text/html; charset=utf-8', self::HEADER => 'challenge'], $html);
    }

    /** @param  array<string, mixed>  $server */
    private function verifyL0(string $ip, string $token, string $answer, bool $sound, array $server, int $nowMs, int $now): Response
    {
        $result = (new L0ChallengeService($this->config->values['site_secret']))->verify($token, $answer, $ip, $nowMs);
        $isFirst = $this->behavior?->isFirstAnswer($ip, L0ChallengeService::tokenId($token), $now) ?? true;
        if (! $result->passed || $result->allowToken === null || ! $isFirst) {
            $this->behavior?->challenge(EventType::ChallengeFail, $ip, self::userAgent($server), self::path($server), $now);

            return $this->wrongAnswer($result->reason, $ip, $server, $now) ?? $this->challenge($ip, $server, $nowMs, 'That was not right. Please try again.', $sound);
        }
        $this->captchas?->passed($ip, $this->claimed($server));
        $this->behavior?->challenge(EventType::ChallengePass, $ip, self::userAgent($server), self::path($server), $now);

        return new Response(303, ResponseHeaders::noStore() + ['Location' => $this->selfUrl($server), self::HEADER => 'pass'], '', [
            AllowToken::COOKIE => ['value' => $result->allowToken, 'expires' => $now + AllowToken::DEFAULT_TTL],
        ]);
    }

    /**
     * The visitor's address, by the settings under "Visitor IP source": found out, REMOTE_ADDR ("none"),
     * or in the header of the proxy. With trusted proxies, a header counts only when it comes from one of them.
     *
     * @param  array<string, mixed>  $server
     * @param  list<string>  $trusted
     */
    public static function visitor(array $server, string $header, array $trusted = []): VisitorAddress
    {
        $remote = is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : '';

        return match ($header) {
            '' => VisitorAddress::detect($remote, $server['HTTP_CF_CONNECTING_IP'] ?? null, $server['HTTP_X_FORWARDED_FOR'] ?? null, $server['HTTP_X_REAL_IP'] ?? null, $trusted),
            'none' => VisitorAddress::detect($remote, null, null, null),
            default => VisitorAddress::fromHeader($remote, $server['HTTP_'.strtoupper(str_replace('-', '_', $header))] ?? null, $trusted),
        };
    }

    /** @param  array<string, mixed>  $server */
    private function address(array $server): VisitorAddress
    {
        return self::visitor($server, $this->config->values['ip_header'] ?? '', $this->config->values['trusted_proxies'] ?? []);
    }

    /**
     * Whom an unknown proxy says it speaks for. Wrong captchas are counted for each of these apart.
     *
     * @param  array<string, mixed>  $server
     */
    private function claimed(array $server): ?string
    {
        return $this->address($server)->claimed;
    }

    /** @param  array<string, mixed>  $server */
    private static function userAgent(array $server): string
    {
        return is_string($server['HTTP_USER_AGENT'] ?? null) ? $server['HTTP_USER_AGENT'] : '';
    }

    /** @param  array<string, mixed>  $server */
    private static function path(array $server): string
    {
        return is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';
    }

    /** @param  array<string, mixed>  $server */
    private function selfUrl(array $server): string
    {
        $uri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';

        // Relative URL only: never trust the Host header. Browsers read "\" as "/", so "/\\host"
        // would be protocol-relative; reject backslashes, "//" and control characters outright.
        return preg_match('#^/(?![/\\\\])[^\\\\\x00-\x1f\x7f]*$#', $uri) === 1 ? $uri : '/';
    }

    /** The gate with this site's stored config and state, or null before the plugin has written any. */
    public static function forSite(): ?self
    {
        $config = Config::load();

        return $config === null ? null : new self($config, Storage::ipList(baseline: true), BehaviorRecorder::forPlan($config->values['plan']), new EscalationStore(Storage::state()), self::appClient($config), new Suspects(Storage::state()), Storage::activity(), new FailedCaptchas(Storage::state()));
    }

    /**
     * Entry used by bootstrap.php: load the config and decide, failing open on any error,
     * including a damaged config.php (ParseError) or an unreadable list.
     *
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $cookies
     * @param  array<string, mixed>  $post
     */
    public static function fromGlobals(array $server, array $cookies, array $post, int $nowMs): ?Response
    {
        try {
            return self::forSite()?->handle($server, $cookies, $post, $nowMs);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Signed App client for Scout and up, when the plugin has connected; otherwise null (L0 only). */
    public static function appClient(Config $config): ?ApiClient
    {
        $plan = Plan::tryFrom($config->values['plan']) ?? Plan::NoAccount;
        if (in_array($plan, [Plan::NoAccount, Plan::FreeAccount], true) || ($config->values['credentials'] ?? null) === null || ($config->values['domain'] ?? '') === '') {
            return null;
        }

        return new ApiClient(new ClientConfig(Config::apiBase(), $config->values['domain'], 'wp', $config->values['plugin_version'] ?? '0.0.0'), new CurlTransport, new GateStateStore(Storage::state()));
    }

    /**
     * Whether the visitor came over https, as far as this server is told. A proxy in front of it says so in
     * a header. Anyone can send that header, but gains nothing: it only skips their own redirect.
     *
     * @param  array<string, mixed>  $server
     */
    public static function isHttps(array $server): bool
    {
        $value = static fn (string $name): string => is_scalar($server[$name] ?? null) ? strtolower(trim(explode(',', (string) $server[$name])[0])) : '';

        return ! in_array($value('HTTPS'), ['', 'off', '0'], true)
            || $value('SERVER_PORT') === '443'
            || $value('HTTP_X_FORWARDED_PROTO') === 'https'
            || $value('HTTP_X_FORWARDED_SSL') === 'on'
            || str_contains($value('HTTP_CF_VISITOR'), '"scheme":"https"');
    }

    /**
     * Send an http request on to the same address over https. Only for the host Siteinel_Https has seen
     * working over https. The certificate check of Let's Encrypt and others has to stay on http.
     *
     * @param  array<string, mixed>  $server
     */
    private function toHttps(array $server): ?Response
    {
        $home = $this->config->values['https_host'] ?? '';
        $host = is_string($server['HTTP_HOST'] ?? null) ? (string) preg_replace('~:80$~', '', strtolower($server['HTTP_HOST'])) : '';
        $uri = $this->selfUrl($server);
        if ($home === '' || ! in_array($host, [$home, 'www.'.$home, (string) preg_replace('~^www\.~', '', $home)], true) || self::isHttps($server) || str_starts_with($uri, '/.well-known/acme-challenge/')) {
            return null;
        }
        // 308 makes a form or webhook repeat itself as it was; browsers turn a POST into a GET on 301.
        $status = in_array(strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true) ? 301 : 308;

        return new Response($status, ResponseHeaders::noStore() + ['Location' => 'https://'.$home.$uri]);
    }

    /** Send a gate response and stop. */
    public static function emit(Response $response, bool $secure): never
    {
        if (! headers_sent()) {
            http_response_code($response->status);
            foreach ($response->headers as $name => $value) {
                header($name.': '.$value);
            }
            foreach ($response->cookies as $name => $cookie) {
                setcookie($name, $cookie['value'], ['expires' => $cookie['expires'], 'path' => '/', 'secure' => $secure || self::isHttps($_SERVER), 'httponly' => true, 'samesite' => 'Lax']);
            }
        }
        echo $response->body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a finished page, escaped where it was made.
        exit;
    }
}
