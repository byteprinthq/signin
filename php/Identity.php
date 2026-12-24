<?php

declare(strict_types=1);

namespace Signin;

/** What a provider said about the person who came back. */
final readonly class Identity
{
    /** @param list<string>|null $servers the Zrzur servers they are in, null when not asked */
    public function __construct(
        public string $id,
        public string $name,
        public string $username,
        public ?string $email,
        public bool $emailVerified,
        public ?array $servers = null,
    ) {}

    public function verifiedEmail(): ?string
    {
        return $this->emailVerified ? $this->email : null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(...$data);
    }
}
