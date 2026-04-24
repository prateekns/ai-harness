<?php

const BASE_BRANCH_REF = 'origin/main';
const DEFAULT_OPENAI_MODEL = 'gpt-5.2-codex';
const OPENAI_API_BASE = 'https://api.openai.com/v1';
const GITLAB_API_BASE = 'http://192.168.1.113/api/v4/projects/';
const MAX_DIFF_BYTES = 400_000;
const MAX_AGENTS_BYTES = 50_000;
const MAX_HTTP_RESPONSE_BYTES = 1_000_000;
const MAX_LOG_BYTES = 20_000;
const CURL_TIMEOUT_SECONDS = 360;
const CURL_CONNECT_TIMEOUT_SECONDS = 15;
const DUMP_DIFF_INDEX= 1;


/**
 * MUST embed system instruction inside this script.
 */
const OPENAI_SYSTEM_INSTRUCTION = <<<'PROMPT'
You are a strict code reviewer for CI/CD.

Review ONLY provided git diff.
Follow AGENTS.md rules if provided.

LINE NUMBERING RULES (CRITICAL):
- The git diff shows changes with format: @@ -oldLine,oldCount +newLine,newCount @@
- Lines starting with '+' are NEW lines added in this PR
- You MUST report the ABSOLUTE line number in the NEW file (the number after '+' in the hunk header)
- For example, if you see "@@ -45,10 +50,5 @@" and the '+' line is the 3rd line in that hunk, report line 52 (50 + 2)
- ONLY report issues on lines that start with '+' in the diff
- If multiple hunks exist, each has its own starting line number - calculate accordingly
PROMPT;

// $currentSha = "b01f1d2f99d9bda4e4b79d938d9ea12c09a673f8";
// // $lastSha = "b9e1cb998328d1dc49b110f13bf4391374820708";
// $lastSha = '';

// $diff = getGitDiff($currentSha, $lastSha);
// echo "Bytes: " . strlen($diff)."\n";
// $diffChunk = parseGitDiffByFile($diff);
// echo '<pre/>';print_r($diffChunk);
// exit;

// echo $diff;exit;

function parseGitDiffByFile(string $diff): array {
    $files = [];
    $currentFile = null;
    $buffer = [];

    $lines = explode("\n", $diff);

    foreach ($lines as $line) {
        if (preg_match('/^diff --git a\/(.+?) b\/(.+)/', $line, $matches)) {
            if ($currentFile) {
                $files[] = [
                    'file' => $currentFile,
                    'diff' => implode("\n", $buffer)
                ];
            }
            $currentFile = $matches[2];
            $buffer = [];
        }
        $buffer[] = $line;
    }

    if ($currentFile) {
        $files[] = [
            'file' => $currentFile,
            'diff' => implode("\n", $buffer)
        ];
    }

    return $files;
}





main();

function main(): void
{

    $dryRun = false;

    $projectId = getenv('PROJECT_ID');
    $gitlabToken = (string) getenv('GITLAB_TOKEN');
    $openAiApiKey = getenv('OPENAI_API_KEY');
    $model = getenv('OPENAI_MODEL');
    $repo = getenv('GITLAB_REPOSITORY');
    $prNumber = (int) getenv('PR_NUMBER');
    $currentSha = getenv('PR_HEAD_SHA') ?: getenv('PR_COMMIT_SHA');
    $dbhost = getenv('DB_HOST');
    $dbuser = getenv('DB_USER');
    $dbname = getenv('DB_NAME');
    $dbpassword = getenv('DB_PASSWORD');


    $openAiModel = $model !== false && trim($model) !== '' ? trim($model) : DEFAULT_OPENAI_MODEL;
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $openAiModel)) {
        failPipeline(
            $dryRun,
            $gitlabToken,
            $repo,
            $prNumber,
            'Invalid OPENAI_MODEL value. Allowed: letters, numbers, ".", "_", "-".',
            $openAiModel
        );
    }

    if (!preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repo)) {
        if (!$dryRun) {
            failPipeline($dryRun, $gitlabToken, $repo, $prNumber, 'Invalid GITHUB_REPOSITORY format. Expected owner/repo.', null);
        }
    }

    ensureBaseBranchFetched();

    $mrComments = getMRComments($projectId, $prNumber, $gitlabToken);
    $lastReviewedSha = getLastReviewedSha($mrComments);

    $lastSha = $lastReviewedSha['last_sha'];
    // echo $lastSha."\n";
    // $lastSha = "e68492818bc05f298e11af5ecc71e0e6af968f2c";
    $diff = getGitDiff($currentSha, $lastSha);
    [$diffForPrompt, $diffTruncated] = truncateBytes($diff, MAX_DIFF_BYTES);
    $diffIndex = buildDiffIndex($diff);

    echo "Bytes: " . strlen($diff)."\n";
    exit;

    // echo $diffForPrompt ."\n\n";
    // echo '<pre/>';print_r($diffIndex);exit;

    // When DUMP_DIFF_INDEX=1 is set, print the position table and exit.
    // Use this to verify inline comment positions before posting to GitHub.
    // if (isTruthyEnv('DUMP_DIFF_INDEX')) {
        // dumpDiffIndex($diffIndex);
        // exit(0);
    // }

    $mrCommentsInline = fetchInlineMrComments($gitlabToken, $projectId, $prNumber);
    $rejectPrompt = buildRejectPrompt($mrCommentsInline);
    $systemPrompt = buildSystemPrompt();
    $userPrompt = buildUserPrompt($diffForPrompt, $diffTruncated, $rejectPrompt);
    $openAiRawResponse = [];

    if(!$dryRun){
        echo "Open AI Called! \n";
        $openAiRawResponse = callOpenAi($openAiApiKey, $openAiModel, $systemPrompt, $userPrompt);

        $reviewJsonText = extractOpenAiText($openAiRawResponse);

        try {
            $review = decodeReviewJsonFromModelText($reviewJsonText);

           
           
        } catch (Throwable $e) {
            failPipeline(
                $dryRun,
                $gitlabToken,
                $repo,
                $prNumber,
                "OpenAI returned non-JSON or invalid JSON. Error: {$e->getMessage()}",
                $openAiModel
            );
            return;
        }
    } else{

        echo "Its a dry run\n\n";

        $review = array(
            "summary" => array(
                "critical" => 0,
                "high" => 0,
                "medium" => 2,
                "low" => 1
            ),
            "issues" => array(
                array(
                    "severity" => "medium",
                    "file" => "SubscriptionService.php",
                    "line" => 147,
                    "message" => "SubscriptionService::previewInvoice() returns an array when \$this->order exists, but returns nothing when it doesn't. This violates the documented return type and can cause unexpected null values downstream.",
                    "suggestion" => "Return a consistent array structure when no order exists, or explicitly return an empty array."
                )
            ),
            "human_readable" => ""
        );
    }

    $validationErrors = validateReviewPayload($review);
    $review = enrichIssuesWithScope($review, $diffIndex);
    $validationErrors = array_merge($validationErrors, validateIssuesAgainstDiff($review, $diffIndex));

    if ($validationErrors !== []) {
        $msg = "OpenAI JSON failed validation:\n- " . implode("\n- ", $validationErrors);
        failPipeline($dryRun, $gitlabToken, $repo, $prNumber, $msg, $openAiModel);
    }

    $summary = $review['summary'];
    $humanReadable = (string) $review['human_readable'];

    $critical = (int) $summary['critical'];
    $high = (int) $summary['high'];
    $medium = (int) $summary['medium'];
    $low = (int) $summary['low'];

    $commentBody = buildCommentBody($openAiModel, $humanReadable, $critical, $high, $medium, $low);
    // $dryRun = false;
    if ($dryRun) {
        fwrite(STDOUT, $commentBody . "\n");
    } else {
        // postPrComment($gitlabToken, $repo, $prNumber, $commentBody);
        // $commitSha = getPrHeadSha($gitlabToken, $repo, $prNumber);
        $mergeRequest = getMergeRequest($gitlabToken, $projectId, $prNumber);

        if(!empty($mergeRequest)){
            foreach ($review['issues'] as $issue) {
                $file = $issue['file'];
                $line = (int)$issue['line'];

                // Convert line number to position for GitHub API
                $position = $diffIndex[$file]['lines'][$line] ?? null;
                
                // echo $position;exit;
                if ($position === null) {
                    fwrite(STDERR, "Warning: Could not find position for {$file}:{$line}\n");
                    continue;
                }

                $body = buildInlineCommentBody($issue, $openAiModel);
                $commentPosition[$line] = $body;

                postInlineCommentGitlab(
                    $gitlabToken,
                    $projectId,
                    $prNumber,
                    $file,
                    $line,
                    $body,
                    $mergeRequest['diff_refs']['base_sha'],
                    $mergeRequest['diff_refs']['start_sha'],
                    $mergeRequest['diff_refs']['head_sha']

                );

            }

            // echo '<pre/>';print_r($commentPosition) ."\n\n";
            
            upsertStateComment($projectId, $prNumber, $gitlabToken, $currentSha, $lastReviewedSha);
        }
    }

    $pdo = getDbConnection($dbhost, $dbuser, $dbname, $dbpassword);
    storeAiReviewRun($pdo, $openAiRawResponse, $projectId, $prNumber, $model, $systemPrompt, $userPrompt);
    exit(0);
}


