<?php
declare(strict_types=1);

require __DIR__ . '/../comments/bootstrap.php';

dc_comments_start_session();

function dc_local_json(array $payload, int $status = 200): never
{
    dc_comments_json($payload, $status);
}

function dc_local_require_csrf(): void
{
    dc_comments_require_csrf();
}

function dc_local_rate_limit(PDO $pdo, string $action, int $limit, int $windowSeconds): void
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $rateKey = hash('sha256', $action . '|' . $ip);
    $now = time();

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT window_start, attempts FROM auth_rate_limits WHERE rate_key = ?');
        $stmt->execute([$rateKey]);
        $row = $stmt->fetch();

        if (!$row || ($now - (int) $row['window_start']) >= $windowSeconds) {
            $stmt = $pdo->prepare(
                'INSERT INTO auth_rate_limits (rate_key, window_start, attempts)
                 VALUES (?, ?, 1)
                 ON CONFLICT(rate_key) DO UPDATE SET window_start = excluded.window_start, attempts = 1'
            );
            $stmt->execute([$rateKey, $now]);
            $pdo->commit();
            return;
        }

        if ((int) $row['attempts'] >= $limit) {
            $pdo->rollBack();
            dc_local_json(['ok' => false, 'error' => 'Too many attempts. Please try again later.'], 429);
        }

        $stmt = $pdo->prepare('UPDATE auth_rate_limits SET attempts = attempts + 1 WHERE rate_key = ?');
        $stmt->execute([$rateKey]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function dc_local_verify_recaptcha(string $token): void
{
    $config = dc_comments_config();
    $secret = (string) $config['recaptcha_secret_key'];

    if ($secret === '' || (string) $config['recaptcha_site_key'] === '') {
        dc_local_json(['ok' => false, 'error' => 'Reader registration CAPTCHA is not configured yet.'], 503);
    }

    if ($token === '') {
        dc_local_json(['ok' => false, 'error' => 'Complete the CAPTCHA first.'], 400);
    }

    $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'secret' => $secret,
            'response' => $token,
            'remoteip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $body = curl_exec($ch);
    $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($body === false || $httpStatus < 200 || $httpStatus >= 300) {
        error_log('Local auth reCAPTCHA request failed: HTTP ' . $httpStatus . ' ' . $curlError);
        dc_local_json(['ok' => false, 'error' => 'CAPTCHA verification is temporarily unavailable.'], 503);
    }

    $result = json_decode($body, true);
    if (!is_array($result) || empty($result['success'])) {
        dc_local_json(['ok' => false, 'error' => 'CAPTCHA verification failed. Please try again.'], 400);
    }
}

function dc_local_normalize_username(string $username): string
{
    return strtolower(trim($username));
}

function dc_local_validate_username(string $username): void
{
    if (!preg_match('/^[a-z0-9_.-]{3,32}$/', $username)) {
        dc_local_json([
            'ok' => false,
            'error' => 'Username must be 3-32 characters using letters, numbers, dot, dash, or underscore.'
        ], 400);
    }
}

function dc_local_validate_password(string $password): void
{
    $length = strlen($password);
    if ($length < 8 || $length > 200) {
        dc_local_json(['ok' => false, 'error' => 'Password must be 8-200 characters.'], 400);
    }
    if (!preg_match('/[A-Z]/', $password)) {
        dc_local_json(['ok' => false, 'error' => 'Password must contain at least 1 capital letter.'], 400);
    }
    if (!preg_match('/[^A-Za-z0-9]/', $password)) {
        dc_local_json(['ok' => false, 'error' => 'Password must contain at least 1 special character.'], 400);
    }
}

function dc_local_identity_key(string $value): string
{
    $value = mb_strtolower(trim($value));
    return preg_replace('/[^a-z0-9]+/u', '', $value) ?? '';
}

function dc_local_reserved_identity_reason(string $username, string $displayName): ?string
{
    $usernameKey = dc_local_identity_key($username);
    $displayKey = dc_local_identity_key($displayName);

    $protectedUsername = false;

    if ($usernameKey !== '') {
        $protectedUsername =
            (
                str_starts_with($usernameKey, 'sonja')
                && (
                    $usernameKey === 'sonja'
                    || str_contains($usernameKey, 'michelle')
                    || str_contains($usernameKey, 'michele')
                    || str_contains($usernameKey, 'thomas')
                )
            )
            ||
            (
                (str_starts_with($usernameKey, 'nikki') || str_starts_with($usernameKey, 'nicole'))
                && (
                    $usernameKey === 'nikki'
                    || str_contains($usernameKey, 'lyn')
                    || str_contains($usernameKey, 'dunlap')
                )
            );
    }

    if ($protectedUsername) {
        return 'That username is reserved.';
    }

    if ($displayKey !== '') {
        $protectedDisplay =
            (
                str_starts_with($displayKey, 'sonja')
                && (
                    $displayKey === 'sonjamichelle'
                    || $displayKey === 'sonjamichele'
                    || str_contains($displayKey, 'thomas')
                )
            )
            ||
            (
                (str_starts_with($displayKey, 'nikki') || str_starts_with($displayKey, 'nicole'))
                && (
                    $displayKey === 'nikkilyn'
                    || str_contains($displayKey, 'nikkilyn')
                    || str_contains($displayKey, 'nicolelyn')
                    || str_contains($displayKey, 'dunlap')
                )
            );

        if ($protectedDisplay) {
            return 'That display name is reserved.';
        }
    }

    return null;
}

function dc_local_clean_header_value(string $value): string
{
    return trim(str_replace(["\r", "\n"], ' ', $value));
}

function dc_local_send_signup_notice(array $details): void
{
    $to = trim((string) (getenv('AURORA_NOTIFICATION_EMAIL') ?: ''));
    if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
        return;
    }
    $subject = 'New Aurora reader account';

    $lines = [
        'A new reader account was created.',
        '',
        'Date/Time: ' . ($details['date_time'] ?? ''),
        'UUID: ' . ($details['uuid'] ?? ''),
        'Username: ' . ($details['username'] ?? ''),
        'Display name: ' . ($details['display_name'] ?? ''),
        'How they heard about the book: ' . ($details['referral'] ?? 'Not provided'),
        '',
        'Connection/browser information supplied during the normal web request:',
        'IP address: ' . ($details['ip'] ?? 'Unavailable'),
        'Browser/User-Agent: ' . ($details['user_agent'] ?? 'Unavailable'),
        'Browser language(s): ' . ($details['accept_language'] ?? 'Unavailable'),
        'Browser timezone: ' . ($details['browser_timezone'] ?? 'Unavailable'),
        'Referring page: ' . ($details['referrer'] ?? 'Unavailable'),
        '',
        'No password, recovery code, or reCAPTCHA token is included in this notice.',
    ];

    $headers = [
        'From: Aurora <' . (getenv('AURORA_MAIL_FROM') ?: 'no-reply@aurora-systems.tech') . '>',
        'Content-Type: text/plain; charset=UTF-8',
    ];

    $sent = @mail(
        $to,
        $subject,
        implode("\r\n", $lines),
        implode("\r\n", $headers)
    );

    if (!$sent) {
        error_log('New reader signup notification email could not be sent.');
    }
}

