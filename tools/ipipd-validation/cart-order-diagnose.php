<?php
// Read-only local acceptance helper: login, read the native cart, and quote each line.
if (PHP_SAPI !== 'cli') { exit; }

function cartOrderHttp(string $method, string $path, string $jwt = '', ?array $body = null): array
{
    $ch = curl_init('http://127.0.0.1:18731/console/v1' . $path);
    $headers = ['Accept: application/json'];
    if ($jwt !== '') { $headers[] = 'Authorization: Bearer ' . $jwt; }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CUSTOMREQUEST => $method,
    ]);
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    $raw = curl_exec($ch);
    return [
        'http' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'json' => json_decode((string) $raw, true),
    ];
}

$account = (string) (getenv('IPIPD_FIXTURE_CLIENT_ACCOUNT') ?: 'ipipd-local@example.invalid');
$plainPassword = (string) getenv('IPIPD_FIXTURE_CLIENT_PASSWORD');
if ($plainPassword === '') {
    fwrite(STDERR, "Set IPIPD_FIXTURE_CLIENT_PASSWORD for the isolated fixture.\n");
    exit(2);
}
$password = openssl_encrypt(
    $plainPassword,
    'AES-128-CBC',
    'idcsmart.finance',
    0,
    '9311019310287172'
);
$login = cartOrderHttp('POST', '/login', '', [
    'type' => 'password',
    'account' => $account,
    'password' => $password,
    'remember_password' => 0,
]);
$jwt = (string) ($login['json']['data']['jwt'] ?? '');
if ($jwt === '') {
    echo json_encode(['login' => $login['json']['status'] ?? $login['http']], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    exit(1);
}

$cart = cartOrderHttp('GET', '/cart', $jwt);
$items = $cart['json']['data']['list'] ?? [];
$result = [
    'cart_http' => $cart['http'],
    'cart_status' => $cart['json']['status'] ?? null,
    'cart_message' => $cart['json']['msg'] ?? '',
    'items' => [],
];
foreach ($items as $item) {
    $custom = is_array($item['customfield'] ?? null) ? $item['customfield'] : [];
    $quote = cartOrderHttp('POST', '/product/' . (int) $item['product_id'] . '/config_option', $jwt, [
        'config_options' => array_merge(
            is_array($item['config_options'] ?? null) ? $item['config_options'] : [],
            [
                'promo_code' => $custom['promo_code'] ?? '',
                'event_promotion' => $custom['event_promotion'] ?? '',
            ]
        ),
        'qty' => (int) ($item['qty'] ?? 1),
    ]);
    $result['items'][] = [
        'product_id' => (int) ($item['product_id'] ?? 0),
        'name' => (string) ($item['name'] ?? ''),
        'qty' => (int) ($item['qty'] ?? 0),
        'config_options' => $item['config_options'] ?? [],
        'quote_http' => $quote['http'],
        'quote_status' => $quote['json']['status'] ?? null,
        'quote_message' => $quote['json']['msg'] ?? '',
        'quote_keys' => is_array($quote['json']['data'] ?? null) ? array_keys($quote['json']['data']) : [],
    ];
}
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit(($cart['http'] === 200 && ($cart['json']['status'] ?? 0) === 200) ? 0 : 1);
