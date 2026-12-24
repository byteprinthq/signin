<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Post;

/** The few letters this extension writes. Their words are in resources/lang/<language>/mail.php. */
final class Letter extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param array<string, string> $names */
    public function __construct(private readonly string $kind, private readonly array $names) {}

    /** @param array<string, string> $names */
    public static function send(string $email, string $kind, array $names, ?string $language = null): void
    {
        rescue(fn () => Post::route('mail', $email)->notify((new self($kind, $names + ['panel' => config()->string('app.name')]))->locale($language ?? app()->getLocale())));
    }

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $say = fn (string $part): string => trans("ext-signin::mail.{$this->kind}_$part", $this->names);
        $mail = (new MailMessage)->subject($say('subject'))->greeting($say('subject'))->line($say('text'));
        if (isset($this->names['code'])) {
            $mail->line('**'.$this->names['code'].'**');
        } else {
            $mail->action($say('button'), rtrim(config()->string('app.url'), '/').($this->kind === 'taken' ? '/auth/login' : '/account'));
        }

        return $mail->line($say('end'))->salutation(config()->string('app.name'));
    }
}
