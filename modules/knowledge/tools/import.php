<?php
/**
 * modules/knowledge/tools/import.php
 *
 * นำเข้าบทความทั้งชุดจากบรรทัดคำสั่ง ใช้เมื่อไฟล์ใหญ่กว่าที่เซิร์ฟเวอร์รับอัปโหลด
 *   php modules/knowledge/tools/import.php package.zip [--status=draft|public|members] [--overwrite]
 *
 * ปกติบทความใหม่เป็นฉบับร่าง เรียกผ่านเว็บไม่ได้
 */
// php ของบางโฮสต์เป็นแบบ cgi จึงดูจากคำขอ ไม่ใช่จาก PHP_SAPI
if (isset($_SERVER['REQUEST_METHOD']) || isset($_SERVER['REMOTE_ADDR'])) {
    http_response_code(404);
    exit;
}

$fail = function ($message) {
    fwrite(defined('STDERR') ? STDERR : fopen('php://stderr', 'w'), $message."\n");
    exit(1);
};
$file = '';
$status = 'draft';
$overwrite = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--overwrite') {
        $overwrite = true;
    } elseif (strpos($arg, '--status=') === 0) {
        $status = substr($arg, 9);
    } else {
        $file = (string) realpath($arg);
    }
}
$statuses = ['draft' => 0, 'public' => 1, 'members' => 2];
if ($file === '' || !is_file($file) || !isset($statuses[$status])) {
    $fail('php modules/knowledge/tools/import.php package.zip [--status=draft|public|members] [--overwrite]');
}

$root = dirname(__DIR__, 3);
chdir($root);
if (!is_file($root.'/settings/config.php')) {
    $fail('settings/config.php not found');
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0 && fileowner($root.'/datas') !== 0) {
    // รูปที่ root สร้าง เว็บลบไม่ได้
    $fail('do not run this as root, run it as the user that runs the website');
}

include $root.'/load.php';
Kotchasan::createWebApplication('Gcms\Config');
if (!\Knowledge\Import\Model::ready()) {
    $fail('the database is not up to date, open /install/ first');
}
try {
    // ผู้เขียน = ผู้ดูแลระบบสูงสุด
    $result = \Knowledge\Import\Model::run($file, $statuses[$status], 1, $overwrite);
} catch (\InvalidArgumentException $e) {
    $fail($e->getMessage());
}
foreach (['added', 'updated', 'same', 'kept'] as $key) {
    echo $key, ': ', $result[$key], "\n";
}
foreach ($result['missing'] as $name) {
    echo 'missing: ', $name, "\n";
}
