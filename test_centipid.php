<?php

header('Content-Type: application/json');

// TEMPORARY ACCESS PROTECTION
$test_token = 'abuu';

$provided_token = $_GET['token'] ?? '';

if (!hash_equals($test_token, $provided_token)) {
    http_response_code(403);
    exit(json_encode([
        'success' => false,
        'message' => 'Access denied'
    ]));
}

// RENDER ENVIRONMENT VARIABLES
$api_url = rtrim(trim(getenv('CENTIPID_API_URL') ?: ''), '/');
$api_key = trim(getenv('CENTIPID_API_KEY') ?: '');

if ($api_url === '' || $api_key === '') {
    http_response_code(500);
    exit(json_encode([
        'success' => false,
        'message' => 'Environment variables missing',
        'url_present' => $api_url !== '',
        'key_present' => $api_key !== ''
    ]));
}

// CENTIPID API REQUEST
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
    'request_method' => 'GET',
    'full_url' => $url,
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

