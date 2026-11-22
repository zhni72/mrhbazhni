<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final class OpsMfaPage
{
    public function __construct(private readonly Environment $twig) {}

    public function render(string $template, array $data = [], int $status = 200): Response
    {
        return new Response($this->twig->render($template, $data), $status, [
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }
}
