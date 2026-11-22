<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Controller\OpsRbacAdminController;
use App\Security\Mfa\OpsMfaPage;
use App\Security\Rbac\OpsRbacAdminReadRepository;
use App\Tests\Fixtures\RbacMutationFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Yaml\Yaml;
use Twig\{Environment, Loader\ArrayLoader};

final class RbacAdminConfigurationTest extends TestCase
{
    public function testNarrowTechnicalBoundaryPrecedesCatchAll(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/security.yaml');
        $rules = $config['security']['access_control'];
        $rule = $rules[count($rules) - 2];
        self::assertSame('^/admin/security/rbac(?:/|$)', $rule['path']);
        self::assertSame('ROLE_OPS_USER', $rule['roles']);
        self::assertSame(['GET', 'HEAD', 'POST'], $rule['methods']);
        self::assertSame('^/', $rules[count($rules) - 1]['path']);
        self::assertSame('ROLE_OPS_MFA_COMPLETE', $rules[count($rules) - 1]['roles']);
        self::assertSame(14, count($rules));
    }

    public function testPermissionIsCheckedBeforeIdentityEnumeration(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('fetchAllAssociative');
        [$mutations] = RbacMutationFixture::context($db);
        $authorization = $this->createMock(AuthorizationCheckerInterface::class);
        $authorization->expects(self::once())->method('isGranted')->with('OPS_PERMISSION_IDENTITIES_VIEW', null)->willReturn(false);
        $container = new Container();
        $container->set('security.authorization_checker', $authorization);
        $controller = new OpsRbacAdminController(new OpsRbacAdminReadRepository($db), $mutations,
            $this->createStub(CsrfTokenManagerInterface::class), new OpsMfaPage(new Environment(new ArrayLoader())));
        $controller->setContainer($container);
        $this->expectException(AccessDeniedException::class);
        $controller->index(Request::create('/admin/security/rbac'));
    }

    public function testOnlyThreeControllerRoutesAndNoRawTemplateOutput(): void
    {
        $class = new \ReflectionClass(OpsRbacAdminController::class);
        $routes = [];
        foreach ($class->getMethods() as $method) {
            foreach ($method->getAttributes(Route::class) as $attribute) {
                $route = $attribute->newInstance();
                $routes[$route->getName()] = $route->getMethods();
            }
        }
        self::assertSame(['ops_rbac_admin' => ['GET'], 'ops_rbac_assign' => ['POST'], 'ops_rbac_revoke' => ['POST']], $routes);
        $template = file_get_contents(dirname(__DIR__, 2).'/templates/admin/security/rbac.html.twig');
        self::assertStringNotContainsString('|raw', $template);
        self::assertStringNotContainsString('<script', $template);
        self::assertStringNotContainsString('password', $template);
    }
}
