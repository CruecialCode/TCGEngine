<?php
/**
 * APIs/Zendo/Auth.php
 *
 * JSON authentication bridge for Zendo Practice:
 *   - action=signup  (username, email, password)
 *   - action=login   (identifier [username or email], password)
 *   - action=hydrate (rememberToken via body or cookie)
 *   - action=session (inspect or hydrate active session)
 *   - action=logout  (revoke remember token, destroy PHP session, expire cookies)
 */

require_once __DIR__ . '/_common.php';

ZendoHandlePreflight();

$action = strtolower(trim(strval($_GET['action'] ?? $_POST['action'] ?? '')));
$isPost = strtoupper(strval($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST';
$input = ZendoReadRequestInput(!$isPost);
if ($action === '') {
    $action = strtolower(trim(strval($input['action'] ?? 'session')));
}
if ($action !== 'session') {
    ZendoRequirePost();
}

switch ($action) {
    case 'signup': {
        $username = trim(strval($input['username'] ?? ''));
        $email = trim(strval($input['email'] ?? ''));
        $password = strval($input['password'] ?? '');

        if ($username === '' || $email === '' || $password === '') {
            ZendoJsonResponse([
                'success' => false,
                'authenticated' => false,
                'message' => 'Username, email, and password are required.',
            ], 400);
        }

        if (!UsernameIsValid($username)) {
            ZendoJsonResponse([
                'success' => false,
                'authenticated' => false,
                'message' => UsernameRuleMessage(),
            ], 400);
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            ZendoJsonResponse([
                'success' => false,
                'authenticated' => false,
                'message' => 'Please enter a valid email address.',
            ], 400);
        }

        if (strlen($password) < 6) {
            ZendoJsonResponse([
                'success' => false,
                'authenticated' => false,
                'message' => 'Password must be at least 6 characters.',
            ], 400);
        }

        $conn = GetLocalMySQLConnection();
        if (!$conn) {
            ZendoJsonResponse([
                'success' => false,
                'authenticated' => false,
                'message' => 'Database connection failed.',
            ], 500);
        }

        $check = $conn->prepare('SELECT usersId, usersUid, usersEmail FROM users WHERE usersUid = ? OR usersEmail = ? LIMIT 1');
        if (!$check) {
            $conn->close();
            ZendoJsonResponse(['success' => false, 'authenticated' => false, 'message' => 'Failed to validate account uniqueness.'], 500);
        }
        $check->bind_param('ss', $username, $email);
        $check->execute();
        $existing = $check->get_result()->fetch_assoc();
        $check->close();

        if (is_array($existing)) {
            $conn->close();
            $conflictMsg = strcasecmp(strval($existing['usersUid'] ?? ''), $username) === 0
                ? 'That username is already taken.'
                : 'An account with that email already exists.';
            ZendoJsonResponse([
                'success' => false,
                'authenticated' => false,
                'message' => $conflictMsg,
            ], 409);
        }

        $hashedPwd = password_hash($password, PASSWORD_DEFAULT);
        $insert = $conn->prepare('INSERT INTO users (usersUid, usersEmail, usersPwd) VALUES (?, ?, ?)');
        if (!$insert) {
            $conn->close();
            ZendoJsonResponse(['success' => false, 'authenticated' => false, 'message' => 'Failed to create account.'], 500);
        }
        $insert->bind_param('sss', $username, $email, $hashedPwd);
        $ok = $insert->execute();
        $newUserId = intval($conn->insert_id);
        $insert->close();

        if (!$ok || $newUserId <= 0) {
            $conn->close();
            ZendoJsonResponse(['success' => false, 'authenticated' => false, 'message' => 'Unable to create account.'], 500);
        }

        StampUserDateCreated($conn, $newUserId);

        $load = $conn->prepare('SELECT * FROM users WHERE usersId = ? LIMIT 1');
        $load->bind_param('i', $newUserId);
        $load->execute();
        $userRow = $load->get_result()->fetch_assoc();
        $load->close();
        $conn->close();

        if (!is_array($userRow)) {
            ZendoJsonResponse(['success' => false, 'authenticated' => false, 'message' => 'Account created but failed to load profile.'], 500);
        }

        EstablishUserSessionFromData($userRow, false);
        $rememberToken = ZendoIssueRememberToken($newUserId);

        ZendoJsonResponse([
            'success' => true,
            'authenticated' => true,
            'user' => ZendoFormatUserRow($userRow),
            'rememberToken' => $rememberToken,
        ], 201);
    }

    case 'login': {
        $identifier = trim(strval($input['identifier'] ?? $input['username'] ?? $input['email'] ?? ''));
        $password = strval($input['password'] ?? '');

        if ($identifier === '' || $password === '') {
            ZendoJsonResponse([
                'success' => false,
                'authenticated' => false,
                'message' => 'Username/email and password are required.',
            ], 400);
        }

        $conn = GetLocalMySQLConnection();
        if (!$conn) {
            ZendoJsonResponse(['success' => false, 'authenticated' => false, 'message' => 'Database connection failed.'], 500);
        }

        $stmt = $conn->prepare('SELECT * FROM users WHERE usersUid = ? OR usersEmail = ? LIMIT 1');
        if (!$stmt) {
            $conn->close();
            ZendoJsonResponse(['success' => false, 'authenticated' => false, 'message' => 'Failed to look up account.'], 500);
        }
        $stmt->bind_param('ss', $identifier, $identifier);
        $stmt->execute();
        $userRow = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $conn->close();

        $hash = is_array($userRow) ? strval($userRow['usersPwd'] ?? '') : '';
        if (!is_array($userRow) || $hash === '' || !password_verify($password, $hash)) {
            ZendoJsonResponse([
                'success' => false,
                'authenticated' => false,
                'message' => 'Invalid username/email or password.',
            ], 401);
        }

        if (intval($userRow['isBanned'] ?? 0) !== 0) {
            ZendoJsonResponse([
                'success' => false,
                'authenticated' => false,
                'message' => 'This account is suspended.',
            ], 403);
        }

        EstablishUserSessionFromData($userRow, false);
        $rememberToken = ZendoIssueRememberToken(intval($userRow['usersId']));

        ZendoJsonResponse([
            'success' => true,
            'authenticated' => true,
            'user' => ZendoFormatUserRow($userRow),
            'rememberToken' => $rememberToken,
        ]);
    }

    case 'hydrate': {
        $token = trim(strval($input['rememberToken'] ?? $_COOKIE['rememberMeToken'] ?? ''));
        if ($token === '') {
            ZendoJsonResponse([
                'success' => false,
                'authenticated' => false,
                'user' => null,
                'message' => 'Remember token is required.',
            ], 401);
        }

        $userRow = ZendoLoadUserByRememberToken($token);
        if (!is_array($userRow) || intval($userRow['isBanned'] ?? 0) !== 0) {
            ZendoJsonResponse([
                'success' => false,
                'authenticated' => false,
                'user' => null,
                'message' => 'Invalid or expired remember token.',
            ], 401);
        }

        EstablishUserSessionFromData($userRow, false);
        SetAccountRememberMeCookie($token, time() + (86400 * 90));

        ZendoJsonResponse([
            'success' => true,
            'authenticated' => true,
            'user' => ZendoFormatUserRow($userRow),
        ]);
    }

    case 'session': {
        $user = ZendoHydrateSession($input);
        ZendoJsonResponse([
            'success' => true,
            'authenticated' => $user !== null,
            'user' => $user,
        ]);
    }

    case 'logout': {
        $user = ZendoHydrateSession($input);
        $uid = $user !== null ? intval($user['id']) : 0;

        if ($uid > 0) {
            $conn = GetLocalMySQLConnection();
            if ($conn) {
                $stmt = $conn->prepare('UPDATE users SET rememberMeToken = NULL WHERE usersId = ?');
                if ($stmt) {
                    $stmt->bind_param('i', $uid);
                    $stmt->execute();
                    $stmt->close();
                }
                $conn->close();
            }
        }

        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_start();
        }
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_unset();
            @session_destroy();
        }

        $expired = time() - 3600;
        if (!headers_sent()) {
            $secure = AccountRequestIsHttps();
            setcookie('rememberMeToken', '', [
                'expires' => $expired,
                'path' => '/',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            setcookie('lastAuthKey', '', [
                'expires' => $expired,
                'path' => '/',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            $sessionName = session_name();
            if ($sessionName !== '') {
                setcookie($sessionName, '', [
                    'expires' => $expired,
                    'path' => '/',
                    'secure' => $secure,
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            }
        }

        ZendoJsonResponse([
            'success' => true,
            'authenticated' => false,
        ]);
    }

    default:
        ZendoJsonResponse([
            'success' => false,
            'message' => 'Unsupported action. Expected signup, login, hydrate, session, or logout.',
        ], 400);
}
