<?php
/**
 * modules/helpdesk/cron.php
 *
 * อ่านกล่องเมลแล้วนำการตอบกลับของผู้แจ้งเข้า Ticket ตั้งให้ทำงานทุก 5 นาที
 *   *\/5 * * * * php /path/to/modules/helpdesk/cron.php
 * (คำสั่งของเว็บนี้อยู่ในหน้าตั้งค่าโมดูล) เรียกผ่านเว็บไม่ได้
 *
 * ปกติไม่แสดงอะไร cron จึงส่งอีเมลหาเจ้าของเครื่องเฉพาะเมื่อมีปัญหา · -v แสดงผลของรอบนี้
 */
// php ของบางโฮสต์เป็นแบบ cgi จึงดูจากคำขอ ไม่ใช่จาก PHP_SAPI
if (isset($_SERVER['REQUEST_METHOD']) || isset($_SERVER['REMOTE_ADDR'])) {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
chdir($root);
$fail = function ($message) {
    fwrite(defined('STDERR') ? STDERR : fopen('php://stderr', 'w'), 'helpdesk: '.$message."\n");
    exit(1);
};
if (!is_file($root.'/settings/config.php')) {
    $fail('settings/config.php not found');
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0 && fileowner($root.'/datas') !== 0) {
    // ไฟล์แนบที่ root สร้าง เว็บเปิดหรือลบไม่ได้
    $fail('do not run this as root, add it to the crontab of the user that runs the website');
}

include $root.'/load.php';
Kotchasan::createWebApplication('Gcms\Config');
$cfg = \Kotchasan\Config::create();
if (!empty($cfg->demo_mode) || !\Helpdesk\Inbound\Model::enabled()) {
    exit(0);
}

// รอบก่อนยังไม่จบ
$lock = fopen(\Helpdesk\Inbound\Model::lockFile(), 'c');
if (!$lock) {
    $fail('cannot write to the datas folder');
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}
// รูปจากมือถือใช้หน่วยความจำมากตอนย่อขนาด
$limit = ini_get('memory_limit');
if ($limit !== '-1' && helpdeskBytes($limit) < 536870912) {
    @ini_set('memory_limit', '512M');
}
@set_time_limit(600);

// ผลของรอบล่าสุด หน้าตั้งค่าอ่านจากไฟล์นี้ (ว่าง = สำเร็จ)
$report = function ($message) use ($lock) {
    ftruncate($lock, 0);
    rewind($lock);
    fwrite($lock, $message);
    fflush($lock);
    touch(\Helpdesk\Inbound\Model::lockFile());
};
try {
    $counts = \Helpdesk\Inbound\Model::run();
    $report('');
} catch (\Throwable $e) {
    // ข้อผิดพลาดของกล่องเมลเขียนไว้ให้ผู้ดูแลอ่าน อย่างอื่นอาจมีรายละเอียดของฐานข้อมูล
    $report(get_class($e) === 'RuntimeException' ? $e->getMessage() : \Kotchasan\Language::get('An error occurred, see the output of the cron job'));
    $fail($e->getMessage());
}
if (in_array('-v', $argv ?? [], true)) {
    foreach ($counts as $result => $count) {
        echo $result, ': ', $count, "\n";
    }
}

/**
 * แปลงค่าแบบ 128M เป็นไบต์
 *
 * @param string $value
 *
 * @return int
 */
function helpdeskBytes($value)
{
    $units = ['k' => 1024, 'm' => 1048576, 'g' => 1073741824];

    return (int) $value * ($units[strtolower(substr($value, -1))] ?? 1);
}
