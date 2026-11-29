<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * En-têtes HTTP défensifs (anti-clickjacking, MIME sniffing, CSP de base).
 */
class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -1024]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $response = $event->getResponse();
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'SAMEORIGIN');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('X-XSS-Protection', '0');

        if (!$headers->has('Content-Security-Policy')) {
            $nonce = $event->getRequest()->attributes->get('csp_nonce', '');
            $nonceDirective = $nonce ? " 'nonce-{$nonce}'" : " 'unsafe-inline'";
            $headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                "base-uri 'self'",
                "form-action 'self'",
                "frame-ancestors 'self'",
                "object-src 'none'",
                "script-src 'self'{$nonceDirective} https://cdn.jsdelivr.net",
                "style-src 'self' https://cdn.jsdelivr.net https://fonts.googleapis.com",
                "style-src-elem 'self'{$nonceDirective} https://cdn.jsdelivr.net https://fonts.googleapis.com",
                "style-src-attr 'unsafe-inline'",
                "font-src 'self' https://cdn.jsdelivr.net https://fonts.gstatic.com",
                "img-src 'self' data: blob:",
                "connect-src 'self'",
                "upgrade-insecure-requests",
            ]));
        }

        $request = $event->getRequest();
        if ($request->isSecure() && !$headers->has('Strict-Transport-Security')) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        }
    }
}
