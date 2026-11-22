<?php

declare(strict_types=1);

namespace App\Security\Identity;

use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class OpsEmailCanonicalizer
{
    public function __construct(private readonly ValidatorInterface $validator) {}

    public function canonicalize(string $email): string
    {
        // ASCII-only controlled account identifiers; reject, do not trim, whitespace.
        if ($email === '' || strlen($email) > 254 || preg_match('/[^\x21-\x7e]/', $email)
            || count($this->validator->validate($email, new Email(mode: Email::VALIDATION_MODE_HTML5))) !== 0) {
            throw new \InvalidArgumentException('Invalid OPS email identifier.');
        }

        return strtolower($email);
    }
}
