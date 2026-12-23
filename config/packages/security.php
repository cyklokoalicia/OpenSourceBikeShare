<?php

declare(strict_types=1);

use BikeShare\App\Security\ApiAccessDeniedHandler;
use BikeShare\App\Security\ApiV1Authenticator;
use BikeShare\App\Security\LoginRateLimiter;
use BikeShare\App\Security\WebAccessDeniedHandler;
use BikeShare\App\Security\TokenProvider;
use BikeShare\App\Security\UserConfirmedEmailChecker;
use BikeShare\App\Security\UserProvider;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Config\SecurityConfig;

return function (SecurityConfig $security) {

    $security->enableAuthenticatorManager(true);

    $security->roleHierarchy('ROLE_USER', ['ROLE_NEWBIE']);
    $security->roleHierarchy('ROLE_ADMIN', ['ROLE_USER']);
    $security->roleHierarchy('ROLE_SUPER_ADMIN', ['ROLE_ADMIN']);

    $security
        ->passwordHasher(PasswordAuthenticatedUserInterface::class)
        ->algorithm('auto')
        ->migrateFrom(['legacy_sha512']);

    $security
        ->passwordHasher('legacy_sha512')
        ->algorithm('sha512')
        ->encodeAsBase64(false)
        ->iterations(1);

    $security
        ->provider('app_user_provider')
        ->id(UserProvider::class);

    $security
        ->firewall('dev')
        ->pattern('^/(_(profiler|wdt)|css|images|js)/')
        ->security(false);

    $apiFirewall = $security->firewall('api_v1');
    $apiFirewall
        ->provider('app_user_provider')
        ->security(true)
        ->pattern('^/api/v1')
        ->context('main')
        ->userChecker(UserConfirmedEmailChecker::class)
        ->accessDeniedHandler(ApiAccessDeniedHandler::class)
        ->entryPoint(ApiV1Authenticator::class);
    $apiFirewall
        ->customAuthenticators([ApiV1Authenticator::class]);

    $mainFirewall = $security->firewall('main');
    $mainFirewall
        ->provider('app_user_provider')
        ->formLogin()
        ->usernameParameter('number')
        ->passwordParameter('password')
        ->loginPath('login')
        ->checkPath('login');
    $mainFirewall
        ->loginThrottling()
        ->limiter(LoginRateLimiter::class);
    $mainFirewall
        ->logout()
        ->path('logout')
        ->target('/');
    $mainFirewall
        ->rememberMe()
        ->secret('%kernel.secret%')
        ->lifetime(604800) // 1 week in seconds
        ->tokenProvider(
            [
                'service' => TokenProvider::class,
            ]
        );
    $mainFirewall
        ->pattern('^/')
        ->userChecker(UserConfirmedEmailChecker::class);
    $mainFirewall
        ->accessDeniedHandler(WebAccessDeniedHandler::class);

    // access_control stops at the first match, so the narrower rule must come first
    $security->accessControl()
        ->path('^/admin/qrCodeGenerator')
        ->roles(['ROLE_SUPER_ADMIN']);

    $security->accessControl()
        ->path('^/admin')
        ->roles(['ROLE_ADMIN']);

    $security
        ->accessControl()
        ->path('^/api/v1/auth/(token|refresh|logout|register|cities|messenger-chats)$')
        ->roles(['PUBLIC_ACCESS']);
    $security
        ->accessControl()
        ->path('^/api/v1/user/phone-confirm/')
        ->roles(['ROLE_NEWBIE']);
    $security
        ->accessControl()
        ->path('^/api/v1/admin')
        ->roles(['ROLE_ADMIN']);
    $security
        ->accessControl()
        ->path('^/api/v1')
        ->roles(['ROLE_USER']);
    $security
        ->accessControl()
        ->path('^/login$')
        ->roles(['PUBLIC_ACCESS']);
    $security
        ->accessControl()
        ->path('^/(sms/)?receive.php$')
        ->roles(['PUBLIC_ACCESS']);
    $security
        ->accessControl()
        ->path('^/register(.php)?$')
        ->roles(['PUBLIC_ACCESS']);
    $security
        ->accessControl()
        ->path('^/user/confirm/email(/\w*)?$')
        ->roles(['PUBLIC_ACCESS']);
    $security
        ->accessControl()
        ->path('^/resetPassword(/[0-9a-f]{64})?$')
        ->roles(['PUBLIC_ACCESS']);
    $security
        ->accessControl()
        ->path('^/js/translations.json')
        ->roles(['PUBLIC_ACCESS']);
    $security
        ->accessControl()
        ->path('^/gbfs\.json$')
        ->roles(['PUBLIC_ACCESS']);
    $security
        ->accessControl()
        ->path('^/gbfs/')
        ->roles(['PUBLIC_ACCESS']);
    $security
        ->accessControl()
        ->path('^/\.well-known/assetlinks\.json$')
        ->roles(['PUBLIC_ACCESS']);
    $security
        ->accessControl()
        ->path('^/switchLanguage')
        ->roles(['PUBLIC_ACCESS']);
    $security
        ->accessControl()
        ->path('^/user/confirm/phone(/\w*)?$')
        ->roles(['ROLE_NEWBIE']);
    $security
        ->accessControl()
        ->path('^/logout$')
        ->roles(['ROLE_NEWBIE']);
    $security
        ->accessControl()
        ->path('^/')
        ->roles(['ROLE_USER']);
};
