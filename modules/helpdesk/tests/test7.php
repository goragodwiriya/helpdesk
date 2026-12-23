<?php
/**
 * รับอีเมลตอบกลับของผู้แจ้งเข้า Ticket (ไม่ต่อเซิร์ฟเวอร์อีเมล ป้อนอีเมลดิบเข้าไปตรง ๆ)
 */
include getenv('HD_BOOT');

use Helpdesk\Inbound\Model as Inbound;
use Helpdesk\Mime\Model as Mime;

$db = \Kotchasan\DB::create();
$cfg->noreply_email = 'noreply@example.test';
$cfg->email_use_phpMailer = 0;
$cfg->web_url = 'https://help.example.test/';
$cfg->helpdesk_sla_days = 0;
$mailDir = getenv('HD_MAIL');

/**
 * อีเมลที่ระบบส่ง คืนค่า [ผู้รับ => [หัว+เนื้อหาดิบ, HTML, ข้อความ, ไฟล์]]
 */
function hd_sent()
{
    global $mailDir;
    $result = [];
    foreach (glob($mailDir.'/*') as $file) {
        $raw = file_get_contents($file);
        unlink($file);
        $mail = new Mime($raw);
        $to = preg_match('/([^\s<>]+@[^\s<>]+?)>?\s*$/', $mail->header('to'), $m) ? $m[1] : '';
        $html = '';
        if (preg_match('/Content-Type: text\/html.*?\r?\n\r?\n(.*?)\r?\n--/s', $raw, $m)) {
            $html = strpos($raw, 'quoted-printable') !== false && !preg_match('/^[A-Za-z0-9+\/=\s]+$/', $m[1]) ? quoted_printable_decode($m[1]) : base64_decode($m[1]);
        }
        $result[$to] = ['mail' => $mail, 'html' => $html, 'raw' => $raw];
    }

    return $result;
}

function hd_ticket($id)
{
    return \Kotchasan\Model::createQuery()->select()->from('helpdesk')->where([['id', $id]])->first();
}

function hd_last($id, $private = null)
{
    $where = [['helpdesk_id', $id]];
    if ($private !== null) {
        $where[] = ['private', $private];
    }

    return \Kotchasan\Model::createQuery()->select()->from('helpdesk_status')->where($where)->orderBy('id', 'desc')->first();
}

function hd_count($table)
{
    return (int) \Kotchasan\Model::createQuery()->select(\Kotchasan\Database\Sql::COUNT('id', 'count'))->from($table)->first()->count;
}

/**
 * ส่งอีเมลเข้า คืนค่า [ผลลัพธ์, แถวใน helpdesk_mail]
 */
function hd_receive($from, $subject, $body, array $headers = [], $tooLarge = false)
{
    global $db;
    static $uid = 0;
    $uid++;
    $headers += [
        'From' => $from,
        'To' => 'support@example.test',
        'Subject' => $subject,
        'Message-ID' => '<test'.$uid.'@mail.example.test>',
        'Content-Type' => 'text/plain; charset=UTF-8'
    ];
    $raw = '';
    foreach ($headers as $name => $value) {
        if ($value !== null) {
            $raw .= $name.': '.$value."\r\n";
        }
    }
    $id = $db->insert('helpdesk_mail', ['mailbox' => 'test', 'uid_validity' => 1, 'uid' => $uid, 'attempts' => 1, 'result' => 'processing', 'created_at' => date('Y-m-d H:i:s')]);
    $result = Inbound::process($id, $raw."\r\n".str_replace("\n", "\r\n", str_replace("\r\n", "\n", $body)), $tooLarge);

    return [$result, \Kotchasan\Model::createQuery()->select()->from('helpdesk_mail')->where([['id', $id]])->first()];
}

/**
 * ลืมอีเมลที่รับแล้ว เพื่อไม่ให้จำนวนสูงสุดของชุดก่อนหน้ากระทบชุดถัดไป
 */
function hd_forget()
{
    \Kotchasan\DB::create()->update('helpdesk_mail', ['mailbox', 'test'], ['created_at' => '2020-01-01 00:00:00']);
}

$db->update('user', ['id', 4], ['username' => 'customer@example.test', 'active' => 1]);
$db->update('user', ['id', 2], ['username' => 'agent@example.test', 'active' => 1]);
$closed = (int) $cfg->helpdesk_closed_status;
$reopened = (int) $cfg->helpdesk_reopened_status;

