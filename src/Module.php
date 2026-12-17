<?php

namespace Flyo\Yii;

use Flyo\Api\ConfigApi;
use Flyo\Api\VersionApi;
use Flyo\Configuration;
use Flyo\Model\ConfigResponse;
use Flyo\Model\Page;
use Flyo\Model\VersionResponse;
use Flyo\Yii\Cache\VersionCacheDependency;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Yii;
use yii\base\BootstrapInterface;
use yii\base\Event;
use yii\base\InvalidConfigException;
use yii\base\Module as BaseModule;
use yii\web\Application;
use yii\web\Response;
use yii\web\UrlRule;
use yii\web\View;

/**
 * @property ConfigResponse $config
 * @property Page $currentPage
 */
class Module extends BaseModule implements BootstrapInterface
{
    /**
     * @var string The [[Flyo\Yii\Events\PageResolveEvent]] that is triggered when a page is resolved. Only successfull resolutions trigger this event.
     */
    public const EVENT_PAGE_RESOLVE = 'pageResolve';

    /**
     * @var string The UMD build of the nitro js bridge which is registered when live edit is enabled, see [[$liveEditBridgeUrl]].
     */
    public const LIVE_EDIT_BRIDGE_URL = 'https://unpkg.com/@flyo/nitro-js-bridge@1/dist/nitro-js-bridge.umd.cjs';

    public $controllerNamespace = 'Flyo\Yii\Controllers';

    /**
     * @var string If defined, the configuration will use the given host instead of the default one. Ensure the host contains the version information like `localflyo.com/nitro/v1` without trailing slash.
     */
    public $host;

    /**
     * @var string The flyo api token from the flyo.cloud dashboard.
     */
    public $token;


    /**
     * @var boolean If enabled, and the application has configured a cache component, the page will be cached on the server side for [[$cacheDuration]] seconds.
     */
    public $serverPageCache = true;

    /**
     * @var int If enabled, and the application has configured a cache component, the page will be cached on the server side for this many seconds.
     */
    public $serverPageCacheDuration = 3600; // 1h

    /**
     * @var boolean Whether a CDN cache header should be sent for pages or not, if enabled in production the page will be cached for [[$cdnCacheDuration]] seconds in
     * the CDN edge cache. In order to disable CDN Caching for a specific action you can set `Module::getInstance()->cdnCache = false;` there.
     */
    public $cdnCache = true;

    /**
     * @var int Whether a CDN cache header should be sent for pages or not, if enabled in production the page will be cached for this many seconds in
     * the CDN edge cache. Current supported CDNs are Vercel and generic CDN-Cache-Control.
     */
    public $cdnCacheDuration = 1800; // 30min

    /**
     * @var int How many seconds a CDN may keep serving an expired copy while it fetches a fresh one in the background,
     * emitted as the `stale-while-revalidate` directive next to [[$cdnCacheDuration]].
     *
     * Without it every url turns into an origin request the moment its edge entry expires, so a popular url sends a
     * burst of concurrent requests to the origin at that point. With it the edge answers from the stale copy and
     * refreshes itself with a single background request, which keeps the origin load flat and the response fast.
     *
     * Set to `0` to omit the directive.
     */
    public $cdnCacheStaleWhileRevalidateDuration = 900; // 15min

    /**
     * @var boolean Whether a client cache header should be sent for pages or not, if enabled in production the page will be cached for 30mins in
     * the clients browser cache.
     */
    public $clientHttpCache = true;

    /**
     * @var int The duration in seconds for the client cache header, if enabled in production the page will be cached for this many seconds in
     * the clients browser cache.
     */
    public $clientHttpCacheDuration = 1800; // 30min

