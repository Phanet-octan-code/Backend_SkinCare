<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Throwable;

class GoogleAuthController extends Controller
{
    private const EXCHANGE_CACHE_PREFIX = 'google_auth_exchange:';
    private const EXCHANGE_TTL_SECONDS = 90;

    /**
     * Redirect customer to Google OAuth 2.0 account selection & consent screen.
     *
     * GET /api/auth/google/redirect
     */
    public function redirect(Request $request): RedirectResponse
    {
        $explicitFrontendOrigin = $request->query('frontend_origin');
        $frontendBaseUrl = $this->resolveFrontendBaseUrl(
            $explicitFrontendOrigin ?: $request->headers->get('origin') ?: $request->headers->get('referer'),
            is_string($explicitFrontendOrigin) && trim($explicitFrontendOrigin) !== ''
        );
        $redirectTo = $this->sanitizeRedirectPath($request->query('redirect_to'));

        if (!$this->hasValidGoogleCredentials()) {
            return $this->redirectWithError($frontendBaseUrl, 'google_not_configured', true);
        }

        // Ensure OAuth starts on the exact same host as GOOGLE_REDIRECT_URI (e.g., localhost vs 127.0.0.1)
        // so the browser reliably sends the session cookie back on /api/auth/google/callback.
        if ($canonicalHostRedirect = $this->redirectToCanonicalOAuthHostIfNeeded($request)) {
            return $canonicalHostRedirect;
        }

        $request->session()->put('google_oauth_frontend_url', $frontendBaseUrl);
        $request->session()->put('google_oauth_redirect_to', $redirectTo);

        return Socialite::driver('google')
            ->redirectUrl($this->resolveEffectiveRedirectUri($request))
            ->scopes(['openid', 'profile', 'email'])
            ->with(['prompt' => 'select_account'])
            ->redirect();
    }

    /**
     * Handle Google OAuth 2.0 callback, validate state & verified email,
     * link/create customer safely, and issue a single-use exchange code.
     *
     * GET /api/auth/google/callback
     */
    public function callback(Request $request): RedirectResponse
    {
        $frontendBaseUrl = $this->resolveFrontendBaseUrl(
            $request->session()->pull('google_oauth_frontend_url')
        );
        $redirectTo = $this->sanitizeRedirectPath(
            $request->session()->pull('google_oauth_redirect_to')
        );

        // 1. Handle user cancellation or OAuth error returned by Google
        if ($request->filled('error')) {
            $errorParam = strtolower((string) $request->query('error'));
            $mappedError = $errorParam === 'access_denied' ? 'cancelled' : 'oauth_failed';

            return $this->redirectWithError($frontendBaseUrl, $mappedError);
        }

        // 2. Reject missing authorization code before contacting Google
        if (!$request->filled('code')) {
            return $this->redirectWithError($frontendBaseUrl, 'invalid_callback');
        }

        // 3. Validate Google OAuth credentials
        if (!$this->hasValidGoogleCredentials()) {
            return $this->redirectWithError($frontendBaseUrl, 'google_not_configured');
        }

        // 4. Verify CSRF OAuth state and fetch authenticated Google user server-side
        try {
            $driver = Socialite::driver('google');
            if ($driver instanceof AbstractProvider) {
                $curlOpts = defined('CURL_IPRESOLVE_V4') ? [\CURLOPT_IPRESOLVE => \CURL_IPRESOLVE_V4] : [];
                $driver->setHttpClient(new HttpClient([
                    'connect_timeout' => 5,
                    'timeout' => 10,
                    'curl' => $curlOpts,
                ]));
            }
            $googleUser = $driver
                ->redirectUrl($this->resolveEffectiveRedirectUri($request))
                ->user();
        } catch (InvalidStateException $e) {
            Log::warning('Google OAuth rejected due to invalid or expired state.');
            return $this->redirectWithError($frontendBaseUrl, 'invalid_state');
        } catch (Throwable $e) {
            Log::warning('Google OAuth callback failed.', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);
            return $this->redirectWithError($frontendBaseUrl, 'oauth_failed');
        }

        // 5. Validate Google user identity and strictly require a verified email
        $googleId = trim((string) $googleUser->getId());
        $email = strtolower(trim((string) $googleUser->getEmail()));
        $rawUser = property_exists($googleUser, 'user') && is_array($googleUser->user)
            ? $googleUser->user
            : [];

        $emailVerified = $rawUser['email_verified'] ?? $rawUser['verified_email'] ?? null;
        $isEmailVerified = $emailVerified === true || $emailVerified === 1 || $emailVerified === 'true';

        if ($googleId === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->redirectWithError($frontendBaseUrl, 'invalid_profile');
        }

        if (!$isEmailVerified) {
            return $this->redirectWithError($frontendBaseUrl, 'unverified_email');
        }

        // 6. Safely find/link existing customer or create new customer account atomically
        $googleName = trim((string) ($googleUser->getName() ?: $googleUser->getNickname() ?: 'Google Customer'));
        $googleName = mb_substr($googleName, 0, 255) ?: 'Google Customer';
        $googleAvatar = $this->sanitizeAvatarUrl($googleUser->getAvatar());

        $outcome = $this->upsertCustomerFromGoogleProfile($googleId, $email, $googleName, $googleAvatar);

        if (isset($outcome['error'])) {
            return $this->redirectWithError($frontendBaseUrl, $outcome['error']);
        }

        /** @var Customer $customer */
        $customer = $outcome['customer'];

        // 7. Issue a short-lived, single-use opaque exchange code instead of putting tokens in the URL
        $exchangeCode = bin2hex(random_bytes(32));
        Cache::put(
            self::EXCHANGE_CACHE_PREFIX . $exchangeCode,
            [
                'customer_id' => $customer->id,
                'redirect_to' => $redirectTo,
                'is_new' => !empty($outcome['is_new']),
            ],
            now()->addSeconds(self::EXCHANGE_TTL_SECONDS)
        );

        return redirect()->away($frontendBaseUrl . '/auth/google/callback?code=' . urlencode($exchangeCode));
    }