echo "--- แยกส่วนของอีเมล ---\n";
$mail = new Mime("From: =?TIS-620?B?".base64_encode(iconv('UTF-8', 'TIS-620', 'สมชาย ใจดี'))."?= <Som@Example.test>\r\n"
    ."Subject: =?UTF-8?B?".base64_encode(substr('ปริ้นเตอร์', 0, 10))."?=\r\n =?UTF-8?B?".base64_encode(substr('ปริ้นเตอร์', 10))."?=\r\n"
    ."Content-Type: text/plain; charset=windows-874\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n".quoted_printable_encode(iconv('UTF-8', 'TIS-620', 'เครื่องเสีย ๑๒๓')));
ok('from: TIS-620 name', $mail->from(), ['som@example.test', 'สมชาย ใจดี']);
ok('subject: a character split across two words', $mail->subject(), 'ปริ้นเตอร์');
ok('body: windows-874', $mail->text, 'เครื่องเสีย ๑๒๓');
ok('from: quoted name with an address in it', (new Mime("From: \"boss@example.test, <x>\" <real@example.test>\r\n\r\nx"))->from()[0], 'real@example.test');
ok('from: two addresses are refused', (new Mime("From: a@example.test, b@example.test\r\n\r\nx"))->from()[0], '');
ok('from: two headers are refused', (new Mime("From: a@example.test\r\nFrom: b@example.test\r\n\r\nx"))->from()[0], '');
ok('from: address without a name', (new Mime("From: a@example.test\r\n\r\nx"))->from()[0], 'a@example.test');
$mail = new Mime("Content-Type: multipart/mixed; boundary=\"A\"\r\n\r\npreamble\r\n--A\r\nContent-Type: multipart/alternative; boundary=B\r\n\r\n"
    ."--B\r\nContent-Type: text/html\r\n\r\n<p>HTML</p>\r\n--B\r\nContent-Type: text/plain\r\n\r\nPLAIN\r\n--B--\r\n"
    ."--A\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename*0*=UTF-8''%E0%B9%80%E0%B8%AD; filename*1*=%E0%B8%81.pdf\r\nContent-Transfer-Encoding: base64\r\n\r\n".base64_encode('PDFDATA')."\r\n--A--\r\nepilogue");
ok('alternative: plain text first', $mail->text, 'PLAIN');
ok('attachment: RFC 2231 name', [$mail->files[0]['name'], $mail->files[0]['data']], ['เอก.pdf', 'PDFDATA']);
ok('html: scripts removed, quote marked', Mime::htmlToText('<style>x{}</style><p>สวัสดี&nbsp;ครับ<br>บรรทัดสอง</p><script>alert(1)</script><blockquote><div>เก่า</div></blockquote>'), "สวัสดี ครับ\nบรรทัดสอง\n\n> \n> เก่า\n>");
ok('broken base64 and boundary do not fail', is_string((new Mime("Content-Type: multipart/mixed; boundary=\"\"\r\nContent-Transfer-Encoding: base64\r\n\r\n%%%"))->text), true);
$deep = 'x';
for ($i = 0; $i < 60; $i++) {
    $deep = "Content-Type: multipart/mixed; boundary=\"b$i\"\r\n\r\n--b$i\r\n$deep\r\n--b$i--";
}
ok('deep nesting stops', (new Mime($deep))->text, '');

