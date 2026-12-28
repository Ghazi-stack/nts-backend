<?php

return [
    /*
     | true (default): signing in revokes the shopper's earlier storefront
     | tokens, so only the latest device stays signed in.
     | false: each device stays signed in until its own token expires, as on
     | BigCommerce.
     */
    'single' => (bool) env('CUSTOMER_SINGLE_SESSION', true),
];