    /**
     * Return public Google Client ID configuration for Google One Tap on the storefront.
     * Never exposes client_secret.
     *
     * GET /api/auth/google/config
     */
    public function config(): JsonResponse
    {
        $clientId = trim((string) config('services.google.client_id'));
        $placeholders = ['', 'your_google_client_id'];
        $configured = $clientId !== '' && !in_array($clientId, $placeholders, true);

        return response()->json([
            'configured' => $configured,
            'client_id' => $configured ? $clientId : null,
        ]);
    }

    /**
     * Verify a Google Identity Services (One Tap) JWT ID token server-side and issue a Sanctum session.
     *
     * POST /api/auth/google/one-tap
     */
    public function oneTap(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'credential' => ['required', 'string', 'max:4096'],
        ]);

        $clientId = trim((string) config('services.google.client_id'));
        if ($clientId === '' || $clientId === 'your_google_client_id') {
            return response()->json([
                'success' => false,
                'message' => 'Google One Tap sign-in is not configured on the server.',
            ], 503);
        }

        try {
            $tokenInfoResponse = Http::timeout(8)
                ->withOptions([
                    'curl' => defined('CURL_IPRESOLVE_V4') ? [\CURLOPT_IPRESOLVE => \CURL_IPRESOLVE_V4] : [],
                ])
                ->get('https://oauth2.googleapis.com/tokeninfo', [
                    'id_token' => trim($validated['credential']),
                ]);
        } catch (Throwable $e) {
            Log::warning('Google One Tap verification network failure.', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Could not verify Google credentials right now. Please try again.',
            ], 503);
        }

        if (!$tokenInfoResponse->successful() || !is_array($tokenInfoResponse->json())) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired Google sign-in token.',
            ], 401);
        }

        $claims = $tokenInfoResponse->json();
        $audience = trim((string) ($claims['aud'] ?? ''));
        $issuer = strtolower(trim((string) ($claims['iss'] ?? '')));
        $expiresAt = isset($claims['exp']) && is_numeric($claims['exp']) ? (int) $claims['exp'] : 0;
        $emailVerifiedRaw = $claims['email_verified'] ?? null;
        $isEmailVerified = $emailVerifiedRaw === true || $emailVerifiedRaw === 1 || $emailVerifiedRaw === 'true' || $emailVerifiedRaw === '1';

        $googleId = trim((string) ($claims['sub'] ?? ''));
        $email = strtolower(trim((string) ($claims['email'] ?? '')));

        if (
            $audience === '' || !hash_equals($clientId, $audience)
            || !in_array($issuer, ['accounts.google.com', 'https://accounts.google.com'], true)
            || $expiresAt <= time()
            || $googleId === ''
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired Google identity token.',
            ], 401);
        }

        if (!$isEmailVerified) {
            return response()->json([
                'success' => false,
                'message' => 'Your Google email address must be verified before signing in.',
            ], 403);
        }

        $googleName = trim((string) ($claims['name'] ?? $claims['given_name'] ?? 'Google Customer'));
        $googleName = mb_substr($googleName, 0, 255) ?: 'Google Customer';
        $googleAvatar = $this->sanitizeAvatarUrl(isset($claims['picture']) ? (string) $claims['picture'] : null);

        $outcome = $this->upsertCustomerFromGoogleProfile($googleId, $email, $googleName, $googleAvatar);

        if (isset($outcome['error'])) {
            $status = $outcome['error'] === 'account_conflict' ? 409 : 403;
            $message = $outcome['error'] === 'account_conflict'
                ? 'This email is already linked to another Google account.'
                : 'Your account is deactivated. Please contact store support.';

            return response()->json([
                'success' => false,
                'message' => $message,
            ], $status);
        }

        /** @var Customer $customer */
        $customer = $outcome['customer'];
        $isNew = !empty($outcome['is_new']);

        return $this->issueCustomerSessionResponse($customer, $isNew, '/account/profile');
    }

    /**
     * Find, link, or create a storefront Customer account atomically from verified Google profile claims.
     *
     * @return array{customer?: Customer, is_new?: bool, error?: string}
     */
    private function upsertCustomerFromGoogleProfile(
        string $googleId,
        string $email,
        string $googleName,
        ?string $googleAvatar
    ): array {
        return DB::transaction(function () use ($googleId, $email, $googleName, $googleAvatar) {
            $customer = Customer::where('google_id', $googleId)
                ->orWhereRaw('LOWER(email) = ?', [$email])
                ->orderByRaw('CASE WHEN google_id = ? THEN 0 ELSE 1 END', [$googleId])
                ->first();

            if ($customer) {
                if (!empty($customer->google_id) && !hash_equals((string) $customer->google_id, $googleId)) {
                    return ['error' => 'account_conflict'];
                }

                if ($customer->status !== 'active') {
                    return ['error' => 'account_inactive'];
                }

                $dirty = false;
                if (empty($customer->google_id)) {
                    $customer->google_id = $googleId;
                    $dirty = true;
                }
                if (empty($customer->email_verified_at)) {
                    $customer->email_verified_at = now();
                    $dirty = true;
                }
                if (empty($customer->auth_provider)) {
                    $customer->auth_provider = 'google';
                    $dirty = true;
                }
                if (empty($customer->avatar) && $googleAvatar !== null) {
                    $customer->avatar = $googleAvatar;
                    $dirty = true;
                }

                if ($dirty) {
                    $customer->save();
                }

                return ['customer' => $customer, 'is_new' => false];
            }

            $customer = Customer::create([
                'name' => $googleName,
                'email' => $email,
                'google_id' => $googleId,
                'auth_provider' => 'google',
                'email_verified_at' => now(),
                'avatar' => $googleAvatar,
                'password' => null,
                'membership_number' => Customer::generateUniqueMembershipNumber(),
                'membership_level' => 'Bronze',
                'status' => 'active',
            ]);

            return ['customer' => $customer, 'is_new' => true];
        });
    }

    /**
     * Issue a Sanctum storefront token response for a verified Google customer.
     */
    private function issueCustomerSessionResponse(Customer $customer, bool $isNewCustomer, string $redirectTo): JsonResponse
    {
        if ($isNewCustomer) {
            $customer->setRelation('addresses', collect([]));
            $customer->sales_total_spent_cached = 0.0;
            $customer->sales_completed_count_cached = 0;
        } else {
            $customer->loadMissing('addresses');
        }

        $token = $customer->createToken('customer_storefront_token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Signed in with Google successfully.',
            'token' => $token,
            'customer' => new CustomerResource($customer),
            'is_new' => $isNewCustomer,
            'redirect_to' => $this->sanitizeRedirectPath($redirectTo),
        ]);
    }

    /**
     * Exchange single-use Google callback code for a Laravel Sanctum customer session token.
     *
     * POST /api/auth/google/exchange
     */
    public function exchange(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
        ]);

        $cacheKey = self::EXCHANGE_CACHE_PREFIX . strtolower($validated['code']);
        $payload = Cache::pull($cacheKey);

        if (!is_array($payload) || empty($payload['customer_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'Your Google sign-in session has expired or is invalid. Please try again.',
            ], 401);
        }

        $isNewCustomer = !empty($payload['is_new']);
        $customer = $isNewCustomer
            ? Customer::find($payload['customer_id'])
            : Customer::with('addresses')->find($payload['customer_id']);

        if (!$customer) {
            return response()->json([
                'success' => false,
                'message' => 'Customer account could not be found.',
            ], 404);
        }

        if ($customer->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'Your account is deactivated. Please contact store support.',
            ], 403);
        }

        return $this->issueCustomerSessionResponse($customer, $isNewCustomer, (string) ($payload['redirect_to'] ?? '/account/profile'));
    }

    /**
     * Check whether real Google OAuth credentials are configured.
     */
    private function hasValidGoogleCredentials(): bool
    {
        $clientId = trim((string) config('services.google.client_id'));
        $clientSecret = trim((string) config('services.google.client_secret'));
        $redirect = trim((string) config('services.google.redirect'));

        if ($clientId === '' || $clientSecret === '' || $redirect === '') {
            return false;
        }

        $placeholders = ['your_google_client_id', 'your_google_client_secret'];
        if (in_array($clientId, $placeholders, true) || in_array($clientSecret, $placeholders, true)) {
            return false;
        }

        return true;
    }

    /**
     * Resolve effective OAuth callback URI, preventing a copied localhost value from breaking production.
     */
    private function resolveEffectiveRedirectUri(Request $request): string
    {
        $configured = trim((string) config('services.google.redirect'));
        $requestHost = strtolower((string) $request->getHost());
        $loopbacks = ['localhost', '127.0.0.1', '::1'];

        if ($requestHost !== '' && !in_array($requestHost, $loopbacks, true)) {
            $parsed = parse_url($configured);
            $configuredHost = strtolower((string) ($parsed['host'] ?? ''));
            if ($configured === '' || in_array($configuredHost, $loopbacks, true)) {
                $scheme = (app()->environment('production') || $request->isSecure()) ? 'https' : $request->getScheme();
                return "{$scheme}://{$request->getHttpHost()}/api/auth/google/callback";
            }
        }

        return $configured;
    }

    /**
     * Normalize localhost/127.0.0.1 loopback mismatch so session cookies always match callback host.
     */
    private function redirectToCanonicalOAuthHostIfNeeded(Request $request): ?RedirectResponse
    {
        $callbackUrl = (string) config('services.google.redirect');
        $callbackParts = parse_url($callbackUrl);
        $callbackHost = strtolower((string) ($callbackParts['host'] ?? ''));
        $requestHost = strtolower((string) $request->getHost());

        $loopbacks = ['localhost', '127.0.0.1'];
        if (
            app()->environment('local')
            && $callbackHost !== ''
            && $requestHost !== $callbackHost
            && in_array($requestHost, $loopbacks, true)
            && in_array($callbackHost, $loopbacks, true)
        ) {
            $scheme = $callbackParts['scheme'] ?? $request->getScheme();
            $port = $callbackParts['port'] ?? $request->getPort();
            $portPart = $port ? ':' . $port : '';
            $queryString = $request->getQueryString();
            $targetUrl = "{$scheme}://{$callbackHost}{$portPart}" . $request->getPathInfo() . ($queryString ? "?{$queryString}" : '');

            return redirect()->away($targetUrl);
        }

        return null;
    }

    /**
     * Validate and resolve the frontend base URL against an explicit origin allowlist.
     */
    private function resolveFrontendBaseUrl(?string $candidate, bool $allowCandidatePath = false): string
    {
        $configuredFrontendUrl = trim((string) config('services.google.frontend_url', 'http://localhost:5173/Frontend_SkinCare_Ecommerce'));
        $configuredFrontendUrl = preg_replace('/^ttps:\/\//i', 'https://', $configuredFrontendUrl) ?? $configuredFrontendUrl;
        $configuredFrontendUrl = preg_replace('/^ttp:\/\//i', 'http://', $configuredFrontendUrl) ?? $configuredFrontendUrl;
        $configuredFrontendUrl = rtrim($configuredFrontendUrl, '/');

        if (app()->environment('production')) {
            $host = strtolower((string) parse_url($configuredFrontendUrl, PHP_URL_HOST));
            if ($configuredFrontendUrl === '' || in_array($host, ['', 'localhost', '127.0.0.1'], true)) {
                $configuredFrontendUrl = 'https://phanet-octan-code.github.io/Frontend_SkinCare_Ecommerce';
            }
        }

        $configuredParts = parse_url($configuredFrontendUrl);
        $configuredOrigin = ($configuredParts['scheme'] ?? 'http') . '://' . ($configuredParts['host'] ?? 'localhost')
            . (isset($configuredParts['port']) ? ':' . $configuredParts['port'] : '');
        $configuredPath = rtrim((string) ($configuredParts['path'] ?? ''), '/');

        $allowedOrigins = config('services.google.allowed_frontend_origins', []);
        if (!is_array($allowedOrigins)) {
            $allowedOrigins = [];
        }
        $allowedOrigins[] = $configuredOrigin;
        $allowedOrigins = array_values(array_unique(array_map(fn ($o) => rtrim(strtolower((string) $o), '/'), array_filter($allowedOrigins))));

        if (is_string($candidate) && trim($candidate) !== '') {
            $parts = parse_url(trim($candidate));
            if (isset($parts['scheme'], $parts['host']) && in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
                $candidateOrigin = strtolower($parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
                if (in_array($candidateOrigin, $allowedOrigins, true)) {
                    $candidatePath = $allowCandidatePath ? rtrim((string) ($parts['path'] ?? ''), '/') : '';
                    $resolvedPath = $configuredPath !== '' ? $configuredPath : $candidatePath;
                    return $candidateOrigin . $resolvedPath;
                }
            }
        }

        return $configuredFrontendUrl;
    }

    /**
     * Enforce safe relative internal redirect destinations (blocks open redirects).
     */
    private function sanitizeRedirectPath(?string $path): string
    {
        $default = '/account/profile';
        if (!is_string($path)) {
            return $default;
        }

        $trimmed = trim($path);
        if (
            $trimmed === ''
            || strlen($trimmed) > 255
            || !str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, '//')
            || str_contains($trimmed, '\\')
            || str_contains($trimmed, '://')
            || preg_match('/[\r\n\0]/', $trimmed)
        ) {
            return $default;
        }

        return $trimmed;
    }

    /**
     * Validate Google avatar URL so only safe HTTP(S) URLs are stored.
     */
    private function sanitizeAvatarUrl(?string $avatar): ?string
    {
        if (!is_string($avatar)) {
            return null;
        }

        $trimmed = trim($avatar);
        if ($trimmed === '' || strlen($trimmed) > 1000) {
            return null;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        if (!in_array($scheme, ['https', 'http'], true) || !filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return null;
        }

        return $trimmed;
    }

    /**
     * Redirect safely back to the React application with an error code.
     */
    private function redirectWithError(string $frontendBaseUrl, string $errorCode, bool $toLoginPage = false): RedirectResponse
    {
        $target = $toLoginPage
            ? $frontendBaseUrl . '/login?oauth_error=' . urlencode($errorCode)
            : $frontendBaseUrl . '/auth/google/callback?error=' . urlencode($errorCode);

        return redirect()->away($target);
    }
}