echo "--- ตัดข้อความเดิม ---\n";
$cases = [
    'gmail en' => ["Thanks\n\nOn Wed, Dec 23, 2026 at 10:00 AM Helpdesk <support@example.test> wrote:\n\n> old", 'Thanks'],
    'gmail wrapped' => ["Thanks\n\nOn Wed, Dec 23, 2026 at 10:00 AM Very Long Helpdesk Name\n<support@example.test> wrote:\n> old", 'Thanks'],
    'gmail th' => ["ได้แล้วครับ\n\nเมื่อ พ. 23 ธ.ค. 2026 เวลา 10:00 ศูนย์ช่วยเหลือ <support@example.test> เขียนว่า:\n\n> เก่า", 'ได้แล้วครับ'],
    'outlook en' => ["Still broken\n\n________________________________\nFrom: Helpdesk <support@example.test>\nSent: Wednesday\nTo: me\nSubject: x\n\nold", 'Still broken'],
    'outlook th' => ["ยังเสียอยู่\n\nจาก: Helpdesk <support@example.test>\nส่ง: วันพุธ\nถึง: ผม\n\nเก่า", 'ยังเสียอยู่'],
    'marker' => ["Reply\n\n> ##- กรุณาพิมพ์คำตอบเหนือบรรทัดนี้ -##\nold", 'Reply'],
    'signature' => ["Hello\n-- \nSomchai\n081-234-5678", 'Hello'],
    'iphone' => ["Hello\n\nSent from my iPhone", 'Hello'],
    'below the quote' => ["On Wed, Dec 23, 2026 Helpdesk <s@example.test> wrote:\n> ##- above -##\n> old text\n\nMy answer", 'My answer'],
    'ordinary text is kept' => ["On Monday I called.\nFrom: here to there\nจากนั้นเครื่องดับ\n- one\n- two", "On Monday I called.\nFrom: here to there\nจากนั้นเครื่องดับ\n- one\n- two"]
];
foreach ($cases as $name => $case) {
    ok('strip: '.$name, Inbound::stripQuote($case[0]), $case[1]);
}

echo "--- ปิดอยู่: อีเมลขาออกเหมือนเดิม ---\n";
$cfg->helpdesk_inbox = 0;
hd_sent();
$r = hd_call(new \Helpdesk\Receive\Controller(), 'save', hd_request(4, 'POST', ['id' => 0, 'category' => '1', 'priority' => '1', 'subject' => 'Inbound', 'detail' => 'ORIGINAL']));
preg_match('/id=(\d+)/', json_encode($r), $m);
$id = (int) $m[1];
hd_sent();
$reply = function ($comment, $extra = []) use (&$id) {
    return hd_call(new \Helpdesk\Detail\Controller(), 'reply', hd_request(2, 'POST', $extra + ['helpdesk_id' => $id, 'comment' => $comment, 'status' => 2]));
};
$reply('ANSWER-1');
$sent = hd_sent();
ok('off: reply-to is noreply', strpos($sent['customer@example.test']['mail']->header('reply-to'), 'noreply@example.test') !== false);
ok('off: no reference', strpos($sent['customer@example.test']['raw'].$sent['customer@example.test']['html'], 'hd-'.$id.'-'), false);

echo "--- เปิดรับ: อีเมลขาออก ---\n";
$cfg->helpdesk_inbox = 1;
$cfg->helpdesk_inbox_new = 0;
$cfg->helpdesk_inbox_address = 'support@example.test';
$reply('ANSWER-2');
$sent = hd_sent();
$out = $sent['customer@example.test'];
$messageId = $out['mail']->header('message-id');
$ref = Inbound::reference($id, 4, '');
ok('on: reply-to is the mailbox', strpos($out['mail']->header('reply-to'), 'support@example.test') !== false);
ok('on: message-id has the reference', strpos($messageId, '<'.$ref.'.'), 0);
ok('on: the body has the reference and the marker', strpos($out['html'], '[ref:'.$ref.']') !== false && strpos($out['html'], '##- ') !== false);
ok('on: marked as automatic', $out['mail']->header('auto-submitted'), 'auto-generated');
ok('on: buttons and link stay', strpos($out['html'], 'helpdesk-answer?t=solved') !== false && strpos($out['html'], 'https://help.example.test/helpdesk-detail?id='.$id) !== false);
foreach ($sent as $to => $item) {
    if ($to !== 'customer@example.test') {
        ok('on: staff mail has no reference ('.$to.')', strpos($item['raw'].$item['html'], $ref), false);
    }
}
$reply('INTERNAL-NOTE', ['private' => 1]);
$sent = hd_sent();
ok('on: an internal note is not sent to the customer', isset($sent['customer@example.test']), false);

