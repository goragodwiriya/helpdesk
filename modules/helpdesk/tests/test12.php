<?php
/**
 * คลังความรู้ (modules/knowledge): นำเข้าบทความทั้งชุดจากไฟล์ zip
 */
include getenv('HD_BOOT');

use Knowledge\Article\Model as Article;
use Knowledge\Html\Model as Html;
use Knowledge\Import\Model as Import;

$db = \Kotchasan\DB::create();
$folder = ROOT_PATH.DATA_FOLDER.Html::FOLDER;

/**
 * สร้างไฟล์ zip
 */
function im_zip(array $files, $manifest)
{
    $name = tempnam(sys_get_temp_dir(), 'imp');
    $zip = new ZipArchive();
    $zip->open($name, ZipArchive::OVERWRITE);
    $zip->addFromString('manifest.json', is_string($manifest) ? $manifest : json_encode($manifest));
    foreach ($files as $path => $data) {
        $zip->addFromString($path, $data);
    }
    $zip->close();

    return $name;
}

function im_manifest(array $articles, array $more = [])
{
    return $more + ['format' => 'helpdesk-knowledge', 'version' => 1, 'package' => 'demo', 'articles' => $articles];
}

function im_rows()
{
    $result = [];
    foreach (\Kotchasan\Model::createQuery()->select()->from('knowledge')->where([['import_key', 'LIKE', 'demo/%']])->fetchAll() as $row) {
        $result[substr($row->import_key, 5)] = $row;
    }

    return $result;
}

function im_error($file, $status = 1)
{
    try {
        Import::run($file, $status, 1);
    } catch (\InvalidArgumentException $e) {
        return $e->getMessage() !== '';
    }

    return false;
}

function im_picture($red)
{
    $image = imagecreatetruecolor(40, 30);
    imagefill($image, 0, 0, imagecolorallocate($image, $red, 90, 40));
    ob_start();
    imagepng($image);

    return ob_get_clean();
}

$counts = function (array $result) {
    return [$result['added'], $result['updated'], $result['same'], $result['kept'], count($result['missing'])];
};
$media = function () use ($folder) {
    return count(glob($folder.'*') ?: []);
};
foreach ([2 => ',helpdesk_agent,', 3 => ',can_manage_helpdesk,'] as $id => $permission) {
    $db->update('user', ['id', $id], ['status' => 0, 'permission' => $permission, 'active' => 1]);
}

echo "--- ปรับรุ่น ---\n";
ok('upgrade: the import is ready', Import::ready());

$video = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom".str_repeat('x', 200);
$articles = [
    ['key' => 'start', 'topic' => 'เริ่มต้นใช้งาน', 'category' => 'คู่มือเว็บไซต์', 'keywords' => 'login', 'file' => 'articles/start.html'],
    ['key' => 'menu', 'topic' => 'จัดเมนู', 'category' => 'คู่มือเว็บไซต์', 'file' => 'articles/menu.html'],
    ['key' => 'fix', 'topic' => 'แก้ปัญหาเบื้องต้น', 'category' => 'แก้ปัญหา', 'file' => 'articles/fix.html']
];
$files = [
    'articles/start.html' => '<h2>เข้าระบบ</h2><p>ดู <a href="article:menu">จัดเมนู</a></p><p><img src="images/a.png" alt="หน้าจอ"></p><video src="videos/a.mp4" poster="images/a.png" autoplay onplay="alert(1)"></video><script>alert(1)</script>',
    'articles/menu.html' => '<p>กลับไป <a href="article:start">เริ่มต้น</a> <a href="article:none">ไม่มี</a></p><p><img src="images/a.png"><img src="images/none.png"><img src="images/bad.png"></p>',
    'articles/fix.html' => '<p>เปิดเครื่องใหม่</p>',
    'images/a.png' => im_picture(200),
    'images/bad.png' => '<?php echo 1;',
    'videos/a.mp4' => $video
];

