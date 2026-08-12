<?php
/**
 * GreenPulse: Energy and Carbon Monitoring System
 * Sustainability Dashboard
 * -------------------------------------------------------------
 * Stack: PHP 8.x (PDO), HTML5, Tailwind CSS (CDN), Chart.js (CDN), FontAwesome (CDN)
 * Target: XAMPP (Apache + MySQL + PHP 8.x) / Visual Studio
 *
 * DATABASE SCHEMA (3NF) THIS FILE IS WRITTEN AGAINST:
 *   USER               (user_id, role_id, company_id, full_name)
 *   COMPANY            (company_id, company_name)
 *   ENERGY_CONSUMPTION (consumption_id, company_id, electricity_kwh, reporting_period)
 *   EMISSION_FACTOR    (factor_id, factor_value, description, is_active)
 *   CARBON_EMISSION    (emission_id, consumption_id, carbon_emission_kg, scope)
 *
 * The page runs standalone with mock data if no DB connection is present,
 * so it renders fully in a browser before MySQL is configured.
 * -------------------------------------------------------------
 */

// -----------------------------------------------------------------
// 1. DATABASE CONNECTION (PDO) — edit credentials for your XAMPP setup
// -----------------------------------------------------------------
$DB_HOST = "127.0.0.1";
$DB_NAME = "greenpulse_db";
$DB_USER = "root";
$DB_PASS = "";
$pdo = null;
$dbConnected = false;

try {
    $pdo = new PDO(
        "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    $dbConnected = true;
} catch (PDOException $e) {
    // No live DB yet — fall back to mock data below so the dashboard
    // still renders completely out-of-the-box.
    $dbConnected = false;
}

// -----------------------------------------------------------------
// 1b. DEEPSEEK AI CONFIG — used by getAiInsights() for real AI-generated
//     sustainability recommendations (DeepSeek "chat completions" API,
//     OpenAI-compatible format).
//     Get a key at https://platform.deepseek.com/api_keys
// -----------------------------------------------------------------
define('DEEPSEEK_API_KEY', 'YOUR_DEEPSEEK_API_KEY_HERE'); // <-- put your real key here
define('DEEPSEEK_API_URL', 'https://api.deepseek.com/chat/completions');
define('DEEPSEEK_MODEL', 'deepseek-chat'); // 'deepseek-chat' (V3) or 'deepseek-reasoner' (R1)
define('DEEPSEEK_CACHE_FILE', sys_get_temp_dir() . '/greenpulse_ai_cache.json');
define('DEEPSEEK_CACHE_TTL', 900); // seconds (15 min) — avoids calling the API on every page refresh

// -----------------------------------------------------------------
// 2. DATA LAYER — tries PDO first, falls back to structured mock data
// -----------------------------------------------------------------

// ---- 2a. Active emission factor -----------------------------------
function getActiveEmissionFactor(?PDO $pdo, bool $dbConnected): array {
    if ($dbConnected) {
        try {
            $stmt = $pdo->prepare(
                "SELECT factor_id, factor_value, description
                 FROM EMISSION_FACTOR
                 WHERE is_active = 1
                 ORDER BY factor_id DESC
                 LIMIT 1"
            );
            $stmt->execute();
            $row = $stmt->fetch();
            if ($row) return $row;
        } catch (PDOException $e) { /* fall through to mock */ }
    }
    return [
        "factor_id"    => 1,
        "factor_value" => 0.4152, // kg CO2e per kWh (mock grid factor)
        "description"  => "National Grid Emission Factor (mock)",
    ];
}

// ---- 2b. KPI summary ------------------------------------------------
function getKpiSummary(?PDO $pdo, bool $dbConnected, float $emissionFactor): array {
    if ($dbConnected) {
        try {
            $stmt = $pdo->query(
                "SELECT
                    COALESCE(SUM(ec.electricity_kwh), 0) AS total_kwh,
                    COALESCE(SUM(ce.carbon_emission_kg), 0) AS total_co2
                 FROM ENERGY_CONSUMPTION ec
                 LEFT JOIN CARBON_EMISSION ce ON ce.consumption_id = ec.consumption_id
                 WHERE ec.reporting_period >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)"
            );
            $row = $stmt->fetch();
            if ($row) {
                $totalKwh = (float)$row['total_kwh'];
                $totalCo2 = (float)$row['total_co2'];
                $score = max(0, min(100, 100 - ($totalCo2 / max($totalKwh, 1)) * 50));
                return [
                    "total_kwh"          => $totalKwh,
                    "total_co2"          => $totalCo2,
                    "sustainability_score" => round($score, 1),
                    "kwh_change_pct"     => 3.4,
                    "co2_change_pct"     => -5.8,
                    "score_change_pct"   => 2.1,
                ];
            }
        } catch (PDOException $e) { /* fall through to mock */ }
    }
    // Mock fallback
    $totalKwh = 128450.0;
    $totalCo2 = round($totalKwh * $emissionFactor, 2);
    return [
        "total_kwh"            => $totalKwh,
        "total_co2"            => $totalCo2,
        "sustainability_score" => 78.4,
        "kwh_change_pct"       => 3.4,
        "co2_change_pct"       => -5.8,
        "score_change_pct"     => 2.1,
    ];
}

// ---- 2c. Monthly trend (energy vs emissions) ------------------------
function getMonthlyTrend(?PDO $pdo, bool $dbConnected): array {
    if ($dbConnected) {
        try {
            $stmt = $pdo->query(
                "SELECT DATE_FORMAT(ec.reporting_period, '%b %Y') AS month_label,
                        SUM(ec.electricity_kwh) AS kwh,
                        SUM(ce.carbon_emission_kg) AS co2
                 FROM ENERGY_CONSUMPTION ec
                 LEFT JOIN CARBON_EMISSION ce ON ce.consumption_id = ec.consumption_id
                 GROUP BY DATE_FORMAT(ec.reporting_period, '%Y-%m')
                 ORDER BY ec.reporting_period ASC
                 LIMIT 12"
            );
            $rows = $stmt->fetchAll();
            if ($rows) return $rows;
        } catch (PDOException $e) { /* fall through */ }
    }
    $months = ["Sep 2025","Oct 2025","Nov 2025","Dec 2025","Jan 2026","Feb 2026","Mar 2026","Apr 2026","May 2026","Jun 2026","Jul 2026","Aug 2026"];
    $kwhBase = [9200, 9800, 10400, 11200, 12100, 11700, 10900, 10500, 11800, 12300, 12900, 13400];
    $factor = 0.4152;
    $trend = [];
    foreach ($months as $i => $m) {
        $trend[] = [
            "month_label" => $m,
            "kwh"         => $kwhBase[$i],
            "co2"         => round($kwhBase[$i] * $factor, 1),
        ];
    }
    return $trend;
}

