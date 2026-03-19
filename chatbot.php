<?php
header("Content-Type: application/json");

// Read request
$rawInput = file_get_contents("php://input");
$data = json_decode($rawInput, true);

// Fallback: support form POST (e.g., AJAX form-encoded) or query param
if ((!$data || !isset($data['message'])) && isset($_POST['message'])) {
    $data = ['message' => $_POST['message']];
}
if ((!$data || !isset($data['message'])) && isset($_GET['message'])) {
    $data = ['message' => $_GET['message']];
}

function log_debug($label, $payload) {
    $logfile = __DIR__ . '/chatbot_debug.log';
    $entry = date('c') . " | " . $label . " | ";
    if (is_string($payload)) {
        $entry .= $payload;
    } else {
        $entry .= json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $entry .= PHP_EOL;
    @file_put_contents($logfile, $entry, FILE_APPEND);
}

log_debug('raw_input', $rawInput ?: '(empty)');

if (!$data || !isset($data['message'])) {
    log_debug('error', 'No message field found in request');
    echo json_encode(["reply" => "No message received"]);
    exit;
}

$userMessage = strtolower(trim($data['message']));

/* =====================================================
   STEP 1 — LOCAL CHATBOT DATA (YOUR COMPANY INFO)
   ===================================================== */

$knowledgeBase = [

    "about" => "The Chronicle Factory Private Limited is a creative agency providing branding, digital design, and print media solutions.",

    "services" => "We offer Branding, Graphic Design, Digital Marketing, Website Development, Print Media Design, and Creative Content services.",

    "contact" => "You can contact us through the Contact page or email info@chroniclefactory.com.",

    "location" => "The Chronicle Factory operates in India and serves clients globally.",

    "support" => "Our support team is available during business hours. Please leave your message.",

    "website" => "Visit our official website to explore services and portfolio."
];

/* ===== CHECK LOCAL DATA FIRST ===== */
foreach ($knowledgeBase as $keyword => $answer) {
    if (strpos($userMessage, $keyword) !== false) {
        echo json_encode(["reply" => $answer]);
        exit;
    }
}

/* =====================================================
   STEP 2 — GEMINI API FALLBACK
   ===================================================== */

/* ===== YOUR GEMINI API KEY ===== */
$apiKey = "AIzaSyCONs2EM514tT3aDTjO-NcJ9KfErk1DOHM";

// Use a supported model from ListModels output. Change if you want a different model.
$model = 'models/gemini-2.5-flash';
$url = "https://generativelanguage.googleapis.com/v1beta/{$model}:generateContent?key=" . $apiKey;

$postData = [
    "contents" => [
        [
            "parts" => [
                [
                    "text" => "You are an assistant for The Chronicle Factory website. Answer professionally.\nUser: " . $userMessage
                ]
            ]
        ]
    ]
];

$ch = curl_init($url);

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => [
        "Content-Type: application/json"
    ],
    CURLOPT_POSTFIELDS => json_encode($postData)
]);

// execute and collect response
$response = curl_exec($ch);

if (curl_errno($ch)) {
    $curlErr = curl_error($ch);
    log_debug('curl_error', $curlErr);
    echo json_encode(["reply" => "Server connection error: " . $curlErr]);
    curl_close($ch);
    exit;
}

curl_close($ch);

log_debug('api_response_raw', $response ?: '(empty)');

$result = json_decode($response, true);
if ($result === null) {
    log_debug('json_decode_failed', $response);
    echo json_encode(["reply" => "Invalid API response (not JSON). See server log for details."]);
    exit;
}

if (isset($result['error'])) {
    $msg = is_array($result['error']) && isset($result['error']['message']) ? $result['error']['message'] : json_encode($result['error']);
    log_debug('api_error', $msg);

    // If the error indicates the chosen model isn't available or supported,
    // call ListModels and return available models to help diagnose the issue.
    if (stripos($msg, 'not found') !== false || stripos($msg, 'not supported') !== false || stripos($msg, 'ListModels') !== false) {
        $listUrl = "https://generativelanguage.googleapis.com/v1/models?key=" . $apiKey;
        $ch2 = curl_init($listUrl);
        curl_setopt_array($ch2, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ["Content-Type: application/json"]
        ]);
        $listResp = curl_exec($ch2);
        if (curl_errno($ch2)) {
            $listErr = curl_error($ch2);
            log_debug('listmodels_curl_error', $listErr);
            curl_close($ch2);
            echo json_encode(["reply" => "Requested model unavailable. Failed to list models: " . $listErr]);
            exit;
        }
        curl_close($ch2);
        log_debug('list_models_raw', $listResp ?: '(empty)');

        $listArr = json_decode($listResp, true);
        $models = [];
        if (is_array($listArr) && isset($listArr['models']) && is_array($listArr['models'])) {
            foreach ($listArr['models'] as $m) {
                if (is_array($m) && isset($m['name'])) $models[] = $m['name'];
                elseif (is_string($m)) $models[] = $m;
            }
        }

        $replyMsg = "Requested model not available. ";
        if (!empty($models)) {
            $replyMsg .= "Available models: " . implode(', ', array_slice($models, 0, 10)) . ".";
        } else {
            $replyMsg .= "Could not retrieve model list. Check server log for details.";
        }

        echo json_encode(["reply" => $replyMsg]);
        exit;
    }

    echo json_encode(["reply" => "Gemini Error: " . $msg]);
    exit;
}

// Try to extract reply safely
$reply = null;
if (isset($result['candidates']) && is_array($result['candidates']) && isset($result['candidates'][0])) {
    $cand = $result['candidates'][0];
    if (isset($cand['content']) && isset($cand['content']['parts']) && isset($cand['content']['parts'][0]['text'])) {
        $reply = $cand['content']['parts'][0]['text'];
    } elseif (isset($cand['content']['parts'][0])) {
        $reply = is_string($cand['content']['parts'][0]) ? $cand['content']['parts'][0] : json_encode($cand['content']['parts'][0]);
    }
}

if (!$reply) {
    // last resort: return the whole candidate for debugging
    log_debug('reply_extraction_failed', $result);
    echo json_encode(["reply" => "AI response error. See server log for raw API output."]);
    exit;
}

echo json_encode(["reply" => $reply]);


?>