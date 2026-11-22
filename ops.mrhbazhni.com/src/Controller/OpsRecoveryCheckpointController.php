<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\Mfa\{OpsMfaPage, OpsRecoveryRequirement};
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class OpsRecoveryCheckpointController
{
    public function __construct(
        private readonly OpsRecoveryRequirement $requirement,
        private readonly OpsMfaPage $page,
    ) {}

    #[Route('/auth/recovery', name: 'ops_recovery_checkpoint', methods: ['GET'])]
    public function checkpoint(Request $request): Response
    {
        $active = $this->requirement->isSatisfied($request);
        return $this->page->render('security/recovery_checkpoint.html.twig', ['active' => $active], $active ? 200 : 403);
    }
}
