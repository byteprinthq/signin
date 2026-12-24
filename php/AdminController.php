<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Facades\Activity;

/** The owner's page. The panel lets administrators through only. */
final class AdminController
{
    public function index(): JsonResponse
    {
        return new JsonResponse([
            'home' => rtrim(config()->string('app.url'), '/'),
            'above' => Settings::above(),
            'found' => Settings::found(),
            'signup' => SignUp::way(),
            'privateOrigins' => Outside::privateOrigins(),
            'mail' => ! in_array(config('mail.default'), ['log', 'array', null], true),
            'providers' => Provider::query()->withCount(['links', 'gone'])->orderByDesc('main')->orderBy('position')->orderBy('id')->get()->map($this->describe(...))->values(),
        ]);
    }

    public function settings(Request $request): JsonResponse
    {
        Settings::setAbove($request->validate(['above' => ['required', 'boolean']])['above']);
        Activity::event('signin:settings')->property(['above' => Settings::above()])->log();

        return new JsonResponse([], 204);
    }

    /** The address people are sent back to belongs to the provider and is needed before there are keys. */
    public function next(string $kind): JsonResponse
    {
        abort_unless(in_array($kind, Provider::KINDS, true), 404);
        $slug = $kind;
        for ($number = 2; Provider::query()->where('slug', $slug)->exists(); $number++) {
            $slug = "$kind-$number";
        }

        return new JsonResponse(['slug' => $slug, 'redirect' => Provider::redirect($slug), 'draft' => Attempts::random()]);
    }

    public function create(Request $request): JsonResponse
    {
        $draft = $request->input('draft');
        if (! is_string($draft) || strlen($draft) > 60) {
            return $this->make($request);
        }

        // The same dialog again, because the first answer came too late or somebody pressed twice: still one provider.
        return Cache::lock('signin:draft:'.$draft, 60)->block(20, function () use ($request, $draft): JsonResponse {
            $made = Provider::query()->find((int) Cache::get('signin:made:'.$draft));
            if ($made !== null) {
                $request->request->remove('kind');
                $request->request->remove('slug');
                $request->json()->remove('kind');
                $request->json()->remove('slug');

                return $this->update($request, $made->id);
            }
            $answer = $this->make($request);
            Cache::put('signin:made:'.$draft, $answer->getData()->id, 86400);

            return $answer;
        });
    }

    private function make(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $provider = DB::transaction(function () use ($data): Provider {
            $provider = new Provider($data + ['rules' => [], 'position' => (int) Provider::query()->max('position') + 1]);
            $this->store($provider);

            return $provider;
        });
        Activity::event('signin:provider.create')->property(['provider' => $provider->label, 'kind' => $provider->kind])->log();

        return new JsonResponse($this->describe($provider->loadCount('links')), 201);
    }

    public function update(Request $request, int $provider): JsonResponse
    {
        $provider = Provider::query()->withCount('links')->findOrFail($provider);
        $data = $this->validated($request, $provider);
        $before = $provider->basis();
        $provider->fill($data);
        // The numbers of people belong to the one who gave them. Under another address the same number could be somebody else.
        if ($provider->links_count > 0 && $provider->basis() !== $before) {
            throw new Problem('basis_in_use', ['count' => $provider->links_count], 409);
        }
        $changed = array_keys($provider->getDirty());
        DB::transaction(fn () => $this->store($provider));
        if ($changed !== []) {
            // Names of what was changed, never the values: one of them is a secret.
            Activity::event('signin:provider.update')->property(['provider' => $provider->label, 'changed' => implode(', ', $changed)])->log();
        }

        return new JsonResponse($this->describe($provider));
    }

    public function delete(int $provider): JsonResponse
    {
        $provider = Provider::query()->withCount('links')->findOrFail($provider);
        $provider->delete();
        Activity::event('signin:provider.delete')->property(['provider' => $provider->label, 'people' => $provider->links_count])->log();

        return new JsonResponse([], 204);
    }

    public function check(int $provider): JsonResponse
    {
        return self::lines(Provider::query()->findOrFail($provider));
    }

    /** The same questions with what stands in the form, before anything is saved. */
    public function try(Request $request, ?int $provider = null): JsonResponse
    {
        $old = $provider === null ? null : Provider::query()->findOrFail($provider);
        $data = $this->validated($request, $old);

        return self::lines(($old ?? new Provider(['rules' => [], 'addresses' => [], 'fields' => []]))->fill($data));
    }

    private static function lines(Provider $provider): JsonResponse
    {
        return new JsonResponse(['lines' => array_map(fn (array $line): array => ['names' => (object) $line['names']] + $line, (new Client($provider))->examine())]);
    }

