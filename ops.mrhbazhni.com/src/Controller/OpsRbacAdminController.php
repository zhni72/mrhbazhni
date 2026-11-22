<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\Audit\{OpsAuditRole, OpsAuditSourceChannel};
use App\Security\Mfa\OpsMfaPage;
use App\Security\Rbac\{OpsPermission, OpsRbacAdminReadRepository, OpsRbacMutationDenied, OpsRbacMutationService};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

#[Route('/admin/security/rbac')]
final class OpsRbacAdminController extends AbstractController
{
    public function __construct(
        private readonly OpsRbacAdminReadRepository $identities,
        private readonly OpsRbacMutationService $mutations,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly OpsMfaPage $page,
    ) {}

    #[Route('', name: 'ops_rbac_admin', methods: ['GET'], defaults: ['_ops_human_activity' => true])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(OpsPermission::IDENTITIES_VIEW->attribute());
        $query = $request->query->all();
        $number = $query['page'] ?? '1';
        if (!is_string($number) || !preg_match('/\A[1-9][0-9]{0,4}\z/D', $number)
            || (int) $number > OpsRbacAdminReadRepository::MAX_PAGE) return $this->unavailable(400);
        try {
            return $this->page->render('admin/security/rbac.html.twig', $this->identities->page((int) $number) + [
                'roles' => array_map(static fn (OpsAuditRole $role) => $role->value, OpsAuditRole::cases()),
                'actor_id' => $this->getUser()->id,
            ]);
        } catch (\Throwable) { return $this->unavailable(503); }
    }

    #[Route('/users/{userId}/roles/{roleCode}/assign', name: 'ops_rbac_assign', methods: ['POST'],
        requirements: ['userId' => '[0-9]{1,20}', 'roleCode' => '[^/]{1,64}'], defaults: ['_ops_human_activity' => true])]
    public function assign(Request $request, string $userId, string $roleCode): Response
    {
        return $this->mutate($request, $userId, $roleCode, true);
    }

    #[Route('/users/{userId}/roles/{roleCode}/revoke', name: 'ops_rbac_revoke', methods: ['POST'],
        requirements: ['userId' => '[0-9]{1,20}', 'roleCode' => '[^/]{1,64}'], defaults: ['_ops_human_activity' => true])]
    public function revoke(Request $request, string $userId, string $roleCode): Response
    {
        return $this->mutate($request, $userId, $roleCode, false);
    }

    private function mutate(Request $request, string $userId, string $roleCode, bool $assign): Response
    {
        $fields = $request->request->all();
        $tokenId = ($assign ? 'rbac_assign:' : 'rbac_revoke:').$userId.':'.$roleCode;
        if (!is_string($fields['_csrf_token'] ?? null)
            || !$this->csrf->isTokenValid(new CsrfToken($tokenId, $fields['_csrf_token']))) return $this->unavailable(403);
        try {
            // HTTP is trusted code, never a field/header or a permission shortcut.
            if ($assign) $this->mutations->assignRole($userId, $roleCode, OpsAuditSourceChannel::HTTP);
            else $this->mutations->revokeRole($userId, $roleCode, OpsAuditSourceChannel::HTTP);
        } catch (OpsRbacMutationDenied) { return $this->unavailable(403); }
        catch (\Throwable) { return $this->unavailable(503); }
        return new RedirectResponse($this->generateUrl('ops_rbac_admin'), Response::HTTP_SEE_OTHER, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function unavailable(int $status): Response
    {
        return $this->page->render('admin/security/rbac_unavailable.html.twig', [], $status);
    }
}
