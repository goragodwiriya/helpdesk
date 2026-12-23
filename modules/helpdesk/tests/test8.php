<?php
/**
 * คลังความรู้ (modules/knowledge): สิทธิ์อ่าน การค้นหาภาษาไทย เนื้อหา และฉบับร่างจาก Ticket
 */
include getenv('HD_BOOT');

use Knowledge\Article\Model as Article;
use Knowledge\Html\Model as Html;
use Knowledge\Search\Model as Search;

$db = \Kotchasan\DB::create();
$read = new \Knowledge\Index\Controller();
$write = new \Knowledge\Write\Controller();

/**
 * เรียก API แบบไม่เข้าระบบ
 */
function kb_guest($controller, $method, array $data = [], $verb = 'GET')
{
    hd_request(1, $verb, $data);
    unset($_SERVER['HTTP_AUTHORIZATION']);
    $request = new \Kotchasan\Http\Request();
    $request = $verb === 'GET' ? $request->withQueryParams($data) : $request->withParsedBody($data);

    return hd_call($controller, $method, $request);
}

function kb_row($id)
{
    return \Kotchasan\Model::createQuery()->select()->from('knowledge')->where([['id', $id]])->first();
}

function kb_add($topic, $detail, $status = 1, $category = '1', $keywords = '', $member = 1)
{
    return Article::store(0, ['topic' => $topic, 'detail' => Html::clean($detail), 'status' => $status, 'category' => $category, 'keywords' => $keywords, 'member_id' => $member, 'helpdesk_id' => 0]);
}

function kb_ids($query, $status = [1], $category = '')
{
    return array_column(Search::find($query, $status, 10, 0, $category)[0], 'id');
}

// 1 = ผู้ดูแล, 2 = เจ้าหน้าที่, 3 = เจ้าหน้าที่อีกคน, 4 = ผู้แจ้ง
foreach ([2, 3] as $agent) {
    $db->update('user', ['id', $agent], ['status' => 0, 'permission' => ',helpdesk_agent,', 'active' => 1]);
}
$db->update('user', ['id', 4], ['status' => 0, 'permission' => '', 'active' => 1, 'username' => 'somchai@example.test', 'name' => 'สมชาย รักเรียน', 'phone' => '0812345678']);
$cfg->web_url = 'https://help.example.test/';

echo "--- ปรับรุ่น ---\n";
ok('upgrade: the module is ready', Article::ready());
ok('upgrade: categories were added', count(\Helpdesk\Category\Model::all('knowledge')), 3);

echo "--- ค้นหา ---\n";
$printer = kb_add('เครื่องพิมพ์พิมพ์งานไม่ออก', '<p>ตรวจสอบว่าเปิดเครื่องแล้ว และมีกระดาษอยู่ในถาด จากนั้นล้างคิวงานพิมพ์</p>', 1, '3', 'ปริ้นเตอร์ printer');
$password = kb_add('ลืมรหัสผ่านต้องทำอย่างไร', '<p>กดลืมรหัสผ่านที่หน้าเข้าสู่ระบบ ระบบจะส่งลิงก์ไปที่อีเมล</p>', 1, '2');
$wifi = kb_add('ต่อ WiFi สำนักงานไม่ได้', '<p>เลือกเครือข่าย Office-5G แล้วใส่รหัสของแผนก</p>', 1, '3');
$vpn = kb_add('ตั้งค่า VPN บนมือถือ', '<p>ติดตั้งแอปแล้วสแกน QR code</p>', 1, '2');
$members = kb_add('ราคาพิเศษสำหรับสมาชิก', '<p>ส่วนลดเครื่องพิมพ์ 10%</p>', 2, '1');
$draft = kb_add('ฉบับร่างเรื่องเครื่องพิมพ์ลับ', '<p>ข้อความลับ SECRET-DRAFT</p>', 0, '3', '', 2);
$cases = [
    'the topic' => ['เครื่องพิมพ์พิมพ์งานไม่ออก', $printer],
    'a sentence without spaces' => ['ปริ้นเตอร์ที่บ้านพิมพ์งานไม่ออกเลยครับทำยังไงดี', $printer],
    'one word' => ['กระดาษ', $printer],
    'other search words' => ['printer', $printer],
    'different wording' => ['ลืมรหัสเข้าระบบ', $password],
    'mixed languages' => ['ต่อwifiไม่ได้', $wifi],
    'capital letters' => ['vpn มือถือ', $vpn]
];
foreach ($cases as $name => $case) {
    ok('search: '.$name, kb_ids($case[0])[0] ?? 0, $case[1]);
}
ok('search: sara am typed as two characters', kb_ids("ส\u{0e4d}\u{0e32}นักงาน")[0] ?? 0, $wifi);
ok('search: an unrelated question finds nothing', kb_ids('ขอใบกำกับภาษีย้อนหลัง'), []);
ok('search: special characters are harmless', [kb_ids("' OR 1=1 --"), kb_ids('%'), kb_ids('\\'), kb_ids('___'), kb_ids('')], [[], [], [], [], []]);
ok('search: by category', [kb_ids('รหัส', [1], '2'), kb_ids('กระดาษ', [1], '2')], [[$password], []]);
ok('search: a very long question', is_array(kb_ids(str_repeat('เครื่องพิมพ์เสีย ', 500))));
list($items) = Search::find('กระดาษ', [1]);
ok('search: score and excerpt for the chat', [$items[0]['score'] > 0 && $items[0]['score'] <= 1, strpos($items[0]['excerpt'], 'กระดาษ') !== false], [true, true]);

