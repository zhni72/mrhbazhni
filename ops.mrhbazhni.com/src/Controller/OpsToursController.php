<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\Mfa\OpsMfaPage;
use App\Tours\ToursApplicationService;
use App\Tours\ProvisioningObservation;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\HttpKernel\Exception\{HttpExceptionInterface, NotFoundHttpException};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

#[Route('/tours')]
final class OpsToursController extends AbstractController
{
    public function __construct(
        private readonly ToursApplicationService $tours,
        private readonly OpsMfaPage $page,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {}

    #[Route('', name: 'ops_tours', methods: ['GET'], defaults: ['_ops_human_activity' => true])]
    public function index(): Response
    {
        return $this->respond(fn () => $this->page->render('tours/index.html.twig', $this->tours->listing()));
    }

    #[Route('/{tourId}', name: 'ops_tour_show', requirements: ['tourId' => '[1-9][0-9]{0,19}'],
        methods: ['GET'], defaults: ['_ops_human_activity' => true])]
    public function show(string $tourId): Response
    {
        return $this->respond(fn () => $this->page->render('tours/show.html.twig', $this->tours->detail($tourId)));
    }

    #[Route('/{tourId}/provision', name: 'ops_tour_provision', requirements: ['tourId' => '[1-9][0-9]{0,19}'],
        methods: ['POST'], defaults: ['_ops_human_activity' => true])]
    public function provision(Request $request, string $tourId): Response
    {
        $token = $request->request->all()['_csrf_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken('tour_provision:'.$tourId, $token))) {
            return $this->page->render('tours/unavailable.html.twig', ['message' => 'Action non autorisée.'], 403);
        }
        return $this->respond(function () use ($tourId): Response {
            try {
                $result = $this->tours->provision($tourId);
            } catch (ProvisioningObservation $observation) {
                $status = match ($observation->kind) { 'recorded' => 202, 'refused' => 409, default => 503 };
                return $this->page->render('tours/show.html.twig', $this->tours->detail($tourId) + ['result' => $observation], $status);
            }
            return $this->page->render('tours/show.html.twig', $this->tours->detail($tourId) + ['result' => $result], $result->httpStatus());
        });
    }

    private function respond(callable $action): Response
    {
        try { return $action(); }
        catch (NotFoundHttpException) {
            return $this->page->render('tours/unavailable.html.twig', ['message' => 'Ce tour n’est pas disponible.'], 404);
        }
        catch (AccessDeniedException|HttpExceptionInterface $exception) { throw $exception; }
        catch (\Throwable) {
            return $this->page->render('tours/unavailable.html.twig', ['message' => 'Les données opérationnelles sont temporairement indisponibles.'], 503);
        }
    }
}
