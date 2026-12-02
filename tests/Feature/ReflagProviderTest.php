<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Worksome\FeatureFlags\FeatureFlagUser;
use Worksome\FeatureFlags\Providers\Reflag\ReflagClient;
use Worksome\FeatureFlags\Providers\Reflag\ReflagContext;
use Worksome\FeatureFlags\Providers\Reflag\ReflagProvider;
use Worksome\FeatureFlags\Tests\Enums\TestFeatureFlag;

beforeEach(function () {
    $this->history = [];
    $this->mock = new MockHandler();
    $this->handler = HandlerStack::create($this->mock);
    $this->handler->push(Middleware::history($this->history));
    $this->now = 1000.0;
    $this->logger = new class() extends AbstractLogger {
        /** @var list<string> */
        public array $messages = [];

        public function log($level, Stringable|string $message, array $context = []): void
        {
            $this->messages[] = (string) $message;
        }
    };
});

function reflagFeatures(array $flags): Response
{
    $features = [];

    foreach ($flags as $key => $enabled) {
        $features[$key] = ['isEnabled' => $enabled];
    }

    return new Response(200, [], json_encode(['success' => true, 'features' => $features], JSON_THROW_ON_ERROR));
}

function reflagConnectError(): ConnectException
{
    return new ConnectException('Connection timed out', new Request('GET', '/features/enabled'));
}

function reflagProvider(object $test, array $config = []): ReflagProvider
{
    return new ReflagProvider(
        ['key' => 'sdk-secret-key', 'options' => ['handler' => $test->handler], ...$config],
        $test->logger,
    );
}

function reflagClient(object $test, array $options = []): ReflagClient
{
    return new ReflagClient(
        'https://reflag.test',
        'sdk-secret-key',
        ['handler' => $test->handler, ...$options],
        $test->logger,
        function () use ($test): float {
            return $test->now;
        },
    );
}

/** @return array<string, string> */
function reflagQuery(RequestInterface $request): array
{
    $query = [];

    foreach (explode('&', $request->getUri()->getQuery()) as $pair) {
        [$key, $value] = explode('=', $pair, 2) + [1 => ''];
        $query[rawurldecode($key)] = rawurldecode($value);
    }

    return $query;
}

it('makes one request for many flag checks in the same context', function () {
    $this->mock->append(reflagFeatures(['test' => true, 'amazing-feature' => false]));
    $provider = reflagProvider($this);
    $provider->setUser(new FeatureFlagUser(1, 'user@example.com'));

    expect($provider->flag(TestFeatureFlag::TestFlag))->toBeTrue()
        ->and($provider->flag(TestFeatureFlag::AmazingFeature))->toBeFalse()
        ->and($provider->flag(TestFeatureFlag::TestFlag))->toBeTrue()
        ->and($provider->flag(TestFeatureFlag::TestFlag))->toBeTrue()
        ->and($this->history)->toHaveCount(1);
});

it('makes a new request once the cache ttl has passed', function () {
    $this->mock->append(reflagFeatures(['test-flag' => true]), reflagFeatures(['test-flag' => false]));
    $client = reflagClient($this, ['cache_ttl' => 15]);
    $context = new ReflagContext('1');

    expect($client->getFeature('test-flag', false, $context))->toBeTrue();

    $this->now += 14;
    expect($client->getFeature('test-flag', false, $context))->toBeTrue()
        ->and($this->history)->toHaveCount(1);

    $this->now += 2;
    expect($client->getFeature('test-flag', false, $context))->toBeFalse()
        ->and($this->history)->toHaveCount(2);
});

it('makes a separate request for a different context', function () {
    $this->mock->append(reflagFeatures(['test' => true]), reflagFeatures(['test' => false]));
    $provider = reflagProvider($this);

    $provider->setUser(new FeatureFlagUser(1, 'one@example.com'));
    expect($provider->flag(TestFeatureFlag::TestFlag))->toBeTrue();

    $provider->setUser(new FeatureFlagUser(2, 'two@example.com'));
    expect($provider->flag(TestFeatureFlag::TestFlag))->toBeFalse()
        ->and($this->history)->toHaveCount(2)
        ->and(reflagQuery($this->history[1]['request'])['context.user.id'])->toBe('2');
});

it('returns false without throwing when reflag cannot be reached', function () {
    $this->mock->append(reflagConnectError());
    $provider = reflagProvider($this);

    expect($provider->flag(TestFeatureFlag::TestFlag))->toBeFalse()
        ->and($this->logger->messages)->not->toBeEmpty()
        ->and(implode("\n", $this->logger->messages))->not->toContain('sdk-secret-key');
});

