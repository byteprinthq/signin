<?php

declare(strict_types=1);

namespace Signin;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\User;

/**
 * One passkey of one person. Only its public half is here, so nothing in this table lets anybody in.
 *
 * @property int $id
 * @property int $user_id
 * @property string $home the name of the panel it was made for
 * @property string $print sha256 of the number the device gave it
 * @property string $credential that number, base64url
 * @property string $handle who the person is to their device: random, the same for all their passkeys
 * @property string $public_key
 * @property int $sign_count
 * @property bool $copies may be copied to other devices, by the maker of the phone for example
 * @property bool $copied
 * @property list<string> $transports
 * @property string $name
 * @property string|null $password_print
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $last_used_at
 * @property User|null $user
 */
final class Passkey extends Model
{
    public const int MOST = 20;

    protected $table = 'signin_passkeys';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        Settings::lookAround();
    }

    protected function casts(): array
    {
        return ['copies' => 'boolean', 'copied' => 'boolean', 'sign_count' => 'integer', 'transports' => 'array', 'last_used_at' => 'datetime'];
    }

    /** Made for the name this panel has now. With another one no browser offers it, and its signature would not fit. */
    public function worksHere(): bool
    {
        return $this->home === (WebAuthn::home(config()->string('app.url'))['id'] ?? null);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
