<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\Authentication\OpsLoginAuthenticator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class OpsAuthenticationController extends AbstractController
{
    #[Route('/login', name: 'ops_login', methods: ['GET', 'POST'])]
    public function login(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            throw new MethodNotAllowedHttpException(['GET']);
        }

        return $this->page('security/login.html.twig', [
            'failed' => $request->getSession()->remove(OpsLoginAuthenticator::FAILURE_SESSION_KEY) === true,
            'failure_message' => OpsLoginAuthenticator::FAILURE_MESSAGE,
        ]);
    }

    #[Route('/auth/primary', name: 'ops_primary', methods: ['GET'], defaults: ['_ops_human_activity' => true])]
    public function primary(): Response
    {
        return $this->page('security/primary.html.twig');
    }

    #[Route('/logout', name: 'ops_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('The Symfony logout listener must handle this route.');
    }

    private function page(string $template, array $data = []): Response
    {
        $response = $this->render($template, $data);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

        return $response;
    }
}