// ---- 2d. Emissions by scope/category --------------------------------
function getEmissionsByScope(?PDO $pdo, bool $dbConnected): array {
    if ($dbConnected) {
        try {
            $stmt = $pdo->query(
                "SELECT ce.scope AS label, SUM(ce.carbon_emission_kg) AS value
                 FROM CARBON_EMISSION ce
                 GROUP BY ce.scope"
            );
            $rows = $stmt->fetchAll();
            if ($rows) return $rows;
        } catch (PDOException $e) { /* fall through */ }
    }
    return [
        ["label" => "Scope 1 (Direct)",        "value" => 8200],
        ["label" => "Scope 2 (Electricity)",   "value" => 41500],
        ["label" => "Scope 3 (Value Chain)",   "value" => 14300],
    ];
}

// ---- 2e. Company benchmark -------------------------------------------
function getCompanyBenchmark(?PDO $pdo, bool $dbConnected): array {
    if ($dbConnected) {
        try {
            $stmt = $pdo->query(
                "SELECT c.company_name AS label, SUM(ce.carbon_emission_kg) AS value
                 FROM COMPANY c
                 JOIN ENERGY_CONSUMPTION ec ON ec.company_id = c.company_id
                 JOIN CARBON_EMISSION ce ON ce.consumption_id = ec.consumption_id
                 GROUP BY c.company_id
                 ORDER BY value DESC
                 LIMIT 5"
            );
            $rows = $stmt->fetchAll();
            if ($rows) return $rows;
        } catch (PDOException $e) { /* fall through */ }
    }
    return [
        ["label" => "Your Company",      "value" => 53420],
        ["label" => "Industry Average",  "value" => 61800],
        ["label" => "Top Performer",     "value" => 38900],
    ];
}

// ---- 2f. Recent reports -----------------------------------------------
function getRecentReports(?PDO $pdo, bool $dbConnected): array {
    // Reports table not in the core schema supplied — kept as structured mock,
    // ready to be backed by a REPORT table (report_id, title, generated_at, carbon_footprint_kg, file_path).
    return [
        ["title" => "Q3 2026 Sustainability Report",      "date" => "2026-07-31", "footprint" => "18,240 kg CO2e"],
        ["title" => "Q2 2026 Sustainability Report",      "date" => "2026-04-30", "footprint" => "19,650 kg CO2e"],
        ["title" => "Annual ESG Summary 2025",             "date" => "2026-01-15", "footprint" => "76,300 kg CO2e"],
        ["title" => "Q1 2026 Sustainability Report",      "date" => "2026-01-31", "footprint" => "20,110 kg CO2e"],
    ];
}

// ---- 2g. AI insights — powered by the DeepSeek API ---------------------
/**
 * Calls DeepSeek's chat-completions endpoint (OpenAI-compatible) with the
 * dashboard's live KPI/trend/scope data and asks it to return structured
 * JSON: a sustainability score, a short summary, and actionable tips.
 *
 * Falls back to a clearly-labeled static result if no API key is set,
 * the request fails, or the response can't be parsed — so the dashboard
 * never breaks even without a live DeepSeek key.
 */
function callDeepSeekInsights(array $context): array {
    $fallback = [
        "sustainability_score" => (float)($context['sustainability_score'] ?? 78.4),
        "summary"  => "Electricity consumption trended upward over the last quarter while carbon intensity per kWh improved slightly due to a lower emission factor.",
        "tips"     => [
            "Shift high-load operations to off-peak hours to reduce demand charges and grid carbon intensity.",
            "Investigate HVAC scheduling in the main facility — largest single contributor to Scope 2 emissions.",
            "Consider a 10% renewable energy offset to lift the sustainability score above 85.",
        ],
        "source"   => "fallback",
    ];

    if (!defined('DEEPSEEK_API_KEY') || DEEPSEEK_API_KEY === '' || DEEPSEEK_API_KEY === 'YOUR_DEEPSEEK_API_KEY_HERE') {
        return $fallback;
    }
    if (!function_exists('curl_init')) {
        return $fallback;
    }

    // ---- Cache check (avoid hammering the API on every page load) ----
    $cacheKey = md5(json_encode($context));
    if (is_readable(DEEPSEEK_CACHE_FILE)) {
        $cached = json_decode((string)file_get_contents(DEEPSEEK_CACHE_FILE), true);
        if (is_array($cached)
            && ($cached['key'] ?? '') === $cacheKey
            && (time() - (int)($cached['ts'] ?? 0)) < DEEPSEEK_CACHE_TTL
        ) {
            $result = $cached['data'];
            $result['source'] = 'deepseek-cached';
            return $result;
        }
    }

    $systemPrompt =
        "You are the AI insights engine for GreenPulse, a corporate energy and carbon " .
        "monitoring dashboard. Analyse the JSON metrics you are given and respond with " .
        "ONLY a raw JSON object (no markdown, no code fences) matching exactly this shape:\n" .
        '{"sustainability_score": number (0-100, one decimal place), ' .
        '"summary": string (2-3 sentences, plain business language, no jargon), ' .
        '"tips": array of 3 to 5 short actionable strings (each under 25 words)}' . "\n" .
        "Base the score and tips strictly on the metrics provided. Be specific and quantitative where possible.";

    $userPrompt = "Here are the current sustainability metrics:\n" . json_encode($context, JSON_PRETTY_PRINT);

    $payload = [
        "model"       => DEEPSEEK_MODEL,
        "messages"    => [
            ["role" => "system", "content" => $systemPrompt],
            ["role" => "user",   "content" => $userPrompt],
        ],
        "temperature" => 0.4,
        "max_tokens"  => 500,
        "response_format" => ["type" => "json_object"],
    ];

    $ch = curl_init(DEEPSEEK_API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            "Content-Type: application/json",
            "Authorization: Bearer " . DEEPSEEK_API_KEY,
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $response  = curl_exec($ch);
    $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false || $httpCode !== 200 || $curlError) {
        return $fallback;
    }

    $decoded = json_decode($response, true);
    $rawContent = $decoded['choices'][0]['message']['content'] ?? null;
    if (!$rawContent) {
        return $fallback;
    }

    // Strip stray markdown fences just in case the model adds them
    $rawContent = trim(preg_replace('/^```json|```$/m', '', $rawContent));
    $aiData = json_decode($rawContent, true);

    if (!is_array($aiData)
        || !isset($aiData['sustainability_score'], $aiData['summary'], $aiData['tips'])
        || !is_array($aiData['tips'])
    ) {
        return $fallback;
    }

    $result = [
        "sustainability_score" => (float)$aiData['sustainability_score'],
        "summary"              => (string)$aiData['summary'],
        "tips"                 => array_values(array_map('strval', $aiData['tips'])),
        "source"               => "deepseek",
    ];

    // ---- Save to cache ----
    @file_put_contents(DEEPSEEK_CACHE_FILE, json_encode([
        "key"  => $cacheKey,
        "ts"   => time(),
        "data" => $result,
    ]));

    return $result;
}

