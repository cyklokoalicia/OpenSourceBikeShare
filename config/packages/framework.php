<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Config\FrameworkConfig;

return static function (
    FrameworkConfig $framework,
    ContainerConfigurator $container
): void {
    $framework->phpErrors()
        ->throw(false);

    $framework->session()
        ->enabled(true)
        ->handlerId(null)
        ->cookieSecure('auto')
        ->cookieSamesite(Cookie::SAMESITE_LAX)
        ->storageFactoryId('session.storage.factory.native');

    $framework->router()->utf8(true);

    $framework->secret('%env(APP_SECRET)%');

    // Absolute links in mails (password reset, e-mail confirmation) take their host from the request.
    // A host regex here rejects requests for any other host, so a forged Host header cannot redirect those links.
    $framework->trustedHosts(['%env(TRUSTED_HOSTS)%']);
    // Empty by default: any host is accepted, as before the variable existed.
    $container->parameters()->set('env(TRUSTED_HOSTS)', '');

    // Behind a reverse proxy the client address comes from X-Forwarded-For, but only if the request arrives from
    // one of these proxies: login and password reset limits are per client address, so it must not be forgeable.
    $framework->trustedProxies('%env(TRUSTED_PROXIES)%');
    $framework->trustedHeaders(['x-forwarded-for', 'x-forwarded-proto']);
    // Empty by default: no proxy is trusted.
    $container->parameters()->set('env(TRUSTED_PROXIES)', '');

    $cache = $framework->cache();

    $cache->pool('cache.static')
        ->adapters(['cache.adapter.array'])
        ->defaultLifetime(180)
        ->public(true);

    // Persistent (cross-request) pool used to throttle reconfirmation emails: the email
    // checker runs on every authenticated request, so the listener writes a per-user marker
    // here and skips re-sending while it lives. Filesystem-backed; default lifetime = window.
    $cache->pool('cache.reconfirmation_throttle')
        ->adapters(['cache.adapter.filesystem'])
        ->defaultLifetime(900)
        ->public(true);

    // Password reset requests: per client IP against bulk abuse, per phone number against mail flooding one user.
    // No lock: a race lets a request or two past the limit, which is fine here and spares the Lock component.
    $framework->rateLimiter()
        ->limiter('password_reset_ip')
        ->policy('sliding_window')
        ->lockFactory(null)
        ->limit(10)
        ->interval('1 hour');
    $framework->rateLimiter()
        ->limiter('password_reset_number')
        ->policy('fixed_window')
        ->lockFactory(null)
        ->limit(3)
        ->interval('1 hour');

    // Failed logins, shared by the web form and the API (see LoginRateLimiter): per phone number and IP against
    // guessing one password, per IP against trying many numbers. No lock on purpose: a burst of parallel requests
    // can get a few extra tries. cache:clear resets both limits.
    $framework->rateLimiter()
        ->limiter('login_number')
        ->policy('fixed_window')
        ->lockFactory(null)
        ->limit(10)
        ->interval('15 minutes');
    $framework->rateLimiter()
        ->limiter('login_ip')
        ->policy('fixed_window')
        ->lockFactory(null)
        ->limit(100)
        ->interval('15 minutes');

    $framework
        ->defaultLocale('en')
        ->enabledLocales(['en', 'sk', 'cs', 'de', 'uk'])
        ->translator()
        ->defaultPath('%kernel.project_dir%/translations')
        ->fallbacks(['en']);
};
