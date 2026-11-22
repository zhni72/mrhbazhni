<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\Mfa\{OpsMfaFlowGuard, OpsMfaPage, OpsRecentMfaRequirement, OpsRecoveryBatchConflict, OpsRecoveryBatchRepository, OpsRecoveryBatchService};
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

final class OpsRecoveryCodesController
{
    public function __construct(
        private readonly OpsRecentMfaRequirement $recent,
        private readonly OpsRecoveryBatchRepository $batches,
        private readonly OpsRecoveryBatchService $service,
        private readonly OpsMfaFlowGuard $guard,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly OpsMfaPage $page,
    ) {}

    #[Route('/mfa/recovery-codes', name: 'ops_recovery_codes', methods: ['GET'])]
    public function status(): Response
    {
        try {
            $user = $this->recent->requireUser();
            return $this->page->render('security/recovery_status.html.twig', ['batch' => $this->batches->summary($user->id)]);
        } catch (AccessDeniedException) { return $this->unavailable(403); }
        catch (\Throwable) { return $this->unavailable(503); }
    }

    #[Route('/mfa/recovery-codes/generate', name: 'ops_recovery_generate', methods: ['POST'])]
    public function generate(Request $request): Response { return $this->issue($request, false); }

    #[Route('/mfa/recovery-codes/regenerate', name: 'ops_recovery_regenerate', methods: ['POST'])]
    public function regenerate(Request $request): Response { return $this->issue($request, true); }

    private function issue(Request $request, bool $regenerate): Response
    {
        try {
            $this->recent->requireUser();
            $fields = $request->request->all();
            if (!is_string($fields['_csrf_token'] ?? null)
                || !$this->csrf->isTokenValid(new CsrfToken('ops_recovery_codes', $fields['_csrf_token']))) {
                return $this->unavailable(403);
            }
            if ($regenerate && (($fields['_confirm_regenerate'] ?? null) !== '1'
                || !is_string($fields['_batch_id'] ?? null)
                || !preg_match('/\A[0-9a-f]{32}\z/D', $fields['_batch_id']))) {
                return $this->unavailable(400);
            }
            $issue = $regenerate ? $this->service->regenerate($fields['_batch_id']) : $this->service->issueInitial();
            if ($regenerate) $this->guard->revoke($request);
            return $this->page->render('security/recovery_once.html.twig', [
                'codes' => $issue->takeDisplayCodes(), 'regenerated' => $regenerate,
            ]);
        } catch (OpsRecoveryBatchConflict) { return $this->unavailable(409); }
        catch (AccessDeniedException) { return $this->unavailable(403); }
        catch (\Throwable) { return $this->unavailable(503); }
    }

    private function unavailable(int $status): Response
    {
        return $this->page->render('security/recovery_unavailable.html.twig', [], $status);
    }
}
