<?php
/**
 * อีเมลแจ้งเตือน ปุ่มในอีเมล และที่เก็บไฟล์แนบ
 */
include getenv('HD_BOOT');
$db = \Kotchasan\DB::create();

// ส่งด้วย mail() ลงไฟล์ (sendmail_path ของ run.php) เพื่ออ่านอีเมลที่ระบบสร้างจริง
$cfg->noreply_email = 'noreply@example.test';
$cfg->email_use_phpMailer = 0;
$cfg->web_url = 'https://help.example.test/';
$mailDir = getenv('HD_MAIL');

/**
 * อ่านอีเมลที่ส่งแล้วล้างกล่อง คืนค่า [ผู้รับ => HTML]
 *
 * @return array
 */
function hd_mails()
{
    global $mailDir;
    $result = [];
    foreach (glob($mailDir.'/*') as $file) {
        $raw = str_replace("\r\n", "\n", file_get_contents($file));
        preg_match('/^To: .*?([^\s<>]+@[^\s<>]+)>?$/mi', $raw, $to);
        preg_match('/Content-Type: text\/html.*?\n\n(.*?)\n--/s', $raw, $html);
        $result[$to[1]] = base64_decode($html[1]);
        unlink($file);
    }

    return $result;
}

/**
 * เรียก API แบบไม่เข้าระบบ
 */
function hd_guest($method, array $data)
{
    $verb = $method === 'get' ? 'GET' : 'POST';
    $request = hd_request(1, $verb, $data);
    unset($_SERVER['HTTP_AUTHORIZATION']);

    return hd_call(new \Helpdesk\Answer\Controller(), $method, $request);
}

function hd_ticket($id)
{
    return \Kotchasan\Model::createQuery()->select()->from('helpdesk')->where([['id', $id]])->first();
}

function hd_last($id)
{
    return \Kotchasan\Model::createQuery()->select()->from('helpdesk_status')->where([['helpdesk_id', $id]])->orderBy('id', 'desc')->first();
}

function hd_token($html, $action)
{
    return preg_match('/helpdesk-answer\?t=('.$action.'\.[0-9a-f.]+)"/', $html, $m) ? $m[1] : '';
}

$db->update('user', ['id', 4], ['username' => 'customer@example.test', 'active' => 1]);
$db->update('user', ['id', 2], ['username' => 'agent@example.test', 'active' => 1]);
$db->update('user', ['id', 3], ['username' => 'agent2@example.test', 'active' => 1]);
$first = (int) $cfg->helpdesk_first_status;
$closed = (int) $cfg->helpdesk_closed_status;
$reopened = (int) $cfg->helpdesk_reopened_status;
hd_mails();

echo "--- อีเมลแจ้งเตือน ---\n";
$r = hd_call(new \Helpdesk\Receive\Controller(), 'save', hd_request(4, 'POST', ['id' => 0, 'category' => '1', 'priority' => '1', 'subject' => 'Mail test', 'detail' => 'ORIGINAL-TEXT']));
ok('เปิด Ticket', $r['success']);
$ticket = \Kotchasan\Model::createQuery()->select()->from('helpdesk')->orderBy('id', 'desc')->first();
$id = (int) $ticket->id;
$mails = hd_mails();
ok('ผู้แจ้งได้อีเมล', isset($mails['customer@example.test']));
ok('Agent ทุกคนได้อีเมล Ticket ใหม่', isset($mails['agent@example.test'], $mails['agent2@example.test']));
ok('อีเมล Ticket ใหม่ไม่มีปุ่ม', strpos(implode('', $mails), 'helpdesk-answer'), false);

$detail = new \Helpdesk\Detail\Controller();
hd_call($detail, 'reply', hd_request(4, 'POST', ['helpdesk_id' => $id, 'comment' => 'MORE-INFO']));
$mails = hd_mails();
ok('ยังไม่มีผู้รับผิดชอบ ข้อความเพิ่มของผู้แจ้งไปถึง Agent ทุกคน', isset($mails['agent@example.test'], $mails['agent2@example.test']));
ok('Agent เห็นข้อความใหม่', strpos($mails['agent@example.test'], 'MORE-INFO') !== false);
ok('ข้อความของผู้แจ้งเองไม่มีปุ่ม', strpos(implode('', $mails), 'helpdesk-answer'), false);