    public function people(Request $request, int $provider): JsonResponse
    {
        $page = Link::query()->with('user')->whereHas('user')->where('provider_id', Provider::query()->findOrFail($provider)->id)
            ->when(is_string($request->query('search')) && $request->query('search') !== '', function ($query) use ($request): void {
                $like = '%'.addcslashes($request->query('search'), '%_\\').'%';
                $query->where(fn ($either) => $either->where('name', 'like', $like)->orWhereHas('user', fn ($user) => $user->where('username', 'like', $like)->orWhere('email', 'like', $like)));
            })
            ->orderByDesc('last_used_at')->orderByDesc('id')->paginate(20);

        return new JsonResponse([
            'total' => $page->total(), 'page' => $page->currentPage(), 'pages' => $page->lastPage(),
            'people' => array_map(fn (Link $link): array => [
                'id' => $link->id, 'name' => $link->name, 'username' => $link->user->username, 'uuid' => $link->user->uuid,
                'used' => $link->last_used_at?->toIso8601String(), 'only' => ! People::hasPassword($link->user) && Link::query()->where('user_id', $link->user_id)->count() === 1,
            ], $page->items()),
        ]);
    }

    public function unlink(int $link): JsonResponse
    {
        $link = Link::query()->with(['provider', 'user'])->findOrFail($link);
        Gone::remember($link, 'unlinked');
        Activity::event('signin:unlink')->subject($link->user)->property(['provider' => $link->provider->label, 'name' => $link->name])->log();

        return new JsonResponse([], 204);
    }

    public function gone(int $provider): JsonResponse
    {
        $gone = Gone::query()->where('provider_id', Provider::query()->findOrFail($provider)->id)->orderByDesc('id')->limit(200)->get();

        return new JsonResponse(['gone' => $gone->map(fn (Gone $one): array => ['id' => $one->id, 'name' => $one->name, 'why' => $one->why, 'since' => $one->created_at->toIso8601String()])->values()]);
    }

    public function release(int $gone): JsonResponse
    {
        $one = Gone::query()->findOrFail($gone);
        $one->delete();
        Activity::event('signin:release')->property(['provider' => Provider::query()->find($one->provider_id)?->label, 'name' => $one->name])->log();

        return new JsonResponse([], 204);
    }

    /** What happens to the providers of an earlier install. Kept ones stay off until the owner switches them on. */
    public function found(Request $request): JsonResponse
    {
        $keep = $request->validate(['keep' => ['required', 'boolean']])['keep'];
        if (Settings::found()) {
            if (! $keep) {
                Provider::query()->delete();
                DB::table('signin_proven')->delete();
            }
            Settings::answerFound();
            Activity::event($keep ? 'signin:found-kept' : 'signin:found-deleted')->log();
        }

        return new JsonResponse([], 204);
    }

