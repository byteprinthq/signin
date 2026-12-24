<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One way in from outside, as the owner set it up.
 *
 * @property int $id
 * @property string $slug
 * @property string $kind
 * @property string $label
 * @property bool $enabled
 * @property bool $main
 * @property int $position
 * @property string $client_id
 * @property string|null $client_secret
 * @property string|null $mark
 * @property array<string, string> $addresses
 * @property array<string, string> $fields
 * @property array<string, mixed> $rules
 * @property array{why: string, names: array<string, string|int>, at: string}|null $last_problem
 */
final class Provider extends Model
{
    public const array KINDS = ['zrzur', 'google', 'github', 'oidc', 'oauth'];

    public const array RULES = ['link_by_email' => false, 'create' => false, 'domains' => [], 'servers' => [], 'again' => true, 'name' => 'provider'];

    protected $table = 'signin_providers';

    protected $guarded = ['id'];

    protected $hidden = ['client_secret'];

    /** Once, before the first look at any provider. */
    protected static function booted(): void
    {
        Settings::lookAround();
    }

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean', 'main' => 'boolean', 'position' => 'integer', 'client_secret' => 'encrypted',
            'addresses' => 'array', 'fields' => 'array', 'rules' => 'array', 'last_problem' => 'array',
        ];
    }

    /** @return HasMany<Link, $this> */
    public function links(): HasMany
    {
        return $this->hasMany(Link::class);
    }

    /** @return HasMany<Gone, $this> */
    public function gone(): HasMany
    {
        return $this->hasMany(Gone::class);
    }

    public function rule(string $name): mixed
    {
        return $this->rules[$name] ?? self::RULES[$name];
    }

    public function address(string $name): string
    {
        $address = rtrim($this->addresses[$name] ?? '', $name === 'issuer' ? '' : '/');

        return $address !== '' ? $address : match ([$this->kind, $name]) {
            ['zrzur', 'app'] => 'https://app.zrzur.com',
            ['zrzur', 'api'] => 'https://api.zrzur.com',
            ['google', 'issuer'] => 'https://accounts.google.com',
            default => '',
        };
    }

    /** The exact address the provider sends people back to. Each provider has its own, so that no answer can be taken for that of another. */
    public static function redirect(string $slug): string
    {
        return rtrim(config()->string('app.url'), '/').'/extensions/signin/back/'.$slug;
    }

    /** The owner's own picture for a provider without a mark of its own. Its address changes with the picture, so browsers may keep it. */
    public function markAddress(): ?string
    {
        return $this->mark === null ? null : '/extensions/signin/mark/'.$this->slug.'?'.substr(hash('sha256', $this->mark), 0, 12);
    }

    public function speaksOpenId(): bool
    {
        return $this->kind === 'oidc' || $this->kind === 'google';
    }

    /** Who vouches for the numbers of people. When this changes, the same number may be another person. */
    public function basis(): string
    {
        return $this->kind."\n".match ($this->kind) {
            'zrzur' => $this->address('api'),
            'oidc' => rtrim($this->address('issuer'), '/'),
            'oauth' => $this->address('profile')."\n".($this->fields['id'] ?? ''),
            default => '',
        };
    }

    public function subject(string $id): string
    {
        return hash('sha256', $this->basis()."\n".$id);
    }

    /** Is the person's e-mail address of any use here? If not, it is not asked for. */
    public function wantsEmail(): bool
    {
        return $this->kind !== 'zrzur' && ($this->rule('link_by_email') || $this->rule('create') || $this->rule('domains') !== []);
    }

    /** @return list<string> */
    public function scopes(): array
    {
        return match ($this->kind) {
            'zrzur' => $this->rule('servers') !== [] ? ['identify', 'servers.read'] : ['identify'],
            'github' => $this->wantsEmail() ? ['user:email'] : [],
            'oauth' => array_values(array_filter(explode(' ', $this->fields['scopes'] ?? ''))),
            default => $this->wantsEmail() ? ['openid', 'profile', 'email'] : ['openid', 'profile'],
        };
    }
}
