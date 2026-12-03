<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Models\Channel;
use App\Helpers\SallaPhoneHelper;
use App\Exceptions\SallaOrderValidationException;
use App\Support\OrderFlowLog;

class SallaService
{
    protected string $apiBaseUrl;
    protected string $clientId;
    protected string $clientSecret;
    protected string $redirectUri;

    protected function isConfigured(): bool
    {
        return !empty($this->clientId) && !empty($this->clientSecret);
    }

    public function __construct()
    {
        // Salla REST API base — all merchant/store endpoints live here
        $this->apiBaseUrl = 'https://api.salla.dev/admin/v2';
        $this->clientId = config('services.salla.client_id', env('SALLA_CLIENT_ID', ''));
        $this->clientSecret = config('services.salla.client_secret', env('SALLA_CLIENT_SECRET', ''));
        $this->redirectUri = config('services.salla.redirect_uri', env('SALLA_REDIRECT_URI', env('APP_URL') . '/api/channels/callback/salla'));

        if (empty($this->clientId) || empty($this->clientSecret)) {
            Log::error('Salla credentials not configured', [
                'client_id_set'     => !empty($this->clientId),
                'client_secret_set' => !empty($this->clientSecret),
            ]);
        }
    }

    /**
     * Generate Salla OAuth authorization URL.
     * offline_access is mandatory to receive a refresh_token in Custom Mode.
     */
    public function getAuthorizationUrl(string $state): string
    {
        if (!$this->isConfigured()) {
            throw new \Exception('Salla credentials are not configured');
        }

        $clientId    = config('services.salla.client_id', $this->clientId);
        $redirectUri = config('services.salla.redirect_uri', $this->redirectUri);

        $params = [
            'client_id'     => $clientId,
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            'scope'         => 'offline_access settings.read orders.read_write customers.read_write products.read metadata.read',
            'state'         => $state,
        ];

        return 'https://accounts.salla.sa/oauth2/auth?' . http_build_query($params);
    }

    /**
     * Exchange authorization code for access token.
     */
    public function exchangeCodeForToken(string $code): array
    {
        $response = Http::asForm()->post('https://accounts.salla.sa/oauth2/token', [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri'  => $this->redirectUri,
            'code'          => $code,
            'grant_type'    => 'authorization_code',
        ]);

        if (!$response->successful()) {
            Log::error('Salla token exchange failed', [
                'status' => $response->status(),
            ]);
            throw new \Exception('Failed to exchange authorization code for token');
        }

        $tokenData = $response->json();

        Log::info('[SALLA OAuth Token Response]', [
            'status'         => $response->status(),
            'granted_scopes' => $tokenData['scope'] ?? 'none',
        ]);

        return $tokenData;
    }

    /**
     * Get authorized user / merchant info from Salla OAuth endpoint.
     *
     * Correct endpoint: GET https://accounts.salla.sa/oauth2/user/info
     * Returns: { id, name, email, mobile, merchant: { id, ... } }
     */
    public function getUserInfo(string $accessToken): array
    {
        $response = Http::withToken($accessToken)
            ->accept('application/json')
            ->get('https://accounts.salla.sa/oauth2/user/info');

        if (!$response->successful()) {
            Log::error('Salla getUserInfo failed', [
                'status' => $response->status(),
            ]);
            throw new \Exception('Failed to get Salla user info: ' . $response->status());
        }

        $data = $response->json();

        // Response shape: { "status": 200, "data": { "id": ..., "merchant": { ... } } }
        return $data['data'] ?? $data;
    }

    /**
     * Refresh access token using refresh token.
     */
    public function refreshAccessToken(string $refreshToken): array
    {
        $response = Http::asForm()->post('https://accounts.salla.sa/oauth2/token', [
            'client_id'     => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $refreshToken,
            'grant_type'    => 'refresh_token',
        ]);

        if (!$response->successful()) {
            Log::error('Salla token refresh failed', [
                'status' => $response->status(),
            ]);
            throw new \Exception('Failed to refresh access token');
        }

        return $response->json();
    }

    /**
     * Make an authenticated REST call to the Salla Admin API v2.
     * Token-agnostic version (raw access token string, no refresh logic).
     */
    protected function apiCall(string $method, string $endpoint, array $data = [], string $accessToken = ''): array
    {
        $url     = $this->apiBaseUrl . $endpoint;
        $request = Http::withToken($accessToken)
            ->accept('application/json')
            ->connectTimeout(10)
            ->timeout(30);

        $response = strtoupper($method) === 'GET'
            ? $request->get($url, $data)
            : $request->{strtolower($method)}($url, $data);

        if (!$response->successful()) {
            $providerBody = $response->json();
            $providerMessage = is_array($providerBody)
                ? (data_get($providerBody, 'error.message') ?? data_get($providerBody, 'message') ?? data_get($providerBody, 'error_description'))
                : null;
            $safeMessage = is_string($providerMessage)
                ? $this->sanitizeProviderErrorMessage($providerMessage, $data, $accessToken)
                : null;
            $providerCode = is_array($providerBody)
                ? (data_get($providerBody, 'error.code') ?? data_get($providerBody, 'code'))
                : null;
            if (is_array($providerCode)) {
                $providerCode = null;
            }
            $providerFields = is_array($providerBody)
                ? (data_get($providerBody, 'fields') ?? data_get($providerBody, 'error.fields') ?? data_get($providerBody, 'errors') ?? data_get($providerBody, 'data.errors') ?? [])
                : [];
            $providerFieldNames = is_array($providerFields)
                ? array_slice(array_values(array_filter(array_map(
                    static fn ($field) => preg_match('/^[A-Za-z0-9_.\[\]-]{1,100}$/', (string) $field) ? (string) $field : null,
                    array_keys($providerFields)
                ))), 0, 30)
                : [];
            Log::error("Salla API call failed: {$method} {$url}", [
                'status' => $response->status(),
                'provider_code' => is_scalar($providerCode) ? mb_substr((string) $providerCode, 0, 100) : null,
                'provider_message' => $safeMessage,
                'provider_field_names' => $providerFieldNames,
            ]);

            if ($response->status() === 429) {
                $retryAfter = $response->header('Retry-After', 60);
                throw new \Exception("Rate limited. Retry after {$retryAfter} seconds");
            }

            if ($response->status() === 401) {
                $responseBody = $response->body();

                if ($this->isMissingScopeError($responseBody)) {
                    throw new \Exception('Salla API scope missing');
                }

                throw new \Exception('Access token expired');
            }

            if ($response->status() === 422) {
                // Salla's field-validation errors are authoritative on what a
                // given store/shipping method actually requires. Surface them
                // as structured data instead of a generic failure so a missing
                // ship_to field can be requested from the customer precisely.
                $validationFields = $response->json('fields')
                    ?? $response->json('error.fields')
                    ?? $response->json('errors')
                    ?? $response->json('data.errors')
                    ?? [];
                throw new SallaOrderValidationException(
                    "API call failed: 422",
                    is_array($validationFields) ? $validationFields : []
                );
            }

            throw new \Exception("API call failed: {$response->status()}");
        }

        return $response->json();
    }

    /**
     * Bug 4 fix: Channel-aware API call that automatically refreshes token on 401.
     * On successful refresh, updates the Channel model with new tokens.
     * If refresh also fails, marks channel status = 'token_expired' so the dashboard shows it.
     */
    protected function apiCallForChannel(Channel $channel, string $method, string $endpoint, array $data = []): array
    {
        $accessToken = $channel->access_token;
        $url         = $this->apiBaseUrl . $endpoint;

        try {
            return $this->apiCall($method, $endpoint, $data, $accessToken);
        } catch (\Exception $e) {
            if ($this->isMissingScopeError($e->getMessage())) {
                Log::error('Salla API request denied because the connected store is missing a required scope; reconnect required', [
                    'channel_id' => $channel->id,
                    'endpoint' => $endpoint,
                    'exception_type' => get_class($e),
                ]);

                // Refreshing a token cannot add scopes that were not granted during OAuth.
                // Keep the channel connected so the dashboard does not misreport this as expiry.
                throw $e;
            }

            // If token expired, try to refresh once
            if (str_contains($e->getMessage(), 'Access token expired') || str_contains($e->getMessage(), '401')) {
                $refreshToken = $channel->refresh_token;

                if (!$refreshToken) {
                    Log::error('Salla: token expired but no refresh_token stored — marking channel as token_expired', [
                        'channel_id' => $channel->id,
                    ]);
                    $channel->update(['status' => 'token_expired']);
                    throw new \Exception("Salla token expired and no refresh token available for channel {$channel->id}");
                }

                try {
                    Log::info('Salla: attempting token refresh', ['channel_id' => $channel->id]);
                    $newTokens = $this->refreshAccessToken($refreshToken);

                    // Update the channel with new tokens
                    $channel->access_token  = $newTokens['access_token'];
                    $channel->refresh_token = $newTokens['refresh_token'] ?? $refreshToken;
                    if (!empty($newTokens['expires_in'])) {
                        $channel->token_expires_at = now()->addSeconds($newTokens['expires_in']);
                    }
                    $channel->save();

                    Log::info('Salla: token refreshed successfully', ['channel_id' => $channel->id]);

                    // Retry the original request once with the new token
                    return $this->apiCall($method, $endpoint, $data, $channel->access_token);

                } catch (\Exception $refreshEx) {
                    if ($this->isMissingScopeError($refreshEx->getMessage())) {
                        Log::error('Salla API request still denied after token refresh because the store is missing a required scope; reconnect required', [
                            'channel_id' => $channel->id,
                            'endpoint' => $endpoint,
                            'exception_type' => get_class($refreshEx),
                        ]);

                        // The token refresh succeeded, but its grant still lacks the needed scope.
                        // Preserve the refreshed credentials and connected status.
                        throw $refreshEx;
                    }

                    Log::error('Salla: token refresh failed — marking channel as token_expired', [
                        'channel_id' => $channel->id,
                        'exception_type' => get_class($refreshEx),
                    ]);
                    $channel->update(['status' => 'token_expired']);
                    throw new \Exception("Salla token refresh failed for channel {$channel->id}: " . $refreshEx->getMessage());
                }
            }

            throw $e;
        }
    }

    /** Fetch shared Salla country metadata with this store's authenticated token. */
    public function getCountriesForChannel(Channel $channel): array
    {
        return $this->apiCallForChannel($channel, 'GET', '/countries');
    }

    /** Fetch one page of a Salla country city catalog (the API currently caps at 15). */
    public function getCitiesPageForChannel(Channel $channel, int $countryId, int $page): array
    {
        return $this->apiCallForChannel($channel, 'GET', "/countries/{$countryId}/cities", [
            'page' => $page,
            'per_page' => 15,
            'count' => 15,
        ]);
    }

    /**
     * Salla uses 401 for both expired tokens and insufficient OAuth scopes.
     * Missing scopes require reconnecting the store, not marking its token expired.
     */
    protected function isMissingScopeError(string $message): bool
    {
        $message = strtolower($message);
        return str_contains($message, 'should have access to one of those scopes')
            || str_contains($message, 'salla api scope missing');
    }

    /**
     * Get store / merchant information.
     *
     * Correct Salla Custom-Mode endpoint:
     *   GET https://api.salla.dev/admin/v2/store/info
     *
     * Response shape:
     *   { "status": 200, "success": true, "data": { "id": ..., "name": ..., ... } }
     */
    public function getStoreInfo(string $accessToken): array
    {
        $response = $this->apiCall('GET', '/store/info', [], $accessToken);

        // Unwrap the standard Salla envelope
        if (isset($response['data']) && is_array($response['data'])) {
            Log::info('Salla store info fetched successfully', [
                'store_id' => $response['data']['id'] ?? null,
            ]);
            return $response['data'];
        }

        // Fallback: response itself is the store object
        if (isset($response['id'])) {
            return $response;
        }

        Log::error('Salla getStoreInfo: unexpected response shape', ['response_keys' => array_keys($response)]);
        throw new \Exception('Unexpected response shape from Salla store/info endpoint');
    }

    public function getCustomers(string $accessToken, array $params = []): array
    {
        return $this->apiCall('GET', '/customers', $params, $accessToken);
    }

    public function getCustomerByPhone(string $accessToken, string $phone): ?array
    {
        $result = $this->getCustomers($accessToken, ['mobile' => $phone]);
        return $result['data'][0] ?? null;
    }