echo "--- นำเข้าครั้งแรก ---\n";
$before = $media();
$categories = count(\Helpdesk\Category\Model::all('knowledge'));
$zip = im_zip($files, im_manifest($articles));
$result = Import::run($zip, Article::PUBLISHED, 3);
ok('added 3, missing link and 2 files', $counts($result), [3, 0, 0, 0, 3]);
$rows = im_rows();
ok('first article has the highest id', $rows['start']->id > $rows['menu']->id && $rows['menu']->id > $rows['fix']->id);
ok('status and writer', [(int) $rows['start']->status, (int) $rows['start']->member_id], [1, 3]);
ok('a new category was added once, an existing one was used', [count(\Helpdesk\Category\Model::all('knowledge')) - $categories, $rows['start']->category === $rows['menu']->category, $rows['fix']->category], [1, true, '3']);
ok('links between articles', [strpos($rows['start']->detail, 'href="knowledge-article?id='.$rows['menu']->id.'"') !== false, strpos($rows['menu']->detail, 'href="knowledge-article?id='.$rows['start']->id.'"') !== false, strpos($rows['menu']->detail, 'article:')], [true, true, false]);
ok('script and events removed', preg_match('/script|alert|autoplay|onplay/', $rows['start']->detail), 0);
ok('video plays from this site only', preg_match('#<video src="datas/knowledge/[0-9a-f]{32}\.mp4" poster="datas/knowledge/[0-9a-f]{32}\.[a-z]+" controls[^>]*></video>#', $rows['start']->detail), 1);
ok('one picture shared by two articles and one video', $media() - $before, 2);
ok('unusable pictures removed', substr_count($rows['menu']->detail, '<img'), 1);
ok('found by search', array_column(\Knowledge\Search\Model::find('จัดเมนู', [1], 5, 0, '')[0], 'id')[0] ?? 0, (int) $rows['menu']->id);

$db->insert('category', ['type' => 'knowledge', 'category_id' => '10', 'language' => '', 'topic' => 'หมวดที่สิบ', 'color' => null, 'is_active' => 1]);
ok('category 10 comes after 9', array_keys(\Helpdesk\Category\Model::map('knowledge')), [1, 2, 3, 4, 10]);

echo "--- นำเข้าซ้ำ ---\n";
ok('nothing changed', $counts(Import::run($zip, Article::DRAFT, 1)), [0, 0, 3, 0, 0]);
ok('no new files', $media() - $before, 2);
// ผู้ดูแลเปลี่ยนสถานะ หมวดหมู่ และแก้บทความหนึ่งเรื่อง
$db->update('knowledge', ['id', $rows['menu']->id], ['status' => Article::MEMBERS, 'category' => '2']);
Article::store($rows['fix']->id, ['topic' => 'แก้ปัญหาเบื้องต้น', 'keywords' => '', 'detail' => '<p>แก้ในเว็บ</p>', 'category' => '3', 'status' => 1]);
$files2 = $files;
$files2['articles/menu.html'] = '<p>เมนูรุ่นใหม่ <img src="images/a.png"></p>';
$files2['articles/fix.html'] = '<p>รุ่นใหม่</p>';
$files2['images/a.png'] = im_picture(20);
$zip2 = im_zip($files2, im_manifest(array_merge($articles, [['key' => 'more', 'topic' => 'เรื่องใหม่', 'category' => 'คู่มือเว็บไซต์', 'file' => 'articles/fix.html']])));
ok('changed picture or text updates, edited here is kept, new is added', $counts(Import::run($zip2, Article::DRAFT, 1)), [1, 2, 0, 1, 0]);
$rows2 = im_rows();
ok('same id, status and category', [$rows2['menu']->id, (int) $rows2['menu']->status, $rows2['menu']->category], [$rows['menu']->id, 2, '2']);
ok('new text', [strpos($rows2['menu']->detail, 'เมนูรุ่นใหม่') !== false, strip_tags($rows2['fix']->detail), (int) $rows2['more']->status], [true, 'แก้ในเว็บ', 0]);
ok('files that are no longer used were deleted', $media() - $before, 2);
ok('overwrite', [$counts(Import::run($zip2, Article::DRAFT, 1, true)), strip_tags(im_rows()['fix']->detail)], [[0, 1, 3, 0, 0], 'รุ่นใหม่']);
foreach (im_rows() as $row) {
    Article::remove($row->id);
}
ok('deleting the articles deletes pictures and videos', $media() - $before, 0);

