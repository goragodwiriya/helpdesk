<?php
/**
 * บริการ AI จำลองสำหรับ test10 เปิดด้วย php -S 127.0.0.1:PORT ai_server.php
 *
 * HD_AI_DIR/mode คือสิ่งที่ต้องตอบ คำขอที่ได้รับเก็บใน HD_AI_DIR/requests ทีละบรรทัด
 */
$dir = getenv('HD_AI_DIR');
$mode = trim((string) @file_get_contents($dir.'/mode'));
$path = $_SERVER['REQUEST_URI'];
$body = file_get_contents('php://input');
if ($path === '/ping') {
    exit('pong');
}
file_put_contents($dir.'/requests', json_encode([
    'path' => $path,
    'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_API_KEY'] ?? $_SERVER['HTTP_X_GOOG_API_KEY'] ?? '',
    'body' => json_decode($body, true)
])."\n", FILE_APPEND);
header('Content-Type: application/json');
$status = 200;
$finish = 'stop';
$text = $mode;
if (preg_match('/^http:(\d+)$/', $mode, $match)) {
    http_response_code((int) $match[1]);
    exit(json_encode(['error' => ['message' => 'refused KEY-IN-ERROR', 'type' => 'x']]));
} elseif ($mode === 'html') {
    header('Content-Type: text/html');
    exit('<html>bad gateway</html>');
} elseif ($mode === 'slow') {
    sleep(4);
} elseif ($mode === 'length') {
    $finish = 'length';
    $text = "SOURCES: 1\nครึ่งเดียว";
}
if (strpos($path, 'generateContent') !== false) {
    echo json_encode(['candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20]]);
} elseif (strpos($path, '/messages') !== false) {
    echo json_encode(['content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20]]);
} else {
    echo json_encode(['choices' => [['message' => ['content' => $text], 'finish_reason' => $finish]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20]]);
}
