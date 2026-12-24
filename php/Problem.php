<?php

declare(strict_types=1);

namespace Signin;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Something that did not work, as a word of resources/lang (problem.<why>) and the names that belong in it. */
final class Problem extends RuntimeException
{
    /** @param array<string, string|int> $names */
    public function __construct(public readonly string $why, public readonly array $names = [], public readonly int $status = 422)
    {
        parent::__construct($why);
    }

    /** Told to the person, not written to the panel's log. */
    public function report(): void {}

    public function render(): JsonResponse
    {
        return new JsonResponse(['problem' => $this->why, 'names' => (object) $this->names], $this->status);
    }

    /** Text of others that is shown or stored: one line, short, without control characters. */
    public static function said(mixed $text, int $length = 160): string
    {
        $text = is_scalar($text) ? (string) $text : '';

        return mb_substr(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', mb_scrub($text))), 0, $length);
    }
}