echo "--- หน่วยความจำ ---\n";
// เคยจองหน่วยความจำเท่าเพดานทุกไฟล์ (บทความละ 1 MB รูปละ 50 MB) ชุด 61 เรื่องจึงเกิน memory_limit 128M
$many = [];
$manyFiles = ['images/a.png' => im_picture(100), 'videos/a.mp4' => $video];
for ($i = 1; $i <= 80; $i++) {
    $many[] = ['key' => 'm'.$i, 'topic' => 'เรื่องที่ '.$i, 'category' => 'แก้ปัญหา', 'file' => 'articles/m'.$i.'.html'];
    $manyFiles['articles/m'.$i.'.html'] = '<p>เรื่องที่ '.$i.' <img src="images/a.png"></p><video src="videos/a.mp4"></video>';
}
$zip3 = im_zip($manyFiles, im_manifest($many));
memory_reset_peak_usage();
$start = memory_get_usage();
$result = Import::run($zip3, Article::DRAFT, 1);
ok('80 articles with a picture and a video use little memory', [$counts($result), memory_get_peak_usage() - $start < 16777216], [[80, 0, 0, 0, 0], true]);
foreach (im_rows() as $row) {
    Article::remove($row->id);
}

echo "--- ไฟล์ที่ไม่รับ ---\n";
$plain = tempnam(sys_get_temp_dir(), 'imp');
file_put_contents($plain, 'not a zip');
$one = [$articles[2]];
ok('not a zip', im_error($plain));
ok('no manifest', im_error(im_zip($files, '[]')));
ok('broken manifest', im_error(im_zip($files, '{')));
ok('another version', im_error(im_zip($files, im_manifest($one, ['version' => 9]))));
ok('bad package name', im_error(im_zip($files, im_manifest($one, ['package' => '../x']))));
ok('no articles', im_error(im_zip($files, im_manifest([]))));
ok('article file missing', im_error(im_zip([], im_manifest($one))));
ok('path outside the package', im_error(im_zip($files, im_manifest([['file' => '../../settings/config.php'] + $articles[2]]))));
ok('the same key twice', im_error(im_zip($files, im_manifest([$articles[2], $articles[2]]))));
ok('values that are not text', im_error(im_zip($files, im_manifest([['topic' => ['x']] + $articles[2], 'x']))));
ok('nothing was added', im_rows(), []);

echo "--- วิดีโอในหน้าเขียนบทความ ---\n";
ok('video from elsewhere removed', Html::clean('<p>a</p><video src="https://evil.example/a.mp4" controls></video><video><source src="x.mp4"></video><video src="datas/knowledge/../x.mp4"></video>'), '<p>a</p>');
$name = 'datas/knowledge/'.str_repeat('a', 32).'.mp4';
ok('own video kept when the article is saved again', Html::clean(Html::clean('<video src="'.WEB_URL.$name.'"></video>')), Html::clean('<video src="'.$name.'" controls></video>'));
ok('not a video', Html::storeVideo('<?php echo 1; ftyp'.str_repeat(' ', 50)), '');

echo "--- สิทธิ์ ---\n";
$controller = new \Knowledge\Import\Controller();
$post = function ($member, array $data = [], $path = null) use ($controller) {
    $_FILES = $path ? ['package' => ['name' => 'a.zip', 'type' => 'application/zip', 'tmp_name' => $path, 'error' => 0, 'size' => filesize($path)]] : [];

    return hd_call($controller, 'save', hd_request($member, 'POST', $data + ['status' => 1]));
};
ok('form: a manager only', [hd_call($controller, 'get', hd_request(3))['success'], hd_call($controller, 'get', hd_request(2))['success'], hd_call($controller, 'get', hd_request(4))['success']], [true, false, false]);
ok('import: an agent and a customer cannot', [$post(2, [], $zip)['success'], $post(4, [], $zip)['success'], im_rows()], [false, false, []]);
ok('import: a file is required', isset($post(3)['errors']['package']));
ok('import: unknown status', isset($post(3, ['status' => 7], $zip)['errors']['status']));
$cfg->knowledge_ready = 1;
ok('before the upgrade: refused', [Import::ready(), $post(3, [], $zip)['success']], [false, false]);

array_map('unlink', [$zip, $zip2, $zip3, $plain]);
summary();