    /**
     * Get orders list, optionally filtered.
     *
     * Correct endpoint: GET /orders  (NOT /customers/{id}/orders — that does not exist)
     * Filter by customer_id via query param.
     */
    public function getOrders(string $accessToken, array $params = []): array
    {
        return $this->apiCall('GET', '/orders', $params, $accessToken);
    }

    /**
     * Get a single order by its ID.
     * Correct endpoint: GET /orders/{id}
     */
    public function getOrder(string $accessToken, string $orderId): array
    {
        return $this->apiCall('GET', "/orders/{$orderId}", [], $accessToken);
    }

    public function getProducts(string $accessToken, array $params = []): array
    {
        return $this->apiCall('GET', '/products', $params, $accessToken);
    }

    public function getProduct(string $accessToken, string $productId): array
    {
        return $this->apiCall('GET', "/products/{$productId}", [], $accessToken);
    }

    /**
     * Get orders for a specific customer.
     *
     * Salla has NO /customers/{id}/orders route.
     * The correct approach is GET /orders?customer_id={id}
     */
    public function getCustomerOrders(string $accessToken, string $customerId, array $params = []): array
    {
        return $this->apiCall('GET', '/orders', array_merge(['customer_id' => $customerId], $params), $accessToken);
    }

    /**
     * Get latest order by phone number.
     *
     * Flow:
     *  1. Search customers by mobile → verify the returned customer's phone matches
     *  2. GET /orders?customer_id={id}&per_page=1
     *
     * IMPORTANT: Salla's /customers?mobile= filter can return fuzzy/partial matches.
     * We always verify the returned customer's phone before trusting the order,
     * so we never return an order belonging to a different customer.
     */
    public function getLatestOrderByPhone(string $accessToken, string $phone): ?array
    {
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);

        // Build all phone variants we'll accept as a match
        $last9     = substr($cleanPhone, -9);
        $local     = '0' . $last9;               // 0XXXXXXXXX
        $saudi966  = '966' . $last9;              // 966XXXXXXXXX
        $intl      = '+966' . $last9;             // +966XXXXXXXXX

        $acceptedVariants = array_unique([$cleanPhone, $local, $saudi966, $intl, $last9]);

        // Bug 5 fix: known Salla sandbox/placeholder phones — ignore them
        $placeholderPhones = ['555555555', '0555555555', '966555555555'];

        $customer = null;

        // Try each variant until we find a customer whose stored phone actually matches
        foreach ([$cleanPhone, $local] as $searchPhone) {
            $result    = $this->getCustomers($accessToken, ['mobile' => $searchPhone]);
            $candidates = $result['data'] ?? [];

            foreach ($candidates as $candidate) {
                $storedRaw   = preg_replace('/[^0-9]/', '', $candidate['mobile'] ?? '');
                $storedLast9 = substr($storedRaw, -9);

                // Bug 5 fix: skip known placeholder/test records
                if (in_array($storedRaw, $placeholderPhones) || in_array($storedLast9, ['555555555'])) {
                    Log::info('Salla: skipping placeholder/test phone customer', [
                        'phone_present' => !empty($candidate['mobile']),
                        'customer_id'    => $candidate['id'] ?? 'N/A',
                    ]);
                    continue;
                }

                if ($storedLast9 === $last9) {
                    $customer = $candidate;
                    Log::info('Salla: customer phone verified', [
                        'phone_match' => true,
                        'customer_id' => $candidate['id'],
                    ]);
                    break 2; // found a verified match — stop searching
                }

                Log::warning('Salla: customer phone mismatch — skipping', [
                    'phone_match' => false,
                    'customer_id'     => $candidate['id'] ?? 'N/A',
                ]);
            }
        }

        if (!$customer) {
            Log::info('Salla: no verified customer found for phone', [
                'phone_present' => $cleanPhone !== '',
                'search_variant_count' => count($acceptedVariants),
            ]);
            return null;
        }

        $orders = $this->getCustomerOrders($accessToken, (string) $customer['id'], [
            'per_page' => 1,
        ]);

        $order = $orders['data'][0] ?? null;

        if ($order) {
            Log::info('Salla: latest order found for verified customer', [
                'customer_id'    => $customer['id'],
                'order_id'       => $order['id'] ?? null,
            ]);
        } else {
            Log::info('Salla: customer found but has no orders', [
                'customer_id' => $customer['id'],
            ]);
        }