/**
 * @return arary
 * Get Last reviewed commit SHA
 */
function getLastReviewedSha($comments): array
{
    $lastReviewedSha = [
        'note_id' => '',
        'last_sha' => '',
    ];
    foreach ($comments as $comment) {
       
        if (preg_match('/AI_LAST_REVIEWED_SHA:(\w+)/', $comment['body'], $matches)) {
            $lastReviewedSha['note_id'] = $comment['id'];
            $lastReviewedSha['last_sha'] = $matches[1];
        }
    }
    return $lastReviewedSha;
}



/**
 * @return array{exit_code:int, output:string}
 */
function runCommand(string $command): array
{
    $outputLines = [];
    $exitCode = 0;
    exec($command . ' 2>&1', $outputLines, $exitCode);

    return [
        'exit_code' => $exitCode,
        'output' => implode("\n", $outputLines),
    ];
}


function getMRComments($projectId, $mrIid, $gitlabToken) {
    $url = GITLAB_API_BASE . urlencode($projectId) . "/merge_requests/{$mrIid}/notes?per_page=100&page=1";

    $resp = httpRequest('GET', $url, [
        "PRIVATE-TOKEN: $gitlabToken",
        "Content-Type: application/json"
    ], null);

    if ($resp['status'] < 200 || $resp['status'] >= 300) {
        fwrite(STDERR, "Unable to get merge request comments.\n");
    }
    $notes = json_decode($resp['body'], true);

    $comments = array_filter($notes, function ($note) {
        return isset($note['system']) && $note['system'] === false;
    });

    return array_values($comments);
}


function upsertStateComment($projectId, $mrIid, $gitlabToken, $currentSha, $lastReviewedSha) {

    $body = "<!-- AI_LAST_REVIEWED_SHA:$currentSha -->"; 
    $payload = http_build_query([
        'body' => $body
    ]);

    if(isset($lastReviewedSha['note_id']) && isset($lastReviewedSha['last_sha']) && !empty($lastReviewedSha['last_sha'])) {

        $noteId = $lastReviewedSha['note_id'];
        $url = GITLAB_API_BASE . urlencode($projectId) ."/merge_requests/{$mrIid}/notes/{$noteId}";

        $resp = httpRequest('PUT', $url, [
            "PRIVATE-TOKEN: $gitlabToken",
            "Content-Type: application/x-www-form-urlencoded"
        ], $payload);

        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            fwrite(STDERR, "Unable to update AI_LAST_REVIEWED_SHA.\n");
        }

        return; //stop after update
    } 

    // Create new note if not found
    $url = GITLAB_API_BASE . urlencode($projectId) ."/merge_requests/{$mrIid}/notes";

    $payload = http_build_query([
        'body' => $body
    ]);

    $resp = httpRequest('POST', $url, [
        "PRIVATE-TOKEN: $gitlabToken",
        "Content-Type: application/x-www-form-urlencoded"
    ], $payload);


    if ($resp['status'] < 200 || $resp['status'] >= 300) {
        fwrite(STDERR, "Unable to comment AI_LAST_REVIEWED_SHA.\n");
    }
}


/**
 * @return array{status:int, body:string, headers:array<string,string>}
 */