echo "--- สิทธิ์อ่าน ---\n";
$drafts = [
    'article by id' => json_encode(kb_guest($read, 'article', ['id' => $draft])),
    'home' => json_encode(kb_guest($read, 'get')),
    'category' => json_encode(kb_guest($read, 'get', ['category' => '3'])),
    'search' => json_encode(kb_guest($read, 'get', ['q' => 'ฉบับร่างเรื่องเครื่องพิมพ์ลับ'])['data']['items']),
    'suggest' => json_encode(kb_guest($read, 'suggest', ['q' => 'ฉบับร่างเรื่องเครื่องพิมพ์ลับ'])),
    'related' => json_encode(kb_guest($read, 'article', ['id' => $printer])),
    'member: article' => json_encode(hd_call($read, 'article', hd_request(4, 'GET', ['id' => $draft]))),
    'member: search' => json_encode(hd_call($read, 'get', hd_request(4, 'GET', ['q' => 'SECRET-DRAFT']))['data']['items']),
    'staff: public search' => json_encode(hd_call($read, 'get', hd_request(1, 'GET', ['q' => 'SECRET-DRAFT']))['data']['items'])
];
foreach ($drafts as $name => $json) {
    ok('draft hidden: '.$name, [strpos($json, 'SECRET') === false, strpos($json, json_encode('ฉบับร่างเรื่อง') === false ? 'x' : trim(json_encode('ฉบับร่างเรื่อง'), '"'))], [true, false]);
}
ok('draft: same answer as an article that does not exist', kb_guest($read, 'article', ['id' => $draft])['data'], kb_guest($read, 'article', ['id' => 99999])['data']);
$r = kb_guest($read, 'vote', ['id' => $draft, 'helpful' => 1], 'POST');
ok('draft: cannot be voted on', [$r['success'], (int) kb_row($draft)->helpful], [false, 0]);
ok('draft: staff can preview it', hd_call($read, 'article', hd_request(3, 'GET', ['id' => $draft]))['data']['found'], 1);
ok('members only: hidden from a guest', [kb_guest($read, 'article', ['id' => $members])['data']['found'], in_array($members, array_column(kb_guest($read, 'get', ['q' => 'ราคาพิเศษ'])['data']['items'], 'id'), true)], [0, false]);
ok('members only: a member can read and find it', [hd_call($read, 'article', hd_request(4, 'GET', ['id' => $members]))['data']['found'], hd_call($read, 'get', hd_request(4, 'GET', ['q' => 'ราคาพิเศษ']))['data']['items'][0]['id']], [1, $members]);
$r = kb_guest($read, 'article', ['id' => $printer])['data'];
ok('a guest reads a published article', [$r['found'], $r['topic']], [1, 'เครื่องพิมพ์พิมพ์งานไม่ออก']);
ok('the public answer has nothing about staff or the ticket', array_intersect(['member_id', 'helpdesk_id', 'status', 'keywords', 'search_text', 'unhelpful'], array_keys($r)), []);

echo "--- ยอดอ่านและคะแนน ---\n";
$views = (int) kb_row($wifi)->views;
kb_guest($read, 'article', ['id' => $wifi]);
hd_call($read, 'article', hd_request(1, 'GET', ['id' => $wifi]));
ok('views: customers are counted, staff are not', (int) kb_row($wifi)->views, $views + 1);
kb_guest($read, 'vote', ['id' => $wifi, 'helpful' => 1], 'POST');
kb_guest($read, 'vote', ['id' => $wifi, 'helpful' => 0], 'POST');
ok('votes: one per visit', [(int) kb_row($wifi)->helpful, (int) kb_row($wifi)->unhelpful], [1, 0]);

echo "--- เนื้อหา ---\n";
$html = Html::clean('<h2 id="x" class="y" data-component="api" data-endpoint="/evil">หัวข้อ</h2><p onclick="alert(1)" style="color:red;position:fixed;background:url(//evil)">ข้อความ</p><script>alert(1)</script>'
    .'<a href="javascript:alert(1)">a</a><a href="https://example.test/" target="_blank">b</a><img src="x.png" onerror="alert(1)"><iframe src="https://evil.test/"></iframe><form action="/x"><input name="a"></form><style>body{display:none}</style>');
