<?php

namespace App\Http\Responses;

use App\Services\PublicJourneyContinuation;
use App\Services\AnalyticsTracker;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

class LoginResponse implements LoginResponseContract
{
    public function toResponse($request)
    {
        if (! $request->wantsJson() && ($oidcReturn = \App\Services\Identity\OidcContinuation::pull($request)) !== null) {
            return redirect()->to($oidcReturn);
        }

        $identityIntended = $request->session()->get('url.intended');
        $identityPath = is_string($identityIntended) ? parse_url($identityIntended, PHP_URL_PATH) : null;
        if (! $request->wantsJson() && is_string($identityPath)
            && preg_match('~^/identity/club/link/[a-f0-9-]{36}$~D', $identityPath)) {
            $request->session()->forget('url.intended');

            return redirect()->to($identityPath);
        }

        if (!$request->wantsJson() && ($purchaseReturn = app(\App\Services\PaidAccount::class)->pullReturn($request))) {
            $request->session()->forget('url.intended');
            return redirect($purchaseReturn);
        }
        app(\App\Services\AttributionService::class)->consumeExistingLogin($request->user(), $request);
        if (! $request->wantsJson() && ($digitalReturn = app(\App\Services\DigitalGuestCheckout::class)->pullAuthReturn($request))) {
            $request->session()->forget('url.intended');
            return redirect()->to($digitalReturn);
        }

        $partnerReturn = \App\Http\Controllers\PartnerPublicController::consumeReturn($request);

        if ($request->session()->pull('partner_login')) {
            $partners = $request->user()?->partners()->orderBy('name')->get(['partners.id', 'partners.slug']);
            if ($partners === null || $partners->isEmpty()) {
                auth()->logout();

                return redirect()->route('partner.login')->with('status', 'Tu cuenta no tiene acceso al Portal Partner.');
            }

            return redirect()->to($this->intendedOrFallback($request, $partners->count() === 1
                ? route('partner.portal.show', $partners->first())
                : route('partner.index'), true));
        }

        if (! $request->wantsJson()) {
            $continuation = app(PublicJourneyContinuation::class);
            $intent = $continuation->consume();
            if ($intent !== null && ($destination = $continuation->afterAuthentication($request, $intent)) !== null) {
                $request->session()->forget('url.intended');

                try {
                    app(AnalyticsTracker::class)->journeyAuthReturned($intent, 'login');
                } catch (\Throwable) {
                    \Illuminate\Support\Facades\Log::warning('Journey auth return analytics failed.', ['method' => 'login']);
                }

                return redirect()->to($destination);
            }
        }

        if ($partnerReturn && ! $request->wantsJson()) return redirect()->to($partnerReturn);

        return $request->wantsJson()
            ? response()->noContent()
            : redirect()->to($this->intendedOrFallback($request, $this->homePath($request)));
    }

    private function intendedOrFallback(Request $request, string $fallback, bool $partnerOnly = false): string
    {
        $intended = $request->session()->pull('url.intended');
        if (! is_string($intended) || ! $this->canAccessIntended($request, $intended, $partnerOnly)) {
            return $fallback;
        }

        return $intended;
    }

    private function canAccessIntended(Request $request, string $intended, bool $partnerOnly): bool
    {
        $path = parse_url($intended, PHP_URL_PATH);
        if (! is_string($path) || ! Str::startsWith($path, '/')) {
            return false;
        }

        $user = $request->user();
        if ($partnerOnly) {
            if (! Str::startsWith($path, '/partner')) {
                return false;
            }
            $slug = Str::after($path, '/partner/');

            return $slug === $path || $slug === '' || ! Str::contains($slug, '/') || $user->partners()->where('slug', Str::before($slug, '/'))->exists();
        }

        if ($path === '/regalos-digitales/continuar'
            && (! parse_url($intended, PHP_URL_HOST) || parse_url($intended, PHP_URL_HOST) === $request->getHost())
            && app(\App\Services\DigitalGifts::class)->invitation($request)) return true;

        if (preg_match('#^/productos-digitales/[a-zA-Z0-9_-]+/comprar$#D', $path) === 1
            && (! parse_url($intended, PHP_URL_HOST) || parse_url($intended, PHP_URL_HOST) === $request->getHost())) {
            return true;
        }

        if ($path === '/admin' || Str::startsWith($path, '/admin/')) {
            return (bool) $user?->is_admin;
        }
        if (in_array($path, ['/mi-jakawi', '/membresia'], true)) {
            return ! $user?->isPartnerOnly();
        }
        if (Str::startsWith($path, '/partner')) {
            return $user?->partners()->exists() && $this->canAccessIntended($request, $intended, true);
        }

        return false;
    }

    private function homePath(Request $request): string
    {
        $user = $request->user();

        if ($user?->is_admin) {
            return '/admin';
        }

        if ($user?->partners()->where('status', 'published')->exists()) {
            return '/partner';
        }

        return $user ? '/mi-jakawi' : '/';
    }
}
