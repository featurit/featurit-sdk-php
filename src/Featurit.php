<?php

namespace Featurit\Client;

use Featurit\Client\Endpoints\FeatureFlags;
use Featurit\Client\HttpClient\ClientBuilder;
use Featurit\Client\Modules\Analytics\Services\AnalyticsSender;
use Featurit\Client\Modules\Analytics\Services\FeatureAnalyticsService;
use Featurit\Client\Modules\Segmentation\DefaultFeaturitUserContext;
use Featurit\Client\Modules\Segmentation\DefaultFeaturitUserContextProvider;
use Featurit\Client\Modules\Segmentation\FeaturitUserContext;
use Featurit\Client\Modules\Segmentation\FeaturitUserContextProvider;
use Featurit\Client\Modules\Segmentation\Services\FeatureSegmentationService;
use Featurit\Client\Modules\Tracking\Services\EventTrackingService;
use Featurit\Client\Modules\Tracking\Services\TrackingEventsSender;
use Http\Client\Common\HttpMethodsClientInterface;
use Http\Client\Common\Plugin\BaseUriPlugin;
use Http\Client\Common\Plugin\HeaderDefaultsPlugin;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Message\UriFactory;
use Psr\SimpleCache\CacheInterface;

class Featurit
{
    private string $tenantIdentifier;
    private string $apiKey;
    private ?string $apiUrl;

    private bool $isAnalyticsEnabled;
    private bool $isEventTrackingEnabled;

    private int $cacheTtlMinutes;

    private FeaturitUserContextProvider $featuritUserContextProvider;
    private ClientBuilder $clientBuilder;
    private CacheInterface $cache;
    private CacheInterface $analyticsCache;
    private CacheInterface $backupCache;
    private FeatureSegmentationService $featureSegmentationService;
    private LocalCacheFactory $localCacheFactory;
    private FeatureAnalyticsService $featureAnalyticsService;
    private EventTrackingService $eventTrackingService;

    public function __construct(
        string                      $tenantIdentifier,
        string                      $apiKey,
        int                         $cacheTtlMinutes = FeaturitBuilder::DEFAULT_CACHE_TTL_MINUTES,
        FeaturitUserContextProvider $featuritUserContextProvider = null,
        CacheInterface              $cache = null,
        ClientBuilder               $clientBuilder = null,
        UriFactory                  $uriFactory = null,
        FeaturitUserContext         $featuritUserContext = null,
        bool                        $enableAnalytics = false,
        int                         $sendAnalyticsIntervalMinutes = FeaturitBuilder::DEFAULT_SEND_ANALYTICS_INTERVAL_MINUTES,
        bool                        $enableEventTracking = false,
        ?string                     $apiUrl = null,
    )
    {
        $this->tenantIdentifier = $tenantIdentifier;
        $this->apiKey = $apiKey;
        $this->apiUrl = self::normalizeApiUrl($apiUrl);

        $this->localCacheFactory = new LocalCacheFactory();

        $this->setCache($cache, $cacheTtlMinutes);

        $this->setHttpClientBuilder($clientBuilder, $uriFactory);

        $this->featureSegmentationService = new FeatureSegmentationService();

        $this->setupAnalytics($enableAnalytics, $sendAnalyticsIntervalMinutes);

        $this->setupEventTracking($enableEventTracking);

        $this->setFeaturitUserContextProvider($featuritUserContext, $featuritUserContextProvider);
    }

    /**
     * @throws \Featurit\Client\HttpClient\Exceptions\InvalidApiKeyException
     */
    public function isActive(string $featureName): bool
    {
        return $this->featureFlags()->isActive($featureName);
    }

    /**
     * @throws \Featurit\Client\HttpClient\Exceptions\InvalidApiKeyException
     */
    public function version(string $featureName): string
    {
        return $this->featureFlags()->version($featureName);
    }

    /**
     * @param string $eventName
     * @param array $properties
     * @return void
     */
    public function track(string $eventName, array $properties): void
    {
        if (!$this->isEventTrackingEnabled) {
            return;
        }

        $this->eventTrackingService->track($eventName, $properties);
    }

    /**
     * @param string $propertyName
     * @param mixed $propertyValue
     * @return void
     */
    public function register(string $propertyName, mixed $propertyValue): void
    {
        if (!$this->isEventTrackingEnabled) {
            return;
        }

        $this->eventTrackingService->register($propertyName, $propertyValue);
    }

    /**
     * @return void
     */
    public function trackPerson(): void
    {
        if (!$this->isEventTrackingEnabled) {
            return;
        }

        $this->eventTrackingService->addPerson($this->getUserContext());
    }

    /**
     * @return void
     */
    public function flush(): void
    {
        if (!$this->isEventTrackingEnabled) {
            return;
        }

        $this->eventTrackingService->flush();
    }

    public function featureFlags(): FeatureFlags
    {
        return new Endpoints\FeatureFlags($this);
    }

    public function getUserContext(): FeaturitUserContext
    {
        return $this->featuritUserContextProvider->getUserContext();
    }

    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    public function getCache(): CacheInterface
    {
        return $this->cache;
    }

    public function getAnalyticsCache(): CacheInterface
    {
        return $this->analyticsCache;
    }

    public function getBackupCache(): CacheInterface
    {
        return $this->backupCache;
    }