    /**
     * @var int How many **seconds** the answer of the version api is reused before it is requested again. `0` is the
     * default and requests it on every evaluation of [[\Flyo\Yii\Cache\VersionCacheDependency]].
     *
     * The dependency asks the version api whether a cached entry is still current, and yii evaluates it on **every**
     * read of a cache entry, not only when one is written. With `0` the module therefore opens a connection to flyo on
     * every request which reaches the origin. The answer is a few bytes, but php keeps no connection pool between
     * requests, so it costs a dns lookup, a tcp handshake and a tls handshake before the request itself: roughly three
     * round trips on the critical path of a response which was otherwise served completely from the cache.
     *
     * An interval reuses the last answer for that many seconds. The api can therefore not be asked more than once per
     * interval and the calls per day are capped at `86400 / interval`. As long as the requests arrive further apart
     * than the interval nothing is saved at all, which is the number the left column has to be read against:
     *
     * ```
     * interval | at most ... version calls per day | saves nothing below ... requests per day
     *      30s | 2,880                             | 2,880
     *      60s | 1,440                             | 1,440
     *     120s | 720                               | 720
     *     300s | 288                               | 288
     * ```
     *
     * Share of the calls which is removed, measured against the requests the integration makes to flyo per day:
     *
     * ```
     * requests per day |  30s |  60s | 120s | 300s
     *            1,000 |   0% |   0% |  28% |  71%
     *            5,000 |  42% |  71% |  86% |  94%
     *           10,000 |  71% |  86% |  93% |  97%
     *           50,000 |  94% |  97% |  99% |  99%
     *        1,000,000 | 100% | 100% | 100% | 100%
     * ```
     *
     * What it costs is precision: content published in flyo is picked up by the server side cache up to this many
     * seconds later. **Choose the interval against the cache layer in front of it, not in absolute terms.** With a cdn
     * the edge already holds a copy for [[$cdnCacheDuration]] plus [[$cdnCacheStaleWhileRevalidateDuration]], so a few
     * minutes at the origin disappear in that window:
     *
     * ```
     * interval | worst case a visitor can see, with the default 1800s + 900s cdn settings
     *        0 | 45min 00s
     *      30s | 45min 30s
     *      60s | 46min 00s
     *     120s | 47min 00s
     *     300s | 50min 00s
     * ```
     *
     * Recommended values:
     *
     * - `300` (5min) when a cdn is in front, which is the normal setup. It removes more than 90% of the calls from
     *   roughly 3,000 requests per day upwards and costs 5 of the 45 minutes the edge is stale anyway.
     * - `30` to `60` when [[$cdnCache]] is off and the server page cache is the only layer, so the interval is the
     *   whole staleness a visitor can see.
     * - `0` when an editor has to see a publish immediately without a cdn purge, for example on a staging or review
     *   deployment.
     *
     * The value is stored in the cache which evaluates the dependency, so a shared cache (redis, memcached) means one
     * call per interval for the whole cluster, while a per node cache (file cache, and every serverless instance has
     * its own) means one call per interval per node. A [[\yii\caching\DummyCache]] stores nothing and therefore
     * behaves exactly like `0`.
     */
    public $versionCheckInterval = 0;

    /**
     * @var callable Additinal variation informations for the page, for example if you have a custom query param somewhere else:
     *
     * 'cacheVariation' => function() {
     *    return Yii::$app->request->getQueryParam('slug');
     * },
     *
     */
    public $cacheVariation;

    /**
     * @var array By default we only allow GET requests for all defined url rules, if you want to allow other request methods you can define them here.
     * Adding ['GET', 'POST'] can be useful for example if you want to use a form block inside a page.
     */
    public $urlRuleVerbs = ['GET'];

    /**
     * @var boolean|null Whether the live edit integration (nitro js bridge) should be registered in rendered pages or not.
     * By default live edit is enabled in every environment except production, set to `true` or `false` in order to force the behavior.
     */
    public $liveEdit;

    /**
     * @var string The url to the nitro js bridge which is registered when live edit is enabled, can be changed in order to self host the bridge.
     */
    public $liveEditBridgeUrl = self::LIVE_EDIT_BRIDGE_URL;

    /**
     * Whether live edit should be registered in rendered pages or not, see [[$liveEdit]].
     */
    public function getIsLiveEditEnabled(): bool
    {
        return $this->liveEdit === null ? !YII_ENV_PROD : (bool) $this->liveEdit;
    }

    private $_isCacheDisabled = false;

