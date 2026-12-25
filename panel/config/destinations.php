<?php

use App\Enums\DestinationFeature;

$features = [];

foreach (DestinationFeature::cases() as $feature) {
    $value = (string) env($feature->envKey(), '');
    $features[$feature->value] = array_values(array_filter(
        array_map('trim', explode(',', $value)),
        fn (string $origin): bool => $origin !== '',
    ));
}

return [
    'allowed' => $features,
];