it('serves the last known result when a later request fails', function () {
    $this->mock->append(reflagFeatures(['test-flag' => true]), reflagConnectError());
    $client = reflagClient($this);
    $context = new ReflagContext('1');

    expect($client->getFeature('test-flag', false, $context))->toBeTrue();

    $this->now += 20;
    expect($client->getFeature('test-flag', false, $context))->toBeTrue()
        ->and($this->history)->toHaveCount(2);
});

it('does not call reflag again for a context inside the failure back-off window', function () {
    $this->mock->append(reflagConnectError(), reflagFeatures(['test-flag' => true]));
    $client = reflagClient($this, ['failure_backoff' => 10]);
    $context = new ReflagContext('1');

    expect($client->getFeature('test-flag', false, $context))->toBeFalse();

    $this->now += 9;
    expect($client->getFeature('test-flag', false, $context))->toBeFalse()
        ->and($this->history)->toHaveCount(1);

    $this->now += 2;
    expect($client->getFeature('test-flag', false, $context))->toBeTrue()
        ->and($this->history)->toHaveCount(2);
});

it('starts the failure back-off when a slow request fails', function () {
    $test = $this;
    $this->mock->append(function () use ($test) {
        $test->now += 5;

        return Create::rejectionFor(reflagConnectError());
    }, reflagFeatures(['test-flag' => true]));
    $client = reflagClient($this, ['failure_backoff' => 10]);
    $context = new ReflagContext('1');

    expect($client->getFeature('test-flag', false, $context))->toBeFalse();

    $this->now += 7;
    expect($client->getFeature('test-flag', false, $context))->toBeFalse()
        ->and($this->history)->toHaveCount(1);
});

it('keeps the last known result when a later response has no features map', function (string $body) {
    $this->mock->append(reflagFeatures(['test-flag' => true]), new Response(200, [], $body));
    $client = reflagClient($this);
    $context = new ReflagContext('1');

    expect($client->getFeature('test-flag', false, $context))->toBeTrue();

    $this->now += 20;
    expect($client->getFeature('test-flag', false, $context))->toBeTrue()
        ->and($this->history)->toHaveCount(2);
})->with([
    'missing features' => '{"success":true}',
    'null features' => '{"success":true,"features":null}',
]);

it('returns no features for an invalid response', function (Response $response) {
    $this->mock->append($response);
    $client = reflagClient($this);

    expect($client->getAllFeatures(new ReflagContext('1')))->toBe([])
        ->and($this->logger->messages)->not->toBeEmpty();
})->with([
    'invalid json' => fn () => new Response(200, [], '{not json'),
    'success false' => fn () => new Response(200, [], '{"success":false}'),
    'server error' => fn () => new Response(500, [], 'oops'),
]);

it('sends booleans as true and false strings and drops null values', function () {
    $this->mock->append(reflagFeatures([]));
    $provider = reflagProvider($this);
    $provider->setUser(new FeatureFlagUser(1, 'user@example.com', [
        'isEnterprise' => true,
        'isTrial' => false,
        'plan' => null,
        'company' => ['isActive' => true, 'name' => null],
    ]));

    $provider->flag(TestFeatureFlag::TestFlag);

    expect(reflagQuery($this->history[0]['request']))
        ->toMatchArray([
            'context.other.isEnterprise' => 'true',
            'context.other.isTrial' => 'false',
            'context.company.isActive' => 'true',
        ])
        ->not->toHaveKeys(['context.other.plan', 'context.company.name']);
});

it('merges the static context into other for users and anonymous users', function () {
    $this->mock->append(reflagFeatures([]), reflagFeatures([]));
    $provider = reflagProvider($this, ['context' => ['sandbox' => 'acme-sandbox', 'region' => null, 'tier' => '']]);

    $provider->setUser(new FeatureFlagUser(1, 'user@example.com', ['plan' => 'pro']));
    $provider->flag(TestFeatureFlag::TestFlag);

    $provider->setAnonymousUser();
    $provider->flag(TestFeatureFlag::TestFlag);

    expect(reflagQuery($this->history[0]['request']))
        ->toMatchArray(['context.other.sandbox' => 'acme-sandbox', 'context.other.plan' => 'pro'])
        ->not->toHaveKeys(['context.other.region', 'context.other.tier'])
        ->and(reflagQuery($this->history[1]['request']))
        ->toMatchArray(['context.user.id' => 'anonymous', 'context.other.sandbox' => 'acme-sandbox']);
});

it('returns false without a request when no key is configured', function () {
    $provider = new ReflagProvider(['key' => null, 'options' => ['handler' => $this->handler]], new NullLogger());

    expect($provider->flag(TestFeatureFlag::TestFlag))->toBeFalse()
        ->and($this->history)->toBeEmpty();
});
