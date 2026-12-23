<?php
/**
 * @filesource modules/helpdesk/models/attachment.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Helpdesk\Attachment;

use Kotchasan\File;
use Kotchasan\Http\Request;

/**
 * ไฟล์แนบของ Ticket — ที่เก็บ รายการ อัปโหลด ลบ และสิทธิ์ดาวน์โหลด
 *
 * ไฟล์อยู่ที่ datas/helpdesk-<รหัส 32 ตัว>/<helpdesk_status.id>/ และเปิดผ่าน
 * modules/download/download.php ซึ่งตรวจผู้ใช้และเรียก canDownload() ทุกครั้ง
 * ชื่อโฟลเดอร์จึงไม่เคยปรากฏใน URL และใช้ได้เหมือนกันทั้ง Apache และ nginx
 *
 * ไฟล์ของรุ่นก่อน (datas/helpdesk/) ถูกย้ายมาให้เองครั้งแรกที่มีผู้ใช้เปิดระบบ
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * โฟลเดอร์เดิม และชื่อ input ของฟอร์มแนบไฟล์
     */
    const NAME = 'helpdesk';

    /**
     * ชื่อโฟลเดอร์เก็บไฟล์ภายใต้ datas/ (ไม่มี / ปิดท้าย) พร้อมย้ายไฟล์จากโฟลเดอร์เดิมถ้ายังมี
     *
     * @return string
     */
    public static function folder()
    {
        $base = ROOT_PATH.DATA_FOLDER;
        $folders = [];
        foreach (glob($base.self::NAME.'-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (preg_match('/^'.self::NAME.'-[0-9a-f]{32}$/', basename($dir))) {
                $folders[] = basename($dir);
            }
        }
        $key = (string) (self::$cfg->password_key ?? '');
        if (!empty($folders)) {
            // ใช้โฟลเดอร์ที่มีอยู่ก่อนเสมอ เปลี่ยน password_key แล้วไฟล์เดิมต้องไม่หาย
            $folder = $folders[0];
        } elseif ($key !== '') {
            // คำขอที่มาพร้อมกันได้ชื่อเดียวกัน
            $folder = self::NAME.'-'.substr(hash_hmac('sha256', 'helpdesk attachments', $key), 0, 32);
        } else {
            $folder = self::NAME.'-'.bin2hex(random_bytes(16));
        }

        if (is_dir($base.self::NAME) && !self::migrate($base.self::NAME.'/', $base.$folder.'/')) {
            // ย้ายไม่ได้ (สิทธิ์ของโฟลเดอร์) ใช้ที่เดิมต่อ ไฟล์แนบต้องยังเปิดได้
            error_log('helpdesk: cannot move '.DATA_FOLDER.self::NAME.' to its new folder, check the permissions of '.DATA_FOLDER);
            $folder = self::NAME;
        }
        \Gcms\Api::protectFolder($folder);

        return $folder;
    }

    /**
     * ย้ายไฟล์จากโฟลเดอร์เดิม คืนค่า false ถ้ายังมีไฟล์ค้างอยู่ที่เดิม
     *
     * @param string $from
     * @param string $to
     *
     * @return bool
     */
    private static function migrate($from, $to)
    {
        if (!is_dir($to) && @rename($from, $to)) {
            return true;
        }
        clearstatcache();
        if (!is_dir($from)) {
            // อีกคำขอหนึ่งย้ายไปแล้ว
            return true;
        }
        if (!is_dir($to)) {
            return false;
        }
        // มีทั้งสองที่ (เช่น กู้ไฟล์สำรองกลับมา) ย้ายทีละโฟลเดอร์ ไม่ทับของที่มีอยู่แล้ว
        $done = true;
        foreach (array_diff(@scandir($from) ?: [], ['.', '..', '.htaccess']) as $name) {
            if (!file_exists($to.$name)) {
                $done = @rename($from.$name, $to.$name) && $done;
            } elseif (is_dir($from.$name) && is_dir($to.$name)) {
                foreach (array_diff(@scandir($from.$name) ?: [], ['.', '..']) as $file) {
                    if (!file_exists($to.$name.'/'.$file)) {
                        @rename($from.$name.'/'.$file, $to.$name.'/'.$file);
                    } elseif (is_file($from.$name.'/'.$file) && md5_file($from.$name.'/'.$file) === md5_file($to.$name.'/'.$file)) {
                        @unlink($from.$name.'/'.$file);
                    } else {
                        @rename($from.$name.'/'.$file, $to.$name.'/'.bin2hex(random_bytes(4)).$file);
                    }
                }
                $done = @rmdir($from.$name) && $done;
            } else {
                $done = false;
            }
        }
        if ($done) {
            @unlink($from.'.htaccess');
            @rmdir($from);
        }

        // ของที่ย้ายได้อยู่ที่ใหม่แล้ว ใช้ที่ใหม่เสมอ ไม่งั้นไฟล์ส่วนใหญ่จะหายไปจากหน้าจอ
        return true;
    }

    /**
     * โฟลเดอร์ไฟล์แนบของข้อความ (path เต็ม มี / ปิดท้าย)
     *
     * @param int $status_id
     *
     * @return string
     */
    public static function dir($status_id)
    {
        return ROOT_PATH.DATA_FOLDER.self::folder().'/'.((int) $status_id).'/';
    }

    /**
     * รายการไฟล์แนบของข้อความ url เป็นลิงก์ของผู้ใช้ที่ส่งคำขอนี้เท่านั้น
     *
     * @param int $status_id
     *
     * @return array
     */
    public static function files($status_id)
    {
        $status_id = (int) $status_id;
        $folder = self::folder();
        $result = [];
        foreach (\Download\Index\Controller::getAttachments($status_id, $folder, self::$cfg->helpdesk_img_typies) as $file) {
            $result[] = [
                'url' => \Download\Download\Controller::url(
                    ROOT_PATH.DATA_FOLDER.$folder.'/'.$status_id.'/'.$file['name'],
                    '',
                    // รูปเปิดดูในแท็บได้ ไฟล์อื่นดาวน์โหลดเสมอ
                    $file['is_image'] ? '' : $file['name'],
                    [self::class, $status_id]
                ),
                'name' => $file['name'],
                'icon' => $file['icon'],
                'ext' => $file['ext'],
                'is_image' => $file['is_image']
            ];
        }

        return $result;
    }

    /**
     * จำนวนไฟล์แนบของข้อความหลายรายการพร้อมกัน
     *
     * @param array $statusIds
     *
     * @return int
     */
    public static function count(array $statusIds)
    {
        static $folder = null;
        if ($folder === null || !is_dir(ROOT_PATH.DATA_FOLDER.$folder)) {
            $folder = self::folder();
        }
        $files = [];
        foreach ($statusIds as $status_id) {
            File::listFiles(ROOT_PATH.DATA_FOLDER.$folder.'/'.((int) $status_id).'/', $files);
        }

        return count($files);
    }

    /**
     * อัปโหลดไฟล์จาก input ชื่อ helpdesk
     *
     * @param array $errors ข้อผิดพลาด คีย์ helpdesk
     * @param Request $request
     * @param int $status_id
     *
     * @return void
     */
    public static function upload(array &$errors, Request $request, $status_id)
    {
        $folder = self::folder();
        // Download\Upload ใช้ชื่อโฟลเดอร์เป็นชื่อ input ด้วย
        $files = [];
        foreach ($request->getUploadedFiles() ?: [] as $name => $file) {
            if (preg_match('/^'.self::NAME.'(\[[0-9]{0,}\])?$/', (string) $name, $match)) {
                $files[$folder.($match[1] ?? '')] = $file;
            }
        }
        if (empty($files)) {
            return;
        }
        $ret = [];
        \Download\Upload\Model::execute($ret, $request->withUploadedFiles($files), (int) $status_id, $folder, self::$cfg->helpdesk_img_typies, 0, self::$cfg->helpdesk_w);
        \Gcms\Api::protectFolder($folder);
        if (!empty($ret)) {
            $errors[self::NAME] = reset($ret);
        }
    }

    /**
     * บันทึกไฟล์ที่ไม่ได้มาจากฟอร์ม (ไฟล์แนบของอีเมล) ใช้ชนิดและขนาดรูปเดียวกับการแนบในหน้าเว็บ
     *
     * @param int $status_id
     * @param string $name ชื่อไฟล์เดิม ใช้เฉพาะนามสกุล
     * @param string $data
     *
     * @return bool
     */
    public static function store($status_id, $name, $data)
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, array_map('strtolower', self::$cfg->helpdesk_img_typies), true)) {
            return false;
        }
        $isImage = in_array($ext, ['gif', 'jpeg', 'jpg', 'png', 'webp'], true);
        if ($isImage) {
            // รูปที่คลายออกมาใหญ่ผิดปกติทำให้หน่วยความจำหมด
            $info = @getimagesizefromstring($data);
            if (!$info || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 50000000) {
                return false;
            }
        }
        $dir = self::dir($status_id);
        if (!File::makeDirectory(dirname($dir).'/') || !File::makeDirectory($dir)) {
            return false;
        }
        $output = $isImage && self::$cfg->helpdesk_w > 0 ? self::$cfg->stored_img_type : '.'.$ext;
        $time = time();
        while (file_exists($dir.$time.$output)) {
            $time++;
        }
        if ($output === '.'.$ext && !$isImage) {
            return file_put_contents($dir.$time.$output, $data) === strlen($data);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'hd');
        if ($tmp === false) {
            return false;
        }
        try {
            if (file_put_contents($tmp, $data) !== strlen($data)) {
                return false;
            }
            $file = new \Kotchasan\Http\UploadedFile($tmp, strlen($data), UPLOAD_ERR_OK, 'file.'.$ext);

            return (bool) $file->resizeImage(self::$cfg->helpdesk_img_typies, $dir, $time.$output, (int) self::$cfg->helpdesk_w);
        } catch (\Exception $e) {
            return false;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * path ของไฟล์แนบทั้งหมดของข้อความ
     *
     * @param int $status_id
     *
     * @return array
     */
    public static function paths($status_id)
    {
        $files = [];
        File::listFiles(self::dir($status_id), $files);

        return $files;
    }

    /**
     * path ของไฟล์จากลิงก์ที่ files() ออกให้ ต้องเป็นไฟล์ของข้อความนี้เท่านั้น
     *
     * @param int $status_id
     * @param string $url
     *
     * @return string|null
     */
    public static function find($status_id, $url)
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (empty($query['id']) || !is_string($query['id'])) {
            return null;
        }
        try {
            $payload = json_decode((string) \Kotchasan\Password::decode($query['id'], self::$cfg->password_key, true), true);
        } catch (\Exception $e) {
            return null;
        }
        $file = is_array($payload) && !empty($payload['file']) ? (string) $payload['file'] : '';

        return $file !== '' && $file === self::dir($status_id).basename($file) && is_file($file) ? $file : null;
    }

    /**
     * ลบไฟล์แนบทั้งหมดของข้อความ
     *
     * @param int $status_id
     *
     * @return void
     */
    public static function remove($status_id)
    {
        if ((int) $status_id > 0) {
            File::removeDirectory(self::dir($status_id));
        }
    }

    /**
     * สิทธิ์ดาวน์โหลด (Download\Download\Controller เรียกทุกครั้ง)
     * เจ้าหน้าที่เปิดได้ทุกไฟล์ ผู้แจ้งเปิดได้เฉพาะ Ticket ของตัวเอง และไม่ใช่ข้อความภายใน
     *
     * @param object $login
     * @param int|string $status_id
     *
     * @return bool
     */
    public static function canDownload($login, $status_id)
    {
        $row = \Kotchasan\Model::createQuery()
            ->select('S.private', 'R.customer_id')
            ->from('helpdesk_status S')
            ->join('helpdesk R', [['R.id', 'S.helpdesk_id']], 'INNER')
            ->where([['S.id', (int) $status_id]])
            ->first();
        if (!$login || !$row) {
            return false;
        }
        if (\Gcms\Api::hasPermission($login, ['can_manage_helpdesk', 'helpdesk_agent'])) {
            return true;
        }

        return (int) $row->customer_id === (int) $login->id && empty($row->private);
    }
}
