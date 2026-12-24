<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Support\Str;
use Pterodactyl\Rules\Username;

/** What a new account is called. */
final class Names
{
    /** Names people take for the owner of the panel or for the panel itself, in the languages of this extension. */
    private const array RESERVED = [
        'root', 'admin', 'admins', 'administrator', 'administrators', 'administration', 'sysadmin', 'superadmin', 'superuser', 'owner', 'support', 'helpdesk',
        'pterodactyl', 'wings', 'moderator', 'moderators', 'mod', 'system', 'staff', 'team', 'security', 'official', 'panel', 'daemon', 'postmaster', 'webmaster',
        'hostmaster', 'noreply', 'مدير', 'المدير', 'مشرف', 'المشرف', 'الدعم', 'دعم', 'النظام', 'نظام', 'المالك', 'الإدارة', 'inhaber', 'besitzer', 'verwalter', 'verwaltung',
        'sicherheit', 'administrateur', 'administratrice', 'moderateur', 'moderatrice', 'proprietaire', 'systeme', 'assistance', 'administrador', 'administradora',
        'moderador', 'moderadora', 'propietario', 'soporte', 'sistema', 'администратор', 'админ', 'модератор', 'поддержка', 'техподдержка', 'система', 'владелец',
        '管理员', '管理', '版主', '客服', '系统', '官方', '站长', '支持',
    ];

    /** A user name the panel takes, near the wish. */
    public static function clean(string $wish): string
    {
        if (self::isReserved($wish)) {
            return 'user-'.self::random();
        }
        $name = strtolower(Str::ascii($wish));
        $name = (string) preg_replace('/[^a-z0-9_.-]+/', '-', $name);
        $name = trim(substr($name, 0, 40), '_.-');

        return preg_match(Username::VALIDATION_REGEX, $name) === 1 ? $name : 'user-'.self::random();
    }

    /** Is one of the words in it reserved? Digits that stand for letters are read as those: "adm1n". */
    public static function isReserved(string $wish): bool
    {
        static $reserved;
        $plain = fn (string $word): string => (string) preg_replace('/[^a-z]+/', '', strtr(strtolower(Str::ascii($word)), ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's']));
        $reserved ??= array_flip(array_map($plain, self::RESERVED));
        $words = [$wish, (string) preg_replace('/\d+$/', '', $wish), ...(preg_split('/[^\p{L}\p{M}\p{N}@$]+|(?<=\p{Ll})(?=\p{Lu})/u', $wish) ?: [])];
        foreach ($words as $word) {
            foreach ([$word, (string) preg_replace('/\d+$/', '', $word)] as $form) {
                if ($form !== '' && isset($reserved[$plain($form)])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param callable(string): bool $taken */
    public static function free(string $wish, callable $taken): string
    {
        $name = self::clean($wish);
        if (! $taken($name)) {
            return $name;
        }
        foreach (range(2, 9) as $number) {
            if (! $taken("$name-$number")) {
                return "$name-$number";
            }
        }

        return $name.'-'.self::random();
    }

    public static function random(): string
    {
        return strtolower(Str::random(8));
    }

    /** @return array{string, string} first and last name; the panel needs both */
    public static function person(string $name, string $username): array
    {
        $words = preg_split('/\s+/u', trim($name), 2) ?: [];

        return [Str::limit(($words[0] ?? '') !== '' ? $words[0] : $username, 100, ''), Str::limit(($words[1] ?? '') !== '' ? $words[1] : $username, 100, '')];
    }
}
