<?php
include getenv('HD_BOOT');
echo "--- อ่านข้อมูลพื้นฐาน ---\n";
$statuses = \Helpdesk\Category\Model::all('ticketstatus', false);
ok('ticketstatus มี 7 รายการ', count($statuses), 7);
$map = \Helpdesk\Category\Model::map('ticketstatus');
ok('สถานะ 5 คือ Closed', \Helpdesk\Category\Model::topicOf($map, 5), 'Closed');
ok('สีของสถานะ 5', \Helpdesk\Category\Model::colorOf($map, 5), '#FF0000');
$agents = \Helpdesk\Agent\Model::map();
ok('มี agent 3 คน (agent1, agent2, แอดมิน)', count($agents), 3);

echo "--- ตาราง Ticket ของฉัน ---\n";
$c = new \Helpdesk\Tickets\Controller();
$r = hd_call($c, 'index', hd_request(4));
ok('tickets success', $r['success']);
ok('ลูกค้า ก มี 2 ticket', $r['data']['meta']['total'], 2);
$row = $r['data']['data'][0];
ok('มี status_text', isset($row['status_text']));
ok('มี priority_color', isset($row['priority_color']));
ok('มี category_text', isset($row['category_text']));

echo "--- ตาราง Ticket เจ้าหน้าที่ ---\n";
$c = new \Helpdesk\Jobs\Controller();
$r = hd_call($c, 'index', hd_request(1));
ok('jobs (admin) success', $r['success']);
ok('แอดมินเห็นทั้ง 4 ticket', $r['data']['meta']['total'], 4);
$r = hd_call($c, 'index', hd_request(2));
ok('agent1 เห็น 3 ticket (id 1, 4 และ 3 ที่ยังไม่มีคนรับ)', $r['data']['meta']['total'], 3);
$r = hd_call($c, 'index', hd_request(2, 'GET', ['agent_id' => 2]));
ok('agent1 กรองเฉพาะงานของตัวเอง', $r['data']['meta']['total'], 2);
$r = hd_call($c, 'index', hd_request(2, 'GET', ['agent_id' => -1]));
ok('agent1 กรองเฉพาะงานที่ยังไม่มีคนรับ', array_column($r['data']['data'], 'id'), [3]);
$all = array_column(hd_call($c, 'index', hd_request(2))['data']['data'], 'id');
$other = array_column(hd_call($c, 'index', hd_request(2, 'GET', ['agent_id' => 3]))['data']['data'], 'id');
ok('agent1 ขอดูงานของ agent2 ไม่ได้ ได้รายการเดิมของตัวเอง', $other, $all);
$r = hd_call($c, 'index', hd_request(3));
ok('agent2 เห็น 2 ticket (id 2 และ 3 ที่ยังไม่มีคนรับ)', $r['data']['meta']['total'], 2);
$r = hd_call($c, 'index', hd_request(5));
ok('ลูกค้าเข้าหน้าเจ้าหน้าที่ไม่ได้', $r['success'], false);

echo "--- ตัวกรอง ---\n";
$c = new \Helpdesk\Jobs\Controller();
$r = hd_call($c, 'index', hd_request(1, 'GET', ['status' => 5]));
ok('กรองสถานะ Closed ได้ 1 รายการ', $r['data']['meta']['total'], 1);
$r = hd_call($c, 'index', hd_request(1, 'GET', ['category' => 1]));
ok('กรองหมวดหมู่ 1 ได้ 2 รายการ', $r['data']['meta']['total'], 2);
$r = hd_call($c, 'index', hd_request(1, 'GET', ['agent_id' => -1]));
ok('งานที่ยังไม่มีผู้รับผิดชอบ 1 รายการ', $r['data']['meta']['total'], 1);
$r = hd_call($c, 'index', hd_request(1, 'GET', ['search' => 'เข้าระบบ']));
ok('ค้นหา "เข้าระบบ" เจอ 1 รายการ', $r['data']['meta']['total'], 1);
$r = hd_call($c, 'index', hd_request(1, 'GET', ['search' => 'ลูกค้า ข']));
ok('ค้นหาจากชื่อลูกค้าเจอ 2 รายการ', $r['data']['meta']['total'], 2);
$r = hd_call($c, 'index', hd_request(1, 'GET', ['from' => '2024-03-01']));
ok('กรองวันที่ตั้งแต่ 2024-03-01 ได้ 2 รายการ', $r['data']['meta']['total'], 2);