    /**
     * Turn off every cache layer for the current request: the server side page cache, the cdn edge cache and the
     * cache of the client browser. Once disabled it can not be enabled again during the same request.
     *
     * This is used for content which must never be stored anywhere, for example a draft entity: a draft link is an
     * expiring preview of an entity which is still offline in flyo, therefore a cached copy would still be delivered
     * after the draft has expired or after the content of the draft has changed.
     */
    public function disableCache(): void
    {
        $this->_isCacheDisabled = true;

        // the public properties are the values which are read by the cache filters and by the cdn header event, so
        // whatever is evaluated after this call sees the disabled state as well.
        $this->serverPageCache = false;
        $this->cdnCache = false;
        $this->clientHttpCache = false;
    }

    /**
     * Whether the caching has been turned off during the runtime of the current request, see [[disableCache()]].
     */
    public function getIsCacheDisabled(): bool
    {
        return $this->_isCacheDisabled;
    }

    public function init()
    {
        parent::init();

        if (empty($this->token)) {
            throw new InvalidConfigException("The token param can not be empty for flyo nitro module.");
        }
    }

    /**
     * @var int How many seconds the nitro config is kept in the memory of the PHP process, `0` turns it off.
     *
     * Only a runtime which serves many requests with the same application process keeps it between requests (for
     * example the FrankenPHP worker mode, RoadRunner or Swoole), a classic PHP request starts empty every time. There
     * it saves the config api request every page view would otherwise make in [[bootstrap()]]. A change in the cms
     * (a new page for example) shows up after at most this many seconds.
     */
    public $configMemoryCacheDuration = 0;

    /**
     * @var array<string, array{0: int, 1: ConfigResponse}> The configs kept by [[$configMemoryCacheDuration]], indexed
     * by token and host: expiry timestamp and config.
     */
    private static $memoryConfigs = [];

    private static $httpClient;

    /**
     * The http client of every nitro api call.
     *
     * One client for all calls of a request instead of a new one per api object, so the calls share their connection.
     * Since PHP 8.5 a persistent curl share handle keeps the connections, DNS lookups and TLS sessions alive across
     * the requests of the same PHP thread too (also outside of a worker mode), so a request does not start with a
     * new TLS handshake to the api.
     */
    public static function getHttpClient(): ClientInterface
    {
        if (self::$httpClient === null) {
            $options = [];

            if (function_exists('curl_share_init_persistent')) {
                $options['curl'] = [
                    CURLOPT_SHARE => curl_share_init_persistent([CURL_LOCK_DATA_CONNECT, CURL_LOCK_DATA_DNS, CURL_LOCK_DATA_SSL_SESSION]),
                ];
            }

            self::$httpClient = new Client($options);
        }

        return self::$httpClient;
    }

    private $_config;

    public function setConfig(ConfigResponse $config)
    {
        $this->_config = $config;
    }

    public function getConfig(): ConfigResponse
    {
        return $this->_config;
    }

    private $_currentPage;

    public function setCurrentPage(Page $page)
    {
        $this->_currentPage = $page;
    }

    public function getCurrentPage(): ?Page
    {
        return $this->_currentPage;
    }

    /**
     * The config from the memory of the process ([[$configMemoryCacheDuration]]), the server page cache or the api.
     */
    private function resolveNitroConfig(): ConfigResponse
    {
        $key = $this->token . '|' . $this->host;

        if ($this->configMemoryCacheDuration > 0 && isset(self::$memoryConfigs[$key]) && self::$memoryConfigs[$key][0] > time()) {
            return self::$memoryConfigs[$key][1];
        }

        $config = YII_ENV_PROD && $this->serverPageCache ? Yii::$app->cache->getOrSet(['flyo', 'config'], fn () => $this->getNitroConfig(), $this->serverPageCacheDuration, new VersionCacheDependency()) : $this->getNitroConfig();

        if ($this->configMemoryCacheDuration > 0) {
            self::$memoryConfigs[$key] = [time() + $this->configMemoryCacheDuration, $config];
        }

        return $config;
    }

    /**
     * Requests the nitro config from the api.
     */
    protected function getNitroConfig(): ConfigResponse
    {
        Yii::beginProfile('flyo-config', __METHOD__);
        $config = (new ConfigApi(self::getHttpClient(), Configuration::getDefaultConfiguration()))->config();
        Yii::endProfile('flyo-config', __METHOD__);
        return $config;
    }

