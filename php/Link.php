<?php

declare(strict_types=1);

namespace Signin;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\User;

/**
 * A person of a provider and their account here.
 *
 * @property int $id
 * @property int $provider_id
 * @property int $user_id
 * @property string $subject
 * @property string $name
 * @property string|null $password_print
 * @property string|null $zrzur_id the number itself, encrypted, for links with Zrzur only: Zrzur Bot writes to it
 * @property CarbonInterface|null $last_used_at
 * @property Provider $provider
 * @property User|null $user null when the account was deleted while this extension was off
 */
final class Link extends Model
{
    protected $table = 'signin_links';

    protected $guarded = ['id'];

    protected $hidden = ['zrzur_id'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'zrzur_id' => 'encrypted'];
    }

    /** @return BelongsTo<Provider, $this> */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
