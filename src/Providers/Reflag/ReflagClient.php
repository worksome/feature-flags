<?php

declare(strict_types=1);

namespace Worksome\FeatureFlags\Providers\Reflag;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use Illuminate\Support\Arr;
use JsonException;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Worksome\FeatureFlags\Exceptions\Reflag\ReflagInvalidResponseException;

class ReflagClient
{
    public const string DEFAULT_BASE_URI = 'https://front-eu.reflag.com';

    public const float DEFAULT_CONNECT_TIMEOUT = 1.0;

    public const float DEFAULT_TIMEOUT = 2.0;

    public const float DEFAULT_CACHE_TTL = 15.0;

    public const float DEFAULT_FAILURE_BACKOFF = 10.0;

    private const int MAX_CACHED_CONTEXTS = 1000;

    private Client $client;

    /** @var Closure(): float */
    private Closure $clock;

    private float $cacheTtl;

    private float $failureBackoff;

    /** @var array<string, array{features: array<string, bool>, expiresAt: float}> */
    private array $cache = [];

    /** @var array<string, float> */
    private array $retryAfter = [];

    /** @param (Closure(): float)|null $clock */
    public function __construct(
        private readonly string $baseUri,
        #[SensitiveParameter]
        private readonly string $sdkKey,
        private readonly array $options,
        private readonly LoggerInterface $logger,
        Closure|null $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->cacheTtl = self::floatOption($this->options, 'cache_ttl', self::DEFAULT_CACHE_TTL);
        $this->failureBackoff = self::floatOption($this->options, 'failure_backoff', self::DEFAULT_FAILURE_BACKOFF);

        $defaults = [
            'headers' => self::defaultHeaders($this->sdkKey, $this->options),
            'timeout' => self::floatOption($this->options, 'timeout', self::DEFAULT_TIMEOUT),
            'connect_timeout' => self::floatOption($this->options, 'connect_timeout', self::DEFAULT_CONNECT_TIMEOUT),
            'handler' => Arr::get($this->options, 'handler') ?? HandlerStack::create(),
            'debug' => Arr::get($this->options, 'debug', false),
            'base_uri' => $this->baseUri,
        ];

        $this->client = new Client($defaults);
    }

    public function getFeature(string $value, bool $defaultValue, ReflagContext|null $context = null): bool
    {
        $features = $this->getAllFeatures($context);

        if (! isset($features[$value])) {
            $this->logger->warning("ReflagClient::getFeature: Feature flag does not exist for key: {$value}");

            return $defaultValue;
        }

        return $features[$value];
    }

    /** @return array<string, bool> */
    public function getAllFeatures(ReflagContext|null $context = null): array
    {
        $transformedContext = $context?->transform() ?? [];
        $key = hash('xxh128', serialize($transformedContext));
        $now = ($this->clock)();

        if (isset($this->cache[$key]) && $this->cache[$key]['expiresAt'] > $now) {
            return $this->cache[$key]['features'];
        }

        if (($this->retryAfter[$key] ?? 0.0) > $now) {
            return $this->cache[$key]['features'] ?? [];
        }

        try {
            $features = $this->fetchFeatures($transformedContext);
        } catch (GuzzleException|JsonException|ReflagInvalidResponseException $e) {
            $this->logger->warning('ReflagClient::getAllFeatures: ' . self::describeFailure($e));

            if (count($this->retryAfter) >= self::MAX_CACHED_CONTEXTS) {
                array_shift($this->retryAfter);
            }

            $this->retryAfter[$key] = ($this->clock)() + $this->failureBackoff;

            return $this->cache[$key]['features'] ?? [];
        }

        unset($this->cache[$key], $this->retryAfter[$key]);

        if (count($this->cache) >= self::MAX_CACHED_CONTEXTS) {
            array_shift($this->cache);
        }

        $this->cache[$key] = ['features' => $features, 'expiresAt' => $now + $this->cacheTtl];

        return $features;
    }

    /**
     * @throws GuzzleException
     * @throws JsonException
     * @throws ReflagInvalidResponseException
     *
     * @return array<string, bool>
     */
    private function fetchFeatures(array $query): array
    {
        $response = $this->client->get('/features/enabled', [
            'query' => $query,
        ]);

        $body = json_decode($response->getBody()->getContents(), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($body) || ($body['success'] ?? false) !== true || ! is_array($body['features'] ?? null)) {
            throw new ReflagInvalidResponseException();
        }

        /** @var array<string, mixed> $features */
        $features = $body['features'];

        return array_map(
            fn (mixed $value): bool => is_array($value) && ($value['isEnabled'] ?? false) === true,
            $features,
        );
    }

    /** Keeps the request URL (it carries the user context) out of the log. */
    private static function describeFailure(GuzzleException|JsonException|ReflagInvalidResponseException $e): string
    {
        return match (true) {
            $e instanceof BadResponseException => sprintf(
                '%s (code %d)',
                $e::class,
                $e->getResponse()->getStatusCode()
            ),
            $e instanceof ConnectException => sprintf(
                '%s: %s',
                $e::class,
                self::stringOrEmpty($e->getHandlerContext()['error'] ?? '')
            ),
            $e instanceof JsonException, $e instanceof ReflagInvalidResponseException => sprintf(
                '%s: %s',
                $e::class,
                $e->getMessage()
            ),
            default => $e::class,
        };
    }

    private static function stringOrEmpty(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function floatOption(array $options, string $key, float $default): float
    {
        $value = Arr::get($options, $key);

        return is_numeric($value) ? (float) $value : $default;
    }

    private static function defaultHeaders(string $sdkKey, array $options): array
    {
        return [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'Authorization' => "Bearer {$sdkKey}",
        ];
    }
}
