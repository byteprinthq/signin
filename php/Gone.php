<?php

declare(strict_types=1);

namespace Signin;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * A person of a provider who was linked once and is not any more: they unlinked it, or their account here was deleted.
 * Without this, the next sign-in would link them again or give them a new account.
 *
 * @property int $id
 * @property int $provider_id
 * @property string $subject
 * @property string $name
 * @property string $why "unlinked" or "deleted"
 * @property CarbonInterface $created_at
 */
final class Gone extends Model
{
    public const null UPDATED_AT = null;

    protected $table = 'signin_gone';

    protected $guarded = ['id'];

    public static function remember(Link $link, string $why): void
    {
        self::query()->updateOrCreate(['provider_id' => $link->provider_id, 'subject' => $link->subject], ['name' => $link->name, 'why' => $why]);
        $link->delete();
    }

    public static function find(Provider $provider, Identity $identity): ?self
    {
        return self::query()->where('provider_id', $provider->id)->where('subject', $provider->subject($identity->id))->first();
    }
}
