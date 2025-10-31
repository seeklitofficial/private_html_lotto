<?php
require_once __DIR__ . '/lotto_config.php';

function lotto_safe_read_json($path) {
	if (!file_exists($path)) {
		return null;
	}
	$raw = @file_get_contents($path);
	if ($raw === false) {
		return null;
	}
	$data = json_decode($raw, true);
	return is_array($data) ? $data : null;
}

function lotto_safe_write_json($path, $data) {
	$tmp = $path . '.tmp';
	$encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	if ($encoded === false) {
		return false;
	}
	if (@file_put_contents($tmp, $encoded) === false) {
		return false;
	}
	return @rename($tmp, $path);
}

function lotto_fetch_draw($drawNo) {
	$url = LOTTO_API_URL . urlencode($drawNo);
	$ctx = stream_context_create([
		'http' => [
			'timeout' => 5,
			'ignore_errors' => true,
		],
		'https' => [
			'timeout' => 5,
			'ignore_errors' => true,
		],
	]);
	$raw = @file_get_contents($url, false, $ctx);
	if ($raw === false) {
		return null;
	}
	$payload = json_decode($raw, true);
	if (!is_array($payload) || ($payload['returnValue'] ?? '') !== 'success') {
		return null;
	}
	return $payload;
}

function lotto_normalize_draw($payload) {
	return [
		'drwNo' => (int)$payload['drwNo'],
		'drwNoDate' => (string)$payload['drwNoDate'],
		'numbers' => [
			(int)$payload['drwtNo1'],
			(int)$payload['drwtNo2'],
			(int)$payload['drwtNo3'],
			(int)$payload['drwtNo4'],
			(int)$payload['drwtNo5'],
			(int)$payload['drwtNo6'],
		],
		'bonus' => (int)$payload['bnusNo'],
		'firstWinners' => isset($payload['firstPrzwnerCo']) ? (int)$payload['firstPrzwnerCo'] : 0,
		'firstAmount' => isset($payload['firstWinamnt']) ? (int)$payload['firstWinamnt'] : 0,
		'totalSales' => isset($payload['totSellamnt']) ? (int)$payload['totSellamnt'] : 0,
	];
}

function lotto_enrich_draw_if_needed(&$history, $drwNo) {
	$key = (string)$drwNo;
	$draw = $history['draws'][$key] ?? null;
	if (!is_array($draw)) { return false; }
	$need = (int)($draw['firstAmount'] ?? 0) <= 0 || (int)($draw['firstWinners'] ?? 0) < 0 || (int)($draw['totalSales'] ?? 0) <= 0;
	if (!$need) { return false; }
	$payload = lotto_fetch_draw($drwNo);
	if ($payload === null) { return false; }
	$norm = lotto_normalize_draw($payload);
	$history['draws'][$key] = array_merge($draw, $norm);
	lotto_safe_write_json(LOTTO_HISTORY_FILE, $history);
	return true;
}

function lotto_update_history($force = false, $maxFetchPerRun = 1200) {
	$history = lotto_safe_read_json(LOTTO_HISTORY_FILE);
	if (!is_array($history)) {
		$history = [
			'updatedAt' => 0,
			'latestDrawNo' => 0,
			'draws' => [], // key: drwNo -> draw
		];
	}

	$now = time();
	if (!$force && ($now - (int)$history['updatedAt']) < LOTTO_CACHE_TTL && (int)$history['latestDrawNo'] > 0) {
		return $history;
	}

	$fetched = 0;

	$latest = (int)($history['latestDrawNo'] ?? 0);
	if ($latest <= 0) {
		$probe = 1800;
		for ($i = $probe; $i >= 1 && $fetched < $maxFetchPerRun; $i--) {
			$payload = lotto_fetch_draw($i);
			if ($payload !== null) {
				$norm = lotto_normalize_draw($payload);
				$history['draws'][(string)$norm['drwNo']] = $norm;
				$latest = $norm['drwNo'];
				$fetched++;
				break;
			}
		}
	}

	if ($latest > 0) {
		while ($fetched < $maxFetchPerRun) {
			$next = $latest + 1;
			$payload = lotto_fetch_draw($next);
			if ($payload === null) {
				break;
			}
			$norm = lotto_normalize_draw($payload);
			$history['draws'][(string)$norm['drwNo']] = $norm;
			$latest = $norm['drwNo'];
			$fetched++;
		}
	}

	if ($fetched < $maxFetchPerRun) {
		$knownKeys = array_map('intval', array_keys($history['draws']));
		sort($knownKeys);
		$minKnown = $knownKeys ? $knownKeys[0] : PHP_INT_MAX;
		$cursor = $minKnown - 1;
		while ($cursor >= 1 && $fetched < $maxFetchPerRun) {
			if (isset($history['draws'][(string)$cursor])) { $cursor--; continue; }
			$payload = lotto_fetch_draw($cursor);
			if ($payload !== null) {
				$norm = lotto_normalize_draw($payload);
				$history['draws'][(string)$norm['drwNo']] = $norm;
				$fetched++;
			}
			$cursor--;
		}
	}

	if ($latest > 0) { $history['latestDrawNo'] = $latest; }
	$history['updatedAt'] = $now;
	lotto_safe_write_json(LOTTO_HISTORY_FILE, $history);
	return $history;
}