echo "--- filters/options ---\n";
$r = hd_call($c, 'index', hd_request(1));
ok('filters มี agent_id (admin)', isset($r['data']['filters']['agent_id']));
$r = hd_call($c, 'index', hd_request(2));
ok('agent กรองได้เฉพาะงานที่ยังไม่มีคนรับและงานของตัวเอง', array_column($r['data']['filters']['agent_id'], 'value'), [-1, 2]);

echo "--- สรุปหน้าแรกของเจ้าหน้าที่ ---\n";
$db = \Kotchasan\DB::create();
$status3 = (int) $db->first('helpdesk', [['id', 3]])->status;
$dashboard = new \Helpdesk\Dashboard\Controller();
// งานที่เลยกำหนด: งานหนึ่งของ agent1 และทุกงานที่ไม่ใช่ของ agent1 ต้องไม่ปนกัน
$db->raw('UPDATE `'.$db->getTableName('helpdesk').'` SET `due_date`=\'2024-01-01\' WHERE `id` IN (1,2,3)');
foreach ([1 => 'แอดมิน', 2 => 'agent1', 3 => 'agent2'] as $member => $name) {
    $r = hd_call($dashboard, 'get', hd_request($member));
    ok($name.': สรุปขึ้น', [$r['success'], $r['data']['data']['is_agent'] ?? null], [true, 1]);
    $cards = $r['data']['data']['agent'] ?? [];
    ok($name.': มีการ์ด', count($cards) > 0);
    $total = 0;
    foreach ($cards as $card) {
        parse_str((string) parse_url($card['url'], PHP_URL_QUERY), $query);
        $list = hd_call($c, 'index', hd_request($member, 'GET', $query));
        ok($name.': การ์ด '.$card['topic'].' ตรงกับรายการที่กดเข้าไป', $card['count'], (int) $list['data']['meta']['total']);
        $total += $card['status'] > 0 ? $card['count'] : 0;
    }
    $list = hd_call($c, 'index', hd_request($member));
    ok($name.': รวมทุกสถานะเท่ากับจำนวนงานที่เห็น', $total, (int) $list['data']['meta']['total']);
}
// Agent ที่ยังไม่มีงาน
$db->raw('UPDATE `'.$db->getTableName('user').'` SET `permission`=\',helpdesk_agent,\' WHERE `id`=5');
$r = hd_call($dashboard, 'get', hd_request(5));
ok('Agent ที่ยังไม่มีงาน: เห็นการ์ดงานที่ยังไม่มีคนรับ', [$r['success'], $r['data']['data']['agent'][0]['topic'], $r['data']['data']['agent'][0]['count']], [true, \Kotchasan\Language::get('Unassigned'), 1]);
$db->raw('UPDATE `'.$db->getTableName('helpdesk').'` SET `status`=5 WHERE `id`=3');
$r = hd_call($dashboard, 'get', hd_request(5));
ok('งานที่ปิดแล้วโดยไม่มีคนรับไม่ขึ้นให้ Agent', [$r['data']['data']['agent_total'], hd_call($c, 'index', hd_request(5))['data']['meta']['total']], [0, 0]);
ok('แอดมินยังเห็นงานนั้น', hd_call($c, 'index', hd_request(1))['data']['meta']['total'], 4);
$db->raw('UPDATE `'.$db->getTableName('helpdesk').'` SET `status`='.$status3.' WHERE `id`=3');
$db->raw('UPDATE `'.$db->getTableName('user').'` SET `permission`=\'\' WHERE `id`=5');
$db->raw('UPDATE `'.$db->getTableName('helpdesk').'` SET `due_date`=NULL WHERE `id` IN (1,2,3)');

summary();