ok('clean: nothing that runs or controls the page', preg_match('/script|onclick|onerror|javascript|data-|class=|id=|position|url\(|iframe|<form|<input|<style/i', $html), 0);
ok('clean: formatting stays', [strpos($html, '<h2>หัวข้อ</h2>') !== false, strpos($html, 'style="color: red"') !== false, strpos($html, 'rel="noopener noreferrer"') !== false], [true, true, true]);
ok('clean: YouTube stays', strpos(Html::clean('<iframe src="https://www.youtube.com/embed/abc"></iframe>'), 'youtube.com/embed/abc') !== false);
ob_start();
imagepng(imagecreatetruecolor(300, 200));
$png = ob_get_clean();
$html = Html::clean('<p>x</p><img src="data:image/png;base64,'.base64_encode($png).'"><img src="data:image/png;base64,AAAA">');
$images = Html::images($html);
ok('clean: a pasted image becomes a file, a broken one is removed', [count($images), substr_count($html, '<img'), strpos($html, 'data:')], [1, 1, false]);
$path = ROOT_PATH.'datas/knowledge/'.$images[0];
ok('images: the name cannot be guessed', [is_file($path), preg_match('/^[0-9a-f]{32}\.[a-z]+$/', $images[0])], [true, 1]);
$withImage = Article::store(0, ['topic' => 'รูป', 'keywords' => '', 'detail' => $html, 'status' => 1, 'category' => '1', 'member_id' => 1, 'helpdesk_id' => 0]);
Article::remove($withImage);
ok('images: removed with the article', is_file($path), false);
ok('images: not a picture', Html::store('<?php echo 1;'), '');

echo "--- เขียนบทความ ---\n";
$form = ['id' => 0, 'topic' => 'บทความใหม่', 'keywords' => '', 'category' => '1', 'detail' => '<p>เนื้อหา</p>', 'status' => 1, 'helpdesk_id' => 0];
ok('write: a guest cannot', kb_guest($write, 'save', $form, 'POST')['success'], false);
ok('write: a customer cannot', [hd_call($write, 'save', hd_request(4, 'POST', $form))['success'], hd_call($write, 'get', hd_request(4))['success']], [false, false]);
$last = function () {
    return \Kotchasan\Model::createQuery()->select()->from('knowledge')->orderBy('id', 'DESC')->first();
};
$r = hd_call($write, 'save', hd_request(2, 'POST', $form));
$own = $last();
ok('write: an agent saves a draft even when asking to publish', [$r['success'], (int) $own->status, (int) $own->member_id], [true, 0, 2]);
ok('write: another agent cannot edit it', hd_call($write, 'save', hd_request(3, 'POST', ['id' => (int) $own->id] + $form))['success'], false);
ok('write: the writer can', hd_call($write, 'save', hd_request(2, 'POST', ['id' => (int) $own->id, 'topic' => 'แก้แล้ว'] + $form))['success'], true);
$r = hd_call($write, 'save', hd_request(1, 'POST', ['id' => (int) $own->id] + $form));
ok('write: a manager publishes', [$r['success'], (int) kb_row($own->id)->status], [true, 1]);
ok('write: the writer cannot change it once published', hd_call($write, 'save', hd_request(2, 'POST', ['id' => (int) $own->id] + $form))['success'], false);
$r = hd_call($write, 'save', hd_request(1, 'POST', ['topic' => '', 'category' => 'x', 'detail' => '<p> </p>'] + $form));
ok('write: required fields', array_keys($r['errors']), ['topic', 'category']);
ok('write: empty content', isset(hd_call($write, 'save', hd_request(1, 'POST', ['detail' => '<p><br></p>'] + $form))['errors']['detail']), true);
$table = new \Knowledge\Articles\Controller();
ok('table: a customer cannot open it', hd_call($table, 'index', hd_request(4))['success'], false);
ok('table: staff see drafts', in_array($draft, array_column(hd_call($table, 'index', hd_request(2, 'GET', ['status' => '0']))['data']['data'], 'id')), true);
hd_call($table, 'action', hd_request(3, 'POST', ['action' => 'delete', 'id' => $draft]));
ok('delete: another agent cannot', (bool) kb_row($draft), true);
hd_call($table, 'action', hd_request(2, 'POST', ['action' => 'delete', 'id' => $draft]));
ok('delete: the writer can delete a draft', (bool) kb_row($draft), false);
$_SERVER['HTTP_X_REQUESTED_WITH'] = '';
ok('upload: refused without the header', hd_call($write, 'upload', hd_request(1, 'POST'))['success'], false);