function httpRequest(string $method, string $url, array $headers, ?string $body): array
{
    if (!extension_loaded('curl')) {
        $message = "PHP extension 'curl' is required.\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(1);
    }

    $ch = curl_init();
    if ($ch === false) {
        $message = "Failed to initialize curl.\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(1);
    }

    $responseHeaders = [];
    $headerFn = static function ($curl, string $headerLine) use (&$responseHeaders): int {
        $len = strlen($headerLine);
        $parts = explode(':', $headerLine, 2);
        if (count($parts) === 2) {
            $name = strtolower(trim($parts[0]));
            $value = trim($parts[1]);
            if ($name !== '') {
                $responseHeaders[$name] = $value;
            }
        }
        return $len;
    };

    $opts = [
        CURLOPT_URL => $url,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADERFUNCTION => $headerFn,
        CURLOPT_TIMEOUT => CURL_TIMEOUT_SECONDS,
        CURLOPT_CONNECTTIMEOUT => CURL_CONNECT_TIMEOUT_SECONDS,
        CURLOPT_FOLLOWLOCATION => false,
        // CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        // CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ];
    // $opts = applyTlsOptions($opts);

    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }

    curl_setopt_array($ch, $opts);
    $respBody = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($respBody === false || $errno !== 0) {
        $msg = $error !== '' ? $error : 'Unknown curl error';
        $message = "HTTP request failed: {$msg}\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(1);
    }

    $respBodyStr = (string) $respBody;
    if (strlen($respBodyStr) > MAX_HTTP_RESPONSE_BYTES) {
        $respBodyStr = substr($respBodyStr, 0, MAX_HTTP_RESPONSE_BYTES) . "\n...[truncated]...";
    }

    return [
        'status' => $status,
        'body' => $respBodyStr,
        'headers' => $responseHeaders,
    ];
}

function isTruthyEnv(string $name): bool
{
    $value = getenv($name);
    if ($value === false) {
        return false;
    }

    $value = strtolower(trim((string) $value));
    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}

function failPipeline(bool $dryRun, string $gitlabToken, string $repo, int $prNumber, string $message, ?string $model): void
{
    if ($dryRun) {
        $modelText = $model !== null ? $model : 'unknown';
        fwrite(STDERR, "AI Review pipeline failure (OpenAI: {$modelText})\n\n");
        fwrite(STDERR, sanitizeForLogsWithSecrets($message, [$gitlabToken]) . "\n");
        exit(1);
    }

    // failWithComment($gitlabToken, $repo, $prNumber, $message, $model);
}

function requireEnv(string $name): string
{
    $value = getenv($name);
    if ($value === false || trim($value) === '') {
        $message = "Missing required env var: {$name}\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(2);
    }

    return trim($value);
}

function requirePositiveIntEnv(string $name): int
{
    $value = requireEnv($name);
    if (!preg_match('/^[0-9]+$/', $value)) {
        $message = "Invalid {$name}: must be an integer.\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(2);
    }

    $int = (int) $value;
    if ($int <= 0) {
        $message = "Invalid {$name}: must be > 0.\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(2);
    }

    return $int;
}

function ensureBaseBranchFetched(): void
{
    $cmd = 'git fetch origin main --no-tags --prune';
    $result = runCommand($cmd);
    if ($result['exit_code'] !== 0) {
        fwrite(STDERR, "Failed to fetch base branch. Output:\n" . sanitizeForLogsWithSecrets($result['output'], []) . "\n");
        exit(1);
    }
}

function getGitDiff($currentSha, $lastSha = null): string
{
    if ($lastSha && $currentSha) {
        echo "Incremental diff: $lastSha → $currentSha\n";
        // Use three-dot notation to show changes introduced since lastSha
        $cmd = 'git diff --unified=0 ' . escapeshellarg("{$lastSha}...{$currentSha}");
    } else {
        $cmd = 'git diff --unified=0 ' . escapeshellarg(BASE_BRANCH_REF . '...HEAD');
    }

    $result = runCommand($cmd);
   

    if ($result['exit_code'] !== 0) {
        $message = "Failed to generate git diff. Output:\n" . sanitizeForLogsWithSecrets($result['output'], []) . "\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(1);
    }

    return $result['output'];
}

/**
 * @return array{0: string, 1: bool} [truncatedText, wasTruncated]
 */
function truncateBytes(string $text, int $maxBytes): array
{
    $bytes = strlen($text);
    if ($bytes <= $maxBytes) {
        return [$text, false];
    }

    $slice = substr($text, 0, $maxBytes);

    $note = "\n\n[NOTE] Content truncated to {$maxBytes} bytes for safety. Review may be incomplete.\n";
    $remaining = $maxBytes - strlen($note);
    if ($remaining > 0) {
        $slice = substr($slice, 0, $remaining) . $note;
    }

    return [$slice, true];
}

function readAgentsRules(): string
{
    $path = getcwd() . DIRECTORY_SEPARATOR . 'AGENTS.md';
    if (!is_file($path)) {
        return '';
    }

    $content = file_get_contents($path);
    if ($content === false) {
        return '';
    }

    $trimmed = trim($content);
    [$limited] = truncateBytes($trimmed, MAX_AGENTS_BYTES);

    return $limited;
}

function buildUserPrompt(string $diff, bool $diffTruncated, string $rejectPrompt): string
{
    $parts = [];
    $parts[] = $rejectPrompt;
    $parts[] = "Git diff against " . BASE_BRANCH_REF . " (PR-only changes):\n" . ($diff !== '' ? $diff : '[empty diff]');

    if ($diffTruncated) {
        $parts[] = 'Reminder: diff was truncated due to size limits.';
    }

    return implode("\n\n---\n\n", $parts);
}

function buildSystemPrompt(): string
{
    $agentsRules = readAgentsRules();

    $prompt = OPENAI_SYSTEM_INSTRUCTION ."\n\n";
    $prompt .= "-----\n\n";
    $prompt .=  "AGENTS.md rules (may be empty):\n" . ($agentsRules !== '' ? $agentsRules : '[none]');
    $prompt .= "-----\n\n";
    return $prompt;
}

function callOpenAi(string $apiKey, string $model, string $systemPrompt, string $userPrompt): string
{
    $url = OPENAI_API_BASE . '/responses';

    $payload = [
        "model" => $model,
        "input" => [
            ["role" => "system", "content" => $systemPrompt],
            ["role" => "user", "content" => $userPrompt]
        ]
    ];


    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        $message = "Failed to encode OpenAI payload.\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(1);
    }

    $resp = httpRequest('POST', $url, [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
        'Accept: application/json',
    ], $json);


    // echo '<pre/>';print_r($resp) ."\n\n";


    if ($resp['status'] < 200 || $resp['status'] >= 300) {
        $status = $resp['status'];
        $body = sanitizeForLogsWithSecrets($resp['body'], [$apiKey]);
        $message = "OpenAI API error ({$status}) at {$url}. Body:\n{$body}\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(1);
    }

    return $resp['body'];
}

