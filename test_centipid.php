<?php

header('Content-Type: application/json');


// TEMPORARY ACCESS PROTECTION
// Replace this with your own long random secret.
$test_token = 'dfdfdsdd333333';

$provided_token = $_GET['token'] ?? '';

if (!hash_equals($test_token, $provided_token)) {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied']);
    exit;
}


// READ RENDER ENVIRONMENT VARIABLES
$api_url = rtrim(trim(getenv('CENTIPID_API_URL') ?: ''), '/');
$api_key = trim(getenv('CENTIPID_API_KEY') ?: '');

if (!$api_url || !$api_key) {
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Centipid environment variables are missing.'
    ]);

    exit;
}


// CONNECT TO CENTIPID
$url = rtrim($api_url, '/') . '/users';

$ch = curl_init($url);

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
 CURLOPT_HTTPHEADER => [
    'Accept: application/json',
    'Authorization: Bearer ' . trim($api_key),
    'Content-Type: application/json'
],
    CURLOPT_TIMEOUT => 20,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2
]);

$response = curl_exec($ch);

$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

$error = curl_error($ch);

curl_close($ch);


// CHECK CONNECTION
if ($response === false) {
    http_response_code(502);

    echo json_encode([
        'success' => false,
        'message' => 'Connection failed.',
        'details' => $error
    ]);

    exit;
}


// CHECK JSON RESPONSE

<?php

header('Content-Type: application/json');

$test_token = 'YOUR_EXISTING_TEST_SECRET';

if (!hash_equals($test_token, $_GET['token'] ?? '')) {
    http_response_code(403);
    exit(json_encode(['error' => 'Access denied']));
}

$api_url = rtrim(trim(getenv('CENTIPID_API_URL') ?: ''), '/');
$api_key = trim(getenv('CENTIPID_API_KEY') ?: '');

if ($api_url === '' || $api_key === '') {
    http_response_code(500);
    exit(json_encode([
        'success' => false,
        'message' => 'Environment variable missing',
        'url_present' => $api_url !== '',
        'key_present' => $api_key !== ''
    ]));
}

$url = $api_url . '/users';

$ch = curl_init($url);

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPGET => true,
    CURLOPT_HTTPHEADER => [
        'Authorization: Bearer ' . $api_key,
        'Accept: application/json'
    ],
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2
]);

$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$error = curl_error($ch);

curl_close($ch);

$data = $response !== false
    ? json_decode($response, true)
    : null;

echo json_encode([
    'success' => $http_code === 200,
    'http_status' => $http_code,
    'url_correct' => $api_url ===
        'https://dtechfaiba.centipidbilling.com',
    'key_present' => $api_key !== '',
    'key_length' => strlen($api_key),
    'json_received' => is_array($data),
    'api_message' => is_array($data)
        ? ($data['message'] ?? 'No error message')
        : 'No valid JSON response',
    'connection_error' => $response === false
        ? $error
        : null
], JSON_PRETTY_PRINT);


?>