echo "--- ตอบกลับ ---\n";
$irt = ['In-Reply-To' => $messageId];
list($result, $row) = hd_receive('Customer <Customer@Example.test>', 'Re: x', "It works \$5 {LNG_Save} <b>[img]http://x/y.png[/img]\n\nOn Wed, Dec 23, 2026 X <support@example.test> wrote:\n> old", $irt);
$last = hd_last($id);
ok('reply: accepted', $result, 'reply');
ok('reply: row points to the message', [(int) $row->helpdesk_id, (int) $row->status_id], [$id, (int) $last->id]);
ok('reply: stored as the customer, public', [(int) $last->member_id, (int) $last->agent_id, (int) $last->private], [4, 0, 0]);
ok('reply: text is escaped, quote removed, no remote image', $last->comment, \Kotchasan\Text::textarea("It works \$5 {LNG_Save} <b>[ img]http://x/y.png[ /img]"));
$sent = hd_sent();
ok('reply: staff are told, the customer gets no copy', [isset($sent['agent@example.test']), isset($sent['customer@example.test'])], [true, false]);
$count = hd_count('helpdesk_status');
list($result) = hd_receive('customer@example.test', 'Re: x', 'Again', $irt + ['Message-ID' => '<test1@mail.example.test>']);
ok('same message-id: skipped', [$result, hd_count('helpdesk_status')], ['duplicate', $count]);
list($result) = hd_receive('customer@example.test', 'Re: x', "Only the body has it\n> [ref:".$ref.']');
ok('reference in the quoted text only', $result, 'reply');

$db->update('helpdesk', ['id', $id], ['status' => $closed]);
hd_receive('customer@example.test', 'Re: x', 'Broken again', $irt);
ok('a closed ticket is reopened', (int) hd_ticket($id)->status, $reopened);

$html = "--Z\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<div>รูปครับ</div><blockquote>old</blockquote>\r\n";
ob_start();
$im = imagecreatetruecolor(900, 700);
imagepng($im);
$png = ob_get_clean();
ob_start();
imagepng(imagecreatetruecolor(20, 20));
$icon = ob_get_clean();
$part = function ($name, $data, $disposition = 'attachment', $extra = '') {
    return "--Z\r\nContent-Type: application/octet-stream; name=\"$name\"\r\nContent-Disposition: $disposition; filename=\"$name\"\r\n{$extra}Content-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($data));
};
list($result) = hd_receive('customer@example.test', 'Re: x', $html.$part('photo.PNG', $png).$part('../evil.php', '<?php').$part('fake.jpg', 'not an image').$part('logo.png', $icon, 'inline', "Content-ID: <logo>\r\n").'--Z--', $irt + ['Content-Type' => 'multipart/mixed; boundary=Z']);
$last = hd_last($id);
$files = \Helpdesk\Attachment\Model::paths($last->id);
ok('files: only the real image is kept', [$result, count($files)], ['reply', 1]);
ok('files: resized like an upload', getimagesize($files[0])[0], (int) $cfg->helpdesk_w);
ok('files: refused names are listed, the signature logo is not', [strpos($last->comment, 'รูปครับ'), strpos($last->comment, 'evil.php') !== false, strpos($last->comment, 'fake.jpg') !== false, strpos($last->comment, 'logo.png')], [0, true, true, false]);
hd_forget();
hd_sent();