    private function store(Provider $provider): void
    {
        if ($provider->enabled && $provider->client_secret === null && ! in_array($provider->kind, ['zrzur', 'oidc'], true)) {
            throw new Problem('need_secret');
        }
        // One main way, and only one that works.
        $provider->main = $provider->main && $provider->enabled;
        $provider->save();
        if ($provider->main) {
            Provider::query()->whereKeyNot($provider->id)->where('main', true)->update(['main' => false]);
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Provider $old): array
    {
        $new = $old === null;
        $must = $new ? 'required' : 'sometimes';
        $kind = $new ? $request->input('kind') : $old->kind;
        $address = fn (string ...$first): array => ['bail', ...$first, 'string', 'max:500', function (string $name, mixed $value, callable $fail): void {
            try {
                Outside::meet((string) $value);
            } catch (Problem $problem) {
                $fail(['address_private' => 'wrong.private', 'address_unknown' => 'wrong.unknown'][$problem->why] ?? 'wrong.address');
            }
        }];
        $needed = fn (string $for): string => $kind === $for ? ($new ? 'required' : 'required_with:addresses') : 'exclude';
        $field = ['nullable', 'string', 'regex:/^[A-Za-z0-9_.-]{1,60}$/'];
        $data = $request->validate([
            'kind' => $new ? ['required', Rule::in(Provider::KINDS)] : ['prohibited'],
            'slug' => $new ? ['required', 'string', 'max:40', "regex:/^(zrzur|google|github|oidc|oauth)(-[0-9]{1,6})?$/", Rule::unique('signin_providers', 'slug')] : ['prohibited'],
            'label' => ['bail', $must, 'string', 'min:1', 'max:40', 'not_regex:/[\p{C}<>]/u', function (string $name, mixed $value, callable $fail) use ($old): void {
                // Two buttons with the same words cannot be told apart.
                if (Provider::query()->where('label', $value)->when($old, fn ($query) => $query->whereKeyNot($old->id))->exists()) {
                    $fail('wrong.taken');
                }
            }],
            'client_id' => [$must, 'string', 'max:300', 'regex:/^[\x21-\x7e]+$/'],
            'client_secret' => ['nullable', 'string', 'max:1000', 'regex:/^[\x20-\x7e]+$/'],
            // The page makes a small PNG of whatever picture is chosen. Nothing else is taken, so nothing in it can run.
            'mark' => in_array($kind, ['oidc', 'oauth'], true) ? ['bail', 'sometimes', 'nullable', 'string', 'max:140000', function (string $name, mixed $value, callable $fail): void {
                $picture = str_starts_with((string) $value, 'data:image/png;base64,') ? base64_decode(substr((string) $value, 22), true) : false;
                $size = $picture === false ? false : @getimagesizefromstring($picture);
                if ($size === false || $size[2] !== IMAGETYPE_PNG || max($size[0], $size[1]) > 256) {
                    $fail('wrong.mark');
                }
            }] : ['exclude'],
            'enabled' => ['sometimes', 'boolean'],
            'main' => ['sometimes', 'boolean'],
            'addresses' => ['sometimes', 'array'],
            'addresses.app' => $kind === 'zrzur' ? $address('nullable') : ['exclude'],
            'addresses.api' => $kind === 'zrzur' ? $address('nullable') : ['exclude'],
            'addresses.issuer' => $address($needed('oidc')),
            'addresses.authorize' => $address($needed('oauth')),
            'addresses.token' => $address($needed('oauth')),
            'addresses.profile' => $address($needed('oauth')),
            'fields' => ['sometimes', 'array'],
            'fields.id' => $kind === 'oauth' ? [$new ? 'required' : 'required_with:fields', ...array_slice($field, 1)] : ['exclude'],
            'fields.name' => $kind === 'oauth' ? $field : ['exclude'],
            'fields.email' => $kind === 'oauth' ? $field : ['exclude'],
            'fields.verified' => $kind === 'oauth' ? $field : ['exclude'],
            'fields.scopes' => $kind === 'oauth' ? ['nullable', 'string', 'max:300', 'regex:/^[\x21\x23-\x5b\x5d-\x7e ]+$/'] : ['exclude'],
            'rules' => ['sometimes', 'array'],
            'rules.link_by_email' => ['sometimes', 'boolean'],
            'rules.create' => ['sometimes', 'boolean'],
            'rules.domains' => ['sometimes', 'array', 'max:50'],
            'rules.domains.*' => ['string', 'max:190', 'regex:/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z0-9-]{2,}$/'],
            'rules.again' => ['sometimes', 'boolean'],
            'rules.servers' => ['sometimes', 'array', 'max:50'],
            'rules.servers.*' => ['string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/'],
            'rules.name' => ['sometimes', Rule::in(['provider', 'email', 'neutral'])],
        ]);
        // An empty box means: leave the secret as it is.
        if (($data['client_secret'] ?? '') === '') {
            unset($data['client_secret']);
        }
        foreach (['addresses', 'fields'] as $name) {
            if ($new || isset($data[$name])) {
                $data[$name] = array_filter($data[$name] ?? [], fn (mixed $value): bool => $value !== null && $value !== '');
            }
        }
        // Someone who pastes the whole address of the description means the part before it.
        if (isset($data['addresses']['issuer'])) {
            $data['addresses']['issuer'] = (string) preg_replace('#/\.well-known/openid-configuration/?$#', '', $data['addresses']['issuer']);
        }
        // The secret goes to these addresses. Whoever changes one has to know it.
        if ($old?->client_secret !== null && isset($data['addresses']) && ! isset($data['client_secret']) && $data['addresses'] != $old->addresses) {
            throw ValidationException::withMessages(['client_secret' => 'wrong.secret']);
        }
        if (isset($data['rules'])) {
            $data['rules'] = array_intersect_key($data['rules'], Provider::RULES) + ($old?->rules ?? []);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function describe(Provider $provider): array
    {
        return [
            ...$provider->only(['id', 'slug', 'kind', 'label', 'enabled', 'main', 'client_id']),
            'addresses' => (object) $provider->addresses, 'fields' => (object) $provider->fields,
            'last_problem' => $provider->last_problem === null ? null : ['names' => (object) $provider->last_problem['names']] + $provider->last_problem,
            'rules' => array_intersect_key($provider->rules, Provider::RULES) + Provider::RULES,
            'has_secret' => $provider->getRawOriginal('client_secret') !== null,
            'redirect' => Provider::redirect($provider->slug),
            'mark' => $provider->markAddress(),
            'people' => $provider->links_count,
            'gone' => $provider->gone_count ?? $provider->gone()->count(),
        ];
    }
}
