<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Http;

use Mrhbazhni\ToursApi\Domain\{ApiProblem, ErrorCode};
use Mrhbazhni\ToursApi\Security\ServiceAuthenticator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\{Event\ExceptionEvent, Event\RequestEvent, Event\ResponseEvent, KernelEvents};

final class ApiSubscriber implements EventSubscriberInterface
{
    public function __construct(private ServiceAuthenticator $authenticator) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['authenticate', 16],
            KernelEvents::EXCEPTION => ['exception', 256], KernelEvents::RESPONSE => ['headers', -16]];
    }

    public function authenticate(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $request = $event->getRequest();
        $scope = $request->attributes->get('_api_scope');
        if (!is_string($scope)) throw new ApiProblem(ErrorCode::INVALID_REQUEST);
        if (!$request->isSecure()) throw new ApiProblem(ErrorCode::FORBIDDEN);
        $principal = $this->authenticator->authenticate($request->headers->get('Authorization', ''));
        if (!$principal->allows($scope)) throw new ApiProblem(ErrorCode::FORBIDDEN);
        $request->attributes->set('_api_principal', $principal);
    }

    public function exception(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        $reason = $error instanceof ApiProblem ? $error->reason : ErrorCode::BACKEND_UNAVAILABLE;
        if ($error instanceof \Symfony\Component\HttpKernel\Exception\NotFoundHttpException) $reason = ErrorCode::OPERATION_NOT_FOUND;
        if ($error instanceof \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException) $reason = ErrorCode::INVALID_REQUEST;
        $body = ['error' => ['code' => $reason->value]];
        if ($error instanceof ApiProblem && $error->operation !== null) $body['operation'] = $error->operation->wire();
        $response = new JsonResponse($body, $reason->status());
        if ($reason === ErrorCode::UNAUTHENTICATED) $response->headers->set('WWW-Authenticate', 'Bearer');
        $event->setResponse($response);
        $event->stopPropagation();
    }

    public function headers(ResponseEvent $event): void
    {
        $event->getResponse()->headers->set('Cache-Control', 'private, no-store');
        $event->getResponse()->headers->set('Vary', 'Authorization');
        $event->getResponse()->headers->set('X-Content-Type-Options', 'nosniff');
    }
}
