<?php

namespace Featurit\Client\Tests;

use Featurit\Client\Endpoints\FeatureFlags;
use Featurit\Client\Featurit;
use Featurit\Client\FeaturitBuilder;
use Featurit\Client\HttpClient\ClientBuilder;
use Featurit\Client\HttpClient\Exceptions\InvalidApiKeyException;
use Http\Mock\Client;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

/**
 * loadDefinitions() returns the flag definitions exactly as the API sends them, without
 * hydrating or evaluating them, so callers such as a relay proxy can reuse them.
 */
class FeatureFlagsLoadDefinitionsTest extends TestCase
{
    const TENANT_IDENTIFIER = "tenant-name";
    const API_KEY = "e39e2919-13ca-4a14-1739-ecdf32d51dba";

    const CACHE_KEY = "feature_flags_" . self::API_KEY;
    const BACKUP_CACHE_KEY = "backup_feature_flags_" . self::API_KEY;

    const DEFINITIONS = [
        "Feat" => [
            "name" => "Feat",
            "active" => true,
            "distribution_attribute" => "userId",
            "segments" => [
                [
                    "rollout_attribute" => "userId",
                    "rollout_percentage" => 100,
                    "string_rules" => [
                        ["attribute" => "userId", "operator" => "EQUALS", "value" => "1"],
                    ],
                    "number_rules" => [],
                ],
            ],
            "versions" => [
                ["name" => "v1", "distribution_percentage" => 100],
            ],
        ],
    ];

    private Client $httpClient;
    private CacheInterface $cache;

    protected function setUp(): void
    {
        $this->httpClient = new Client();
        $this->cache = new Psr16Cache(new ArrayAdapter());
    }

    public function test_returns_the_raw_api_payload_and_stores_it_in_the_cache_and_the_backup(): void
    {
        $this->httpClient->addResponse($this->apiResponse(200, ["data" => self::DEFINITIONS]));

        $definitions = $this->loadDefinitions();

        $this->assertSame(self::DEFINITIONS, $definitions);
        $this->assertIsArray($definitions["Feat"]);
        $this->assertSame(self::DEFINITIONS, $this->cache->get(self::CACHE_KEY));
        $this->assertSame(self::DEFINITIONS, $this->cache->get(self::BACKUP_CACHE_KEY));
    }

    public function test_returns_the_cached_payload_without_calling_the_api(): void
    {
        $this->cache->set(self::CACHE_KEY, self::DEFINITIONS);

        $definitions = $this->loadDefinitions();

        $this->assertSame(self::DEFINITIONS, $definitions);
        $this->assertCount(0, $this->httpClient->getRequests());
    }

    public function test_returns_the_raw_backup_when_the_api_fails(): void
    {
        $this->cache->set(self::BACKUP_CACHE_KEY, self::DEFINITIONS);
        $this->httpClient->addResponse($this->apiResponse(500, []));

        $definitions = $this->loadDefinitions();

        $this->assertSame(self::DEFINITIONS, $definitions);
        $this->assertCount(1, $this->httpClient->getRequests());
    }

    public function test_returns_an_empty_array_when_the_api_fails_and_there_is_no_backup(): void
    {
        $this->httpClient->addResponse($this->apiResponse(500, []));

        $this->assertSame([], $this->loadDefinitions());
    }

    public function test_throws_invalid_api_key_exception_when_the_api_returns_404(): void
    {
        $this->httpClient->addResponse($this->apiResponse(404, []));

        $this->expectException(InvalidApiKeyException::class);

        $this->loadDefinitions();
    }

    private function loadDefinitions(): array
    {
        $featureFlags = new class($this->featurit()) extends FeatureFlags {
            public function definitions(): array
            {
                return $this->loadDefinitions();
            }
        };

        return $featureFlags->definitions();
    }

    private function featurit(): Featurit
    {
        return (new FeaturitBuilder())
            ->setTenantIdentifier(self::TENANT_IDENTIFIER)
            ->setApiKey(self::API_KEY)
            ->setCache($this->cache)
            ->setCacheTtlMinutes(5)
            ->setHttpClientBuilder(new ClientBuilder($this->httpClient))
            ->build();
    }

    private function apiResponse(int $status, array $body): Response
    {
        return new Response((new StreamFactory())->createStream(json_encode($body)), $status);
    }
}