    public function getCacheTtlMinutes(): int
    {
        return $this->cacheTtlMinutes;
    }

    public function getHttpClient(): HttpMethodsClientInterface
    {
        return $this->clientBuilder->getHttpClient();
    }

    public function getFeatureSegmentationService(): FeatureSegmentationService
    {
        return $this->featureSegmentationService;
    }

    public function getFeatureAnalyticsService(): FeatureAnalyticsService
    {
        return $this->featureAnalyticsService;
    }

    public function isAnalyticsModuleEnabled(): bool
    {
        return $this->isAnalyticsEnabled;
    }

    public function setUserContext(FeaturitUserContext $featuritUserContext): void
    {
        $this->setFeaturitUserContextProvider($featuritUserContext);
    }

    /**
     * @param FeaturitUserContext|null $featuritUserContext
     * @param FeaturitUserContextProvider|null $featuritUserContextProvider
     * @return void
     */
    public function setFeaturitUserContextProvider(
        ?FeaturitUserContext         $featuritUserContext = null,
        ?FeaturitUserContextProvider $featuritUserContextProvider = null
    ): void
    {
        if (!is_null($featuritUserContext)) {
            $this->featuritUserContextProvider = new DefaultFeaturitUserContextProvider($featuritUserContext);
            return;
        }

        if (is_null($featuritUserContextProvider)) {
            $featuritUserContextProvider = new DefaultFeaturitUserContextProvider(
                new DefaultFeaturitUserContext(null, null, null)
            );
        }

        $this->featuritUserContextProvider = $featuritUserContextProvider;
    }

    /**
     * @param CacheInterface|null $cache
     * @param int $cacheTtlMinutes
     * @return void
     */
    private function setCache(?CacheInterface $cache, int $cacheTtlMinutes): void
    {
        $this->cacheTtlMinutes = $cacheTtlMinutes;

        $analyticsCache = $cache;
        $backupCache = $cache;

        if (is_null($cache)) {
            $cache = $this->localCacheFactory->setLocalCache($cacheTtlMinutes, 'cache', true);
            $analyticsCache = $this->localCacheFactory->setLocalCache(0, 'analytics', false);
            $backupCache = $this->localCacheFactory->setLocalCache(0, 'backup', false);
        }

        $this->cache = $cache;
        $this->analyticsCache = $analyticsCache;
        $this->backupCache = $backupCache;
    }

    /**
     * @param ClientBuilder|null $clientBuilder
     * @param UriFactory|null $uriFactory
     * @return void
     */
    private function setHttpClientBuilder(?ClientBuilder $clientBuilder, ?UriFactory $uriFactory): void
    {
        $this->clientBuilder = $clientBuilder ?: new ClientBuilder();
        $uriFactory = $uriFactory ?: Psr17FactoryDiscovery::findUriFactory();

        $this->clientBuilder->addPlugin(
            new BaseUriPlugin(
                $uriFactory->createUri("{$this->getApiBaseUrl()}/{$this->apiKey}")
            )
        );

        $this->clientBuilder->addPlugin(
            new HeaderDefaultsPlugin(
                [
                    'User-Agent' => 'FeaturIT',
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ]
            )
        );
    }

    /**
     * Base URL of the API, without the API key.
     * Uses the configured API URL (e.g. a relay proxy) when there is one,
     * otherwise the FeaturIT tenant URL.
     */
    private function getApiBaseUrl(): string
    {
        return $this->apiUrl ?? "https://{$this->tenantIdentifier}.featurit.com/api/v1";
    }

    /**
     * Trims whitespace and trailing slashes. An empty value means "not configured".
     *
     * @throws \InvalidArgumentException when the value is not an absolute http(s) URL with a host,
     * so a misconfigured URL fails when the client is built instead of looking like an outage.
     */
    public static function normalizeApiUrl(?string $apiUrl): ?string
    {
        if (is_null($apiUrl)) {
            return null;
        }

        $apiUrl = rtrim(trim($apiUrl), '/');

        if ($apiUrl === '') {
            return null;
        }

        $parts = parse_url($apiUrl);
        $isValid = $parts !== false
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && ($parts['host'] ?? '') !== '';

        if (!$isValid) {
            throw new \InvalidArgumentException(
                'The API URL must be an absolute http or https URL, e.g. "https://relay.example.com/api/v1".'
            );
        }

        return $apiUrl;
    }

    /**
     * @param bool $enableAnalytics
     * @param int $sendAnalyticsIntervalMinutes
     * @return void
     */
    private function setupAnalytics(bool $enableAnalytics, int $sendAnalyticsIntervalMinutes): void
    {
        $this->isAnalyticsEnabled = $enableAnalytics;

        $this->featureAnalyticsService = new FeatureAnalyticsService(
            $this->getAnalyticsCache(),
            new AnalyticsSender($this->getHttpClient()),
            $sendAnalyticsIntervalMinutes,
            $this->apiKey
        );
    }

    /**
     * @param bool $enableEventTracking
     * @return void
     */
    private function setupEventTracking(bool $enableEventTracking): void
    {
        $this->isEventTrackingEnabled = $enableEventTracking;

        $this->eventTrackingService = new EventTrackingService(
            new TrackingEventsSender($this->getHttpClient()),
            $this->isEventTrackingEnabled
        );

        $this->eventTrackingService->register("token", $this->getApiKey());
    }
}