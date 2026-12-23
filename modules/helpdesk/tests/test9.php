<?php
/**
 * แชต (modules/chat): สิทธิ์ของห้อง คำตอบอัตโนมัติ การส่งต่อเจ้าหน้าที่ และการเปิด Ticket
 */
include getenv('HD_BOOT');

use Chat\Room\Model as Room;

$db = \Kotchasan\DB::create();
$widget = new \Chat\Index\Controller();
$desk = new \Chat\Desk\Controller();
$cookie = \Chat\Index\Controller::COOKIE;

/**
 * เรียก API แบบไม่เข้าระบบ
 */
function chat_guest($controller, $method, array $data = [], $verb = 'POST')
{
    hd_request(1, $verb, $data);
    unset($_SERVER['HTTP_AUTHORIZATION']);
    $request = new \Kotchasan\Http\Request();

    return hd_call($controller, $method, $verb === 'GET' ? $request->withQueryParams($data) : $request->withParsedBody($data));
}

function chat_as($member, $controller, $method, array $data = [], $verb = 'POST')
{
    return hd_call($controller, $method, hd_request($member, $verb, $data));
}

function chat_texts($response)
{
    return implode('|', array_column($response['data']['messages'], 'text'));
}

function chat_browser($token = '')
{
    $_COOKIE[\Chat\Index\Controller::COOKIE] = $token;
}

// 1 = ผู้ดูแล, 2 = เจ้าหน้าที่, 3 = เจ้าหน้าที่อีกคน, 4 = ผู้แจ้ง, 5 = ผู้แจ้งอีกคน
foreach ([2, 3] as $agent) {
    $db->update('user', ['id', $agent], ['status' => 0, 'permission' => ',helpdesk_agent,', 'active' => 1, 'name' => 'Agent '.$agent]);
}
foreach ([4, 5] as $member) {
    if (!$db->first('user', [['id', $member]])) {
        $db->insert('user', ['id' => $member, 'username' => 'm'.$member.'@example.test', 'name' => 'Member '.$member, 'password' => '', 'salt' => '', 'token' => null, 'created_at' => date('Y-m-d H:i:s')]);
    }
    $db->update('user', ['id', $member], ['status' => 0, 'permission' => '', 'active' => 1, 'username' => 'm'.$member.'@example.test', 'name' => 'Member '.$member]);
}
$cfg->web_url = 'https://help.example.test/';
$cfg->noreply_email = '';
$cfg->knowledge_ready = 1;

echo "--- เปิดใช้ ---\n";
ok('upgrade: ready but off', [Room::ready(), Room::enabled()], [true, false]);
ok('off: the button is not shown', chat_guest($widget, 'get', [], 'GET')['data'], ['enabled' => 0]);
ok('off: nothing can be sent', chat_guest($widget, 'send', ['text' => 'x'])['success'], false);
$cfg->chat_enabled = 1;
ok('on: shown to a guest and a member', [chat_guest($widget, 'get', [], 'GET')['data']['enabled'], chat_as(4, $widget, 'get', [], 'GET')['data']['enabled']], [1, 1]);
ok('on: not shown to staff', chat_as(2, $widget, 'get', [], 'GET')['data']['enabled'], 0);
ok('opening the page saves nothing', Room::count('chat', []), 0);

echo "--- คำตอบอัตโนมัติ ---\n";
if (!in_array($db->getTableName('knowledge'), array_map('current', array_map('get_object_vars', \Kotchasan\Database::create()->raw('SHOW TABLES')->fetchAll())), true)) {
    preg_match('/CREATE TABLE `\{prefix\}_knowledge`.*?;/s', file_get_contents(ROOT_PATH.'modules/knowledge/install/database.sql'), $match);
    $db->raw(str_replace('`{prefix}_knowledge`', '`'.$db->getTableName('knowledge').'`', $match[0]));
}
$article = function ($topic, $status) {
    return \Knowledge\Article\Model::store(0, ['topic' => $topic, 'detail' => '<p>'.$topic.'</p>', 'keywords' => '', 'status' => $status, 'category' => '1', 'member_id' => 1, 'helpdesk_id' => 0]);
};
$printer = $article('เครื่องพิมพ์พิมพ์งานไม่ออก', 1);
$article('เครื่องพิมพ์ฉบับร่าง SECRET-DRAFT', 0);
$article('เครื่องพิมพ์สมาชิก SECRET-MEMBER', 2);
chat_browser();
$r = chat_guest($widget, 'send', ['text' => 'เครื่องพิมพ์ที่บ้านพิมพ์งานไม่ออก']);
$token = $_COOKIE[$cookie];
$room = $r['data']['room'];
ok('answer: the article, and staff on request', [$r['data']['messages'][1]['articles'][0]['id'], $r['data']['messages'][1]['handoff'], $r['data']['status']], [$printer, 1, 0]);
ok('answer: no draft and no members-only article for a guest', strpos(json_encode($r), 'SECRET'), false);
ok('answer: no match offers the staff', [chat_guest($widget, 'send', ['text' => 'ขอใบกำกับภาษี'])['data']['messages'][3]['articles'], chat_guest($widget, 'send', ['text' => 'ขอคุยกับเจ้าหน้าที่'])['data']['messages'][5]['handoff']], [[], 1]);
ok('answer: only new messages', count(chat_guest($widget, 'get', ['after' => $r['data']['messages'][1]['id']], 'GET')['data']['messages']), 4);
ok('text: kept as typed, control characters removed', chat_guest($widget, 'send', ['text' => "  <b>x</b> & \"y\"\x07\r\nz "])['data']['messages'][6]['text'], "<b>x</b> & \"y\" \nz");
ok('text: empty is refused', chat_guest($widget, 'send', ['text' => " \n "])['success'], false);
ok('text: long text is cut', mb_strlen(\Chat\Desk\Controller::clean(str_repeat('ก', 5000))), 2000);

