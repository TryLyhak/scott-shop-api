<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// Chooses the language of the API's messages from the Accept-Language header.
// The Angular app sends "en" or "km". Anything else (or no header) gives English.
class SetLocale
{
    // The languages we have translations for (lang/en and lang/km)
    public const SUPPORTED = ['en', 'km'];

    public const FALLBACK = 'en';

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $this->localeFrom($request);
        app()->setLocale($locale);

        $response = $next($request);

        // Tells the browser which language the answer is in
        $response->headers->set('Content-Language', $locale);

        return $response;
    }

    private function localeFrom(Request $request): string
    {
        // getLanguages() reads e.g. "km-KH,km;q=0.9,en;q=0.8" and sorts it by preference: km_KH, km, en
        foreach ($request->getLanguages() as $language) {
            // "km_KH" -> "km"
            $code = strtolower(explode('_', $language)[0]);

            if (in_array($code, self::SUPPORTED, true)) {
                return $code;
            }
        }

        return self::FALLBACK;
    }
}