        return $order;
    }

    /**
     * Bug 4+6: Channel-aware version of getLatestOrderByPhone — uses auto-refresh.
     */
    public function getLatestOrderByPhoneForChannel(Channel $channel, string $phone): ?array
    {
        // We need to use the channel's token for the customers API call.
        // Temporarily override apiCall to use channel-aware version.
        // Strategy: make direct HTTP calls using the channel's refreshable token.
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
        $last9      = substr($cleanPhone, -9);
        $local      = '0' . $last9;

        $placeholderPhones = ['555555555', '0555555555', '966555555555'];
        $customer = null;

        foreach ([$cleanPhone, $local] as $searchPhone) {
            $result    = $this->apiCallForChannel($channel, 'GET', '/customers', ['mobile' => $searchPhone]);
            $candidates = $result['data'] ?? [];

            foreach ($candidates as $candidate) {
                $storedRaw   = preg_replace('/[^0-9]/', '', $candidate['mobile'] ?? '');
                $storedLast9 = substr($storedRaw, -9);

                if (in_array($storedRaw, $placeholderPhones) || in_array($storedLast9, ['555555555'])) {
                    continue;
                }

                if ($storedLast9 === $last9) {
                    $customer = $candidate;
                    break 2;
                }

                Log::warning('Salla: customer phone mismatch (channel-aware) — skipping', [
                    'channel_id' => $channel->id,
                    'phone_match' => false,
                ]);
            }
        }

        if (!$customer) {
            return null;
        }

        $orders = $this->apiCallForChannel($channel, 'GET', '/orders', [
            'customer_id' => $customer['id'],
            'per_page'    => 1,
        ]);

        return $orders['data'][0] ?? null;
    }

    /**
     * Bug 6: Get order by reference number using channel-aware (auto-refresh) token.
     */
    public function getOrderForChannel(Channel $channel, string $orderId): array
    {
        return $this->apiCallForChannel($channel, 'GET', "/orders/{$orderId}");
    }

    /**
     * Resolve existing Salla customer_id or create a new customer via POST /customers.
     */
    public function resolveOrCreateCustomerForChannel(Channel $channel, string $phone, ?string $fullName = null, ?string $email = null): ?int
    {
        $existingCustomer = $this->findCustomerForChannel($channel, $phone);
        if ($existingCustomer && !empty($existingCustomer['id'])) {
            Log::info('SallaService: found existing Salla customer_id', ['customer_id' => $existingCustomer['id']]);
            return (int) $existingCustomer['id'];
        }

        // 2. Create customer via POST /customers if not found
        try {
            // Split full name into first_name and last_name deterministically
            $nameParts = $this->splitFullName($fullName ?? '');
            $firstName = $nameParts['first'];
            $lastName  = $nameParts['last'] ?: 'Customer';

            // Salla expects the calling code in mobile_code_country and the
            // national number (without the calling code) in mobile.
            $phoneData = $this->normalizePhoneForCustomer($phone);

            $payload = [
                'first_name'          => $firstName,
                'last_name'           => $lastName,
                'mobile'              => $phoneData['mobile'],
                'mobile_code_country' => $phoneData['mobile_code_country'],
            ];
            if ($email) {
                $payload['email'] = $email;
            }

            $res = $this->apiCallForChannel($channel, 'POST', '/customers', $payload);
            $customerId = $res['data']['id'] ?? $res['id'] ?? null;
            if ($customerId) {
                Log::info('SallaService: created new Salla customer', ['customer_id' => $customerId]);
                return (int)$customerId;
            }
        } catch (\Exception $e) {
            Log::warning('SallaService: POST /customers failed', ['exception_type' => get_class($e)]);
        }

        return null;
    }

    /** Find the exact Salla customer matching a phone number and return its saved profile fields. */
    public function findCustomerForChannel(Channel $channel, string $phone): ?array
    {
        $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
        if (empty($cleanPhone)) {
            return null;
        }

        $last9 = substr($cleanPhone, -9);
        $local = '0' . $last9;
        foreach (array_unique([$cleanPhone, $local]) as $searchPhone) {
            try {
                $res = $this->apiCallForChannel($channel, 'GET', '/customers', ['keyword' => $searchPhone]);
                foreach (($res['data'] ?? []) as $candidate) {
                    $candidatePhone = preg_replace('/[^0-9]/', '', (string) ($candidate['mobile'] ?? ''));
                    if (
                        !empty($candidate['id'])
                        && $candidatePhone !== ''
                        && substr($candidatePhone, -9) === $last9
                    ) {
                        return $candidate;
                    }
                }
            } catch (\Exception $e) {
                Log::warning('SallaService: customer profile lookup failed', [
                    'channel_id' => $channel->id,
                    'exception_type' => get_class($e),
                ]);
            }
        }

        return null;
    }

    /** Fetch a Salla API response while treating cache failures as non-fatal. */
    protected function cachedSallaResponse(string $cacheKey, string $endpoint, callable $fetch): array
    {
        try {
            $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {
            Log::warning('SallaService: cache read failed; fetching API response without cache', [
                'cache_key' => $cacheKey,
                'exception_type' => get_class($e),
            ]);
        }

        // The API result is required for checkout. A local cache write failure
        // (for example, a missing file-cache shard directory) must not discard it.
        $response = $fetch();

        try {
            \Illuminate\Support\Facades\Cache::put($cacheKey, $response, 43200);
        } catch (\Throwable $e) {
            Log::warning('SallaService: cache write failed; continuing with live API response', [
                'cache_key' => $cacheKey,
                'endpoint' => $endpoint,
                'exception_type' => get_class($e),
            ]);
        }

        return $response;
    }

    /**
     * Compatibility wrapper: synchronize into the shared country catalog, never
     * into a store-specific city table.
     */
    public function syncCityCatalog(
        Channel $channel,
        string $countryCode,
        ?callable $onProgress = null,
        int $startPage = 1
    ): int {
        if ($startPage !== 1) {
            throw new \InvalidArgumentException('Shared catalog sync resumes from its saved country cursor.');
        }
        return app(SharedSallaCityCatalogService::class)->syncAll(
            $countryCode,
            (int) $channel->id,
            $onProgress
        );
    }

    /** Retained for older callers; health is country-wide, not store-specific. */
    public function hasHealthyCityCatalog(Channel $channel, string $countryCode): bool
    {
        return app(SharedSallaCityCatalogService::class)->isHealthy($countryCode);
    }
    public function normalizeCitySearchText(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = strtr($value, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه',
        ]);
        $value = preg_replace('/[^\\p{L}\\p{N}\\s]/u', ' ', $value) ?? $value;
        $value = preg_replace('/\\s+/u', ' ', $value) ?? $value;
        $value = trim($value);

        // Salla names may include the common transliterated prefixes "Al"/"El"
        // while customers usually write the shorter city name (e.g. "Giza").
        return preg_replace('/^(?:al|el)\\s+/u', '', $value) ?? $value;
    }

    /**
     * Return known spelling/transliteration variants for a canonical Salla city.
     * Keep this deliberately explicit: fuzzy matching is only a fallback and
     * must never turn a similar-looking place into a different delivery city.
     */
    protected function cityNameSearchVariants(string $cityName): array
    {
        $normalized = $this->normalizeCitySearchText($cityName);
        $groups = [
            ['mecca', 'makkah', 'makka', 'makkah al mukarramah', 'makkah mukarramah', 'مكه', 'مكه المكرمه'],
            ['jeddah', 'jedda', 'jidda', 'jiddah', 'جده'],
            ['medina', 'madinah', 'madina', 'al madinah', 'المدينه', 'المدينه المنوره'],
            ['riyadh', 'riyad', 'الرياض'],
            ['dammam', 'ad dammam', 'الدمام'],
        ];

        foreach ($groups as $group) {
            $normalizedGroup = array_map(fn (string $name) => $this->normalizeCitySearchText($name), $group);
            if (in_array($normalized, $normalizedGroup, true)) {
                return array_values(array_unique($normalizedGroup));
            }
        }

        return $normalized === '' ? [] : [$normalized];
    }

    /**
     * Normalized address words that must never be treated as a city name during
     * indexed matching: address structure words, contact words, and test labels.
     */
    private const NON_CITY_TOKENS = [
        'qa', 'test', 'street', 'road', 'building', 'block', 'floor', 'apartment',
        'district', 'neighborhood', 'neighbourhood', 'postal', 'code', 'box', 'number',
        'phone', 'mobile', 'name', 'address', 'city', 'saudi', 'arabia', 'egypt',
        'near', 'opposite', 'behind', 'the', 'and', 'from',
    ];

    /**
     * Use the country/name indexes to find exact and known-alias candidates
     * before falling back to a full-country fuzzy scan.
     */
    protected function findIndexedCityCandidates(int $countryId, string $normalizedAddress)
    {
        $tokens = preg_split('/\s+/u', $normalizedAddress, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $tokens = array_slice($tokens, 0, 80);
        $names = [];
        $tokenCount = count($tokens);
        for ($start = 0; $start < $tokenCount; $start++) {
            for ($length = 1; $length <= 8 && $start + $length <= $tokenCount; $length++) {
                $phrase = implode(' ', array_slice($tokens, $start, $length));
                // Short tokens and address/contact words (for example "qa" from a test
                // address) are never city names. Matching them made an unrelated city
                // such as "AL QA'" compete with the real city.
                if (mb_strlen($phrase) < 4 || in_array($phrase, self::NON_CITY_TOKENS, true)) {
                    continue;
                }
                foreach ($this->cityNameSearchVariants($phrase) as $variant) {
                    if ($variant !== '') {
                        $names[$variant] = true;
                    }
                }
            }
        }

        if ($names === []) {
            return collect();
        }

        $names = array_keys($names);
        return DB::table('salla_city_reference_cities')
            ->where('country_id', $countryId)
            ->where(function ($query) use ($names): void {
                $query->whereIn('normalized_name', $names)
                    ->orWhereIn('normalized_en', $names)
                    ->orWhereIn('normalized_ar', $names);
            })
            ->get();
    }

    /** Find a unique close Latin spelling when no exact/known alias matched. */
    protected function findFuzzyCityMatch($cities, string $normalizedAddress): ?int
    {
        $addressTokens = preg_split('/\\s+/u', $normalizedAddress, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $bestDistance = PHP_INT_MAX;
        $bestCityIds = [];

        foreach ($cities as $city) {
            $cityDistance = PHP_INT_MAX;
            foreach ([$city->name, $city->name_en, $city->name_ar] as $name) {
                $normalizedName = $this->normalizeCitySearchText(trim((string) $name));
                foreach (preg_split('/\\s+/u', $normalizedName, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $cityToken) {
                    // Edit distance is byte-oriented in PHP, so use it only for
                    // Latin words. Arabic variants are handled by normalization
                    // and the explicit alias groups above.
                    if (mb_strlen($cityToken) < 5 || !preg_match('/^[a-z]+$/', $cityToken)) {
                        continue;
                    }
                    foreach ($addressTokens as $addressToken) {
                        if (mb_strlen($addressToken) < 5 || !preg_match('/^[a-z]+$/', $addressToken)) {
                            continue;
                        }
                        $distance = levenshtein($cityToken, $addressToken);
                        $maxDistance = mb_strlen($cityToken) >= 9 ? 2 : 1;
                        if ($distance <= $maxDistance) {
                            $cityDistance = min($cityDistance, $distance);
                        }
                    }
                }
            }

            if ($cityDistance < $bestDistance) {
                $bestDistance = $cityDistance;
                $bestCityIds = [(int) $city->salla_city_id];
            } elseif ($cityDistance === $bestDistance && $cityDistance !== PHP_INT_MAX) {
                $bestCityIds[] = (int) $city->salla_city_id;
            }
        }

        $bestCityIds = array_values(array_unique($bestCityIds));
        return count($bestCityIds) === 1 && $bestDistance !== PHP_INT_MAX
            ? $bestCityIds[0]
            : null;
    }

    /**
     * Detect the shipping country from country names written in the delivery address.
     * Returns null when the address names no country.
     */
    private function countryFromAddress(string $freeformAddress): ?string
    {
        $addressLower = mb_strtolower($freeformAddress);

        foreach ([
            'EG' => ['egypt', 'مصر'], 'SA' => ['saudi arabia', 'ksa', 'السعودية'],
            'AE' => ['united arab emirates', 'uae', 'الإمارات'], 'KW' => ['kuwait', 'الكويت'],
            'QA' => ['qatar', 'قطر'], 'BH' => ['bahrain', 'البحرين'], 'OM' => ['oman', 'عمان'],
            'YE' => ['yemen', 'اليمن'], 'IQ' => ['iraq', 'العراق'], 'SY' => ['syria', 'سوريا'],
            'JO' => ['jordan', 'الأردن'], 'LB' => ['lebanon', 'لبنان'], 'PS' => ['palestine', 'فلسطين'],
            'LY' => ['libya', 'ليبيا'], 'TN' => ['tunisia', 'تونس'], 'DZ' => ['algeria', 'الجزائر'],
            'MA' => ['morocco', 'المغرب'], 'SD' => ['sudan', 'السودان'], 'SO' => ['somalia', 'الصومال'],
            'DJ' => ['djibouti', 'جيبوتي'], 'KM' => ['comoros', 'جزر القمر'], 'MR' => ['mauritania', 'موريتانيا'],
        ] as $code => $aliases) {
            foreach ($aliases as $alias) {
                if (mb_stripos($addressLower, mb_strtolower($alias)) !== false) {
                    return $code;
                }
            }
        }

        // The destination city is stronger evidence than the customer's SIM
        // country. A customer can use an Egyptian number for a Saudi delivery.
        $locationCountry = app(OrderCheckoutService::class)
            ->resolveDeliveryLocation($freeformAddress, null)['country'] ?? null;
        $locationCodes = [
            'Egypt' => 'EG', 'Saudi Arabia' => 'SA', 'United Arab Emirates' => 'AE',
            'Kuwait' => 'KW', 'Qatar' => 'QA', 'Bahrain' => 'BH', 'Oman' => 'OM',
            'Yemen' => 'YE', 'Iraq' => 'IQ', 'Syria' => 'SY', 'Jordan' => 'JO',
            'Lebanon' => 'LB', 'Palestine' => 'PS', 'Libya' => 'LY', 'Tunisia' => 'TN',
            'Algeria' => 'DZ', 'Morocco' => 'MA', 'Sudan' => 'SD', 'Somalia' => 'SO',
            'Djibouti' => 'DJ', 'Comoros' => 'KM', 'Mauritania' => 'MR',
        ];
        if (is_string($locationCountry) && isset($locationCodes[$locationCountry])) {
            return $locationCodes[$locationCountry];
        }

        return null;
    }

    /**
     * Dynamically resolve Salla shipping address fields against the merchant's Salla account data.
     * Returns null if city_id or required address components cannot be confidently resolved.
     */
    public function resolveShippingAddressForChannel(Channel $channel, string $freeformAddress, string $phone = '', string $cityHint = ''): ?array
    {
        if (empty(trim($freeformAddress))) {
            return null;
        }

        // A command such as "confirm order" is never a city or an address.
        if (\App\Services\OrderCheckoutService::isCheckoutCommandText($freeformAddress)) {
            return null;
        }
        if (\App\Services\OrderCheckoutService::isCheckoutCommandText($cityHint)) {
            $cityHint = '';
        }

        // The delivery address decides the shipping country. The phone number only shows
        // where the SIM is registered, and a customer with an Egyptian number can still
        // ship to Makkah, Saudi Arabia. The phone is used only when the address names no country.
        $countryCode = $this->countryFromAddress($freeformAddress) ?? SallaPhoneHelper::getCountryCode($phone);

        if (!$countryCode) {
            Log::info('SallaService: country could not be determined for shipping address', [
                'channel_id' => $channel->id,
            ]);
            OrderFlowLog::write('shipping_resolve_failed', ['channel_id' => $channel->id, 'failed_check' => 'country_undetermined', 'value' => $freeformAddress]);
            return null;
        }

        $catalogs = app(SharedSallaCityCatalogService::class);
        $catalogHealthy = $catalogs->isHealthy($countryCode);
        if (!$catalogHealthy) {
            try {
                $catalogs->queueIfStale($countryCode);
            } catch (\Throwable $exception) {
                Log::warning('Shared Salla city catalog recovery could not be queued', [
                    'channel_id' => $channel->id,
                    'country_code' => $countryCode,
                    'exception_type' => get_class($exception),
                ]);
            }
        }

        $catalog = DB::table('salla_city_catalogs')->where('country_code', $countryCode)->first();
        $countryId = $catalog->country_id ?? null;
        $matchedCityId = null;
        $matchedCityNameLength = 0;
        $normalizedAddress = $this->normalizeCitySearchText($freeformAddress);
        $cityHint = trim($cityHint);

        // Prefer the customer's explicit city field over fuzzy matching the
        // entire address. This keeps Arabic city names such as الرياض attached
        // to the correct Salla city even when the remaining address is noisy.
        if ($countryId && $cityHint !== '') {
            if (ctype_digit($cityHint)) {
                $hintCity = DB::table('salla_city_reference_cities')
                    ->where('country_id', $countryId)
                    ->where('salla_city_id', (int) $cityHint)
                    ->first()
                    ?? DB::table('salla_city_reference_cities')
                        ->where('salla_city_id', (int) $cityHint)
                        ->first();
                if ($hintCity) {
                    $matchedCityId = (int) $hintCity->salla_city_id;
                    $matchedCityNameLength = 1000;
                } elseif ((int) $cityHint > 0) {
                    // Accept a previously resolved raw Salla city ID even if the reference table is empty.
                    $matchedCityId = (int) $cityHint;
                    $matchedCityNameLength = 1000;
                }
            } else {
                $normalizedHint = $this->normalizeCitySearchText($cityHint);
                $hintNames = $this->cityNameSearchVariants($cityHint);
                $hintRows = DB::table('salla_city_reference_cities')
                    ->where('country_id', $countryId)
                    ->where(function ($query) use ($hintNames): void {
                        $query->whereIn('normalized_name', $hintNames)
                            ->orWhereIn('normalized_en', $hintNames)
                            ->orWhereIn('normalized_ar', $hintNames);
                    })
                    ->get();
                $hintIds = $hintRows->filter(function ($city) use ($normalizedHint): bool {
                    foreach ([$city->name, $city->name_en, $city->name_ar] as $name) {
                        if (in_array($normalizedHint, $this->cityNameSearchVariants((string) $name), true)) {
                            return true;
                        }
                    }
                    return false;
                })->pluck('salla_city_id')->map(fn ($id) => (int) $id)->unique()->values();
                if ($hintIds->count() === 1) {
                    $matchedCityId = (int) $hintIds->first();
                    $matchedCityNameLength = 1000;
                }
            }

            // An explicitly supplied city is authoritative. If it cannot be
            // resolved uniquely in this country's Salla catalog, stop and
            // ask for clarification; fuzzy matching the whole address can
            // otherwise silently send the order to an unrelated city.
            if (!$matchedCityId) {
                Log::warning('SALLA_ORDER_CITY_UNRESOLVED', [
                    'channel_id' => $channel->id,
                    'country_id' => (int) $countryId,
                    'city_hint' => $cityHint,
                    'candidate_count' => isset($hintRows) ? $hintRows->count() : 0,
                ]);
                OrderFlowLog::write('shipping_resolve_failed', ['channel_id' => $channel->id, 'failed_check' => 'city_hint_unresolved', 'value' => $freeformAddress, 'city_hint' => $cityHint, 'country_id' => (int) $countryId, 'country_code' => $countryCode]);
                return null;
            }
        }
        $cities = $catalogHealthy && $countryId
            ? $this->findIndexedCityCandidates((int) $countryId, $normalizedAddress)
            : collect();

        foreach ($matchedCityId ? [] : $cities as $city) {
            foreach ([$city->name, $city->name_en, $city->name_ar] as $cityName) {
                $cityName = trim((string) $cityName);
                if ($cityName === '') {
                    continue;
                }

                foreach ($this->cityNameSearchVariants($cityName) as $normalizedCityName) {
                    $cityNameLength = mb_strlen($normalizedCityName);
                    if (
                        $cityNameLength > $matchedCityNameLength
                        && str_contains($normalizedAddress, $normalizedCityName)
                    ) {
                        $matchedCityId = (int) $city->salla_city_id;
                        $matchedCityNameLength = $cityNameLength;
                    }
                }
            }
        }

        if (!$matchedCityId) {
            $cities = $catalogHealthy && $countryId
                ? DB::table('salla_city_reference_cities')->where('country_id', $countryId)->get()
                : collect();
            // Fuzzy matches are never applied automatically: they can pick an unrelated
            // city (for example "Al Buwer" for a Riyadh address). The customer must name the
            // city. The candidate is logged only, so the summary can ask for confirmation.
            $fuzzyCandidate = $this->findFuzzyCityMatch($cities, $normalizedAddress);
            if ($fuzzyCandidate) {
                Log::info('SallaService: fuzzy city candidate ignored, customer must confirm city', [
                    'channel_id' => $channel->id,
                    'candidate_city_id' => $fuzzyCandidate,
                ]);
            }
        }

        if (!$matchedCityId && $countryCode !== 'SA') {
            // Fallback: If no city matched in the foreign phone country, check the primary market (Saudi Arabia).
            // A customer with an Egyptian/UAE/foreign phone number often enters a Saudi address without explicitly writing "Saudi Arabia".
            $saCatalog = DB::table('salla_city_catalogs')->where('country_code', 'SA')->first();
            if ($saCatalog && $saCatalog->country_id) {
                $saCities = $this->findIndexedCityCandidates((int) $saCatalog->country_id, $normalizedAddress);
                foreach ($saCities as $city) {
                    foreach ([$city->name, $city->name_en, $city->name_ar] as $cityName) {
                        $cityName = trim((string) $cityName);
                        if ($cityName === '') {
                            continue;
                        }
                        foreach ($this->cityNameSearchVariants($cityName) as $normalizedCityName) {
                            $cityNameLength = mb_strlen($normalizedCityName);
                            if (
                                $cityNameLength > $matchedCityNameLength
                                && str_contains($normalizedAddress, $normalizedCityName)
                            ) {
                                $matchedCityId = (int) $city->salla_city_id;
                                $matchedCityNameLength = $cityNameLength;
                                $countryCode = 'SA';
                                $countryId = $saCatalog->country_id;
                            }
                        }
                    }
                }
                if (!$matchedCityId) {
                    $allSaCities = DB::table('salla_city_reference_cities')->where('country_id', $saCatalog->country_id)->get();
                    // Automatic fuzzy matching is disabled (see above). Exact names only.
                    $fuzzyMatched = null;
                    if ($fuzzyMatched) {
                        $matchedCityId = $fuzzyMatched;
                        $countryCode = 'SA';
                        $countryId = $saCatalog->country_id;
                    }
                }
            }
        }

        // STRICT RULE 1: If city cannot be matched against merchant's Salla city list, DO NOT fake city_id = 1! Return null.
        if (!$matchedCityId) {
            Log::info('SallaService: could not match city in address against merchant Salla cities', [
                'channel_id' => $channel->id,
                'country_id' => (int) $countryId,
                'country_code' => $countryCode,
                'catalog_synced' => $catalogHealthy,
                'cities_checked' => $catalogHealthy ? (int) ($catalog->saved_city_count ?? 0) : 0,
                'candidate_count' => $cities->count(),
            ]);
            OrderFlowLog::write('shipping_resolve_failed', ['channel_id' => $channel->id, 'failed_check' => 'city_unmatched', 'value' => $freeformAddress, 'country_code' => $countryCode, 'catalog_healthy' => $catalogHealthy, 'city_hint' => $cityHint]);
            return null;
        }

        // Only accept a real street/building number. In particular, never treat
        // a PO Box number as the street number sent to Salla.
        $streetNumber = OrderCheckoutService::extractBuildingNumber($freeformAddress);

        // 3. Parse block/district — only set when an explicit label is present.
        // Do NOT fall back to first-N-words: Salla rejects invented block values and the
        // validation failure cascades into a misleading receiver.phone error.
        $block = null;
        if (preg_match('/(?:block|blk|بلوك|قطعة)\s*[:\-]?\s*([A-Za-z\x{0600}-\x{06FF}\s]{2,30})/ui', $freeformAddress, $bm)) {
            $block = trim($bm[1]);
        }

        // 4. Parse postal code (if 5-digit zip exists)
        $postalCode = null;
        if (preg_match('/\b(\d{5})\b/', $freeformAddress, $pm)) {
            $postalCode = $pm[1];
        }

        $addressData = array_filter([
            'city_id'       => $matchedCityId,
            'country_id'    => (int) $countryId,
            'country_code'  => $countryCode,
            'street_number' => $streetNumber,
            'block'         => $block,
            'postal_code'   => $postalCode,
            'address'       => $freeformAddress,
        ], fn($v) => !is_null($v) && $v !== '');

        if (empty($addressData['city_id']) || empty($addressData['address'])) {
            return null;
        }

        return $addressData;
    }

    /** Return the COD delivery estimate used to show a customer the real total before confirmation. */
    public function estimateCodShippingQuoteForChannel(Channel $channel, array $shippingAddress, array $checkoutState): ?array
    {
        if (empty($shippingAddress['city_id']) || empty($shippingAddress['country_id'])) {
            return null;
        }

        $estimateParams = [
            'city_id' => $shippingAddress['city_id'],
            'country_id' => $shippingAddress['country_id'],
            'postal_code' => $checkoutState['postal_code'] ?? $shippingAddress['postal_code'] ?? null,
        ];
        $coordinates = $checkoutState['geo_coordinates'] ?? null;
        if (!empty($coordinates['lat']) && !empty($coordinates['lng'])) {
            $estimateParams['geocode'] = $coordinates['lat'] . ',' . $coordinates['lng'];
        }

        $ratesResponse = $this->apiCallForChannel($channel, 'GET', '/shipping/companies/estimate-rate', $estimateParams);
        foreach (($ratesResponse['data'] ?? []) as $rate) {
            if (empty($rate['company_id'])) {
                continue;
            }
            foreach (($rate['services'] ?? []) as $service) {
                if (strtolower((string) ($service['name'] ?? '')) !== 'cod') {
                    continue;
                }
                return [
                    'company_id' => (int) $rate['company_id'],
                    'shipping_amount' => (float) ($rate['total']['amount'] ?? 0),
                    'cod_service_amount' => (float) ($service['amount']['amount'] ?? 0),
                    'currency' => (string) ($rate['total']['currency'] ?? 'SAR'),
                ];
            }
        }

        return null;
    }

    /** Look up an order by Salla's customer-facing reference number, not its internal ID. */
    public function getOrderByReferenceForChannel(Channel $channel, string $referenceId): ?array
    {
        $referenceId = trim($referenceId);
        if ($referenceId === '') {
            return null;
        }

        // Salla documents reference_id as a List Orders filter, but some
        // stores/API responses do not apply it consistently. Try the exact
        // filter first, then the documented keyword search, and always verify
        // an exact reference match locally before returning an order.
        foreach ([['reference_id' => $referenceId], ['keyword' => $referenceId]] as $filters) {
            $response = $this->apiCallForChannel($channel, 'GET', '/orders', $filters + ['per_page' => 30]);
            $orders = $response['data'] ?? [];
            if (isset($orders['reference_id'])) {
                $orders = [$orders];
            }
            foreach ((array) $orders as $order) {
                if (is_array($order) && (string) ($order['reference_id'] ?? '') === $referenceId) {
                    return $order;
                }
            }
        }

        return null;
    }

    /**
     * Build canonical Salla POST /admin/v2/orders payload containing all required API fields.
     */
    public function buildCanonicalOrderPayload(Channel $channel, array $checkoutState): ?array
    {
        $checkoutState = SallaAddressParser::fillMissing($checkoutState);
        $phone    = $checkoutState['phone'] ?? $checkoutState['customer_phone'] ?? '';
        $fullName = $checkoutState['full_name'] ?? null;
        $email    = $checkoutState['email'] ?? $checkoutState['customer_email'] ?? null;

        $existingCustomer = empty($email) ? $this->findCustomerForChannel($channel, $phone) : null;
        if (empty($email) && !empty($existingCustomer['email'])) {
            $email = $existingCustomer['email'];
        }

        if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Log::info('SallaService: ignoring invalid optional customer email', [
                'channel_id' => $channel->id,
            ]);
            $email = null;
        }

        // Validate before customer creation so a malformed checkout phone never
        // creates an orphan customer with a null/incorrect calling code.
        $phoneNormalized = SallaPhoneHelper::normalize($phone);
        if ($phoneNormalized === null) {
            Log::info('SallaService: phone country could not be determined for customer', [
                'channel_id' => $channel->id,
            ]);
            return null;
        }

        if (!SallaPhoneHelper::isValidFormat($phone)) {
            Log::warning('SallaService: phone number has invalid format for order creation', [
                'channel_id' => $channel->id,
            ]);
            return null;
        }

        $freeformAddress = $checkoutState['address'] ?? '';
        $shippingAddress = $this->resolveShippingAddressForChannel(
            $channel,
            $freeformAddress,
            $phone,
            (string) ($checkoutState['delivery_city'] ?? '')
        );

        if (!$shippingAddress) {
            Log::warning('SallaService: shipping address could not be confidently mapped to merchant Salla city/fields', [
                'channel_id' => $channel->id,
                'address_present' => trim($freeformAddress) !== '',
            ]);
            return null;
        }

        $countryCode = (string) ($shippingAddress['country_code']
            ?? $this->countryFromAddress($freeformAddress)
            ?? SallaPhoneHelper::getCountryCode($phone)
            ?? 'SA');
        $phoneCountryCode = SallaPhoneHelper::getCountryCode($phone) ?? 'SA';

        $postalCode = $checkoutState['postal_code'] ?? $shippingAddress['postal_code'] ?? null;
        $coordinates = $checkoutState['geo_coordinates'] ?? null;
        $buildingNumber = $checkoutState['building_number'] ?? ($countryCode === 'SA' ? null : ($shippingAddress['street_number'] ?? null));
        $streetNumber = $checkoutState['street_number'] ?? ($countryCode === 'SA' ? null : ($shippingAddress['street_number'] ?? $buildingNumber));
        $block = $checkoutState['block'] ?? $shippingAddress['block'] ?? null;

        // Saudi National Address values come from explicit customer input. Do
        // not substitute city-centroid geocoding or reuse the building number
        // as the street number.

        $rawLineItems = $checkoutState['salla_line_items'] ?? [];
        if (!is_array($rawLineItems)) {
            return null;
        }
        $normalizedLineItems = [];
        if ($rawLineItems !== []) {
            $seenLineItemIds = [];
            foreach ($rawLineItems as $index => $lineItem) {
                if (!is_array($lineItem)) {
                    return null;
                }
                $lineItemId = (string) ($lineItem['line_item_id'] ?? $index);
                $lineProductId = filter_var($lineItem['salla_product_id'] ?? $lineItem['product_id'] ?? null, FILTER_VALIDATE_INT);
                $quantity = filter_var($lineItem['quantity'] ?? 1, FILTER_VALIDATE_INT);
                if ($lineItemId === '' || isset($seenLineItemIds[$lineItemId]) || !$lineProductId || $lineProductId < 1
                    || !$quantity || $quantity < 1 || $quantity > 100
                    || !isset($lineItem['price']) || !is_numeric($lineItem['price']) || (float) $lineItem['price'] < 0) {
                    Log::warning('SallaService: invalid canonical line item; refusing order payload', [
                        'channel_id' => $channel->id,
                        'line_item_index' => $index,
                    ]);
                    return null;
                }
                $seenLineItemIds[$lineItemId] = true;
                $optionMap = $lineItem['options'] ?? $lineItem['salla_options'] ?? [];
                if (!is_array($optionMap)) {
                    return null;
                }
                $normalizedOptions = [];
                foreach ($optionMap as $optionId => $valueIds) {
                    $validOptionId = filter_var($optionId, FILTER_VALIDATE_INT);
                    if (!$validOptionId || $validOptionId < 1) {
                        return null;
                    }
                    $values = array_values(array_unique(array_filter(array_map('strval', (array) $valueIds), static fn ($value) => $value !== '')));
                    if ($values !== []) {
                        $normalizedOptions[(string) $validOptionId] = $values;
                    }
                }
                $normalizedLineItems[] = [
                    'line_item_id' => $lineItemId,
                    'product_id' => (int) $lineProductId,
                    'quantity' => (int) $quantity,
                    'price' => (float) $lineItem['price'],
                    'name' => trim((string) ($lineItem['product_name'] ?? $lineItem['name'] ?? 'Product')),
                    'options' => $normalizedOptions,
                ];
            }
        }

        $productId = (int)($checkoutState['salla_product_id'] ?? null);
        if ($normalizedLineItems === [] && !$productId && !empty($checkoutState['product_name'])) {
            try {
                $productsRes = $this->getProductsForChannel($channel, ['per_page' => 20]);
                $items = $productsRes['data'] ?? [];
                $targetName = mb_strtolower(trim($checkoutState['product_name']));

                foreach ($items as $item) {
                    $itemName = !empty($item['name']) ? mb_strtolower(trim($item['name'])) : '';
                    if ($itemName !== '' && (str_contains($itemName, $targetName) || str_contains($targetName, $itemName))) {
                        $productId = (int)$item['id'];
                        Log::info('SallaService: resolved product_id by matching product_name', [
                            'product_name' => $checkoutState['product_name'],
                            'matched_id'   => $productId,
                        ]);
                        break;
                    }
                }

                // If store has only 1 product, fallback to that single product
                if (!$productId && count($items) === 1 && isset($items[0]['id'])) {
                    $productId = (int)$items[0]['id'];
                    Log::info('SallaService: store has single product — using it as fallback for order', [
                        'matched_id' => $productId,
                    ]);
                }
            } catch (\Exception $e) {
                Log::warning('SallaService: product lookup by name failed', ['exception_type' => get_class($e)]);
            }
        }

        if ($normalizedLineItems === [] && !$productId) {
            Log::warning('SallaService: missing salla_product_id for order creation', [
                'channel_id' => $channel->id,
                'checkout_state_keys' => array_keys($checkoutState),
            ]);
            return null;
        }

        // Ask Salla for valid delivery options for the resolved city and the
        // customer's actual postal/geographic location. courier_id is a store
        // shipping company ID; the estimate's own ID is a shipping-details ID.
        $quote = $checkoutState['salla_shipping_quote'] ?? null;
        $quoteIsCurrent = is_array($quote)
            && (int) ($quote['city_id'] ?? 0) === (int) ($shippingAddress['city_id'] ?? 0)
            && hash_equals((string) ($quote['address_hash'] ?? ''), hash('sha256', trim((string) $freeformAddress)))
            && (int) ($quote['quoted_at'] ?? 0) >= now()->subMinutes(10)->timestamp;
        $selectedRate = $quoteIsCurrent
            ? [
                'company_id' => (int) ($quote['company_id'] ?? 0),
                'total' => ['amount' => (float) ($quote['shipping_amount'] ?? 0), 'currency' => (string) ($quote['currency'] ?? 'SAR')],
                'services' => [['name' => 'cod', 'amount' => ['amount' => (float) ($quote['cod_service_amount'] ?? 0)]]],
            ]
            : null;
        if (empty($selectedRate['company_id'])) {
            $selectedRate = null;
            $quote = $this->estimateCodShippingQuoteForChannel($channel, $shippingAddress, $checkoutState);
            if ($quote) {
                $selectedRate = [
                    'company_id' => $quote['company_id'],
                    'total' => ['amount' => $quote['shipping_amount'], 'currency' => $quote['currency']],
                    'services' => [['name' => 'cod', 'amount' => ['amount' => $quote['cod_service_amount']]]],
                ];
            }
        }
        $rates = [];

        if (!$selectedRate) {
            Log::warning('SallaService: no COD shipping estimate available for the delivery address', [
                'channel_id' => $channel->id,
                'city_id' => $shippingAddress['city_id'],
                'rate_count' => count($rates),
            ]);
            return null;
        }

        $districtId = null;
        $districtName = trim((string) ($checkoutState['district'] ?? ''));
        if ($countryCode === 'SA' && $districtName !== '') {
            $districtId = $this->resolveDistrictIdForChannel($channel, (int) $shippingAddress['city_id'], $districtName);
        }
        if ($countryCode === 'SA' && $districtName !== '' && !$districtId) {
            // A free-form address segment may not be a Salla district name
            // (for example, a street or neighborhood alias). District is
            // optional unless this store's own order endpoint rejects the
            // payload; never prevent an otherwise valid order locally here.
            Log::warning('SallaService: unmatched optional Saudi district omitted; Salla will validate whether one is required', [
                'channel_id' => $channel->id,
                'city_id' => (int) $shippingAddress['city_id'],
            ]);
        }

        // Create/resolve the customer only after the address, product, COD
        // shipping rate, and provider-required fields are all ready.
        $customerId = $this->resolveOrCreateCustomerForChannel($channel, $phone, $fullName, $email);
        if (!$customerId) {
            Log::warning('SallaService: unable to resolve or create customer_id for order creation', [
                'channel_id' => $channel->id,
                'phone_present' => $phone !== '',
            ]);
            return null;
        }

        // Current docs example omits '+', but Salla Support reproduced rejection
        // without it and acceptance with it for this store. Preserve their confirmed rule.
        $receiverPhone = SallaPhoneHelper::formatForReceiver($phone);
        // customer.mobile: full number WITH leading '+' (separate Salla field)
        $customerMobile = SallaPhoneHelper::formatForCustomerMobile($phone);
        // ISO country code from phone, fallback to SA for Salla-based stores

        $products = [];
        if ($normalizedLineItems !== []) {
            foreach ($normalizedLineItems as $lineItem) {
                $product = [
                    'identifier_type' => 'id',
                    'identifier' => $lineItem['product_id'],
                    'quantity' => $lineItem['quantity'],
                ];
                if ($lineItem['options'] !== []) {
                    $product['options'] = [];
                    foreach ($lineItem['options'] as $optionId => $valueIds) {
                        $product['options'][] = ['id' => (int) $optionId, 'value' => $valueIds];
                    }
                }
                $products[] = $product;
            }
        } else {
            $products = [[
                'identifier_type' => 'id',
                'identifier' => $productId,
                'quantity' => max(1, min(100, (int) ($checkoutState['quantity'] ?? 1))),
            ]];
            $selectedOptions = $checkoutState['salla_options'] ?? [];
            if (is_array($selectedOptions) && $selectedOptions !== []) {
                $products[0]['options'] = array_values(array_filter(array_map(
                    static function ($optionId, $valueIds): ?array {
                        $validOptionId = filter_var($optionId, FILTER_VALIDATE_INT);
                        $values = array_values(array_unique(array_filter(array_map('strval', (array) $valueIds), static fn ($value) => $value !== '')));
                        return !$validOptionId || $values === [] ? null : ['id' => (int) $validOptionId, 'value' => $values];
                    },
                    array_keys($selectedOptions),
                    array_values($selectedOptions)
                )));
                if ($products[0]['options'] === []) {
                    unset($products[0]['options']);
                }
            }
        }

        $currency = $checkoutState['product_currency'] ?? $selectedRate['total']['currency'] ?? 'SAR';
        $productAmount = $normalizedLineItems !== []
            ? array_sum(array_map(static fn (array $lineItem): float => $lineItem['price'] * $lineItem['quantity'], $normalizedLineItems))
            : (float) ($checkoutState['product_price'] ?? 0);
        $shippingAmount = (float) ($selectedRate['total']['amount'] ?? 0);
        $codServiceAmount = 0.0;
        foreach (($selectedRate['services'] ?? []) as $service) {
            if (strtolower((string) ($service['name'] ?? '')) === 'cod') {
                $codServiceAmount = (float) ($service['amount']['amount'] ?? 0);
                break;
            }
        }

        $payment = [
            // Salla requires a payment status. COD remains unpaid at order
            // creation, so keep it pending and explicitly allow COD only.
            'status' => 'pending_payment',
            'method' => 'cod',
            'accepted_methods' => ['cod'],
            'cash_on_delivery' => [
                // This field is the COD collection/service fee, not the amount
                // the courier collects. The item + shipping total is already
                // represented by Salla's order totals.
                'amount' => $codServiceAmount,
                'currency' => $currency,
            ],
        ];

        $shipTo = [
            'country' => $shippingAddress['country_id'] ?? null,
            'city' => $shippingAddress['city_id'] ?? null,
            'district' => $districtId,
            'street_number' => $streetNumber,
            'block' => $block,
            'address' => $shippingAddress['address'] ?? $freeformAddress,
            'address_line' => $checkoutState['address_line'] ?? $shippingAddress['address'] ?? $freeformAddress,
            'postal_code' => $postalCode,
            'geo_coordinates' => isset($coordinates['lat'], $coordinates['lng']) ? ['lat' => (float) $coordinates['lat'], 'lng' => (float) $coordinates['lng']] : null,
            'building_number' => $buildingNumber,
            'short_address' => $checkoutState['short_address'] ?? null,
            'additional_number' => $checkoutState['additional_number'] ?? null,
        ];
        foreach (['block', 'postal_code', 'additional_number'] as $nullableField) {
            if (is_string($shipTo[$nullableField])
                && in_array(mb_strtolower(trim($shipTo[$nullableField])), ['__not_applicable__', 'n/a', 'na', 'none', 'not applicable', 'لا يوجد', 'غير متوفر'], true)) {
                $shipTo[$nullableField] = null;
            }
        }
        // Salla documents block as nullable. Do not invent a placeholder: it
        // makes the address look populated while leaving it incomplete.
        if ($districtId === null) {
            unset($shipTo['district']);
        }
        if ($countryCode !== 'SA') {
            $shipTo = array_filter($shipTo, fn ($value) => !is_null($value) && $value !== '');
        }

        return [
            'customer' => array_filter([
                'id'     => $customerId,
                'name'   => $fullName,
                'mobile' => $customerMobile,
                'email'  => $email,
            ], fn ($value) => !is_null($value) && $value !== ''),
            'receiver' => array_filter([
                'name'         => $fullName,
                'country_code' => $phoneCountryCode,
                'phone'        => $receiverPhone,
                'email'        => $email,
                'notify'       => false,
            ], fn ($value) => !is_null($value) && $value !== ''),
            'delivery_method' => 'shipping',
            'courier_id' => (int) $selectedRate['company_id'],
            'ship_to' => $shipTo,
            'products' => $products,
            'payment'  => $payment,
        ];
    }

    /** Resolve a customer-provided district name to Salla's numeric district ID. */
    protected function resolveDistrictIdForChannel(Channel $channel, int $cityId, string $districtName): ?int
    {
        $endpoint = "/cities/{$cityId}/districts";
        $cacheKey = "salla_districts_channel_{$channel->id}_city_{$cityId}";
        $catalog = $this->cachedSallaResponse($cacheKey, $endpoint, function () use ($channel, $endpoint) {
            $districts = [];
            $page = 1;
            $totalPages = 1;

            do {
                $response = $this->apiCallForChannel($channel, 'GET', $endpoint, [
                    'page' => $page,
                    'per_page' => 60,
                ]);
                $districts = array_merge($districts, $response['data'] ?? []);
                $pagination = $response['pagination'] ?? [];
                $totalPages = max($totalPages, (int) ($pagination['totalPages'] ?? $pagination['total_pages'] ?? 1));
                $hasNext = $page < $totalPages || !empty($pagination['links']['next']);
                $page++;

                if ($page > 200) {
                    Log::warning('SallaService: district pagination exceeded the safety limit', [
                        'channel_id' => $channel->id,
                        'city_id' => $cityId,
                    ]);
                    break;
                }
            } while ($hasNext);

            return ['data' => $districts];
        });

        $requestedName = $this->normalizeCitySearchText(preg_replace('/^(?:district|neighborhood|حي)\s+/iu', '', $districtName) ?? $districtName);
        foreach ($catalog['data'] ?? [] as $district) {
            if (empty($district['id'])) {
                continue;
            }
            foreach ([$district['name'] ?? '', $district['name_en'] ?? ''] as $candidate) {
                $candidateName = $this->normalizeCitySearchText(preg_replace('/\s+dist\.?$/iu', '', (string) $candidate) ?? (string) $candidate);
                if ($requestedName !== '' && $requestedName === $candidateName) {
                    return (int) $district['id'];
                }
            }
        }

        return null;
    }

    /**
     * Name the single input that made buildCanonicalOrderPayload return null, and its value.
     * Checks mirror that method's early returns, in the same order.
     *
     * @return array{field: ?string, value: ?string, reason: string}
     */
    private function diagnoseCanonicalPayloadBlocker(Channel $channel, string $phone, string $address, string $cityHint): array
    {
        if (SallaPhoneHelper::normalize($phone) === null) {
            return ['field' => 'phone', 'value' => $phone, 'reason' => 'phone_country_not_determined'];
        }
        if (!SallaPhoneHelper::isValidFormat($phone)) {
            return ['field' => 'phone', 'value' => $phone, 'reason' => 'phone_invalid_format'];
        }
        if (trim($address) === '') {
            return ['field' => 'address', 'value' => '', 'reason' => 'address_empty'];
        }
        if (!$this->resolveShippingAddressForChannel($channel, $address, $phone, $cityHint)) {
            return ['field' => 'delivery_city', 'value' => $cityHint !== '' ? $cityHint : $address, 'reason' => 'shipping_address_unmapped'];
        }

        return ['field' => null, 'value' => null, 'reason' => 'unidentified_after_checks_passed'];
    }

    /**
     * Create an order in Salla store using channel-aware auto-refresh token.
     */
    public function createOrderForChannel(Channel $channel, array $data = []): array
    {
        if (isset($data['salla_product_id']) || isset($data['address']) || isset($data['full_name'])) {
            $grantedScopes = $channel->metadata['scopes'] ?? null;
            if (is_string($grantedScopes) && trim($grantedScopes) !== '') {
                $granted = preg_split('/[\s,]+/', trim($grantedScopes)) ?: [];
                if (!in_array('orders.read_write', $granted, true)) {
                    throw new \RuntimeException('Salla authorization is missing orders.read_write. Reconnect the store with order access enabled.');
                }
            }

            $phone = (string) ($data['phone'] ?? $data['customer_phone'] ?? '');
            $address = (string) ($data['address'] ?? $data['customer_address'] ?? '');
            $shippingAddress = $this->resolveShippingAddressForChannel(
                $channel,
                $address,
                $phone,
                (string) ($data['delivery_city'] ?? '')
            );
            if (!$shippingAddress) {
                return ['status' => 'needs_fields', 'missing_fields' => ['delivery_city']];
            }

            // Pre-submit check: ask for missing required fields before any Salla request.
            $requiredFields = (array) ($data['salla_required_fields'] ?? []);
            // Required fields come only from what this store has actually rejected
            // (salla_required_fields, learned from Salla's 422 responses). A hardcoded
            // country list forced fields some stores do not need, and geo_coordinates
            // is never typed by the customer, so it must not block checkout.
            $requiredFields = array_values(array_filter($requiredFields, static fn ($field) => is_string($field) && $field !== ''));
            $presubmitMissing = array_values(array_unique(array_merge(
                SallaOrderValidator::missingFields($data),
                SallaOrderValidator::storeRequiredMissing($data, $requiredFields)
            )));
            if ($presubmitMissing !== []) {
                Log::info('SALLA_PRESUBMIT_MISSING_FIELDS', [
                    'channel_id' => $channel->id,
                    'missing_fields' => $presubmitMissing,
                ]);
                return ['status' => 'needs_fields', 'missing_fields' => $presubmitMissing];
            }

            // Capture the inputs the checks need BEFORE the payload is rebuilt, so a null
            // result can be attributed to the real blocker instead of always 'delivery_city'.
            $phoneBeforeBuild = (string) ($data['phone'] ?? $data['customer_phone'] ?? '');
            $addressBeforeBuild = (string) ($data['address'] ?? $data['customer_address'] ?? '');
            $cityHintBeforeBuild = (string) ($data['delivery_city'] ?? '');
            $payload = $this->buildCanonicalOrderPayload($channel, $data);
            if ($payload === null) {
                $blocker = $this->diagnoseCanonicalPayloadBlocker(
                    $channel, $phoneBeforeBuild, $addressBeforeBuild, $cityHintBeforeBuild
                );
                OrderFlowLog::write('payload_null', [
                    'channel_id' => $channel->id,
                    'failed_check' => $blocker['field'],
                    'value' => $blocker['value'],
                    'reason' => $blocker['reason'],
                ]);
                if ($blocker['field'] === null) {
                    // No known customer-fixable cause: fail closed, never ask the customer.
                    throw new \Exception('Canonical Salla order payload could not be constructed for an unidentified reason (' . $blocker['reason'] . ').');
                }
                return ['status' => 'needs_fields', 'missing_fields' => [$blocker['field']]];
            }
            $data = $payload;
        }

        if (empty($data)) {
            Log::error('SALLA_ORDER_CREATE_FAILED', [
                'channel_id' => $channel->id,
                'reason'     => 'Canonical Salla order payload could not be constructed (unmapped city ID, missing customer, or missing product)',
            ]);
            throw new \Exception('Canonical Salla order payload could not be constructed: missing customer, product, or unmapped city ID');
        }

        Log::info('SALLA_ORDER_CREATE_START', ['channel_id' => $channel->id]);
        Log::info('SALLA_ORDER_CREATE_REQUEST', [
            'channel_id' => $channel->id,
            'field_names' => array_keys($data),
        ]);
        $sentCityId = (int) ($data['ship_to']['city'] ?? 0);
        $sentCity = $sentCityId > 0
            ? DB::table('salla_city_reference_cities')->where('salla_city_id', $sentCityId)
                ->where('country_id', (int) ($data['ship_to']['country'] ?? 0))
                ->select('name', 'name_en', 'name_ar')->first()
            : null;
        Log::info('SALLA_ORDER_CITY_SENT', [
            'channel_id' => $channel->id,
            'city_id' => $sentCityId ?: null,
            'city_name' => $sentCity->name_en ?? $sentCity->name_ar ?? $sentCity->name ?? null,
            'ship_to_field_names' => array_keys($data['ship_to'] ?? []),
        ]);

        try {
            try {
                $res = $this->apiCallForChannel($channel, 'POST', '/orders', $data);
            } catch (SallaOrderValidationException $e) {
                throw $e;
            } catch (\Throwable $e) {
                $status = null;
                if (preg_match('/API call failed: (?:HTTP\s*)?(\d{3})\b/', $e->getMessage(), $statusMatch)) {
                    $status = (int) $statusMatch[1];
                }
                throw new \App\Exceptions\SallaOrderSubmissionException(
                    \App\Services\OrderCheckoutService::maskSensitive($e->getMessage()),
                    $status,
                    $e
                );
            }

            Log::info('SALLA_ORDER_CREATE_RESPONSE', [
                'channel_id' => $channel->id,
                'status'     => 200,
                'has_order_id' => !empty($res['data']['reference_id'] ?? $res['data']['id'] ?? $res['id'] ?? null),
                'payment_method' => is_string($res['data']['payment_method'] ?? null)
                    ? $res['data']['payment_method']
                    : null,
                'address_incomplete' => $res['data']['address_incomplete'] ?? null,
                'returned_city' => data_get($res, 'data.ship_to.city')
                    ?? data_get($res, 'data.ship_to.city_name')
                    ?? data_get($res, 'data.city'),
                'returned_ship_to_field_names' => array_keys((array) data_get($res, 'data.ship_to', [])),
            ]);

            $orderId = (string)($res['data']['id'] ?? $res['id'] ?? $res['data']['reference_id'] ?? null);
            if ($orderId) {
                Log::info('SALLA_ORDER_CREATE_SUCCESS', [
                    'channel_id' => $channel->id,
                    'order_id'   => $orderId,
                ]);
            }

            return $res;
        } catch (SallaOrderValidationException $e) {
            // Map Salla's own field names to our checkout_state field names so
            // the customer is asked only for what THIS store genuinely needs.
            $fieldMap = [
                'receiver.email' => 'email', 'customer.email' => 'email', 'email' => 'email',
                'receiver.name' => 'full_name', 'customer.name' => 'full_name',
                'receiver.phone' => 'phone', 'customer.mobile' => 'phone',
                'ship_to.postal_code' => 'postal_code', 'postal_code' => 'postal_code',
                'ship_to.building_number' => 'building_number', 'building_number' => 'building_number',
                'ship_to.street_number' => 'street_number', 'street_number' => 'street_number',
                'ship_to.block' => 'block', 'block' => 'block',
                'ship_to.district' => 'district', 'district' => 'district',
                'ship_to.geo_coordinates' => 'geo_coordinates', 'geo_coordinates' => 'geo_coordinates',
                'ship_to.short_address' => 'short_address', 'short_address' => 'short_address',
                'ship_to.additional_number' => 'additional_number', 'additional_number' => 'additional_number',
                'ship_to.address' => 'address', 'ship_to.address_line' => 'address_line',
            ];
            $missingFields = [];
            $flattenFieldNames = function (array $fields, string $prefix = '') use (&$flattenFieldNames): array {
                $names = [];
                foreach ($fields as $field => $details) {
                    $path = $prefix === '' ? (string) $field : $prefix . '.' . (string) $field;
                    if (is_array($details)) {
                        if ($details === [] || array_is_list($details)) {
                            $names[] = $path;
                        } else {
                            $names = array_merge($names, $flattenFieldNames($details, $path));
                        }
                    } elseif ($prefix !== '' || !is_numeric($field)) {
                        $names[] = $path;
                    }
                }

                return $names;
            };
            foreach ($flattenFieldNames($e->fields) as $sallaField) {
                $normalized = strtolower((string) $sallaField);
                if (isset($fieldMap[$normalized])) {
                    $missingFields[] = $fieldMap[$normalized];
                } elseif ($normalized === 'options' || str_starts_with($normalized, 'options.')) {
                    // Salla rejected the product options (e.g. size/color not chosen or
                    // malformed). Route to option selection instead of a dead-end failure.
                    $missingFields[] = 'salla_options';
                }
            }
            $missingFields = array_values(array_unique($missingFields));

            Log::warning('SALLA_ORDER_CREATE_VALIDATION_FAILED', [
                'channel_id' => $channel->id,
                'salla_fields' => array_keys($e->fields),
                'mapped_missing_fields' => $missingFields,
            ]);

            if ($missingFields !== []) {
                return ['status' => 'needs_fields', 'missing_fields' => $missingFields];
            }

            throw $e;
        } catch (\Exception $e) {
            Log::error('SALLA_ORDER_CREATE_FAILED', [
                'channel_id' => $channel->id,
                'exception_type' => get_class($e),
            ]);
            throw $e;
        }
    }

    /**
     * Priority 1 fix: channel-aware (auto-refresh) product LIST endpoint, for
     * aggregate/count queries ("how many products", "list your products").
     * Correct endpoint: GET /admin/v2/products — never a single-resource lookup.
     */
    public function getProductsForChannel(Channel $channel, array $params = []): array
    {
        return $this->apiCallForChannel($channel, 'GET', '/products', $params);
    }

    /** Fetch merchant-configured shipping zones (duration, rates and COD fees). */
    public function getShippingZonesForChannel(Channel $channel): array
    {
        $response = $this->apiCallForChannel($channel, 'GET', '/shipping/zones');
        $zones = $response['data'] ?? [];

        return is_array($zones) ? (array_is_list($zones) ? $zones : [$zones]) : [];
    }

    /** Fetch and normalize one exact Salla product for checkout display. */
    public function getProductDetailsForChannel(Channel $channel, string $productId): array
    {
        $product = $this->getRawProductForChannel($channel, $productId);
        $raw = $product['data'] ?? null;
        if (!is_array($raw)) return [];

        return $this->formatProductsListForAI(['data' => [$raw]], 1)['items'][0] ?? [];
    }

    /** Return normalized variant/required options for one product in this Salla store. */
    public function getProductOptionsForChannel(Channel $channel, string $productId): array
    {
        $product = $this->getRawProductForChannel($channel, $productId);
        $options = $product['data']['options'] ?? [];
        if (!is_array($options)) {
            return [];
        }

        return collect($options)
            ->filter(fn ($option) => is_array($option)
                && (in_array(mb_strtolower((string) ($option['purpose'] ?? '')), ['variant', 'variants'], true)
                    || !empty($option['required'])))
            ->map(function (array $option): array {
                $values = collect($option['values'] ?? [])
                    ->filter(fn ($value) => is_array($value) && empty($value['is_out_of_stock']))
                    ->map(fn ($value) => [
                        'id' => (string) ($value['id'] ?? ''),
                        'name' => trim((string) ($value['name'] ?? '')),
                    ])
                    ->filter(fn ($value) => $value['id'] !== '' && $value['name'] !== '')
                    ->values()
                    ->all();

                return [
                    'id' => (string) ($option['id'] ?? ''),
                    'name' => trim((string) ($option['name'] ?? 'Product option')),
                    'purpose' => mb_strtolower((string) ($option['purpose'] ?? '')),
                    'values' => $values,
                ];
            })
            ->filter(fn ($option) => $option['id'] !== '' && $option['values'] !== [])
            ->values()
            ->all();
    }

    /** Cache the channel-scoped product detail response briefly across checkout turns. */
    private function getRawProductForChannel(Channel $channel, string $productId): array
    {
        $cacheKey = 'salla_product_details_channel_' . $channel->id . '_' . hash('sha256', $productId);

        return Cache::remember($cacheKey, now()->addMinutes(5), function () use ($channel, $productId): array {
            return $this->apiCallForChannel($channel, 'GET', '/products/' . rawurlencode($productId));
        });
    }

    /**
     * Resolve a selected Salla variant to its current customer-facing price.
     *
     * Salla uses DIFFERENT value IDs in the product options endpoint vs. the
     * variants endpoint (`related_option_values`). When a direct ID match
     * fails, we fall back to matching by the human-readable option value
     * names built from the product options (e.g. "40 - M") against the
     * variant `name`.
     *
     * @param string[] $selectedValueIds  Option value IDs from getProductOptionsForChannel()
     * @param string[] $selectedValueNames  Human-readable names for those values (same order)
     */
    public function getVariantPriceForOptions(Channel $channel, string $productId, array $selectedValueIds, array $selectedValueNames = []): ?array
    {
        $selectedValueIds = array_values(array_unique(array_filter(array_map('strval', $selectedValueIds))));
        sort($selectedValueIds, SORT_STRING);
        if ($selectedValueIds === []) {
            return null;
        }

        $cacheKey = "salla_variant_prices_channel_{$channel->id}_product_{$productId}";
        $variants = \Illuminate\Support\Facades\Cache::remember($cacheKey, now()->addMinutes(5), function () use ($channel, $productId): ?array {
            try {
                $response = $this->apiCallForChannel($channel, 'GET', '/products/' . rawurlencode($productId) . '/variants', ['per_page' => 60]);
                $data = is_array($response['data'] ?? null) ? $response['data'] : [];
                // Never cache empty/failed results — a transient API error
                // would stick for 5 minutes and block every order attempt.
                return $data !== [] ? $data : null;
            } catch (\Throwable $e) {
                Log::warning('SallaService: variant price API call failed', [
                    'channel_id' => $channel->id,
                    'product_id' => $productId,
                    'exception_type' => get_class($e),
                ]);
                return null;
            }
        });

        // Cache::remember returns null when the closure returns null; treat
        // that as "no variants fetched" rather than a stale cached empty array.
        if (!is_array($variants) || $variants === []) {
            // Clear the null sentinel so the next attempt retries the API.
            \Illuminate\Support\Facades\Cache::forget($cacheKey);
            return null;
        }

        // --- Strategy 1: exact related_option_values ID match ---
        $result = $this->matchVariantByValueIds($variants, $selectedValueIds);
        if ($result !== null) {
            return $result;
        }

        // --- Strategy 2: match by variant name ---
        // Salla's product options endpoint and variants endpoint use DIFFERENT
        // IDs for the same logical value (e.g. options value id 317654888 for
        // "40 - M" vs. related_option_values 2039839843 in the variant).
        // Fall back to comparing the variant's display name against the
        // selected option value names.
        if ($selectedValueNames !== []) {
            $result = $this->matchVariantByName($variants, $selectedValueNames);
            if ($result !== null) {
                Log::info('SallaService: variant matched by name fallback (ID mismatch between options and variants endpoints)', [
                    'channel_id' => $channel->id,
                    'product_id' => $productId,
                    'variant_id' => $result['variant_id'],
                ]);
                return $result;
            }
        }

        // --- Strategy 3: single-option product with one selected value ---
        // When a product has exactly one option group and the customer picked
        // one value, try matching each variant's single related_option_value
        // against each variant name that contains the selected value name.
        if (count($selectedValueIds) === 1 && count($selectedValueNames) === 1) {
            $needle = mb_strtolower(trim($selectedValueNames[0]));
            foreach ((array) $variants as $variant) {
                if (!is_array($variant)) {
                    continue;
                }
                $variantName = mb_strtolower(trim((string) ($variant['name'] ?? '')));
                if ($variantName !== '' && $variantName === $needle) {
                    $pricing = $this->extractVariantPricing($variant);
                    if ($pricing !== null) {
                        return $pricing;
                    }
                }
            }
        }

        Log::info('SallaService: variant price resolution failed — no match found', [
            'channel_id' => $channel->id,
            'product_id' => $productId,
            'selected_value_ids' => $selectedValueIds,
            'selected_value_names' => $selectedValueNames,
            'variant_count' => count($variants),
        ]);

        return null;
    }

    /** Match a variant by exact related_option_values ID set comparison. */
    private function matchVariantByValueIds(array $variants, array $selectedValueIds): ?array
    {
        foreach ($variants as $variant) {
            if (!is_array($variant)) {
                continue;
            }
            $rawRelated = (array) ($variant['related_option_values'] ?? []);
            // Salla may return related_option_values as objects [{"id":123}]
            // or plain integers [123]. Normalize both to string IDs.
            $relatedValues = [];
            foreach ($rawRelated as $rov) {
                if (is_array($rov) && isset($rov['id'])) {
                    $relatedValues[] = (string) $rov['id'];
                } elseif (is_scalar($rov)) {
                    $relatedValues[] = (string) $rov;
                }
            }
            $relatedValues = array_values(array_unique(array_filter($relatedValues)));
            sort($relatedValues, SORT_STRING);
            if ($relatedValues === $selectedValueIds) {
                return $this->extractVariantPricing($variant);
            }
        }
        return null;
    }

    /** Match a variant by its display name against the selected option value names. */
    private function matchVariantByName(array $variants, array $selectedValueNames): ?array
    {
        // Build a normalized composite key from the selected value names.
        // For a single option: "40 - M". For multiple: "40 - M / Red".
        $normalizeForCompare = static function (string $text): string {
            $text = mb_strtolower(trim($text));
            // Collapse whitespace and normalize dashes/separators
            $text = preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? $text;
            $text = preg_replace('/\s*[-–—]\s*/', ' - ', $text) ?? $text;
            return trim($text);
        };

        $selectedNormalized = array_map($normalizeForCompare, $selectedValueNames);
        sort($selectedNormalized, SORT_STRING);
        $compositeKey = implode(' / ', $selectedNormalized);

        foreach ($variants as $variant) {
            if (!is_array($variant)) {
                continue;
            }
            $variantName = $normalizeForCompare((string) ($variant['name'] ?? ''));
            if ($variantName === '') {
                continue;
            }

            // Direct name match (most common: single-option product)
            if ($variantName === $compositeKey) {
                return $this->extractVariantPricing($variant);
            }

            // Check if the variant name contains ALL selected value names
            // (for multi-option products where the variant name is a composite)
            $allFound = true;
            foreach ($selectedNormalized as $needle) {
                if (!str_contains($variantName, $needle)) {
                    $allFound = false;
                    break;
                }
            }
            if ($allFound && count($selectedNormalized) > 0) {
                return $this->extractVariantPricing($variant);
            }
        }

        return null;
    }

    /** Extract price and variant_id from a raw Salla variant array. */
    private function extractVariantPricing(array $variant): ?array
    {
        $saleAmount = data_get($variant, 'sale_price.amount');
        $regularAmount = data_get($variant, 'price.amount');
        $amount = !empty($variant['has_special_price']) && is_numeric($saleAmount) && (float) $saleAmount > 0
            ? (float) $saleAmount
            : (is_numeric($regularAmount) ? (float) $regularAmount : null);
        if ($amount === null) {
            return null;
        }

        return [
            'variant_id' => (string) ($variant['id'] ?? ''),
            'price' => $amount,
            'currency' => (string) (data_get($variant, 'price.currency') ?? data_get($variant, 'sale_price.currency') ?? 'SAR'),
        ];
    }

    /**
     * Priority 1 fix: channel-aware (auto-refresh) order LIST endpoint, for
     * aggregate/count queries ("how many orders", "show me my orders").
     * Correct endpoint: GET /admin/v2/orders — never a single-resource lookup.
     */
    public function getOrdersForChannel(Channel $channel, array $params = []): array
    {
        return $this->apiCallForChannel($channel, 'GET', '/orders', $params);
    }

    /**
     * Channel-aware (auto-refresh) customer LIST endpoint.
     * Correct endpoint: GET /admin/v2/customers
     */
    public function getCustomersForChannel(Channel $channel, array $params = []): array
    {
        return $this->apiCallForChannel($channel, 'GET', '/customers', $params);
    }

    /**
     * Normalise a raw GET /products list response into a small, AI-safe structure:
     * total count (from pagination metadata, falling back to the returned page size),
     * the returned count, and up to 10 items for display.
     */
    public function formatProductsListForAI(array $productsResponse, int $maxItems = 10): array
    {
        $products   = $productsResponse['data'] ?? [];
        $pagination = $productsResponse['pagination'] ?? [];

        $items = [];
        $seenIds = [];
        foreach (array_slice($products, 0, 50) as $product) {
            if (!is_array($product)) {
                continue;
            }
            $id = (string) ($product['id'] ?? '');
            if ($id !== '' && isset($seenIds[$id])) {
                continue;
            }
            if ($id !== '') {
                $seenIds[$id] = true;
            }

            $rawName = $product['name'] ?? 'Unknown';
            $name = is_string($rawName)
                ? $rawName
                : (string) ($rawName['en'] ?? $rawName['ar'] ?? $rawName['name'] ?? 'Unknown');
            $rawPrice = $product['price'] ?? null;
            $price = is_array($rawPrice) ? ($rawPrice['amount'] ?? $rawPrice['value'] ?? null) : $rawPrice;
            if ($price === null) {
                foreach (['sale_price', 'regular_price'] as $priceKey) {
                    $candidate = $product[$priceKey] ?? null;
                    $price = is_array($candidate) ? ($candidate['amount'] ?? $candidate['value'] ?? null) : $candidate;
                    if ($price !== null) break;
                }
            }
            $currency = is_array($rawPrice)
                ? ($rawPrice['currency_code'] ?? $rawPrice['currency'] ?? 'SAR')
                : ($product['currency'] ?? 'SAR');
            $rawDescription = $product['description'] ?? null;
            if (is_array($rawDescription)) $rawDescription = $rawDescription['en'] ?? $rawDescription['ar'] ?? null;
            $categoryNames = collect((array) ($product['categories'] ?? []))
                ->filter(fn ($category) => is_array($category))
                ->map(function (array $category): ?string {
                    $label = $category['name'] ?? null;
                    if (is_array($label)) $label = $label['en'] ?? $label['ar'] ?? null;
                    return is_string($label) && trim($label) !== '' ? trim($label) : null;
                })->filter()->unique()->take(5)->values()->all();
            $items[] = [
                'id' => $product['id'] ?? null,
                'sku' => $product['sku'] ?? null,
                'name' => trim($name) !== '' ? trim($name) : 'Unknown',
                'url' => data_get($product, 'urls.customer') ?? ($product['url'] ?? null),
                'price' => $price,
                'currency' => $currency,
                'quantity' => $product['quantity'] ?? $product['stock_quantity']
                    ?? (array_key_exists('is_available', $product) ? ($product['is_available'] ? 1 : 0) : null),
                'image_url' => $this->extractImageUrl($product),
                'description' => is_string($rawDescription) ? trim(strip_tags($rawDescription)) : null,
                'categories' => $categoryNames,
                'options' => $this->formatProductOptionsForCatalog($product['options'] ?? []),
            ];
        }

        return [
            'total_count'    => $pagination['total'] ?? count($products),
            'returned_count' => count($products),
            'per_page'       => $pagination['per_page'] ?? null,
            'current_page'   => $pagination['current_page'] ?? null,
            'items'          => array_slice($items, 0, max(1, min(50, $maxItems))),
        ];
    }

    /** Keep only customer-facing option labels and values from a Salla product. */
    private function formatProductOptionsForCatalog(mixed $rawOptions): array
    {
        if (!is_array($rawOptions)) return [];

        return collect($rawOptions)->filter(fn ($option) => is_array($option))
            ->map(function (array $option): array {
                $name = $option['name'] ?? null;
                if (is_array($name)) $name = $name['en'] ?? $name['ar'] ?? null;
                $values = collect($option['values'] ?? [])->filter(fn ($value) => is_array($value) && empty($value['is_out_of_stock']))
                    ->map(function (array $value): ?string {
                        $label = $value['name'] ?? null;
                        if (is_array($label)) $label = $label['en'] ?? $label['ar'] ?? null;
                        return is_string($label) && trim($label) !== '' ? trim($label) : null;
                    })->filter()->unique()->take(20)->values()->all();

                return ['name' => is_string($name) ? trim($name) : null, 'values' => $values];
            })->filter(fn ($option) => $option['values'] !== [])
            ->take(10)->values()->all();
    }

    /** Sanitize provider diagnostics before they enter application logs. */
    private function sanitizeProviderErrorMessage(string $message, array $requestData, string $accessToken): string
    {
        $sensitiveValues = [];
        $collect = function (mixed $value) use (&$collect, &$sensitiveValues): void {
            if (!is_array($value)) return;
            foreach ($value as $key => $nested) {
                if (is_string($nested) && in_array(strtolower((string) $key), [
                    'name', 'full_name', 'phone', 'mobile', 'email', 'address', 'address_line',
                    'postal_code', 'short_address', 'building_number', 'additional_number', 'street_number',
                ], true) && trim($nested) !== '') {
                    $sensitiveValues[] = trim($nested);
                }
                $collect($nested);
            }
        };
        $collect($requestData);
        foreach (array_unique($sensitiveValues) as $sensitiveValue) {
            $message = str_ireplace($sensitiveValue, '[redacted]', $message);
        }
        if ($accessToken !== '') $message = str_replace($accessToken, '[redacted]', $message);

        return mb_substr(\App\Services\OrderCheckoutService::maskSensitive($message), 0, 240);
    }

    /**
     * Safely extract a string image URL from any Salla product structure (handles string & array variants).
     */
    public function extractImageUrl(array $p): ?string
    {
        // Salla product responses expose `thumbnail` and `main_image` as URL
        // strings, and `images` as an array of objects with a `url` field.
        // Some API versions wrap image URLs in nested original/thumbnail data.
        foreach (['thumbnail', 'main_image', 'images', 'image', 'image_url'] as $key) {
            $url = $this->findImageUrl($p[$key] ?? null);
            if ($url) {
                return $url;
            }
        }

        return $this->findImageUrl($p['urls']['image'] ?? null);
    }

    private function findImageUrl(mixed $value): ?string
    {
        if (is_string($value) && preg_match('/^https?:\/\//i', $value)) {
            return $value;
        }

        if (!is_array($value)) {
            return null;
        }

        foreach (['url', 'src', 'link', 'original', 'standard_resolution', 'low_resolution', 'thumbnail'] as $key) {
            if (array_key_exists($key, $value)) {
                $url = $this->findImageUrl($value[$key]);
                if ($url) {
                    return $url;
                }
            }
        }

        foreach ($value as $nested) {
            $url = $this->findImageUrl($nested);
            if ($url) {
                return $url;
            }
        }

        return null;
    }

    /**
     * Normalise a raw GET /orders list response into a small, AI-safe structure.
     */
    public function formatOrdersListForAI(array $ordersResponse): array
    {
        $orders     = $ordersResponse['data'] ?? [];
        $pagination = $ordersResponse['pagination'] ?? [];

        return [
            'total_count'    => $pagination['total'] ?? count($orders),
            'returned_count' => count($orders),
            'per_page'       => $pagination['per_page'] ?? null,
            'current_page'   => $pagination['current_page'] ?? null,
            'items'          => array_map(function ($o) {
                return [
                    'id'           => $o['id'] ?? null,
                    'reference_id' => $o['reference_id'] ?? ($o['id'] ?? null),
                    'status'       => $o['status']['name'] ?? $o['status'] ?? 'Unknown',
                    'total'        => $o['total']['amount']       ?? null,
                    'currency'     => $o['total']['currency']     ?? 'SAR',
                ];
            }, array_slice($orders, 0, 10)),
        ];
    }

    /**
     * Resolve the order status to show the customer. Salla leaves a freshly
     * placed cash-on-delivery order in the "payment_pending" status until a
     * human updates it -- that status slug is accurate (nobody has paid
     * yet) but the store's label for it (e.g. "بإنتظار الدفع" / "awaiting
     * payment") reads to a COD customer as if they owe money online right
     * now, when in fact payment is only ever collected on delivery. Flag
     * that one specific case so the caller can add a clarifying note; every
     * other status keeps the store's own (possibly customized) label
     * completely untouched.
     *
     * @return array{name: string, slug: ?string, is_cod_awaiting_delivery: bool}
     */
    public function resolveOrderStatusForCustomer(array $order): array
    {
        $statusField = $order['status'] ?? null;
        $name = is_array($statusField)
            ? ($statusField['name'] ?? 'Unknown')
            : (is_string($statusField) && $statusField !== '' ? $statusField : 'Unknown');
        $slug = is_array($statusField) ? ($statusField['slug'] ?? null) : null;

        $paymentMethod = strtolower(trim((string) ($order['payment_method'] ?? '')));
        $isCod = in_array($paymentMethod, ['cod', 'cash_on_delivery'], true);
        $isCodAwaitingDelivery = $isCod && $slug === 'payment_pending';

        return [
            'name' => $name,
            'slug' => $slug,
            'is_cod_awaiting_delivery' => $isCodAwaitingDelivery,
        ];
    }

    /**
     * Fetch the shipment record (tracking number, courier, state) for an
     * order, if one exists yet. Returns null when there is no shipment,
     * the store hasn't granted the shipping.read scope, or the call fails
     * for any other reason -- callers must treat null as "not shipped
     * yet", never surface it to the customer as an error.
     */
    public function getShipmentForOrder(Channel $channel, int|string $orderId): ?array
    {
        try {
            $response = $this->apiCallForChannel($channel, 'GET', '/shipments', [
                'order_id' => $orderId,
                'per_page' => 1,
            ]);
            $shipments = $response['data'] ?? [];
            if (isset($shipments['id'])) {
                $shipments = [$shipments];
            }
            $shipment = $shipments[0] ?? null;
            return is_array($shipment) ? $shipment : null;
        } catch (\Exception $e) {
            Log::warning('SallaService: shipment lookup failed', [
                'channel_id' => $channel->id,
                'exception_type' => get_class($e),
            ]);
            return null;
        }
    }

    /**
     * Fetch the full order detail. The list endpoint used for lookup-by-
     * phone/reference does not include shipping_status, delivery_method or
     * cod -- only GET /orders/{id} does.
     */
    public function getOrderDetailForChannel(Channel $channel, int|string $orderId): ?array
    {
        try {
            $response = $this->apiCallForChannel($channel, 'GET', "/orders/{$orderId}", []);
            $data = $response['data'] ?? null;
            return is_array($data) ? $data : null;
        } catch (\Exception $e) {
            Log::warning('SallaService: order detail lookup failed', [
                'channel_id' => $channel->id,
                'exception_type' => get_class($e),
            ]);
            return null;
        }
    }

    /**
     * Build a customer-facing shipping description: tracking number +
     * courier + shipment state when a shipment has actually been created,
     * the store's own shipping_status when a shipment record doesn't exist
     * yet but the order detail has one, or an explicit "not shipped yet"
     * when neither is available. Never silently reports "shipped" without
     * evidence.
     *
     * @return array{shipped: bool, text: string, tracking_number?: string, courier?: string, state?: string}
     */
    public function describeShippingForCustomer(Channel $channel, array $order, string $language = 'english'): array
    {
        $isArabic = $language === 'arabic';
        $notShippedYet = $isArabic ? 'لم يتم شحن الطلب بعد' : 'Not shipped yet';

        $orderId = $order['id'] ?? null;
        if (!$orderId) {
            return ['shipped' => false, 'text' => $notShippedYet];
        }

        $shipment = $this->getShipmentForOrder($channel, $orderId);
        if ($shipment) {
            $tracking = trim((string) ($shipment['tracking_number'] ?? ''));
            $courier  = trim((string) ($shipment['courier_name'] ?? ''));
            $state    = trim((string) ($shipment['status'] ?? ''));
            if ($tracking !== '' && $tracking !== '0') {
                $text = $isArabic
                    ? "تم الشحن عبر {$courier} — رقم التتبع: {$tracking}" . ($state !== '' ? " (الحالة: {$state})" : '')
                    : "Shipped via {$courier} — tracking #{$tracking}" . ($state !== '' ? " (status: {$state})" : '');
                return ['shipped' => true, 'text' => $text, 'tracking_number' => $tracking, 'courier' => $courier, 'state' => $state];
            }
        }

        $detail = $this->getOrderDetailForChannel($channel, $orderId);
        $shippingStatus = $detail['shipping_status'] ?? null;
        $shippedLabels = [
            'shipped'          => ['ar' => 'تم شحن الطلب', 'en' => 'Shipped'],
            'delivering'       => ['ar' => 'الطلب في الطريق إليك', 'en' => 'Out for delivery'],
            'out_for_delivery' => ['ar' => 'الطلب في الطريق إليك', 'en' => 'Out for delivery'],
            'delivered'        => ['ar' => 'تم تسليم الطلب', 'en' => 'Delivered'],
        ];
        if ($shippingStatus && isset($shippedLabels[$shippingStatus])) {
            $text = $shippedLabels[$shippingStatus][$isArabic ? 'ar' : 'en'];
            return ['shipped' => true, 'text' => $text, 'state' => $shippingStatus];
        }

        return ['shipped' => false, 'text' => $notShippedYet];
    }

    public function formatOrderForAI(array $order): string
    {
        $orderNumber      = $order['reference_id'] ?? $order['id'] ?? 'N/A';
        $status           = $order['status']['name'] ?? $order['status'] ?? 'Unknown';
        $total            = $order['total']['amount'] ?? '0';
        $currency         = $order['total']['currency'] ?? 'SAR';
        $shippingStatus   = $order['shipping']['status']['name'] ?? 'Not shipped';
        $expectedDelivery = $order['shipping']['estimated_delivery'] ?? 'Not specified';

        $products = [];
        foreach ($order['items'] ?? [] as $item) {
            $products[] = ($item['product']['name'] ?? 'Unknown') . ' x' . ($item['quantity'] ?? 1);
        }

        return "Order #{$orderNumber}\nStatus: {$status}\nTotal: {$total} {$currency}\n" .
               "Products: " . implode(', ', $products) . "\n" .
               "Shipping Status: {$shippingStatus}\nExpected Delivery: {$expectedDelivery}";
    }

    public function verifyWebhookSignature(string $payload, ?string $signature): bool
    {
        if (empty($signature)) {
            Log::warning('Webhook signature is empty');
            return false;
        }
        $webhookSecret = config('services.salla.webhook_secret', env('SALLA_WEBHOOK_SECRET'));
        if (empty($webhookSecret)) {
            Log::error('SALLA_WEBHOOK_SECRET not configured');
            return false;
        }
        return hash_equals(hash_hmac('sha256', $payload, $webhookSecret), $signature);
    }

    /**
     * Normalize a phone into Salla's national mobile number and calling-code fields.
     */
    protected function normalizePhoneForCustomer(string $phone): array
    {
        $normalized = SallaPhoneHelper::normalize($phone);
        if ($normalized !== null) {
            return [
                'mobile_code_country' => $normalized['calling_code'],
                'mobile' => $normalized['national'],
            ];
        }

        // Fallback for unparseable phone
        $digits = preg_replace('/[^0-9]/', '', $phone);
        return ['mobile_code_country' => null, 'mobile' => $digits];
    }

    /**
     * Split a full name into first_name and last_name.
     * Handles Arabic names, multiple words, single names, and whitespace.
     */
    protected function splitFullName(string $fullName): array
    {
        $fullName = trim($fullName);
        if (empty($fullName)) {
            return ['first' => 'Customer', 'last' => ''];
        }

        $words = array_filter(explode(' ', $fullName));
        $count = count($words);

        if ($count === 1) {
            return ['first' => $words[0], 'last' => $words[0]];
        }

        // Multiple words: first word is first name, rest is last name
        $firstName = $words[0];
        $lastName = implode(' ', array_slice($words, 1));

        return ['first' => $firstName, 'last' => $lastName];
    }

}
