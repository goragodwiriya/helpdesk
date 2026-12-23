<?php
/**
 * @filesource modules/knowledge/models/ticket.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Knowledge\Ticket;

use Kotchasan\Language;
use Kotchasan\Text;

/**
 * สร้างฉบับร่างของบทความจาก Ticket ที่ปิดแล้ว
 *
 * ข้อความของผู้แจ้งไม่ถูกใส่ในบทความ แสดงไว้ข้างแบบฟอร์มให้เจ้าหน้าที่อ่านประกอบเท่านั้น
 * คำตอบของเจ้าหน้าที่ถูกตัดชื่อ อีเมล และเบอร์โทรออก ข้อความภายในและไฟล์แนบไม่ถูกอ่าน
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * เครื่องหมายแทนข้อมูลที่ตัดออก
     */
    const REMOVED = '[…]';

    /**
     * อ่าน Ticket ที่ใช้สร้างบทความได้ (ปิดแล้ว)
     *
     * @param int $id
     *
     * @return object|null
     */
    public static function get($id)
    {
        $ticket = \Helpdesk\Detail\Model::get($id);

        return $ticket && (int) $ticket->status === (int) self::$cfg->helpdesk_closed_status ? $ticket : null;
    }

    /**
     * ฉบับร่างจาก Ticket
     *
     * @param object $ticket
     *
     * @return array topic, detail (HTML), reference [['is_agent' => .., 'text' => ..], ...]
     */
    public static function draft($ticket)
    {
        $private = self::personal($ticket);
        $reference = [['is_agent' => 0, 'text' => self::plain($ticket->detail)]];
        $answers = '';
        foreach (\Helpdesk\Detail\Model::replies($ticket, false) as $reply) {
            if (!empty($reply->private)) {
                continue;
            }
            $text = self::plain($reply->comment);
            $isAgent = (int) $reply->agent_id > 0;
            $reference[] = ['is_agent' => $isAgent ? 1 : 0, 'text' => $text];
            if ($isAgent) {
                foreach (preg_split('/\n\s*\n/', self::scrub($text, $private)) as $paragraph) {
                    if (trim($paragraph) !== '') {
                        $answers .= '<p>'.nl2br(htmlspecialchars(trim($paragraph), ENT_QUOTES, 'UTF-8'), false).'</p>';
                    }
                }
            }
        }

        return [
            'topic' => self::scrub(Text::plainText($ticket->subject), $private),
            'detail' => '<h2>'.Language::get('Problem').'</h2><p><br></p><h2>'.Language::get('Solution').'</h2>'.($answers === '' ? '<p><br></p>' : $answers),
            'reference' => $reference
        ];
    }

    /**
     * ข้อความใน Ticket เป็นข้อความธรรมดา ไม่มี BBCode
     *
     * @param string $text
     *
     * @return string
     */
    private static function plain($text)
    {
        $text = (string) preg_replace('#\[(img|youtube)\].*?\[/\1\]#is', '', Text::untextarea($text));

        return trim((string) preg_replace('#\[/?(i|dfn|b|strong|u|em|ins|del|sub|sup|small|big|color|size)(=[^\]]*)?\]#i', '', $text));
    }

    /**
     * ข้อมูลของผู้แจ้งที่ต้องไม่อยู่ในบทความ เรียงจากยาวไปสั้น
     *
     * @param object $ticket
     *
     * @return array
     */
    private static function personal($ticket)
    {
        $user = (int) $ticket->customer_id > 0 ? \Kotchasan\DB::create()->first('user', [['id', (int) $ticket->customer_id]]) : null;
        $values = [$ticket->customer ?? '', $ticket->guest_name ?? '', $ticket->guest_email ?? ''];
        foreach (['username', 'name', 'phone'] as $key) {
            $values[] = $user->{$key} ?? '';
        }
        foreach ($values as $value) {
            // ชื่อหรือนามสกุลอย่างเดียว
            foreach (preg_split('/\s+/u', (string) $value) as $part) {
                $values[] = (string) preg_replace('/^(นาย|นางสาว|นาง|น\.ส\.|คุณ|mr\.?|mrs\.?|ms\.?)/iu', '', $part);
            }
        }
        $values = array_filter(array_unique(array_map('trim', $values)), function ($value) {
            return mb_strlen($value) >= 3;
        });
        usort($values, function ($a, $b) {
            return strlen($b) - strlen($a);
        });

        return $values;
    }

    /**
     * ตัดข้อมูลส่วนตัวออก
     *
     * @param string $text
     * @param array $private
     *
     * @return string
     */
    private static function scrub($text, array $private)
    {
        $text = (string) preg_replace('/[^\s<>@,;:()]+@[^\s<>@,;:()]+\.[^\s<>@,;:()]+/u', self::REMOVED, $text);
        $text = (string) preg_replace('/(?<!\d)(\+66|0)[\s-]?\d([\s-]?\d){7,8}(?!\d)/', self::REMOVED, $text);
        foreach ($private as $value) {
            $text = (string) preg_replace('/'.preg_quote($value, '/').'/iu', self::REMOVED, $text);
        }

        return $text;
    }
}
