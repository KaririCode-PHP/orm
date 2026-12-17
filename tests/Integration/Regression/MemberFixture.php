<?php

declare(strict_types=1);

namespace KaririCode\ORM\Tests\Integration\Regression;

use KaririCode\ORM\Attribute as ORM;
use KaririCode\ORM\Contract\Entity;

#[ORM\Entity(table: 'members')]
final class MemberFixture implements Entity
{
    #[ORM\Id]
    public readonly string $id;

    /** Validates on CREATE; reconstitution must not re-run it (Spec §9.2, E-041). */
    #[ORM\Column]
    public string $email {
        set {
            if (!str_contains($value, '@')) {
                throw new \InvalidArgumentException('invalid email');
            }
            $this->email = $value;
        }
    }

    /** Virtual: no backing store; the hydrator must skip it. */
    #[ORM\Column(name: 'email_upper')]
    public string $emailUpper {
        get => strtoupper($this->email);
    }
}
