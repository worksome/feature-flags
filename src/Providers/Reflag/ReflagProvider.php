<?php

declare(strict_types=1);

namespace Worksome\FeatureFlags\Providers\Reflag;

use Illuminate\Support\Arr;
use Psr\Log\LoggerInterface;
use Worksome\FeatureFlags\Contracts\FeatureFlagEnum;
use Worksome\FeatureFlags\Contracts\FeatureFlagsProvider;
use Worksome\FeatureFlags\FeatureFlagUser;

class ReflagProvider implements FeatureFlagsProvider
{
    private ReflagContext|null $context = null;

    private ReflagClient|null $client = null;

    /** @var array<string, mixed> */
    private array $staticContext;

    public function __construct(
        public readonly array $config,
        public readonly LoggerInterface $logger,
    ) {
        /** @var string|null $key */
        $key = Arr::get($config, 'key');
        /** @var string $host */
        $host = Arr::get($config, 'host', ReflagClient::DEFAULT_BASE_URI);
        /** @var array $options */
        $options = Arr::get($config, 'options') ?? [];
        /** @var array<string, mixed> $staticContext */
        $staticContext = Arr::get($config, 'context') ?? [];

        $this->staticContext = array_filter(
            $staticContext,
            fn (mixed $value, string $key): bool => ! in_array($key, ['user', 'company'], true)
                && $value !== null && $value !== '' && $value !== [],
            ARRAY_FILTER_USE_BOTH,
        );

        if ($key) {
            $this->client = new ReflagClient($host, $key, $options, $logger);
        }
    }

    public function setUser(FeatureFlagUser $user): void
    {
        $id = (string) $user->id;

        $this->context = new ReflagContext(
            id: $id,
            email: $user->email,
            context: [...$user->custom, ...$this->staticContext],
        );
    }

    public function setAnonymousUser(): void
    {
        $this->context = ReflagContext::anonymous($this->staticContext);
    }

    public function flag(FeatureFlagEnum $flag): bool
    {
        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType
        assert(is_string($flag->value));

        $client = $this->client;

        if ($client === null) {
            return false;
        }

        if ($this->context === null) {
            $this->setAnonymousUser();
        }

        assert($this->context !== null);

        return $client->getFeature($flag->value, false, context: $this->context);
    }
}
