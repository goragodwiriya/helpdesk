<?php
/**
 * @filesource modules/chat/models/desk.php
 *
 * @copyright 2026 Goragod.com
 * @license https://www.kotchasan.com/license/
 *
 * @see https://www.kotchasan.com/
 */

namespace Chat\Desk;

use Chat\Room\Model as Room;
use Kotchasan\Language;

/**
 * ข้อมูลสำหรับหน้าแชตของเจ้าหน้าที่
 *
 * @author Goragod Wiriya <admin@goragod.com>
 *
 * @since 1.0
 */
class Model extends \Kotchasan\KBase
{
    /**
     * ถือว่าลูกค้ายังอยู่ในแชตถ้าหน้าเว็บติดต่อมาภายในจำนวนวินาทีนี้
     */
    const ONLINE = 60;

    /**
     * ห้องที่ส่งต่อเจ้าหน้าที่ ที่รออยู่มาก่อน
     *
     * @param bool $closed
     *
     * @return array
     */
    public static function rooms($closed = false)
    {
        $query = \Kotchasan\Model::createQuery()
            ->select('C.id', 'C.member_id', 'C.name', 'C.email', 'C.status', 'C.agent_id', 'C.customer_last_id', 'C.agent_read_id', 'C.seen_at', 'C.waiting_at', 'C.updated_at', 'U.name member_name', 'A.name agent_name', 'M.text')
            ->from('chat C')
            ->join('user U', [['U.id', 'C.member_id']], 'LEFT')
            ->join('user A', [['A.id', 'C.agent_id']], 'LEFT')
            ->join('chat_message M', [['M.id', 'C.customer_last_id']], 'LEFT')
            ->where([['C.status', $closed ? Room::CLOSED : [Room::WAITING, Room::TALKING]]]);
        if ($closed) {
            $query->orderBy('C.updated_at', 'DESC')->limit(50);
        } else {
            $query->orderBy('C.status')->orderBy('C.waiting_at')->limit(200);
        }
        $result = [];
        foreach ($query->fetchAll() as $row) {
            $result[] = [
                'id' => (int) $row->id,
                'name' => self::name($row),
                'status' => (int) $row->status,
                'agent_id' => (int) $row->agent_id,
                'agent' => (string) $row->agent_name,
                'text' => mb_substr((string) $row->text, 0, 120),
                'unread' => (int) $row->status !== Room::CLOSED && (int) $row->customer_last_id > (int) $row->agent_read_id ? 1 : 0,
                'online' => self::online($row),
                'waiting_at' => $row->waiting_at,
                'updated_at' => $row->updated_at
            ];
        }

        return $result;
    }

    /**
     * ชื่อและอีเมลของลูกค้า อีเมลของผู้ที่ไม่ใช่สมาชิกยังไม่ได้ยืนยัน
     *
     * @param object $room
     *
     * @return array
     */
    public static function customer($room)
    {
        if ((int) $room->member_id > 0) {
            $user = \Kotchasan\Model::createQuery()->select('name', 'username')->from('user')->where([['id', (int) $room->member_id]])->first();
            if ($user) {
                return ['name' => (string) $user->name, 'email' => (string) $user->username, 'is_member' => 1];
            }
        }

        return ['name' => self::name($room), 'email' => (string) $room->email, 'is_member' => 0];
    }

    /**
     * @param object $row
     *
     * @return int
     */
    public static function online($row)
    {
        return (int) $row->status !== Room::CLOSED && strtotime((string) $row->seen_at) > time() - self::ONLINE ? 1 : 0;
    }

    /**
     * @param object $row
     *
     * @return string
     */
    private static function name($row)
    {
        foreach ([$row->member_name ?? '', $row->name] as $name) {
            if ((string) $name !== '') {
                return (string) $name;
            }
        }

        return Language::get('Visitor');
    }

    /**
     * จำว่าเจ้าหน้าที่อ่านถึงข้อความใดแล้ว
     *
     * @param object $room
     * @param int $id
     */
    public static function read($room, $id)
    {
        if ($id > (int) $room->agent_read_id) {
            \Kotchasan\DB::create()->update('chat', [['id', (int) $room->id], ['agent_read_id', '<', (int) $id]], ['agent_read_id' => (int) $id]);
        }
    }

    /**
     * สร้าง Ticket จากแชต
     *
     * @param object $room
     * @param array $save category priority subject
     * @param object $login
     *
     * @return array [helpdesk_id, ticket_no, ผลการแจ้งเตือน]
     */
    public static function toTicket($room, array $save, $login)
    {
        $customer = self::customer($room);
        $lines = [];
        foreach (Room::messages($room->id) as $message) {
            if ($message['sender'] !== Room::SYSTEM) {
                $name = $message['sender'] === Room::AGENT ? $message['name'] : $customer['name'];
                $lines[] = $name.' ('.date('H:i', strtotime($message['created_at'])).'): '.$message['text'];
            }
        }
        // เก็บส่วนท้ายไว้ถ้ายาวเกินไป
        $detail = mb_substr(implode("\n", $lines), -12000);
        $days = (int) self::$cfg->helpdesk_sla_days;
        $now = date('Y-m-d H:i:s');
        $isMember = $customer['is_member'] === 1;
        $save += [
            'customer_id' => $isMember ? (int) $room->member_id : 0,
            'agent_id' => (int) $login->id,
            'ticket_no' => \Index\Number\Model::get(0, self::$cfg->helpdesk_no, 'helpdesk', 'ticket_no', self::$cfg->helpdesk_prefix),
            'detail' => \Kotchasan\Text::textarea($detail),
            'status' => (int) self::$cfg->helpdesk_first_status,
            'due_date' => $days > 0 ? date('Y-m-d', strtotime('+'.$days.' day')) : null,
            'created_at' => $now,
            'updated_at' => $now,
            'guest_name' => $isMember ? '' : mb_substr($customer['name'], 0, 100),
            'guest_email' => $isMember ? '' : $customer['email']
        ];
        list($helpdesk_id, $status_id) = \Helpdesk\Receive\Model::createTicket($save, 0);
        if (!$isMember) {
            \Kotchasan\DB::create()->insert('helpdesk_status', [
                'helpdesk_id' => $helpdesk_id,
                'comment' => Language::get('Opened from the chat. The customer typed this email address and it was not verified, please check before giving personal information.'),
                'agent_id' => 0,
                'member_id' => 0,
                'created_at' => $now,
                'private' => 1
            ]);
        }
        // ที่อยู่ที่ยังไม่ยืนยันได้รับเพียงข้อความว่ารับเรื่องแล้ว ไม่มีเนื้อหาของแชต
        $notify = \Helpdesk\Email\Model::send($helpdesk_id, $status_id, 0, true, !$isMember);

        return [(int) $helpdesk_id, $save['ticket_no'], $notify];
    }
}
