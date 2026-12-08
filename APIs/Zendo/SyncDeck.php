<?php
/**
 * APIs/Zendo/SyncDeck.php
 *
 * Syncs a Zendo deck into AzukiDeck (ownership row + AzukiDeck/Games/<id>/Gamestate.txt)
 * so AzukiSim can launch games with deckLink=azukideck:<id> and accumulate per-deck
 * azukicarddeckstats across matches.
 */

require_once __DIR__ . '/_common.php';
require_once __DIR__ . '/../../Core/HTTPLibraries.php';
require_once __DIR__ . '/../../AzukiSim/GeneratedCode/GeneratedCardDictionaries.php';
require_once __DIR__ . '/../../AppCore/Azuki/CardCanonicalization.php';
require_once __DIR__ . '/../../AzukiSim/Custom/DeckImport.php';

ZendoHandlePreflight();
ZendoRequirePost();

const ZENDO_ASSET_SOURCE = 90; // Distinct ownership.assetSource tag for Zendo-synced decks

$input = ZendoReadRequestInput(false);
$user = ZendoHydrateSession($input);
if ($user === null || intval($user['id'] ?? 0) <= 0) {
    ZendoJsonResponse([
        'success' => false,
        'message' => 'Authentication required.',
    ], 401);
}
$userId = intval($user['id']);

function ZendoBuildCardResolverIndex(): array {
    static $index = null;
    if ($index !== null) return $index;

    $index = [
        'exact' => [],
        'short' => [],
        'collector' => [],
        'category' => [],
    ];

    $register = function (string $rawId, string $shortId = '', string $category = '') use (&$index) {
        $rawId = trim($rawId);
        if ($rawId === '') return;
        $canonical = AzukiCanonicalCardID($rawId);
        $index['exact'][strtolower($rawId)] = $canonical;
        $index['exact'][strtolower($canonical)] = $canonical;
        if ($category !== '') {
            $index['category'][$canonical] = strtolower($category);
        } elseif (function_exists('CardCategory')) {
            $index['category'][$canonical] = strtolower(strval(CardCategory($canonical)));
        }

        $shortId = trim($shortId);
        if ($shortId !== '') {
            $shortKey = strtoupper($shortId);
            if (!isset($index['short'][$shortKey])) {
                $index['short'][$shortKey] = $canonical;
            }
            if (preg_match('/^([A-Z0-9]+-\d{3})/i', $shortId, $m)) {
                $col = strtoupper($m[1]);
                if (!isset($index['collector'][$col])) {
                    $index['collector'][$col] = $canonical;
                }
            }
        }

        // Also index short collector prefix from full engine ID (e.g. S1-AZK01-119_... -> AZK01-119, IKZ-001_... -> IKZ-001)
        if (preg_match('/^(?:S\d+-)?([A-Z0-9]+-\d{3})([A-Z0-9]*)(?:_|$)/i', $rawId, $m)) {
            $colBase = strtoupper($m[1]);
            $colFull = strtoupper($m[1] . $m[2]);
            if (!isset($index['short'][$colFull])) {
                $index['short'][$colFull] = $canonical;
            }
            if (!isset($index['collector'][$colBase])) {
                $index['collector'][$colBase] = $canonical;
            }
        }
    };

    $cachePath = __DIR__ . '/../../AzukiSim/GeneratedCode/cardArrayCache.json';
    if (is_file($cachePath)) {
        $rawJson = @file_get_contents($cachePath);
        $decoded = is_string($rawJson) ? json_decode($rawJson, true) : null;
        if (is_array($decoded) && is_array($decoded['cardArray'] ?? null)) {
            foreach ($decoded['cardArray'] as $entry) {
                if (!is_array($entry)) continue;
                $register(
                    strval($entry['id'] ?? ''),
                    strval($entry['cardId'] ?? ''),
                    strval($entry['category'] ?? '')
                );
            }
        }
    }

    global $idData;
    if (is_array($idData)) {
        foreach (array_keys($idData) as $cardID) {
            $register(strval($cardID));
        }
    }

    foreach (AzukiCardCanonicalMap() as $alt => $canonical) {
        $register(strval($alt));
        $register(strval($canonical));
    }

    return $index;
}

