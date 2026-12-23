<?php
/**
 * @filesource modules/helpdesk/models/mime.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Helpdesk\Mime;

/**
 * แยกส่วนของอีเมล (หัว ข้อความ ไฟล์แนบ) ผลลัพธ์เป็น UTF-8 เสมอ
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model
{
    /**
     * จำนวนชั้นและจำนวนส่วนสูงสุดที่ยอมแยก
     */
    const MAX_DEPTH = 10;
    const MAX_PARTS = 100;

    /**
     * หัวของอีเมล [ชื่อตัวเล็ก => [ค่า, ...]] ค่ายังไม่ถอดรหัส
     *
     * @var array
     */
    public $headers = [];

    /**
     * ข้อความของอีเมล
     *
     * @var string
     */
    public $text = '';

    /**
     * ไฟล์แนบ [['name' => .., 'data' => .., 'inline' => bool], ...]
     *
     * @var array
     */
    public $files = [];

    /**
     * @var int
     */
    private $parts = 0;

    /**
     * @param string $raw อีเมลทั้งฉบับ หรือเฉพาะส่วนหัว
     */
    public function __construct($raw)
    {
        list($this->headers, $body) = self::split($raw);
        $this->text = trim($this->walk($this->headers, $body, 0));
    }

    /**
     * ค่าของหัวตัวแรก (ยังไม่ถอดรหัส)
     *
     * @param string $name
     *
     * @return string
     */
    public function header($name)
    {
        return $this->headers[$name][0] ?? '';
    }

    /**
     * หัวเรื่องที่ถอดรหัสแล้ว
     *
     * @return string
     */
    public function subject()
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::decode($this->header('subject'))));
    }

    /**
     * ผู้ส่ง คืนค่า [อีเมล, ชื่อ] อีเมลเป็นค่าว่างถ้าหัว From ผิดรูปแบบหรือมีมากกว่าหนึ่งที่อยู่
     * (โปรแกรมอีเมลแต่ละตัวเลือกแสดงไม่เหมือนกัน จึงเชื่อไม่ได้)
     *
     * @return array
     */
    public function from()
    {
        $values = $this->headers['from'] ?? [];
        if (count($values) !== 1) {
            return ['', ''];
        }
        $value = trim($values[0]);
        // ตัดชื่อที่อยู่ในเครื่องหมายคำพูดก่อน ในชื่อมี < > หรือ , ได้
        $plain = trim((string) preg_replace('/"(?:\\\\.|[^"\\\\])*"/s', '', $value));
        if (preg_match('/^([^<>]*)<([^<>\s,;]+)>\s*(\([^()<>]*\))?$/', $plain, $match) && strpos($match[1], ',') === false) {
            $email = $match[2];
            $name = trim(substr($value, 0, (int) strrpos($value, '<')));
            $name = self::decode(stripslashes(trim($name, '" ')));
        } elseif (preg_match('/^([^\s<>,;()]+)\s*(?:\(([^()<>]*)\))?$/', $plain, $match) && $plain === $value) {
            $email = $match[1];
            $name = self::decode($match[2] ?? '');
        } else {
            return ['', ''];
        }

        return [
            strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : '',
            trim((string) preg_replace('/[\x00-\x1f\x7f<>"]+/', ' ', $name))
        ];
    }

    /**
     * แยกหัวกับเนื้อหา
     *
     * @param string $raw
     *
     * @return array [headers, body]
     */
    private static function split($raw)
    {
        if (preg_match('/\r?\n\r?\n/', $raw, $match, PREG_OFFSET_CAPTURE)) {
            $head = substr($raw, 0, $match[0][1]);
            $body = (string) substr($raw, $match[0][1] + strlen($match[0][0]));
        } else {
            $head = $raw;
            $body = '';
        }
        if (preg_match('/^\r?\n/', $raw, $match)) {
            // ส่วนที่ไม่มีหัวเลย
            return [[], (string) substr($raw, strlen($match[0]))];
        }
        $headers = [];
        $head = (string) preg_replace('/\r?\n[ \t]+/', ' ', substr($head, 0, 262144));
        foreach (preg_split('/\r?\n/', $head) as $line) {
            if (preg_match('/^([!-9;-~]+)[ \t]*:(.*)$/s', $line, $match)) {
                $headers[strtolower($match[1])][] = trim($match[2]);
            }
        }

        return [$headers, $body];
    }

    /**
     * อ่านแต่ละส่วนของอีเมล คืนค่าข้อความ และเก็บไฟล์แนบ
     *
     * @param array $headers
     * @param string $body
     * @param int $depth
     *
     * @return string
     */
    private function walk(array $headers, $body, $depth)
    {
        if (++$this->parts > self::MAX_PARTS || $depth > self::MAX_DEPTH) {
            return '';
        }
        list($type, $params) = self::parameters($headers['content-type'][0] ?? 'text/plain');
        $type = strpos($type, '/') === false ? 'text/plain' : $type;

        if (strncmp($type, 'multipart/', 10) === 0 && isset($params['boundary']) && $params['boundary'] !== '') {
            return $this->multipart($type, $params['boundary'], $body, $depth);
        }

        list($disposition, $attributes) = self::parameters($headers['content-disposition'][0] ?? '');
        $name = self::decode($attributes['filename'] ?? ($params['name'] ?? ''));
        $isText = $type === 'text/plain' || $type === 'text/html';
        $encoding = strtolower(trim($headers['content-transfer-encoding'][0] ?? ''));
        if ($encoding === 'base64') {
            $body = (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]+/', '', $body));
        } elseif ($encoding === 'quoted-printable') {
            $body = quoted_printable_decode($body);
        }

        if ($isText && $disposition !== 'attachment' && $name === '') {
            $text = str_replace(["\r\n", "\r"], "\n", self::toUtf8($body, $params['charset'] ?? ''));
            if ($type === 'text/html') {
                return self::htmlToText($text);
            }
            if (strtolower($params['format'] ?? '') === 'flowed') {
                // ต่อบรรทัดที่โปรแกรมอีเมลตัดไว้ ยกเว้นบรรทัดคั่นลายเซ็น "-- "
                $text = (string) preg_replace('/(?<!\n--) \n(?!>)/', strtolower($params['delsp'] ?? '') === 'yes' ? '' : ' ', $text);
            }

            return $text;
        }

        if ($body !== '') {
            if ($name === '') {
                $name = 'attachment.'.preg_replace('/[^a-z0-9]+/', '', (string) substr($type, (int) strrpos($type, '/') + 1));
            }
            $this->files[] = [
                'name' => (string) preg_replace('/[\x00-\x1f\x7f\/\\\\]+/', '_', $name),
                'data' => $body,
                'inline' => $disposition !== 'attachment' && isset($headers['content-id'])
            ];
        }

        return '';
    }

    /**
     * @param string $type
     * @param string $boundary
     * @param string $body
     * @param int $depth
     *
     * @return string
     */
    private function multipart($type, $boundary, $body, $depth)
    {
        $pieces = preg_split('/(?:^|\r?\n)--'.preg_quote($boundary, '/').'(--)?[ \t]*(?=\r?\n|$)/', $body, self::MAX_PARTS + 2, PREG_SPLIT_DELIM_CAPTURE);
        // ตัวแรกคือข้อความนำ ไม่ใช่เนื้อหา · '--' คือจุดสิ้นสุด
        array_shift($pieces);
        $texts = [];
        foreach ($pieces as $piece) {
            if ($piece === '--') {
                break;
            }
            if ($piece === '') {
                continue;
            }
            list($headers, $content) = self::split((string) preg_replace('/^\r?\n/', '', $piece, 1));
            list($partType) = self::parameters($headers['content-type'][0] ?? 'text/plain');
            $text = trim($this->walk($headers, $content, $depth + 1));
            if ($text !== '') {
                if ($type === 'multipart/alternative') {
                    // เนื้อหาเดียวกันหลายรูปแบบ ใช้ข้อความธรรมดาก่อน
                    if ($partType === 'text/plain') {
                        array_unshift($texts, $text);
                    } else {
                        $texts[] = $text;
                    }
                } else {
                    $texts[] = $text;
                }
            }
        }

        return $type === 'multipart/alternative' ? ($texts[0] ?? '') : implode("\n\n", $texts);
    }

    /**
     * แยกค่าของหัวที่มีพารามิเตอร์ รองรับ filename*=, filename*0*= (RFC 2231)
     *
     * @param string $value
     *
     * @return array [ค่าหลักตัวเล็ก, [ชื่อ => ค่า]]
     */
    public static function parameters($value)
    {
        $main = strtolower(trim((string) strtok($value, ';')));
        $params = [];
        $pieces = [];
        preg_match_all('/;\s*([^\s=;]+)\s*=\s*("(?:\\\\.|[^"\\\\])*"|[^;]*)/s', $value, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $name = strtolower($match[1]);
            $item = trim($match[2]);
            if (strlen($item) > 1 && $item[0] === '"') {
                $item = stripslashes(substr($item, 1, -1));
            }
            if (preg_match('/^([^*]+)\*(?:(\d+)(\*)?)?$/', $name, $part)) {
                $encoded = !isset($part[2]) || $part[2] === '' || !empty($part[3]);
                $pieces[$part[1]][(int) ($part[2] ?? 0)] = [$item, $encoded];
            } elseif (!isset($params[$name])) {
                $params[$name] = $item;
            }
        }
        foreach ($pieces as $name => $items) {
            ksort($items);
            $charset = '';
            $text = '';
            foreach ($items as $i => $item) {
                if ($item[1]) {
                    if ($i === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $item[0], $match)) {
                        $charset = $match[1];
                        $item[0] = $match[2];
                    }
                    $item[0] = rawurldecode($item[0]);
                }
                $text .= $item[0];
            }
            $params[$name] = self::toUtf8($text, $charset);
        }

        return [$main, $params];
    }

    /**
     * ถอดรหัสคำในหัวของอีเมล (=?charset?B|Q?...?=)
     *
     * @param string $value
     *
     * @return string
     */
    public static function decode($value)
    {
        // ช่องว่างระหว่างคำที่เข้ารหัสติดกันไม่ใช่ส่วนของข้อความ
        $value = (string) preg_replace('/(\?=)\s+(?==\?[^?\s]+\?[bq]\?)/i', '$1', $value);
        // คำที่ใช้ charset เดียวกันต่อกันก่อนแปลง ตัวอักษรหนึ่งตัวถูกตัดคร่อมสองคำได้
        $result = preg_replace_callback('/(?:=\?[^?\s]+\?[bq]\?[^?]*\?=)+/i', function ($match) {
            preg_match_all('/=\?([^?\s*]+)(?:\*[^?\s]*)?\?([bq])\?([^?]*)\?=/i', $match[0], $words, PREG_SET_ORDER);
            $text = '';
            $bytes = '';
            $charset = '';
            foreach ($words as $word) {
                if (strcasecmp($word[1], $charset) !== 0) {
                    $text .= $bytes === '' ? '' : self::toUtf8($bytes, $charset);
                    $bytes = '';
                    $charset = $word[1];
                }
                $bytes .= strtolower($word[2]) === 'b'
                    ? (string) base64_decode($word[3])
                    : quoted_printable_decode(str_replace('_', '=20', $word[3]));
            }

            return $text.($bytes === '' ? '' : self::toUtf8($bytes, $charset));
        }, $value);

        return self::toUtf8((string) $result, '');
    }

    /**
     * แปลงข้อความเป็น UTF-8 ที่ถูกต้องเสมอ
     *
     * @param string $text
     * @param string $charset ค่าว่าง = ไม่ได้ระบุ
     *
     * @return string
     */
    public static function toUtf8($text, $charset)
    {
        $charset = strtolower(trim($charset, " \t\"'"));
        $unicode = in_array($charset, ['', 'utf-8', 'utf8', 'us-ascii', 'ascii'], true);
        if ($unicode && preg_match('//u', $text)) {
            return self::clean($text);
        }
        if (in_array($charset, ['tis-620', 'tis620', 'windows-874', 'cp874', 'ms874', 'x-windows-874', 'iso-8859-11', 'dos-874'], true)
            || ($unicode && $charset !== 'utf-8' && $charset !== 'utf8')) {
            // ไม่ระบุ charset และไม่ใช่ UTF-8 ในอีเมลไทยคือ TIS-620 (iconv บางระบบไม่มีชุดนี้ จึงแปลงเอง)
            return self::clean(self::fromThai($text));
        }
        if (!$unicode) {
            $converted = function_exists('iconv') && preg_match('/^[a-z0-9._:+-]{1,40}$/', $charset) ? @iconv($charset, 'UTF-8//IGNORE', $text) : false;
            if (is_string($converted) && $converted !== '') {
                return self::clean($converted);
            }
        }

        return self::clean(mb_convert_encoding($text, 'UTF-8', 'UTF-8'));
    }

    /**
     * @param string $text
     *
     * @return string
     */
    private static function fromThai($text)
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            for ($i = 0x80; $i <= 0xFF; $i++) {
                $map[chr($i)] = '';
            }
            for ($i = 0xA1; $i <= 0xFB; $i++) {
                if ($i <= 0xDA || $i >= 0xDF) {
                    // U+0E01 - U+0E5B
                    $map[chr($i)] = "\xE0".chr(0xB8 + (($i - 0xA0) >> 6)).chr(0x80 + (($i - 0xA0) & 0x3F));
                }
            }
            foreach ([0x80 => '€', 0x85 => '…', 0x91 => '‘', 0x92 => '’', 0x93 => '“', 0x94 => '”', 0x95 => '•', 0x96 => '–', 0x97 => '—', 0xA0 => ' '] as $i => $char) {
                $map[chr($i)] = $char;
            }
        }

        return strtr($text, $map);
    }

    /**
     * ลบอักขระควบคุม
     *
     * @param string $text
     *
     * @return string
     */
    private static function clean($text)
    {
        return (string) preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]+|\x{feff}/u', '', $text);
    }

    /**
     * แปลง HTML เป็นข้อความ ข้อความที่อ้างถึง (blockquote) ขึ้นต้นด้วย >
     *
     * @param string $html
     *
     * @return string
     */
    public static function htmlToText($html)
    {
        $html = (string) preg_replace('#<(style|script|head|title|template)\b[^>]*>.*?(</\1\s*>|$)#is', '', $html);
        $html = (string) preg_replace('#<!--.*?(-->|$)#s', '', $html);
        $html = (string) preg_replace('/\s+/u', ' ', $html);
        $html = (string) preg_replace('#<blockquote\b[^>]*>#i', "\n\x01\n", $html);
        $html = (string) preg_replace('#</blockquote\s*>#i', "\n\x02\n", $html);
        $html = (string) preg_replace('#<li\b[^>]*>#i', "\n- ", $html);
        $html = (string) preg_replace('#<(hr)\b[^>]*>#i', "\n____\n", $html);
        $html = (string) preg_replace('#<br\b[^>]*>|</(p|div|tr|h[1-6]|table|ul|ol|pre)\s*>|<(p|div|table|h[1-6]|pre)\b[^>]*>#i', "\n", $html);
        $html = (string) preg_replace('#</t[dh]\s*>#i', ' ', $html);
        $text = str_replace("\u{a0}", ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        $level = 0;
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line === "\x01") {
                $level++;
            } elseif ($line === "\x02") {
                $level = max(0, $level - 1);
            } else {
                $lines[] = ($level > 0 ? str_repeat('>', min($level, 5)).' ' : '').$line;
            }
        }

        return trim((string) preg_replace('/\n{3,}/', "\n\n", self::clean(implode("\n", $lines))));
    }
}