function getAiInsights(array $kpi, array $monthlyTrend, array $emissionsByScope): array {
    $context = [
        "total_electricity_kwh"     => $kpi['total_kwh'],
        "total_carbon_emissions_kg" => $kpi['total_co2'],
        "sustainability_score"      => $kpi['sustainability_score'],
        "kwh_change_pct_mom"        => $kpi['kwh_change_pct'],
        "co2_change_pct_mom"        => $kpi['co2_change_pct'],
        "monthly_trend"             => $monthlyTrend,
        "emissions_by_scope"        => $emissionsByScope,
    ];
    return callDeepSeekInsights($context);
}

// ---- 2h. Companies list for form dropdown -----------------------------
function getCompanies(?PDO $pdo, bool $dbConnected): array {
    if ($dbConnected) {
        try {
            $stmt = $pdo->query("SELECT company_id, company_name FROM COMPANY ORDER BY company_name ASC");
            $rows = $stmt->fetchAll();
            if ($rows) return $rows;
        } catch (PDOException $e) { /* fall through */ }
    }
    return [
        ["company_id" => 1, "company_name" => "Company A (Colombo HQ)"],
        ["company_id" => 2, "company_name" => "Company B (Kandy Branch)"],
        ["company_id" => 3, "company_name" => "Company C (Galle Branch)"],
    ];
}

// -----------------------------------------------------------------
// 3. HANDLE ENERGY ENTRY FORM SUBMISSION (POST)
// -----------------------------------------------------------------
$formMessage = null;
$formStatus  = null; // 'success' | 'error'

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_energy_entry') {
    $companyId    = filter_input(INPUT_POST, 'company_id', FILTER_VALIDATE_INT);
    $reportPeriod = trim($_POST['reporting_period'] ?? '');
    $kwh          = filter_input(INPUT_POST, 'electricity_kwh', FILTER_VALIDATE_FLOAT);

    if (!$companyId || !$reportPeriod || $kwh === false || $kwh === null || $kwh <= 0) {
        $formStatus  = 'error';
        $formMessage = "Please provide a valid company, reporting period, and a positive kWh value.";
    } else {
        $activeFactor = getActiveEmissionFactor($pdo, $dbConnected);
        $calculatedCo2 = round($kwh * (float)$activeFactor['factor_value'], 2);

        if ($dbConnected) {
            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare(
                    "INSERT INTO ENERGY_CONSUMPTION (company_id, electricity_kwh, reporting_period)
                     VALUES (:company_id, :kwh, :period)"
                );
                $stmt->execute([
                    ':company_id' => $companyId,
                    ':kwh'        => $kwh,
                    ':period'     => $reportPeriod . '-01',
                ]);
                $consumptionId = $pdo->lastInsertId();

                $stmt2 = $pdo->prepare(
                    "INSERT INTO CARBON_EMISSION (consumption_id, carbon_emission_kg, scope)
                     VALUES (:consumption_id, :co2, 'Scope 2 (Electricity)')"
                );
                $stmt2->execute([
                    ':consumption_id' => $consumptionId,
                    ':co2'            => $calculatedCo2,
                ]);

                $pdo->commit();
                $formStatus  = 'success';
                $formMessage = "Entry saved. Calculated emission: {$calculatedCo2} kg CO2e.";
            } catch (PDOException $e) {
                $pdo->rollBack();
                $formStatus  = 'error';
                $formMessage = "Database error while saving entry.";
            }
        } else {
            // No live DB — simulate success so UX can be demonstrated offline
            $formStatus  = 'success';
            $formMessage = "Simulated entry (no DB connected). Calculated emission: {$calculatedCo2} kg CO2e.";
        }
    }
}

// -----------------------------------------------------------------
// 4. ASSEMBLE PAGE DATA
// -----------------------------------------------------------------
$activeFactor   = getActiveEmissionFactor($pdo, $dbConnected);
$kpi            = getKpiSummary($pdo, $dbConnected, (float)$activeFactor['factor_value']);
$monthlyTrend   = getMonthlyTrend($pdo, $dbConnected);
$emissionsByScope = getEmissionsByScope($pdo, $dbConnected);
$companyBenchmark = getCompanyBenchmark($pdo, $dbConnected);
$recentReports  = getRecentReports($pdo, $dbConnected);

// "Regenerate" button on the AI Insights card appends ?refresh_ai=1 —
// bust the DeepSeek cache so a fresh call is made this load.
if (isset($_GET['refresh_ai']) && is_file(DEEPSEEK_CACHE_FILE)) {
    @unlink(DEEPSEEK_CACHE_FILE);
}
$aiInsights     = getAiInsights($kpi, $monthlyTrend, $emissionsByScope);
$companies      = getCompanies($pdo, $dbConnected);

$trendLabels = array_column($monthlyTrend, 'month_label');
$trendKwh    = array_column($monthlyTrend, 'kwh');
$trendCo2    = array_column($monthlyTrend, 'co2');
$scopeLabels = array_column($emissionsByScope, 'label');
$scopeValues = array_column($emissionsByScope, 'value');
$benchLabels = array_column($companyBenchmark, 'label');
$benchValues = array_column($companyBenchmark, 'value');