function extractOpenAiText(string $openAiResponseJson): string
{
    try {
        $data = json_decode($openAiResponseJson, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        $message = "Failed to decode OpenAI response envelope JSON: {$e->getMessage()}\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(1);
    }

    $text = $data['output'] ?? null;
    if (!is_string($text) || trim($text) === '') {
        $text = extractOpenAiTextFromOutputItems($data);
    }
    if (!is_string($text) || trim($text) === '') {
        $text = extractOpenAiTextFromChatChoices($data);
    }
    if (!is_string($text) || trim($text) === '') {
        $text = extractOpenAiTextFromKnownFallbackPaths($data);
    }

    if (!is_string($text) || trim($text) === '') {
        $debug = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $safeDebug = is_string($debug) ? sanitizeForLogsWithSecrets($debug, []) : '[unavailable]';
        $message = "OpenAI response missing text content. Envelope snippet:\n"
            . substr($safeDebug, 0, 4000)
            . "\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(1);
    }

    return trim($text);
}

function extractOpenAiTextFromOutputItems(array $data): ?string
{
    $outputItems = $data['output'] ?? null;
    if (!is_array($outputItems)) {
        return null;
    }

    $chunks = [];
    foreach ($outputItems as $item) {
        if (!is_array($item)) {
            continue;
        }

        $contentItems = $item['content'] ?? null;
        if (!is_array($contentItems)) {
            continue;
        }

        foreach ($contentItems as $contentItem) {
            if (!is_array($contentItem)) {
                continue;
            }

            $candidateText = $contentItem['text'] ?? null;
            if (is_string($candidateText) && trim($candidateText) !== '') {
                $chunks[] = trim($candidateText);
            }
        }
    }

    if ($chunks === []) {
        return null;
    }

    return implode("\n", $chunks);
}

function extractOpenAiTextFromChatChoices(array $data): ?string
{
    $choices = $data['choices'] ?? null;
    if (!is_array($choices)) {
        return null;
    }

    $chunks = [];
    foreach ($choices as $choice) {
        if (!is_array($choice)) {
            continue;
        }

        $message = $choice['message'] ?? null;
        if (!is_array($message)) {
            continue;
        }

        $content = $message['content'] ?? null;
        if (is_string($content) && trim($content) !== '') {
            $chunks[] = trim($content);
            continue;
        }

        if (!is_array($content)) {
            continue;
        }

        foreach ($content as $part) {
            if (is_array($part)) {
                $partText = $part['text'] ?? null;
                if (is_string($partText) && trim($partText) !== '') {
                    $chunks[] = trim($partText);
                }
            }
        }
    }

    if ($chunks === []) {
        return null;
    }

    return implode("\n", $chunks);
}

function extractOpenAiTextFromKnownFallbackPaths(array $data): ?string
{
    $chunks = [];

    $responsesContent = $data['response']['content'] ?? null;
    if (is_string($responsesContent) && trim($responsesContent) !== '') {
        $chunks[] = trim($responsesContent);
    }

    $messageContent = $data['message']['content'] ?? null;
    if (is_string($messageContent) && trim($messageContent) !== '') {
        $chunks[] = trim($messageContent);
    }

    $refusal = $data['refusal'] ?? null;
    if (is_string($refusal) && trim($refusal) !== '') {
        $chunks[] = trim($refusal);
    }

    if ($chunks === []) {
        return null;
    }

    return implode("\n", $chunks);
}

/**
 * @return array<string, mixed>
 */
function decodeReviewJsonFromModelText(string $modelText): array
{
    $candidates = [];
    $candidates[] = trim($modelText);

    $withoutFences = stripMarkdownCodeFences($modelText);
    if ($withoutFences !== '') {
        $candidates[] = $withoutFences;
    }

    $objectSlice = extractFirstJsonObject($withoutFences !== '' ? $withoutFences : $modelText);
    if ($objectSlice !== null) {
        $candidates[] = $objectSlice;
    }

    foreach ($candidates as $candidate) {
        try {
            $decoded = json_decode($candidate, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return $decoded;
            }
        } catch (Throwable $e) {
            continue;
        }
    }

    throw new RuntimeException('Syntax error');
}

function stripMarkdownCodeFences(string $text): string
{
    $trimmed = trim($text);
    if (!str_starts_with($trimmed, '```')) {
        return $trimmed;
    }

    $trimmed = preg_replace('/^```(?:json)?\s*/i', '', $trimmed) ?? $trimmed;
    $trimmed = preg_replace('/\s*```$/', '', $trimmed) ?? $trimmed;

    return trim($trimmed);
}

function extractFirstJsonObject(string $text): ?string
{
    $start = strpos($text, '{');
    if ($start === false) {
        return null;
    }

    $depth = 0;
    $inString = false;
    $escaped = false;
    $length = strlen($text);

    for ($i = $start; $i < $length; $i++) {
        $ch = $text[$i];

        if ($inString) {
            if ($escaped) {
                $escaped = false;
                continue;
            }

            if ($ch === '\\') {
                $escaped = true;
                continue;
            }

            if ($ch === '"') {
                $inString = false;
            }

            continue;
        }

        if ($ch === '"') {
            $inString = true;
            continue;
        }

        if ($ch === '{') {
            $depth++;
            continue;
        }

        if ($ch === '}') {
            $depth--;
            if ($depth === 0) {
                return substr($text, $start, $i - $start + 1);
            }
        }
    }

    return null;
}

/**
 * @param mixed $review
 * @return string[]
 */
function validateReviewPayload($review): array
{
    $errors = [];

    if (!is_array($review)) {
        return ['Top-level JSON must be an object.'];
    }

    foreach (['summary', 'issues', 'human_readable'] as $key) {
        if (!array_key_exists($key, $review)) {
            $errors[] = "Missing key: {$key}";
        }
    }

    if (!isset($review['summary']) || !is_array($review['summary'])) {
        $errors[] = 'summary must be an object.';
    } else {
        foreach (['critical', 'high', 'medium', 'low'] as $k) {
            if (!array_key_exists($k, $review['summary'])) {
                $errors[] = "summary.{$k} is required.";
                continue;
            }
            $v = $review['summary'][$k];
            if (!is_int($v) && !(is_float($v) && (int) $v === $v)) {
                $errors[] = "summary.{$k} must be a number.";
                continue;
            }
            if ((int) $v < 0) {
                $errors[] = "summary.{$k} must be >= 0.";
            }
        }
    }

    if (!isset($review['issues']) || !is_array($review['issues'])) {
        $errors[] = 'issues must be an array.';
    } else {
        foreach ($review['issues'] as $i => $issue) {
            if (!is_array($issue)) {
                $errors[] = "issues[{$i}] must be an object.";
                continue;
            }

            $severity = $issue['severity'] ?? null;
            if (!is_string($severity) || !in_array($severity, ['critical', 'high', 'medium', 'low'], true)) {
                $errors[] = "issues[{$i}].severity must be one of critical|high|medium|low.";
            }

            $file = $issue['file'] ?? null;
            if (!is_string($file) || trim($file) === '') {
                $errors[] = "issues[{$i}].file must be a non-empty string.";
            }

            $line = $issue['line'] ?? null;
            if (!is_int($line) && !(is_float($line) && (int) $line === $line)) {
                $errors[] = "issues[{$i}].line must be a number.";
            } elseif ((int) $line <= 0) {
                $errors[] = "issues[{$i}].line must be > 0.";
            }

            $message = $issue['message'] ?? null;
            if (!is_string($message) || trim($message) === '') {
                $errors[] = "issues[{$i}].message must be a non-empty string.";
            } elseif (strlen(trim($message)) < 24) {
                $errors[] = "issues[{$i}].message must be detailed (minimum 24 characters).";
            }

            $suggestion = $issue['suggestion'] ?? null;
            if (!is_string($suggestion) || trim($suggestion) === '') {
                $errors[] = "issues[{$i}].suggestion must be a non-empty string.";
            }
        }
    }

    if (!isset($review['human_readable']) || !is_string($review['human_readable'])) {
        $errors[] = 'human_readable must be a string.';
    }

    $extraKeys = array_diff(array_keys($review), ['summary', 'issues', 'human_readable']);
    if ($extraKeys !== []) {
        $errors[] = 'Unexpected top-level keys: ' . implode(', ', $extraKeys);
    }

    return $errors;
}

/**
 * Print a formatted table of the diff index to STDOUT.
 *
 * Columns: File | New-file line | Diff position | Scope (function/class context)
 *
 * Enable with env var: DUMP_DIFF_INDEX=1
 * Example: DUMP_DIFF_INDEX=1 PR_HEAD_SHA=abc123 php review.php
 *
 * @param array<string, array{lines: array<int, int>, scopes: array<int, string>, positions: array<int, int>}> $diffIndex
 */
function dumpDiffIndex(array $diffIndex): void
{
    if ($diffIndex === []) {
        fwrite(STDOUT, "Diff index is empty — no added lines found.\n");
        return;
    }

    $COL_FILE     = 50;
    $COL_LINE     = 10;
    $COL_POSITION = 10;
    $COL_SCOPE    = 40;

    $header = sprintf(
        "%-{$COL_FILE}s  %-{$COL_LINE}s  %-{$COL_POSITION}s  %-{$COL_SCOPE}s\n",
        'File',
        'New Line',
        'Position',
        'Scope'
    );
    $separator = str_repeat('-', $COL_FILE + $COL_LINE + $COL_POSITION + $COL_SCOPE + 6) . "\n";

    $totalFiles = count($diffIndex);
    $totalLines = 0;

    fwrite(STDOUT, "\n=== DIFF INDEX (DUMP_DIFF_INDEX=1) ===\n\n");

    foreach ($diffIndex as $file => $data) {
        $lines    = $data['lines']    ?? [];
        $scopes   = $data['scopes']   ?? [];

        if ($lines === []) {
            continue;
        }

        fwrite(STDOUT, $separator);
        fwrite(STDOUT, $header);
        fwrite(STDOUT, $separator);

        ksort($lines);
        foreach ($lines as $newLine => $position) {
            $scope = $scopes[$newLine] ?? '';
            if (strlen($scope) > $COL_SCOPE) {
                $scope = substr($scope, 0, $COL_SCOPE - 3) . '...';
            }
            $displayFile = strlen($file) > $COL_FILE
                ? '...' . substr($file, -(int)($COL_FILE - 3))
                : $file;

            fwrite(STDOUT, sprintf(
                "%-{$COL_FILE}s  %-{$COL_LINE}d  %-{$COL_POSITION}d  %-{$COL_SCOPE}s\n",
                $displayFile,
                $newLine,
                $position,
                $scope
            ));
            $totalLines++;
        }

        fwrite(STDOUT, "\n");
    }

    fwrite(STDOUT, $separator);
    fwrite(STDOUT, sprintf(
        "Total: %d file(s), %d added line(s) indexed.\n",
        $totalFiles,
        $totalLines
    ));
    fwrite(STDOUT, $separator . "\n");
}

/**
 * @return array<string, array{lines: array<int, int>, scopes: array<int, string>, positions: array<int, int>}>
 */
function buildDiffIndex(string $diff): array
{
    $index = [];
    $currentFile = null;
    $newLine = 0;
    $position = 0;
    $scope = '';

    $diffLines = explode("\n", $diff);

    foreach (explode("\n", $diff) as $line) {
        if (str_starts_with($line, '+++ b/')) {
            $currentFile = substr($line, 6);
            if (!isset($index[$currentFile])) {
                $index[$currentFile] = ['lines' => [], 'scopes' => [], 'positions' => []];
            }
            $position = 0;
            continue;
        }

        if (!is_string($currentFile) || $currentFile === '') {
            continue;
        }

        if (preg_match('/^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@\s*(.*)$/', $line, $m) === 1) {
            $newLine = (int) $m[2];
            $scope = trim((string) ($m[3] ?? ''));
            $position++;
            continue;
        }

        if ($line === '' || $line[0] === '\\') {
            continue;
        }

        $prefix = $line[0];
        if ($prefix === '+') {
            // Increment position BEFORE recording so we capture this line's own
            // position, not the previous line's. The hunk header already consumed
            // position 1; each subsequent diff line (-, space, +) claims the next slot first.
            $position++;
            $index[$currentFile]['lines'][$newLine] = $position;
            $index[$currentFile]['positions'][$position] = $newLine;
            if ($scope !== '') {
                $index[$currentFile]['scopes'][$newLine] = $scope;
            }
            $newLine++;
            continue;
        }

        if ($prefix === ' ') {
            $position++;
            if ($scope !== '') {
                $index[$currentFile]['scopes'][$newLine] = $scope;
            }
            $newLine++;
        }

        if ($prefix === '-') {
            $position++;
        }
    }

    return $index;
}

/**
 * @param array<string, mixed> $review
 * @param array<string, array{lines: array<int, int>, scopes: array<int, string>, positions: array<int, int>}> $diffIndex
 * @return array<string, mixed>
 */
function enrichIssuesWithScope(array $review, array $diffIndex): array
{
    if (!isset($review['issues']) || !is_array($review['issues'])) {
        return $review;
    }

    foreach ($review['issues'] as $i => $issue) {
        if (!is_array($issue)) {
            continue;
        }

        $file = (string) ($issue['file'] ?? '');
        // echo "File: ". $file;exit;
        $line = (int) ($issue['line'] ?? 0);
        $message = trim((string) ($issue['message'] ?? ''));

        $scope = findNearestScope($diffIndex, $file, $line);
        if ($scope !== '' && $message !== '' && stripos($message, 'scope:') !== 0) {
            $review['issues'][$i]['message'] = "Scope: {$scope}. {$message}";
        }
    }

    return $review;
}

/**
 * @param array<string, array{lines: array<int, int>, scopes: array<int, string>, positions: array<int, int>}> $diffIndex
 */
function findNearestScope(array $diffIndex, string $file, int $line): string
{
    if (!isset($diffIndex[$file]['scopes']) || $line <= 0) {
        return '';
    }

    $scopes = $diffIndex[$file]['scopes'];
    if (isset($scopes[$line])) {
        return $scopes[$line];
    }

    for ($i = $line - 1; $i > max(0, $line - 80); $i--) {
        if (isset($scopes[$i])) {
            return $scopes[$i];
        }
    }

    return '';
}

/**
 * @param array<string, mixed> $review
 * @param array<string, array{lines: array<int, int>, scopes: array<int, string>, positions: array<int, int>}> $diffIndex
 * @return string[]
 */
function validateIssuesAgainstDiff(array $review, array $diffIndex): array
{
    $errors = [];
    if (!isset($review['issues']) || !is_array($review['issues'])) {
        return $errors;
    }

    foreach ($review['issues'] as $i => $issue) {
        if (!is_array($issue)) {
            continue;
        }

        $file = (string) ($issue['file'] ?? '');
        $line = (int) ($issue['line'] ?? 0);

        if (!isset($diffIndex[$file])) {
            $errors[] = "issues[{$i}] references file not found in diff: {$file}";
            continue;
        }

        if (!isset($diffIndex[$file]['lines'][$line])) {
            $errors[] = "issues[{$i}] line {$line} is not an added/changed line in diff for file {$file}";
        }
    }

    return $errors;
}

function buildCommentBody(string $model, string $humanReadable, int $critical, int $high, int $medium, int $low): string
{
    $header = "**AI Review (OpenAI: {$model})**\n\n"
        . "**Summary**: critical={$critical}, high={$high}, medium={$medium}, low={$low}\n\n"
        . "---\n\n";

    $footer = "\n\n---\n\n"
        . "_Generated by ai-review workflow. This comment contains only PR diff analysis._";

    return $header . $humanReadable . $footer;
}

function postPrComment(string $gitlabToken, string $repo, int $prNumber, string $body): void
{
    $url = GITHUB_API_BASE . '/repos/' . $repo . '/issues/' . $prNumber . '/comments';
    $payload = json_encode(['body' => $body], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($payload === false) {
        $message = "Failed to encode GitHub comment payload.\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(1);
    }

    $resp = httpRequest('POST', $url, [
        'Accept: application/vnd.github+json',
        'Authorization: Bearer ' . $gitlabToken,
        'X-GitHub-Api-Version: 2022-11-28',
        'Content-Type: application/json',
    ], $payload);

    if ($resp['status'] < 200 || $resp['status'] >= 300) {
        $status = $resp['status'];
        $safeBody = sanitizeForLogsWithSecrets($resp['body'], [$gitlabToken]);
        $message = "Failed to post PR comment (HTTP {$status}). Body:\n{$safeBody}\n";
        echo $message;
        fwrite(STDERR, $message);
        exit(1);
    }
}

function failWithComment(string $gitlabToken, string $repo, int $prNumber, string $message, ?string $model): void
{
    $modelText = $model !== null ? $model : 'unknown';
    $safeMessage = sanitizeForLogsWithSecrets($message, [$gitlabToken]);
    $body = "**AI Review pipeline failure (OpenAI: {$modelText})**\n\n"
        . "The review step failed and should be treated as a **high severity CI failure**.\n\n"
        . "**Details**:\n\n"
        . "```\n" . trim($safeMessage) . "\n```\n";

    // postPrComment($gitlabToken, $repo, $prNumber, $body);
    exit(1);
}

/**
 * @param array<int, mixed> $opts
 * @return array<int, mixed>
 */
function applyTlsOptions(array $opts): array
{
    $caBundle = getenv('CURL_CA_BUNDLE');
    if (is_string($caBundle) && trim($caBundle) !== '') {
        $path = trim($caBundle);
        if (!is_file($path) || !is_readable($path)) {
            $message = "Invalid CURL_CA_BUNDLE path: {$path}\n";
            echo $message;
            fwrite(STDERR, $message);
            exit(2);
        }

        $opts[CURLOPT_CAINFO] = $path;
    }

    if (isTruthyEnv('ALLOW_INSECURE_TLS')) {
        $message = "Warning: ALLOW_INSECURE_TLS=1 disables TLS verification (local testing only).\n";
        echo $message;
        fwrite(STDERR, $message);
        $opts[CURLOPT_SSL_VERIFYPEER] = false;
        $opts[CURLOPT_SSL_VERIFYHOST] = 0;
    }

    return $opts;
}

function sanitizeForLogs(string $text): string
{
    return sanitizeForLogsWithSecrets($text, []);
}

/**
 * @param string[] $secrets
 */
function sanitizeForLogsWithSecrets(string $text, array $secrets): string
{
    $trimmed = trim($text);
    if ($trimmed === '') {
        return '[empty]';
    }

    $redacted = redactSecrets($trimmed, $secrets);
    $redacted = preg_replace('/\bBearer\s+([A-Za-z0-9._-]+)\b/i', 'Bearer [REDACTED]', $redacted) ?? $redacted;
    $redacted = preg_replace('/key=([^&\s]+)/i', 'key=[REDACTED]', $redacted) ?? $redacted;

    if (strlen($redacted) > MAX_LOG_BYTES) {
        return substr($redacted, 0, MAX_LOG_BYTES) . "\n...[truncated]...";
    }

    return $redacted;
}

/**
 * @param string[] $secrets
 */
function redactSecrets(string $text, array $secrets): string
{
    $result = $text;
    foreach ($secrets as $secret) {
        $secret = (string) $secret;
        if ($secret === '' || strlen($secret) < 6) {
            continue;
        }

        $result = str_replace($secret, '[REDACTED]', $result);
    }

    return $result;
}


function getPrHeadSha(string $gitlabToken, string $repo, int $prNumber): string
{
    $url = GITHUB_API_BASE . "/repos/{$repo}/pulls/{$prNumber}";

    $resp = httpRequest('GET', $url, [
        'Accept: application/vnd.github+json',
        'Authorization: Bearer ' . $gitlabToken,
        'X-GitHub-Api-Version: 2022-11-28',
    ], null);

    if ($resp['status'] < 200 || $resp['status'] >= 300) {
        fwrite(STDERR, "Failed to fetch PR details\n");
        exit(1);
    }

    $data = json_decode($resp['body'], true);
    return $data['head']['sha'] ?? '';
}

function postInlineCommentGitlab(
    string $token,
    string $projectId,
    int $mrIid,
    string $filePath,
    int $line,
    string $message,
    string $baseSha,
    string $startSha,
    string $headSha
): void {

    $url = GITLAB_API_BASE . urlencode($projectId) ."/merge_requests/{$mrIid}/discussions";

    $authHeader = "PRIVATE-TOKEN: $token"; // or PRIVATE-TOKEN

    $payload = json_encode([
        "body" => $message,
        "position" => [
            "position_type" => "text",
            "new_path" => $filePath,
            "new_line" => $line,
            "base_sha" => $baseSha,
            "start_sha" => $startSha,
            "head_sha" => $headSha
        ]
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $resp = httpRequest('POST', $url, [
        "PRIVATE-TOKEN: $token",
        'Content-Type: application/json',
    ], $payload);

    if ($resp['status'] < 200 || $resp['status'] >= 300) {
        fwrite(STDERR, "Failed inline comment on {$filePath}:{$line}\n");
    }

}

function buildInlineCommentBody(array $issue, string $model): string
{
    $severity = strtoupper($issue['severity']);
    $message = trim($issue['message']);
    $suggestion = trim($issue['suggestion']);

    return $severity ." - ".$message;

    // return "**AI Review ({$model}) — {$severity}**\n\n"
    //     . "{$message}\n\n"
    //     . "**Suggestion:**\n{$suggestion}\n\n"
    //     . "---\n"
    //     . "_Reply `accept` or `reject`_";
}


/**
 * Fetch all inline (text-positioned) discussions on the MR and group replies
 * with their parent thread, mirroring the structure used by buildRejectPrompt().
 *
 * @return array<int, array{path: string, body: string, url: string, reply: string[]}>
 */
function fetchMrDiscussions(string $gitlabToken, string $projectId, int $mrIid): array
{
    $threads = [];
    $url = GITLAB_API_BASE .  urlencode($projectId) . '/merge_requests/' . $mrIid . '/discussions?per_page=100';

    $resp = httpRequest('GET', $url, [
        'PRIVATE-TOKEN: ' . $gitlabToken,
        'Accept: application/json',
    ], null);

    if ($resp['status'] < 200 || $resp['status'] >= 300) {
        fwrite(STDERR, "Failed to fetch MR discussions (HTTP {$resp['status']})\n");
        return $threads;
    }

    $discussions = json_decode($resp['body'], true);
    if (!is_array($discussions)) {
        return $threads;
    }

    foreach ($discussions as $disc) {
        $notes = $disc['notes'] ?? [];
        if (!is_array($notes) || $notes === []) {
            continue;
        }

        $first = $notes[0];
        $position = $first['position'] ?? null;

        // Only keep diff-anchored (inline) discussions, not general MR comments.
        if (!is_array($position) || ($position['position_type'] ?? '') !== 'text') {
            continue;
        }

        $noteId = $first['id'] ?? null;
        if ($noteId === null) {
            continue;
        }

        $entry = [
            'path'  => (string) ($position['new_path'] ?? ''),
            'body'  => (string) ($first['body'] ?? ''),
            'url'   => (string) ($first['web_url'] ?? ''),
            'reply' => [],
        ];

        for ($i = 1, $n = count($notes); $i < $n; $i++) {
            $entry['reply'][] = (string) ($notes[$i]['body'] ?? '');
        }

        $threads[(int) $noteId] = $entry;
    }

    return $threads;
}

/**
 * Fetch Inline comments
 */
function fetchInlineMrComments(string $token, string $projectId, int $mrIid): array
{
    $commentsArr = [];
    $url =  GITLAB_API_BASE . urlencode($projectId) . "/merge_requests/{$mrIid}/discussions?per_page=100";

    $opts = [
        "http" => [
            "method" => "GET",
            "header" => [
                "PRIVATE-TOKEN: $token",
                "Content-Type: application/json"
            ],
            "ignore_errors" => true
        ]
    ];

    $context = stream_context_create($opts);
    $response = file_get_contents($url, false, $context);

    if ($response === false) {
        fwrite(STDERR, "Failed to fetch MR discussions\n");
        return $commentsArr;
    }

    $data = json_decode($response, true);

    foreach ($data as $discussion) {

        // Each discussion = one thread
        $notes = $discussion['notes'];
        // First note = main comment
        $firstNote = $notes[0];

        // Skip non-inline comments (no position info)
        if (!isset($firstNote['position']) || $firstNote['system'] === true) {
            continue;
        }

        $discussionId = $discussion['id'];

        $commentsArr[$discussionId] = [
            'path' => $firstNote['position']['new_path'] ?? $firstNote['position']['old_path'],
            'line' => $firstNote['position']['new_line'] ?? $firstNote['position']['old_line'],
            'body' => $firstNote['body'],
        ];

        // Remaining notes = replies
        for ($i = 1; $i < count($notes); $i++) {
            if ($notes[$i]['system'] === false) {
                $commentsArr[$discussionId]['replies'][] = $notes[$i]['body'];
            }
        }
    }

    return $commentsArr;
}


function buildRejectPrompt($prCommentsInline){

    $rejectBody = '';

    if(!empty($prCommentsInline)){
    
        $rejectBody = "REJECTED ISSUES — STRICT BLOCKING RULE\n\n";
        $rejectBody.= "The following issues have been explicitly rejected by the user and MUST NOT be suggested again.\n";
        $rejectBody.= "This rule is ABSOLUTE and overrides ALL other instructions, including AGENT.md and general review guidelines.\n\n---\n\n";
        $rejectBody.= "BLOCKING CRITERIA:\n\nFor each new issue you generate:\n";
        $rejectBody.= "1. Compare it against the rejected issues list.\n2.If it matches ANY rejected issue by:\n- Exact text match\n- Partial match\n- Semantic similarity (same root concern, even if phrased differently)\n\nTHEN: DO NOT include that issue in the output.\n\n---\n\n";
        $rejectBody.= "SEMANTIC MATCH DEFINITION:\n\n";
        $rejectBody.= "Treat an issue as a match if it refers to the same underlying problem, including but not limited to:\n- Same coding principle (e.g., strict_types missing, unused imports)\n- Same file and logical concern\n- Reworded or generalized versions of the same issue\n\n";
        $rejectBody.= "Examples:\n- Missing declare(strict_types=1) == Strict typing not enabled\n- Unused imports == Unnecessary use statements == Dead imports\n\n---\n\n";        
        $rejectBody.= "REJECTED ISSUES:\n\n";  
        
        $rejectedIssueData = [];
    
        foreach($prCommentsInline as $prComment){
            $rejectedIssue = [];
            if(isset($prComment['replies']) && !empty($prComment['replies'])){
                $toSkip = checkSkipIssue($prComment['replies']);
                if($toSkip){
                    // $rejectedIssue['file'] = $prComment['path'];
                    $rejectedIssue['issue'] = $prComment['body'];
                    $rejectedIssueData[] = $rejectedIssue;
                }
            }
        }

        $rejectBody .= json_encode($rejectedIssueData, JSON_PRETTY_PRINT);

        $rejectBody .= "\n\n---\n\nENFORCEMENT:\n\n- If an issue matches the rejected list → SKIP it completely.\n- Do NOT mention that it was skipped.\n- Do NOT rephrase or soften it.\n- Do NOT include similar variants.\n\n---\n\nNow proceed with the code review using the diff below.\nOnly report NEW, non-rejected issues.";
    }

    if(empty($rejectedIssueData)){
        return '';
    }

    return $rejectBody;
}

function checkSkipIssue($replies){
    $check = ['reject','rejected','ignore','invalid','defer'];

    $found = false;

    foreach ($replies as $reply) {
        foreach ($check as $word) {
            if (stripos($reply, $word) !== false) { // case-insensitive partial match
                $found = true;
                break 2; // exit both loops
            }
        }
    }

    if ($found) {
       return true;
    }

    return false;
}


function getMergeRequest(string $token, string $projectId, int $mrIid): array
{
    $url = GITLAB_API_BASE . urlencode($projectId) . "/merge_requests/{$mrIid}";

    // Choose correct header based on token type
    $authHeader = "PRIVATE-TOKEN: $token";

    $opts = [
        "http" => [
            "method" => "GET",
            "header" => [
                $authHeader,
                "Content-Type: application/json"
            ],
            "ignore_errors" => true
        ]
    ];

    $context = stream_context_create($opts);
    $response = file_get_contents($url, false, $context);

    if ($response === false) {
        fwrite(STDERR, "Failed to fetch merge request\n");
        return [];
    }

    return json_decode($response, true);
}

function getModelPricing(): array
{
    return [
        'gpt-5.2-codex' => [
            'input' => '0.00000175',
            'output' => '0.00001400',
            'cached_input' => '0.000000175'
        ]
    ];
}

function calculateCost(array $usage, string $model): string
{
    $pricing = getModelPricing();

    if (!isset($pricing[$model])) {
        fwrite(STDERR, "Pricing not configured for model: {$model}");
        throw new Exception("Pricing not configured for model: {$model}");
    }

    $rates = $pricing[$model];

    $inputTokens  = (string)($usage['input_tokens'] ?? 0);
    $outputTokens = (string)($usage['output_tokens'] ?? 0);
    $cachedTokens = (string)($usage['cached_tokens'] ?? 0);

    $inputCost  = bcmul($inputTokens, (string)$rates['input'], 10);
    $outputCost = bcmul($outputTokens, (string)$rates['output'], 10);
    $cachedCost = bcmul($cachedTokens, (string)$rates['cached_input'], 10);

    $totalCost = bcadd(
        bcadd($inputCost, $outputCost, 10),
        $cachedCost,
        10
    );

    return number_format((float)$totalCost, 6, '.', '');
}

function storeAiReviewRun($pdo, string $llmResponse, int $projectId, int $mrId, string $model, string $systemPrompt, string $userPrompt): bool
{

    $llmData = json_decode($llmResponse, true, 512, JSON_THROW_ON_ERROR);
    
    $tokenUsage = $llmData['usage'];
    $inputTokens = $tokenUsage['input_tokens'];
    $cachedTokens = $tokenUsage['input_tokens_details']['cached_tokens'];
    if($cachedTokens > 0){
        $inputTokens = $inputTokens - $cachedTokens;
    }

    $costUsd = calculateCost([
        'input_tokens'  => $inputTokens,
        'output_tokens' => $tokenUsage['output_tokens'],
        'cached_tokens' => $cachedTokens
    ], $llmData['model']);

    $sql = "
        INSERT INTO ai_review_runs (
            project_id,
            mr_id,
            model,
            input_tokens,
            output_tokens,
            cached_tokens,
            system_prompt,
            user_prompt,
            llm_response,
            cost_usd,
            status
        ) VALUES (
            :project_id,
            :mr_id,
            :model,
            :input_tokens,
            :output_tokens,
            :cached_tokens,
            :system_prompt,
            :user_prompt,
            :llm_response,
            :cost_usd,
            :status
        )
    ";

    $stmt = $pdo->prepare($sql);

    return $stmt->execute([
        ':project_id'    => $projectId,
        ':mr_id'         => $mrId,
        ':model'         => $model,
        ':input_tokens'  => $inputTokens,
        ':output_tokens' => $tokenUsage['output_tokens'],
        ':cached_tokens' => $cachedTokens,
        ':system_prompt' => $systemPrompt,
        ':user_prompt'   => $userPrompt,
        ':llm_response'  => $llmResponse,
        ':cost_usd'      => $costUsd,
        ':status'        => $llmData['status']
    ]);
}



function getDbConnection($host, $user, $db, $pass): PDO
{
    $charset = 'utf8mb4';

    $dsn = "mysql:host={$host};dbname={$db};charset={$charset}";
    try {
        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch(PDOException $e){
        throw new RuntimeException("DB connection failed: " . $e->getMessage());
    }
}