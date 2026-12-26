<?php

declare(strict_types=1);

namespace Signin;

/**
 * Reads the little of CBOR (RFC 8949) that authenticators write: whole numbers, bytes, text, lists, maps, yes, no and nothing. Lengths have to
 * be written down, no key may come twice, and everything else is refused. Bytes come back as they are, like text.
 */
final class Cbor
{
    private const int DEPTH = 6;

    private int $at = 0;

    private function __construct(private readonly string $bytes) {}

    /** The one thing at the start, and how many bytes it took. @return array{mixed, int} */
    public static function first(string $bytes): array
    {
        $reader = new self($bytes);

        return [$reader->read(0), $reader->at];
    }

    /** The one thing these bytes are, with nothing behind it. */
    public static function whole(string $bytes): mixed
    {
        [$value, $length] = self::first($bytes);

        return $length === strlen($bytes) ? $value : throw new Problem('passkey_failed');
    }

    private function read(int $depth): mixed
    {
        $head = ord($this->take(1));
        $kind = $head >> 5;
        if ($depth > self::DEPTH) {
            throw new Problem('passkey_failed');
        }
        if ($kind === 7) {
            return match ($head & 31) {
                20 => false, 21 => true, 22 => null, default => throw new Problem('passkey_failed'),
            };
        }
        $size = $this->size($head & 31);

        return match ($kind) {
            0 => $size,
            1 => -1 - $size,
            2, 3 => $this->take($size),
            4 => $this->list($size, $depth),
            5 => $this->map($size, $depth),
            default => throw new Problem('passkey_failed'),
        };
    }

    private function size(int $short): int
    {
        if ($short < 24) {
            return $short;
        }
        $size = match ($short) {
            24 => ord($this->take(1)),
            25 => unpack('n', $this->take(2))[1],
            26 => unpack('N', $this->take(4))[1],
            27 => unpack('J', $this->take(8))[1],
            default => throw new Problem('passkey_failed'),
        };

        // Eight bytes can say more than PHP can count.
        return $size >= 0 ? $size : throw new Problem('passkey_failed');
    }

    private function take(int $length): string
    {
        if ($length > strlen($this->bytes) - $this->at) {
            throw new Problem('passkey_failed');
        }
        $part = substr($this->bytes, $this->at, $length);
        $this->at += $length;

        return $part;
    }

    /** @return list<mixed> */
    private function list(int $size, int $depth): array
    {
        $list = [];
        for ($i = 0; $i < $size; $i++) {
            $list[] = $this->read($depth + 1);
        }

        return $list;
    }

    /** @return array<int|string, mixed> */
    private function map(int $size, int $depth): array
    {
        $map = [];
        for ($i = 0; $i < $size; $i++) {
            $name = $this->read($depth + 1);
            // PHP takes the text "3" and the number 3 for the same key, so numbers as text are refused too.
            if ((! is_int($name) && (! is_string($name) || is_numeric($name))) || array_key_exists($name, $map)) {
                throw new Problem('passkey_failed');
            }
            $map[$name] = $this->read($depth + 1);
        }

        return $map;
    }
}
