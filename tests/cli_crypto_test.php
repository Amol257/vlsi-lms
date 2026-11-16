<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    die("Not found.\n");
}
require_once __DIR__ . '/../includes/video_helper.php';

// 1. Test compromised key rejection via SHA-256 hash
$compromised_hashes = [
    '18ba1ce0e10c3b7887b9b2e2fd3958dc514a5289a9140857756114fa9114057a',
    '1c0ce9ee7982013669a77674113ae43cca7d0bdf3f3e3fcbfec4899f8161d9b5'
];
foreach ($compromised_hashes as $ch) {
    if (!lms_is_compromised_app_key_hash($ch)) {
        die("FAIL: Compromised hash was not rejected.\n");
    }
}
$valid_test_key = bin2hex(random_bytes(32));
if (lms_is_compromised_app_key_hash(hash('sha256', $valid_test_key))) {
    die("FAIL: Fresh random key was incorrectly flagged as compromised.\n");
}

// 2. Test short or invalid keys
if (lms_get_app_key_bytes('short_key') !== null) {
    die("FAIL: Short key was not rejected.\n");
}
if (lms_get_app_key_bytes('<64_HEX_CHARS_GENERATED_BY_ADMIN>') !== null) {
    die("FAIL: Placeholder was not rejected.\n");
}

// 3. Test valid 64-hex key
$valid_hex = bin2hex(random_bytes(32));
$bin = lms_get_app_key_bytes($valid_hex);
if ($bin === null || strlen($bin) !== 32) {
    die("FAIL: Valid hex key did not produce 32 bytes.\n");
}

// 4. Test video key encrypt / decrypt with HKDF subkeys
$raw_video_key = random_bytes(16);
$enc = lms_encrypt_video_key($raw_video_key, $valid_hex);
if ($enc === null) {
    die("FAIL: Encryption returned null.\n");
}
$dec = lms_decrypt_video_key($enc, $valid_hex);
if ($dec !== $raw_video_key) {
    die("FAIL: Decrypted key does not match original bytes.\n");
}

// 5. Test wrong key fails decryption
$wrong_hex = bin2hex(random_bytes(32));
$dec_wrong = lms_decrypt_video_key($enc, $wrong_hex);
if ($dec_wrong !== null) {
    die("FAIL: Wrong key did not fail decryption.\n");
}

// 6. Test storage usage cache
$usage = lms_get_video_storage_usage();
if (!isset($usage['bytes']) || !isset($usage['cached_at'])) {
    die("FAIL: Storage usage did not return expected array.\n");
}

echo "ALL_VIDEO_HELPER_TESTS_PASS\n";

