<?php

declare(strict_types=1);

namespace Worksome\FeatureFlags\Providers\Reflag;

use Illuminate\Support\Arr;

readonly class ReflagContext
{
    /** @param array<string, mixed> $context */
    public function __construct(public string $id, public string|null $email = null, public array $context = [])
    {
    }

    /** @param array<string, mixed> $context */
    public static function anonymous(array $context = []): self
    {
        return new self('anonymous', context: $context);
    }

    public function transform(): array
    {
        $userContext = isset($this->context['user']) && is_array($this->context['user'])
            ? $this->context['user']
            : [];

        $companyContext = isset($this->context['company']) && is_array($this->context['company'])
            ? $this->context['company']
            : [];

        $dotted = Arr::dot([
            'context' => [
                'user' => [
                    ... $userContext,
                    'id' => $this->id,
                    'email' => $this->email,
                ],
                'company' => [
                    ... $companyContext,
                ],
                'other' => [
                    ... Arr::except($this->context, ['user', 'company']),
                ],
            ],
        ]);

        // Reflag compares strings, while the query string would encode booleans as 1/0.
        return array_filter(
            array_map(fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value, $dotted),
            fn (mixed $value): bool => $value !== null,
        );
    }
}
