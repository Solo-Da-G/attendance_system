<?php
/**
 * OPTIONAL PURE-PHP FIREBASE CLOUD MESSAGING (FCM HTTP v1) ENGINE
 * Zero external dependencies — activates automatically ONLY if FIREBASE_SERVICE_ACCOUNT_JSON env var is set.
 * Sends high-priority Android data pushes directly to TDS_Attendance.apk's native loud alarm channel.
 */
class TDSFcmPush
{
    public static function isConfigured(): bool
    {
        return trim((string)(getenv('FIREBASE_SERVICE_ACCOUNT_JSON') ?: '')) !== '';
    }

    private static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function getAccessToken(array $sa): ?string
    {
        $now = time();
        $header = self::b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = self::b64url(json_encode([
            'iss'   => $sa['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now,
            'exp'   => $now + 3600,
        ]));
        $input = $header . '.' . $claims;
        $sig = '';
        $pkey = @openssl_pkey_get_private($sa['private_key'] ?? '');
        if (!$pkey || !@openssl_sign($input, $sig, $pkey, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        $jwt = $input . '.' . self::b64url($sig);

        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_POSTFIELDS     => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
            ]),
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
        $json = json_decode((string)$resp, true);
        return is_array($json) && !empty($json['access_token']) ? $json['access_token'] : null;
    }

    /**
     * Send high-priority native alarm data message to all FCM-registered Android APK devices for given staff IDs.
     */
    public static function sendAlarmToStaffIds(mysqli $conn, array $staffIds, string $type, string $title, string $body): int
    {
        if (!self::isConfigured() || empty($staffIds)) return 0;
        $sa = json_decode((string)getenv('FIREBASE_SERVICE_ACCOUNT_JSON'), true);
        if (!is_array($sa) || empty($sa['project_id']) || empty($sa['client_email']) || empty($sa['private_key'])) {
            return 0;
        }

        $tbl = $conn->query("SHOW TABLES LIKE 'mobile_alarm_devices'");
        if (!$tbl || $tbl->num_rows === 0) return 0;

        $placeholders = implode(',', array_fill(0, count($staffIds), '?'));
        $types = str_repeat('s', count($staffIds));
        $stmt = $conn->prepare("SELECT id, fcm_token FROM `mobile_alarm_devices` WHERE fcm_token IS NOT NULL AND fcm_token <> '' AND staff_id IN ({$placeholders})");
        if (!$stmt) return 0;
        $stmt->bind_param($types, ...array_values($staffIds));
        $stmt->execute();
        $res = $stmt->get_result();
        $tokens = [];
        while ($row = $res->fetch_assoc()) $tokens[] = $row;
        $stmt->close();

        if (empty($tokens)) return 0;
        $accessToken = self::getAccessToken($sa);
        if (!$accessToken) return 0;

        $url = 'https://fcm.googleapis.com/v1/projects/' . urlencode($sa['project_id']) . '/messages:send';
        $sent = 0;

        foreach ($tokens as $row) {
            $payload = [
                'message' => [
                    'token'   => $row['fcm_token'],
                    'android' => [
                        'priority' => 'HIGH',
                        'ttl'      => '1800s',
                    ],
                    'data' => [
                        'alarm_type' => $type,
                        'title'      => $title,
                        'body'       => $body,
                        'sent_at'    => (string)time(),
                    ],
                ],
            ];

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 6,
                CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $accessToken,
                    'Content-Type: application/json; charset=UTF-8',
                ],
            ]);
            curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($code >= 200 && $code < 300) {
                $sent++;
            } elseif ($code === 404 || $code === 410) {
                $id = (int)$row['id'];
                $conn->query("UPDATE `mobile_alarm_devices` SET fcm_token = NULL WHERE id = {$id}");
            }
        }
        return $sent;
    }
}