function ZendoResolveCardID(string $rawCardId): string {
    $raw = trim($rawCardId);
    if ($raw === '') return '';

    // Strip Zendo variant suffix if present (e.g. "AZK01-119/alt" -> "AZK01-119")
    $slashPos = strpos($raw, '/');
    if ($slashPos !== false) {
        $raw = trim(substr($raw, 0, $slashPos));
    }
    if ($raw === '') return '';

    $index = ZendoBuildCardResolverIndex();
    $lower = strtolower($raw);
    if (isset($index['exact'][$lower])) {
        return $index['exact'][$lower];
    }

    $upper = strtoupper($raw);
    // Strip optional "S1-" prefix for short lookup
    $withoutSeries = preg_replace('/^S\d+-/i', '', $upper);
    if (isset($index['short'][$upper])) {
        return $index['short'][$upper];
    }
    if (isset($index['short'][$withoutSeries])) {
        return $index['short'][$withoutSeries];
    }

    // Match base collector number (e.g. "AZK01-119A" -> "AZK01-119")
    if (preg_match('/^(?:S\d+-)?([A-Z0-9]+-\d{3})/i', $upper, $m)) {
        $col = strtoupper($m[1]);
        if (isset($index['collector'][$col])) {
            return $index['collector'][$col];
        }
    }

    return '';
}

function ZendoNormalizeCardList($entries): array {
    $out = [];
    if (!is_array($entries)) return $out;
    foreach ($entries as $entry) {
        if (is_string($entry)) {
            $cid = trim($entry);
            if ($cid !== '') $out[] = ['cardId' => $cid, 'qty' => 1];
            continue;
        }
        if (!is_array($entry)) continue;
        $cid = trim(strval($entry['cardId'] ?? $entry['card_id'] ?? $entry['id'] ?? ''));
        $qty = intval($entry['qty'] ?? $entry['quantity'] ?? $entry['count'] ?? 1);
        if ($cid !== '' && $qty > 0) {
            $out[] = ['cardId' => $cid, 'qty' => min($qty, 10)];
        }
    }
    return $out;
}

function ZendoBuildSourceKey(string $zendoDeckId): string {
    $zendoDeckId = trim($zendoDeckId);
    if ($zendoDeckId === '') return '';
    if (strlen($zendoDeckId) <= 32) return $zendoDeckId;
    return substr(hash('sha256', $zendoDeckId), 0, 32);
}

function ZendoWriteAzukiDeckGamestate(int $deckId, string $leaderId, string $gateId, array $mainDeckIds): bool {
    $gamesRoot = __DIR__ . '/../../AzukiDeck/Games';
    $deckDir = $gamesRoot . '/' . $deckId;
    if (!is_dir($deckDir) && !@mkdir($deckDir, 0750, true) && !is_dir($deckDir)) {
        return false;
    }

    // Matches Schemas/AzukiDeck/GameSchema.txt zone serialization order and AzukiDeck/DeckService.php reader.
    $lines = [];
    $lines[] = '1'; // currentPlayer
    $lines[] = '1'; // updateNumber

    // Leader (p1, p2)
    $lines[] = '1';
    $lines[] = $leaderId;
    $lines[] = '0';

    // Gate (p1, p2)
    $lines[] = '1';
    $lines[] = $gateId;
    $lines[] = '0';

    // MainDeck (p1, p2)
    $lines[] = strval(count($mainDeckIds));
    foreach ($mainDeckIds as $cid) {
        $lines[] = $cid;
    }
    $lines[] = '0';

    // CardPane (p1, p2)
    $lines[] = '-';
    $lines[] = '-';

    // Leaders, Gates, Cards, Sideboard, Deck (each p1, p2)
    for ($z = 0; $z < 5; ++$z) {
        $lines[] = '0';
        $lines[] = '0';
    }

    // Stats (p1, p2), Sort (p1, p2)
    $lines[] = '-';
    $lines[] = '-';
    $lines[] = '-';
    $lines[] = '-';

    // CardNotes (p1, p2), Versions (p1, p2)
    $lines[] = '0';
    $lines[] = '0';
    $lines[] = '0';
    $lines[] = '0';

    // gRandomCounter
    $lines[] = '0';

    $content = implode("\r\n", $lines) . "\r\n";
    return @file_put_contents($deckDir . '/Gamestate.txt', $content) !== false;
}