echo "--- ห้องของใครของมัน ---\n";
$row = Room::get($room);
ok('the secret is stored as a hash', [strlen($token), $row->token === hash('sha256', $token)], [64, true]);
ok('the answer never contains the secret', strpos(json_encode($r), $token), false);
foreach (['none' => '', 'the room number' => (string) $room, 'the stored hash' => $row->token, 'another secret' => str_repeat('a', 64)] as $name => $value) {
    chat_browser($value);
    ok('another browser sees nothing: '.$name, chat_guest($widget, 'get', [], 'GET')['data']['messages'], []);
}
$_COOKIE[$cookie] = [$token];
ok('a cookie sent as an array is harmless', chat_guest($widget, 'get', [], 'GET')['data']['messages'], []);
chat_browser($token);
ok('room numbers from the browser are ignored', chat_guest($widget, 'get', ['room' => 999, 'id' => 999, 'conversation_id' => 1], 'GET')['data']['room'], $room);
ok('a question to the system is private: list', chat_as(2, $desk, 'rooms', [], 'GET')['data']['rooms'], []);
ok('a question to the system is private: open', chat_as(1, $desk, 'get', ['id' => $room], 'GET')['success'], false);

echo "--- ส่งต่อเจ้าหน้าที่ ---\n";
ok('handoff: a guest leaves a name and an address', array_keys(chat_guest($widget, 'handoff', ['name' => '', 'email' => 'x'])['errors']), ['name', 'email']);
$r = chat_guest($widget, 'handoff', ['name' => '<i>สมหญิง</i>', 'email' => 'guest@example.test']);
ok('handoff: waiting', [$r['data']['status'], Room::get($room)->email], [Room::WAITING, 'guest@example.test']);
$before = $r['data']['messages'][count($r['data']['messages']) - 1]['id'];
chat_guest($widget, 'handoff', ['name' => 'คนอื่น', 'email' => 'other@example.test']);
ok('handoff: asking again changes nothing', [Room::get($room)->email, count(chat_guest($widget, 'get', ['after' => $before], 'GET')['data']['messages'])], ['guest@example.test', 0]);
$r = chat_guest($widget, 'send', ['text' => 'เครื่องพิมพ์ยังไม่หาย', 'after' => $before]);
ok('waiting: the system stops answering', count($r['data']['messages']), 1);
$list = chat_as(2, $desk, 'rooms', [], 'GET')['data']['rooms'];
ok('desk: it is in the list', [$list[0]['id'], $list[0]['status'], $list[0]['unread'], $list[0]['online']], [$room, Room::WAITING, 1, 1]);
ok('desk: staff only', [chat_guest($desk, 'rooms', [], 'GET')['success'], chat_as(4, $desk, 'rooms', [], 'GET')['success'], chat_as(4, $desk, 'get', ['id' => $room], 'GET')['success'], chat_as(4, $desk, 'accept', ['id' => $room, 'agent_id' => 0])['success'], chat_as(4, $desk, 'send', ['id' => $room, 'text' => 'x'])['success'], chat_as(4, $desk, 'ticket', ['id' => $room])['success'], chat_as(4, $desk, 'close', ['id' => $room])['success']], array_fill(0, 7, false));
$r = chat_as(2, $desk, 'get', ['id' => $room], 'GET');
ok('desk: the agent reads the whole conversation', [strpos(chat_texts($r), 'พิมพ์งานไม่ออก') !== false, $r['data']['customer']['email'], $r['data']['customer']['is_member']], [true, 'guest@example.test', 0]);
ok('desk: no secret for staff', [strpos(json_encode($r), $token), strpos(json_encode($r), $row->token), strpos(json_encode($r), $row->visitor)], [false, false, false]);
ok('desk: reading marks it as read', chat_as(2, $desk, 'rooms', [], 'GET')['data']['rooms'][0]['unread'], 0);
ok('desk: reply only after taking it', chat_as(2, $desk, 'send', ['id' => $room, 'text' => 'x'])['success'], false);
$r = chat_as(2, $desk, 'accept', ['id' => $room, 'agent_id' => 0]);
ok('desk: take', [$r['success'], $r['data']['is_mine'], $r['data']['status']], [true, 1, Room::TALKING]);
ok('desk: a second agent with an old page cannot take it', [chat_as(3, $desk, 'accept', ['id' => $room, 'agent_id' => 0])['success'], (int) Room::get($room)->agent_id], [false, 2]);
ok('desk: another agent cannot reply in it', chat_as(3, $desk, 'send', ['id' => $room, 'text' => 'x'])['success'], false);
ok('desk: reply', chat_as(2, $desk, 'send', ['id' => $room, 'text' => 'ลองปิดแล้วเปิดใหม่'])['success'], true);
$r = chat_guest($widget, 'get', ['after' => $before], 'GET');
$last = end($r['data']['messages']);
ok('customer: gets the reply', [$last['text'], $last['name'], $last['sender']], ['ลองปิดแล้วเปิดใหม่', 'Agent 2', Room::AGENT]);
ok('customer: gets nothing else about the agent', [strpos(json_encode($r), 'agent_id'), array_diff(array_keys($r['data']), ['enabled', 'greeting', 'is_login', 'ai', 'room', 'status', 'messages'])], [false, []]);
ok('desk: take over when the page is up to date', [chat_as(3, $desk, 'accept', ['id' => $room, 'agent_id' => 2])['success'], (int) Room::get($room)->agent_id], [true, 3]);

