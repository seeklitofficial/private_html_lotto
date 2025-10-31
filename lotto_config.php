<?php
// Configuration for Lotto app (kept private)

// Absolute path to the private directory
define('LOTTO_PRIVATE_DIR', __DIR__);

// File where we cache the historical draws
define('LOTTO_HISTORY_FILE', LOTTO_PRIVATE_DIR . '/lotto_history.json');

// External API endpoint for Korean Lotto 6/45
// Example: https://www.dhlottery.co.kr/common.do?method=getLottoNumber&drwNo=1100
define('LOTTO_API_URL', 'https://www.dhlottery.co.kr/common.do?method=getLottoNumber&drwNo=');

// Cache freshness (seconds). If latest draw is already present, we avoid re-fetch unless forced.
define('LOTTO_CACHE_TTL', 3600);

?>