    private static $versionApi;

    /**
     * @return VersionResponse
     */
    public static function getVersionApi(): VersionResponse
    {
        if (self::$versionApi === null) {
            Yii::beginProfile('flyo-version', __METHOD__);
            $versionApi = (new VersionApi(self::getHttpClient(), Configuration::getDefaultConfiguration()))->version();
            Yii::endProfile('flyo-version', __METHOD__);

            Yii::debug([
                'version' => $versionApi->getVersion(),
                'last_updated_at' => date("d.m.Y H:i", $versionApi->getUpdatedAt()),
            ], __METHOD__);

            self::$versionApi = $versionApi;
        }

        return self::$versionApi;
    }

    public function bootstrap($app)
    {
        /** @var Application $app */
        $config = new Configuration();
        $config->setApiKey('token', $this->token);

        if ($this->host) {
            $config->setHost($this->host);
        }

        Configuration::setDefaultConfiguration($config);

        // the version is cached for one request, a worker serves many requests with the same process
        self::$versionApi = null;

        // Live edit is a pure frontend concern: whenever a page is rendered by a web application the nitro js bridge
        // and its boot script are registered. This is independent of whether a project uses the Editable widget or not.
        if ($app instanceof Application && $this->getIsLiveEditEnabled()) {
            Event::on(View::class, View::EVENT_BEGIN_PAGE, function (Event $event) {
                if ($event->sender instanceof View) {
                    LiveEdit::register($event->sender, $this->liveEditBridgeUrl);
                }
            });
        }

        $this->setConfig($this->resolveNitroConfig());

        $rules = [];
        foreach ($this->config->getPages() as $page) {
            $rules[] = new UrlRule(['verb' => $this->urlRuleVerbs, 'pattern' => '<path:('.$page.')>', 'route' => "{$this->id}/nitro/index"]);
        }

        // To ensure proper prioritization, it is essential to prepend the rules. Otherwise, entity rules might take precedence over pages.
        $app->urlManager->addRules($rules, false);

        if ($app instanceof Application) {
            $app->response->on(Response::EVENT_BEFORE_SEND, function (Event $event) {
                /** @var Response $sender */
                $sender = $event->sender;
                $this->applyResponseCacheHeaders($sender);
            });
        }
    }

    /**
     * Write the cache headers of the given response, this is the last word about how the response may be cached
     * downstream because it runs right before the response is sent.
     */
    public function applyResponseCacheHeaders(Response $response): void
    {
        // A request which turned off the cache during its runtime (a draft entity for example) must not be stored
        // anywhere, therefore the headers written by the http cache filter are overruled here. This happens in every
        // environment, the response of such a request is never cacheable.
        if ($this->getIsCacheDisabled()) {
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', '0');
            $response->headers->set('Vercel-CDN-Cache-Control', 'no-store');
            $response->headers->set('CDN-Cache-Control', 'no-store');
            // without the validators a client can not revalidate a copy it should not have in the first place.
            $response->headers->remove('Last-Modified');
            $response->headers->remove('Etag');
            return;
        }

        if (!YII_ENV_PROD) {
            return;
        }

        // its possible that during the runtime the cdnCache is disabled for specific actions
        // therefore we need to check it again here
        $cdnCacheControl = $this->getCdnCacheControlHeader();
        $response->headers->set('Vercel-CDN-Cache-Control', $cdnCacheControl);
        $response->headers->set('CDN-Cache-Control', $cdnCacheControl);
    }

    /**
     * The value for the cdn cache headers, see [[$cdnCache]], [[$cdnCacheDuration]] and
     * [[$cdnCacheStaleWhileRevalidateDuration]].
     *
     * When the cdn cache is turned off the edge is told to store nothing, the client cache can still be active.
     */
    public function getCdnCacheControlHeader(): string
    {
        if (!$this->cdnCache) {
            return 'no-store';
        }

        $directives = ["max-age={$this->cdnCacheDuration}"];

        if ($this->cdnCacheStaleWhileRevalidateDuration > 0) {
            $directives[] = "stale-while-revalidate={$this->cdnCacheStaleWhileRevalidateDuration}";
        }

        return implode(', ', $directives);
    }
}