$r = hd_call($detail, 'reply', hd_request(2, 'POST', ['helpdesk_id' => $id, 'comment' => 'ANSWER-ONE $100 <x> %URL% {LNG_Save}', 'status' => $first]));
ok('ตอบโดยไม่เปลี่ยนสถานะ', $r['success']);
ok('สถานะยังเป็นสถานะแรก', (int) hd_ticket($id)->status, $first);
$mails = hd_mails();
$html = $mails['customer@example.test'] ?? '';
ok('ผู้แจ้งได้คำตอบ', strpos($html, 'ANSWER-ONE') !== false);
ok('ไม่ใช่ข้อความเดิมของผู้แจ้ง', strpos($html, 'ORIGINAL-TEXT'), false);
ok('ข้อความของผู้ใช้ไม่ถูกแทนค่าซ้ำ', strpos($html, 'ANSWER-ONE $100 &lt;x&gt; %URL% {LNG_Save}') !== false);
ok('ไม่ส่งหา Agent ที่ไม่เกี่ยวข้อง', isset($mails['agent2@example.test']), false);
ok('ปุ่มแก้ได้แล้ว', hd_token($html, 'solved') !== '');
ok('ปุ่มยังไม่หาย', hd_token($html, 'unsolved') !== '');
ok('ลิงก์ใช้ที่อยู่เว็บจากการตั้งค่า', strpos($html, 'href="https://help.example.test/helpdesk-answer?t=') !== false);
unset($mails['customer@example.test']);
ok('อีเมลเจ้าหน้าที่ไม่มีปุ่ม', strpos(implode('', $mails), 'helpdesk-answer'), false);
$solved = hd_token($html, 'solved');
$unsolved = hd_token($html, 'unsolved');

hd_call($detail, 'reply', hd_request(2, 'POST', ['helpdesk_id' => $id, 'comment' => 'INTERNAL', 'private' => 1, 'status' => $first]));
ok('ข้อความภายในไม่ส่งให้ผู้แจ้ง', isset(hd_mails()['customer@example.test']), false);

$db->update('helpdesk', ['id', $id], ['agent_id' => 3]);
hd_call($detail, 'reply', hd_request(4, 'POST', ['helpdesk_id' => $id, 'comment' => 'TO-OWNER']));
ok('เจ้าของงานที่ยังไม่เคยตอบได้อีเมล', isset(hd_mails()['agent2@example.test']));

echo "--- ปุ่มในอีเมล ---\n";
$before = [hd_ticket($id)->status, hd_last($id)->id];
$r = hd_guest('get', ['t' => $solved]);
hd_guest('get', ['t' => $unsolved]);
ok('เปิดลิงก์ได้โดยไม่เข้าระบบ', $r['data']['data']['can_answer'], 1);
ok('ข้อความภายในไม่ทำให้ลิงก์หมดสภาพ', $r['data']['data']['ticket_no'], (string) $ticket->ticket_no);
ok('เปิดลิงก์อย่างเดียวไม่เปลี่ยนอะไร', [hd_ticket($id)->status, hd_last($id)->id], $before);

$parts = explode('.', $solved);
$bad = [
    'ลายเซ็นผิด' => substr($solved, 0, -1).(substr($solved, -1) === '0' ? '1' : '0'),
    'เปลี่ยนการกระทำ' => 'un'.$solved,
    'เปลี่ยน Ticket' => implode('.', array_replace($parts, [1 => 1])),
    'เปลี่ยนผู้แจ้ง' => implode('.', array_replace($parts, [3 => 5])),
    'ยืดอายุ' => implode('.', array_replace($parts, [4 => $parts[4] + 100])),
    'หมดอายุ' => explode('?t=', \Helpdesk\Answer\Model::url('solved', $id, $parts[2], 4, time() - 1))[1],
    'ลายเซ็นถูกแต่ไม่ใช่เจ้าของ' => explode('?t=', \Helpdesk\Answer\Model::url('solved', $id, $parts[2], 5))[1],
    'ว่าง' => ''
];
foreach ($bad as $label => $token) {
    $r = hd_guest('get', ['t' => $token]);
    ok("ลิงก์$label ไม่บอกข้อมูล Ticket", [$r['data']['data']['can_answer'], $r['data']['data']['ticket_no'], $r['data']['data']['subject']], [0, '', '']);
    ok("ลิงก์$label บันทึกไม่ได้", hd_guest('save', ['t' => $token])['success'], false);
}
ok('ลิงก์ที่ใช้ไม่ได้ไม่เปลี่ยนอะไร', [hd_ticket($id)->status, hd_last($id)->id], $before);

