<?php
/**
 * APIs/Zendo/_common.php
 *
 * Shared helpers for Zendo JSON API endpoints (request decoding, JSON replies,
 * and cookie/token session hydration).
 */

require_once __DIR__ . '/../../Database/ConnectionManager.php';
require_once __DIR__ . '/../../AccountFiles/AccountSessionAPI.php';
require_once __DIR__ . '/../../AccountFiles/AccountDatabaseAPI.php';
require_once __DIR__ . '/../../AccountFiles/UsernameRules.php';
require_once __DIR__ . '/../../Assets/patreon-php-master/src/PatreonLibraries.php';
require_once __DIR__ . '/../../Database/functions.inc.php';

function ZendoOriginAllowed(string $origin): bool {
    if ($origin === '') return false;
    $parsed = @parse_url($origin);
    if (!is_array($parsed)) return false;
    $scheme = strtolower(strval($parsed['scheme'] ?? ''));
    $host = strtolower(strval($parsed['host'] ?? ''));
    if ($scheme === 'zendo-arena') return true;
    if ($scheme !== 'http' && $scheme !== 'https') return false;
    return in_array($host, ['localhost', '127.0.0.1', 'zendo.gg', 'app.zendo.gg'], true)
        || str_ends_with($host, '.zendo.gg');
}

function ZendoSendCorsHeaders(): void {
    $origin = trim(strval($_SERVER['HTTP_ORIGIN'] ?? ''));
    if (ZendoOriginAllowed($origin)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Credentials: true');
    }
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
}

function ZendoRequirePost(): void {
    if (strtoupper(strval($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        ZendoJsonResponse([
            'success' => false,
            'message' => 'POST request required.',
        ], 405);
    }
}

function ZendoHandlePreflight(): void {
    ZendoSendCorsHeaders();
    if (strtoupper(strval($_SERVER['REQUEST_METHOD'] ?? '')) === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function ZendoJsonResponse(array $payload, int $statusCode = 200): void {
    if (!headers_sent()) {
        ZendoSendCorsHeaders();
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($statusCode);
    }
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function ZendoReadRequestInput(bool $includeGet = true): array {
    $data = [];
    if ($includeGet && is_array($_GET)) {
        foreach ($_GET as $k => $v) $data[$k] = $v;
    }
    if (is_array($_POST)) {
        foreach ($_POST as $k => $v) $data[$k] = $v;
    }
    $rawBody = @file_get_contents('php://input');
    if (is_string($rawBody) && trim($rawBody) !== '') {
        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            foreach ($decoded as $k => $v) $data[$k] = $v;
        }
    }
    return $data;
}

function ZendoFormatUserRow(array $row): array {
    return [
        'id' => intval($row['usersId'] ?? 0),
        'username' => strval($row['usersUid'] ?? ''),
        'email' => strval($row['usersEmail'] ?? ''),
    ];
}

function ZendoIssueRememberToken(int $userId): string {
    $rawToken = bin2hex(random_bytes(32));
    $hashedToken = hash('sha256', $rawToken);
    $conn = GetLocalMySQLConnection();
    if ($conn) {
        $stmt = $conn->prepare('UPDATE users SET rememberMeToken = ? WHERE usersId = ?');
        if ($stmt) {
            $stmt->bind_param('si', $hashedToken, $userId);
            $stmt->execute();
            $stmt->close();
        }
        $conn->close();
    }
    SetAccountRememberMeCookie($rawToken, time() + (86400 * 90));
    $_COOKIE['rememberMeToken'] = $rawToken;
    return $rawToken;
}

function ZendoLoadUserByRememberToken(string $rawToken): ?array {
    $rawToken = trim($rawToken);
    if ($rawToken === '') return null;
    $hashedToken = hash('sha256', $rawToken);

    $conn = GetLocalMySQLConnection();
    if (!$conn) return null;

    $stmt = $conn->prepare('SELECT * FROM users WHERE rememberMeToken = ? OR rememberMeToken = ? LIMIT 1');
    if (!$stmt) {
        $conn->close();
        return null;
    }
    $stmt->bind_param('ss', $hashedToken, $rawToken);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    if (is_array($row) && isset($row['rememberMeToken']) && hash_equals($rawToken, strval($row['rememberMeToken']))) {
        $upgrade = $conn->prepare('UPDATE users SET rememberMeToken = ? WHERE usersId = ? AND rememberMeToken = ?');
        if ($upgrade) {
            $uid = intval($row['usersId']);
            $upgrade->bind_param('sis', $hashedToken, $uid, $rawToken);
            $upgrade->execute();
            $upgrade->close();
        }
    }

    $conn->close();
    return is_array($row) ? $row : null;
}

function ZendoHydrateSession(array $input = []): ?array {
    CheckSession();

    $explicitToken = trim(strval($input['rememberToken'] ?? ''));
    $cookieToken = trim(strval($_COOKIE['rememberMeToken'] ?? ''));

    // If session is empty (or an explicit rememberToken was supplied), hydrate from token.
    if (empty($_SESSION['userid'])) {
        $token = $explicitToken !== '' ? $explicitToken : $cookieToken;
        if ($token !== '') {
            $row = ZendoLoadUserByRememberToken($token);
            if ($row !== null && intval($row['isBanned'] ?? 0) === 0) {
                EstablishUserSessionFromData($row, false);
                SetAccountRememberMeCookie($token, time() + (86400 * 90));
                $_COOKIE['rememberMeToken'] = $token;
                return ZendoFormatUserRow($row);
            }
        }
        return null;
    }

    $uid = intval($_SESSION['userid']);
    if ($uid <= 0) return null;

    $conn = GetLocalMySQLConnection();
    if (!$conn) {
        return [
            'id' => $uid,
            'username' => strval($_SESSION['useruid'] ?? ''),
            'email' => strval($_SESSION['useremail'] ?? ''),
        ];
    }
    $stmt = $conn->prepare('SELECT usersId, usersUid, usersEmail, isBanned FROM users WHERE usersId = ? LIMIT 1');
    if (!$stmt) {
        $conn->close();
        return null;
    }
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    $conn->close();

    if (!is_array($row) || intval($row['isBanned'] ?? 0) !== 0) {
        return null;
    }
    return ZendoFormatUserRow($row);
}