function dc_local_make_uuid_v4(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

    $hex = bin2hex($bytes);

    return sprintf(
        '%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20, 12)
    );
}

function dc_local_make_recovery_code(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $groups = [];
    for ($g = 0; $g < 4; $g++) {
        $part = '';
        for ($i = 0; $i < 5; $i++) {
            $part .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $groups[] = $part;
    }
    return implode('-', $groups);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    dc_local_json(['ok' => false, 'error' => 'POST required.'], 405);
}

dc_local_require_csrf();

try {
    $pdo = dc_comments_db();
    $config = dc_comments_config();
    $action = trim((string) ($_POST['action'] ?? ''));

    if ($action === 'validate_registration_field') {
        $field = trim((string) ($_POST['field'] ?? ''));
        $value = trim((string) ($_POST['value'] ?? ''));

        if (!in_array($field, ['username', 'display_name'], true)) {
            dc_local_json(['ok' => false, 'error' => 'Invalid validation field.'], 400);
        }

        if ($field === 'username') {
            $username = dc_local_normalize_username($value);

            try {
                dc_local_validate_username($username);
            } catch (Throwable $error) {
                dc_local_json([
                    'ok' => true,
                    'valid' => false,
                    'message' => $error->getMessage(),
                ]);
            }

            $reservedReason = dc_local_reserved_identity_reason($username, '');
            if ($reservedReason !== null) {
                dc_local_json([
                    'ok' => true,
                    'valid' => false,
                    'message' => $reservedReason,
                ]);
            }

            $check = $pdo->prepare(
                "SELECT 1
                   FROM users
                  WHERE provider = 'local'
                    AND lower(provider_user_id) = lower(?)
                  LIMIT 1"
            );
            $check->execute([$username]);

            if ($check->fetchColumn()) {
                dc_local_json([
                    'ok' => true,
                    'valid' => false,
                    'message' => 'That username is already in use.',
                ]);
            }

            dc_local_json([
                'ok' => true,
                'valid' => true,
                'message' => 'Username is available.',
                'normalized_value' => $username,
            ]);
        }

        if (mb_strlen($value) < 2 || mb_strlen($value) > 60) {
            dc_local_json([
                'ok' => true,
                'valid' => false,
                'message' => 'Display name must be between 2 and 60 characters.',
            ]);
        }

        $reservedReason = dc_local_reserved_identity_reason('', $value);
        if ($reservedReason !== null) {
            dc_local_json([
                'ok' => true,
                'valid' => false,
                'message' => $reservedReason,
            ]);
        }

        /*
         * Display names are not globally unique, but exact matches to an
         * existing display name are rejected to reduce impersonation/confusion.
         */
        $check = $pdo->prepare(
            'SELECT 1
               FROM users
              WHERE lower(display_name) = lower(?)
              LIMIT 1'
        );
        $check->execute([$value]);

        if ($check->fetchColumn()) {
            dc_local_json([
                'ok' => true,
                'valid' => false,
                'message' => 'That display name is already in use.',
            ]);
        }

        dc_local_json([
            'ok' => true,
            'valid' => true,
            'message' => 'Display name is available.',
        ]);
    }

    if ($action === 'register') {
        dc_local_rate_limit($pdo, 'register', 5, 3600);

        $username = dc_local_normalize_username((string) ($_POST['username'] ?? ''));
        $displayName = trim((string) ($_POST['display_name'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $termsAgree = (string) ($_POST['terms_agree'] ?? '') === '1';
        $captcha = trim((string) ($_POST['recaptcha'] ?? ''));
        $referralSource = trim((string) ($_POST['referral_source'] ?? ''));
        $referralOther = trim((string) ($_POST['referral_other'] ?? ''));
        $browserTimezone = trim((string) ($_POST['browser_timezone'] ?? ''));

        dc_local_validate_username($username);
        dc_local_validate_password($password);

        $reservedIdentityReason = dc_local_reserved_identity_reason($username, $displayName);
        if ($reservedIdentityReason !== null) {
            dc_local_json(['ok' => false, 'error' => $reservedIdentityReason], 409);
        }

        if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 60) {
            dc_local_json(['ok' => false, 'error' => 'Display name must be between 2 and 60 characters.'], 400);
        }
        if (!$termsAgree) {
            dc_local_json(['ok' => false, 'error' => 'Agree to the Reader Comment Terms first.'], 400);
        }

        $allowedReferralSources = ['', 'facebook', 'word_of_mouth', 'search_engine', 'other'];
        if (!in_array($referralSource, $allowedReferralSources, true)) {
            dc_local_json(['ok' => false, 'error' => 'Invalid referral source.'], 400);
        }
        if ($referralSource !== 'other') {
            $referralOther = '';
        }
        if (mb_strlen($referralOther) > 200) {
            dc_local_json(['ok' => false, 'error' => 'Other referral details are too long.'], 400);
        }
        if (mb_strlen($browserTimezone) > 100) {
            $browserTimezone = mb_substr($browserTimezone, 0, 100);
        }

        dc_local_verify_recaptcha($captcha);

        $check = $pdo->prepare(
            "SELECT 1 FROM users
              WHERE provider = 'local'
                AND lower(provider_user_id) = lower(?)"
        );
        $check->execute([$username]);
        if ($check->fetchColumn()) {
            dc_local_json(['ok' => false, 'error' => 'That username is already in use.'], 409);
        }

        $check = $pdo->prepare(
            'SELECT 1 FROM users
              WHERE lower(display_name) = lower(?)'
        );
        $check->execute([$displayName]);
        if ($check->fetchColumn()) {
            dc_local_json(['ok' => false, 'error' => 'That display name is already in use.'], 409);
        }

        $recoveryCode = dc_local_make_recovery_code();
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $recoveryHash = password_hash($recoveryCode, PASSWORD_DEFAULT);

        $registrationIp = dc_local_clean_header_value((string) ($_SERVER['REMOTE_ADDR'] ?? 'Unavailable'));
        $registrationUserAgent = dc_local_clean_header_value((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Unavailable'));
        $registrationAcceptLanguage = dc_local_clean_header_value((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'Unavailable'));
        $registrationTimezone = dc_local_clean_header_value($browserTimezone !== '' ? $browserTimezone : 'Unavailable');
        $registrationReferrer = dc_local_clean_header_value((string) ($_SERVER['HTTP_REFERER'] ?? 'Unavailable'));

        $pdo->beginTransaction();
        try {
            $accountUuid = dc_local_make_uuid_v4();

            $stmt = $pdo->prepare(
                "INSERT INTO users
                    (
                        provider,
                        provider_user_id,
                        email,
                        display_name,
                        avatar_url,
                        account_uuid,
                        referral_source,
                        referral_other,
                        registration_ip,
                        registration_user_agent,
                        registration_accept_language,
                        registration_timezone,
                        registration_referrer
                    )
                 VALUES
                    ('local', ?, NULL, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $username,
                $displayName,
                $accountUuid,
                $referralSource !== '' ? $referralSource : null,
                $referralOther !== '' ? $referralOther : null,
                $registrationIp,
                $registrationUserAgent,
                $registrationAcceptLanguage,
                $registrationTimezone,
                $registrationReferrer,
            ]);
            $userId = (int) $pdo->lastInsertId();

            $stmt = $pdo->prepare(
                'INSERT INTO local_credentials (user_id, password_hash, recovery_hash)
                 VALUES (?, ?, ?)'
            );
            $stmt->execute([$userId, $passwordHash, $recoveryHash]);

            $stmt = $pdo->prepare(
                'INSERT OR IGNORE INTO terms_acceptance (user_id, terms_version) VALUES (?, ?)'
            );
            $stmt->execute([$userId, $config['terms_version']]);

            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        $referralLabels = [
            'facebook' => 'Facebook Post',
            'word_of_mouth' => 'Word of Mouth',
            'search_engine' => 'Search Engine',
            'other' => 'Other',
        ];
        $referralText = $referralSource !== ''
            ? ($referralLabels[$referralSource] ?? $referralSource)
            : 'Not provided';
        if ($referralSource === 'other' && $referralOther !== '') {
            $referralText .= ': ' . $referralOther;
        }

        $centralNow = new DateTimeImmutable('now', new DateTimeZone('America/Chicago'));
        dc_local_send_signup_notice([
            'date_time' => $centralNow->format('Y-m-d g:i:s A T'),
            'uuid' => $accountUuid,
            'username' => $username,
            'display_name' => $displayName,
            'referral' => $referralText,
            'ip' => $registrationIp,
            'user_agent' => $registrationUserAgent,
            'accept_language' => $registrationAcceptLanguage,
            'browser_timezone' => $registrationTimezone,
            'referrer' => $registrationReferrer,
        ]);

        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;

        dc_local_json([
            'ok' => true,
            'recovery_code' => $recoveryCode,
            'message' => 'Reader account created.'
        ]);
    }

    if ($action === 'login') {
        dc_local_rate_limit($pdo, 'login', 20, 900);

        $username = dc_local_normalize_username((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        dc_local_validate_username($username);

        $stmt = $pdo->prepare(
            "SELECT u.id, u.blocked, COALESCE(u.account_status, 'active') AS account_status, lc.password_hash
               FROM users u
               JOIN local_credentials lc ON lc.user_id = u.id
              WHERE u.provider = 'local' AND u.provider_user_id = ?
              LIMIT 1"
        );
        $stmt->execute([$username]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($password, (string) $row['password_hash'])) {
            dc_local_json(['ok' => false, 'error' => 'Username or password is incorrect.'], 401);
        }
        if ((int) $row['blocked'] === 1) {
            dc_local_json(['ok' => false, 'error' => 'This reader account cannot comment.'], 403);
        }

        if (password_needs_rehash((string) $row['password_hash'], PASSWORD_DEFAULT)) {
            $stmt = $pdo->prepare(
                'UPDATE local_credentials SET password_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ?'
            );
            $stmt->execute([password_hash($password, PASSWORD_DEFAULT), (int) $row['id']]);
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $row['id'];
        dc_local_json(['ok' => true]);
    }

    if ($action === 'recover') {
        dc_local_rate_limit($pdo, 'recover', 10, 3600);

        $username = dc_local_normalize_username((string) ($_POST['username'] ?? ''));
        $recoveryCode = strtoupper(trim((string) ($_POST['recovery_code'] ?? '')));
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $captcha = trim((string) ($_POST['recaptcha'] ?? ''));

        dc_local_validate_username($username);
        dc_local_validate_password($newPassword);
        dc_local_verify_recaptcha($captcha);

        $stmt = $pdo->prepare(
            "SELECT u.id, u.blocked, COALESCE(u.account_status, 'active') AS account_status, lc.recovery_hash
               FROM users u
               JOIN local_credentials lc ON lc.user_id = u.id
              WHERE u.provider = 'local' AND u.provider_user_id = ?
              LIMIT 1"
        );
        $stmt->execute([$username]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($recoveryCode, (string) $row['recovery_hash'])) {
            dc_local_json(['ok' => false, 'error' => 'Username or recovery code is incorrect.'], 401);
        }
        if ((int) $row['blocked'] === 1 || (string) ($row['account_status'] ?? 'active') !== 'active') {
            dc_local_json(['ok' => false, 'error' => 'This account is unavailable.'], 403);
        }

        $newRecoveryCode = dc_local_make_recovery_code();
        $stmt = $pdo->prepare(
            'UPDATE local_credentials
                SET password_hash = ?, recovery_hash = ?, updated_at = CURRENT_TIMESTAMP
              WHERE user_id = ?'
        );
        $stmt->execute([
            password_hash($newPassword, PASSWORD_DEFAULT),
            password_hash($newRecoveryCode, PASSWORD_DEFAULT),
            (int) $row['id'],
        ]);

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $row['id'];

        dc_local_json([
            'ok' => true,
            'recovery_code' => $newRecoveryCode,
            'message' => 'Password reset. Save the new recovery code.'
        ]);
    }

    dc_local_json(['ok' => false, 'error' => 'Unknown local authentication action.'], 400);
} catch (Throwable $error) {
    error_log('Local reader auth failure: ' . $error->getMessage());
    dc_local_json(['ok' => false, 'error' => 'Reader authentication is temporarily unavailable.'], 500);
}