function lotto_get_latest($history) {
	$latest = (int)($history['latestDrawNo'] ?? 0);
	if ($latest <= 0) {
		return [
			'drwNo' => '-',
			'drwNoDate' => '-',
			'numbers' => ['-','-','-','-','-','-'],
			'bonus' => '-',
		];
	}
	lotto_enrich_draw_if_needed($history, $latest);
	$draw = $history['draws'][(string)$latest] ?? null;
	if (!is_array($draw)) {
		return [
			'drwNo' => '-',
			'drwNoDate' => '-',
			'numbers' => ['-','-','-','-','-','-'],
			'bonus' => '-',
		];
	}
	return $draw;
}

function lotto_generate_numbers($include, $exclude) {
	$include = array_values(array_unique(array_map('intval', array_filter($include, function ($n) {
		return $n >= 1 && $n <= 45;
	}))));
	$excludeSet = [];
	foreach ($exclude as $n) {
		$n = (int)$n;
		if ($n >= 1 && $n <= 45) { $excludeSet[$n] = true; }
	}
	foreach ($include as $n) { if (isset($excludeSet[$n])) { return null; } }
	if (count($include) > 6) { return null; }
	$pool = [];
	for ($i = 1; $i <= 45; $i++) { if (!isset($excludeSet[$i])) { $pool[] = $i; } }
	$pool = array_values(array_diff($pool, $include));
	if (count($include) + count($pool) < 6) { return null; }
	shuffle($pool);
	$result = $include;
	while (count($result) < 6) { $result[] = array_pop($pool); }
	sort($result);
	return $result;
}

function lotto_get_history_page($history, $page, $pageSize, $queryDrawNo) {
	$all = array_values($history['draws'] ?? []);
	usort($all, function($a, $b) { return $b['drwNo'] <=> $a['drwNo']; });
	if ($queryDrawNo !== null) {
		$target = (int)$queryDrawNo;
		$all = array_values(array_filter($all, function($d) use ($target) { return (int)$d['drwNo'] === $target; }));
	}
	$total = count($all);
	$page = max(1, (int)$page);
	$pageSize = max(1, min(100, (int)$pageSize));
	$offset = ($page - 1) * $pageSize;
	$items = array_slice($all, $offset, $pageSize);
	// Enrich visible items only (avoid heavy calls)
	$updated = false;
	foreach ($items as &$it) {
		$before = $it;
		$tmpHistory = $history; // pass by copy to check need using function
		if ((int)($it['firstAmount'] ?? 0) <= 0 || (int)($it['firstWinners'] ?? 0) <= 0) {
			if (lotto_enrich_draw_if_needed($history, (int)$it['drwNo'])) {
				$it = $history['draws'][(string)$it['drwNo']];
				$updated = true;
			}
		}
	}
	if ($updated) {
		lotto_safe_write_json(LOTTO_HISTORY_FILE, $history);
	}
	return [
		'total' => $total,
		'page' => $page,
		'pageSize' => $pageSize,
		'items' => $items,
		'latestDrawNo' => (int)($history['latestDrawNo'] ?? 0),
	];
}

function lotto_build_analytics($history) {
	$freq = array_fill(1, 45, 0);
	$totalDraws = 0;
	$byDrawNo = $history['draws'] ?? [];
	if (!is_array($byDrawNo)) { $byDrawNo = []; }
	uksort($byDrawNo, function($a, $b) { return (int)$a <=> (int)$b; });
	$lastSeen = array_fill(1, 45, null);
	$gaps = array_fill(1, 45, []);
	$pairs = [];
	foreach ($byDrawNo as $k => $draw) {
		$nums = $draw['numbers'] ?? [];
		if (!is_array($nums) || count($nums) !== 6) { continue; }
		$totalDraws++;
		foreach ($nums as $n) { if ($n >= 1 && $n <= 45) { $freq[$n]++; } }
		$len = count($nums);
		for ($i = 0; $i < $len; $i++) {
			for ($j = $i + 1; $j < $len; $j++) {
				$a = min($nums[$i], $nums[$j]);
				$b = max($nums[$i], $nums[$j]);
				$key = $a . '-' . $b;
				$pairs[$key] = ($pairs[$key] ?? 0) + 1;
			}
		}
		$curNo = (int)$draw['drwNo'];
		for ($n = 1; $n <= 45; $n++) {
			$hit = in_array($n, $nums, true);
			if ($hit) {
				if ($lastSeen[$n] !== null) {
					$gaps[$n][] = $curNo - $lastSeen[$n];
				}
				$lastSeen[$n] = $curNo;
			}
		}
	}
	$distribution = [];
	for ($n = 1; $n <= 45; $n++) {
		$cnt = $freq[$n];
		$distribution[] = [
			'number' => $n,
			'count' => $cnt,
			'probability' => $totalDraws > 0 ? $cnt / $totalDraws : 0,
			'avgGap' => (count($gaps[$n]) > 0) ? array_sum($gaps[$n]) / count($gaps[$n]) : null,
			'lastGap' => ($lastSeen[$n] !== null && $totalDraws > 0) ? ((int)max(array_keys($byDrawNo)) - $lastSeen[$n]) : null,
		];
	}
	usort($distribution, function($a, $b) { return $b['count'] <=> $a['count']; });
	arsort($pairs);
	$topPairs = [];
	$i = 0;
	foreach ($pairs as $pair => $cnt) {
		$topPairs[] = ['pair' => $pair, 'count' => $cnt];
		$i++;
		if ($i >= 50) break;
	}
	return [
		'totalDraws' => $totalDraws,
		'distribution' => $distribution,
		'topPairs' => $topPairs,
	];
}

?>
