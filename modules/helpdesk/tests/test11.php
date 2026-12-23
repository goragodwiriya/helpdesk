<?php
/**
 * หน้าเว็บฝั่งลูกค้า (modules/site): ค่าเริ่มต้น สิทธิ์ การบันทึก และค่าที่ไม่รับ
 */
include getenv('HD_BOOT');

use Site\Settings\Model as Site;

$db = \Kotchasan\DB::create();
$public = new \Site\Index\Controller();
$settings = new \Index\Settings\Controller();
$save = function ($member, array $data) use ($settings) {
    return hd_call($settings, 'save', hd_request($member, 'POST', ['module' => 'site'] + $data));
};
// ค่าที่เขียนลงไฟล์ ไม่ใช่ค่าที่ค้างในหน่วยความจำ
$stored = function () {
    clearstatcache();
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(ROOT_PATH.'settings/config.php', true);
    }

    return include ROOT_PATH.'settings/config.php';
};
$form = [
    'site_look' => 'b', 'site_color' => '#0F766E', 'site_name' => 'ร้าน & <b>ตัวอย่าง</b>', 'site_heading' => "สวัสดี\nมีอะไรให้ช่วย",
    'site_text' => 'ถามได้เลย', 'site_contact' => "โทร 02-555-0100\r\nทุกวัน", 'site_categories' => '1', 'site_help' => '1', 'chat_enabled' => '1',
    'site_link_text1' => 'เว็บหลัก', 'site_link_url1' => 'https://example.com/a?b=1', 'site_link_text3' => 'งาน', 'site_link_url3' => '/helpdesk'
];

// สมาชิกทั่วไป และผู้ที่มีสิทธิ์ตั้งค่าแต่ไม่ใช่ผู้ดูแลสูงสุด
$db->raw('UPDATE `'.$db->getTableName('user').'` SET `status`=0, `active`=1, `permission`=\'\' WHERE `id`=2');
$db->raw('UPDATE `'.$db->getTableName('user').'` SET `status`=0, `active`=1, `permission`=\',can_config,\' WHERE `id`=3');

echo "--- ค่าเริ่มต้น ---\n";
$data = hd_call($public, 'get', hd_request(2, 'GET'))['data'];
ok('ยังไม่เคยตั้ง: แบบ A ชื่อและสีของระบบ', [$data['look'], $data['name'], $data['color']], ['a', Site::webTitle(), Site::themeColor()]);
ok('ยังไม่เคยตั้ง: แสดงครบทุกส่วน', [$data['categories'], $data['popular'], $data['help'], $data['links'], $data['heading']], [1, 1, 1, [], '']);
ok('เปิดเผยเฉพาะค่าของหน้าลูกค้า', array_diff(array_keys($data), ['look', 'color', 'links', 'name', 'heading', 'text', 'contact', 'categories', 'popular', 'help', 'logo', 'image']), []);

echo "--- สิทธิ์ ---\n";
ok('สมาชิกทั่วไปอ่านหน้าตั้งค่าไม่ได้', hd_call($settings, 'site', hd_request(2, 'GET'))['code'], 403);
ok('สมาชิกทั่วไปบันทึกไม่ได้', $save(2, $form)['code'], 403);
ok('สมาชิกทั่วไปลบรูปไม่ได้', hd_call($settings, 'removeSiteLogo', hd_request(2, 'POST'))['code'], 403);
ok('ยังไม่มีอะไรถูกบันทึก', empty($stored()['customer_site']), true);
$read = hd_call($settings, 'site', hd_request(3, 'GET'));
ok('ผู้มีสิทธิ์ตั้งค่าอ่านได้ ช่องชื่อและสีเติมค่าของระบบให้', [$read['code'], $read['data']['data']['site_name'], $read['data']['data']['site_color']], [200, Site::webTitle(), Site::themeColor()]);
$menus = json_encode(\Index\Menus\Controller::getMenus((object) ['id' => 2, 'status' => 0, 'permission' => []]));
ok('เมนูของสมาชิกทั่วไปไม่มีหน้าตั้งค่านี้', strpos($menus, 'site-settings'), false);

