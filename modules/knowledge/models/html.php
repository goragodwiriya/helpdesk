<?php
/**
 * @filesource modules/knowledge/models/html.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Knowledge\Html;

use Kotchasan\Text;

/**
 * เนื้อหาของบทความ (HTML จากตัวแก้ไขข้อความ) ทำความสะอาดที่เซิร์ฟเวอร์ก่อนบันทึก
 * และรูปภาพในบทความ เก็บที่ datas/knowledge/ ด้วยชื่อที่เดาไม่ได้
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * โฟลเดอร์รูปภาพ ภายใต้ datas/
     */
    const FOLDER = 'knowledge/';

    /**
     * ความกว้างสูงสุดของรูป (พิกเซล)
     */
    const IMAGE_WIDTH = 1200;

    /**
     * attribute ที่เก็บไว้ นอกนั้นตัดทิ้ง รวมถึง data-* ที่หน้าเว็บใช้สั่งงาน และ class id ที่ทำให้หน้าตาเพี้ยน
     */
    const ATTRIBUTES = ['href', 'src', 'alt', 'title', 'width', 'height', 'target', 'rel', 'colspan', 'rowspan', 'start', 'sandbox', 'allowfullscreen', 'style'];

    /**
     * คุณสมบัติของ style ที่เก็บไว้
     */
    const STYLES = '/^(color|background-color|text-align|font-weight|font-style|text-decoration|width|max-width|height|float|margin-left|margin-right|vertical-align|border|border-collapse|padding)$/';

    /**
     * ทำความสะอาด HTML ผลลัพธ์แสดงต่อสาธารณะได้
     *
     * @param string $html
     *
     * @return string
     */
    public static function clean($html)
    {
        $html = Text::cleanHtml((string) $html);
        if ($html === '') {
            return '';
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>'.$html.'</body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body) {
            return '';
        }
        foreach (iterator_to_array($body->getElementsByTagName('*')) as $node) {
            foreach (iterator_to_array($node->attributes) as $attribute) {
                if (!in_array(strtolower($attribute->nodeName), self::ATTRIBUTES, true)) {
                    $node->removeAttributeNode($attribute);
                }
            }
            if ($node->hasAttribute('style')) {
                $style = self::style($node->getAttribute('style'));
                if ($style === '') {
                    $node->removeAttribute('style');
                } else {
                    $node->setAttribute('style', $style);
                }
            }
            if (strtolower($node->nodeName) === 'img') {
                $src = self::source($node->getAttribute('src'));
                if ($src === '') {
                    $node->parentNode->removeChild($node);
                } else {
                    $node->setAttribute('src', $src);
                    $node->setAttribute('loading', 'lazy');
                }
            }
        }
        $result = '';
        foreach ($body->childNodes as $child) {
            $result .= $doc->saveHTML($child);
        }

        return trim($result);
    }

    /**
     * @param string $style
     *
     * @return string
     */
    private static function style($style)
    {
        $result = [];
        foreach (explode(';', $style) as $item) {
            $parts = explode(':', $item, 2);
            if (count($parts) === 2 && preg_match(self::STYLES, strtolower(trim($parts[0]))) && preg_match('/^[a-z0-9#%.,()\s-]{1,80}$/i', trim($parts[1])) && stripos($parts[1], 'url') === false) {
                $result[] = strtolower(trim($parts[0])).': '.trim($parts[1]);
            }
        }

        return implode('; ', $result);
    }

    /**
     * ที่อยู่ของรูป รูปที่วางมาทั้งไฟล์ (data:) ถูกบันทึกเป็นไฟล์ รูปของเว็บนี้เก็บแบบสัมพัทธ์
     *
     * @param string $src
     *
     * @return string ค่าว่าง = ใช้ไม่ได้
     */
    private static function source($src)
    {
        $src = trim($src);
        if (stripos($src, 'data:') === 0) {
            if (!preg_match('#^data:image/[a-z+.-]+;base64,(.+)$#is', $src, $match)) {
                return '';
            }

            return self::store((string) base64_decode((string) preg_replace('/\s+/', '', $match[1])));
        }
        // ย้ายโดเมนแล้วรูปต้องยังอยู่
        foreach ([WEB_URL, \Gcms\Api::siteUrl()] as $url) {
            if (strpos($src, $url.DATA_FOLDER.self::FOLDER) === 0) {
                return substr($src, strlen($url));
            }
        }

        return $src;
    }

    /**
     * บันทึกรูป คืนค่าที่อยู่แบบสัมพัทธ์ ค่าว่างถ้าไม่ใช่รูป
     *
     * @param string $data
     *
     * @return string
     */
    public static function store($data)
    {
        $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
        $info = $data === '' ? false : @getimagesizefromstring($data);
        // รูปที่คลายออกมาใหญ่ผิดปกติทำให้หน่วยความจำหมด
        if (!$info || !isset($types[$info[2]]) || $info[0] * $info[1] > 50000000) {
            return '';
        }
        $dir = ROOT_PATH.DATA_FOLDER.self::FOLDER;
        $tmp = tempnam(sys_get_temp_dir(), 'kb');
        if ($tmp === false || !\Kotchasan\File::makeDirectory($dir)) {
            return '';
        }
        try {
            file_put_contents($tmp, $data);
            $file = new \Kotchasan\Http\UploadedFile($tmp, strlen($data), UPLOAD_ERR_OK, 'image.'.$types[$info[2]]);
            // วาดใหม่เสมอ ข้อมูลที่ซ่อนมากับไฟล์ (เช่น พิกัดของภาพถ่าย) จึงหายไป
            $image = $file->resizeImage(array_values($types), $dir, bin2hex(random_bytes(16)).self::$cfg->stored_img_type, min(self::IMAGE_WIDTH, $info[0]));

            return DATA_FOLDER.self::FOLDER.$image['name'];
        } catch (\Exception $e) {
            return '';
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * ชื่อไฟล์รูปของเว็บนี้ที่อยู่ในเนื้อหา
     *
     * @param string $html
     *
     * @return array
     */
    public static function images($html)
    {
        preg_match_all('#src="'.preg_quote(DATA_FOLDER.self::FOLDER, '#').'([0-9a-f]{32}\.[a-z]+)"#', (string) $html, $match);

        return array_values(array_unique($match[1]));
    }

    /**
     * HTML เป็นข้อความธรรมดาบรรทัดเดียว
     *
     * @param string $html
     *
     * @return string
     */
    public static function text($html)
    {
        $text = preg_replace('#<(br|/p|/div|/li|/h[1-6]|/td|/th|/tr|/blockquote|/pre)\b[^>]*>#i', ' ', (string) $html);

        return trim((string) preg_replace('/[\s\x{00a0}]+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
