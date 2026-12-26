<?php

declare(strict_types=1);

namespace Signin;

use Pterodactyl\Services\Extensions\ExtensionSettingsDefinition;

/**
 * What the sign-in page is told, together with the page itself, so that the buttons are there at once. Everybody may read it.
 * The owner's settings have a page of their own, so the panel's form of settings stays empty.
 */
final class Shown extends ExtensionSettingsDefinition
{
    /** @return array<string, mixed> */
    public function frontendConfig(bool $publicOnly = false): array
    {
        return [
            'above' => Settings::above(),
            'passkeys' => Settings::passkeys(),
            'providers' => Provider::query()->where('enabled', true)->orderByDesc('main')->orderByRaw("kind = 'zrzur' desc")->orderBy('position')->orderBy('id')->get()
                ->map(fn (Provider $provider): array => ['slug' => $provider->slug, 'label' => $provider->label, 'kind' => $provider->kind, 'main' => $provider->main, 'mark' => $provider->markAddress()])->all(),
        ];
    }

    /** @return array<string, 'boolean'|'array'> */
    public function frontendConfigTypes(): array
    {
        return ['above' => 'boolean', 'passkeys' => 'boolean', 'providers' => 'array'];
    }

    /** @return list<string> */
    public function publicConfigKeys(): array
    {
        return ['above', 'passkeys', 'providers'];
    }
}