echo "--- บันทึก ---\n";
ok('ผู้มีสิทธิ์ตั้งค่าบันทึกได้', $save(3, $form)['success'], true);
$config = $stored();
ok('แบบ สี และข้อความ', [$config['customer_site']['look'], $config['customer_site']['color'], $config['customer_site']['name'], $config['customer_site']['heading']], ['b', '#0f766e', 'ร้าน & <b>ตัวอย่าง</b>', 'สวัสดี มีอะไรให้ช่วย']);
ok('ข้อมูลติดต่อเก็บการขึ้นบรรทัดใหม่', $config['customer_site']['contact'], "โทร 02-555-0100\nทุกวัน");
ok('ส่วนที่ไม่ได้ติ๊กถูกปิด', [$config['customer_site']['categories'], $config['customer_site']['popular'], $config['customer_site']['help']], [1, 0, 1]);
ok('ลิงก์ที่เว้นว่างถูกข้าม', $config['customer_site']['links'], [['text' => 'เว็บหลัก', 'url' => 'https://example.com/a?b=1'], ['text' => 'งาน', 'url' => '/helpdesk']]);
ok('ปุ่มแชตเป็นค่าเดียวกับหน้าตั้งค่าโมดูล', (int) $config['chat_enabled'], 1);
unset($form['chat_enabled']);
$save(3, ['site_name' => Site::webTitle(), 'site_color' => strtoupper(Site::themeColor())] + $form);
$config = $stored();
ok('ชื่อและสีเดียวกับระบบไม่ถูกเก็บ จึงเปลี่ยนตามระบบต่อไป', [$config['customer_site']['name'], $config['customer_site']['color'], (int) $config['chat_enabled']], ['', '', 0]);

$save(3, ['site_categories' => false, 'site_popular' => true, 'site_help' => 'false', 'chat_enabled' => true] + $form);
$config = $stored();
ok('สวิตช์ที่ส่งมาเป็น JSON (true/false)', [$config['customer_site']['categories'], $config['customer_site']['popular'], $config['customer_site']['help'], (int) $config['chat_enabled']], [0, 1, 0, 1]);

echo "--- ค่าที่ไม่รับ ---\n";
$before = $stored()['customer_site'];
foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,x', '//evil.example', '/\\evil.example', 'https:///evil', "https://a\nb", 'example.com', 'https://a"onclick=x'] as $url) {
    $result = $save(1, ['site_link_url1' => $url] + $form);
    ok('ไม่รับลิงก์ '.json_encode($url), [$result['success'], isset($result['errors']['site_link_url1'])], [false, true]);
}
ok('ลิงก์ไม่มีข้อความ', isset($save(1, ['site_link_text1' => ''] + $form)['errors']['site_link_text1']), true);
ok('ฟอร์มที่ผิดไม่เปลี่ยนค่าเดิม', $stored()['customer_site'], $before);
$save(1, ['site_look' => 'z', 'site_color' => 'red;}body{', 'site_heading' => str_repeat('ก', 500), 'site_name' => ['x']] + $form);
$config = $stored()['customer_site'];
ok('แบบและสีที่ไม่รู้จักใช้ค่าเริ่มต้น ข้อความยาวถูกตัด', [$config['look'], $config['color'], mb_strlen($config['heading']), $config['name']], ['a', '', 150, '']);

echo "--- อ่านค่าที่เสียหายจากไฟล์ ---\n";
$reflection = new ReflectionProperty(\Kotchasan\KBase::class, 'cfg');
$reflection->setAccessible(true);
$live = $reflection->getValue();
$live->customer_site = ['look' => 5, 'color' => 'url(x)', 'name' => ['a'], 'links' => [['text' => 'x', 'url' => 'javascript:1'], 'bad', ['text' => 'ok', 'url' => '/a']]];
$data = Site::publicData();
ok('ค่าเสียหายไม่ถูกส่งออก', [$data['look'], $data['color'], $data['name'], $data['links']], ['a', Site::themeColor(), Site::webTitle(), [['text' => 'ok', 'url' => '/a']]]);
$live->customer_site = 'broken';
ok('ไม่ใช่ array ก็ยังใช้งานได้', Site::publicData()['look'], 'a');

summary();
