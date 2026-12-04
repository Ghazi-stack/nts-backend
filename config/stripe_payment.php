<?php

return [

    'defaults' => [

        // Checkout falls back to manual capture (authorize only) for a store
        // that never saved this setting (StripePaymentSettingsResolver), so
        // the dashboard shows that same value as the default.
        'transaction_type' => 'authorize_only',

        'test_mode' => true,

        'statement_descriptor' => null,

        'create_customer_on_payment_attempt' => false,

        'send_receipt_email' => false,

        'sort_payment_methods_first' => false,

        'stripe_link_enabled' => false,

        'adaptive_pricing_enabled' => false,

        'saved_cards_enabled' => false,

        // Stripe Payment Method Configuration (pmc_...) of the account that
        // is charged (per currency in Connect mode). Null = none.
        'payment_method_configuration_id' => null,

        'payment_methods' => [
            'card' => true,
            'apple_pay' => false,
            'google_pay' => false,
            'link' => false,
        ],

    ],

    'transaction_types' => [
        'authorize_capture',
        'authorize_only',
    ],

    'environments' => [
        'test',
        'live',
    ],

    'initial_webhook_events' => [
        'payment_intent.amount_capturable_updated',
        'payment_intent.succeeded',
        'payment_intent.canceled',
        'payment_intent.payment_failed',
        // Refunds made in the Stripe Dashboard (StripeRefundWebhookRecorder).
        'charge.refunded',
        // Storefront Checkout Sessions (StripeCheckoutSessionWebhook).
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
        'checkout.session.expired',
    ],

];
