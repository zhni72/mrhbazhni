<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Http;
use Mrhbazhni\ToursApi\Domain\{ApiProblem,Command,ErrorCode,WpFactsConflict,WpTourFactsSnapshot};
use Mrhbazhni\ToursApi\Infrastructure\WpTourFactsRepository;
use Mrhbazhni\ToursApi\Security\ServicePrincipal;
use Symfony\Component\HttpFoundation\{JsonResponse,Request};
use Symfony\Component\Routing\Attribute\Route;

final class WpTourFactsController
{
    public function __construct(private WpTourFactsRepository $facts) {}
    #[Route('/internal/v1/wp-tour-facts/{tourId}',name:'internal_wp_tour_facts',methods:['PUT'],defaults:['_api_scope'=>'wp-facts:write'])]
    public function put(Request $request,string $tourId): JsonResponse
    {
        Command::assertTourId($tourId);
        if($request->query->all()!==[] || strlen($request->getContent())>8192 || strtolower(trim(explode(';',$request->headers->get('Content-Type',''),2)[0]))!=='application/json') throw new ApiProblem(ErrorCode::INVALID_REQUEST);
        try {$body=json_decode($request->getContent(),true,16,JSON_THROW_ON_ERROR);}catch(\Throwable){throw new ApiProblem(ErrorCode::INVALID_REQUEST);}
        $snapshot=WpTourFactsSnapshot::fromArray($body);
        if($snapshot->payload['tour_id']!==$tourId)throw new ApiProblem(ErrorCode::INVALID_REQUEST);
        $principal=$request->attributes->get('_api_principal');if(!$principal instanceof ServicePrincipal)throw new ApiProblem(ErrorCode::UNAUTHENTICATED);
        try {return new JsonResponse($this->facts->accept($principal->identity,$snapshot));}
        catch(WpFactsConflict){return new JsonResponse(['error'=>['code'=>'WP_FACTS_CONFLICT']],409);}
    }
}