$request = hd_request(1, 'POST', ['t' => $solved]);
unset($_SERVER['HTTP_AUTHORIZATION']);
$_SERVER['HTTP_X_CSRF_TOKEN'] = str_repeat('a', 64);
ok('ต้องมี CSRF', hd_call(new \Helpdesk\Answer\Controller(), 'save', new \Kotchasan\Http\Request())['success'], false);

$r = hd_guest('save', ['t' => $unsolved, 'comment' => 'STILL <b>BROKEN</b>']);
ok('กดยังไม่หาย', $r['success']);
ok('สถานะเป็นเปิดใหม่', (int) hd_ticket($id)->status, $reopened);
$last = hd_last($id);
ok('บันทึกเป็นข้อความของผู้แจ้ง', [(int) $last->member_id, (int) $last->agent_id, (int) $last->private], [4, 0, 0]);
ok('เก็บรายละเอียดที่พิมพ์ และไม่มี HTML', strpos($last->comment, 'STILL') !== false && strpos($last->comment, '<b>') === false);
$mails = hd_mails();
ok('เจ้าหน้าที่ได้รับแจ้ง', strpos($mails['agent@example.test'] ?? '', 'STILL') !== false);
ok('กดซ้ำไม่ได้', hd_guest('save', ['t' => $unsolved])['success'], false);

ok('เปลี่ยนใจกดแก้ได้แล้ว', hd_guest('save', ['t' => $solved])['success']);
ok('สถานะเป็นปิดงาน', (int) hd_ticket($id)->status, $closed);
ok('กดแก้ได้แล้วซ้ำไม่ได้', hd_guest('save', ['t' => $solved])['success'], false);
ok('หน้าเว็บบอกว่าบันทึกแล้ว', hd_guest('get', ['t' => $solved])['data']['data']['can_answer'], 0);
ok('Ticket ที่ปิดแล้วยังกดยังไม่หายได้', hd_guest('save', ['t' => $unsolved])['success']);
ok('เปิดใหม่', (int) hd_ticket($id)->status, $reopened);
for ($i = 0; $i < 10; $i++) {
    hd_guest('save', ['t' => $i % 2 ? $unsolved : $solved]);
}
$answers = count($db->select('helpdesk_status', [['helpdesk_id', $id], ['member_id', 4], ['id', '>', (int) $parts[2]]]));
ok('สลับไปมาไม่จำกัดไม่ได้', $answers, \Helpdesk\Answer\Model::MAX_ANSWERS);
hd_mails();

$db->update('helpdesk', ['id', $id], ['status' => $reopened]);
hd_call($detail, 'reply', hd_request(2, 'POST', ['helpdesk_id' => $id, 'comment' => 'ANSWER-TWO', 'status' => $closed]));
$html = hd_mails()['customer@example.test'] ?? '';
ok('ตอบพร้อมปิดงาน มีเฉพาะปุ่มยังไม่หาย', [hd_token($html, 'solved'), hd_token($html, 'unsolved') !== ''], ['', true]);
ok('ลิงก์ของคำตอบเก่าใช้ไม่ได้', hd_guest('save', ['t' => $unsolved])['success'], false);
$unsolved = hd_token($html, 'unsolved');
$db->update('user', ['id', 4], ['active' => 0]);
ok('บัญชีที่ถูกปิดใช้ลิงก์ไม่ได้', hd_guest('save', ['t' => $unsolved])['success'], false);
$db->update('user', ['id', 4], ['active' => 1]);
$cfg->demo_mode = 1;
ok('โหมดตัวอย่างบันทึกไม่ได้', hd_guest('save', ['t' => $unsolved])['success'], false);
$cfg->demo_mode = 0;
$key = $cfg->password_key;
$cfg->password_key = '';
ok('ไม่มี password_key ไม่มีปุ่ม', \Helpdesk\Answer\Model::buttons($id, 1, 4, $first), '');
ok('ไม่มี password_key ลิงก์ใช้ไม่ได้', hd_guest('save', ['t' => $unsolved])['success'], false);
$cfg->password_key = $key;

