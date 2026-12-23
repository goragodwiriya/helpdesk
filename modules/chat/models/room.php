<?php
/**
 * @filesource modules/chat/models/room.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Chat\Room;

use Kotchasan\Database\Sql;

/**
 * ห้องแชตและข้อความ
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * สถานะของห้อง: ตอบอัตโนมัติ, รอเจ้าหน้าที่, กำลังคุยกับเจ้าหน้าที่, จบแล้ว
     */
    const BOT = 0;
    const WAITING = 1;
    const TALKING = 2;
    const CLOSED = 3;

    /**
     * ผู้ส่งข้อความ
     */
    const CUSTOMER = 0;
    const SYSTEM = 1;
    const AGENT = 2;

    /**
     * ความยาวสูงสุดของข้อความ
     */
    const MAX_TEXT = 2000;

    /**
     * จำนวนที่ยอมรับ ต่อห้องใน 1 นาที และต่อที่อยู่ IP ใน 1 ชั่วโมง
     */
    const MESSAGES_PER_MINUTE = 15;
    const ROOMS_PER_HOUR = 30;
    const REQUESTS_PER_HOUR = 10;

    /**
     * ห้องที่ไม่ได้ส่งต่อเจ้าหน้าที่ถูกลบเมื่อไม่มีข้อความใหม่เกินจำนวนวันนี้
     */
    const KEEP_DAYS = 30;

    /**
     * ฐานข้อมูลปรับรุ่นแล้ว
     *
     * @return bool
     */
    public static function ready()
    {
        return isset(self::$cfg->chat_enabled);
    }

    /**
     * เปิดใช้แชตอยู่
     *
     * @return bool
     */
    public static function enabled()
    {
        return self::ready() && (int) self::$cfg->chat_enabled === 1;
    }

    /**
     * เป็นเจ้าหน้าที่ของศูนย์ช่วยเหลือ
     *
     * @param object|null $login
     *
     * @return bool
     */
    public static function isStaff($login)
    {
        return $login && \Gcms\Api::hasPermission($login, ['can_manage_helpdesk', 'helpdesk_agent']);
    }

    /**
     * ห้องของรหัสลับที่อยู่ในคุกกี้ของผู้ใช้ ฐานข้อมูลเก็บเฉพาะค่าแฮช
     * ห้องของสมาชิกเปิดได้เมื่อเข้าระบบเป็นสมาชิกคนนั้นเท่านั้น
     *
     * @param string $token
     * @param object|null $login
     *
     * @return object|null
     */
    public static function byToken($token, $login)
    {
        if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }
        $room = self::first([['token', hash('sha256', $token)]]);
        if (!$room) {
            return null;
        }
        if ((int) $room->member_id > 0) {
            return $login && (int) $login->id === (int) $room->member_id ? $room : null;
        }
        if ($login && !self::isStaff($login)) {
            // เริ่มคุยก่อนแล้วจึงเข้าระบบ
            \Kotchasan\DB::create()->update('chat', [['id', (int) $room->id], ['member_id', 0]], ['member_id' => (int) $login->id]);

            return self::get($room->id);
        }

        return $room;
    }

    /**
     * @param int $id
     *
     * @return object|null
     */
    public static function get($id)
    {
        return (int) $id > 0 ? self::first([['id', (int) $id]]) : null;
    }

    /**
     * @param array $where
     *
     * @return object|null
     */
    private static function first(array $where)
    {
        $room = \Kotchasan\Model::createQuery()->select()->from('chat')->where($where)->first();

        return $room ?: null;
    }

    /**
     * เปิดห้องใหม่
     *
     * @param object|null $login
     * @param string $ip
     *
     * @return array [ห้อง, รหัสลับ] ห้องเป็น null เมื่อเปิดมากเกินไป
     */
    public static function create($login, $ip)
    {
        $visitor = self::visitor($ip);
        if (self::count('chat', [['visitor', $visitor], ['created_at', '>', self::ago(3600)]]) >= self::ROOMS_PER_HOUR) {
            return [null, ''];
        }
        if (random_int(1, 50) === 1) {
            self::purge();
        }
        $token = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');
        $id = \Kotchasan\DB::create()->insert('chat', [
            'token' => hash('sha256', $token),
            'member_id' => $login ? (int) $login->id : 0,
            'name' => '',
            'email' => '',
            'status' => self::BOT,
            'agent_id' => 0,
            'helpdesk_id' => 0,
            'visitor' => $visitor,
            'customer_last_id' => 0,
            'agent_read_id' => 0,
            'seen_at' => $now,
            'created_at' => $now,
            'updated_at' => $now
        ]);

        return [self::get($id), $token];
    }

    /**
     * ลบห้องเก่าที่ไม่ได้ส่งต่อเจ้าหน้าที่
     */
    public static function purge()
    {
        $rows = \Kotchasan\Model::createQuery()
            ->select('id')
            ->from('chat')
            ->where([['status', self::BOT], ['updated_at', '<', self::ago(self::KEEP_DAYS * 86400)]])
            ->limit(200)
            ->fetchAll();
        $ids = array_map(function ($row) {
            return (int) $row->id;
        }, $rows);
        if (!empty($ids)) {
            $db = \Kotchasan\DB::create();
            $db->delete('chat_message', [['chat_id', $ids]], 0);
            $db->delete('chat', [['id', $ids]], 0);
        }
    }

    /**
     * ค่าแทนที่อยู่ IP ใช้นับจำนวนเท่านั้น
     *
     * @param string $ip
     *
     * @return string
     */
    public static function visitor($ip)
    {
        return substr(hash_hmac('sha256', 'chat|'.$ip, (string) (self::$cfg->password_key ?? '')), 0, 32);
    }

    /**
     * ส่งข้อความในห้องนี้ถี่เกินไป
     *
     * @param int $id
     *
     * @return bool
     */
    public static function tooFast($id)
    {
        return self::count('chat_message', [['chat_id', (int) $id], ['sender', self::CUSTOMER], ['created_at', '>', self::ago(60)]]) >= self::MESSAGES_PER_MINUTE;
    }

    /**
     * เพิ่มข้อความ
     *
     * @param int $id
     * @param int $sender
     * @param string $text
     * @param int $agent_id
     * @param array $data
     *
     * @return int
     */
    public static function add($id, $sender, $text, $agent_id = 0, array $data = [])
    {
        $db = \Kotchasan\DB::create();
        $now = date('Y-m-d H:i:s');
        $message_id = (int) $db->insert('chat_message', [
            'chat_id' => (int) $id,
            'sender' => (int) $sender,
            'agent_id' => (int) $agent_id,
            'text' => $text,
            'data' => empty($data) ? '' : json_encode($data, JSON_UNESCAPED_UNICODE),
            'created_at' => $now
        ]);
        $save = ['updated_at' => $now];
        if ($sender === self::CUSTOMER) {
            $save['customer_last_id'] = $message_id;
        }
        $db->update('chat', [['id', (int) $id]], $save);

        return $message_id;
    }

    /**
     * ข้อความหลังจากลำดับที่ระบุ
     *
     * @param int $id
     * @param int $after
     *
     * @return array
     */
    public static function messages($id, $after = 0)
    {
        $rows = \Kotchasan\Model::createQuery()
            ->select('M.id', 'M.sender', 'M.text', 'M.data', 'M.created_at', 'U.name')
            ->from('chat_message M')
            ->join('user U', [['U.id', 'M.agent_id']], 'LEFT')
            ->where([['M.chat_id', (int) $id], ['M.id', '>', max(0, (int) $after)]])
            ->orderBy('M.id', 'DESC')
            ->limit(200)
            ->fetchAll();
        $result = [];
        foreach (array_reverse($rows) as $row) {
            $data = $row->data === '' ? null : json_decode($row->data, true);
            $result[] = [
                'id' => (int) $row->id,
                'sender' => (int) $row->sender,
                'name' => (int) $row->sender === self::AGENT ? (string) $row->name : '',
                'text' => (string) $row->text,
                'articles' => isset($data['articles']) && is_array($data['articles']) ? $data['articles'] : [],
                'handoff' => empty($data['handoff']) ? 0 : 1,
                'ai' => empty($data['ai']) ? 0 : 1,
                'created_at' => $row->created_at
            ];
        }

        return $result;
    }

    /**
     * ข้อความล่าสุดของลูกค้า
     *
     * @param object $room
     *
     * @return string
     */
    public static function question($room)
    {
        $row = (int) $room->customer_last_id === 0 ? null : \Kotchasan\Model::createQuery()
            ->select('text')
            ->from('chat_message')
            ->where([['id', (int) $room->customer_last_id]])
            ->first();

        return $row ? (string) $row->text : '';
    }

    /**
     * เปลี่ยนสถานะเฉพาะเมื่อยังเป็นสถานะเดิม สองคนกดพร้อมกันจึงสำเร็จเพียงคนเดียว
     *
     * @param object $room
     * @param array $save
     *
     * @return bool
     */
    public static function change($room, array $save)
    {
        $save['updated_at'] = date('Y-m-d H:i:s');

        return \Kotchasan\DB::create()->update('chat', [
            ['id', (int) $room->id],
            ['status', (int) $room->status],
            ['agent_id', (int) $room->agent_id],
            ['helpdesk_id', (int) $room->helpdesk_id]
        ], $save) > 0;
    }

    /**
     * จำว่าลูกค้ายังเปิดแชตอยู่
     *
     * @param object $room
     */
    public static function seen($room)
    {
        if (strtotime((string) $room->seen_at) < time() - 15) {
            \Kotchasan\DB::create()->update('chat', [['id', (int) $room->id]], ['seen_at' => date('Y-m-d H:i:s')]);
        }
    }

    /**
     * ส่งต่อเจ้าหน้าที่จากที่อยู่นี้มากเกินไป
     *
     * @param object $room
     *
     * @return bool
     */
    public static function tooManyRequests($room)
    {
        return self::count('chat', [['visitor', $room->visitor], ['waiting_at', '>', self::ago(3600)]]) >= self::REQUESTS_PER_HOUR;
    }

    /**
     * จำนวนคำขอทั้งหมดใน 10 นาทีที่ผ่านมา
     *
     * @return int
     */
    public static function recentRequests()
    {
        return self::count('chat', [['waiting_at', '>', self::ago(600)]]);
    }

    /**
     * จำนวนแถวที่ตรงเงื่อนไข
     *
     * @param string $table
     * @param array $where
     *
     * @return int
     */
    public static function count($table, array $where)
    {
        $row = \Kotchasan\Model::createQuery()->select(Sql::COUNT('id', 'count'))->from($table)->where($where)->first();

        return $row ? (int) $row->count : 0;
    }

    /**
     * @param int $seconds
     *
     * @return string
     */
    private static function ago($seconds)
    {
        return date('Y-m-d H:i:s', time() - $seconds);
    }
}
