<?php

namespace App\Services;

use App\Models\StorePaymentMethod;

/** Resolve the currently configured, customer-facing payment details for an order. */
class OrderPaymentMethodDetails
{
    public function __construct(private PaymentSettingsService $settings) {}

    /**
     * $orderPlaced: the shopper already chose the method, so its instructions
     * (bank account, delivery or payment text) are returned for every country;
     * isAvailable still tells whether a new order could use it.
     *
     * @return array<string, mixed>|null
     */
    public function forOrder(
        int $storeId,
        ?string $selectedMethod,
        ?string $currencyCode,
        ?string $destinationCountry,
        bool $orderPlaced = false
    ): ?array {
        $method = $this->findMethod($storeId, $selectedMethod);
        if (!$method) {
            return null;
        }

        $currency = strtoupper(trim((string) $currencyCode));
        $entry = $currency !== ''
            ? (($method->configuration ?? [])['currencySettings'][$currency] ?? null)
            : null;
        $hasCurrencyEntry = is_array($entry);
        $effective = $hasCurrencyEntry
            ? $this->settings->getEffectiveSettings($method, $currency)
            : [
                'isEnabled' => false,
                'isConfigured' => false,
                'configuration' => [],
                'availableCountries' => null,
            ];

        $isEnabled = $hasCurrencyEntry && (bool) ($effective['isEnabled'] ?? false);
        $isConfigured = $hasCurrencyEntry && (bool) ($effective['isConfigured'] ?? false);
        $countryEligible = $hasCurrencyEntry
            && $this->countryEligible($effective['availableCountries'] ?? null, $destinationCountry);
        $isAvailable = $isEnabled
            && $isConfigured
            && $countryEligible
            && ($currency !== '' && $this->settings->acceptsCurrency($method, $currency));

        $configuration = is_array($effective['configuration'] ?? null)
            ? $effective['configuration']
            : [];
        $customerConfiguration = $this->customerConfiguration($method->method_code, $configuration);
        if (!$isAvailable && !($orderPlaced && $isEnabled && $isConfigured)) {
            $customerConfiguration = array_fill_keys(array_keys($customerConfiguration), null);
        }

        return array_merge([
            'code' => $method->method_code,
            'name' => $method->display_name,
            'currencyCode' => $currency !== '' ? $currency : null,
            'isEnabled' => $isEnabled,
            'isConfigured' => $isConfigured,
            'isAvailable' => $isAvailable,
        ], $customerConfiguration);
    }

    private function findMethod(int $storeId, ?string $selectedMethod): ?StorePaymentMethod
    {
        $selected = $this->normalize($selectedMethod);
        if ($selected === '') {
            return null;
        }

        $methods = $this->settings->getMethods($storeId);
        $byCode = $methods->filter(fn (StorePaymentMethod $method) =>
            $this->normalize($method->method_code) === $selected
        );
        if ($byCode->count() === 1) {
            return $byCode->first();
        }

        $matches = [];
        foreach ($methods as $method) {
            $catalogMethod = $this->settings->getCatalogMethod($method->method_code) ?? [];
            $labels = [
                $method->display_name,
                $catalogMethod['displayName'] ?? null,
            ];

            foreach ($labels as $label) {
                if ($this->normalize($label) === $selected) {
                    $matches[(int) $method->id] = $method;
                    break;
                }
            }

            // Orders store the selected display label, while Stripe's
            // checkout path has historically stored "Credit Card (Via Stripe)".
            if ($method->method_code === 'stripe' && str_contains($selected, 'stripe')) {
                $matches[(int) $method->id] = $method;
            }
        }

        return count($matches) === 1 ? array_values($matches)[0] : null;
    }

    private function countryEligible(?array $availability, ?string $country): bool
    {
        if ($availability === null) {
            return true;
        }

        $allCountries = (bool) ($availability['all_countries'] ?? $availability['allCountries'] ?? false);
        if ($allCountries) {
            return true;
        }

        $country = strtoupper(trim((string) $country));
        if (!preg_match('/^[A-Z]{2}$/', $country)) {
            return false;
        }

        $countries = $availability['countries'] ?? [];
        if (!is_array($countries)) {
            return false;
        }

        return in_array($country, array_map(
            fn ($code) => strtoupper(trim((string) $code)),
            $countries
        ), true);
    }

    /** Expose only configuration fields intended for customer instructions. */
    private function customerConfiguration(string $methodCode, array $configuration): array
    {
        $fields = match ($methodCode) {
            'bank_deposit' => ['accountInformation' => ['account_information', 'accountInformation']],
            'cash_on_delivery' => ['deliveryInformation' => ['delivery_information', 'deliveryInformation']],
            'check', 'money_order', 'pay_in_store' => ['paymentInformation' => ['payment_information', 'paymentInformation']],
            'stripe' => ['statementDescriptor' => ['statement_descriptor', 'statementDescriptor']],
            default => [],
        };

        $result = [];
        foreach ($fields as $responseKey => $configurationKeys) {
            $result[$responseKey] = null;
            foreach ($configurationKeys as $key) {
                if (array_key_exists($key, $configuration)) {
                    $result[$responseKey] = $configuration[$key];
                    break;
                }
            }
        }

        if ($methodCode === 'stripe') {
            $paymentMethods = $configuration['payment_methods']
                ?? $configuration['paymentMethods']
                ?? null;
            $result['paymentOptions'] = is_array($paymentMethods) ? [
                'card' => (bool) ($paymentMethods['card'] ?? true),
                'applePay' => (bool) ($paymentMethods['apple_pay'] ?? $paymentMethods['applePay'] ?? false),
                'googlePay' => (bool) ($paymentMethods['google_pay'] ?? $paymentMethods['googlePay'] ?? false),
                'link' => (bool) ($paymentMethods['link'] ?? false),
            ] : null;
        }

        return $result;
    }

    private function normalize(?string $value): string
    {
        return strtolower(trim((string) $value));
    }
}
