<?php

/**
 * Live smoke tests for Flutter customer auth + orders against local API.
 * Usage: php tool/mobile_api_smoke.php [baseUrl]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8010/api/v1', '/');

function req(string $method, string $url, ?array $body = null, ?string $token = null): array
{
    $ch = curl_init($url);
    $headers = ['Accept: application/json', 'Content-Type: application/json'];
    if ($token) {
        $headers[] = 'Authorization: Bearer '.$token;
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $json = json_decode((string) $raw, true);

    return [
        'ok' => $status >= 200 && $status < 300,
        'status' => $status,
        'body' => is_array($json) ? $json : ['raw' => $raw, 'curl_error' => $err],
    ];
}

function stop(array $o = []): array
{
    return array_merge([
        'transportation' => 'motorcycle',
        'delivery_speed' => 'standard',
        'delivery_preference' => 'call_on_arrival',
        'pickup_latitude' => 25.2048,
        'pickup_longitude' => 55.2708,
        'dropoff_latitude' => 25.1972,
        'dropoff_longitude' => 55.2744,
        'pickup_address' => 'Marina Walk, Dubai',
        'dropoff_address' => 'Downtown Dubai',
        'sender_name' => 'Ali Sender',
        'sender_phone' => '+971501111111',
        'receiver_name' => 'Sara Receiver',
        'receiver_phone' => '+971502222222',
        'inside_the_package' => 'Documents',
    ], $o);
}

function line(string $label, array $r, ?callable $extra = null): void
{
    if ($r['ok']) {
        $extraTxt = $extra ? ' '.$extra($r['body']) : '';
        echo "PASS {$label} [{$r['status']}]{$extraTxt}\n";
    } else {
        $msg = $r['body']['message'] ?? $r['body']['code'] ?? json_encode($r['body']);
        echo "FAIL {$label} [{$r['status']}] {$msg}\n";
    }
}

echo "Base: {$base}\n\n=== AUTH ===\n";

$person = req('POST', "{$base}/auth/login", [
    'login_provider_name' => 'phone',
    'phone' => '+971501234567',
]);
if (! $person['ok']) {
    $person = req('POST', "{$base}/auth/register", [
        'login_provider_name' => 'phone',
        'phone' => '+971501234567',
        'name' => 'Demo Person',
        'user_type' => 'personal',
        'preferred_language' => 'en',
    ]);
}
line('person login/register', $person, fn ($b) => 'type='.($b['user']['user_type'] ?? '?'));
$pToken = $person['body']['token'] ?? null;

$store = req('POST', "{$base}/auth/login", [
    'login_provider_name' => 'phone',
    'phone' => '+971509998877',
]);
line('store login', $store, fn ($b) => 'type='.($b['user']['user_type'] ?? '?'));
$sToken = $store['body']['token'] ?? null;

$freshStorePhone = '+97155'.random_int(1000000, 9999999);
$storeReg = req('POST', "{$base}/auth/register", [
    'login_provider_name' => 'phone',
    'phone' => $freshStorePhone,
    'name' => 'API Store',
    'user_type' => 'store',
]);
line('store register without license', $storeReg, fn ($b) => 'phone='.($b['user']['phone'] ?? '?'));

if (! $pToken || ! $sToken) {
    echo "Aborting orders — missing tokens.\n";
    exit(1);
}

echo "\n=== PERSON ORDERS ===\n";
$personCases = [
    'send_package' => [
        'service' => 1,
        'subtotal' => 25,
        'total' => 25,
        'payment_method' => 'cash',
        'payer' => 'sender',
        'details' => [stop()],
    ],
    'receive_package' => [
        'service' => 2,
        'subtotal' => 18,
        'total' => 18,
        'payment_method' => 'cash',
        'payer' => 'receiver',
        'details' => [stop(['transportation' => 'car'])],
    ],
    'personal_shopping' => [
        'service' => 3,
        'subtotal' => 40,
        'total' => 40,
        'payment_method' => 'cash',
        'details' => [stop([
            'store_name' => 'Carrefour',
            'shopping_request' => '2x milk',
            'expected_order_value' => 30,
            'is_already_paid' => false,
            'inside_the_package' => null,
            'sender_name' => 'Carrefour',
            'sender_phone' => '+971502222222',
        ])],
    ],
    'request_delivery' => [
        'service' => 4,
        'subtotal' => 55,
        'total' => 55,
        'payment_method' => 'cash',
        'details' => [stop(['transportation' => 'car', 'delivery_speed' => 'rush'])],
    ],
];

foreach ($personCases as $name => $body) {
    $r = req('POST', "{$base}/orders", $body, $pToken);
    line($name, $r, fn ($b) => 'id='.($b['order']['id'] ?? '?').' service='.($b['order']['service_id'] ?? '?'));
}

echo "\n=== STORE ORDERS ===\n";
$storeCases = [
    'store_send_single' => [
        'service' => 1,
        'subtotal' => 22,
        'total' => 22,
        'payment_method' => 'cash',
        'details' => [stop([
            'sender_name' => 'Demo Store',
            'sender_phone' => '+971509998877',
        ])],
    ],
    'store_send_multi' => [
        'service' => 1,
        'subtotal' => 70,
        'total' => 70,
        'payment_method' => 'cash',
        'details' => [
            stop([
                'transportation' => 'car',
                'receiver_name' => 'Customer A',
                'receiver_phone' => '+971503333333',
                'inside_the_package' => 'Order A',
            ]),
            stop([
                'transportation' => 'car',
                'receiver_name' => 'Customer B',
                'receiver_phone' => '+971504444444',
                'inside_the_package' => 'Order B',
                'dropoff_latitude' => 25.21,
                'dropoff_longitude' => 55.28,
            ]),
        ],
    ],
    'store_receive_multi' => [
        'service' => 2,
        'subtotal' => 65,
        'total' => 65,
        'payment_method' => 'cash',
        'payer' => 'receiver',
        'details' => [
            stop([
                'transportation' => 'car',
                'sender_name' => 'Supplier 1',
                'sender_phone' => '+971505555555',
                'receiver_name' => 'Demo Store',
                'receiver_phone' => '+971509998877',
            ]),
            stop([
                'transportation' => 'car',
                'sender_name' => 'Supplier 2',
                'sender_phone' => '+971506666666',
                'receiver_name' => 'Demo Store',
                'receiver_phone' => '+971509998877',
                'pickup_latitude' => 25.18,
                'pickup_longitude' => 55.26,
            ]),
        ],
    ],
];

foreach ($storeCases as $name => $body) {
    $r = req('POST', "{$base}/orders", $body, $sToken);
    line($name, $r, function ($b) {
        $n = isset($b['order']['details']) ? count($b['order']['details']) : 0;

        return 'id='.($b['order']['id'] ?? '?')." details={$n}";
    });
}

echo "\n=== LIST ===\n";
$list = req('GET', "{$base}/orders?scope=active", null, $pToken);
line('person active list', $list, fn ($b) => 'count='.count($b['orders'] ?? []));

echo "\nDone.\n";
