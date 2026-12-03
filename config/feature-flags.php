<?php

declare(strict_types=1);

use Worksome\FeatureFlags\ModelFeatureFlagConvertor;
use Worksome\FeatureFlags\Providers\OpenFeature\Resolvers\FlagdOpenFeatureResolver;

// config for Worksome/FeatureFlags
return [
    'default' => env('FEATURE_FLAGS_PROVIDER', 'launchdarkly'),

    /**
     * Convertor implementing FeatureFlagUserConvertor contract
     */
    'convertor' => ModelFeatureFlagConvertor::class,

    /**
     * Overrides implementing FeatureFlagOverrider contract
     */
    'overrider' => 'config',

    'providers' => [
        'reflag' => [
            'key' => env('REFLAG_SECRET_KEY'),
            'host' => env('REFLAG_HOST', 'https://front-eu.reflag.com'),
            'options' => [
                // Seconds. Defaults: connect_timeout 1.0, timeout 2.0, cache_ttl 15, failure_backoff 10.
                // 'connect_timeout' => 1.0,
                // 'timeout' => 2.0,
                // 'cache_ttl' => 15,
                // 'failure_backoff' => 10,
            ],
            /**
             * Static attributes added to the "other" context of every evaluation, e.g. ['sandbox' => 'acme'].
             */
            'context' => [],
        ],
        'launchdarkly' => [
            'key' => env('LAUNCHDARKLY_SDK_KEY'),
            'options' => [
                /**
                 * https://docs.launchdarkly.com/sdk/features/offline-mode
                 */
                'offline' => env('LAUNCHDARKLY_OFFLINE', false),
            ],
            /**
             * @link https://docs.launchdarkly.com/home/account-security/api-access-tokens
             */
            'access-token' => env('FEATURE_FLAGS_API_ACCESS_TOKEN', null),
        ],
        'open_feature' => [
            /**
             * The resolver used to create the OpenFeature provider, from the `resolvers` below.
             */
            'default' => env('OPEN_FEATURE_RESOLVER', 'flagd'),

            /**
             * Resolvers implementing the OpenFeatureResolver contract.
             * Any options other than `resolver` are passed to the resolver.
             */
            'resolvers' => [
                'flagd' => [
                    'resolver' => FlagdOpenFeatureResolver::class,
                    'host' => env('FLAGD_HOST', 'localhost'),
                    'port' => env('FLAGD_PORT', 8013),
                    'secure' => env('FLAGD_SECURE', false),
                    'timeout' => env('FLAGD_TIMEOUT', 1.0),
                ],
            ],

            /**
             * Number of seconds to cache evaluated flags for.
             */
            'cache_ttl' => 10,

            /**
             * Number of seconds to stop evaluating flags for after the provider becomes unavailable.
             */
            'retry_after' => 30,
        ],
    ],

    /**
     * List of available overriders.
     * Key is to be used to specify which overrider should be active.
     */
    'overriders' => [
        'config' => [
            /**
             * Overrides all feature flags directly without hitting the provider.
             * This is particularly useful for running things in the CI,
             * e.g. Cypress tests.
             *
             * Be careful in setting a default value as said value will be applied to all flags.
             * Use `null` value if needing the key to be present but act as if it was not
             */
            'override-all' => null,

            /**
             * Override flags. If a feature flag is set inside an override,
             * it will be used instead of the flag set in the provider.
             *
             * Usage: ['feature-flag-key' => true]
             *
             * Be careful in setting a default value as it will be applied.
             * Use `null` value if needing the key to be present but act as if it was not
             */
            'overrides' => [
                // ...
            ],
        ],
        'in-memory' => [
            // ...
        ],
    ],

];