echo "--- ที่ไม่รับ ---\n";
$public = hd_last($id, 0)->id;
list($result) = hd_receive('stranger@example.test', 'Re: x', 'Close it', $irt);
ok('right reference, other sender: refused', [$result, hd_last($id, 0)->id], ['hold_other', $public]);
ok('... and staff see an internal note', [(int) hd_last($id)->private, strpos(hd_last($id)->comment, 'stranger@example.test') !== false], [1, true]);
$sent = hd_sent();
ok('... the customer is not told', isset($sent['customer@example.test']), false);
$note = hd_last($id)->id;
$wrong = '<'.substr($ref, 0, -1).(substr($ref, -1) === '0' ? '1' : '0').'.aa@example.test>';
list($result) = hd_receive('customer@example.test', 'Re: Ticket '.hd_ticket($id)->ticket_no, 'Guess', ['In-Reply-To' => $wrong]);
ok('right sender, wrong reference: refused', $result, 'hold_new');
list($result) = hd_receive('customer@example.test', 'Re: x', 'Other', ['In-Reply-To' => '<'.str_replace('hd-'.$id.'-', 'hd-1-', $ref).'.aa@example.test>']);
ok('a reference is not valid for another ticket', $result, 'hold_new');
list($result) = hd_receive('customer@example.test', 'Re: x', 'Forged', $irt + ['Authentication-Results' => 'mx.example.test; dkim=none; dmarc=fail (p=none) header.from=example.test']);
ok('the mail server says the sender is forged', $result, 'hold_auth');
foreach ([
    'auto-submitted' => ['Auto-Submitted' => 'auto-replied'],
    'precedence' => ['Precedence' => 'bulk'],
    'null sender' => ['Return-Path' => '<>'],
    'subject' => ['Subject' => 'ตอบกลับอัตโนมัติ: x'],
    'report' => ['Content-Type' => 'multipart/report; boundary=x'],
    'ourselves' => ['From' => 'Helpdesk <Support@example.test>'],
    'noreply' => ['From' => 'noreply@example.test'],
    'bounce' => ['From' => 'MAILER-DAEMON@example.test'],
    'spam' => ['X-Spam-Flag' => 'YES']
] as $name => $headers) {
    list($result) = hd_receive('customer@example.test', 'Re: x', 'I am away', $irt + $headers + []);
    if (isset($headers['From']) || isset($headers['Subject']) || isset($headers['Content-Type'])) {
        list($result) = hd_receive('x', 'x', 'I am away', $headers + $irt + ['From' => 'customer@example.test']);
    }
    ok('automatic: '.$name, $result, 'auto');
}
list($result) = hd_receive('customer@example.test', 'Re: x', "\n> old", $irt);
ok('nothing written: refused', $result, 'hold_empty');
list($result) = hd_receive('customer@example.test', 'Re: x', '', $irt, true);
ok('too large: refused with a note', [$result, (int) hd_last($id)->private], ['hold_size', 1]);
$db->update('user', ['id', 4], ['active' => 0]);
list($result) = hd_receive('customer@example.test', 'Re: x', 'Suspended', $irt);
ok('a suspended member: refused', $result, 'hold_other');
$db->update('user', ['id', 4], ['active' => 1]);
hd_forget();
for ($i = 0; $i < Inbound::REPLIES_PER_HOUR; $i++) {
    hd_receive('customer@example.test', 'Re: x', 'Loop '.$i, $irt);
}
list($result) = hd_receive('customer@example.test', 'Re: x', 'Loop', $irt);
ok('too many replies in an hour: refused', $result, 'hold_limit');
hd_forget();
hd_sent();

echo "--- เปิด Ticket ใหม่ ---\n";
$tickets = hd_count('helpdesk');
ok('off: a member', hd_receive('customer@example.test', 'New', 'Help')[0], 'hold_new');
ok('off: a stranger', hd_receive('guest@example.test', 'New', 'Help')[0], 'hold_new');
$cfg->helpdesk_inbox_new = 1;
ok('members: a stranger', hd_receive('guest@example.test', 'New', 'Help')[0], 'hold_new');
ok('nothing was opened', hd_count('helpdesk'), $tickets);
list($result, $row) = hd_receive('Customer <customer@example.test>', 'เครื่อง <b>เสีย</b>', "ช่วยด้วย\n> forwarded text stays");
$ticket = hd_ticket($row->helpdesk_id);
ok('members: a member', [$result, (int) $ticket->customer_id, $ticket->subject, $ticket->guest_email, (int) $ticket->status], ['new', 4, 'เครื่อง เสีย', '', (int) $cfg->helpdesk_first_status]);
ok('the whole text is kept', $ticket->detail, "ช่วยด้วย\n&gt; forwarded text stays");
ok('staff see that the sender was not verified', (int) hd_last($ticket->id)->private, 1);
$sent = hd_sent();
ok('the member gets a receipt without the text', [isset($sent['customer@example.test']), strpos($sent['customer@example.test']['html'], 'ช่วยด้วย')], [true, false]);
ok('staff get the text', strpos($sent['agent@example.test']['html'], 'ช่วยด้วย') !== false);
$cfg->helpdesk_inbox_new = 2;
ok('staff cannot open one by mistake', hd_receive('agent@example.test', 'Re: x', 'internal')[0], 'hold_staff');
$db->update('user', ['id', 4], ['active' => 0]);
ok('a suspended member is not a guest', hd_receive('customer@example.test', 'New', 'Help')[0], 'hold_new');
$db->update('user', ['id', 4], ['active' => 1]);
hd_sent();