echo "--- เปิด Ticket ---\n";
$category = (string) \Helpdesk\Category\Model::all('category')[0]['category_id'];
$priority = (string) \Helpdesk\Category\Model::all('ticketpriority')[0]['category_id'];
ok('ticket: subject and choices are required', [chat_as(3, $desk, 'ticket', ['id' => $room, 'subject' => '', 'category' => $category, 'priority' => $priority])['success'], chat_as(3, $desk, 'ticket', ['id' => $room, 'subject' => 'x', 'category' => 'zz', 'priority' => $priority])['success']], [false, false]);
$form = ['id' => $room, 'subject' => 'เครื่องพิมพ์', 'category' => $category, 'priority' => $priority];
$r = chat_as(3, $desk, 'ticket', $form);
$ticket = $db->first('helpdesk', [['id', $r['data']['helpdesk_id']]]);
ok('ticket: opened for the guest', [(int) $ticket->customer_id, $ticket->guest_email, (int) $ticket->agent_id], [0, 'guest@example.test', 3]);
ok('ticket: the conversation without the automatic answers', [strpos($ticket->detail, 'ลองปิดแล้วเปิดใหม่') !== false, strpos($ticket->detail, 'เครื่องพิมพ์ยังไม่หาย') !== false, strpos($ticket->detail, 'These articles')], [true, true, false]);
ok('ticket: an internal note says the address is not verified', Room::count('helpdesk_status', [['helpdesk_id', $ticket->id], ['private', 1]]), 1);
ok('ticket: only one', [chat_as(3, $desk, 'ticket', $form)['success'], Room::count('helpdesk', [['subject', 'เครื่องพิมพ์']])], [false, 1]);

echo "--- จบแชต ---\n";
ok('close', chat_as(3, $desk, 'close', ['id' => $room])['data']['status'], Room::CLOSED);
ok('closed: staff cannot write', chat_as(3, $desk, 'send', ['id' => $room, 'text' => 'x'])['success'], false);
ok('closed: moved to the other list', [chat_as(2, $desk, 'rooms', [], 'GET')['data']['rooms'], count(chat_as(2, $desk, 'rooms', ['closed' => 1], 'GET')['data']['rooms'])], [[], 1]);
ok('closed: the customer still reads it', chat_guest($widget, 'get', [], 'GET')['data']['status'], Room::CLOSED);
$r = chat_guest($widget, 'send', ['text' => 'เครื่องพิมพ์อีกแล้ว']);
ok('closed: a new message starts a new chat', [$r['data']['room'] !== $room, $r['data']['status'], $_COOKIE[$cookie] !== $token], [true, Room::BOT, true]);

