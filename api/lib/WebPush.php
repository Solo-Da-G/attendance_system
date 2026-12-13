<?php
/**
 * PURE-PHP WEB PUSH ENGINE (RFC 8291 aes128gcm + RFC 8292 VAPID ES256)
 * Zero external dependencies — works on Vercel PHP 8.x & XAMPP PHP 8.0+ with OpenSSL + cURL.
 *
 * Delivers real background OS notifications (Android, Windows, macOS, iOS Home Screen PWA)
 * even when the browser or app is completely closed!
 */

class TDSWebPush
{
    private static function b64urlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $str): string
    {
        $pad = strlen($str) % 4;
        if ($pad > 0) {
            $str .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode(strtr($str, '-_', '+/'), true);
        return $out === false ? '' : $out;
    }

    /**
     * Find a valid OpenSSL config on Windows XAMPP if needed; Linux/Vercel works with default.
     */
    private static function opensslConfigArgs(): array
    {
        $args = [
            'curve_name'       => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];
        if (DIRECTORY_SEPARATOR === '\\') {
            $candidates = [
                getenv('OPENSSL_CONF') ?: '',
                'C:\\xampp\\php\\extras\\ssl\\openssl.cnf',
                'C:\\xampp\\apache\\conf\\openssl.cnf',
                'C:\\xampp\\apache\\bin\\openssl.cnf',
            ];
            foreach ($candidates as $path) {
                if ($path !== '' && is_file($path)) {
                    $args['config'] = $path;
                    break;
                }
            }
        }
        return $args;
    }

    /**
     * Generate a brand-new P-256 EC keypair for VAPID or ephemeral ECDH.
     * Returns ['private_pem' => ..., 'public_bin' => 65-byte uncompressed, 'public_b64' => ...].
     */
    public static function generateECKeyPair(): array
    {
        $cfg = self::opensslConfigArgs();
        $res = @openssl_pkey_new($cfg);
        if (!$res) {
            throw new RuntimeException('OpenSSL failed to generate P-256 EC keypair: ' . (openssl_error_string() ?: 'unknown error'));
        }

        $privPem = '';
        if (!@openssl_pkey_export($res, $privPem, null, $cfg)) {
            throw new RuntimeException('OpenSSL failed to export private key.');
        }

        $details = openssl_pkey_get_details($res);
        if (empty($details['ec']['x']) || empty($details['ec']['y'])) {
            throw new RuntimeException('OpenSSL EC key missing x/y coordinates.');
        }

        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $pubBin = "\x04" . $x . $y;

        return [
            'private_pem' => $privPem,
            'private_res' => $res,
            'public_bin'  => $pubBin,
            'public_b64'  => self::b64urlEncode($pubBin),
        ];
    }

    /**
     * Ensure VAPID keys exist in system_settings (or env vars) and return them.
     */
    public static function getVapidKeys(mysqli $conn): array
    {
        $envPub  = trim((string)(getenv('VAPID_PUBLIC_KEY') ?: ''));
        $envPriv = trim((string)(getenv('VAPID_PRIVATE_PEM') ?: ''));
        $subject = trim((string)(getenv('VAPID_SUBJECT') ?: ''));

        if ($subject === '') {
            $subject = function_exists('get_system_setting') ? get_system_setting($conn, 'vapid_subject', '') : '';
        }
        if ($subject === '') {
            $fromEmail = trim((string)(getenv('BREVO_FROM_EMAIL') ?: ''));
            if ($fromEmail === '' || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                $fromEmail = 'admin@tds-attendance.app';
            }
            $subject = 'mailto:' . $fromEmail;
        }

        if ($envPub !== '' && $envPriv !== '') {
            return [
                'public_key'  => $envPub,
                'private_pem' => str_replace('\n', "\n", $envPriv),
                'subject'     => $subject,
            ];
        }

        $pub  = function_exists('get_system_setting') ? get_system_setting($conn, 'vapid_public_key', '') : '';
        $priv = function_exists('get_system_setting') ? get_system_setting($conn, 'vapid_private_pem', '') : '';

        if ($pub === '' || $priv === '') {
            $pair = self::generateECKeyPair();
            $pub  = $pair['public_b64'];
            $priv = $pair['private_pem'];
            if (function_exists('set_system_setting')) {
                set_system_setting($conn, 'vapid_public_key', $pub);
                set_system_setting($conn, 'vapid_private_pem', $priv);
                set_system_setting($conn, 'vapid_subject', $subject);
            }
        }

        return [
            'public_key'  => $pub,
            'private_pem' => $priv,
            'subject'     => $subject,
        ];
    }

    /**
     * Convert ASN.1 DER ECDSA signature into raw 64-byte IEEE P1363 (R || S) for ES256 JWT.
     */
    public static function derToJoseSignature(string $der): string
    {
        $offset = 0;
        if (ord($der[$offset++]) !== 0x30) {
            throw new RuntimeException('Invalid DER signature sequence.');
        }
        $seqLen = ord($der[$offset++]);
        if ($seqLen & 0x80) {
            $lenBytes = $seqLen & 0x7F;
            $offset += $lenBytes;
        }

        // Read R
        if (ord($der[$offset++]) !== 0x02) {
            throw new RuntimeException('Invalid DER signature R integer.');
        }
        $rLen = ord($der[$offset++]);
        $r = substr($der, $offset, $rLen);
        $offset += $rLen;

        // Read S
        if (ord($der[$offset++]) !== 0x02) {
            throw new RuntimeException('Invalid DER signature S integer.');
        }
        $sLen = ord($der[$offset++]);
        $s = substr($der, $offset, $sLen);

        $r = ltrim($r, "\x00");
        $s = ltrim($s, "\x00");
        $r = str_pad($r, 32, "\x00", STR_PAD_LEFT);
        $s = str_pad($s, 32, "\x00", STR_PAD_LEFT);

        return substr($r, -32) . substr($s, -32);
    }

    /**
     * Build VAPID ES256 JWT (RFC 8292).
     */
    public static function buildVapidJwt(string $endpoint, string $privatePem, string $subject, int $ttlSeconds = 43200): string
    {
        $parts = parse_url($endpoint);
        $aud = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');

        $header = self::b64urlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64urlEncode(json_encode([
            'aud' => $aud,
            'exp' => time() + $ttlSeconds,
            'sub' => $subject,
        ], JSON_UNESCAPED_SLASHES));

        $signingInput = $header . '.' . $claims;
        $privKey = openssl_pkey_get_private($privatePem);
        if (!$privKey) {
            throw new RuntimeException('Invalid VAPID private key PEM.');
        }

        $derSig = '';
        if (!openssl_sign($signingInput, $derSig, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Failed to sign VAPID JWT.');
        }

        $rawSig = self::derToJoseSignature($derSig);
        return $signingInput . '.' . self::b64urlEncode($rawSig);
    }

    /**
     * Wrap a 65-byte uncompressed P-256 public key into a PEM SubjectPublicKeyInfo block.
     */
    public static function rawP256PublicKeyToPem(string $raw65): string
    {
        if (strlen($raw65) !== 65 || ord($raw65[0]) !== 0x04) {
            throw new RuntimeException('Invalid uncompressed P-256 public key (expected 65 bytes starting with 0x04).');
        }
        // ASN.1 SPKI prefix for id-ecPublicKey + prime256v1 + BIT STRING (66 bytes)
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw65;
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /**
     * Encrypt a Web Push payload per RFC 8291 (aes128gcm content coding).
     */
    public static function encryptPayload(string $plaintext, string $userP256dhB64, string $userAuthB64, ?string $fixedSalt = null): string
    {
        $uaPublic   = self::b64urlDecode($userP256dhB64);
        $authSecret = self::b64urlDecode($userAuthB64);

        if (strlen($uaPublic) !== 65) {
            throw new RuntimeException('Invalid subscription p256dh key length.');
        }
        if (strlen($authSecret) < 16) {
            throw new RuntimeException('Invalid subscription auth secret length.');
        }

        $ephemeral = self::generateECKeyPair();
        $asPublic  = $ephemeral['public_bin'];
        $asPrivKey = $ephemeral['private_res'];

        $uaPubPem  = self::rawP256PublicKeyToPem($uaPublic);
        $uaPubKey  = openssl_pkey_get_public($uaPubPem);
        if (!$uaPubKey) {
            throw new RuntimeException('Failed to parse subscriber public key.');
        }

        $ecdhSecret = openssl_pkey_derive($uaPubKey, $asPrivKey, 32);
        if ($ecdhSecret === false || strlen($ecdhSecret) === 0) {
            throw new RuntimeException('ECDH key derivation failed.');
        }
        $ecdhSecret = str_pad($ecdhSecret, 32, "\x00", STR_PAD_LEFT);

        $salt = $fixedSalt !== null ? $fixedSalt : random_bytes(16);

        // RFC 8291 Section 3.3: Key derivation via HKDF-SHA-256
        $prkKey  = hash_hmac('sha256', $ecdhSecret, $authSecret, true);
        $keyInfo = "WebPush: info\x00" . $uaPublic . $asPublic;
        $ikm     = substr(hash_hmac('sha256', $keyInfo . "\x01", $prkKey, true), 0, 32);

        $prk   = hash_hmac('sha256', $ikm, $salt, true);
        $cek   = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\x00\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\x00\x01", $prk, true), 0, 12);

        // RFC 8188 final record delimiter (0x02)
        $padded = $plaintext . "\x02";
        $tag = '';
        $ciphertext = openssl_encrypt($padded, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('AES-128-GCM encryption failed.');
        }

        // RFC 8188 aes128gcm header: salt(16) || rs(4) || idlen(1) || keyid(65) || ciphertext || tag(16)
        $rs = 4096;
        return $salt . pack('N', $rs) . chr(strlen($asPublic)) . $asPublic . $ciphertext . $tag;
    }

    /**
     * Send an encrypted, VAPID-authenticated Web Push notification to one subscription.
     */
    public static function sendNotification(
        array $subscription,
        array $payload,
        array $vapidKeys,
        array $options = []
    ): array {
        $endpoint = trim((string)($subscription['endpoint'] ?? ''));
        $p256dh   = trim((string)($subscription['p256dh'] ?? ''));
        $auth     = trim((string)($subscription['auth'] ?? ''));

        if ($endpoint === '' || $p256dh === '' || $auth === '') {
            return ['success' => false, 'http_status' => 0, 'expired' => false, 'error' => 'Incomplete subscription record'];
        }

        try {
            $jsonPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $encrypted   = self::encryptPayload($jsonPayload, $p256dh, $auth);
            $jwt         = self::buildVapidJwt($endpoint, $vapidKeys['private_pem'], $vapidKeys['subject']);
        } catch (Throwable $e) {
            return ['success' => false, 'http_status' => 0, 'expired' => false, 'error' => $e->getMessage()];
        }

        $ttl     = (int)($options['ttl'] ?? 3600);
        $urgency = $options['urgency'] ?? 'high';
        $topic   = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($options['topic'] ?? ''));

        $headers = [
            'Authorization: vapid t=' . $jwt . ', k=' . $vapidKeys['public_key'],
            'Content-Encoding: aes128gcm',
            'Content-Type: application/octet-stream',
            'Content-Length: ' . strlen($encrypted),
            'TTL: ' . $ttl,
            'Urgency: ' . $urgency,
        ];
        if ($topic !== '') {
            $headers[] = 'Topic: ' . substr($topic, 0, 32);
        }

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $encrypted,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $resp     = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        $ok      = ($httpCode >= 200 && $httpCode < 300);
        $expired = in_array($httpCode, [404, 410], true);

        return [
            'success'     => $ok,
            'http_status' => $httpCode,
            'expired'     => $expired,
            'error'       => $ok ? null : ($curlErr ?: "HTTP {$httpCode}: " . substr((string)$resp, 0, 200)),
        ];
    }

    /**
     * Send push notification to all registered devices for a staff_id and prune expired ones.
     */
    public static function sendToStaff(mysqli $conn, string $staff_id, array $payload, array $options = []): array
    {
        $vapidKeys = self::getVapidKeys($conn);

        $stmt = $conn->prepare("SELECT id, endpoint, p256dh, auth FROM `push_subscriptions` WHERE staff_id = ?");
        if (!$stmt) {
            return ['sent' => 0, 'failed' => 0, 'pruned' => 0, 'devices' => 0];
        }
        $stmt->bind_param("s", $staff_id);
        $stmt->execute();
        $res = $stmt->get_result();
        $subs = [];
        while ($row = $res->fetch_assoc()) {
            $subs[] = $row;
        }
        $stmt->close();

        $sent = 0;
        $failed = 0;
        $pruned = 0;
        $errors = [];

        foreach ($subs as $sub) {
            $r = self::sendNotification($sub, $payload, $vapidKeys, $options);
            if ($r['success']) {
                $sent++;
            } else {
                $failed++;
                if (!empty($r['error'])) $errors[] = $r['error'];
                if (!empty($r['expired'])) {
                    $del = $conn->prepare("DELETE FROM `push_subscriptions` WHERE id = ?");
                    if ($del) {
                        $sid = (int)$sub['id'];
                        $del->bind_param("i", $sid);
                        $del->execute();
                        $del->close();
                        $pruned++;
                    }
                }
            }
        }

        return [
            'devices' => count($subs),
            'sent'    => $sent,
            'failed'  => $failed,
            'pruned'  => $pruned,
            'errors'  => $errors,
        ];
    }

    /**
     * High-speed parallel batch push using curl_multi_init().
     * Fires all staff push alarms simultaneously (~0.5s total for 30+ devices — zero Vercel timeout risk!).
     * Returns per-staff summary map: [staff_id => ['devices'=>int,'sent'=>int,'failed'=>int,'errors'=>string[]]].
     */
    public static function sendBatchToStaffIds(mysqli $conn, array $staffIds, array $payload, array $options = []): array
    {
        $staffIds = array_values(array_unique(array_filter($staffIds, fn($s) => is_string($s) && $s !== '')));
        $summary = [];
        foreach ($staffIds as $sid) {
            $summary[$sid] = ['devices' => 0, 'sent' => 0, 'failed' => 0, 'errors' => []];
        }
        if (empty($staffIds)) return $summary;

        $vapidKeys = self::getVapidKeys($conn);

        // Fetch all subscriptions for all target staff in ONE single SQL query
        $placeholders = implode(',', array_fill(0, count($staffIds), '?'));
        $types = str_repeat('s', count($staffIds));
        $stmt = $conn->prepare("SELECT id, staff_id, endpoint, p256dh, auth FROM `push_subscriptions` WHERE staff_id IN ({$placeholders})");
        if (!$stmt) return $summary;
        $stmt->bind_param($types, ...array_values($staffIds));
        $stmt->execute();
        $res = $stmt->get_result();
        $allSubs = [];
        while ($row = $res->fetch_assoc()) {
            $allSubs[] = $row;
            if (isset($summary[$row['staff_id']])) {
                $summary[$row['staff_id']]['devices']++;
            }
        }
        $stmt->close();

        if (empty($allSubs)) return $summary;

        $jsonPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ttl     = (int)($options['ttl'] ?? 3600);
        $urgency = $options['urgency'] ?? 'high';
        $topic   = preg_replace('/[^a-zA-Z0-9_\-]/', '', (string)($options['topic'] ?? ''));

        // Cache VAPID JWT per push-service origin (aud) so 30 FCM devices only sign once!
        $jwtCache = [];
        $expiredIds = [];

        // Process in parallel waves of 25 concurrent HTTP pushes
        foreach (array_chunk($allSubs, 25) as $chunk) {
            $mh = curl_multi_init();
            $handles = [];

            foreach ($chunk as $sub) {
                $sid      = $sub['staff_id'];
                $endpoint = trim((string)$sub['endpoint']);
                $p256dh   = trim((string)$sub['p256dh']);
                $auth     = trim((string)$sub['auth']);

                try {
                    $encrypted = self::encryptPayload($jsonPayload, $p256dh, $auth);
                    $parts = parse_url($endpoint);
                    $audKey = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
                    if (!isset($jwtCache[$audKey])) {
                        $jwtCache[$audKey] = self::buildVapidJwt($endpoint, $vapidKeys['private_pem'], $vapidKeys['subject']);
                    }
                    $jwt = $jwtCache[$audKey];
                } catch (Throwable $e) {
                    $summary[$sid]['failed']++;
                    $summary[$sid]['errors'][] = $e->getMessage();
                    continue;
                }

                $headers = [
                    'Authorization: vapid t=' . $jwt . ', k=' . $vapidKeys['public_key'],
                    'Content-Encoding: aes128gcm',
                    'Content-Type: application/octet-stream',
                    'Content-Length: ' . strlen($encrypted),
                    'TTL: ' . $ttl,
                    'Urgency: ' . $urgency,
                ];
                if ($topic !== '') {
                    $headers[] = 'Topic: ' . substr($topic, 0, 32);
                }

                $ch = curl_init($endpoint);
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $encrypted,
                    CURLOPT_HTTPHEADER     => $headers,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_TIMEOUT        => 7,
                    CURLOPT_SSL_VERIFYPEER => true,
                ]);
                curl_multi_add_handle($mh, $ch);
                $handles[] = ['ch' => $ch, 'sub' => $sub];
            }

            // Execute all handles in parallel
            $active = null;
            do {
                $status = curl_multi_exec($mh, $active);
                if ($active) {
                    if (curl_multi_select($mh, 0.5) === -1) {
                        usleep(10000);
                    }
                }
            } while ($active && $status === CURLM_OK);

            foreach ($handles as $entry) {
                $ch  = $entry['ch'];
                $sub = $entry['sub'];
                $sid = $sub['staff_id'];
                $resp = curl_multi_getcontent($ch);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlErr  = curl_error($ch);

                if ($httpCode >= 200 && $httpCode < 300) {
                    $summary[$sid]['sent']++;
                } else {
                    $summary[$sid]['failed']++;
                    $summary[$sid]['errors'][] = $curlErr ?: "HTTP {$httpCode}: " . substr((string)$resp, 0, 180);
                    if (in_array($httpCode, [404, 410], true)) {
                        $expiredIds[] = (int)$sub['id'];
                    }
                }

                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }

            curl_multi_close($mh);
        }

        // Prune expired 404/410 subscriptions in one batch
        if (!empty($expiredIds)) {
            $idList = implode(',', array_map('intval', array_unique($expiredIds)));
            $conn->query("DELETE FROM `push_subscriptions` WHERE id IN ({$idList})");
        }

        return $summary;
    }
}