echo "--- ผู้ที่ไม่ใช่สมาชิก ---\n";
$users = hd_count('user');
list($result, $row) = hd_receive('"victim@example.test, <i>Guest</i>" <Guest@Example.test>', 'http://spam.example.test', 'SPAM-TEXT');
$guestId = (int) $row->helpdesk_id;
$ticket = hd_ticket($guestId);
ok('guest: opened without an account', [$result, (int) $ticket->customer_id, $ticket->guest_email, hd_count('user')], ['new', 0, 'guest@example.test', $users]);
$sent = hd_sent();
ok('guest: receipt goes to that address only', [isset($sent['guest@example.test']), isset($sent['victim@example.test'])], [true, false]);
$receipt = $sent['guest@example.test'];
ok('guest: receipt repeats nothing that was sent', preg_match('/SPAM-TEXT|spam\.example|victim/', $receipt['html'].$receipt['mail']->header('to')), 0);
ok('guest: no link that needs an account', strpos($receipt['html'], 'helpdesk-detail'), false);
$data = hd_call(new \Helpdesk\Detail\Controller(), 'get', hd_request(2, 'GET', ['id' => $guestId]))['data']['data'];
ok('guest: staff see who it is', [strpos($data['customer'], 'victim@example.test') !== false, $data['customer_email']], [true, 'guest@example.test']);
$list = json_encode(hd_call(new \Helpdesk\Jobs\Controller(), 'index', hd_request(1, 'GET', ['search' => 'guest@example.test'])));
ok('guest: found by address in the staff list', strpos($list, $ticket->ticket_no) !== false);
$other = hd_call(new \Helpdesk\Detail\Controller(), 'get', hd_request(4, 'GET', ['id' => $guestId]));
ok('guest: another member cannot open it', $other['success'], false);

$id = $guestId;
$reply('GUEST-ANSWER');
$status = hd_last($guestId)->id;
$sent = hd_sent();
$answer = $sent['guest@example.test'];
ok('guest: gets the answer', strpos($answer['html'], 'GUEST-ANSWER') !== false);
$dir = \Helpdesk\Attachment\Model::dir($status);
@mkdir($dir, 0755, true);
file_put_contents($dir.'1.png', $png);
\Helpdesk\Email\Model::send($guestId, $status);
$sent = hd_sent();
ok('guest: files of the answer are attached', count($sent['guest@example.test']['mail']->files), 1);
$reply('GUEST-INTERNAL', ['private' => 1]);
$sent = hd_sent();
ok('guest: an internal note is not sent', isset($sent['guest@example.test']), false);
preg_match('/helpdesk-answer\?t=(unsolved\.[0-9a-f.]+)"/', $answer['html'], $m);
$press = hd_request(1, 'POST', ['t' => $m[1], 'comment' => 'STILL-BROKEN']);
unset($_SERVER['HTTP_AUTHORIZATION']);
$r = hd_call(new \Helpdesk\Answer\Controller(), 'save', $press);
ok('guest: the buttons work', [$r['success'], (int) hd_ticket($guestId)->status, strpos(hd_last($guestId)->comment, 'STILL-BROKEN') !== false], [true, $reopened, true]);
list($result) = hd_receive('guest@example.test', 'Re: x', 'Thank you', ['References' => '<other@x> '.$answer['mail']->header('message-id')]);
ok('guest: can reply', [$result, hd_last($guestId)->comment], ['reply', 'Thank you']);
$cfg->helpdesk_inbox_new = 0;
list($result) = hd_receive('guest@example.test', 'Re: x', 'Still me', ['References' => $answer['mail']->header('message-id')]);
ok('guest: can reply after new tickets are switched off', $result, 'reply');
$cfg->helpdesk_inbox_new = 2;
hd_sent();
for ($i = 1; $i < Inbound::NEW_PER_GUEST; $i++) {
    hd_receive('guest@example.test', 'New '.$i, 'Help');
}
ok('guest: too many new tickets in a day', hd_receive('guest@example.test', 'New', 'Help')[0], 'hold_limit');
ok('guest: another address still works', hd_receive('guest2@example.test', 'New', 'Help')[0], 'new');
hd_sent();