echo "--- สมาชิก ---\n";
$guestToken = $_COOKIE[$cookie];
$guestRoom = $r['data']['room'];
$r = chat_as(4, $widget, 'get', [], 'GET');
ok('member: a chat started before logging in goes on', [$r['data']['room'], (int) Room::get($guestRoom)->member_id], [$guestRoom, 4]);
ok('member: hidden after logging out', chat_guest($widget, 'get', [], 'GET')['data']['messages'], []);
ok('member: hidden from the next member on this computer', chat_as(5, $widget, 'get', [], 'GET')['data']['messages'], []);
ok('member: members-only articles are offered', strpos(json_encode(chat_as(4, $widget, 'send', ['text' => 'เครื่องพิมพ์สมาชิก'])), 'SECRET-MEMBER') !== false);
$r = chat_as(4, $widget, 'handoff', ['name' => 'ปลอมชื่อ', 'email' => 'fake@example.test']);
$r = chat_as(2, $desk, 'get', ['id' => $guestRoom], 'GET');
ok('member: name and address come from the account', $r['data']['customer'], ['name' => 'Member 4', 'email' => 'm4@example.test', 'is_member' => 1]);
$r = chat_as(2, $desk, 'ticket', ['id' => $guestRoom, 'subject' => 'ของสมาชิก'] + $form);
$ticket = $db->first('helpdesk', [['id', $r['data']['helpdesk_id']]]);
ok('member: the ticket belongs to the member', [(int) $ticket->customer_id, $ticket->guest_email], [4, '']);
ok('member: end', [chat_as(4, $widget, 'end')['data']['room'], (int) Room::get($guestRoom)->status], [0, Room::CLOSED]);
chat_browser();
ok('member: a question is required when there is none', array_keys(chat_as(4, $widget, 'handoff')['errors']), ['text']);
$r = chat_as(4, $widget, 'handoff', ['text' => 'ถามเจ้าหน้าที่ตรง ๆ']);
ok('member: straight to staff', [$r['data']['status'], $r['data']['messages'][0]['text']], [Room::WAITING, 'ถามเจ้าหน้าที่ตรง ๆ']);

echo "--- จำกัดจำนวน ---\n";
chat_browser();
$results = [];
for ($i = 0; $i < Room::MESSAGES_PER_MINUTE + 1; $i++) {
    $results[] = chat_guest($widget, 'send', ['text' => 'สวัสดี'])['success'];
}
ok('limit: messages in a minute', array_count_values(array_map('intval', $results)), [1 => Room::MESSAGES_PER_MINUTE, 0 => 1]);
$count = 0;
for ($i = 0; $i < Room::REQUESTS_PER_HOUR + 3; $i++) {
    chat_browser();
    $count += chat_guest($widget, 'handoff', ['name' => 'x', 'email' => 'x@example.test', 'text' => 'x'])['success'] ? 1 : 0;
}
ok('limit: requests in an hour', $count + 3, Room::REQUESTS_PER_HOUR);
for ($i = 0; $i < Room::ROOMS_PER_HOUR; $i++) {
    chat_browser();
    $r = chat_guest($widget, 'send', ['text' => 'สวัสดี']);
}
ok('limit: new chats in an hour', [$r['success'], $r['code'], Room::count('chat', [['visitor', Room::visitor('127.0.0.1')]])], [false, 429, Room::ROOMS_PER_HOUR]);
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
chat_browser();
ok('limit: a forged address does not help', chat_guest($widget, 'send', ['text' => 'สวัสดี'])['success'], false);
ok('the address itself is not stored', Room::count('chat', [['visitor', 'LIKE', '%127.0%']]), 0);

echo "--- ลบแชตเก่า ---\n";
$old = date('Y-m-d H:i:s', time() - 40 * 86400);
$db->raw('UPDATE `'.$db->getTableName('chat')."` SET `updated_at`='$old'");
$kept = Room::count('chat', [['status', '!=', Room::BOT]]);
Room::purge();
ok('only chats that never reached staff are deleted', [Room::count('chat', [['status', Room::BOT]]), Room::count('chat', [])], [0, $kept]);
ok('their messages too', (int) \Kotchasan\Model::createQuery()->selectCount()->from('chat_message M')->join('chat C', [['C.id', 'M.chat_id']], 'LEFT')->where([['C.id', null]])->first()->count, 0);

echo "--- ตั้งค่าและอัปเดตไฟล์แล้วแต่ยังไม่ปรับรุ่น ---\n";
$settings = new \Helpdesk\Settings\Controller();
$r = chat_as(1, $settings, 'get', [], 'GET');
ok('settings: shown', [$r['data']['data']['chat_ready'], $r['data']['data']['chat_enabled']], [1, 1]);
$cfg->chat_enabled = null;
foreach (['chat', 'chat_message'] as $name) {
    $db->raw('DROP TABLE `'.$db->getTableName($name).'`');
}
ok('before the upgrade: no button and no error', chat_guest($widget, 'get', [], 'GET')['data'], ['enabled' => 0]);
ok('before the upgrade: the staff page is refused', chat_as(1, $desk, 'rooms', [], 'GET')['success'], false);

summary();