function ZendoAllocateDeckId(mysqli $conn): int {
    $gamesRoot = __DIR__ . '/../../AzukiDeck/Games';
    if (!is_dir($gamesRoot)) {
        @mkdir($gamesRoot, 0750, true);
    }

    // Ensure GameIDCounter.txt is at least above MAX(assetIdentifier) in ownership for assetType = 1.
    $maxExisting = 100;
    $res = $conn->query('SELECT COALESCE(MAX(assetIdentifier), 100) AS maxId FROM ownership WHERE assetType = 1');
    if ($res) {
        $row = $res->fetch_assoc();
        if (is_array($row)) {
            $maxExisting = max($maxExisting, intval($row['maxId'] ?? 100));
        }
        $res->free();
    }

    $counterPath = $gamesRoot . '/GameIDCounter.txt';
    if (!is_file($counterPath)) {
        @file_put_contents($counterPath, strval($maxExisting + 1));
    }

    for ($attempt = 0; $attempt < 32; ++$attempt) {
        $candidate = intval(GetGameCounter($gamesRoot, null, true));
        if ($candidate <= $maxExisting) {
            continue;
        }
        $check = $conn->prepare('SELECT 1 FROM ownership WHERE assetType = 1 AND assetIdentifier = ? LIMIT 1');
        if (!$check) return $candidate;
        $check->bind_param('i', $candidate);
        $check->execute();
        $exists = $check->get_result()->fetch_row() !== null;
        $check->close();
        if (!$exists) return $candidate;
    }

    return $maxExisting + 1;
}

$zendoDeckId = trim(strval($input['zendoDeckId'] ?? ''));
$deckName = trim(strval($input['name'] ?? 'Zendo Deck'));
if ($deckName === '') $deckName = 'Zendo Deck';
if (strlen($deckName) > 128) $deckName = substr($deckName, 0, 128);

$rawLeader = is_array($input['leader'] ?? null)
    ? trim(strval($input['leader']['cardId'] ?? $input['leader']['id'] ?? ''))
    : trim(strval($input['leader'] ?? ''));
$rawGate = is_array($input['gate'] ?? null)
    ? trim(strval($input['gate']['cardId'] ?? $input['gate']['id'] ?? ''))
    : trim(strval($input['gate'] ?? ''));

$unmapped = [];
$recordUnmapped = function (string $rawId) use (&$unmapped) {
    $rawId = trim($rawId);
    if ($rawId !== '' && !in_array($rawId, $unmapped, true)) {
        $unmapped[] = $rawId;
    }
};

$canonicalLeader = $rawLeader !== '' ? ZendoResolveCardID($rawLeader) : '';
if ($rawLeader !== '' && $canonicalLeader === '') {
    $recordUnmapped($rawLeader);
}

$canonicalGate = $rawGate !== '' ? ZendoResolveCardID($rawGate) : '';
if ($rawGate !== '' && $canonicalGate === '') {
    $recordUnmapped($rawGate);
}
if ($canonicalGate === '' && $canonicalLeader !== '' && function_exists('AzukiInferGateForLeader')) {
    $canonicalGate = AzukiInferGateForLeader($canonicalLeader);
}

$index = ZendoBuildCardResolverIndex();
$mainDeckIds = [];
foreach (ZendoNormalizeCardList($input['main'] ?? []) as $item) {
    $resolved = ZendoResolveCardID($item['cardId']);
    if ($resolved === '') {
        $recordUnmapped($item['cardId']);
        continue;
    }
    $cat = $index['category'][$resolved] ?? '';
    if ($cat === 'ikz' || $cat === 'resource') {
        continue;
    }
    if ($cat === 'leader' && $canonicalLeader === '') {
        $canonicalLeader = $resolved;
        continue;
    }
    if ($cat === 'gate' && $canonicalGate === '') {
        $canonicalGate = $resolved;
        continue;
    }
    for ($i = 0; $i < $item['qty'] && count($mainDeckIds) < 120; ++$i) {
        $mainDeckIds[] = $resolved;
    }
}