echo "--- หน้าตั้งค่า ---\n";
$settings = new \Helpdesk\Settings\Controller();
$file = ROOT_PATH.'settings/config.php';
$read = function () use ($file) {
    return include $file;
};
$base = [
    'helpdesk_first_status' => $cfg->helpdesk_first_status, 'helpdesk_closed_status' => $closed, 'helpdesk_reopened_status' => $reopened,
    'helpdesk_prefix' => $cfg->helpdesk_prefix, 'helpdesk_no' => $cfg->helpdesk_no, 'helpdesk_w' => 600, 'helpdesk_sla_days' => 0,
    'helpdesk_inbox' => 0, 'helpdesk_inbox_new' => 2, 'helpdesk_inbox_address' => 'support@example.test', 'helpdesk_inbox_host' => 'imap.example.test',
    'helpdesk_inbox_port' => 993, 'helpdesk_inbox_security' => 'ssl', 'helpdesk_inbox_username' => 'support@example.test', 'helpdesk_inbox_password' => 'S3cret "x"', 'helpdesk_inbox_folder' => ''
];
$r = hd_call($settings, 'save', hd_request(1, 'POST', $base));
$saved = $read();
ok('settings: saved', [$r['success'], $saved['helpdesk_inbox_password'], $saved['helpdesk_inbox_folder']], [true, 'S3cret "x"', 'INBOX']);
$r = hd_call($settings, 'save', hd_request(1, 'POST', ['helpdesk_inbox_password' => ''] + $base));
ok('settings: an empty password keeps the old one', $read()['helpdesk_inbox_password'], 'S3cret "x"');
$r = hd_call($settings, 'save', hd_request(1, 'POST', ['helpdesk_inbox_password' => '', 'helpdesk_inbox_host' => 'evil.example.test'] + $base));
ok('settings: another server needs the password again', [$r['success'], isset($r['errors']['helpdesk_inbox_password']), $read()['helpdesk_inbox_host']], [false, true, 'imap.example.test']);
$config = $read();
unset($config['web_url']);
file_put_contents($file, '<'."?php\nreturn ".var_export($config, true).';');
if (function_exists('opcache_invalidate')) {
    @opcache_invalidate($file, true);
}
$r = hd_call($settings, 'save', hd_request(1, 'POST', ['helpdesk_inbox' => 1] + $base));
ok('settings: needs the website address', isset($r['errors']['helpdesk_inbox']), true);
$cfg->helpdesk_inbox_password = 'S3cret "x"';
$r = hd_call($settings, 'get', hd_request(1));
ok('settings: the password never goes to the browser', [strpos(json_encode($r), 'S3cret'), $r['data']['data']['helpdesk_inbox_password_placeholder'] !== ''], [false, true]);
ok('settings: shows the cron line and the latest emails', [strpos($r['data']['data']['inbox_cron'], 'modules/helpdesk/cron.php') !== false, count($r['data']['data']['inbox_mails'])], [true, 20]);
ok('settings: other members cannot test the mailbox', hd_call($settings, 'testinbox', hd_request(4, 'POST'))['success'], false);

echo "--- อัปเดตไฟล์แล้วแต่ยังไม่ปรับรุ่น ---\n";
$cfg->helpdesk_inbox = null;
$table = $db->getTableName('helpdesk');
$db->raw("ALTER TABLE `$table` DROP COLUMN `guest_name`, DROP COLUMN `guest_email`");
$r = hd_call(new \Helpdesk\Detail\Controller(), 'get', hd_request(2, 'GET', ['id' => 1]));
ok('before the upgrade: tickets open', $r['success'], true);
$r = hd_call(new \Helpdesk\Jobs\Controller(), 'index', hd_request(1, 'GET', ['search' => 'a']));
ok('before the upgrade: the list works', $r['success'], true);
$id = 1;
$db->update('helpdesk', ['id', 1], ['status' => 1]);
$r = $reply('BEFORE-UPGRADE');
ok('before the upgrade: staff can reply', $r['success'], true);
// คืนคอลัมน์ให้ชุดทดสอบถัดไป
$db->raw("ALTER TABLE `$table` ADD `guest_name` varchar(100) NOT NULL DEFAULT '', ADD `guest_email` varchar(190) NOT NULL DEFAULT ''");

summary();
