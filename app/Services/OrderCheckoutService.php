<?php

namespace App\Services;

use App\Helpers\SallaPhoneHelper;
use App\Models\Conversation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OrderCheckoutService
{
    /**
     * Required fields for order completion.
     */
    public const REQUIRED_FIELDS = ['full_name', 'phone', 'address'];

    /** Resolve city-level delivery coordinates without requiring a street match or map pin. */
    public function geocodeDeliveryAddress(string $address, ?string $phone = null): array
    {
        $normalizedAddress = trim(preg_replace('/\s+/', ' ', $address));
        $endpoint = rtrim((string) config('services.nominatim.endpoint'), '/');
        if ($normalizedAddress === '') {
            return ['status' => 'unavailable', 'coordinates' => null];
        }
        if ($endpoint === '') {
            Log::warning('Nominatim address lookup skipped because no endpoint is configured');
            return ['status' => 'unavailable', 'coordinates' => null];
        }

        $country = $this->deliveryCountryForAddress($normalizedAddress, $phone);
        if (!$country) {
            return ['status' => 'country_unknown', 'coordinates' => null];
        }
        $city = $this->extractDeliveryCity($normalizedAddress);
        if (!$city) {
            return ['status' => 'not_found', 'coordinates' => null];
        }
        $countryCodes = 'sa,ae,kw,qa,bh,om,ye,iq,sy,jo,lb,ps,eg,ly,tn,dz,ma,sd,so,dj,km,mr,eh';
        $cacheKey = 'nominatim:delivery-city:' . hash('sha256', mb_strtolower($city . ', ' . $country['name']));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $search = function (?string $allowedCountries, bool $global = false) use ($endpoint, $city, $country) {
                // Nominatim limits public usage to one request per second.
                // Share a throttle across queue workers and cache query results.
                return Cache::lock('nominatim:request-throttle', 15)->block(10, function () use ($endpoint, $city, $country, $allowedCountries, $global) {
                    $lastRequestAt = (float) Cache::get('nominatim:last-request-at', 0);
                    $waitMicroseconds = (int) max(0, (1 - (microtime(true) - $lastRequestAt)) * 1_000_000);
                    if ($waitMicroseconds > 0) {
                        usleep($waitMicroseconds);
                    }

                    $parameters = [
                        'city' => $city,
                        'format' => 'jsonv2',
                        'limit' => 1,
                        'addressdetails' => 1,
                    ];
                    if (!$global) {
                        $parameters['country'] = $country['name'];
                    }
                    if ($allowedCountries !== null) {
                        $parameters['countrycodes'] = $allowedCountries;
                    }

                    $response = Http::acceptJson()
                        ->withUserAgent('AutoReply/1.0')
                        ->connectTimeout(3)
                        ->timeout(10)
                        ->get($endpoint . '/search', $parameters);

                    Cache::put('nominatim:last-request-at', microtime(true), now()->addMinute());
                    return $response;
                });
            };

            $response = $search($countryCodes);
            if (!$response->successful()) {
                Log::warning('Nominatim address lookup failed', ['http_status' => $response->status()]);
                return ['status' => 'unavailable', 'coordinates' => null];
            }

            $results = $response->json();
            if (!is_array($results)) {
                return ['status' => 'unavailable', 'coordinates' => null];
            }
            if ($results === []) {
                // Retry unrestricted only after a successful but empty regional search.
                $response = $search(null, true);
                if (!$response->successful()) {
                    Log::warning('Nominatim global address lookup failed', ['http_status' => $response->status()]);
                    return ['status' => 'unavailable', 'coordinates' => null];
                }
                $results = $response->json();
            }

            if (!is_array($results)) {
                return ['status' => 'unavailable', 'coordinates' => null];
            }
            if ($results === []) {
                $result = ['status' => 'not_found', 'coordinates' => null];
                Cache::put($cacheKey, $result, now()->addMinutes(15));
                return $result;
            }

            $lat = $results[0]['lat'] ?? null;
            $lng = $results[0]['lon'] ?? null;
            if (!is_numeric($lat) || !is_numeric($lng)
                || (float) $lat < -90 || (float) $lat > 90
                || (float) $lng < -180 || (float) $lng > 180) {
                return ['status' => 'unavailable', 'coordinates' => null];
            }

            $result = [
                'status' => 'found',
                'coordinates' => ['lat' => (float) $lat, 'lng' => (float) $lng],
            ];
            Cache::put($cacheKey, $result, now()->addDays(30));
            return $result;
        } catch (\Throwable $e) {
            Log::warning('Nominatim address lookup unavailable', ['exception_type' => get_class($e), 'message' => self::maskSensitive($e->getMessage()), 'file' => basename($e->getFile()), 'line' => $e->getLine()]);
            return ['status' => 'unavailable', 'coordinates' => null];
        }
    }

    /** Extract a city from free-form address text for city-only geocoding. */
    private function extractDeliveryCity(string $address): ?string
    {
        // A confirmation or checkout command is never a delivery location, including
        // its comma-separated parts ("Yes, please confirm" -> "please confirm").
        if (self::isExplicitOrderConfirmation($address) || self::isCheckoutCommandText($address)) {
            return null;
        }
        $cities = [
            'Alexandria' => ['alexandria', 'al iskandariyya', 'iskandariya', 'الإسكندرية'],
            'Cairo' => ['cairo', 'القاهرة'],
            'Giza' => ['giza', 'al jizah', 'الجيزة'],
            'Port Said' => ['port said', 'بورسعيد'],
            'Mansoura' => ['mansoura', 'المنصورة'],
            'Tanta' => ['tanta', 'طنطا'],
            'Asyut' => ['asyut', 'assiut', 'أسيوط'],
            'Luxor' => ['luxor', 'الأقصر'],
            'Aswan' => ['aswan', 'أسوان'],
            'Suez' => ['suez', 'السويس'],
            'Ismailia' => ['ismailia', 'الإسماعيلية'],
            'Fayoum' => ['fayoum', 'الفَيُّوم', 'الفيوم'],
            'Riyadh' => ['riyadh', 'ar riyadh', 'الرياض'],
            'Jeddah' => ['jeddah', 'جدّة', 'جدة'],
            'Mecca' => ['mecca', 'makkah', 'مكة'],
            'Medina' => ['medina', 'madinah', 'المدينة المنورة'],
            'Dammam' => ['dammam', 'الدمام'],
            'Al Khobar' => ['al khobar', 'khobar', 'الخبر'],
            'Al Hofuf' => ['al hofuf', 'hofuf', 'al-hofuf', 'الهفوف'],
            'Taif' => ['taif', 'الطائف'],
            'Tabuk' => ['tabuk', 'تبوك'],
            'Abha' => ['abha', 'أبها'],
            'Dubai' => ['dubai', 'دبي'],
            'Abu Dhabi' => ['abu dhabi', 'أبو ظبي', 'أبوظبي'],
            'Sharjah' => ['sharjah', 'الشارقة'],
            'Kuwait City' => ['kuwait city', 'مدينة الكويت'],
            'Doha' => ['doha', 'الدوحة'],
            'Manama' => ['manama', 'المنامة'],
            'Muscat' => ['muscat', 'مسقط'],
            'Amman' => ['amman', 'عمان'],
            'Beirut' => ['beirut', 'بيروت'],
            'Baghdad' => ['baghdad', 'بغداد'],
            'Damascus' => ['damascus', 'دمشق'],
            'Tunis' => ['tunis', 'تونس'],
            'Algiers' => ['algiers', 'الجزائر'],
            'Casablanca' => ['casablanca', 'الدار البيضاء'],
            'Khartoum' => ['khartoum', 'الخرطوم'],
        ];

        foreach ($cities as $city => $aliases) {
            foreach ($aliases as $alias) {
                $pattern = '/(?<![\pL\pN])' . preg_quote($alias, '/') . '(?![\pL\pN])/iu';
                if (preg_match($pattern, $address)) {
                    return $city;
                }
            }
        }

        // If the user provided a comma-separated delivery address, the last
        // component before the country is the city. This supports cities that
        // are not in the common-name list above while keeping the lookup city-only.
        $parts = array_values(array_filter(array_map('trim', explode(',', $address))));
        if (count($parts) > 1) {
            $lastPart = end($parts);
            foreach (['Egypt', 'Saudi Arabia', 'United Arab Emirates', 'Kuwait', 'Qatar', 'Bahrain', 'Oman', 'Yemen', 'Iraq', 'Syria', 'Jordan', 'Lebanon', 'Palestine', 'Libya', 'Tunisia', 'Algeria', 'Morocco', 'Sudan', 'Somalia', 'Djibouti', 'Comoros', 'Mauritania', 'Western Sahara'] as $countryName) {
                if (strcasecmp($lastPart, $countryName) === 0) {
                    array_pop($parts);
                    break;
                }
            }

            $candidate = trim((string) end($parts));
            if ($this->looksLikeCityName($candidate)) {
                return $candidate;
            }
        }

        // A city-only reply is also a valid lookup query. It must be a plausible city
        // name: a confirmation or checkout command ("Yes, please confirm", "confirm
        // order") or ordinary chat ("I want this one") is never a city.
        if (count($parts) <= 1 && !preg_match('/\d/u', $address)
            && !self::isExplicitOrderConfirmation($address)
            && !self::isCheckoutCommandText($address)
            && $this->looksLikeCityName($address)) {
            return trim($address);
        }

        return null;
    }

    /**
     * A plausible city name for the comma-fallback: one to three words of letters,
     * with no digits, symbols, or street, building, or contact vocabulary. This stops
     * a leftover address fragment from being saved and sent to Salla as the city.
     */
    private function looksLikeCityName(string $candidate): bool
    {
        if ($candidate === '' || preg_match('/[\d@#\/]/u', $candidate)) {
            return false;
        }
        if (preg_match('/^[\p{L}][\p{L}\'’-]*(?:\s+[\p{L}][\p{L}\'’-]*){0,2}$/u', $candidate) !== 1) {
            return false;
        }

        return !preg_match(
            '/\b(?:street|st|road|rd|avenue|ave|building|bldg|block|floor|apt|apartment|flat|villa|district|neighbou?rhood|postal|zip|box|phone|mobile|address|name|near|opposite|behind)\b|شارع|طريق|حي|مبنى|عمارة|الدور|شقة|رقم|صندوق/iu',
            $candidate
        );
    }

    /** Determine the English country name to append to the geocoding query. */
    private function deliveryCountryForAddress(string $address, ?string $phone): ?array
    {
        $countries = [
            'sa' => ['name' => 'Saudi Arabia', 'aliases' => ['saudi arabia', 'ksa', 'السعودية'], 'dial' => '966'],
            'ae' => ['name' => 'United Arab Emirates', 'aliases' => ['united arab emirates', 'uae', 'الإمارات'], 'dial' => '971'],
            'kw' => ['name' => 'Kuwait', 'aliases' => ['kuwait', 'الكويت'], 'dial' => '965'],
            'qa' => ['name' => 'Qatar', 'aliases' => ['qatar', 'قطر'], 'dial' => '974'],
            'bh' => ['name' => 'Bahrain', 'aliases' => ['bahrain', 'البحرين'], 'dial' => '973'],
            'om' => ['name' => 'Oman', 'aliases' => ['oman', 'عمان'], 'dial' => '968'],
            'ye' => ['name' => 'Yemen', 'aliases' => ['yemen', 'اليمن'], 'dial' => '967'],
            'iq' => ['name' => 'Iraq', 'aliases' => ['iraq', 'العراق'], 'dial' => '964'],
            'sy' => ['name' => 'Syria', 'aliases' => ['syria', 'سوريا'], 'dial' => '963'],
            'jo' => ['name' => 'Jordan', 'aliases' => ['jordan', 'الأردن'], 'dial' => '962'],
            'lb' => ['name' => 'Lebanon', 'aliases' => ['lebanon', 'لبنان'], 'dial' => '961'],
            'ps' => ['name' => 'Palestine', 'aliases' => ['palestine', 'فلسطين'], 'dial' => '970'],
            'eg' => ['name' => 'Egypt', 'aliases' => ['egypt', 'مصر'], 'dial' => '20'],
            'ly' => ['name' => 'Libya', 'aliases' => ['libya', 'ليبيا'], 'dial' => '218'],
            'tn' => ['name' => 'Tunisia', 'aliases' => ['tunisia', 'تونس'], 'dial' => '216'],
            'dz' => ['name' => 'Algeria', 'aliases' => ['algeria', 'الجزائر'], 'dial' => '213'],
            'ma' => ['name' => 'Morocco', 'aliases' => ['morocco', 'المغرب'], 'dial' => '212'],
            'sd' => ['name' => 'Sudan', 'aliases' => ['sudan', 'السودان'], 'dial' => '249'],
            'so' => ['name' => 'Somalia', 'aliases' => ['somalia', 'الصومال'], 'dial' => '252'],
            'dj' => ['name' => 'Djibouti', 'aliases' => ['djibouti', 'جيبوتي'], 'dial' => '253'],
            'km' => ['name' => 'Comoros', 'aliases' => ['comoros', 'جزر القمر'], 'dial' => '269'],
            'mr' => ['name' => 'Mauritania', 'aliases' => ['mauritania', 'موريتانيا'], 'dial' => '222'],
            'eh' => ['name' => 'Western Sahara', 'aliases' => ['western sahara', 'الصحراء الغربية'], 'dial' => null],
        ];

        $addressLower = mb_strtolower($address);
        foreach ($countries as $country) {
            foreach ($country['aliases'] as $alias) {
                if (mb_stripos($addressLower, mb_strtolower($alias)) !== false) {
                    return $country;
                }
            }
        }

        // The destination city is stronger evidence than the customer's SIM
        // country. This matters when, for example, an Egyptian number is used
        // for delivery to Riyadh. Keep this list aligned with the city aliases
        // accepted by extractDeliveryCity().
        $city = mb_strtolower((string) $this->extractDeliveryCity($address));
        $cityCountry = [
            'Saudi Arabia' => ['riyadh', 'jeddah', 'mecca', 'medina', 'dammam', 'al khobar', 'al hofuf', 'taif', 'tabuk', 'abha'],
            'Egypt' => ['alexandria', 'cairo', 'giza', 'port said', 'mansoura', 'tanta', 'asyut', 'luxor', 'aswan', 'suez', 'ismailia', 'fayoum'],
            'United Arab Emirates' => ['dubai', 'abu dhabi', 'sharjah'],
            'Kuwait' => ['kuwait city'], 'Qatar' => ['doha'], 'Bahrain' => ['manama'], 'Oman' => ['muscat'],
            'Jordan' => ['amman'], 'Lebanon' => ['beirut'], 'Iraq' => ['baghdad'], 'Syria' => ['damascus'],
            'Tunisia' => ['tunis'], 'Algeria' => ['algiers'], 'Morocco' => ['casablanca'], 'Sudan' => ['khartoum'],
        ];
        foreach ($cityCountry as $countryName => $cities) {
            if (in_array($city, $cities, true)) {
                foreach ($countries as $country) {
                    if ($country['name'] === $countryName) {
                        return $country;
                    }
                }
            }
        }

        $phoneDigits = preg_replace('/\D+/', '', (string) $phone);
        if (str_starts_with($phoneDigits, '00')) {
            $phoneDigits = substr($phoneDigits, 2);
        }
        if (preg_match('/^01[0125]\d{8}$/', $phoneDigits)) {
            return $countries['eg'];
        }
        if (preg_match('/^05\d{8}$/', $phoneDigits)) {
            return $countries['sa'];
        }
        foreach ($countries as $country) {
            if ($country['dial'] && str_starts_with($phoneDigits, $country['dial'])) {
                return $country;
            }
        }

        return null;
    }

    /**
     * True when the text is a checkout command (confirm, cancel, summary) rather than
     * data. Commands must never be stored or used as a delivery city or address.
     */
    public static function isCheckoutCommandText(string $text): bool
    {
        $normalized = mb_strtolower(trim($text));
        $normalized = preg_replace('/[\s!.?؟،,]+$/u', '', $normalized) ?? $normalized;

        return (bool) preg_match(
            '/^(?:confirm(?:\s+order)?|cancel(?:\s+order)?|summary|تأكيد(?:\s+الطلب)?|ملخص(?:\s+الطلب)?|إلغاء(?:\s+الطلب)?|الغاء(?:\s+الطلب)?)$/u',
            $normalized
        );
    }

    public function resolveDeliveryLocation(string $address, ?string $phone = null): array
    {
        $country = $this->deliveryCountryForAddress($address, $phone);

        return [
            'city' => $this->extractDeliveryCity($address),
            'country' => $country['name'] ?? null,
        ];
    }

    /**
     * Extract order fields from incoming message text and merge with existing checkout_state.
     */
    public function extractAndMergeState(Conversation $conversation, string $incomingText, ?array $referencedProduct = null, bool $addressWasRequested = false): array
    {
        $existingState = is_array($conversation->checkout_state) ? $conversation->checkout_state : [];

        // A new explicit order from a product reference starts a fresh option
        // selection, even if it is the same product as a previous checkout.
        // Otherwise a prior size/color can silently leak into the next order.
        $startsNewReferencedOrder = $referencedProduct
            && \App\Services\ShopifyOrderIntent::wantsToOrder($incomingText)
            // "Confirm order" refers to the already persisted summary, even
            // though it contains an order verb. Never reset that summary into
            // a brand-new checkout while handling the confirmation turn.
            && !self::isExplicitOrderConfirmation($incomingText)
            && ($existingState['confirmation_state'] ?? null) !== 'confirmation_pending';
        if ($startsNewReferencedOrder) {
            foreach ([
                'salla_options', 'salla_option_titles', 'commerce_variant_id',
                'commerce_variant_title', 'salla_variant_id', 'salla_variant_title',
                'salla_variant_price', 'salla_shipping_quote', 'confirmation_summary_message_id',
                'confirmation_summary_fingerprint', 'confirmation_summary_sent_at',
                'order_id', 'order_number', 'order_fingerprint', 'order_product_id',
                'order_connection_id', 'failed_order_attempts', 'provider_attempt_status',
            ] as $key) {
                unset($existingState[$key]);
            }
            unset($existingState['status'], $existingState['external_source']);
            $existingState['confirmation_state'] = 'selecting_salla_option';
        }

        // A completed order belongs to the exact product and store that were
        // confirmed. Starting checkout for another referenced product must
        // discard the old order identity before the new product is merged.
        if ($referencedProduct) {
            $newProductId = (string) ($referencedProduct['commerce_external_id']
                ?? $referencedProduct['salla_product_id'] ?? '');
            $oldProductId = (string) ($existingState['order_product_id']
                ?? $existingState['commerce_external_id'] ?? $existingState['salla_product_id'] ?? '');
            $newConnectionId = (string) ($referencedProduct['commerce_channel_id'] ?? '');
            $oldConnectionId = (string) ($existingState['order_connection_id']
                ?? $existingState['commerce_channel_id'] ?? '');
            $productChanged = ($newProductId !== '' && $oldProductId !== '' && $newProductId !== $oldProductId)
                || ($newConnectionId !== '' && $oldConnectionId !== '' && $newConnectionId !== $oldConnectionId);

            if ($productChanged) {
                foreach ([
                    'order_id', 'order_number', 'order_fingerprint', 'order_product_id',
                    'order_connection_id', 'status', 'confirmation_state', 'external_source',
                    'failed_order_attempts', 'confirmation_summary_message_id',
                    'confirmation_summary_fingerprint', 'confirmation_summary_sent_at',
                ] as $key) {
                    unset($existingState[$key]);
                }
            }
        }

        // Normalize legacy field names to canonical standard (phone, full_name)
        if (empty($existingState['phone']) && !empty($existingState['customer_phone'])) {
            $existingState['phone'] = $existingState['customer_phone'];
        }
        if (empty($existingState['full_name']) && !empty($existingState['customer_name'])) {
            $existingState['full_name'] = $existingState['customer_name'];
        }
        if (empty($existingState['email']) && !empty($existingState['customer_email'])) {
            $existingState['email'] = $existingState['customer_email'];
        }

        // Drop stored phone values that are not real numbers (for example a placeholder
        // or a platform ID saved by an earlier turn).
        $existingState = self::sanitizeStoredPhone($existingState);

        // 1. Extract phone number
        $extractedPhone = null;
        $phoneSearchText = preg_replace('/(?:postal|zip)\s*(?:code)?\s*[:#-]?\s*[A-Z0-9-]{3,12}/i', '', $incomingText);
        $hasKnownPhone = !empty($existingState['phone'] ?? $existingState['customer_phone'] ?? null);
        $explicitPhoneContext = preg_match('/\b(?:phone|mobile|telephone|tel)\b/i', $incomingText)
            || preg_match('/(?:رقم الهاتف|رقم الجوال|رقمي)/u', $incomingText)
            || preg_match('/^\s*(?:\+|00)/', $incomingText);
        $phoneCandidates = [];
        if (!$hasKnownPhone || $explicitPhoneContext) {
            // Prefer a number explicitly labeled as the phone. A long customer
            // message can contain building, postal, and coordinate numbers
            // before the phone, so taking the first numeric substring is unsafe.
            if (preg_match('/\b(?:phone|mobile|telephone|tel)\b\s*(?:(?:number|is|no\.)\s*|[:#-]\s*)?((?:\+|00)?[0-9][0-9().\s-]{6,22})/i', $phoneSearchText, $labeledPhone)) {
                $phoneCandidates[] = trim($labeledPhone[1]);
            }
            if (preg_match('/(?:\+|00)?[0-9][0-9().\s-]{6,22}/', $phoneSearchText, $pm)) {
                $phoneCandidates[] = trim($pm[0]);
            }
        }

        foreach (array_unique($phoneCandidates) as $candidate) {
            // The candidate class allows '.', so a sentence-final period is
            // captured as part of the number. Strip trailing punctuation only.
            $candidate = rtrim(trim($candidate), " .()-");
            $digits = preg_replace('/\D+/', '', $candidate);
            $international = str_starts_with($candidate, '+') || str_starts_with($candidate, '00');
            $knownNationalFormat = preg_match('/^01[0125][0-9]{8}$/', $digits)
                || preg_match('/^05[0-9]{8}$/', $digits);
            $knownInternationalPrefix = preg_match('/^(?:966|971|965|974|973|968|967|962|961|964|20)[0-9]{7,12}$/', $digits);
            if (strlen($digits) >= 8 && strlen($digits) <= 15
                && ($international || $knownNationalFormat || $knownInternationalPrefix)) {
                $extractedPhone = $candidate;
                break;
            }
        }

        // Contact and delivery data that Salla requires at order submission.
        $extractedEmail = null;
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $incomingText, $em)) {
            $extractedEmail = strtolower($em[0]);
        }

        $extractedPostalCode = null;
        if (preg_match('/(?:postal|zip)\s*(?:code)?\s*(?:(?:is|equals?)\s+|[:#-]\s*)?([A-Z0-9-]{3,12})/i', $incomingText, $postalMatch)) {
            $extractedPostalCode = trim($postalMatch[1]);
        } elseif (empty($existingState['postal_code']) && preg_match('/^\s*([0-9]{4,10})\s*$/', $incomingText, $postalMatch)) {
            // A bare numeric reply is accepted only while Salla is missing a postal code.
            $extractedPostalCode = $postalMatch[1];
        }

        $extractedCoordinates = null;
        $decodedText = rawurldecode($incomingText);
        $hasLocationContext = (bool) preg_match('/\b(?:map|maps|pin|coordinates?|latitude|longitude)\b/i', $decodedText);
        $hasCoordinates = preg_match('/!3d(-?\d{1,2}(?:\.\d+)?)!4d(-?\d{1,3}(?:\.\d+)?)/i', $decodedText, $coordinateMatch)
            || ($hasLocationContext && preg_match('/(?:@|q=|[?&]|coordinates?\s*[:=]?|pin\s*[:=]?)\s*(-?\d{1,2}(?:\.\d+)?)\s*[,;]\s*(-?\d{1,3}(?:\.\d+)?)/i', $decodedText, $coordinateMatch))
            || preg_match('/\b(-?\d{1,2}\.\d{3,})\s*,\s*(-?\d{1,3}\.\d{3,})\b/', $decodedText, $coordinateMatch);

        // Google Maps short links hide coordinates behind redirects.
        if (!$hasCoordinates && ($expandedMapsUrl = $this->expandGoogleMapsShortLink($incomingText))) {
            $hasCoordinates = preg_match('/!3d(-?\d{1,2}(?:\.\d+)?)!4d(-?\d{1,3}(?:\.\d+)?)/i', $expandedMapsUrl, $coordinateMatch)
                || preg_match('/(?:@|q=|[?&])\s*(-?\d{1,2}(?:\.\d+)?)\s*[,;]\s*(-?\d{1,3}(?:\.\d+)?)/i', $expandedMapsUrl, $coordinateMatch);
        }

        if ($hasCoordinates) {
            $latitude = (float) $coordinateMatch[1];
            $longitude = (float) $coordinateMatch[2];
            if ($latitude >= -90 && $latitude <= 90 && $longitude >= -180 && $longitude <= 180) {
                $extractedCoordinates = ['lat' => $latitude, 'lng' => $longitude];
            }
        }

        // Preserve an explicitly named delivery city as its own field. Salla's
        // city lookup must use this customer input instead of fuzzy matching
        // noisy street text (which can select a different city).
        $extractedDeliveryCity = $this->extractDeliveryCity((string) $incomingText);

        $extractedBuildingNumber = self::extractBuildingNumber((string) $incomingText);
        $extractedPoBox = self::extractPoBox((string) $incomingText);

        // Block and district (Saudi National Address components) were being
        // parsed only ephemerally inside computeFieldStatus() for the
        // missing-field check, and never actually written into persisted
        // checkout_state. That made them IMPOSSIBLE for a customer to ever
        // satisfy once Salla required them — a guaranteed infinite loop.
        // Extract them here, the same way every other field is, so a reply
        // like "block 5" or "district An Nuzha" is actually saved.
        $parsedAddressExtras = \App\Services\SallaAddressParser::parse((string) $incomingText);
        $extractedBlock = $parsedAddressExtras['block'] ?? null;
        $extractedDistrict = $parsedAddressExtras['district'] ?? null;

        $extractedShortAddress = null;
        if (!empty($parsedAddressExtras['short_address'])) {
            $extractedShortAddress = strtoupper((string) $parsedAddressExtras['short_address']);
        } elseif (preg_match('/(?:short\s+(?:national\s+)?address|national\s+(?:short\s+)?address(?:\s+(?:code|number))?|العنوان\s*(?:الوطني\s*)?(?:المختصر|القصير))\s*(?:(?:is|equals?)\s+|[:#=-]\s*)?([A-Z0-9]{4,12})/iu', $incomingText, $shortAddressMatch)) {
            $extractedShortAddress = strtoupper($shortAddressMatch[1]);
        }

        $extractedAdditionalNumber = null;
        if (!empty($parsedAddressExtras['additional_number'])) {
            $extractedAdditionalNumber = trim((string) $parsedAddressExtras['additional_number']);
        } elseif (preg_match('/(?:additional number|secondary number|الرقم الإضافي(?:\s*(?:للمبنى|للعنوان))?)\s*(?:(?:is|equals?)\s+|[:#-]\s*)?([A-Z0-9-]{2,12})/iu', $incomingText, $additionalNumberMatch)) {
            $extractedAdditionalNumber = trim($additionalNumberMatch[1]);
        }

        // 2. Extract full name heuristics (if message is a name response or contains name patterns)
        $extractedName = null;
        // Accept names supplied with an explicit label, including when the
        // same message also contains phone/address fields. Stop at the next
        // labeled field so contact details can never leak into the name.
        if (preg_match(
            '/(?:\bfull\s+name\b|\bname\b|الاسم\s+الكامل|الاسم|اسمي)\s*(?:(?:is|هو)\s+|[:=]\s*)?([\p{L}][\p{L}\x{2019}\x{27}-]*(?:\s+[\p{L}][\p{L}\x{2019}\x{27}-]*){0,3})(?=\s*(?:[,;|]|\band\s+(?:my\s+)?(?:phone|mobile|address|email)\b|\b(?:phone|mobile|telephone|address|email)\b|\s+و\s*(?:رقم\s*)?(?:الجوال|الهاتف|العنوان|البريد)|$))/iu',
            $incomingText,
            $labeledName
        )) {
            $candidate = trim($labeledName[1]);
            if (!preg_match('/^(?:phone|mobile|address|email|الاسم|الجوال|الهاتف)$/iu', $candidate)) {
                $extractedName = $candidate;
            }
        }
        $namePatterns = [
            '/(?:my name is|i am|name is|اسمى|اسمي|أنا|انا|اسمي هو|معاكم)\s+([A-Za-z\x{0600}-\x{06FF}\s]{2,40})/ui',
        ];
        foreach ($namePatterns as $pattern) {
            if ($extractedName !== null) {
                break;
            }
            if (preg_match($pattern, $incomingText, $nm)) {
                $candidate = trim($nm[1]);
                if (strlen($candidate) >= 2 && !preg_match('/(?:order|buy|help|address|phone|price|product|طلب|شراء|عنوان|هاتف|جوال)/ui', $candidate)) {
                    $extractedName = $candidate;
                    break;
                }
            }
        }

        // Customers often provide all checkout details in one sentence without
        // labels around the name (for example, "Alex Rivera Stone and the
        // phone number is [phone] and the address is ..."). Extract only the
        // leading name segment; never let later address/phone words become part
        // of the name or fall through as customer-provided text.
        if (!$extractedName && empty($existingState['full_name'])
            && preg_match('/\b(?:phone|mobile|telephone|tel|address|delivery\s+address|email)\b|رقم\s*(?:الهاتف|الجوال)|(?:الهاتف|الجوال)\s*رقم/iu', $incomingText)) {
            $leadingSegment = preg_split(
                '/\s+(?:(?:and|و)\s+)?(?:the\s+)?(?:phone|mobile|telephone|tel|email)\b|\s+(?:و\s*)?(?:رقم\s*)?(?:الهاتف|الجوال)/iu',
                trim($incomingText),
                2
            )[0] ?? '';
            $leadingSegment = preg_replace(
                '/^(?:(?:that\x{2019}s|that\x{27}s|that is|this is|here is)\s+)?(?:the\s+)?(?:full\s+)?address(?:\s+is)?\s*[:,-]?\s*/iu',
                '',
                $leadingSegment
            ) ?? $leadingSegment;
            $candidate = trim(preg_replace('/^(?:(?:my name is|name is|اسمي(?:\s+هو)?|أنا|انا)\s+)/iu', '', $leadingSegment), " \t\n\r\0\x0B,;:-");
            $candidate = preg_replace('/\s+(?:and|و)\s*$/iu', '', $candidate) ?? $candidate;
            if (preg_match('/^(?:[\p{L}][\p{L}\x{2019}\x{27}-]*\s+){1,3}[\p{L}][\p{L}\x{2019}\x{27}-]*$/u', $candidate)
                && !preg_match('/(?:order|buy|help|phone|address|price|product|dress|the|this|that|طلب|شراء|عنوان|هاتف|جوال|الفستان)/ui', $candidate)) {
                $extractedName = $candidate;
            }
        }

        // Fallback for short name replies. A one-word reply is too ambiguous:
        // it is often a city (for example, "Hofuf") when the customer was
        // sending an address. One-word names are still accepted through the
        // explicit "my name is X" pattern above.
        if (!$extractedName && empty($existingState['full_name'])) {
            $words = array_filter(explode(' ', trim($incomingText)));
            if (
                count($words) >= 2
                && count($words) <= 4
                && !preg_match('/[\r\n]/u', $incomingText)
                && !preg_match('/[0-9@]/', $incomingText)
                && !preg_match('/https?:\/\/|maps\.app|maps\.google/i', $incomingText)
                && !preg_match('/\b(?:p\.?\s*o\.?\s*box|post(?:al)?\s*code|street|road|district|neighborhood|city|saudi\s+arabia|hofuf|riyadh|jeddah|mecca|dammam|address)\b|صندوق\s+البريد|الرمز\s+البريدي|شارع|حي|مدينة/iu', $incomingText)
            ) {
                $textLower = mb_strtolower(trim($incomingText));
                if (!preg_match('/(?:hi|hello|hey|yes|no|ok|sure|thanks?|great|good|perfect|nice|cool|awesome|excellent|wonderful|fine|please|order|buy|address|confirm|products?|items?|images?|pictures?|photos?|the dress|this one|that one|dress|see|view|show|list|help|catalogue|catalog|مرحبا|سلام|نعم|شكرا|اريد|طلب|تأكيد|تم|اكد|الفستان|هذا|هذه)/ui', $textLower)) {
                    $extractedName = trim($incomingText);
                }
            }
        }

        // 3. Extract address heuristics — ONLY from explicit address statements.
        // Prefer a real address declaration over generic wording such as
        // "that's the full address ...". The old broad `address` alternative
        // matched that first occurrence and swallowed the customer's name,
        // phone, and the later actual address into one geocoding query.
        $extractedAddress = null;
        $addressCuePattern = '/(?<!short\s)(?<!national\s)\b(?:my\s+address\s+is|delivery\s+address(?:\s+is)?|address\s+is|address|العنوان|عنواني|live\s+in|located\s+at)\b\s*[:\-]?\s*|\b(?:حي|شارع|مدينة|محافظة|الرياض|جدة|مكة|الدمام|القاهرة|الإسكندرية)\b\s*/iu';
        if (preg_match_all($addressCuePattern, $incomingText, $addressMatches, PREG_OFFSET_CAPTURE)) {
            // Use the last address label so repeated phrases don't cause the
            // earlier conversational filler to be stored as the address.
            $lastCue = end($addressMatches[0]);
            $candidate = trim(substr($incomingText, $lastCue[1] + strlen($lastCue[0])));
            if ($this->isAcceptableAddressValue($candidate, $addressWasRequested)) {
                $extractedAddress = $candidate;
            }
        }
        if ($extractedAddress !== null) {
            $extractedAddress = \App\Services\SallaAddressParser::cleanAddress($extractedAddress);
        }

        // When a product is already in checkout and the customer still owes an
        // address, they often answer with only the address (without repeating
        // "my address is"). Accept recognizable street/city formats in that
        // narrow context; never treat arbitrary chat as a delivery address.
        if (!$extractedAddress
            && !empty($existingState['salla_product_id'])
            && empty($existingState['address'])
            && empty($existingState['customer_address'])
            && $this->isAcceptableAddressValue($incomingText, $addressWasRequested)
            && ($this->looksLikeDeliveryAddress($incomingText) || $addressWasRequested)) {
            $extractedAddress = trim($incomingText);
        }

        // NEVER infer address from arbitrary conversation text.
        // Address must come from an explicit address statement or AI-validated extraction.

        // Phone: NEVER use sender_id (Instagram/Meta ID) as phone number.
        // Only use explicitly extracted phone or previously stored phone.
        $existingPhone = $existingState['phone'] ?? null;
        // A platform display name is not a verified delivery name. Only keep
        // a name the customer explicitly supplied in checkout state.
        $existingName  = $existingState['full_name'] ?? null;
        $existingAddress = \App\Services\SallaAddressParser::cleanAddress((string) (
            $existingState['address'] ?? $existingState['customer_address'] ?? ''
        ));
        $existingAddressLine = \App\Services\SallaAddressParser::cleanAddress((string) ($existingState['address_line'] ?? ''));
        $mergedAddress = $extractedAddress ?? $existingAddress;

        $extractedQuantity = null;
        if (preg_match('/\b(?:quantity|qty)\s*[:=]?\s*(\d{1,2})\b|\b(\d{1,2})\s*[x×]\s*(?:items?|pieces?|units?)?\b|(?:الكمية|عدد القطع|العدد)\s*[:=]?\s*(\d{1,2})/iu', $incomingText, $quantityMatch)) {
            $quantityValue = (int) (($quantityMatch[1] ?? '') ?: (($quantityMatch[2] ?? '') ?: ($quantityMatch[3] ?? '')));
            if ($quantityValue >= 1 && $quantityValue <= 100) $extractedQuantity = $quantityValue;
        }

        // Merge fields: preserve existing values if new extraction is null (NO OVERWRITING WITH NULL!)
        $mergedState = array_merge($existingState, array_filter([
            'salla_product_id' => $referencedProduct['salla_product_id'] ?? ($existingState['salla_product_id'] ?? null),
            'commerce_external_id' => $referencedProduct['commerce_external_id'] ?? ($existingState['commerce_external_id'] ?? null),
            'commerce_channel_id' => $referencedProduct['commerce_channel_id'] ?? ($existingState['commerce_channel_id'] ?? null),
            'sku'              => $referencedProduct['sku']              ?? ($existingState['sku']              ?? null),
            'product_name'     => $referencedProduct['name']             ?? ($existingState['product_name']     ?? null),
            'product_price'    => $referencedProduct['price']            ?? ($existingState['product_price']    ?? null),
            'product_currency' => $referencedProduct['currency']         ?? ($existingState['product_currency'] ?? null),
            'salla_product_options' => $referencedProduct['options'] ?? ($existingState['salla_product_options'] ?? null),
            'product_choice_number' => $referencedProduct['display_number'] ?? ($existingState['product_choice_number'] ?? null),
            'quantity'         => $extractedQuantity                    ?? ($existingState['quantity'] ?? 1),
            'full_name'        => $extractedName                     ?? $existingName,
            'phone'            => $extractedPhone                    ?? $existingPhone,
            'customer_phone'   => $extractedPhone                    ?? $existingPhone, // Alias for backward compatibility
            'address'          => $mergedAddress,
            'delivery_city'    => $extractedDeliveryCity ?? ($existingState['delivery_city'] ?? null),
            'email'            => $extractedEmail                    ?? ($existingState['email']             ?? null),
            'customer_email'   => $extractedEmail                    ?? ($existingState['customer_email']    ?? $existingState['email'] ?? null),
            'postal_code'      => $extractedPostalCode               ?? ($existingState['postal_code']       ?? null),
            'geo_coordinates'  => $extractedCoordinates              ?? ($existingState['geo_coordinates']   ?? null),
            'building_number'  => $extractedBuildingNumber           ?? ($existingState['building_number']   ?? null),
            'street_number'    => $parsedAddressExtras['street_number'] ?? ($existingState['street_number'] ?? null),
            'address_line'     => $mergedAddress ?? $extractedAddress ?? $existingAddressLine ?? $parsedAddressExtras['address_line'] ?? null,
            'po_box'           => $extractedPoBox                    ?? ($existingState['po_box']            ?? null),
            'block'            => $extractedBlock                    ?? ($existingState['block']             ?? null),
            'district'         => $extractedDistrict                 ?? ($existingState['district']          ?? null),
            'short_address'    => $extractedShortAddress             ?? ($existingState['short_address']     ?? null),
            'additional_number'=> $extractedAdditionalNumber         ?? ($existingState['additional_number'] ?? null),
            'updated_at'       => now()->toISOString(),
        ], fn($v) => !is_null($v) && $v !== ''));

        // Persist address facts parsed from the address itself. Computing
        // field status used to fill these values only in a temporary copy, so
        // the postal code appeared "missing" again on the next turn and never
        // reached the Salla order payload. The parser only fills explicit
        // values (including a five-digit postal code) and does not invent a
        // block or other address component.
        if (!empty($mergedState['salla_product_id'])) {
            $mergedState = SallaAddressParser::fillMissing($mergedState);
        }

        // A plain greeting ("Hi") or catalogue request ("Can i see the images")
        // must NOT create a phantom order context. checkout_state only becomes
        // meaningful once real order data exists (product selection or
        // collected customer fields) — never from arbitrary chatter.
        $hasOrderData = !empty($mergedState['salla_product_id'])
            || !empty($mergedState['product_name'])
            || !empty($mergedState['product_price'])
            || !empty($mergedState['full_name'])
            || !empty($mergedState['phone'])
            || !empty($mergedState['address'])
            || !empty($mergedState['order_id'])
            || !empty($mergedState['status'])
            || !empty($mergedState['confirmation_state'])
            || !empty($mergedState['external_source']);

        if (!$hasOrderData) {
            return [];
        }

        // Default currency applies only once a product is actually in the order context
        if (empty($mergedState['product_currency'])
            && (!empty($mergedState['salla_product_id']) || !empty($mergedState['product_name']))) {
            $mergedState['product_currency'] = 'SAR';
        }

        return $mergedState;
    }

    /** Reject ordinary questions/actions as address values, even during checkout. */
    public function isAcceptableAddressValue(string $candidate, bool $addressWasRequested = false): bool
    {
        $candidate = trim($candidate);
        if (mb_strlen($candidate) < 4
            || preg_match('/^(?:hi|hello|hey|yes|no|ok|sure|thanks|the dress|this one|that one|مرحبا|سلام|نعم|لا|حسنا|شكرا|الفستان|هذا|هذه)$/ui', $candidate)) {
            return false;
        }

        $hasAddressShape = $this->looksLikeDeliveryAddress($candidate);
        $isAddressControlQuestion = (bool) preg_match(
            '/[?؟]|\b(?:can|could|may|how|what|where|why|change|update|edit|correct|cancel|stop)\b|(?:هل|ممكن|ازاي|كيف|أغير|اغير|تعديل|تغيير|إلغاء|الغاء|ألغي|الغي|أوقف|اوقف)/iu',
            $candidate
        );

        if ($isAddressControlQuestion && !$hasAddressShape) {
            return false;
        }

        return $hasAddressShape || $addressWasRequested;
    }

    /** Address-like structure: location terms, a numbered street/building, or multiple address components. */
    private function looksLikeDeliveryAddress(string $text): bool
    {
        $text = trim($text);
        if (mb_strlen($text) < 8) {
            return false;
        }

        $hasLocationTerm = (bool) preg_match(
            '/\b(?:street|st\.?|road|rd\.?|avenue|ave\.?|district|neighborhood|city|building|block|floor|riyadh|jeddah|mecca|makkah|dammam|cairo|giza|alexandria|saudi arabia)\b|(?:شارع|طريق|حي|مدينة|محافظة|مبنى|عمارة|الدور|الرياض|جدة|مكة|مكه|الدمام|القاهرة|الإسكندرية)/iu',
            $text
        );
        $hasNumberedAddress = (bool) preg_match('/(?:^|[,،\s])\d{1,5}\s+\p{L}|\p{L}[^,،\n]{0,40}\s+\d{1,5}(?:[,،\s]|$)/u', $text);
        // A phone number is not an address component: 'My name is X, phone 0115...' has a comma,
        // letters and digits, but no address. Digits inside a phone-number run do not count.
        $withoutPhone = preg_replace('/\+?\d[\d\s\-]{6,}\d/u', ' ', $text) ?? $text;
        $hasMultipleComponents = preg_match_all('/[,،\n]/u', $text) >= 1
            && preg_match('/\p{L}/u', $text)
            && preg_match('/\d/u', $withoutPhone);

        return $hasLocationTerm || $hasNumberedAddress || $hasMultipleComponents;
    }

    /** Merge AI-extracted checkout spans only when each value occurs in the latest customer message. */
    public function mergeVerifiedAiFields(array $state, array $fields, string $incomingText): array
    {
        $normalize = static function (string $value): string {
            $value = mb_strtolower($value);
            $value = strtr($value, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي']);
            $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $value) ?? $value;
            return preg_replace('/[^\p{L}\p{N}]+/u', '', $value) ?? '';
        };

        $normalizedMessage = $normalize($incomingText);
        if ($normalizedMessage === '') {
            return $state;
        }

        $limits = [
            'full_name' => 120, 'phone' => 32, 'email' => 254, 'address' => 500,
            'postal_code' => 16, 'building_number' => 24, 'street_number' => 24, 'block' => 80,
            'district' => 100, 'short_address' => 16, 'additional_number' => 16,
        ];
        foreach ($limits as $field => $maxLength) {
            $candidate = $fields[$field] ?? null;
            if (!is_string($candidate)) {
                continue;
            }
            $candidate = trim($candidate);
            $normalizedCandidate = $normalize($candidate);
            if ($candidate === '' || mb_strlen($candidate) > $maxLength || $normalizedCandidate === '') {
                continue;
            }
            // The model may identify and trim a phrase, but it cannot add or
            // normalize a fact into existence. It must point to a literal span.
            if (!str_contains($normalizedMessage, $normalizedCandidate)) {
                continue;
            }
            if ($field === 'phone') {
                $candidate = strtr($candidate, [
                    '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                    '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                    '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                    '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
                ]);
                if (!self::isValidPhone($candidate)) {
                    continue;
                }
            }
            if ($field === 'email' && !filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            if ($field === 'street_number'
                && (!preg_match('/[0-9٠-٩]/u', $candidate)
                    || !preg_match('/street\s*(?:number|no\.?|#)|رقم\s*(?:الشارع|الطريق)/iu', $incomingText))) {
                continue;
            }
            if ($field === 'full_name') {
                $explicitNameCue = (bool) preg_match('/(?:my name is|name is|اسمي|أنا|انا)/iu', $incomingText);
                $wordCount = preg_match_all('/[\p{L}]+/u', $candidate);
                if (preg_match('/\d/u', $candidate) || str_contains($candidate, '@')
                    || preg_match('/phone|address|street|road|district|neighbou?rhood|email|delivery|شارع|الحي|مدينة|عنوان|جوال|هاتف|رقم/iu', $candidate)
                    || (!$explicitNameCue && $wordCount < 2)
                    || ($explicitNameCue && mb_strlen($candidate) < 3)) {
                    continue;
                }
            }
            if ($field === 'address' && mb_strlen($candidate) < 8) {
                continue;
            }
            if ($field === 'address'
                && !preg_match('/\d|address|street|road|city|district|neighbou?rhood|العنوان|شارع|حي|مدينة|مكة|الرياض|جدة|الدمام|القاهرة|الإسكندرية/iu', $candidate)) {
                continue;
            }
            $fieldCuePatterns = [
                'postal_code' => '/postal|zip|الرمز\s*البريدي/iu',
                'building_number' => '/building|house\s*(?:no|number)?|مبنى|مبنى|عمارة|رقم\s*(?:المبنى|المنزل)/iu',
                'street_number' => '/street\s*(?:number|no\.?|#)|رقم\s*(?:الشارع|الطريق)/iu',
                'block' => '/block|floor|بلوك|الدور|الطابق|رقم\s*الدور/iu',
                'district' => '/district|neighbou?rhood|area|حي|منطقة/iu',
                'short_address' => '/short\s*(?:national\s*)?address|national\s*address|العنوان\s*الوطني\s*المختصر|العنوان\s*المختصر/iu',
                'additional_number' => '/additional\s*(?:address\s*)?number|secondary\s*number|الرقم\s*الإضافي/iu',
            ];
            if (isset($fieldCuePatterns[$field]) && !preg_match($fieldCuePatterns[$field], $incomingText)) {
                continue;
            }

            $state[$field] = $field === 'address'
                ? (SallaAddressParser::cleanAddress($candidate) ?: $candidate)
                : $candidate;
            if ($field === 'full_name') {
                $state['customer_name'] = $candidate;
            } elseif ($field === 'phone') {
                $state['customer_phone'] = $candidate;
            } elseif ($field === 'email') {
                $state['customer_email'] = $candidate;
            } elseif ($field === 'address') {
                $state['customer_address'] = $state['address'];
                $state['address_line'] = $state['address'];
            }
        }

        if (isset($state['short_address'])) {
            $state['short_address'] = mb_strtoupper((string) $state['short_address']);
        }
        $state['updated_at'] = now()->toISOString();

        return $state;
    }

    /** Resolve only Google Maps short links; return the final URL without logging it. */
    private function expandGoogleMapsShortLink(string $text): ?string
    {
        // Stop at Markdown link delimiters as well as whitespace; otherwise a
        // pasted [URL](URL) can turn into an invalid combined redirect target.
        if (!preg_match('/https?:\/\/[^\s<>\]\)]+/i', $text, $match)) {
            return null;
        }

        $url = rtrim($match[0], '.,);]');
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (!in_array($host, ['maps.app.goo.gl', 'goo.gl'], true)) {
            return null;
        }

        for ($redirects = 0; $redirects < 6; $redirects++) {
            if (!$this->isAllowedMapsRedirectHost($host)) {
                return null;
            }

            try {
                $response = Http::timeout(4)
                    ->connectTimeout(2)
                    ->withOptions(['allow_redirects' => false])
                    ->get($url);
            } catch (\Throwable) {
                return null;
            }

            if (!in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                return $url;
            }

            $location = $response->header('Location');
            if (!is_string($location) || trim($location) === '') {
                return null;
            }

            $url = $this->resolveRedirectUrl($url, trim($location));
            if (!$url) {
                return null;
            }
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        }

        return null;
    }

    private function isAllowedMapsRedirectHost(string $host): bool
    {
        return in_array($host, ['maps.app.goo.gl', 'goo.gl', 'google.com', 'www.google.com', 'maps.google.com'], true);
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): ?string
    {
        if (preg_match('/^https?:\/\//i', $location)) {
            return $location;
        }

        $base = parse_url($baseUrl);
        if (empty($base['scheme']) || empty($base['host'])) {
            return null;
        }

        $origin = $base['scheme'] . '://' . $base['host']
            . (isset($base['port']) ? ':' . $base['port'] : '');
        if (str_starts_with($location, '//')) {
            return $base['scheme'] . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        if (str_starts_with($location, '?')) {
            return $origin . ($base['path'] ?? '/') . $location;
        }

        $directory = rtrim(dirname($base['path'] ?? '/'), '/');
        return $origin . ($directory !== '' ? $directory : '') . '/' . $location;
    }

    /**
     * Compute known_fields and missing_fields maps.
     */
    public function computeFieldStatus(array $state, bool $requireSallaShippingDetails = false, array $sallaRequiredFields = []): array
    {
        // Normalize legacy field aliases
        $phoneValue = $state['phone'] ?? $state['customer_phone'] ?? null;
        $nameValue  = $state['full_name'] ?? $state['customer_name'] ?? null;

        $normalizedState = array_merge($state, array_filter([
            'phone'     => $phoneValue,
            'full_name' => $nameValue,
        ]));

        $normalizedState = $requireSallaShippingDetails ? \App\Services\SallaAddressParser::fillMissing($normalizedState) : $normalizedState;
        $requiredFields = self::REQUIRED_FIELDS;

        // A base Salla order needs name, phone and address; email is optional.
        // Ask for additional Salla fields only after this store has explicitly
        // rejected them. The app cannot assume every Saudi store requires the
        // same National Address fields; coordinates are internal lookup data.
        if ($requireSallaShippingDetails && $sallaRequiredFields !== []) {
            $sallaRequiredFields = array_values(array_filter(
                $sallaRequiredFields,
                static fn ($field) => $field !== 'geo_coordinates'
            ));
            $requiredFields = array_values(array_unique(array_merge($requiredFields, $sallaRequiredFields)));
        }
        // Saudi orders marked incomplete by Salla commonly lack these National
        // Address components. Require explicit values before order submission;
        // the parser can fill them from a clearly labeled address, otherwise
        // the deterministic checkout asks for both together.
        if ($requireSallaShippingDetails
            && strtoupper((string) ($normalizedState['delivery_country_code'] ?? '')) === 'SA') {
            $requiredFields = array_values(array_unique(array_merge(
                $requiredFields,
                [
                    'street_number', 'block', 'short_address', 'building_number',
                    'postal_code', 'geo_coordinates',
                ]
            )));
        }

        $fieldAliases = [
            'email' => ['customer_email'],
        ];
        $known = [];
        foreach ($requiredFields as $field) {
            $value = $normalizedState[$field] ?? null;
            foreach ($fieldAliases[$field] ?? [] as $alias) {
                $value = $value ?: ($normalizedState[$alias] ?? null);
            }
            if ($field === 'geo_coordinates' && is_array($value)) {
                $validCoordinates = isset($value['lat'], $value['lng'])
                    && is_numeric($value['lat'])
                    && is_numeric($value['lng'])
                    && (float) $value['lat'] >= -90
                    && (float) $value['lat'] <= 90
                    && (float) $value['lng'] >= -180
                    && (float) $value['lng'] <= 180;
                $value = $validCoordinates ? $value : null;
            }
            // Coordinates are an internal geocoding result, not information a
            // customer should be asked to type. If the customer already gave
            // a city and a street/address line, let Salla validate the textual
            // address rather than trapping checkout on a missing GPS pin.
            if ($field === 'geo_coordinates' && empty($value)
                && strtoupper((string) ($normalizedState['delivery_country_code'] ?? '')) !== 'SA'
                && !empty($normalizedState['delivery_city'])
                && !empty($normalizedState['address_line'] ?? $normalizedState['address'] ?? null)) {
                continue;
            }
            if (in_array($field, ['block', 'additional_number', 'postal_code'], true)
                && is_string($value)
                && in_array(mb_strtolower(trim($value)), ['__not_applicable__', 'n/a', 'na', 'none', 'not applicable', 'لا يوجد', 'غير متوفر'], true)) {
                $value = '__not_applicable__';
            }
            if (!empty($value)) {
                $known[$field] = $value;
            }
        }

        $missing = [];
        foreach ($requiredFields as $field) {
            if (empty($known[$field])) {
                $missing[] = $field;
            }
        }

        return [
            'known_fields'   => $known,
            'missing_fields' => $missing,
            'is_complete'    => empty($missing),
            'required_fields' => $requiredFields,
        ];
    }

    /**
     * Manage deterministic confirmation state transitions:
     * - 'collecting_info': details are missing
     * - 'confirmation_pending': all details present, awaiting explicit customer confirmation
     * - 'confirmed': customer sent an explicit confirmation message
     * - 'order_placed': external order created successfully
     */
    public function updateConfirmationState(array $state, string $incomingText, bool $isComplete, bool $hasValidSummary = false): array
    {
        $currentState = $state['confirmation_state'] ?? null;
        $orderId = $state['order_id'] ?? null;

        if (!empty($orderId) && ($state['status'] ?? '') === 'completed') {
            $state['confirmation_state'] = 'order_placed';
            return $state;
        }

        // A timeout or server error may have happened after Salla accepted the
        // order. Keep that outcome unresolved until a human or webhook
        // reconciles it; a new confirmation must never turn it into a retry.
        if ($currentState === 'provider_outcome_unknown') {
            return $state;
        }

        if (!$isComplete) {
            $state['confirmation_state'] = 'collecting_info';
            return $state;
        }

        // All fields complete — check if customer message explicitly confirms
        $containsConfirmPhrase = self::isExplicitOrderConfirmation($incomingText);

        // A confirmation is valid only after a prior turn presented the
        // complete summary and persisted confirmation_pending.
        if ($currentState === 'confirmed' && (!$containsConfirmPhrase || !$hasValidSummary)) {
            // A prior confirmation becomes stale after a new customer turn or
            // when its summary can no longer be verified. Require a fresh summary.
            $state['confirmation_state'] = 'confirmation_pending';
            unset(
                $state['confirmation_summary_message_id'],
                $state['confirmation_summary_fingerprint'],
                $state['confirmation_summary_sent_at']
            );
        } elseif (
            $containsConfirmPhrase
            && $currentState === 'confirmation_pending'
            && $hasValidSummary
            && !empty($state['confirmation_summary_message_id'])
        ) {
            $state['confirmation_state'] = 'confirmed';
        } elseif (!in_array($currentState, ['confirmation_pending', 'confirmed'], true)) {
            $state['confirmation_state'] = 'confirmation_pending';
        }

        return $state;
    }

    public static function isExplicitOrderConfirmation(string $text): bool
    {
        // Chat buttons/webhook adapters sometimes send `confirm_order` or
        // `confirm-order`; normalize separators so explicit decisions never
        // fall through to an LLM classifier.
        $normalized = mb_strtolower(trim(str_replace(['_', '-'], ' ', $text)));
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;
        $normalized = preg_replace('/[,.!]*\s+please[.!]*$/u', '', $normalized) ?? $normalized;

        return (bool) preg_match(
            '/^(?:(?:yes|yeah|yep|sure|ok|okay)(?:[,.!\\s]+(?:please\\s+)?confirm(?:\\s+(?:the\\s+)?order|\\s+(?:it|this))?)?|confirm(?:\\s+(?:the\\s+)?order|\\s+(?:it|this))?|please\\s+confirm(?:\\s+(?:the\\s+)?order)?|submit\\s+(?:the\\s+)?order|نعم(?:\\s+(?:أكد|اكد|تأكيد|موافق))?|(?:أكد|اكد|تأكيد|موافق|اعتمد)\\s+(?:الطلب|الاوردر)|تأكيد الطلب|تم التأكيد)[.!\\s]*$/ui',
            $normalized
        );
    }

    /** Deterministic cancel phrases for an in-progress order (no model call). */
    public static function isExplicitOrderCancellation(string $text): bool
    {
        $normalized = mb_strtolower(trim(str_replace(['_', '-'], ' ', $text)));
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;

        return (bool) preg_match(
            '/^(?:cancel(?:\s+(?:the\s+|my\s+|this\s+)?(?:order|it))?|stop|إلغاء(?:\s+(?:الطلب|الاوردر))?|الغاء(?:\s+(?:الطلب|الاوردر))?|الغي(?:\s+(?:الطلب|الاوردر))?|إلغي(?:\s+(?:الطلب|الاوردر))?)[.!\s]*$/ui',
            $normalized
        );
    }

    /** A phone must be a real number: 8-15 digits with only phone formatting around them. */
    public static function isValidPhone(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        if (preg_match('/[^\d+\s().\-]/', $value)) {
            return false; // letters or brackets, for example the placeholder "[phone]"
        }
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return false;
        }

        return str_starts_with(trim($value), '+')
            || str_starts_with($digits, '00')
            || preg_match('/^01[0125]\d{8}$/', $digits) === 1
            || preg_match('/^05\d{8}$/', $digits) === 1
            || preg_match('/^(?:966|971|965|974|973|968|967|962|961|964|20)\d{7,12}$/', $digits) === 1;
    }

    /** Removes stored phone values that are not real phone numbers (placeholders, platform IDs). */
    public static function sanitizeStoredPhone(array $state): array
    {
        foreach (['phone', 'customer_phone'] as $key) {
            if (array_key_exists($key, $state) && !self::isValidPhone($state[$key])) {
                unset($state[$key]);
            }
        }

        return $state;
    }

    /**
     * Building number from typed address text. Postal codes and phone numbers are never returned.
     * Handles labelled forms (building/house/villa/apt/flat, Arabic عمارة/مبنى/بناية/شقة) and a
     * number at the start of a street address ("36 sayed abdelrahman ...").
     */
    public static function extractBuildingNumber(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        if (preg_match('/\b(?:building|house|villa|apt|apartment|flat)\s*(?:number|no\.?|#)?\s*(?:(?:is|equals?)\s+|[:#-]\s*)?(\d{1,6}[A-Za-z]?)\b/i', $text, $m) === 1) {
            return $m[1];
        }

        if (preg_match('/(?:عمارة|عماره|مبنى|بناية|رقم\s+العمارة|رقم\s+المبنى|شقة)\s*(?:رقم\s*)?(\d{1,6}[A-Za-z]?)/u', $text, $m) === 1) {
            return $m[1];
        }

        // A PO Box number or price is not a building number. Remove them
        // before the conservative heuristic (prices often occur in checkout
        // messages before the address itself).
        $streetAddress = preg_replace(
            '/(?:p\.?\s*o\.?\s*box|post\s+office\s+box|صندوق\s+البريد|ص\.?\s*ب\.?)\s*[:#-]?\s*\d{1,10}|(?:price|cost|السعر|قيمته)\s*[:=]?\s*\d+(?:[.,]\d+)?\s*(?:SAR|ر\.س|ريال)|\d+(?:[.,]\d+)?\s*(?:SAR|ر\.س|ريال)/iu',
            ' ',
            $text
        ) ?? $text;

        // Only infer an unlabeled building number when it starts the remaining
        // address. Never grab an unrelated number from the middle of a message.
        // A leading "the address is" / "my address:" lead-in is not address text.
        $streetAddress = preg_replace('/^\s*(?:(?:the|my|our)\s+)?(?:delivery\s+)?address\s*(?:is|:)\s*/i', '', trim($streetAddress)) ?? $streetAddress;
        if (preg_match('/^\s*(\d{1,5}[A-Za-z]?)\s+(?=\p{L})/u', trim($streetAddress), $m) === 1) {
            $number = $m[1];
            // A five-digit number after "postal code"/"zip" is a postal code, not a building.
            if (strlen(preg_replace('/\D/', '', $number)) === 5) {
                return null;
            }

            return $number;
        }

        return null;
    }

    /**
     * P.O. Box number from typed address text. Recognised explicitly so a
     * customer-supplied PO Box is preserved as its own field and is never
     * mistaken for a street building/house number (see extractBuildingNumber,
     * which already strips PO Box segments before its own heuristic runs).
     */
    public static function extractPoBox(string $text): ?string
    {
        if (preg_match(
            '/(?:p\.?\s*o\.?\s*box|post\s+office\s+box|صندوق\s+البريد|ص\.?\s*ب\.?)\s*[:#-]?\s*(\d{1,10})/iu',
            $text,
            $m
        ) === 1) {
            return $m[1];
        }

        return null;
    }

    /** Masks emails and phone-like numbers before text is written to logs. */
    public static function maskSensitive(string $text): string
    {
        $text = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/u', '[email]', $text) ?? $text;

        return preg_replace('/\+?\d[\d\s\-]{6,}\d/u', '[number]', $text) ?? $text;
    }
}
