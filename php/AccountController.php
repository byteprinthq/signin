<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\User;

/** A person's own ways in. */
final class AccountController
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $links = Link::query()->with('provider')->where('user_id', $user->id)->get();

        return new JsonResponse([
            'links' => $links->map(fn (Link $link): array => [
                'id' => $link->id, 'slug' => $link->provider->slug, 'label' => $link->provider->label, 'kind' => $link->provider->kind, 'mark' => $link->provider->markAddress(), 'on' => $link->provider->enabled,
                'name' => $link->name, 'since' => $link->created_at?->toIso8601String(), 'used' => $link->last_used_at?->toIso8601String(),
            ])->values(),
            'more' => Provider::query()->where('enabled', true)->whereNotIn('id', $links->pluck('provider_id'))->orderByRaw("kind = 'zrzur' desc")->orderBy('position')->orderBy('id')->get()
                ->map(fn (Provider $provider): array => ['slug' => $provider->slug, 'label' => $provider->label, 'kind' => $provider->kind, 'mark' => $provider->markAddress()])->values(),
            'passkeys' => [
                'on' => Settings::passkeys(),
                'mine' => Passkey::query()->where('user_id', $user->id)->orderBy('id')->get()->map(fn (Passkey $one): array => [
                    'id' => $one->id, 'name' => $one->name, 'copied' => $one->copied, 'works' => $one->worksHere(), 'since' => $one->created_at?->toIso8601String(), 'used' => $one->last_used_at?->toIso8601String(),
                ])->values(),
            ],
            'bot' => Zrzur::hasBot(),
            'password' => People::hasPassword($user),
            'fresh' => People::isFresh($request->session()),
            'changed' => People::changedPassword($user),
        ]);
    }

    public function link(Request $request, string $slug): JsonResponse
    {
        $provider = GuestController::provider($slug);
        $user = $request->user();
        if (Link::query()->where('provider_id', $provider->id)->where('user_id', $user->id)->exists()) {
            throw new Problem('link_done', ['provider' => $provider->label], 409);
        }
        self::confirm($request, $user);

        return GuestController::leave($request, $provider, 'link', $user->id, '/account');
    }

    public function unlink(Request $request, int $link): JsonResponse
    {
        $user = $request->user();
        self::confirm($request, $user, fn (): bool => Link::query()->where('user_id', $user->id)->whereKey($link)->exists() ?: abort(404));
        $gone = DB::transaction(function () use ($user, $link): Link {
            People::mustKeepAWay($user, link: $link);
            $one = Link::query()->with('provider')->where('user_id', $user->id)->findOrFail($link);
            Gone::remember($one, 'unlinked');

            return $one;
        });
        Activity::event('signin:unlink')->withRequestMetadata()->subject($user)->property(['provider' => $gone->provider->label, 'name' => $gone->name])->log();

        return new JsonResponse([], 204);
    }

    /** Everything at once, for people who changed their password because somebody else may know it. */
    public function unlinkAll(Request $request): JsonResponse
    {
        $user = $request->user();
        self::confirm($request, $user);
        if (! People::hasPassword($user)) {
            throw new Problem('last_way', [], 409);
        }
        foreach (Link::query()->with('provider')->where('user_id', $user->id)->get() as $link) {
            Gone::remember($link, 'unlinked');
            Activity::event('signin:unlink')->withRequestMetadata()->subject($user)->property(['provider' => $link->provider->label, 'name' => $link->name])->log();
        }
        foreach (Passkey::query()->where('user_id', $user->id)->get() as $passkey) {
            $passkey->delete();
            Activity::event('signin:passkey.delete')->withRequestMetadata()->subject($user)->property(['name' => $passkey->name])->log();
        }

        return new JsonResponse([], 204);
    }

    /** The person looked at what is linked and keeps it. */
    public function keep(Request $request): JsonResponse
    {
        foreach ([Link::class, Passkey::class] as $ways) {
            $ways::query()->where('user_id', $request->user()->id)->update(['password_print' => hash('sha256', $request->user()->password)]);
        }

        return new JsonResponse([], 204);
    }

    /** A letter with the panel's own link to choose a password, for people who never had one. */
    public function password(Request $request): JsonResponse
    {
        $user = $request->user();
        // The panel sends one a minute. When it says no, one is on its way already, as after making an account.
        Password::sendResetLink(['email' => $user->email]);

        return new JsonResponse(['email' => $user->email]);
    }

    /** The owner walks the whole way once. Nothing is linked. */
    public function test(Request $request, string $slug): JsonResponse
    {
        abort_unless($request->user()->root_admin, 403);
        $provider = Provider::query()->where('slug', $slug)->first() ?? abort(404);

        return GuestController::leave($request, $provider, 'test', $request->user()->id, '/panel/signin');
    }

    /** A new way in, or one less, needs the password, or that the person has just come in through a provider or with a passkey. */
    public static function confirm(Request $request, User $user, ?callable $first = null): void
    {
        $first && $first();
        if (People::isFresh($request->session())) {
            return;
        }
        $password = $request->input('password');
        People::checkPassword($user, is_string($password) ? $password : '');
    }
}