if ($canonicalGate === '' && $canonicalLeader !== '' && function_exists('AzukiInferGateForLeader')) {
    $canonicalGate = AzukiInferGateForLeader($canonicalLeader);
}

// Validate IKZ list entries (do not add to MainDeck; AzukiSim provisions IKZ automatically).
foreach (ZendoNormalizeCardList($input['ikz'] ?? []) as $item) {
    $resolved = ZendoResolveCardID($item['cardId']);
    if ($resolved === '') {
        $recordUnmapped($item['cardId']);
    }
}

if ($canonicalLeader === '' || $canonicalGate === '' || empty($mainDeckIds)) {
    ZendoJsonResponse([
        'success' => false,
        'message' => 'Deck must resolve a valid leader, gate, and at least one main-deck card.',
        'leader' => $canonicalLeader,
        'gate' => $canonicalGate,
        'cardCount' => count($mainDeckIds),
        'unmappedCards' => $unmapped,
    ], 422);
}

$conn = GetLocalMySQLConnection();
if (!$conn) {
    ZendoJsonResponse(['success' => false, 'message' => 'Database connection failed.'], 500);
}

$sourceKey = ZendoBuildSourceKey($zendoDeckId);
$engineDeckId = 0;
$reused = false;

if ($sourceKey !== '') {
    $find = $conn->prepare(
        'SELECT assetIdentifier FROM ownership WHERE assetType = 1 AND assetOwner = ? AND assetSource = ? AND assetSourceID = ? AND assetStatus = 1 LIMIT 1'
    );
    if ($find) {
        $src = ZENDO_ASSET_SOURCE;
        $find->bind_param('iis', $userId, $src, $sourceKey);
        $find->execute();
        $row = $find->get_result()->fetch_assoc();
        $find->close();
        if (is_array($row) && intval($row['assetIdentifier'] ?? 0) > 0) {
            $engineDeckId = intval($row['assetIdentifier']);
            $reused = true;
        }
    }
}

if ($engineDeckId <= 0) {
    $engineDeckId = ZendoAllocateDeckId($conn);
    $srcVal = $sourceKey !== '' ? ZENDO_ASSET_SOURCE : null;
    $srcIdVal = $sourceKey !== '' ? $sourceKey : null;
    if (!SaveAssetOwnership(1, $engineDeckId, $userId, $srcVal, $srcIdVal, 'standard')) {
        $conn->close();
        ZendoJsonResponse(['success' => false, 'message' => 'Could not save deck ownership record.'], 500);
    }
    AssignFriendlyCode(1, $engineDeckId);
    $vis = 0;
    $vStmt = $conn->prepare('UPDATE ownership SET assetVisibility = ? WHERE assetType = 1 AND assetIdentifier = ? AND assetOwner = ?');
    if ($vStmt) {
        $vStmt->bind_param('iii', $vis, $engineDeckId, $userId);
        $vStmt->execute();
        $vStmt->close();
    }
}

SetAssetKeyIdentifier(1, $engineDeckId, 1, $canonicalLeader, $conn);
SetAssetKeyIdentifier(1, $engineDeckId, 2, $canonicalGate, $conn);
$conn->close();

UpdateAssetName(1, $engineDeckId, $deckName);
TouchOwnershipLastUpdated($engineDeckId, 1);

if (!ZendoWriteAzukiDeckGamestate($engineDeckId, $canonicalLeader, $canonicalGate, $mainDeckIds)) {
    ZendoJsonResponse([
        'success' => false,
        'message' => 'Failed to write deck gamestate file.',
    ], 500);
}

ZendoJsonResponse([
    'success' => true,
    'engineDeckId' => $engineDeckId,
    'deckLink' => 'azukideck:' . $engineDeckId,
    'reused' => $reused,
    'name' => $deckName,
    'leader' => $canonicalLeader,
    'gate' => $canonicalGate,
    'cardCount' => count($mainDeckIds),
    'unmappedCards' => $unmapped,
]);
