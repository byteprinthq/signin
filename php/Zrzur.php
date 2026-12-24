<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Database\Eloquent\Collection;
use Pterodactyl\Models\User;
use Throwable;

/**
 * Who is who at Zrzur, for other extensions such as Zrzur Bot (ext/zrzurbot/CONTRACT.md). Only what people linked themselves with a
 * proof on both sides, always as it is now, and never by a name or an e-mail address. Reading only: a link is made in Sign-in alone,
 * because it opens the account.
 */
final class Zrzur
{
    /** @return array{id: string, name: string}|null null as well for a link from before the number was kept, until its next sign-in */
    public static function of(User $user): ?array
    {
        $links = Link::query()->where('user_id', $user->id)->whereNotNull('zrzur_id')->whereIn('provider_id', self::providers()->modelKeys())->orderByDesc('last_used_at')->orderByDesc('id')->get();
        foreach ($links as $link) {
            try {
                return ['id' => (string) $link->zrzur_id, 'name' => $link->name];
            } catch (Throwable) {
                // Encrypted with a key the panel no longer has. The next sign-in writes it anew.
            }
        }

        return null;
    }

    /** Works for every link, however old: the hash is enough for this way round. */
    public static function user(string $zrzurId): ?User
    {
        foreach (self::providers() as $provider) {
            $user = Link::query()->with('user')->where('provider_id', $provider->id)->where('subject', $provider->subject($zrzurId))->first()?->user;
            if ($user !== null) {
                return $user;
            }
        }

        return null;
    }

    /**
     * The same Zrzur the bot is at, or the real one. A number from another Zrzur says nothing here: whoever runs that one could hand out any.
     *
     * @return Collection<int, Provider>
     */
    private static function providers(): Collection
    {
        $api = self::ofBot('api', 'https://api.zrzur.com');

        return Provider::query()->where('kind', 'zrzur')->orderBy('position')->orderBy('id')->get()->filter(fn (Provider $provider): bool => $provider->address('api') === $api);
    }

    /** Is the bot here, so that a link is good for more than signing in? */
    public static function hasBot(): bool
    {
        return self::ofBot('ready', false) === true;
    }

    private static function ofBot(string $question, mixed $otherwise): mixed
    {
        return class_exists('ZrzurBot\Bot') ? rescue(fn (): mixed => \ZrzurBot\Bot::$question(), $otherwise, false) : $otherwise;
    }
}
