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
    public const array KINDS = ['zrzur', 'google', 'microsoft', 'github', 'gitlab', 'twitch', 'steam', 'oidc', 'oauth'];

    /** These have a secret we can do without, or no client at all. */
    public const array NO_SECRET = ['zrzur', 'oidc', 'steam'];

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
            // Microsoft, Twitch and Steam have one address for everybody. The form takes no other; only the tests put theirs into the table.
            ['microsoft', 'login'] => Microsoft::LOGIN,
            // docs.gitlab.com/integration/openid_connect_provider; a GitLab of one's own is entered in the form.
            ['gitlab', 'issuer'] => 'https://gitlab.com',
            // dev.twitch.tv/docs/authentication/getting-tokens-oidc
            ['twitch', 'issuer'] => 'https://id.twitch.tv/oauth2',
            ['steam', 'home'] => Steam::HOME,
            default => '',
        };
    }

    /** The exact address the provider sends people back to. Each provider has its own, so that no answer can be taken for that of another. */
    public static function redirect(string $slug): string
    {
        return self::home().'/extensions/signin/back/'.$slug;
    }

    public static function home(): string
    {
        return rtrim(config()->string('app.url'), '/');
    }

    /** Who may come from Microsoft. */
    public function tenant(): string
    {
        return $this->fields['tenant'] ?? 'common';
    }

    /** Where the provider describes itself, without the well-known end. */
    public function describedAt(): string
    {
        return $this->kind === 'microsoft' ? $this->address('login').'/'.$this->tenant().'/v2.0' : $this->address('issuer');
    }

    /** The owner's own picture for a provider without a mark of its own. Its address changes with the picture, so browsers may keep it. */
    public function markAddress(): ?string
    {
        return $this->mark === null ? null : '/extensions/signin/mark/'.$this->slug.'?'.substr(hash('sha256', $this->mark), 0, 12);
    }

    public function speaksOpenId(): bool
    {
        return in_array($this->kind, ['oidc', 'google', 'microsoft', 'gitlab', 'twitch'], true);
    }

    /**
     * Can this provider say that an e-mail address is really that person's? Zrzur and Steam give none, and the one from Microsoft proves
     * nothing. There an address counts only after a code, and the list of domains is for new accounts alone.
     */
    public function vouches(): bool
    {
        return ! in_array($this->kind, ['zrzur', 'microsoft', 'steam'], true);
    }

    /** Who vouches for the numbers of people. When this changes, the same number may be another person. */
    public function basis(): string
    {
        return $this->kind."\n".match ($this->kind) {
            'zrzur' => $this->address('api'),
            'oidc', 'gitlab' => rtrim($this->address('issuer'), '/'),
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
        // Of Microsoft only as a suggestion for the box a new person types theirs into.
        return $this->vouches() ? $this->rule('link_by_email') || $this->rule('create') || $this->rule('domains') !== [] : $this->kind === 'microsoft' && $this->rule('create');
    }

    /** @return list<string> */
    public function scopes(): array
    {
        return match ($this->kind) {
            'zrzur' => $this->rule('servers') !== [] ? ['identify', 'servers.read'] : ['identify'],
            'github' => $this->wantsEmail() ? ['user:email'] : [],
            'oauth' => array_values(array_filter(explode(' ', $this->fields['scopes'] ?? ''))),
            'twitch' => $this->wantsEmail() ? ['openid', 'user:read:email'] : ['openid'],
            'steam' => [],
            default => $this->wantsEmail() ? ['openid', 'profile', 'email'] : ['openid', 'profile'],
        };
    }
}