echo "--- ที่เก็บไฟล์แนบ ---\n";
$base = ROOT_PATH.DATA_FOLDER;
$rows = \Kotchasan\Model::createQuery()->select()->from('helpdesk_status')->where([['helpdesk_id', $id]])->orderBy('id')->fetchAll();
$openId = (int) $rows[0]->id;
$privateId = 0;
foreach ($rows as $row) {
    $privateId = $row->private ? (int) $row->id : $privateId;
}
foreach (glob($base.'helpdesk*') as $dir) {
    \Kotchasan\File::removeDirectory($dir.'/');
}
foreach ([$openId, $privateId] as $sid) {
    mkdir($base.'helpdesk/'.$sid, 0755, true);
    copy(ROOT_PATH.'images/web-app-manifest-192x192.png', $base.'helpdesk/'.$sid.'/1700000000.png');
}
\Helpdesk\Init\Controller::initMenus([], null, \Index\Auth\Model::getUserByToken(\Index\Auth\Model::generateTokens(4)['access_token']));
ok('โฟลเดอร์เดิมถูกย้ายเมื่อเข้าระบบ', is_dir($base.'helpdesk'), false);
$folder = \Helpdesk\Attachment\Model::folder();
ok('ชื่อโฟลเดอร์ใหม่', preg_match('/^helpdesk-[0-9a-f]{32}$/', $folder), 1);
ok('ไฟล์เดิมอยู่ครบ', is_file($base.$folder.'/'.$openId.'/1700000000.png') && is_file($base.$folder.'/'.$privateId.'/1700000000.png'));
ok('มี .htaccess', is_file($base.$folder.'/.htaccess'));
$cfg->password_key = 'changed';
ok('เปลี่ยน password_key แล้วยังใช้โฟลเดอร์เดิม', \Helpdesk\Attachment\Model::folder(), $folder);
$cfg->password_key = $key;

mkdir($base.'helpdesk/'.$openId, 0755, true);
copy(ROOT_PATH.'images/web-app-manifest-192x192.png', $base.'helpdesk/'.$openId.'/1700000000.png');
file_put_contents($base.'helpdesk/'.$openId.'/1700000001.png', 'other');
\Helpdesk\Attachment\Model::folder();
ok('มีทั้งสองโฟลเดอร์ รวมแล้วไม่ซ้ำ', [is_dir($base.'helpdesk'), \Helpdesk\Attachment\Model::count([$openId])], [false, 2]);
unlink($base.$folder.'/'.$openId.'/1700000001.png');

$r = hd_call($detail, 'get', hd_request(4, 'GET', ['id' => $id]));
$file = $r['data']['data']['files'][0] ?? ['url' => ''];
ok('ผู้แจ้งเห็นไฟล์', $file['is_image'] ?? null, true);
ok('ลิงก์ผ่าน download.php และไม่มี path', strpos($file['url'], '/modules/download/download.php?id=') !== false && strpos($file['url'], $folder) === false);
$user = function ($id) {
    return \Index\Auth\Model::getUserByToken(\Index\Auth\Model::generateTokens($id)['access_token']);
};
ok('ผู้แจ้งดาวน์โหลดไฟล์ของตัวเองได้', \Helpdesk\Attachment\Model::canDownload($user(4), $openId));
ok('ผู้แจ้งดาวน์โหลดไฟล์ของข้อความภายในไม่ได้', \Helpdesk\Attachment\Model::canDownload($user(4), $privateId), false);
ok('สมาชิกคนอื่นดาวน์โหลดไม่ได้', \Helpdesk\Attachment\Model::canDownload($user(5), $openId), false);
ok('เจ้าหน้าที่ดาวน์โหลดได้', \Helpdesk\Attachment\Model::canDownload($user(2), $privateId));
ok('ไม่เข้าระบบดาวน์โหลดไม่ได้', \Helpdesk\Attachment\Model::canDownload(null, $openId), false);

$r = hd_call($detail, 'removefile', hd_request(4, 'POST', ['action' => 'delete', 'helpdesk_id' => $id, 'status_id' => $privateId, 'url' => $file['url']]));
ok('ลบไฟล์ด้วยรหัสข้อความอื่นไม่ได้', $r['success'], false);
$r = hd_call($detail, 'removefile', hd_request(4, 'POST', ['action' => 'delete', 'helpdesk_id' => $id, 'status_id' => $openId, 'url' => 'x/1700000000.png']));
ok('ลบไฟล์ด้วยลิงก์ที่ไม่ได้ออกให้ไม่ได้', $r['success'], false);
$r = hd_call($detail, 'removefile', hd_request(4, 'POST', ['action' => 'delete', 'helpdesk_id' => $id, 'status_id' => $openId, 'url' => $file['url']]));
ok('เจ้าของลบไฟล์ได้', [$r['success'], is_file($base.$folder.'/'.$openId.'/1700000000.png')], [true, false]);
\Helpdesk\Detail\Model::remove([$id]);
ok('ลบ Ticket แล้วไฟล์หาย', is_dir($base.$folder.'/'.$privateId), false);
summary();
