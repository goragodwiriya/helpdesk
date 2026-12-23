<?php
/**
 * AI ในแชต (modules/chat/models/ai.php): ส่งอะไรออกไป รับอะไรกลับมา จำนวนต่อวัน และเมื่อบริการใช้ไม่ได้
 * ใช้บริการจำลอง (ai_server.php) ไม่มีคำขอออกนอกเครื่อง
 */
include getenv('HD_BOOT');

use Chat\Ai\Model as Ai;
use Chat\Room\Model as Room;

const AI_KEY = 'sk-test-SECRET-KEY-123';

$db = \Kotchasan\DB::create();
$widget = new \Chat\Index\Controller();
$dir = sys_get_temp_dir().'/helpdesk-ai-'.getmypid();
mkdir($dir);
$log = $dir.'/log';
ini_set('log_errors', '1');
ini_set('error_log', $log);

// บริการจำลอง
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$server = proc_open('exec '.escapeshellarg(PHP_BINARY).' -S 127.0.0.1:'.$port.' '.escapeshellarg(__DIR__.'/ai_server.php'), [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, ['HD_AI_DIR' => $dir, 'PATH' => getenv('PATH')]);
register_shutdown_function(function () use ($server, $dir) {
    proc_terminate($server);
    array_map('unlink', glob($dir.'/*'));
    @rmdir($dir);
});
for ($i = 0; $i < 50 && @file_get_contents('http://127.0.0.1:'.$port.'/ping') !== 'pong'; $i++) {
    usleep(100000);
}

function ai_mode($mode)
{
    file_put_contents($GLOBALS['dir'].'/mode', $mode);
}

function ai_requests()
{
    $file = $GLOBALS['dir'].'/requests';
    $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
    @unlink($file);

    return array_map(function ($line) {
        return json_decode($line, true);
    }, $lines);
}

/**
 * ถามเป็นห้องใหม่ คืนค่าข้อความที่ระบบตอบ
 */
function ai_ask($text, $member = 0)
{
    global $widget, $response;
    $_COOKIE[\Chat\Index\Controller::COOKIE] = '';
    $GLOBALS['db']->raw('UPDATE `'.$GLOBALS['db']->getTableName('chat').'` SET `created_at`=\'2020-01-01 00:00:00\'');
    $request = hd_request($member ?: 1, 'POST', ['text' => $text]);
    if ($member === 0) {
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $request = (new \Kotchasan\Http\Request())->withParsedBody(['text' => $text]);
    }
    $response = hd_call($widget, 'send', $request);

    return $response['data']['messages'][1] ?? $response;
}

function ai_reset()
{
    $GLOBALS['db']->raw('DELETE FROM `'.$GLOBALS['db']->getTableName('chat_ai').'`');
    ai_requests();
}

function ai_total()
{
    $GLOBALS['db']->getDatabase();

    return $GLOBALS['db']->first('chat_ai', [['day', date('Y-m-d')], ['visitor', '']]);
}

$tables = array_map('current', array_map('get_object_vars', \Kotchasan\Database::create()->raw('SHOW TABLES')->fetchAll()));
foreach (['chat' => 'chat', 'chat_message' => 'chat', 'chat_ai' => 'chat', 'knowledge' => 'knowledge'] as $name => $module) {
    if (!in_array($db->getTableName($name), $tables, true)) {
        preg_match('/CREATE TABLE `\{prefix\}_'.$name.'`.*?;/s', file_get_contents(ROOT_PATH.'modules/'.$module.'/install/database.sql'), $match);
        $db->raw(str_replace('`{prefix}_'.$name.'`', '`'.$db->getTableName($name).'`', $match[0]));
    }
}
$db->raw('DELETE FROM `'.$db->getTableName('knowledge').'`');
if (!$db->first('user', [['id', 4]])) {
    $db->insert('user', ['id' => 4, 'username' => 'm4@example.test', 'name' => 'Member 4', 'password' => '', 'salt' => '', 'token' => null, 'created_at' => date('Y-m-d H:i:s')]);
}
$db->update('user', ['id', 4], ['status' => 0, 'permission' => '', 'active' => 1]);
$db->insert('helpdesk', ['subject' => 'เครื่องพิมพ์ของฉัน SECRET-TICKET', 'detail' => 'เครื่องพิมพ์ SECRET-TICKET', 'customer_id' => 4, 'agent_id' => 0, 'ticket_no' => 'AI1', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'), 'status' => 1, 'category' => '1', 'priority' => '1']);
$article = function ($topic, $detail, $status) {
    return \Knowledge\Article\Model::store(0, ['topic' => $topic, 'detail' => $detail, 'keywords' => '', 'status' => $status, 'category' => '1', 'member_id' => 1, 'helpdesk_id' => 0]);
};
$printer = $article('เครื่องพิมพ์พิมพ์งานไม่ออก', '<p>ปิดเครื่องพิมพ์ 10 วินาที แล้วเปิดใหม่</p><script>x</script>', 1);
$paper = $article('เครื่องพิมพ์กระดาษติด', '<p>เปิดฝาหลังแล้วดึงกระดาษออก</p>', 1);
$article('เครื่องพิมพ์ฉบับร่าง SECRET-DRAFT', '<p>SECRET-DRAFT</p>', 0);
$member = $article('เครื่องพิมพ์สมาชิก SECRET-MEMBER', '<p>SECRET-MEMBER</p>', 2);
$question = 'เครื่องพิมพ์พิมพ์งานไม่ออก';
$good = "SOURCES: 1\nปิดเครื่องพิมพ์ 10 วินาที แล้วเปิดใหม่";
ai_mode($good);

$cfg->knowledge_ready = 1;
$cfg->chat_enabled = 1;
$cfg->web_url = 'https://help.example.test/';

echo "--- เปิดใช้ ---\n";
ok('upgrade: ready but off, with limits', [Ai::ready(), (int) $cfg->chat_ai, (int) $cfg->chat_ai_daily, (int) $cfg->chat_ai_visitor], [true, 0, 200, 20]);
$cfg->ai_enabled = 1;
$cfg->ai_provider = 'openai';
$cfg->ai_connections = ['openai' => ['api_key' => AI_KEY, 'api_url' => 'http://127.0.0.1:'.$port.'/v1', 'model' => 'gpt-4o-mini']];
$plain = ai_ask($question);
ok('off: articles as before, nothing is sent out', [$plain['ai'], count($plain['articles']) > 0, count(ai_requests()), $response['data']['ai']], [0, true, 0, 0]);
$cfg->chat_ai = 1;
$cfg->ai_enabled = 0;
ok('AI connector off: the same answer', [ai_ask($question)['text'], count(ai_requests())], [$plain['text'], 0]);
$cfg->ai_enabled = 1;
$cfg->ai_connections['openai']['api_key'] = '';
ok('no key: the same answer', [ai_ask($question)['text'], count(ai_requests()), Ai::enabled()], [$plain['text'], 0, false]);
$cfg->ai_connections['openai']['api_key'] = AI_KEY;

echo "--- คำตอบ ---\n";
$r = ai_ask($question);
$sent = ai_requests();
ok('the answer of the AI, marked as such', [$r['text'], $r['ai'], $r['handoff'], $response['data']['ai']], ['ปิดเครื่องพิมพ์ 10 วินาที แล้วเปิดใหม่', 1, 1, 1]);
ok('only the article that was used is linked', array_column($r['articles'], 'id'), [$printer]);
ok('one request', count($sent), 1);
$payload = json_encode($sent[0], JSON_UNESCAPED_UNICODE);
$data = json_decode($sent[0]['body']['messages'][1]['content'], true);
ok('sent: instructions apart from the material', [$sent[0]['body']['messages'][0]['role'], array_keys($data), $data['customer_message']], ['system', ['articles', 'customer_message'], $question]);
ok('sent: plain text of the articles', $data['articles'][0], ['number' => 1, 'title' => 'เครื่องพิมพ์พิมพ์งานไม่ออก', 'text' => 'ปิดเครื่องพิมพ์ 10 วินาที แล้วเปิดใหม่ x']);
ok('sent: no draft, members-only article or ticket for a guest', strpos($payload, 'SECRET-DRAFT') === false && strpos($payload, 'SECRET-MEMBER') === false && strpos($payload, 'SECRET-TICKET') === false);
ok('sent: no tools', isset($sent[0]['body']['tools']), false);
ok('the key stays on the server', [$sent[0]['auth'], strpos(json_encode($response), 'SECRET-KEY')], ['Bearer '.AI_KEY, false]);
ai_ask('เครื่องพิมพ์สมาชิก', 4);
$payload = json_encode(ai_requests(), JSON_UNESCAPED_UNICODE);
ok('sent for a member: the members-only article, still no draft or ticket', [strpos($payload, 'SECRET-MEMBER') !== false, strpos($payload, 'SECRET-DRAFT'), strpos($payload, 'SECRET-TICKET'), strpos($payload, 'm4@example.test')], [true, false, false, false]);
ai_ask('เครื่องพิมพ์พิมพ์งานไม่ออก 081-234-5678');
$data = json_decode(ai_requests()[0]['body']['messages'][1]['content'], true);
ok('sent: no phone number', $data['customer_message'], 'เครื่องพิมพ์พิมพ์งานไม่ออก […]');
ok('no address or card number either', Ai::scrub('ติดต่อ somying@example.test บัตร 1234 5678 9012 3456 รุ่น 2050 รหัส 0x80070005'), 'ติดต่อ […] บัตร […] รุ่น 2050 รหัส 0x80070005');
ai_ask('ขอใบกำกับภาษี');
ai_ask('ขอคุยกับเจ้าหน้าที่');
ai_ask('สวัสดี');
ok('no article, asking for a person, a greeting: no request', count(ai_requests()), 0);

echo "--- คำตอบที่ใช้ไม่ได้ หรือพยายามชักนำ ---\n";
ai_reset();
ai_mode('SOURCES: none');
$r = ai_ask($question);
ok('the articles do not answer: says so, offers staff, not marked as AI', [$r['ai'], $r['handoff'], $r['text'] !== $plain['text'], count($r['articles']) > 0], [0, 1, true, true]);
foreach (['no source' => 'ซื้อเลยตอนนี้', 'an unknown source' => "SOURCES: 9\nซื้อเลย", 'an empty answer' => "SOURCES: 1\n ", 'nothing' => '', 'a cut answer' => 'length'] as $name => $mode) {
    ai_mode($mode);
    ok('not used: '.$name, [ai_ask($question)['text'], $r['ai']], [$plain['text'], 0]);
}
ai_mode("SOURCES: 1, 2\n# หัวข้อ\n**กด** [ที่นี่](https://evil.example/x) หรือ https://evil.example/?a=1 หรือ www.evil.example\u{202e}\u{e0041} <img src=x onerror=alert(1)> javascript://x");
$r = ai_ask($question);
ok('links and hidden characters are removed, the rest is text', [stripos($r['text'], 'evil'), strpos($r['text'], '://'), strpos($r['text'], '**'), preg_match('/[\x{202e}\x{e0041}]/u', $r['text']), strpos($r['text'], '<img src=x onerror=alert(1)>') !== false], [false, false, false, 0, true]);
ok('links come from the articles found', array_column($r['articles'], 'id'), [$printer, $paper]);
ok('a long answer is cut', mb_strlen(Ai::clean(str_repeat('ก', 5000))), Ai::MAX_ANSWER + 1);
ok('Windows lines and bold in the first line', Ai::parse("**SOURCES: 2**\r\n\r\nok", [7, 8]), ['ok', [8]]);

echo "--- บริการใช้ไม่ได้ ---\n";
foreach (['http:500' => 'provider_error', 'http:401' => 'auth_error', 'http:429' => 'rate_limit', 'http:402' => 'provider_quota', 'http:404' => 'not_found', 'html' => null] as $mode => $error) {
    ai_reset();
    ai_mode($mode);
    $r = ai_ask($question);
    ok($mode.': the customer gets articles and no error', [$response['success'], $r['text'], $r['ai'], strpos(json_encode($response), 'KEY')], [true, $plain['text'], 0, false]);
    if ($error !== null) {
        ok($mode.': kept for the settings page', [ai_total()->error, (int) ai_total()->failed], [$error, 1]);
    }
    ai_requests();
    ai_mode($good);
    ai_ask($question);
    ok($mode.': the next customer does not wait for it', count(ai_requests()), 0);
}
$db->raw('UPDATE `'.$db->getTableName('chat_ai')."` SET `paused_until`='".date('Y-m-d H:i:s', time() - 1)."'");
ok('after the pause it works again', [ai_ask($question)['ai'], ai_total()->error, ai_total()->paused_until], [1, '', null]);
ai_mode('slow');
$start = microtime(true);
$slow = \Gcms\Ai::driver('openai', ['timeout' => 1])->chat([['role' => 'user', 'content' => 'x']]);
ok('slow: given up at the time limit', [$slow->success, $slow->errorType, microtime(true) - $start < 2.5], [false, 'network_error', true]);
ok('the browser waits longer than the server', Ai::TIMEOUT < 30);
usleep(3500000);
ai_reset();
$cfg->ai_connections['openai']['api_url'] = 'http://127.0.0.1:1/v1';
ok('not reachable: articles', [ai_ask($question)['text'], ai_total()->error], [$plain['text'], 'network_error']);
$cfg->ai_connections['openai']['api_url'] = 'http://127.0.0.1:'.$port.'/v1';
$text = (string) @file_get_contents($log);
ok('the log names the kind of problem, without the key or the question', [strpos($text, 'Chat AI: auth_error') !== false, strpos($text, 'KEY'), strpos($text, 'พิมพ์งาน')], [true, false, false]);

echo "--- จำนวนต่อวัน ---\n";
ai_reset();
ai_mode($good);
$cfg->chat_ai_visitor = 2;
$cfg->chat_ai_daily = 5;
ok('one person: two, then articles', [ai_ask($question)['ai'], ai_ask($question)['ai'], ai_ask($question)['ai'], ai_ask($question)['text']], [1, 1, 0, $plain['text']]);
ok('another person still gets answers', [ai_ask($question, 4)['ai'], ai_ask($question, 4)['ai'], ai_ask($question, 4)['ai']], [1, 1, 0]);
$cfg->chat_ai_visitor = 100;
ok('everyone together: five', [ai_ask($question)['ai'], ai_ask($question)['ai'], ai_ask($question, 4)['ai'], count(ai_requests()), (int) ai_total()->used], [1, 0, 0, 5, 5]);
ok('tokens are counted', [(int) ai_total()->input_tokens, (int) ai_total()->output_tokens], [500, 100]);
$db->raw('UPDATE `'.$db->getTableName('chat_ai')."` SET `day`='".date('Y-m-d', time() - 86400)."'");
ok('a new day starts again', [ai_ask($question)['ai'], (int) ai_total()->used], [1, 1]);
$db->raw('UPDATE `'.$db->getTableName('chat_ai')."` SET `busy_until`='".date('Y-m-d H:i:s', time() + 10)."' WHERE `visitor`!=''");
ok('one question at a time for one person', [ai_ask($question)['ai'], (int) ai_total()->used], [0, 1]);
ok('the address is not stored', (int) \Kotchasan\Model::createQuery()->selectCount()->from('chat_ai')->where([['visitor', 'LIKE', '%127.0%']])->first()->count, 0);

echo "--- บทความยาว และผู้ให้บริการอื่น ---\n";
ai_reset();
$cfg->chat_ai_daily = 200;
$article('คู่มือยาว', '<p>'.str_repeat('ข้อความทั่วไป ', 2000).'รีเซ็ตเราเตอร์ด้วยปุ่มด้านหลัง '.str_repeat('อื่น ๆ ', 2000).'</p>', 1);
ai_ask('รีเซ็ตเราเตอร์');
$data = json_decode(ai_requests()[0]['body']['messages'][1]['content'], true);
ok('long: only the part with the answer', [strpos($data['articles'][0]['text'], 'ปุ่มด้านหลัง') !== false, mb_strlen($data['articles'][0]['text']) <= Ai::MAX_ARTICLE + 2], [true, true]);
$cfg->ai_provider = 'claude';
$cfg->ai_connections['claude'] = ['api_key' => AI_KEY, 'api_url' => 'http://127.0.0.1:'.$port.'/v1/messages', 'model' => 'claude-haiku-5-5'];
$r = ai_ask($question);
$sent = ai_requests()[0];
ok('Claude', [$r['ai'], $sent['auth'], $sent['body']['model'], $sent['body']['output_config'], isset($sent['body']['temperature'])], [1, AI_KEY, 'claude-haiku-5-5', ['effort' => 'low'], false]);
$cfg->ai_provider = 'gemini';
$cfg->ai_connections['gemini'] = ['api_key' => AI_KEY, 'api_url' => 'http://127.0.0.1:'.$port.'/models', 'model' => 'gemini-3-flash-preview'];
$r = ai_ask($question);
$sent = ai_requests()[0];
ok('Gemini, with the key outside the address', [$r['ai'], $sent['auth'], $sent['path']], [1, AI_KEY, '/models/gemini-3-flash-preview:generateContent']);

echo "--- หน้าตั้งค่า ---\n";
$settings = new \Helpdesk\Settings\Controller();
$r = hd_call($settings, 'get', hd_request(1, 'GET', []));
$data = $r['data']['data'];
ok('settings: provider and use, no key', [$data['chat_ai'], $data['chat_ai_provider'], $data['chat_ai_service'], strpos($data['chat_ai_usage'], '3') !== false, strpos(json_encode($r), 'SECRET-KEY')], [1, 1, 'Google Gemini (gemini-3-flash-preview)', true, false]);
ok('settings: not for customers', hd_call($settings, 'get', hd_request(4, 'GET', []))['success'], false);

echo "--- อัปเดตไฟล์แล้วแต่ยังไม่ปรับรุ่น ---\n";
$cfg->chat_ai = null;
$db->raw('DROP TABLE `'.$db->getTableName('chat_ai').'`');
ok('before the upgrade: the chat answers as before', [ai_ask($question)['text'], $response['data']['ai']], [$plain['text'], 0]);
ok('before the upgrade: the settings page opens', hd_call($settings, 'get', hd_request(1, 'GET', []))['data']['data']['chat_ai_ready'], 0);

summary();