function fmtNum($n, $decimals = 0) {
    return number_format((float)$n, $decimals);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>GreenPulse | Sustainability Dashboard</title>

<!-- Tailwind CSS CDN -->
<script src="https://cdn.tailwindcss.com"></script>
<script>
  tailwind.config = {
    theme: {
      extend: {
        colors: {
          emerald: { DEFAULT: '#059669', 50:'#ecfdf5',100:'#d1fae5',600:'#059669',700:'#047857' },
          slatedark: '#0f172a',
          neutrallight: '#f8fafc'
        }
      }
    }
  }
</script>

<!-- FontAwesome CDN -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" />

<!-- Chart.js CDN -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>

<style>
  body { background:#f8fafc; }
  .sidebar-link.active { background:#059669; color:#fff; }
  .sidebar-link.active i { color:#fff; }
  .card-shadow { box-shadow: 0 1px 3px rgba(0,0,0,0.08), 0 1px 2px rgba(0,0,0,0.04); }
  ::-webkit-scrollbar { width:8px; height:8px; }
  ::-webkit-scrollbar-thumb { background:#cbd5e1; border-radius:4px; }
  #entryModal { backdrop-filter: blur(2px); }
</style>
</head>
<body class="text-slate-800">

<div class="flex min-h-screen">

  <!-- ===================== SIDEBAR ===================== -->
  <!-- Structure follows the "Company User Dashboard" wireframe: Dashboard, Company Profile,
       Data Collection (Energy / Emissions / Water / Waste / Transportation / Products /
       Suppliers / Employees), Analytics, Reports, Compare, AI Insights, Settings, Logout. -->
  <aside id="sidebar" class="fixed lg:static inset-y-0 left-0 z-40 -translate-x-full lg:translate-x-0 transition-transform duration-200 flex flex-col w-64 bg-slatedark text-slate-200 shrink-0 h-screen lg:h-auto overflow-y-auto">
    <div class="flex items-center gap-2 px-6 h-16 border-b border-slate-700/60 shrink-0">
      <i class="fa-solid fa-leaf text-emerald-500 text-2xl"></i>
      <span class="text-lg font-bold text-white">GreenPulse</span>
    </div>

    <nav class="flex-1 px-3 py-4 space-y-1 text-sm">

      <a href="#dashboard" class="sidebar-link active flex items-center gap-3 px-3 py-2.5 rounded-lg font-medium">
        <i class="fa-solid fa-gauge-high w-4"></i> Dashboard
      </a>

      <a href="#company-profile" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-slate-800">
        <i class="fa-solid fa-building w-4"></i> Company Profile
      </a>

      <!-- Data Collection (collapsible group) -->
      <div>
        <button type="button" onclick="toggleSidebarGroup(this)"
                class="w-full flex items-center justify-between gap-3 px-3 py-2.5 rounded-lg hover:bg-slate-800 text-left">
          <span class="flex items-center gap-3"><i class="fa-solid fa-database w-4"></i> Data Collection</span>
          <i class="fa-solid fa-chevron-down text-xs transition-transform"></i>
        </button>
        <div class="pl-8 pr-1 py-1 space-y-1">
          <a href="#energy" class="sidebar-sublink flex items-center gap-2 px-3 py-2 rounded-lg text-slate-300 hover:bg-slate-800 hover:text-white text-[13px]">
            <i class="fa-solid fa-bolt w-3.5 text-emerald-500"></i> Energy
          </a>
          <a href="#analytics" class="sidebar-sublink flex items-center gap-2 px-3 py-2 rounded-lg text-slate-300 hover:bg-slate-800 hover:text-white text-[13px]">
            <i class="fa-solid fa-smog w-3.5 text-emerald-500"></i> Emissions
          </a>
          <a href="#data-water" class="sidebar-sublink flex items-center gap-2 px-3 py-2 rounded-lg text-slate-300 hover:bg-slate-800 hover:text-white text-[13px]">
            <i class="fa-solid fa-droplet w-3.5 text-slate-500"></i> Water
          </a>
          <a href="#data-waste" class="sidebar-sublink flex items-center gap-2 px-3 py-2 rounded-lg text-slate-300 hover:bg-slate-800 hover:text-white text-[13px]">
            <i class="fa-solid fa-dumpster w-3.5 text-slate-500"></i> Waste
          </a>
          <a href="#data-transport" class="sidebar-sublink flex items-center gap-2 px-3 py-2 rounded-lg text-slate-300 hover:bg-slate-800 hover:text-white text-[13px]">
            <i class="fa-solid fa-truck w-3.5 text-slate-500"></i> Transportation
          </a>
          <a href="#data-products" class="sidebar-sublink flex items-center gap-2 px-3 py-2 rounded-lg text-slate-300 hover:bg-slate-800 hover:text-white text-[13px]">
            <i class="fa-solid fa-box w-3.5 text-slate-500"></i> Products
          </a>
          <a href="#data-suppliers" class="sidebar-sublink flex items-center gap-2 px-3 py-2 rounded-lg text-slate-300 hover:bg-slate-800 hover:text-white text-[13px]">
            <i class="fa-solid fa-handshake w-3.5 text-slate-500"></i> Suppliers
          </a>
          <a href="#data-employees" class="sidebar-sublink flex items-center gap-2 px-3 py-2 rounded-lg text-slate-300 hover:bg-slate-800 hover:text-white text-[13px]">
            <i class="fa-solid fa-users w-3.5 text-slate-500"></i> Employees
          </a>
        </div>
      </div>

      <a href="#analytics" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-slate-800">
        <i class="fa-solid fa-chart-line w-4"></i> Analytics
      </a>
      <a href="#reports" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-slate-800">
        <i class="fa-solid fa-file-lines w-4"></i> Reports
      </a>
      <a href="#comparison" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-slate-800">
        <i class="fa-solid fa-scale-balanced w-4"></i> Compare
      </a>
      <a href="#ai-insights" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-slate-800">
        <i class="fa-solid fa-wand-magic-sparkles w-4"></i> AI Insights
      </a>
      <a href="#settings" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-slate-800">
        <i class="fa-solid fa-gear w-4"></i> Settings
      </a>

      <div class="pt-3 mt-3 border-t border-slate-700/60">
        <a href="#" class="sidebar-link flex items-center gap-3 px-3 py-2.5 rounded-lg hover:bg-slate-800 text-slate-400 hover:text-red-400">
          <i class="fa-solid fa-right-from-bracket w-4"></i> Logout
        </a>
      </div>
    </nav>

    <div class="px-4 py-4 border-t border-slate-700/60 text-xs text-slate-400 shrink-0">
      DB status:
      <span class="<?= $dbConnected ? 'text-emerald-400' : 'text-amber-400' ?> font-semibold">
        <?= $dbConnected ? 'Connected' : 'Mock data mode' ?>
      </span>
    </div>
  </aside>

  <!-- Mobile sidebar backdrop -->
  <div id="sidebarBackdrop" onclick="closeSidebar()" class="hidden fixed inset-0 bg-black/40 z-30 lg:hidden"></div>

  <!-- ===================== MAIN ===================== -->
  <div class="flex-1 flex flex-col min-w-0">

    <!-- Top Navbar -->
    <header class="h-16 bg-white border-b border-slate-200 flex items-center justify-between px-4 lg:px-8 sticky top-0 z-20">
      <div class="flex items-center gap-3">
        <button onclick="openSidebar()" class="lg:hidden text-slate-500 hover:text-emerald-600 -ml-1">
          <i class="fa-solid fa-bars text-lg"></i>
        </button>
        <div class="flex items-center gap-2 lg:hidden">
          <i class="fa-solid fa-leaf text-emerald-600 text-xl"></i>
          <span class="font-bold text-slatedark">GreenPulse</span>
        </div>
        <h1 class="hidden lg:block text-lg font-semibold text-slatedark">Sustainability Dashboard</h1>
      </div>
      <div class="flex items-center gap-4 lg:gap-6">
        <button class="relative text-slate-500 hover:text-emerald-600">
          <i class="fa-regular fa-bell text-lg"></i>
          <span class="absolute -top-1 -right-1 bg-emerald-600 text-white text-[10px] w-4 h-4 rounded-full flex items-center justify-center">3</span>
        </button>
        <div class="flex items-center gap-2 pl-4 border-l border-slate-200">
          <div class="w-9 h-9 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center font-semibold">CA</div>
          <div class="hidden sm:block leading-tight">
            <p class="text-sm font-medium text-slatedark">Company Admin</p>
            <p class="text-xs text-slate-400">Administrator</p>
          </div>
        </div>
        <button class="text-slate-400 hover:text-red-500" title="Logout">
          <i class="fa-solid fa-right-from-bracket text-lg"></i>
        </button>
      </div>
    </header>

    <!-- Context bar: Company / Reporting Year / Facility filters (matches wireframe's dashboard filter row) -->
    <div class="bg-white border-b border-slate-200 px-4 lg:px-8 py-3 flex flex-wrap items-center gap-3 sticky top-16 z-10">
      <div class="flex items-center gap-2">
        <i class="fa-solid fa-building text-slate-400 text-sm"></i>
        <select class="text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-emerald-500 focus:outline-none">
          <?php foreach ($companies as $c): ?>
            <option><?= htmlspecialchars($c['company_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="flex items-center gap-2">
        <i class="fa-regular fa-calendar text-slate-400 text-sm"></i>
        <select class="text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-emerald-500 focus:outline-none">
          <option>FY 2025-26</option>
          <option>FY 2024-25</option>
          <option>FY 2023-24</option>
        </select>
      </div>
      <div class="flex items-center gap-2">
        <i class="fa-solid fa-industry text-slate-400 text-sm"></i>
        <select class="text-sm border border-slate-200 rounded-lg px-2.5 py-1.5 focus:ring-2 focus:ring-emerald-500 focus:outline-none">
          <option>All Facilities</option>
          <option>Plant / Colombo #1</option>
          <option>Plant / Colombo #2</option>
        </select>
      </div>
      <button class="ml-auto text-sm font-medium border border-slate-200 rounded-lg px-3 py-1.5 text-slate-600 hover:border-emerald-500 hover:text-emerald-600 flex items-center gap-2">
        <i class="fa-solid fa-arrow-up-from-bracket"></i> Export
      </button>
    </div>

    <main class="flex-1 p-4 lg:p-8 space-y-8">

      <?php if ($formMessage): ?>
      <div class="rounded-lg px-4 py-3 text-sm font-medium <?= $formStatus === 'success' ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-red-50 text-red-700 border border-red-200' ?>">
        <i class="fa-solid <?= $formStatus === 'success' ? 'fa-circle-check' : 'fa-circle-exclamation' ?> mr-2"></i>
        <?= htmlspecialchars($formMessage) ?>
      </div>
      <?php endif; ?>

      <!-- ============ COMPANY PROFILE ============ -->
      <section id="company-profile" class="bg-white rounded-xl p-5 card-shadow border border-slate-100 flex flex-wrap items-center gap-6">
        <div class="w-14 h-14 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center text-xl shrink-0">
          <i class="fa-solid fa-building"></i>
        </div>
        <div class="min-w-[180px]">
          <p class="text-xs text-slate-400 uppercase tracking-wide">Company</p>
          <p class="font-semibold text-slatedark"><?= htmlspecialchars($companies[0]['company_name'] ?? 'ABC Manufacturing Ltd.') ?></p>
        </div>
        <div class="min-w-[140px]">
          <p class="text-xs text-slate-400 uppercase tracking-wide">Industry</p>
          <p class="font-semibold text-slatedark">Manufacturing</p>
        </div>
        <div class="min-w-[140px]">
          <p class="text-xs text-slate-400 uppercase tracking-wide">Reporting Period</p>
          <p class="font-semibold text-slatedark">FY 2025-26</p>
        </div>
        <div class="min-w-[140px]">
          <p class="text-xs text-slate-400 uppercase tracking-wide">Report Completeness</p>
          <p class="font-semibold text-slatedark">76%</p>
        </div>
        <button class="ml-auto text-sm font-medium text-emerald-600 hover:text-emerald-700 flex items-center gap-2">
          Edit Profile <i class="fa-solid fa-pen-to-square"></i>
        </button>
      </section>

      <!-- ============ KPI CARDS ============ -->
      <section id="dashboard" class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-5">

        <div class="bg-white rounded-xl p-5 card-shadow border border-slate-100">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold text-slate-400 uppercase tracking-wide">Total Electricity</span>
            <div class="w-9 h-9 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center">
              <i class="fa-solid fa-bolt"></i>
            </div>
          </div>
          <p class="text-2xl font-bold text-slatedark mt-3"><?= fmtNum($kpi['total_kwh']) ?> <span class="text-sm font-medium text-slate-400">kWh</span></p>
          <p class="text-xs mt-2 <?= $kpi['kwh_change_pct'] >= 0 ? 'text-amber-600' : 'text-emerald-600' ?>">
            <i class="fa-solid <?= $kpi['kwh_change_pct'] >= 0 ? 'fa-arrow-up' : 'fa-arrow-down' ?>"></i>
            <?= abs($kpi['kwh_change_pct']) ?>% vs last month
          </p>
        </div>

        <div class="bg-white rounded-xl p-5 card-shadow border border-slate-100">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold text-slate-400 uppercase tracking-wide">Total Carbon Emissions</span>
            <div class="w-9 h-9 rounded-lg bg-slate-100 text-slatedark flex items-center justify-center">
              <i class="fa-solid fa-smog"></i>
            </div>
          </div>
          <p class="text-2xl font-bold text-slatedark mt-3"><?= fmtNum($kpi['total_co2']) ?> <span class="text-sm font-medium text-slate-400">kg CO2e</span></p>
          <p class="text-xs mt-2 <?= $kpi['co2_change_pct'] <= 0 ? 'text-emerald-600' : 'text-amber-600' ?>">
            <i class="fa-solid <?= $kpi['co2_change_pct'] <= 0 ? 'fa-arrow-down' : 'fa-arrow-up' ?>"></i>
            <?= abs($kpi['co2_change_pct']) ?>% vs last month
          </p>
        </div>

        <div class="bg-white rounded-xl p-5 card-shadow border border-slate-100">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold text-slate-400 uppercase tracking-wide">Sustainability Score</span>
            <div class="w-9 h-9 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center">
              <i class="fa-solid fa-leaf"></i>
            </div>
          </div>
          <p class="text-2xl font-bold text-slatedark mt-3"><?= fmtNum($kpi['sustainability_score'],1) ?> <span class="text-sm font-medium text-slate-400">/ 100</span></p>
          <p class="text-xs mt-2 text-emerald-600">
            <i class="fa-solid fa-arrow-up"></i> <?= $kpi['score_change_pct'] ?>% vs last month
          </p>
        </div>

        <div class="bg-white rounded-xl p-5 card-shadow border border-slate-100">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold text-slate-400 uppercase tracking-wide">Active Emission Factor</span>
            <div class="w-9 h-9 rounded-lg bg-slate-100 text-slatedark flex items-center justify-center">
              <i class="fa-solid fa-plug-circle-bolt"></i>
            </div>
          </div>
          <p class="text-2xl font-bold text-slatedark mt-3"><?= htmlspecialchars((string)$activeFactor['factor_value']) ?> <span class="text-sm font-medium text-slate-400">kg/kWh</span></p>
          <p class="text-xs mt-2 text-slate-400 truncate"><?= htmlspecialchars($activeFactor['description']) ?></p>
        </div>

      </section>

      <!-- ============ CHARTS ============ -->
      <section id="analytics" class="grid grid-cols-1 xl:grid-cols-3 gap-5">

        <div class="xl:col-span-2 bg-white rounded-xl p-5 card-shadow border border-slate-100">
          <div class="flex items-center justify-between mb-4">
            <h2 class="font-semibold text-slatedark">Monthly Energy vs Carbon Emission Trend</h2>
            <span class="text-xs text-slate-400">Last 12 months</span>
          </div>
          <canvas id="trendChart" height="260"></canvas>
        </div>

        <div class="bg-white rounded-xl p-5 card-shadow border border-slate-100">
          <div class="flex items-center justify-between mb-4">
            <h2 class="font-semibold text-slatedark">Emissions by Scope</h2>
          </div>
          <canvas id="scopeChart" height="260"></canvas>
        </div>

      </section>

      <section id="comparison" class="grid grid-cols-1 xl:grid-cols-3 gap-5">

        <div class="xl:col-span-2 bg-white rounded-xl p-5 card-shadow border border-slate-100">
          <div class="flex items-center justify-between mb-4">
            <h2 class="font-semibold text-slatedark">Company Performance Benchmark</h2>
            <span class="text-xs text-slate-400">kg CO2e (12 mo.)</span>
          </div>
          <canvas id="benchmarkChart" height="240"></canvas>
        </div>

        <!-- Multi-company comparison widget -->
        <div class="bg-white rounded-xl p-5 card-shadow border border-slate-100">
          <h2 class="font-semibold text-slatedark mb-4">Multi-Company Comparison</h2>
          <div class="space-y-4">
            <?php foreach (array_slice($companyBenchmark, 0, 3) as $i => $c):
              $colors = ['bg-emerald-600','bg-slate-500','bg-amber-500'];
              $max = max($benchValues) ?: 1;
              $pct = round(((float)$c['value'] / $max) * 100);
            ?>
            <div>
              <div class="flex justify-between text-sm mb-1">
                <span class="font-medium text-slatedark"><?= htmlspecialchars($c['label']) ?></span>
                <span class="text-slate-400"><?= fmtNum($c['value']) ?> kg</span>
              </div>
              <div class="w-full bg-slate-100 rounded-full h-2.5">
                <div class="<?= $colors[$i % 3] ?> h-2.5 rounded-full" style="width: <?= $pct ?>%"></div>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        </div>

      </section>

      <!-- ============ ENERGY ENTRY QUICK FORM ============ -->
      <section id="energy" class="bg-white rounded-xl p-5 card-shadow border border-slate-100">
        <div class="flex items-center justify-between mb-4">
          <h2 class="font-semibold text-slatedark">Quick Energy Entry</h2>
          <button onclick="document.getElementById('entryModal').classList.remove('hidden')"
                  class="bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium px-4 py-2 rounded-lg flex items-center gap-2">
            <i class="fa-solid fa-plus"></i> New Entry
          </button>
        </div>

        <form method="POST" class="grid grid-cols-1 sm:grid-cols-4 gap-4 items-end" id="inlineEntryForm">
          <input type="hidden" name="action" value="add_energy_entry">
          <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">Target Company</label>
            <select name="company_id" required class="w-full border border-slate-200 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-emerald-500 focus:outline-none">
              <?php foreach ($companies as $c): ?>
                <option value="<?= (int)$c['company_id'] ?>"><?= htmlspecialchars($c['company_name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">Reporting Period</label>
            <input type="month" name="reporting_period" required
                   class="w-full border border-slate-200 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-emerald-500 focus:outline-none">
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">Electricity (kWh)</label>
            <input type="number" step="0.01" min="0" name="electricity_kwh" id="kwhInput" required
                   oninput="updateCo2Preview()"
                   class="w-full border border-slate-200 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-emerald-500 focus:outline-none">
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-500 mb-1">Calculated CO2e (kg)</label>
            <input type="text" id="co2Preview" disabled placeholder="0.00"
                   class="w-full border border-slate-200 bg-slate-50 rounded-lg px-3 py-2 text-sm text-slate-500">
          </div>
          <div class="sm:col-span-4 flex justify-end">
            <button type="submit" class="bg-slatedark hover:bg-slate-800 text-white text-sm font-medium px-5 py-2 rounded-lg">
              Save Entry
            </button>
          </div>
        </form>
      </section>

      <!-- ============ OTHER DATA COLLECTION CATEGORIES ============ -->
      <!-- GreenPulse's core scope for this milestone is Energy + Carbon (Scope 1/2/3);
           these categories are staged here to match the platform's full data-collection
           roadmap shown in the wireframes and will connect to their own tables next. -->
      <section class="bg-white rounded-xl p-5 card-shadow border border-slate-100">
        <h2 class="font-semibold text-slatedark mb-1">Other Data Collection Categories</h2>
        <p class="text-xs text-slate-400 mb-4">Planned for upcoming milestones — currently read-only placeholders.</p>
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4">
          <div id="data-water" class="border border-dashed border-slate-200 rounded-lg p-4 text-center">
            <i class="fa-solid fa-droplet text-slate-400 text-lg mb-2"></i>
            <p class="text-xs font-medium text-slate-500">Water</p>
          </div>
          <div id="data-waste" class="border border-dashed border-slate-200 rounded-lg p-4 text-center">
            <i class="fa-solid fa-dumpster text-slate-400 text-lg mb-2"></i>
            <p class="text-xs font-medium text-slate-500">Waste</p>
          </div>
          <div id="data-transport" class="border border-dashed border-slate-200 rounded-lg p-4 text-center">
            <i class="fa-solid fa-truck text-slate-400 text-lg mb-2"></i>
            <p class="text-xs font-medium text-slate-500">Transportation</p>
          </div>
          <div id="data-products" class="border border-dashed border-slate-200 rounded-lg p-4 text-center">
            <i class="fa-solid fa-box text-slate-400 text-lg mb-2"></i>
            <p class="text-xs font-medium text-slate-500">Products</p>
          </div>
          <div id="data-suppliers" class="border border-dashed border-slate-200 rounded-lg p-4 text-center">
            <i class="fa-solid fa-handshake text-slate-400 text-lg mb-2"></i>
            <p class="text-xs font-medium text-slate-500">Suppliers</p>
          </div>
          <div id="data-employees" class="border border-dashed border-slate-200 rounded-lg p-4 text-center">
            <i class="fa-solid fa-users text-slate-400 text-lg mb-2"></i>
            <p class="text-xs font-medium text-slate-500">Employees</p>
          </div>
        </div>
      </section>

      <!-- ============ REPORTS + AI INSIGHTS ============ -->
      <section id="reports" class="grid grid-cols-1 xl:grid-cols-3 gap-5">

        <div class="xl:col-span-2 bg-white rounded-xl p-5 card-shadow border border-slate-100 overflow-x-auto">
          <h2 class="font-semibold text-slatedark mb-4">Recent Sustainability Reports</h2>
          <table class="w-full text-sm">
            <thead>
              <tr class="text-left text-xs text-slate-400 uppercase border-b border-slate-100">
                <th class="pb-2 pr-4">Title</th>
                <th class="pb-2 pr-4">Generated</th>
                <th class="pb-2 pr-4">Carbon Footprint</th>
                <th class="pb-2">Action</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($recentReports as $r): ?>
              <tr class="border-b border-slate-50 last:border-0">
                <td class="py-3 pr-4 font-medium text-slatedark"><?= htmlspecialchars($r['title']) ?></td>
                <td class="py-3 pr-4 text-slate-500"><?= htmlspecialchars($r['date']) ?></td>
                <td class="py-3 pr-4 text-slate-500"><?= htmlspecialchars($r['footprint']) ?></td>
                <td class="py-3">
                  <button class="text-emerald-600 hover:text-emerald-700 font-medium text-xs">
                    <i class="fa-solid fa-download mr-1"></i> Download
                  </button>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div id="ai-insights" class="bg-slatedark text-white rounded-xl p-5 card-shadow">
          <div class="flex items-center justify-between mb-3">
            <div class="flex items-center gap-2">
              <i class="fa-solid fa-wand-magic-sparkles text-emerald-400"></i>
              <h2 class="font-semibold">AI-Generated Insights</h2>
            </div>
            <a href="?refresh_ai=1#ai-insights" title="Regenerate with DeepSeek" class="text-slate-400 hover:text-emerald-400 text-sm">
              <i class="fa-solid fa-rotate-right"></i>
            </a>
          </div>

          <?php
            $sourceLabel = match ($aiInsights['source'] ?? 'fallback') {
                'deepseek'        => ['Live · DeepSeek AI', 'text-emerald-400'],
                'deepseek-cached' => ['Cached · DeepSeek AI', 'text-emerald-400'],
                default           => ['Simulated (no DeepSeek key set)', 'text-amber-400'],
            };
          ?>
          <span class="inline-block text-[10px] font-semibold uppercase tracking-wide <?= $sourceLabel[1] ?> mb-3">
            <i class="fa-solid fa-circle text-[6px] align-middle mr-1"></i><?= $sourceLabel[0] ?>
          </span>

          <p class="text-sm text-slate-300 leading-relaxed mb-4"><?= htmlspecialchars($aiInsights['summary']) ?></p>
          <div class="mb-4">
            <span class="text-xs text-slate-400 uppercase">Sustainability Score</span>
            <div class="w-full bg-slate-700 rounded-full h-2 mt-1">
              <div class="bg-emerald-500 h-2 rounded-full" style="width: <?= $aiInsights['sustainability_score'] ?>%"></div>
            </div>
          </div>
          <ul class="space-y-2 text-sm text-slate-200">
            <?php foreach ($aiInsights['tips'] as $tip): ?>
            <li class="flex gap-2">
              <i class="fa-solid fa-circle-check text-emerald-400 mt-0.5"></i>
              <span><?= htmlspecialchars($tip) ?></span>
            </li>
            <?php endforeach; ?>
          </ul>
          <p class="text-[10px] text-slate-500 mt-4 italic">
            Powered by the DeepSeek chat-completions API, analysing your live energy &amp; emissions metrics. Falls back to a static example if no API key is configured.
          </p>
        </div>

      </section>

      <!-- ============ SETTINGS ============ -->
      <section id="settings" class="bg-white rounded-xl p-5 card-shadow border border-slate-100">
        <h2 class="font-semibold text-slatedark mb-4">Settings</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
          <div class="border border-slate-100 rounded-lg p-4">
            <p class="font-medium text-slatedark mb-1"><i class="fa-solid fa-plug-circle-bolt text-emerald-600 mr-2"></i>Active Emission Factor</p>
            <p class="text-slate-500"><?= htmlspecialchars((string)$activeFactor['factor_value']) ?> kg CO2e / kWh — <?= htmlspecialchars($activeFactor['description']) ?></p>
          </div>
          <div class="border border-slate-100 rounded-lg p-4">
            <p class="font-medium text-slatedark mb-1"><i class="fa-solid fa-users text-emerald-600 mr-2"></i>Users &amp; Roles</p>
            <p class="text-slate-500">Manage company admins, data-entry users, and viewers.</p>
          </div>
          <div class="border border-slate-100 rounded-lg p-4">
            <p class="font-medium text-slatedark mb-1"><i class="fa-solid fa-database text-emerald-600 mr-2"></i>Database Connection</p>
            <p class="text-slate-500">Status:
              <span class="<?= $dbConnected ? 'text-emerald-600' : 'text-amber-600' ?> font-semibold">
                <?= $dbConnected ? 'Connected' : 'Mock data mode' ?>
              </span>
            </p>
          </div>
          <div class="border border-slate-100 rounded-lg p-4">
            <p class="font-medium text-slatedark mb-1"><i class="fa-solid fa-bell text-emerald-600 mr-2"></i>Notifications</p>
            <p class="text-slate-500">Report generation alerts, data validation warnings.</p>
          </div>
        </div>
      </section>

    </main>
  </div>
</div>

<!-- ===================== ENERGY ENTRY MODAL ===================== -->
<div id="entryModal" class="hidden fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
  <div class="bg-white rounded-xl w-full max-w-md p-6 relative">
    <button onclick="document.getElementById('entryModal').classList.add('hidden')"
            class="absolute top-4 right-4 text-slate-400 hover:text-slate-600">
      <i class="fa-solid fa-xmark text-lg"></i>
    </button>
    <h3 class="font-semibold text-slatedark text-lg mb-4">Add Energy Entry</h3>
    <form method="POST" class="space-y-4">
      <input type="hidden" name="action" value="add_energy_entry">
      <div>
        <label class="block text-xs font-medium text-slate-500 mb-1">Target Company</label>
        <select name="company_id" required class="w-full border border-slate-200 rounded-lg px-3 py-2 text-sm">
          <?php foreach ($companies as $c): ?>
            <option value="<?= (int)$c['company_id'] ?>"><?= htmlspecialchars($c['company_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-500 mb-1">Reporting Period</label>
        <input type="month" name="reporting_period" required class="w-full border border-slate-200 rounded-lg px-3 py-2 text-sm">
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-500 mb-1">Electricity Consumption (kWh)</label>
        <input type="number" step="0.01" min="0" name="electricity_kwh" required class="w-full border border-slate-200 rounded-lg px-3 py-2 text-sm">
      </div>
      <button type="submit" class="w-full bg-emerald-600 hover:bg-emerald-700 text-white font-medium py-2.5 rounded-lg">
        Save Entry
      </button>
    </form>
  </div>
</div>

<script>
  const ACTIVE_FACTOR = <?= json_encode((float)$activeFactor['factor_value']) ?>;

  // ---------------- Mobile sidebar open/close ----------------
  function openSidebar() {
    document.getElementById('sidebar').classList.remove('-translate-x-full');
    document.getElementById('sidebarBackdrop').classList.remove('hidden');
  }
  function closeSidebar() {
    document.getElementById('sidebar').classList.add('-translate-x-full');
    document.getElementById('sidebarBackdrop').classList.add('hidden');
  }
  // Close the mobile sidebar automatically after tapping a nav link
  document.querySelectorAll('#sidebar a[href^="#"]').forEach(function (link) {
    link.addEventListener('click', function () {
      if (window.innerWidth < 1024) closeSidebar();
    });
  });

  // ---------------- Data Collection group collapse ----------------
  function toggleSidebarGroup(btn) {
    const group = btn.nextElementSibling;
    const chevron = btn.querySelector('.fa-chevron-down');
    group.classList.toggle('hidden');
    chevron.classList.toggle('rotate-180');
  }

  // ---------------- Highlight active sidebar link on scroll ----------------
  const sections = Array.from(document.querySelectorAll('main [id]')).filter(function (el) {
    return ['SECTION', 'DIV'].includes(el.tagName) && el.offsetParent !== null;
  });
  const navLinks = Array.from(document.querySelectorAll('.sidebar-link, .sidebar-sublink'));
  function setActiveLink() {
    let current = sections[0] ? sections[0].id : null;
    sections.forEach(function (sec) {
      if (window.scrollY >= sec.offsetTop - 120) current = sec.id;
    });
    navLinks.forEach(function (link) {
      const isActive = link.getAttribute('href') === '#' + current;
      link.classList.toggle('active', isActive && link.classList.contains('sidebar-link'));
    });
  }
  window.addEventListener('scroll', setActiveLink);
  window.addEventListener('load', setActiveLink);

  function updateCo2Preview() {
    const kwh = parseFloat(document.getElementById('kwhInput').value) || 0;
    document.getElementById('co2Preview').value = (kwh * ACTIVE_FACTOR).toFixed(2);
  }

  // ---------------- Chart.js: Monthly Trend (Line) ----------------
  new Chart(document.getElementById('trendChart'), {
    type: 'line',
    data: {
      labels: <?= json_encode($trendLabels) ?>,
      datasets: [
        {
          label: 'Electricity (kWh)',
          data: <?= json_encode($trendKwh) ?>,
          borderColor: '#059669',
          backgroundColor: 'rgba(5,150,105,0.1)',
          tension: 0.35,
          yAxisID: 'y',
          fill: true,
          pointRadius: 3
        },
        {
          label: 'Carbon Emission (kg CO2e)',
          data: <?= json_encode($trendCo2) ?>,
          borderColor: '#0f172a',
          backgroundColor: 'rgba(15,23,42,0.08)',
          tension: 0.35,
          yAxisID: 'y1',
          fill: true,
          pointRadius: 3
        }
      ]
    },
    options: {
      responsive: true,
      interaction: { mode: 'index', intersect: false },
      plugins: { legend: { position: 'bottom' } },
      scales: {
        y:  { type: 'linear', position: 'left', title: { display: true, text: 'kWh' } },
        y1: { type: 'linear', position: 'right', grid: { drawOnChartArea: false }, title: { display: true, text: 'kg CO2e' } }
      }
    }
  });

  // ---------------- Chart.js: Emissions by Scope (Doughnut) ----------------
  new Chart(document.getElementById('scopeChart'), {
    type: 'doughnut',
    data: {
      labels: <?= json_encode($scopeLabels) ?>,
      datasets: [{
        data: <?= json_encode($scopeValues) ?>,
        backgroundColor: ['#059669', '#0f172a', '#94a3b8'],
        borderWidth: 0
      }]
    },
    options: {
      responsive: true,
      plugins: { legend: { position: 'bottom' } },
      cutout: '65%'
    }
  });

  // ---------------- Chart.js: Company Benchmark (Bar) ----------------
  new Chart(document.getElementById('benchmarkChart'), {
    type: 'bar',
    data: {
      labels: <?= json_encode($benchLabels) ?>,
      datasets: [{
        label: 'kg CO2e (12 mo.)',
        data: <?= json_encode($benchValues) ?>,
        backgroundColor: '#059669',
        borderRadius: 6,
        maxBarThickness: 46
      }]
    },
    options: {
      responsive: true,
      plugins: { legend: { display: false } },
      scales: { y: { beginAtZero: true } }
    }
  });
</script>

</body>
</html>