echo "--- จาก Ticket ---\n";
$closed = (int) $cfg->helpdesk_closed_status;
$now = date('Y-m-d H:i:s');
$save = ['customer_id' => 4, 'agent_id' => 2, 'ticket_no' => 'KB-1', 'category' => '1', 'priority' => '1', 'subject' => 'เครื่องของสมชายเปิดไม่ติด', 'detail' => 'ผม สมชาย รักเรียน โทร 081-234-5678 เครื่องเปิดไม่ติด CUSTOMER-TEXT', 'status' => 1, 'due_date' => null, 'created_at' => $now, 'updated_at' => $now];
list($ticket) = \Helpdesk\Receive\Model::createTicket($save, 0);
$say = function ($text, $agent, $private = 0) use ($db, $ticket, $now) {
    return $db->insert('helpdesk_status', ['helpdesk_id' => $ticket, 'comment' => $text, 'agent_id' => $agent, 'member_id' => $agent ? 0 : 4, 'created_at' => $now, 'private' => $private]);
};
$say("เรียนคุณสมชาย รักเรียน\n\nถอดปลั๊ก 5 นาที แล้วเสียบใหม่ [b]ห้ามกดปุ่ม[/b] <reset>\nส่งผลมาที่ somchai@example.test หรือ 0812345678", 2);
$say('INTERNAL-NOTE ลูกค้าคนนี้ค้างค่าบริการ', 2, 1);
$say('ได้แล้ว CUSTOMER-REPLY', 0);
$r = hd_call($write, 'get', hd_request(2, 'GET', ['id' => 0, 'ticket' => $ticket]));
ok('ticket: an open one cannot be used', $r['success'], false);
$db->update('helpdesk', ['id', $ticket], ['status' => $closed]);
ok('ticket: a customer cannot use it', hd_call($write, 'get', hd_request(4, 'GET', ['id' => 0, 'ticket' => $ticket]))['success'], false);
$data = hd_call($write, 'get', hd_request(1, 'GET', ['id' => 0, 'ticket' => $ticket]))['data']['data'];
$text = $data['topic'].$data['detail'];
ok('ticket: the answer is in the draft', [strpos($text, 'ถอดปลั๊ก 5 นาที') !== false, strpos($text, 'ห้ามกดปุ่ม &lt;reset&gt;') !== false], [true, true]);
ok('ticket: no name, address or phone number', preg_match('/สมชาย|รักเรียน|somchai|example\.test|0812345678|081-234/u', $text), 0);
ok('ticket: no words of the customer', preg_match('/CUSTOMER/', $text), 0);
ok('ticket: they are shown for reference', count($data['reference']), 3);
ok('ticket: the internal note is nowhere', strpos(json_encode($data), 'INTERNAL-NOTE'), false);
ok('ticket: even a manager can only save a draft first', $data['can_publish'], 0);
hd_call($write, 'save', hd_request(1, 'POST', ['topic' => $data['topic'], 'detail' => $data['detail'], 'helpdesk_id' => $ticket, 'status' => 1] + $form));
$row = $last();
ok('ticket: saved as a draft', [(int) $row->status, (int) $row->helpdesk_id], [0, $ticket]);
$detail = new \Helpdesk\Detail\Controller();
ok('ticket page: the button is for staff', [hd_call($detail, 'get', hd_request(2, 'GET', ['id' => $ticket]))['data']['data']['can_write_article'], hd_call($detail, 'get', hd_request(4, 'GET', ['id' => $ticket]))['data']['data']['can_write_article']], [1, 0]);

echo "--- เมนู ---\n";
$menu = function ($id) {
    $login = \Kotchasan\DB::create()->first('user', [['id', $id]]);
    $login->permission = explode(',', trim((string) $login->permission, ','));

    foreach (\Knowledge\Init\Controller::initMenus(['dashboard' => ['title' => 'x']], null, $login) as $item) {
        if ($item['title'] === '{LNG_Knowledge base}') {
            return $item;
        }
    }

    return null;
};
ok('menu: a customer reads, staff also manage', [$menu(4)['url'], count($menu(2)['children'])], ['/knowledge', 2]);

echo "--- อัปเดตไฟล์แล้วแต่ยังไม่ปรับรุ่น ---\n";
$cfg->knowledge_ready = null;
$name = $db->getTableName('knowledge');
$db->raw("DROP TABLE `$name`");
$r = kb_guest($read, 'get', ['q' => 'เครื่องพิมพ์']);
ok('before the upgrade: the page opens and is empty', [$r['success'], $r['data']['total']], [true, 0]);
ok('before the upgrade: no menu', $menu(1), null);
ok('before the upgrade: tickets open', hd_call($detail, 'get', hd_request(2, 'GET', ['id' => $ticket]))['success'], true);

summary();
