<?php

namespace Featurit\Client\Tests;

use Featurit\Client\Featurit;
use Featurit\Client\FeaturitBuilder;
use Featurit\Client\HttpClient\ClientBuilder;
use Http\Mock\Client;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;

class ApiUrlTest extends TestCase
{
    const TENANT_IDENTIFIER = "tenant-name";
    const API_KEY = "e39e2919-13ca-4a14-1739-ecdf32d51dba";

    public function test_without_api_url_requests_go_to_featurit_tenant(): void
    {
        $this->assertRequestedUrl(
            null,
            "https://tenant-name.featurit.com/api/v1/" . self::API_KEY . "/feature-flags"
        );
    }

    /**
     * @dataProvider emptyApiUrls
     */
    public function test_empty_api_url_is_ignored(?string $apiUrl): void
    {
        $this->assertRequestedUrl(
            $apiUrl,
            "https://tenant-name.featurit.com/api/v1/" . self::API_KEY . "/feature-flags"
        );
    }

    public static function emptyApiUrls(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'only spaces' => ['   '],
            'only slash' => ['/'],
        ];
    }

    public function test_api_url_replaces_featurit_url(): void
    {
        $this->assertRequestedUrl(
            "https://relay.example.com/api/v1",
            "https://relay.example.com/api/v1/" . self::API_KEY . "/feature-flags"
        );
    }

    public function test_api_url_with_http_and_port(): void
    {
        $this->assertRequestedUrl(
            "http://localhost:8000/api/v1",
            "http://localhost:8000/api/v1/" . self::API_KEY . "/feature-flags"
        );
    }

    public function test_api_url_trailing_slash_and_spaces_are_removed(): void
    {
        $this->assertRequestedUrl(
            "  http://localhost:8000/api/v1/  ",
            "http://localhost:8000/api/v1/" . self::API_KEY . "/feature-flags"
        );
    }

    public function test_api_url_is_used_for_analytics_and_tracking_paths(): void
    {
        [$featurit, $client] = $this->buildFeaturit("http://localhost:8000/api/v1");
        $httpClient = $featurit->getHttpClient();

        foreach (['/analytics', '/track', '/people'] as $path) {
            $httpClient->post($path, [], '{}');

            $this->assertSame(
                "http://localhost:8000/api/v1/" . self::API_KEY . $path,
                (string) $client->getLastRequest()->getUri()
            );
        }
    }

    public function test_api_url_can_be_passed_to_the_constructor(): void
    {
        $client = $this->mockClient();

        $featurit = new Featurit(
            self::TENANT_IDENTIFIER,
            self::API_KEY,
            clientBuilder: new ClientBuilder($client),
            apiUrl: "http://localhost:8000/api/v1",
        );

        $featurit->getHttpClient()->get('/feature-flags');

        $this->assertSame(
            "http://localhost:8000/api/v1/" . self::API_KEY . "/feature-flags",
            (string) $client->getLastRequest()->getUri()
        );
    }

    /**
     * @dataProvider invalidApiUrls
     */
    public function test_invalid_api_url_is_rejected_by_the_builder(string $apiUrl): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new FeaturitBuilder())->setApiUrl($apiUrl);
    }

    /**
     * @dataProvider invalidApiUrls
     */
    public function test_invalid_api_url_is_rejected_by_the_constructor(string $apiUrl): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Featurit(self::TENANT_IDENTIFIER, self::API_KEY, apiUrl: $apiUrl);
    }

    public static function invalidApiUrls(): array
    {
        return [
            'no scheme' => ['relay.example.com/api/v1'],
            'missing host' => ['https:///api/v1'],
        ];
    }

    private function assertRequestedUrl(?string $apiUrl, string $expectedUrl): void
    {
        [$featurit, $client] = $this->buildFeaturit($apiUrl);

        // Direct request through the configured HTTP client, so the SDK cache cannot hide it.
        $featurit->getHttpClient()->get('/feature-flags');

        $this->assertSame($expectedUrl, (string) $client->getLastRequest()->getUri());
    }

    /**
     * @return array{0: Featurit, 1: Client}
     */
    private function buildFeaturit(?string $apiUrl): array
    {
        $client = $this->mockClient();

        $featurit = (new FeaturitBuilder())
            ->setTenantIdentifier(self::TENANT_IDENTIFIER)
            ->setApiKey(self::API_KEY)
            ->setApiUrl($apiUrl)
            ->setHttpClientBuilder(new ClientBuilder($client))
            ->build();

        return [$featurit, $client];
    }

    private function mockClient(): Client
    {
        $client = new Client();
        $client->setDefaultResponse(
            new Response((new StreamFactory())->createStream('{"data": {}}'), 200)
        );

        return $client;
    }
}
