<?php
/**
 * APIs/Zendo/Stats.php
 *
 * Returns AzukiSim matchHistory and per-deck azukicarddeckstats for the
 * authenticated user (optionally filtered by ?deckID=<id>).
 */

require_once __DIR__ . '/_common.php';
require_once __DIR__ . '/../../AzukiSim/Custom/Stats.php';
require_once __DIR__ . '/../../AzukiDeck/DeckService.php';

ZendoHandlePreflight();

$input = ZendoReadRequestInput();
$user = ZendoHydrateSession($input);
if ($user === null || intval($user['id'] ?? 0) <= 0) {
    ZendoJsonResponse([
        'success' => false,
        'message' => 'Authentication required.',
    ], 401);
}

$userId = intval($user['id']);
$deckIdFilter = isset($input['deckID']) && $input['deckID'] !== '' ? intval($input['deckID']) : 0;
$limit = isset($input['limit']) ? max(1, min(200, intval($input['limit']))) : 100;

$conn = GetLocalMySQLConnection();
if (!$conn) {
    ZendoJsonResponse(['success' => false, 'message' => 'Database connection failed.'], 500);
}

AzukiStatsEnsureSchema($conn);
AzukiMatchHistoryEnsureSchema($conn);

// 1. Load match history (newest first)
$matchHistory = [];
if ($deckIdFilter > 0) {
    $mhStmt = $conn->prepare(
        "SELECT matchHistoryID, rootName, gameName, userID, userSeat, opponentUserID, opponentName,
                result, gameMode, deckID, deckName,
                keyCard1ID, keyCard2ID, keyCard3ID,
                opponentKeyCard1ID, opponentKeyCard2ID, opponentKeyCard3ID,
                wentFirst, turnCount, endReason, completedAt
         FROM matchhistory
         WHERE rootName = 'AzukiSim' AND userID = ? AND deckID = ?
         ORDER BY completedAt DESC, matchHistoryID DESC
         LIMIT ?"
    );
    if ($mhStmt) {
        $mhStmt->bind_param('iii', $userId, $deckIdFilter, $limit);
        $mhStmt->execute();
        $res = $mhStmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $matchHistory[] = [
                'matchHistoryID' => intval($row['matchHistoryID']),
                'gameName' => strval($row['gameName']),
                'userSeat' => intval($row['userSeat']),
                'opponentUserID' => $row['opponentUserID'] !== null ? intval($row['opponentUserID']) : null,
                'opponentName' => strval($row['opponentName']),
                'result' => strval($row['result']),
                'gameMode' => strval($row['gameMode']),
                'deckID' => $row['deckID'] !== null ? intval($row['deckID']) : null,
                'deckName' => strval($row['deckName']),
                'keyCard1ID' => strval($row['keyCard1ID']),
                'keyCard2ID' => strval($row['keyCard2ID']),
                'keyCard3ID' => strval($row['keyCard3ID']),
                'opponentKeyCard1ID' => strval($row['opponentKeyCard1ID']),
                'opponentKeyCard2ID' => strval($row['opponentKeyCard2ID']),
                'opponentKeyCard3ID' => strval($row['opponentKeyCard3ID']),
                'wentFirst' => intval($row['wentFirst']) === 1,
                'turnCount' => intval($row['turnCount']),
                'endReason' => strval($row['endReason']),
                'completedAt' => strval($row['completedAt']),
            ];
        }
        $mhStmt->close();
    }
} else {
    $mhStmt = $conn->prepare(
        "SELECT matchHistoryID, rootName, gameName, userID, userSeat, opponentUserID, opponentName,
                result, gameMode, deckID, deckName,
                keyCard1ID, keyCard2ID, keyCard3ID,
                opponentKeyCard1ID, opponentKeyCard2ID, opponentKeyCard3ID,
                wentFirst, turnCount, endReason, completedAt
         FROM matchhistory
         WHERE rootName = 'AzukiSim' AND userID = ?
         ORDER BY completedAt DESC, matchHistoryID DESC
         LIMIT ?"
    );
    if ($mhStmt) {
        $mhStmt->bind_param('ii', $userId, $limit);
        $mhStmt->execute();
        $res = $mhStmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $matchHistory[] = [
                'matchHistoryID' => intval($row['matchHistoryID']),
                'gameName' => strval($row['gameName']),
                'userSeat' => intval($row['userSeat']),
                'opponentUserID' => $row['opponentUserID'] !== null ? intval($row['opponentUserID']) : null,
                'opponentName' => strval($row['opponentName']),
                'result' => strval($row['result']),
                'gameMode' => strval($row['gameMode']),
                'deckID' => $row['deckID'] !== null ? intval($row['deckID']) : null,
                'deckName' => strval($row['deckName']),
                'keyCard1ID' => strval($row['keyCard1ID']),
                'keyCard2ID' => strval($row['keyCard2ID']),
                'keyCard3ID' => strval($row['keyCard3ID']),
                'opponentKeyCard1ID' => strval($row['opponentKeyCard1ID']),
                'opponentKeyCard2ID' => strval($row['opponentKeyCard2ID']),
                'opponentKeyCard3ID' => strval($row['opponentKeyCard3ID']),
                'wentFirst' => intval($row['wentFirst']) === 1,
                'turnCount' => intval($row['turnCount']),
                'endReason' => strval($row['endReason']),
                'completedAt' => strval($row['completedAt']),
            ];
        }
        $mhStmt->close();
    }
}

