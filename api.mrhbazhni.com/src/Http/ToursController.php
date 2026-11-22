<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Http;

use Mrhbazhni\ToursApi\Application\OperationService;
use Mrhbazhni\ToursApi\Domain\{ApiProblem, AuthoritativeTourRepository, Command, ErrorCode};
use Mrhbazhni\ToursApi\Security\ServicePrincipal;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;

final class ToursController
{
    public function __construct(private AuthoritativeTourRepository $tours, private OperationService $operations) {}

    #[Route('/v1/tours', name: 'api_tours', methods: ['GET'], defaults: ['_api_scope' => 'tours:read'])]
    public function catalog(Request $request): JsonResponse
    {
        $query = $request->query->all();
        if (array_diff(array_keys($query), ['limit', 'cursor']) !== []) throw new ApiProblem(ErrorCode::INVALID_REQUEST);
        $limit = $query['limit'] ?? '50'; $cursor = $query['cursor'] ?? null;
        if (!is_string($limit) || !preg_match('/\A(?:[1-9][0-9]?|100)\z/D', $limit)
            || ($cursor !== null && (!is_string($cursor) || !preg_match('/\A[A-Za-z0-9_-]{1,512}\z/D', $cursor)))) throw new ApiProblem(ErrorCode::INVALID_REQUEST);
        return new JsonResponse($this->tours->page($cursor, (int) $limit));
    }

    #[Route('/v1/tours/{tourId}', name: 'api_tour', methods: ['GET'], defaults: ['_api_scope' => 'tours:read'])]
    public function detail(Request $request, string $tourId): JsonResponse
    {
        $this->noQuery($request);
        Command::assertTourId($tourId);
        return new JsonResponse($this->tours->find($tourId) ?? throw new ApiProblem(ErrorCode::TOUR_NOT_FOUND));
    }

    #[Route('/v1/provisioning-operations/{operationId}', name: 'api_operation_put', methods: ['PUT'], defaults: ['_api_scope' => 'provisioning:write'])]
    public function put(Request $request, string $operationId): JsonResponse
    {
        $this->noQuery($request);
        Command::assertOperationId($operationId);
        if (strtolower(trim(explode(';', $request->headers->get('Content-Type', ''), 2)[0])) !== 'application/json'
            || strlen($request->getContent()) > 4096) throw new ApiProblem(ErrorCode::INVALID_REQUEST);
        try { $body = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR); }
        catch (\Throwable) { throw new ApiProblem(ErrorCode::INVALID_REQUEST); }
        $command = Command::parse($operationId, $body);
        $admission = $this->operations->put($this->principal($request)->identity, $command);
        $response = new JsonResponse($admission->operation->wire(), $admission->created ? 201 : 200);
        $response->headers->set('Location', '/v1/provisioning-operations/'.$operationId);
        return $response;
    }

    #[Route('/v1/provisioning-operations/{operationId}', name: 'api_operation_get', methods: ['GET'], defaults: ['_api_scope' => 'provisioning:read'])]
    public function get(Request $request, string $operationId): JsonResponse
    {
        $this->noQuery($request);
        return new JsonResponse($this->operations->get($this->principal($request)->identity, $operationId)->wire());
    }

    private function principal(Request $request): ServicePrincipal
    {
        $principal = $request->attributes->get('_api_principal');
        if (!$principal instanceof ServicePrincipal) throw new ApiProblem(ErrorCode::UNAUTHENTICATED);
        return $principal;
    }

    private function noQuery(Request $request): void
    {
        if ($request->query->all() !== []) throw new ApiProblem(ErrorCode::INVALID_REQUEST);
    }
}
