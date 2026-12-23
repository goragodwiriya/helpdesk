<?php
/**
 * @filesource modules/site/models/settings.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Site\Settings;

use Gcms\Api as ApiController;
use Kotchasan\Language;
use Kotchasan\Text;

/**
 * หน้าตาของหน้าเว็บฝั่งลูกค้า เก็บใน config->customer_site
 *
 * ค่าว่างหมายถึงใช้ค่าเดียวกับระบบ (ชื่อเว็บ สีหลักของธีม และข้อความตามภาษาของผู้อ่าน)
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * แบบของหน้าเว็บ
     */
    const LOOKS = ['a', 'b'];

    /**
     * ส่วนที่เลือกแสดงในหน้าแรกได้
     */
    const SECTIONS = ['categories', 'popular', 'help'];

    /**
     * จำนวนลิงก์ในเมนูที่เพิ่มเองได้
     */
    const LINKS = 4;

    /**
     * ข้อความและความยาวสูงสุด
     */
    const TEXTS = ['name' => 100, 'heading' => 150, 'text' => 300, 'contact' => 500];

    /**
     * ค่าที่บันทึกไว้ ครบทุกคีย์เสมอ
     *
     * @return array
     */
    public static function get()
    {
        $saved = isset(self::$cfg->customer_site) && is_array(self::$cfg->customer_site) ? self::$cfg->customer_site : [];
        $result = [
            'look' => in_array($saved['look'] ?? '', self::LOOKS, true) ? $saved['look'] : self::LOOKS[0],
            'color' => self::hex($saved['color'] ?? ''),
            'links' => []
        ];
        foreach (self::TEXTS as $key => $length) {
            $result[$key] = is_string($saved[$key] ?? null) ? $saved[$key] : '';
        }
        foreach (self::SECTIONS as $key) {
            $result[$key] = (int) ($saved[$key] ?? 1) === 1 ? 1 : 0;
        }
        foreach (is_array($saved['links'] ?? null) ? $saved['links'] : [] as $link) {
            if (is_array($link) && ($link['text'] ?? '') !== '' && self::link($link['url'] ?? '') !== '') {
                $result['links'][] = ['text' => (string) $link['text'], 'url' => self::link($link['url'])];
            }
        }

        return $result;
    }

    /**
     * ค่าที่หน้าเว็บใช้ เปิดเผยได้ทุกค่า
     *
     * @return array
     */
    public static function publicData()
    {
        $result = self::get();
        if ($result['name'] === '') {
            $result['name'] = self::webTitle();
        }
        if ($result['color'] === '') {
            $result['color'] = self::themeColor();
        }
        $result['logo'] = self::image('site_logo') ?: self::image('logo');
        $result['image'] = self::image('site_image');

        return $result;
    }

    /**
     * ตรวจค่าจากฟอร์มแล้วใส่ลงใน $config
     *
     * @param array $body
     * @param object $config
     *
     * @return array ข้อผิดพลาด
     */
    public static function apply(array $body, $config)
    {
        $errors = [];
        $string = function ($key) use ($body) {
            return is_string($body[$key] ?? null) ? $body[$key] : '';
        };
        $look = $string('site_look');
        $color = self::hex($string('site_color'));
        $result = [
            'look' => in_array($look, self::LOOKS, true) ? $look : self::LOOKS[0],
            // สีเดียวกับธีมไม่ต้องเก็บ จะได้เปลี่ยนตามธีมต่อไป
            'color' => $color === self::themeColor() ? '' : $color,
            'links' => []
        ];
        foreach (self::TEXTS as $key => $length) {
            $result[$key] = self::plain($string('site_'.$key), $length, $key === 'contact');
        }
        if ($result['name'] === self::webTitle()) {
            $result['name'] = '';
        }
        foreach (self::SECTIONS as $key) {
            // ฟอร์มที่ไม่มีไฟล์ส่งเป็น JSON (true/false) ฟอร์มที่มีไฟล์ส่งเป็นข้อความ
            $result[$key] = in_array($body['site_'.$key] ?? '', [true, 1, '1', 'true', 'on'], true) ? 1 : 0;
        }
        for ($i = 1; $i <= self::LINKS; $i++) {
            $text = self::plain($string('site_link_text'.$i), 50);
            $url = trim($string('site_link_url'.$i));
            if ($text === '' && $url === '') {
                continue;
            }
            if ($text === '') {
                $errors['site_link_text'.$i] = 'Please fill in';
            } elseif (self::link($url) === '') {
                $errors['site_link_url'.$i] = Language::get('Enter an address that starts with https:// or /');
            } else {
                $result['links'][] = ['text' => $text, 'url' => self::link($url)];
            }
        }
        if (empty($errors)) {
            $config->customer_site = $result;
        }

        return $errors;
    }

    /**
     * สีหลักของธีม
     *
     * @return string
     */
    public static function themeColor()
    {
        return self::hex(self::$cfg->theme['--color-primary'] ?? '') ?: '#4361ee';
    }

    /**
     * ชื่อเว็บเป็นข้อความล้วน
     *
     * @return string
     */
    public static function webTitle()
    {
        return Text::plainText((string) self::$cfg->web_title);
    }

    /**
     * สีเป็น #rrggbb หน้าเว็บคำนวณสีตัวอักษรจากค่านี้ รูปแบบอื่นคืนค่าว่าง
     *
     * @param mixed $color
     *
     * @return string
     */
    private static function hex($color)
    {
        $color = is_string($color) ? strtolower(trim($color)) : '';
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $color, $match)) {
            return '#'.$match[1].$match[1].$match[2].$match[2].$match[3].$match[3];
        }

        return preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : '';
    }

    /**
     * URL ของลิงก์ในเมนู รับเฉพาะ http(s) และที่อยู่ในเว็บนี้ อย่างอื่นคืนค่าว่าง
     *
     * @param mixed $url
     *
     * @return string
     */
    private static function link($url)
    {
        if (!is_string($url) || strlen($url) > 500 || preg_match('/[\x00-\x20\x7f"\'<>\\\\]/', $url)) {
            return '';
        }

        return preg_match('#^(https?://[^/]|/(?!/))#i', $url) ? $url : '';
    }

    /**
     * ข้อความล้วน ไม่มีอักขระควบคุม
     *
     * @param string $value
     * @param int $length
     * @param bool $multiline
     *
     * @return string
     */
    private static function plain($value, $length, $multiline = false)
    {
        $value = mb_convert_encoding(str_replace(["\r\n", "\r"], "\n", $value), 'UTF-8', 'UTF-8');
        $value = preg_replace($multiline ? '/[^\P{Cc}\n]+/u' : '/\p{Cc}+/u', ' ', $value);

        return trim(mb_substr(trim((string) $value), 0, $length));
    }

    /**
     * URL ของรูปที่อัปโหลดไว้ ไม่มีรูปคืนค่าว่าง
     *
     * @param string $item
     *
     * @return string
     */
    private static function image($item)
    {
        $file = ApiController::storedImage('images/'.$item);

        return $file === null ? '' : WEB_URL.DATA_FOLDER.$file.'?'.filemtime(ROOT_PATH.DATA_FOLDER.$file);
    }
}