// 2. Load owned decks + azukicarddeckstats grouped by deckID and cardID
$ownedDecks = [];
if ($deckIdFilter > 0) {
    $dStmt = $conn->prepare(
        'SELECT assetIdentifier, assetName, assetSourceID, keyIndicator1, keyIndicator2
         FROM ownership
         WHERE assetType = 1 AND assetOwner = ? AND assetIdentifier = ? AND assetStatus = 1
         LIMIT 1'
    );
    if ($dStmt) {
        $dStmt->bind_param('ii', $userId, $deckIdFilter);
        $dStmt->execute();
        $res = $dStmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $ownedDecks[intval($row['assetIdentifier'])] = $row;
        }
        $dStmt->close();
    }
} else {
    $dStmt = $conn->prepare(
        'SELECT assetIdentifier, assetName, assetSourceID, keyIndicator1, keyIndicator2
         FROM ownership
         WHERE assetType = 1 AND assetOwner = ? AND assetStatus = 1
         ORDER BY assetIdentifier DESC'
    );
    if ($dStmt) {
        $dStmt->bind_param('i', $userId);
        $dStmt->execute();
        $res = $dStmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $ownedDecks[intval($row['assetIdentifier'])] = $row;
        }
        $dStmt->close();
    }
}

$deckStats = [];
foreach ($ownedDecks as $deckId => $deckMeta) {
    $cStmt = $conn->prepare(
        'SELECT cardID, gamesIncluded, gamesIncludedInWins, copiesIncluded, copiesIncludedInWins,
                timesPlayed, timesPlayedInWins, timesDrawn, timesDrawnInWins,
                timesAttacks, timesAttacksInWins, timesTargetedByAttacks, timesTargetedByAttacksInWins,
                t1TimesPlayed, t1TimesPlayedInWins, t2TimesPlayed, t2TimesPlayedInWins,
                t3TimesPlayed, t3TimesPlayedInWins, t4TimesPlayed, t4TimesPlayedInWins,
                t5TimesPlayed, t5TimesPlayedInWins, t6TimesPlayed, t6TimesPlayedInWins,
                t7TimesPlayed, t7TimesPlayedInWins, t8TimesPlayed, t8TimesPlayedInWins,
                t9TimesPlayed, t9TimesPlayedInWins, t10PlusTimesPlayed, t10PlusTimesPlayedInWins
         FROM azukicarddeckstats
         WHERE deckID = ?
         ORDER BY timesPlayed DESC, cardID ASC'
    );
    $cards = [];
    if ($cStmt) {
        $cStmt->bind_param('i', $deckId);
        $cStmt->execute();
        $res = $cStmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $gamesInc = intval($row['gamesIncluded']);
            $gamesIncWins = intval($row['gamesIncludedInWins']);
            $timesPlayed = intval($row['timesPlayed']);
            $timesPlayedWins = intval($row['timesPlayedInWins']);
            $timesDrawn = intval($row['timesDrawn']);
            $timesAttacks = intval($row['timesAttacks']);
            $timesTargeted = intval($row['timesTargetedByAttacks']);

            $playsByTurn = [];
            $playWinRateByTurn = [];
            for ($t = 1; $t <= 10; ++$t) {
                $prefix = $t === 10 ? 't10Plus' : 't' . $t;
                $label = $t === 10 ? '10+' : strval($t);
                $tp = intval($row[$prefix . 'TimesPlayed']);
                $tw = intval($row[$prefix . 'TimesPlayedInWins']);
                $playsByTurn[$label] = $tp;
                $playWinRateByTurn[$label] = $tp > 0 ? round($tw / $tp, 4) : null;
            }

            $cards[$row['cardID']] = [
                'cardID' => strval($row['cardID']),
                'gamesIncluded' => $gamesInc,
                'gamesIncludedInWins' => $gamesIncWins,
                'copiesIncluded' => intval($row['copiesIncluded']),
                'copiesIncludedInWins' => intval($row['copiesIncludedInWins']),
                'timesPlayed' => $timesPlayed,
                'timesPlayedInWins' => $timesPlayedWins,
                'timesDrawn' => $timesDrawn,
                'timesDrawnInWins' => intval($row['timesDrawnInWins']),
                'timesAttacks' => $timesAttacks,
                'timesAttacksInWins' => intval($row['timesAttacksInWins']),
                'timesTargetedByAttacks' => $timesTargeted,
                'timesTargetedByAttacksInWins' => intval($row['timesTargetedByAttacksInWins']),
                'playWinRate' => $timesPlayed > 0 ? round($timesPlayedWins / $timesPlayed, 4) : null,
                'inclusionWinRate' => $gamesInc > 0 ? round($gamesIncWins / $gamesInc, 4) : null,
                'playFrequency' => $timesDrawn > 0 ? round($timesPlayed / $timesDrawn, 4) : null,
                'attackFrequency' => $timesDrawn > 0 ? round($timesAttacks / $timesDrawn, 4) : null,
                'attackedFrequency' => $timesDrawn > 0 ? round($timesTargeted / $timesDrawn, 4) : null,
                'playsByTurn' => $playsByTurn,
                'playWinRateByTurn' => $playWinRateByTurn,
            ];
        }
        $cStmt->close();
    }

    $deckStats[] = [
        'deckID' => $deckId,
        'deckLink' => 'azukideck:' . $deckId,
        'name' => strval($deckMeta['assetName'] ?? ''),
        'zendoDeckId' => $deckMeta['assetSourceID'] !== null ? strval($deckMeta['assetSourceID']) : null,
        'leader' => strval($deckMeta['keyIndicator1'] ?? ''),
        'gate' => strval($deckMeta['keyIndicator2'] ?? ''),
        'cards' => $cards,
    ];
}

$conn->close();

ZendoJsonResponse([
    'success' => true,
    'user' => $user,
    'matchHistory' => $matchHistory,
    'deckStats' => $deckStats,
]);
